<?php

namespace App\Services\Mcp\Tools;

use App\Services\Mcp\Tools\Support\TorrentActionSupport;
use App\Services\Mcp\Tools\Support\TorrentFileSupport;
use App\Services\QbittorrentService;
use Illuminate\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

/**
 * qBittorrent 添加种子工具
 *
 * 端点：`POST /api/v2/torrents/add`。三种入参形态，全部走同一个端点：
 * 1. `urls`：磁力链接 / http(s) 的 .torrent 地址，多个用换行分隔（qBittorrent 接收 `\n` 分隔串）；
 * 2. `torrent_file_path`：MCP 宿主上的 .torrent 文件绝对路径 → 读出来走 multipart 上传；
 * 3. `torrent_base64`：把 .torrent 内容 base64 后直接传（不便落盘时用）。
 *
 * 实测行为（2026-11-15，qBittorrent 5.1.2）：
 * - 无论成功失败都返回 **HTTP 200**，body 只有 `Ok.` 或 `Fails.` 两个词，
 *   所以判断成败必须看 body，不能看状态码；
 * - `urls` 为空或不是合法链接 → 200 + `Fails.`（不是 4xx）；
 * - 停止参数在 5.x 叫 `stopped`。旧名 `paused` 被静默忽略（实测传 paused=true 仍进入
 *   metaDL 继续下载），因此这里一律发 `stopped`；
 * - 磁力链接在未拿到 metadata 前就会出现在 `/torrents/info` 里（state=metaDL），
 *   所以「加没加进去」可以用 infohash 回读核对。
 *
 * 这是写操作（会往下载队列里新增条目），因此不带 `#[IsReadOnly]`。
 * 不做 confirm 门控（和删除不同，加错可以直接删掉），但会把「加进来了什么」写清楚。
 */
class AddTorrentsTool extends Tool
{
    /**
     * The tool's description.
     */
    protected string $description = '添加下载任务（种子）：支持磁力链接 / http(s) 种子地址（多个用换行分隔）、本地 .torrent 文件路径、或 .torrent 的 base64 内容。返回 qBittorrent 的原始应答，并用 infohash 回读核对是否真的加进了下载队列';

    /**
     * The tool's name.
     */
    protected string $name = 'add_torrents';

    /**
     * The tool's title.
     */
    protected string $title = 'Add Torrents';

