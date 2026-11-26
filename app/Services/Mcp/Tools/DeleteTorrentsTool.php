<?php

namespace App\Services\Mcp\Tools;

use App\Services\Mcp\Tools\Support\TorrentActionSupport;
use App\Services\QbittorrentService;
use Illuminate\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/**
 * qBittorrent 删除种子工具
 *
 * 端点：`POST /api/v2/torrents/delete`，参数 `hashes`（`|` 分隔或 all）与
 * `deleteFiles`（必须显式 true/false；qBittorrent 只认 `true` 才删数据）。
 *
 * 这是本项目里唯一会**真正销毁数据**的工具，因此在两个方面都做了硬门控：
 *
 * 1. `confirm` 必须显式传 `true`，否则直接拒绝执行 —— 防止模型误触发。
 * 2. 传 `delete_files=true` 时，`confirm_delete_files` 还必须再显式传 `true`。
 *    删种子记录可恢复（重新加种子），删掉已下载数据不可恢复。
 *
 * 与 stop/start 一样，qBittorrent 对不存在的 hash 仍返回 200；这里用「删除后
 * 回读列表是否还在」来核对，而不是相信 HTTP 码。
 */
#[IsDestructive]
class DeleteTorrentsTool extends Tool
{
    /**
     * The tool's description.
     */
    protected string $description = '删除指定种子记录；可选一并删除已下载的数据文件。必须显式 confirm=true 才会执行，删除数据文件还需 confirm_delete_files=true';

    /**
     * The tool's name.
     */
    protected string $name = 'delete_torrents';

    /**
     * The tool's title.
     */
    protected string $title = 'Delete Torrents';

    /**
     * Get the tool's input schema.
     *
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'hashes' => $schema->string('种子哈希')
                ->description('要删除的种子哈希，多个用 | 分隔，或传 all 表示全部')
                ->required(),
            'delete_files' => $schema->boolean('是否同时删除已下载数据')
                ->description('true 表示连同已下载的数据文件一起删除（不可恢复）；默认 false，只移除种子记录'),
            'confirm' => $schema->boolean('确认删除')
                ->description('必须显式传 true 才会执行，用于防止误操作'),
            'confirm_delete_files' => $schema->boolean('二次确认删除数据文件')
                ->description('当 delete_files=true 时必须再显式传 true，否则拒绝执行'),
        ];
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $hashes = (string) $request->string('hashes');
        $deleteFiles = $request->boolean('delete_files');
        $confirm = $request->boolean('confirm');
        $confirmDeleteFiles = $request->boolean('confirm_delete_files');

        $parsed = TorrentActionSupport::parseHashes($hashes);

        if (! $confirm) {
            return Response::error(
                'delete_torrents 拒绝执行: 必须显式传 confirm=true。'.
                '本次请求未产生任何变更（目标: '.($parsed['all'] ? 'all' : implode('|', $parsed['hashes'])).'）'
            );
        }

        if (! $parsed['all']) {
            if ($parsed['hashes'] === []) {
                return Response::error('delete_torrents 失败: hashes 不能为空（单个哈希、多个用 | 分隔，或 all）');
            }

            $invalid = TorrentActionSupport::invalidHashes($parsed['hashes']);

            if ($invalid !== []) {
                return Response::error('delete_torrents 失败: 以下哈希不是合法的 40 位 SHA1: '.implode(', ', $invalid));
            }
        }

        if ($deleteFiles && ! $confirmDeleteFiles) {
            return Response::error(
                'delete_torrents 拒绝执行: delete_files=true 会永久删除已下载数据，必须再显式传 confirm_delete_files=true'
            );
        }

        try {
            $qbittorrent = QbittorrentService::getInstance();

            $payload = $qbittorrent->executeWithAuth(function ($client) use ($parsed, $deleteFiles) {
                $before = $parsed['all'] ? [] : TorrentActionSupport::snapshot($client, $parsed['hashes']);

                $response = $client->torrents()->post('/delete', [
                    'hashes' => $parsed['all'] ? 'all' : implode('|', $parsed['hashes']),
                    'deleteFiles' => $deleteFiles ? 'true' : 'false',
                ]);

                if (! $response->isSuccess()) {
                    throw new \Exception('删除请求失败: HTTP '.$response->getStatusCode().' '.$response->getRawResponse());
                }

                $after = $parsed['all'] ? [] : TorrentActionSupport::snapshot($client, $parsed['hashes']);

                $results = [];

                foreach ($parsed['hashes'] as $hash) {
                    $lower = strtolower($hash);

                    $results[] = [
                        'hash' => $lower,
                        'name' => $before[$lower]['name'] ?? '',
                        'found_before' => isset($before[$lower]),
                        'still_exists' => isset($after[$lower]),
                        'state_before' => $before[$lower]['state'] ?? null,
                        'deleted' => isset($before[$lower]) && ! isset($after[$lower]),
                    ];
                }

                return [
                    'success' => true,
                    'action' => 'delete',
                    'request' => $parsed['all'] ? 'all' : implode('|', $parsed['hashes']),
                    'delete_files' => $deleteFiles,
                    'torrent_count' => count($results),
                    'deleted_count' => count(array_filter($results, static fn (array $r): bool => $r['deleted'])),
                    'not_found_count' => count(array_filter($results, static fn (array $r): bool => ! $r['found_before'])),
                    'results' => $results,
                    'note' => 'qBittorrent 对不存在的哈希也会返回 200；请以每项的 deleted 字段为准',
                ];
            });

            return Response::text(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        } catch (\Exception $e) {
            Log::error('删除种子失败', [
                'hashes' => $hashes,
                'delete_files' => $deleteFiles,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return Response::error('删除种子失败: '.$e->getMessage());
        }
    }
}
