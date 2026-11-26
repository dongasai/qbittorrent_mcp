<?php

namespace App\Services\Mcp\Tools;

use App\Services\Mcp\Tools\Support\TorrentMapper;
use App\Services\QbittorrentService;
use Illuminate\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * qBittorrent 种子属性工具
 *
 * 组合三份数据：/torrents/info（单条）、/torrents/properties、/torrents/files，
 * 给出「基本信息 + 网络 + 存储 + 时间 + 文件列表」的完整视图。
 *
 * 参数：
 * - hash - 种子 SHA1 哈希（必需）
 * - include_files - 是否返回文件列表，默认 true
 *
 * 两个历史 bug 在这里被修掉：
 * 1. hash 用 `===` 和 Illuminate\Support\Stringable 比较，恒为 false，
 *    导致任何 hash 都报「未找到哈希为 xxx 的种子」；
 * 2. 拉全量 /torrents/info（本实例 4051 个种子 / 48 MB）再线性查找，
 *    改为直接带 hashes 过滤只取单条。
 */
#[IsReadOnly]
class GetTorrentPropertiesTool extends Tool
{
    /**
     * The tool's description.
     */
    protected string $description = '获取指定种子的详细属性信息，包括基本信息、网络信息、存储信息、时间信息和文件列表';

    /**
     * The tool's name.
     */
    protected string $name = 'get_torrent_properties';

    /**
     * The tool's title.
     */
    protected string $title = 'Get Torrent Properties';

    /**
     * Get the tool's input schema.
     *
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'hash' => $schema->string('种子的40位哈希值')
                ->description('要查询属性的种子哈希值（40位十六进制字符）')
                ->pattern('^[a-fA-F0-9]{40}$')
                ->required(),
            'include_files' => $schema->boolean('是否附带文件列表')
                ->description('是否附带文件列表，默认 true'),
        ];
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        // Stringable 必须显式转 string，否则下游 === 比较与数组键都会出问题。
        $hash = strtolower((string) $request->string('hash'));
        $includeFiles = $request->boolean('include_files', true);

        try {
            $qbittorrent = QbittorrentService::getInstance();

            $payload = $qbittorrent->executeWithAuth(function ($client) use ($hash, $includeFiles) {
                // 只取这一条，避免拉 48 MB 的全量列表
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

                $properties = $client->torrents()->getTorrentProperties($hash);

                $files = [];
                if ($includeFiles) {
                    foreach ($client->torrents()->getTorrentFiles($hash) as $file) {
                        $files[] = TorrentMapper::fileRow($file);
                    }
                }

                return [
                    'torrent_info' => TorrentMapper::row($torrent),
                    'properties' => TorrentMapper::propertiesRow($properties),
                    'files' => $files,
                    'file_count' => count($files),
                    'connection_info' => [
                        'server_url' => QbittorrentService::getInstance()->getServerConfig()['base_url'] ?? 'unknown',
                        'username' => QbittorrentService::getInstance()->getServerConfig()['username'] ?? 'unknown',
                        'connected' => QbittorrentService::getInstance()->getServerConfig()['connected'] ?? false,
                    ],
                ];
            });

            return Response::text(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        } catch (\Exception $e) {
            Log::error('获取种子属性失败', [
                'hash' => $hash,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return Response::error('获取种子属性失败: '.$e->getMessage());
        }
    }
}
