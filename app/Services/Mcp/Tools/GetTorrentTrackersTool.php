<?php

namespace App\Services\Mcp\Tools;

use App\Services\Mcp\Tools\Support\QbittorrentFormatter;
use App\Services\QbittorrentService;
use Illuminate\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * qBittorrent 获取种子 Tracker 信息工具
 *
 * 数据源：`/api/v2/torrents/trackers?hash=...`
 *
 * 状态码语义（WebUI-API 5.0）：
 *   0 已禁用（DHT/PeX/LSD 等特殊项）  1 尚未联系  2 正常工作
 *   3 正在更新                        4 已联系但不可用
 *
 * 历史实现把 0 当作「正常工作」、把 4 当作「已禁用」，整体错位一格；
 * 并且 `working_trackers` 统计用的是 `status === 0`，恒为 0。
 */
#[IsReadOnly]
#[IsIdempotent]
class GetTorrentTrackersTool extends Tool
{
    /**
     * The tool's description.
     */
    protected string $description = '获取指定种子的所有 Tracker 信息，包括 URL、状态、连接数、层级与汇总统计';

    /**
     * The tool's name.
     */
    protected string $name = 'get_torrent_trackers';

    /**
     * The tool's title.
     */
    protected string $title = 'Get Torrent Trackers';

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $hash = strtolower((string) $request->string('hash'));

        try {
            $qbittorrent = QbittorrentService::getInstance();

            $payload = $qbittorrent->executeWithAuth(function ($client) use ($qbittorrent, $hash) {
                $response = $client->torrents()->get('/trackers', ['hash' => $hash]);

                if (! $response->isSuccess()) {
                    throw new \Exception('无法获取种子 Trackers: '.implode(', ', $response->getErrors()));
                }

                $trackersData = json_decode($response->getRawResponse(), true);

                if (! is_array($trackersData)) {
                    throw new \Exception('Tracker 响应不是有效 JSON');
                }

                $trackers = array_map(static function (array $tracker): array {
                    $status = (int) ($tracker['status'] ?? -1);

                    return [
                        'url' => (string) ($tracker['url'] ?? ''),
                        'status' => $status,
                        'status_description' => QbittorrentFormatter::trackerStatus($status),
                        'message' => (string) ($tracker['msg'] ?? ''),
                        'peers' => (int) ($tracker['num_peers'] ?? 0),
                        'seeds' => (int) ($tracker['num_seeds'] ?? 0),
                        'leeches' => (int) ($tracker['num_leeches'] ?? 0),
                        'downloaded' => (int) ($tracker['num_downloaded'] ?? 0),
                        'tier' => (int) ($tracker['tier'] ?? -1),
                        'is_special' => (int) ($tracker['tier'] ?? -1) < 0,
                    ];
                }, $trackersData);

                // 按 tier 升序，特殊项（tier=-1 的 DHT/PeX/LSD）排最后
                usort($trackers, static function (array $a, array $b): int {
                    $tierA = $a['is_special'] ? PHP_INT_MAX : $a['tier'];
                    $tierB = $b['is_special'] ? PHP_INT_MAX : $b['tier'];

                    return $tierA <=> $tierB;
                });

                $byStatus = [];
                foreach ([0, 1, 2, 3, 4] as $code) {
                    $byStatus[QbittorrentFormatter::trackerStatus($code)] = 0;
                }
                foreach ($trackers as $tracker) {
                    $byStatus[$tracker['status_description']] = ($byStatus[$tracker['status_description']] ?? 0) + 1;
                }

                return [
                    'success' => true,
                    'torrent_hash' => $hash,
                    'trackers' => $trackers,
                    'tracker_count' => count($trackers),
                    'real_tracker_count' => count(array_filter($trackers, static fn (array $t): bool => ! $t['is_special'])),
                    'working_trackers' => count(array_filter($trackers, static fn (array $t): bool => $t['status'] === 2)),
                    'status_counts' => $byStatus,
                    'connection_info' => [
                        'server_url' => $qbittorrent->getServerConfig()['base_url'] ?? 'unknown',
                        'username' => $qbittorrent->getServerConfig()['username'] ?? 'unknown',
                        'connected' => $qbittorrent->getServerConfig()['connected'] ?? false,
                    ],
                ];
            });

            return Response::text(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        } catch (\Exception $e) {
            Log::error('获取种子 Trackers 失败', [
                'hash' => $hash,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return Response::error('获取种子 Trackers 失败: '.$e->getMessage());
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
                ->description('要查询 Tracker 的种子哈希值（40位十六进制字符）')
                ->pattern('^[a-fA-F0-9]{40}$')
                ->required(),
        ];
    }
}
