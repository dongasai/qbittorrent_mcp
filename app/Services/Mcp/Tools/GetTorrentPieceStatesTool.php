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
 * qBittorrent 获取种子分片状态工具
 *
 * 数据源：`/api/v2/torrents/pieceStates?hash=...`，返回与分片数等长的整数数组。
 *
 * 分片状态码语义：0 未下载 / 1 下载中 / 2 已下载。
 *
 * 历史实现把 `=== '1'`（字符串）当作「已下载」，于是 downloaded_pieces 恒为 0；
 * 即使换成 int 1 也仍然错——1 是「下载中」，已下载是 2。
 *
 * 注意：下载完整度请以 /torrents/info 的 progress 或 /properties 的
 * pieces_have/pieces_num 为准；pieceStates 反映的是引擎内部分片状态，
 * 刚完成种子的分片会全部处于 2。
 */
#[IsReadOnly]
#[IsIdempotent]
class GetTorrentPieceStatesTool extends Tool
{
    /**
     * The tool's description.
     */
    protected string $description = '获取指定种子的分片状态信息（0 未下载 / 1 下载中 / 2 已下载），支持分页';

    /**
     * The tool's name.
     */
    protected string $name = 'get_torrent_piece_states';

    /**
     * The tool's title.
     */
    protected string $title = 'Get Torrent Piece States';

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
                $response = $client->torrents()->get('/pieceStates', ['hash' => $hash]);

                if (! $response->isSuccess()) {
                    throw new \Exception('无法获取种子分片状态: '.implode(', ', $response->getErrors()));
                }

                $states = json_decode($response->getRawResponse(), true);

                if (! is_array($states)) {
                    throw new \Exception('分片状态响应不是有效 JSON 数组');
                }

                $allPieces = [];
                foreach (array_values($states) as $index => $state) {
                    $code = (int) $state;
                    $allPieces[] = [
                        'index' => $index,
                        'state' => $code,
                        'state_description' => QbittorrentFormatter::pieceState($code),
                        'downloaded' => $code === 2,
                    ];
                }

                $counts = [
                    'not_downloaded' => count(array_filter($allPieces, static fn (array $p): bool => $p['state'] === 0)),
                    'downloading' => count(array_filter($allPieces, static fn (array $p): bool => $p['state'] === 1)),
                    'already_downloaded' => count(array_filter($allPieces, static fn (array $p): bool => $p['state'] === 2)),
                ];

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
                    'piece_state_counts' => $counts,
                    'downloaded_pieces' => $counts['already_downloaded'],
                    'downloaded_percentage' => $totalPieces > 0 ? round($counts['already_downloaded'] / $totalPieces * 100, 2).'%' : '0%',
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
            Log::error('获取种子分片状态失败', [
                'hash' => $hash,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return Response::error('获取种子分片状态失败: '.$e->getMessage());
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
                ->description('要查询分片状态的种子哈希值（40位十六进制字符）')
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
