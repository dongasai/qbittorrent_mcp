<?php

namespace App\Services\Mcp\Tools;

use App\Services\QbittorrentService;
use Illuminate\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * qBittorrent 获取应用设置工具
 *
 * 数据源：`/api/v2/app/preferences`（本实例实测 221 个字段）。
 *
 * 历史实现有一半字段名来自 4.x 记忆、在 5.x 里根本不存在（max_downloads、
 * alt_speeds_enabled、delete_torrent_files、confirm_when_deleting、
 * speed_in_title_bar、use_upnp、use_random_port、os_cache、embedded_tracker、
 * global_max_connections、max_connections_per_torrent、port），全部被 `?? 默认值`
 * 静默吞掉，输出看起来正常其实全是常量。这里逐个换成 5.x 真实键名，
 * 并为缺失项显式给出 null，而不是伪装成默认值。
 */
#[IsReadOnly]
#[IsIdempotent]
class GetAppPreferencesTool extends Tool
{
    /**
     * The tool's description.
     */
    protected string $description = '获取 qBittorrent 应用的偏好设置，包括下载、速度限制、BitTorrent、界面、连接和高级配置';

    /**
     * The tool's name.
     */
    protected string $name = 'get_app_preferences';

    /**
     * The tool's title.
     */
    protected string $title = 'Get qBittorrent App Preferences';

