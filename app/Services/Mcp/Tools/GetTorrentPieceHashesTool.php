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
 * qBittorrent 获取种子分片哈希工具
 *
 * 数据源：`/api/v2/torrents/pieceHashes?hash=...`，返回与分片数等长的 SHA1 数组。
 */
#[IsReadOnly]
#[IsIdempotent]
class GetTorrentPieceHashesTool extends Tool
{
    /**
     * The tool's description.
     */
    protected string $description = '获取指定种子的分片 SHA1 哈希值，用于完整性验证，支持分页';

    /**
     * The tool's name.
     */
    protected string $name = 'get_torrent_piece_hashes';

    /**
     * The tool's title.
     */
    protected string $title = 'Get Torrent Piece Hashes';

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $hash = strtolower((string) $request->string('hash'));
        $limit = $request->integer('limit');
        $offset = $request->integer('offset');

        try {
            $qbittorrent = QbittorrentService::getInstance();

            $payload = $qbittorrent->executeWithAuth(function ($client) use ($qbittorrent, $hash, $limit, $offset) {
                $response = $client->torrents()->get('/pieceHashes', ['hash' => $hash]);

                if (! $response->isSuccess()) {
                    throw new \Exception('无法获取种子分片哈希: '.implode(', ', $response->getErrors()));
                }

                $raw = json_decode($response->getRawResponse(), true);
                $allPieces = [];

                if (is_array($raw)) {
                    foreach (array_values($raw) as $index => $hashValue) {
                        $allPieces[] = [
                            'index' => $index,
                            'hash' => (string) $hashValue,
                        ];
                    }
                }

                $totalPieces = count($allPieces);

                $pieces = $allPieces;
                if ($limit > 0) {
                    $pieces = array_slice($pieces, $offset, $limit);
                } elseif ($offset > 0) {
                    $pieces = array_slice($pieces, $offset);
                }

                return [
                    'success' => true,
                    'torrent_hash' => $hash,
                    'pieces' => $pieces,
                    'total_pieces' => $totalPieces,
                    'hash_algorithm' => 'SHA1',
                    'pagination' => [
                        'limit' => $limit > 0 ? $limit : null,
                        'offset' => $offset,
                        'returned_count' => count($pieces),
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
            Log::error('获取种子分片哈希失败', [
                'hash' => $hash,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return Response::error('获取种子分片哈希失败: '.$e->getMessage());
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
                ->description('要查询分片哈希的种子哈希值（40位十六进制字符）')
                ->pattern('^[a-fA-F0-9]{40}$')
                ->required(),
            'limit' => $schema->integer('返回片段数量的限制')
                ->description('返回片段数量的限制（可选，不传表示全部）')
                ->min(1),
            'offset' => $schema->integer('偏移量')
                ->description('偏移量，默认为0（可选）')
                ->min(0),
        ];
    }
}
