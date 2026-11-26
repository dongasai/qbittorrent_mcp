<?php

namespace App\Services\Mcp\Tools;

use App\Services\Mcp\Tools\Support\TorrentActionSupport;
use App\Services\QbittorrentService;
use Illuminate\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

/**
 * qBittorrent 暂停种子工具
 *
 * 端点：`POST /api/v2/torrents/stop`（`hashes` 用 `|` 分隔，或 `all`）。
 *
 * 这是**写操作**，因此不带 `#[IsReadOnly]`，并显式标 `#[IsIdempotent]`。
 *
 * 一个必须绕开的坑：`/torrents/stop` 对不存在的 hash 也返回 200，
 * 所以「HTTP 成功」不能当成「操作生效」。这里在调用前后各读一次现场状态，
 * 把「请求是否成功」与「状态是否真的变了」分开报告。
 */
#[IsIdempotent]
class PauseTorrentsTool extends Tool
{
    /**
     * The tool's description.
     */
    protected string $description = '暂停（停止）指定种子；支持单个、多个（| 分隔）或 all。会回读状态确认是否真的已暂停';

    /**
     * The tool's name.
     */
    protected string $name = 'pause_torrents';

    /**
     * The tool's title.
     */
    protected string $title = 'Pause Torrents';

    /**
     * Get the tool's input schema.
     *
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'hashes' => $schema->string('种子哈希')
                ->description('要暂停的种子哈希，多个用 | 分隔，或传 all 表示全部')
                ->required(),
        ];
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $hashes = (string) $request->string('hashes');
        $parsed = TorrentActionSupport::parseHashes($hashes);

        if (! $parsed['all']) {
            if ($parsed['hashes'] === []) {
                return Response::error('pause_torrents 失败: hashes 不能为空（单个哈希、多个用 | 分隔，或 all）');
            }

            $invalid = TorrentActionSupport::invalidHashes($parsed['hashes']);

            if ($invalid !== []) {
                return Response::error('pause_torrents 失败: 以下哈希不是合法的 40 位 SHA1: '.implode(', ', $invalid));
            }
        }

        try {
            $qbittorrent = QbittorrentService::getInstance();

            $payload = $qbittorrent->executeWithAuth(function ($client) use ($qbittorrent, $parsed) {
                $before = $parsed['all'] ? [] : TorrentActionSupport::snapshot($client, $parsed['hashes']);

                $response = $client->torrents()->post('/stop', ['hashes' => $parsed['all'] ? 'all' : implode('|', $parsed['hashes'])]);

                if (! $response->isSuccess()) {
                    throw new \Exception('暂停请求失败: HTTP '.$response->getStatusCode().' '.$response->getRawResponse());
                }

                // stop 是异步的：POST 返回后状态要再过一小会儿才落地，必须轮询
                $polled = $parsed['all'] ? ['snapshot' => [], 'settled' => true] : TorrentActionSupport::pollUntil(
                    $client,
                    $parsed['hashes'],
                    static fn (string $state): bool => TorrentActionSupport::isStoppedState($state)
                );
                $after = $polled['snapshot'];

                $results = [];

                foreach ($parsed['hashes'] as $hash) {
                    $lower = strtolower($hash);
                    $exists = isset($before[$lower]);
                    $stateAfter = $after[$lower]['state'] ?? null;

                    $results[] = [
                        'hash' => $lower,
                        'name' => $before[$lower]['name'] ?? ($after[$lower]['name'] ?? ''),
                        'found' => $exists,
                        'state_before' => $before[$lower]['state'] ?? null,
                        'state_after' => $stateAfter,
                        'stopped' => $stateAfter !== null && TorrentActionSupport::isStoppedState($stateAfter),
                        'progress_percentage' => $after[$lower]['progress_percentage'] ?? ($before[$lower]['progress_percentage'] ?? null),
                    ];
                }

                return [
                    'success' => true,
                    'action' => 'stop',
                    'request' => $parsed['all'] ? 'all' : implode('|', $parsed['hashes']),
                    'torrent_count' => count($results),
                    'stopped_count' => count(array_filter($results, static fn (array $r): bool => $r['stopped'])),
                    'all_settled' => $parsed['all'] ? null : $polled['settled'],
                    'not_found_count' => count(array_filter($results, static fn (array $r): bool => ! $r['found'])),
                    'results' => $results,
                    'note' => 'qBittorrent 对不存在的哈希也会返回 200；请以每项的 stopped 字段为准',
                    'connection_info' => [
                        'server_url' => $qbittorrent->getServerConfig()['base_url'] ?? 'unknown',
                        'username' => $qbittorrent->getServerConfig()['username'] ?? 'unknown',
                        'connected' => $qbittorrent->getServerConfig()['connected'] ?? false,
                    ],
                ];
            });

            return Response::text(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        } catch (\Exception $e) {
            Log::error('暂停种子失败', [
                'hashes' => $hashes,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return Response::error('暂停种子失败: '.$e->getMessage());
        }
    }
}
