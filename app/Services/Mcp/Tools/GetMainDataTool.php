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
 * qBittorrent 全局传输统计工具
 *
 * 数据源：`/api/v2/transfer/info` + `/api/v2/sync/maindata` 的 server_state
 * （前者给实时速度与限制，后者补齐 alltime_dl/ul、free_space_on_disk、
 * use_alt_speed_limits、total_peer_connections、refresh_interval 等）。
 *
 * 历史实现把 `dht_nodes` 当成「已连接 peers」输出（connected_peers），
 * 语义完全不对；5.x 里真正的全局 peer 连接数是 server_state.total_peer_connections。
 */
#[IsReadOnly]
#[IsIdempotent]
class GetMainDataTool extends Tool
{
    /**
     * The tool's description.
     */
    protected string $description = '获取 qBittorrent 的全局传输信息和统计数据，包括实时速度、限制、累计流量、磁盘空间和连接状态';

    /**
     * The tool's name.
     */
    protected string $name = 'get_main_data';

    /**
     * The tool's title.
     */
    protected string $title = 'Get qBittorrent Main Data';

    /**
     * Get the tool's input schema.
     *
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            // 此工具不需要输入参数
        ];
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        unset($request);

        try {
            $qbittorrent = QbittorrentService::getInstance();

            $payload = $qbittorrent->executeWithAuth(function ($client) use ($qbittorrent) {
                $transferInfoRequest = \PhpQbittorrent\Request\Transfer\GetGlobalTransferInfoRequest::create();
                $transferInfoResponse = $client->transfer()->getGlobalTransferInfo($transferInfoRequest);

                if (! $transferInfoResponse->isSuccess()) {
                    throw new \Exception('无法获取全局传输信息: '.implode(', ', $transferInfoResponse->getErrors()));
                }

                $info = $transferInfoResponse->getData();

                $serverState = [];
                try {
                    $syncResponse = $client->getTransport()->get('/api/v2/sync/maindata', ['rid' => 0]);

                    if ($syncResponse->isSuccess()) {
                        $serverState = $syncResponse->getJson()['server_state'] ?? [];
                    }
                } catch (\Exception $e) {
                    Log::warning('无法读取 sync/maindata 的 server_state', ['error' => $e->getMessage()]);
                }

                $pick = static fn (string $key): mixed => $info[$key] ?? $serverState[$key] ?? null;

                $downloadSpeed = (int) ($pick('dl_info_speed') ?? 0);
                $uploadSpeed = (int) ($pick('up_info_speed') ?? 0);
                $downloadLimit = (int) ($pick('dl_rate_limit') ?? 0);
                $uploadLimit = (int) ($pick('up_rate_limit') ?? 0);
                $sessionDownloaded = (int) ($pick('dl_info_data') ?? 0);
                $sessionUploaded = (int) ($pick('up_info_data') ?? 0);
                $allTimeDownloaded = (int) ($serverState['alltime_dl'] ?? 0);
                $allTimeUploaded = (int) ($serverState['alltime_ul'] ?? 0);
                $freeSpace = (int) ($serverState['free_space_on_disk'] ?? 0);

                return [
                    'transfer_info' => [
                        'download_speed' => $downloadSpeed,
                        'upload_speed' => $uploadSpeed,
                        'download_limit' => $downloadLimit,
                        'upload_limit' => $uploadLimit,
                        'session_downloaded' => $sessionDownloaded,
                        'session_uploaded' => $sessionUploaded,
                        'alltime_downloaded' => $allTimeDownloaded,
                        'alltime_uploaded' => $allTimeUploaded,
                        'free_space_on_disk' => $freeSpace,
                        'global_ratio' => $serverState['global_ratio'] ?? null,
                        'connection_status' => $info['connection_status'] ?? 'unknown',
                        'dht_nodes' => (int) ($pick('dht_nodes') ?? 0),
                        // 真正的全局 peer 连接数在 server_state 里，不是 dht_nodes
                        'total_peer_connections' => (int) ($serverState['total_peer_connections'] ?? 0),
                        'use_alt_speed_limits' => (bool) ($serverState['use_alt_speed_limits'] ?? false),
                        'queueing' => (bool) ($serverState['queueing'] ?? false),
                        'refresh_interval_ms' => (int) ($serverState['refresh_interval'] ?? 0),
                        'last_external_address_v4' => (string) ($pick('last_external_address_v4') ?? ''),
                        'last_external_address_v6' => (string) ($pick('last_external_address_v6') ?? ''),
                    ],
                    'formatted' => [
                        'download_speed' => QbittorrentFormatter::speed($downloadSpeed),
                        'upload_speed' => QbittorrentFormatter::speed($uploadSpeed),
                        'download_limit' => QbittorrentFormatter::speedLimit($downloadLimit),
                        'upload_limit' => QbittorrentFormatter::speedLimit($uploadLimit),
                        'session_downloaded' => QbittorrentFormatter::bytes($sessionDownloaded),
                        'session_uploaded' => QbittorrentFormatter::bytes($sessionUploaded),
                        'alltime_downloaded' => QbittorrentFormatter::bytes($allTimeDownloaded),
                        'alltime_uploaded' => QbittorrentFormatter::bytes($allTimeUploaded),
                        'free_space_on_disk' => QbittorrentFormatter::bytes($freeSpace),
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
            Log::error('获取主要数据失败', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return Response::error('获取主要数据失败: '.$e->getMessage());
        }
    }
}