    /**
     * Get the tool's input schema.
     *
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'include_raw' => $schema->boolean('是否附带原始 221 个字段')
                ->description('是否附带 qBittorrent 返回的完整原始 preferences 映射，默认 false'),
        ];
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $includeRaw = $request->boolean('include_raw', false);

        try {
            $qbittorrent = QbittorrentService::getInstance();

            $payload = $qbittorrent->executeWithAuth(function ($client) use ($qbittorrent, $includeRaw) {
                $preferencesRequest = \PhpQbittorrent\Request\Application\GetPreferencesRequest::create();
                $preferencesResponse = $client->application()->getPreferences($preferencesRequest);

                if (! $preferencesResponse->isSuccess()) {
                    throw new \Exception('无法获取应用设置: '.implode(', ', $preferencesResponse->getErrors()));
                }

                $raw = $preferencesResponse->getData()['preferences'] ?? [];

                if (! is_array($raw)) {
                    throw new \Exception('preferences 响应不是有效数组');
                }

                $alternateSpeedEnabled = null;

                try {
                    $transportResponse = $client->getTransport()->get('/api/v2/sync/maindata', ['rid' => 0]);

                    if ($transportResponse->isSuccess()) {
                        $serverState = $transportResponse->getJson()['server_state'] ?? [];
                        $alternateSpeedEnabled = $serverState['use_alt_speed_limits'] ?? null;
                    }
                } catch (\Exception $e) {
                    Log::warning('无法读取备用限速开关', ['error' => $e->getMessage()]);
                }

                $result = [
                    'success' => true,
                    'preferences_key_count' => count($raw),
                    'preferences' => [
                        'downloads' => [
                            'save_path' => $raw['save_path'] ?? null,
                            'temp_path_enabled' => $raw['temp_path_enabled'] ?? null,
                            'temp_path' => $raw['temp_path'] ?? null,
                            'max_active_downloads' => $raw['max_active_downloads'] ?? null,
                            'max_active_torrents' => $raw['max_active_torrents'] ?? null,
                            'max_active_uploads' => $raw['max_active_uploads'] ?? null,
                            'stop_tracker_timeout' => $raw['stop_tracker_timeout'] ?? null,
                            'preallocate_all' => $raw['preallocate_all'] ?? null,
                            'incomplete_files_ext' => $raw['incomplete_files_ext'] ?? null,
                        ],
                        'connections' => [
                            'global_max_connections' => $raw['max_connec'] ?? null,
                            'max_connections_per_torrent' => $raw['max_connec_per_torrent'] ?? null,
                            'global_max_uploads' => $raw['max_uploads'] ?? null,
                            'max_uploads_per_torrent' => $raw['max_uploads_per_torrent'] ?? null,
                            'connection_speed' => $raw['connection_speed'] ?? null,
                        ],
                        'speed_limits' => [
                            'dl_limit' => $raw['dl_limit'] ?? null,
                            'up_limit' => $raw['up_limit'] ?? null,
                            'alt_dl_limit' => $raw['alt_dl_limit'] ?? null,
                            'alt_up_limit' => $raw['alt_up_limit'] ?? null,
                            // 备用限速开关不在 preferences 里，位于 sync/maindata 的 server_state
                            'alt_speeds_enabled' => $alternateSpeedEnabled,
                            'bandwidth_scheduler_enabled' => $raw['scheduler_enabled'] ?? null,
                            'limit_utp_rate' => $raw['limit_utp_rate'] ?? null,
                            'limit_tcp_overhead' => $raw['limit_tcp_overhead'] ?? null,
                        ],
                        'bittorrent' => [
                            'dht' => $raw['dht'] ?? null,
                            'pex' => $raw['pex'] ?? null,
                            'lsd' => $raw['lsd'] ?? null,
                            'encryption' => $raw['encryption'] ?? null,
                            'anonymous_mode' => $raw['anonymous_mode'] ?? null,
                            'queueing_enabled' => $raw['queueing_enabled'] ?? null,
                            'announce_to_all_trackers' => $raw['announce_to_all_trackers'] ?? null,
                            'announce_to_all_tiers' => $raw['announce_to_all_tiers'] ?? null,
                        ],
                        'ui' => [
                            'locale' => $raw['locale'] ?? null,
                            // 5.x 里叫 delete_torrent_content_files，不是 delete_torrent_files
                            'delete_torrent_content_files' => $raw['delete_torrent_content_files'] ?? null,
                            // 5.x 里叫 confirm_torrent_deletion，不是 confirm_when_deleting
                            'confirm_torrent_deletion' => $raw['confirm_torrent_deletion'] ?? null,
                            'confirm_torrent_recheck' => $raw['confirm_torrent_recheck'] ?? null,
                        ],
                        'connection' => [
                            // 5.x 里叫 listen_port，不是 port
                            'listen_port' => $raw['listen_port'] ?? null,
                            'web_ui_port' => $raw['web_ui_port'] ?? null,
                            // 5.x 里叫 upnp，不是 use_upnp
                            'upnp' => $raw['upnp'] ?? null,
                            // 5.x 里叫 random_port，不是 use_random_port
                            'random_port' => $raw['random_port'] ?? null,
                            'ssl_enabled' => $raw['ssl_enabled'] ?? null,
                            'ssl_listen_port' => $raw['ssl_listen_port'] ?? null,
                        ],
                        'advanced' => [
                            'disk_cache' => $raw['disk_cache'] ?? null,
                            'disk_cache_ttl' => $raw['disk_cache_ttl'] ?? null,
                            // 5.x 里叫 enable_embedded_tracker
                            'enable_embedded_tracker' => $raw['enable_embedded_tracker'] ?? null,
                            'embedded_tracker_port' => $raw['embedded_tracker_port'] ?? null,
                            'async_io_threads' => $raw['async_io_threads'] ?? null,
                            'disk_io_type' => $raw['disk_io_type'] ?? null,
                        ],
                    ],
                    'connection_info' => [
                        'server_url' => $qbittorrent->getServerConfig()['base_url'] ?? 'unknown',
                        'username' => $qbittorrent->getServerConfig()['username'] ?? 'unknown',
                        'connected' => $qbittorrent->getServerConfig()['connected'] ?? false,
                    ],
                ];

                if ($includeRaw) {
                    $result['raw_preferences'] = $raw;
                }

                return $result;
            });

            return Response::text(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        } catch (\Exception $e) {
            Log::error('获取应用设置失败', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return Response::error('获取应用设置失败: '.$e->getMessage());
        }
    }
}