    /**
     * Get the tool's input schema.
     *
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'urls' => $schema->string('种子地址')
                ->description('磁力链接或 http(s) .torrent 地址；多个用换行（\\n）分隔。与 torrent_file_path / torrent_base64 三选一'),
            'torrent_file_path' => $schema->string('本地种子文件路径')
                ->description('MCP 宿主上 .torrent 文件的绝对路径（会读取内容并以 multipart 上传）。与 urls / torrent_base64 三选一'),
            'torrent_base64' => $schema->string('种子文件的 base64 内容')
                ->description('把 .torrent 文件内容 base64 编码后传；不便落盘时使用。与 urls / torrent_file_path 三选一'),
            'save_path' => $schema->string('保存路径')
                ->description('保存到哪个目录；不传则用 qBittorrent 的默认保存路径'),
            'category' => $schema->string('分类')
                ->description('给新任务打分类；不传则不设'),
            'tags' => $schema->string('标签')
                ->description('给新任务打标签，多个用逗号分隔'),
            'stopped' => $schema->boolean('添加后暂停')
                ->description('true 表示加进来先暂停（qBittorrent 5.x 的 stopped 参数），默认 false 即立即开始下载'),
            'skip_checking' => $schema->boolean('跳过校验')
                ->description('true 表示跳过 hash 校验（仅对已知完整的种子用），默认 false'),
            'sequential_download' => $schema->boolean('顺序下载')
                ->description('true 表示按文件顺序下载，默认 false'),
            'force_start' => $schema->boolean('强制开始')
                ->description('true 表示无视队列限制强制开始，默认 false'),
        ];
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $urls = trim((string) $request->string('urls'));
        $filePath = trim((string) $request->string('torrent_file_path'));
        $base64 = trim((string) $request->string('torrent_base64'));

        $provided = array_filter([$urls, $filePath, $base64], static fn (string $v): bool => $v !== '');

        if ($provided === []) {
            return Response::error('add_torrents 失败: 需要 urls / torrent_file_path / torrent_base64 三者之一');
        }

        if (count($provided) > 1) {
            return Response::error('add_torrents 失败: urls / torrent_file_path / torrent_base64 只能三选一，实际传了多个');
        }

        // 先把入参在本地解析成「待添加清单 + 预期 infohash」，加完才好回读核对。
        $entries = [];
        $multipartTorrent = null;

        if ($urls !== '') {
            $list = array_values(array_filter(
                array_map('trim', preg_split('/\r\n|\r|\n/', $urls) ?: []),
                static fn (string $u): bool => $u !== ''
            ));

            if ($list === []) {
                return Response::error('add_torrents 失败: urls 解析后为空');
            }

            foreach ($list as $url) {
                $isMagnet = str_starts_with(strtolower($url), 'magnet:');
                $infohash = $isMagnet ? TorrentFileSupport::infohashFromMagnet($url) : null;

                $entries[] = [
                    'kind' => $isMagnet ? 'magnet' : 'url',
                    'value' => $url,
                    'expected_infohash' => $infohash,
                    'expected_name' => $isMagnet ? TorrentFileSupport::displayNameFromMagnet($url) : null,
                    'verifiable' => $infohash !== null,
                ];
            }
        } else {
            $contents = '';
            $label = '';

            if ($filePath !== '') {
                if (! is_file($filePath) || ! is_readable($filePath)) {
                    return Response::error('add_torrents 失败: 种子文件不可读: '.$filePath);
                }

                $size = filesize($filePath) ?: 0;

                if ($size <= 0) {
                    return Response::error('add_torrents 失败: 种子文件为空: '.$filePath);
                }

                if ($size > TorrentFileSupport::MAX_TORRENT_BYTES) {
                    return Response::error('add_torrents 失败: 种子文件超过 10 MB 上限: '.$filePath);
                }

                $contents = (string) file_get_contents($filePath);
                $label = basename($filePath);
            } else {
                $decoded = base64_decode($base64, true);

                if ($decoded === false || $decoded === '') {
                    return Response::error('add_torrents 失败: torrent_base64 不是合法的 base64 内容');
                }

                if (strlen($decoded) > TorrentFileSupport::MAX_TORRENT_BYTES) {
                    return Response::error('add_torrents 失败: base64 解码后超过 10 MB 上限');
                }

                $contents = $decoded;
                $label = 'inline.torrent';
            }

            $inspected = TorrentFileSupport::inspectTorrent($contents);

            if ($inspected['error'] !== null) {
                return Response::error('add_torrents 失败: '.$inspected['error']);
            }

            $entries[] = [
                'kind' => 'torrent_file',
                'value' => $label,
                'expected_infohash' => $inspected['infohash'],
                'expected_name' => $inspected['name'],
                'verifiable' => $inspected['infohash'] !== null,
            ];

            $multipartTorrent = $contents;
        }

        $savePath = trim((string) $request->string('save_path'));
        $category = trim((string) $request->string('category'));
        $tags = trim((string) $request->string('tags'));

        $form = [];

        if ($multipartTorrent === null) {
            $form['urls'] = implode("\n", array_column($entries, 'value'));
        }

        if ($savePath !== '') {
            $form['savepath'] = $savePath;
        }

        if ($category !== '') {
            $form['category'] = $category;
        }

        if ($tags !== '') {
            $form['tags'] = $tags;
        }

        if ($request->boolean('stopped')) {
            $form['stopped'] = 'true';
        }

        if ($request->boolean('skip_checking')) {
            $form['skip_checking'] = 'true';
        }

        if ($request->boolean('sequential_download')) {
            $form['sequentialDownload'] = 'true';
        }

        if ($request->boolean('force_start')) {
            $form['forceStart'] = 'true';
        }

        try {
            $qbittorrent = QbittorrentService::getInstance();

            $payload = $qbittorrent->executeWithAuth(function ($client) use ($qbittorrent, $request, $form, $multipartTorrent, $entries, $savePath, $category, $tags) {
                $transport = $client->getTransport();

                $parts = [];

                foreach ($form as $name => $value) {
                    $parts[] = ['name' => $name, 'contents' => $value];
                }

                if ($multipartTorrent !== null) {
                    $parts[] = [
                        'name' => 'torrents',
                        'filename' => 'upload.torrent',
                        'content_type' => 'application/x-bittorrent',
                        'contents' => $multipartTorrent,
                    ];
                }

                $responseData = $transport->request('POST', '/api/v2/torrents/add', ['multipart' => $parts]);

                // 该端点成功/失败都返回 200，正文只有 Ok. / Fails. 两个词
                $verdict = '';

                if (is_array($responseData)) {
                    $first = reset($responseData);
                    $verdict = is_string($first) ? trim($first) : '';
                }

                if (! is_string($verdict) || strcasecmp($verdict, 'Ok.') !== 0) {
                    throw new \Exception('qBittorrent 拒绝添加（应答: '.($verdict === '' ? '空' : $verdict).'）。常见原因：链接非法、种子文件损坏、保存路径无权限、重复任务被忽略');
                }

                $expected = array_values(array_filter(
                    array_column($entries, 'expected_infohash'),
                    static fn (?string $hash): bool => $hash !== null
                ));

                $verified = [];
                $unverified = [];
                $polled = ['snapshot' => [], 'settled' => null];

                if ($expected !== []) {
                    $polled = TorrentActionSupport::pollUntil(
                        $client,
                        $expected,
                        static fn (string $state): bool => $state !== '',
                        attempts: 12,
                        sleepMicros: 500000
                    );

                    $snapshot = $polled['snapshot'];

                    foreach ($entries as $entry) {
                        $hash = $entry['expected_infohash'];

                        if ($hash === null) {
                            $unverified[] = ['value' => $entry['value'], 'reason' => '无法从该地址推导 infohash（http(s) 种子地址需要先下载才能算）'];

                            continue;
                        }

                        $row = $snapshot[$hash] ?? null;

                        $verified[] = [
                            'expected_infohash' => $hash,
                            'kind' => $entry['kind'],
                            'expected_name' => $entry['expected_name'],
                            'found' => $row !== null,
                            'name' => $row['name'] ?? null,
                            'state' => $row['state'] ?? null,
                            'progress_percentage' => $row['progress_percentage'] ?? null,
                            'save_path' => $row['save_path'] ?? ($savePath === '' ? null : $savePath),
                        ];
                    }
                } else {
                    foreach ($entries as $entry) {
                        $unverified[] = ['value' => $entry['value'], 'reason' => '无法从该地址推导 infohash（http(s) 种子地址需要先下载才能算）'];
                    }
                }

                $addedCount = count(array_filter($verified, static fn (array $v): bool => $v['found']));

                return [
                    'success' => true,
                    'action' => 'add',
                    'endpoint_verdict' => $verdict,
                    'requested_count' => count($entries),
                    'entries' => $entries,
                    'added_count' => $addedCount,
                    'verified' => $verified,
                    'unverified' => $unverified,
                    'all_settled' => $polled['settled'] ?? null,
                    'options' => [
                        'save_path' => $savePath === '' ? null : $savePath,
                        'category' => $category === '' ? null : $category,
                        'tags' => $tags === '' ? null : $tags,
                        'stopped' => $request->boolean('stopped'),
                        'skip_checking' => $request->boolean('skip_checking'),
                        'sequential_download' => $request->boolean('sequential_download'),
                        'force_start' => $request->boolean('force_start'),
                    ],
                    'note' => '/torrents/add 成功失败都返回 HTTP 200，只有正文 Ok./Fails. 能区分；added_count 是回读 /torrents/info 找到的条数',
                    'connection_info' => [
                        'server_url' => $qbittorrent->getServerConfig()['base_url'] ?? 'unknown',
                        'username' => $qbittorrent->getServerConfig()['username'] ?? 'unknown',
                        'connected' => $qbittorrent->getServerConfig()['connected'] ?? false,
                    ],
                ];
            });

            return Response::text(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        } catch (\Exception $e) {
            Log::error('添加种子失败', [
                'entries' => array_column($entries, 'value'),
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return Response::error('添加种子失败: '.$e->getMessage());
        }
    }
}
