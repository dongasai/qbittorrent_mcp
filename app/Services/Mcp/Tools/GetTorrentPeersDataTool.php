<?php

namespace App\Services\Mcp\Tools;

use App\Services\Mcp\Tools\Support\QbittorrentFormatter;
use App\Services\Mcp\Tools\Support\TorrentMapper;
use App\Services\QbittorrentService;
use Illuminate\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * qBittorrent 获取种子节点（Peer）数据工具
 *
 * 数据源是 Sync API 的 `/api/v2/sync/torrentPeers?hash=...&rid=0`。
 *
 * 历史实现打的是 `/api/v2/torrents/peers`，该端点不存在（实测固定 404），
 * 因此这个工具此前 100% 失败。另外 Sync API 返回的是
 *   { rid, full_update, show_flags, peers: { "1.2.3.4:6881": {...} } }
 * 而不是数组，逐个元素取 `$peer['flags']` 的写法也不成立。
 *
 * qBittorrent 5.x 的 flags 是 "D U H X P" 这类字母串，并带 flags_desc 中文图例，
 * 不是整数位掩码——这里两种都接住。
 */
#[IsReadOnly]
#[IsIdempotent]
class GetTorrentPeersDataTool extends Tool
{
    /**
     * The tool's description.
     */
    protected string $description = '获取指定种子的 Peer 连接信息，包括节点列表、客户端、连接类型、传输速度和进度统计';

    /**
     * The tool's name.
     */
    protected string $name = 'get_torrent_peers_data';

    /**
     * The tool's title.
     */
    protected string $title = 'Get Torrent Peers Data';

    /**
     * Get the tool's input schema.
     *
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'hash' => $schema->string('种子的40位哈希值')
                ->description('要查询 Peers 的种子哈希值（40位十六进制字符）')
                ->pattern('^[a-fA-F0-9]{40}$')
                ->required(),
        ];
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $hash = strtolower((string) $request->string('hash'));

        try {
            $qbittorrent = QbittorrentService::getInstance();

            $payload = $qbittorrent->executeWithAuth(function ($client) use ($hash) {
                // 先校验种子存在（torrentPeers 对不存在的 hash 也返回 404，但信息更含糊）
                $listResponse = $client->torrents()->get('/info', ['hashes' => $hash]);

                if (! $listResponse->isSuccess()) {
                    throw new \Exception('无法获取种子信息: '.implode(', ', $listResponse->getErrors()));
                }

                $rows = json_decode($listResponse->getRawResponse(), true);
                $torrent = null;

                foreach ((array) $rows as $row) {
                    if (isset($row['hash']) && strtolower((string) $row['hash']) === $hash) {
                        $torrent = $row;
                        break;
                    }
                }

                if ($torrent === null) {
                    throw new \Exception("未找到哈希为 {$hash} 的种子");
                }

                // Sync API 在 /api/v2/sync 下，TorrentAPI 的 getBasePath 是
                // /api/v2/torrents，不能复用它，必须直接用传输层。
                $transport = $client->getTransport();
                $transportResponse = $transport->get('/api/v2/sync/torrentPeers', [
                    'hash' => $hash,
                    'rid' => 0,
                ]);

                if (! $transportResponse->isSuccess()) {
                    throw new \Exception('无法获取 Peers 数据: HTTP '.$transportResponse->getStatusCode());
                }

                $data = $transportResponse->getJson() ?? [];
                $peerMap = is_array($data['peers'] ?? null) ? $data['peers'] : [];

                $peers = [];

                foreach ($peerMap as $address => $peer) {
                    if (! is_array($peer)) {
                        continue;
                    }

                    $peers[] = TorrentMapper::peerRow((string) $address, $peer);
                }

                $downloadSum = array_sum(array_column($peers, 'download_speed'));
                $uploadSum = array_sum(array_column($peers, 'upload_speed'));

                return [
                    'torrent_info' => [
                        'hash' => (string) ($torrent['hash'] ?? $hash),
                        'name' => (string) ($torrent['name'] ?? ''),
                        'size' => (int) ($torrent['size'] ?? 0),
                        'formatted_size' => QbittorrentFormatter::bytes($torrent['size'] ?? 0),
                        'state' => (string) ($torrent['state'] ?? ''),
                        'progress' => QbittorrentFormatter::normalizeFraction($torrent['progress'] ?? 0),
                        'progress_percentage' => QbittorrentFormatter::percent($torrent['progress'] ?? 0),
                    ],
                    'peers_data' => [
                        'total_peers' => count($peers),
                        'seeding_peers' => count(array_filter($peers, static fn (array $p): bool => $p['progress'] >= 1.0)),
                        'peers' => $peers,
                    ],
                    'statistics' => [
                        'total_download_speed' => $downloadSum,
                        'formatted_download_sum' => QbittorrentFormatter::speed($downloadSum),
                        'total_upload_speed' => $uploadSum,
                        'formatted_upload_sum' => QbittorrentFormatter::speed($uploadSum),
                        'total_downloaded' => array_sum(array_column($peers, 'downloaded')),
                        'total_uploaded' => array_sum(array_column($peers, 'uploaded')),
                        'formatted_total_downloaded' => QbittorrentFormatter::bytes(array_sum(array_column($peers, 'downloaded'))),
                        'formatted_total_uploaded' => QbittorrentFormatter::bytes(array_sum(array_column($peers, 'uploaded'))),
                        'average_progress' => count($peers) > 0 ? array_sum(array_column($peers, 'progress')) / count($peers) : 0.0,
                    ],
                    'full_update' => (bool) ($data['full_update'] ?? false),
                    'rid' => (int) ($data['rid'] ?? 0),
                    'connection_info' => [
                        'server_url' => QbittorrentService::getInstance()->getServerConfig()['base_url'] ?? 'unknown',
                        'username' => QbittorrentService::getInstance()->getServerConfig()['username'] ?? 'unknown',
                        'connected' => QbittorrentService::getInstance()->getServerConfig()['connected'] ?? false,
                    ],
                ];
            });

            return Response::text(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        } catch (\Exception $e) {
            Log::error('获取种子节点数据失败', [
                'hash' => $hash,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return Response::error('获取种子节点数据失败: '.$e->getMessage());
        }
    }
}
