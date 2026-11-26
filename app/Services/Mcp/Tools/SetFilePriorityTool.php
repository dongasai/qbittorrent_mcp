<?php

namespace App\Services\Mcp\Tools;

use App\Services\Mcp\Tools\Support\TorrentActionSupport;
use App\Services\Mcp\Tools\Support\TorrentMapper;
use App\Services\QbittorrentService;
use Illuminate\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/**
 * qBittorrent 单个种子的文件增删（选择性下载）工具
 *
 * 端点：`POST /api/v2/torrents/filePrio`，参数 `hash`、`id`（文件索引，`|` 分隔）、
 * `priority`（0 不下载 / 1 普通 / 6 高 / 7 最高）。
 *
 * 「文件增加/减少」在 qBittorrent 里不是增删文件实体，而是调整文件优先级：
 * - 减少：把不需要的文件设为 priority=0（不下载），qBittorrent 会跳过它们；
 * - 增加：把之前跳过的文件设回 0 以外的优先级，重新纳入下载。
 *
 * 实测错误码：非法 priority → 400「优先级无效」；不存在的文件 id → 409「文件 ID 无效」。
 * 因此 priority 在本地先校验，id 越界再按 qBittorrent 的 409 报回。
 *
 * 这是写操作（会改变下载内容范围），不强制 confirm 门控——把优先级调回 1/6/7 就能恢复。
 * 保守起见仍标 `#[IsDestructive]`：priority=0 之后 qBittorrent 是否会清理这些文件的
 * 局部已下载数据，本次未实测，不宜假设「一定能原样回来」。
 */
#[IsDestructive]
class SetFilePriorityTool extends Tool
{
    /**
     * The tool's description.
     */
    protected string $description = '调整单个种子内某些文件的下载优先级（选择性下载）：priority=0 表示不下载该文件，1/6/7 表示普通/高/最高。用于「文件减少（跳过）」与「文件增加（重新纳入下载）」，会回读核对结果';

    /**
     * The tool's name.
     */
    protected string $name = 'set_file_priority';

    /**
     * The tool's title.
     */
    protected string $title = 'Set File Priority';

    /**
     * Get the tool's input schema.
     *
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'hash' => $schema->string('种子的40位哈希值')
                ->description('目标种子哈希（40位十六进制）')
                ->pattern('^[a-fA-F0-9]{40}$')
                ->required(),
            'file_indexes' => $schema->array('文件索引列表')
                ->description('文件索引（对应 get_torrent_contents 返回的 index，可多个）')
                ->items($schema->integer())
                ->min(1)
                ->required(),
            'priority' => $schema->integer('文件优先级')
                ->description('0=不下载（减少文件）, 1=普通, 6=高, 7=最高（重新纳入下载）')
                ->enum([0, 1, 6, 7])
                ->required(),
        ];
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $hash = strtolower((string) $request->string('hash'));
        $indexes = $request->array('file_indexes');
        $priority = $request->integer('priority', -1);

        if (preg_match('/^[a-f0-9]{40}$/', $hash) !== 1) {
            return Response::error('set_file_priority 失败: hash 必须是 40 位十六进制');
        }

        $normalizedIndexes = array_values(array_filter(
            array_map(static fn (mixed $index): int => (int) $index, (array) $indexes),
            static fn (int $index): bool => $index >= 0
        ));

        if ($normalizedIndexes === []) {
            return Response::error('set_file_priority 失败: file_indexes 至少需要一个非负整数索引');
        }

        $priorityError = TorrentActionSupport::validatePriority($priority);

        if ($priorityError !== null) {
            return Response::error('set_file_priority 失败: '.$priorityError);
        }

        try {
            $qbittorrent = QbittorrentService::getInstance();

            $payload = $qbittorrent->executeWithAuth(function ($client) use ($hash, $normalizedIndexes, $priority) {
                $before = TorrentMapper::filePriorityMap($client, $hash, $normalizedIndexes);

                $response = $client->torrents()->post('/filePrio', [
                    'hash' => $hash,
                    'id' => implode('|', array_map('strval', $normalizedIndexes)),
                    'priority' => $priority,
                ]);

                $status = $response->getStatusCode();
                $body = trim($response->getRawResponse());

                if ($status >= 400) {
                    throw new \Exception("filePrio 返回 HTTP {$status}".($body === '' ? '' : ': '.$body));
                }

                $after = TorrentMapper::filePriorityMap($client, $hash, $normalizedIndexes);

                $results = [];

                foreach ($normalizedIndexes as $index) {
                    $fileAfter = $after[$index] ?? null;

                    $results[] = [
                        'index' => $index,
                        'file_name' => $fileAfter['name'] ?? ($before[$index]['name'] ?? ''),
                        'priority_before' => $before[$index]['priority'] ?? null,
                        'priority_before_description' => $before[$index]['priority_description'] ?? null,
                        'priority_after' => $fileAfter['priority'] ?? null,
                        'priority_after_description' => $fileAfter['priority_description'] ?? null,
                        'applied' => ($fileAfter['priority'] ?? null) === $priority,
                    ];
                }

                return [
                    'success' => true,
                    'action' => 'filePrio',
                    'torrent_hash' => $hash,
                    'priority' => $priority,
                    'priority_description' => TorrentActionSupport::FILE_PRIORITIES[$priority],
                    'file_count' => count($results),
                    'applied_count' => count(array_filter($results, static fn (array $r): bool => $r['applied'])),
                    'results' => $results,
                    'note' => 'priority=0 表示跳过该文件（减少下载内容）；把优先级调回 1/6/7 即可重新纳入下载',
                ];
            });

            return Response::text(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        } catch (\Exception $e) {
            Log::error('设置文件优先级失败', [
                'hash' => $hash,
                'indexes' => $normalizedIndexes,
                'priority' => $priority,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return Response::error('设置文件优先级失败: '.$e->getMessage());
        }
    }
}
