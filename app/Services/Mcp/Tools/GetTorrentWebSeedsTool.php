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
 * qBittorrent 获取种子 Web Seed 信息工具
 *
 * 端点名是 `/api/v2/torrents/webseeds`（全小写）。历史实现写成 `/webSeeds`，
 * qBittorrent 的 API 路径大小写敏感，实测大写 S 固定返回 404，因此该工具
 * 此前 100% 失败。
 */
#[IsReadOnly]
#[IsIdempotent]
class GetTorrentWebSeedsTool extends Tool
{
    /**
     * The tool's description.
     */
    protected string $description = '获取指定种子的 Web Seed 信息，包括 URL 列表与数量统计';

    /**
     * The tool's name.
     */
    protected string $name = 'get_torrent_web_seeds';

    /**
     * The tool's title.
     */
    protected string $title = 'Get Torrent Web Seeds';

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $hash = strtolower((string) $request->string('hash'));

        try {
            $qbittorrent = QbittorrentService::getInstance();

            $payload = $qbittorrent->executeWithAuth(function ($client) use ($qbittorrent, $hash) {
                $response = $client->torrents()->get('/webseeds', ['hash' => $hash]);

                if (! $response->isSuccess()) {
                    throw new \Exception('无法获取种子 Web Seeds: '.implode(', ', $response->getErrors()));
                }

                $raw = json_decode($response->getRawResponse(), true);
                $webSeeds = [];

                if (is_array($raw)) {
                    foreach ($raw as $webSeed) {
                        $url = is_array($webSeed) ? ($webSeed['url'] ?? '') : $webSeed;

                        if (! is_string($url) || $url === '') {
                            continue;
                        }

                        $webSeeds[] = ['url' => $url];
                    }
                }

                return [
                    'success' => true,
                    'torrent_hash' => $hash,
                    'web_seeds' => $webSeeds,
                    'web_seed_count' => count($webSeeds),
                    'connection_info' => [
                        'server_url' => $qbittorrent->getServerConfig()['base_url'] ?? 'unknown',
                        'username' => $qbittorrent->getServerConfig()['username'] ?? 'unknown',
                        'connected' => $qbittorrent->getServerConfig()['connected'] ?? false,
                    ],
                ];
            });

            return Response::text(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        } catch (\Exception $e) {
            Log::error('获取种子 Web Seeds 失败', [
                'hash' => $hash,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return Response::error('获取种子 Web Seeds 失败: '.$e->getMessage());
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
                ->description('要查询 Web Seed 的种子哈希值（40位十六进制字符）')
                ->pattern('^[a-fA-F0-9]{40}$')
                ->required(),
        ];
    }
}
