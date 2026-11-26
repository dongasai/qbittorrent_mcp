<?php

namespace App\Services\Mcp\Tools;

use App\Services\Mcp\Tools\Support\QbittorrentFormatter;
use App\Services\Mcp\Tools\Support\TorrentMapper;
use App\Services\Mcp\Tools\Support\TorrentQueryRules;
use App\Services\QbittorrentService;
use Illuminate\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * qBittorrent 获取种子内容（文件列表）工具
 *
 * 数据源：`/api/v2/torrents/files?hash=...`
 *
 * `/files` 的 progress 是 0..1 小数（官方文档写 "percentage/100"）。历史实现
 * 按百分数处理（`progress / 100` 当小数、`round(progress, 2)` 当百分比），
 * 导致整体进度算小 100 倍：67.42 GB / 实为 18.77% 的种子被报成 0.19%。
 */
#[IsReadOnly]
#[IsIdempotent]
class GetTorrentContentsTool extends Tool
{
    /**
     * The tool's description.
     */
    protected string $description = '获取指定种子的文件列表信息，包括每个文件的大小、进度、优先级，以及整体进度汇总。默认按大小从大到小排序，支持 sort/reverse 自定义排序与 limit/offset 分页（先排序后分页）';

    /**
     * The tool's name.
     */
    protected string $name = 'get_torrent_contents';

    /**
     * The tool's title.
     */
    protected string $title = 'Get Torrent Contents';

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $hash = strtolower((string) $request->string('hash'));
        $limit = $request->integer('limit');
        $offset = $request->integer('offset');

        // 区分「没传」和「显式传」：没传 sort/reverse 时默认按大小降序（文件从大到小）
        $args = $request->all();
        $sortParam = array_key_exists('sort', $args) ? trim((string) $request->string('sort')) : null;
        $reverseParam = array_key_exists('reverse', $args) ? $request->boolean('reverse') : null;

        $sorting = TorrentQueryRules::resolveFileSort($sortParam, $reverseParam);
        $sort = $sorting['sort'];
        $reverse = $sorting['reverse'];

        $sortError = TorrentQueryRules::validateFileSort($sort);

        if ($sortError !== null) {
            return Response::error('获取种子内容失败: '.$sortError);
        }

        try {
            $qbittorrent = QbittorrentService::getInstance();

            $payload = $qbittorrent->executeWithAuth(function ($client) use ($qbittorrent, $hash, $limit, $offset, $sort, $reverse, $sorting) {
                $rawFiles = $client->torrents()->getTorrentFiles($hash);

                if (! is_array($rawFiles)) {
                    throw new \Exception('文件列表响应不是有效 JSON');
                }

                $totalSize = 0;
                $totalDownloaded = 0.0;
                $completedFiles = 0;
                $files = [];

                foreach ($rawFiles as $file) {
                    $row = TorrentMapper::fileRow($file);
                    $files[] = $row;

                    $totalSize += $row['size'];
                    $totalDownloaded += $row['size'] * $row['progress'];

                    if ($row['progress'] >= 1.0) {
                        $completedFiles++;
                    }
                }

                $totalFiles = count($files);

                // 先排序再分页：反过来的话会把前 N 个文件排序，等于随机取样
                if ($sort !== '') {
                    $files = TorrentQueryRules::sortFiles($files, $sort, $reverse);
                }

                if ($limit > 0) {
                    $files = array_slice($files, $offset, $limit);
                } elseif ($offset > 0) {
                    $files = array_slice($files, $offset);
                }

                return [
                    'success' => true,
                    'torrent_hash' => $hash,
                    'files' => $files,
                    'file_count' => $totalFiles,
                    'returned_count' => count($files),
                    'completed_file_count' => $completedFiles,
                    'total_size' => $totalSize,
                    'formatted_total_size' => QbittorrentFormatter::bytes($totalSize),
                    'total_downloaded' => (int) round($totalDownloaded),
                    'formatted_total_downloaded' => QbittorrentFormatter::bytes($totalDownloaded),
                    'overall_progress' => $totalSize > 0 ? round($totalDownloaded / $totalSize * 100, 2).'%' : '0%',
                    'sorting' => [
                        'sort' => $sort === '' ? null : $sort,
                        'reverse' => $reverse,
                        'applied' => $sort !== '',
                        'defaulted' => $sorting['defaulted'],
                    ],
                    'pagination' => [
                        'limit' => $limit > 0 ? $limit : null,
                        'offset' => $offset,
                        'returned_count' => count($files),
                    ],
                    'connection_info' => [
                        'server_url' => $qbittorrent->getServerConfig()['base_url'] ?? 'unknown',
                        'username' => $qbittorrent->getServerConfig()['username'] ?? 'unknown',
                        'connected' => $qbittorrent->getServerConfig()['connected'] ?? false,
                    ],
                ];
            });

            return Response::text(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        } catch (\Exception $e) {
            Log::error('获取种子内容失败', [
                'hash' => $hash,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return Response::error('获取种子内容失败: '.$e->getMessage());
        }
    }

    /**
     * Get the tool's input schema.
     *
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'hash' => $schema->string('种子的40位哈希值')
                ->description('要查询文件列表的种子哈希值（40位十六进制字符）')
                ->pattern('^[a-fA-F0-9]{40}$')
                ->required(),
            'limit' => $schema->integer('返回文件数量的限制')
                ->description('返回文件数量的限制（可选，不传表示全部）；先排序后分页')
                ->min(1),
            'offset' => $schema->integer('偏移量')
                ->description('偏移量，默认为0（可选）')
                ->min(0),
            'sort' => $schema->string('排序字段')
                ->description('排序字段，可选：index, name, size, progress, priority, availability, path, filename。注意 qBittorrent 的 /torrents/files 本身不支持排序，这里是拿到全量后本地排序再分页；不传 sort 与 reverse 时默认按 size 降序（文件从大到小），显式传 sort=index 可回到种子内原始文件顺序'),
            'reverse' => $schema->boolean('是否反向排序')
                ->description('是否降序；不传时若也没传 sort 则为 true（配合默认 size 得到「从大到小」），传了 sort 则为 false（升序）'),
        ];
    }
}
