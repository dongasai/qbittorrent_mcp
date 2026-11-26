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
 * qBittorrent 获取全局速度限制工具
 *
 * 数据源：`/api/v2/transfer/info` 的 dl_rate_limit / up_rate_limit（字节/秒，
 * 0 或 -1 都表示不限制）。
 */
#[IsReadOnly]
#[IsIdempotent]
class GetGlobalLimitsTool extends Tool
{
    /**
     * The tool's description.
     */
    protected string $description = '获取 qBittorrent 全局上传和下载速度限制，返回原始值、格式化值和限制级别';

    /**
     * The tool's name.
     */
    protected string $name = 'get_global_limits';

    /**
     * The tool's title.
     */
    protected string $title = 'Get Global Speed Limits';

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
        try {
            $qbittorrent = QbittorrentService::getInstance();

            $payload = $qbittorrent->executeWithAuth(function ($client) use ($qbittorrent) {
                $transferInfoRequest = \PhpQbittorrent\Request\Transfer\GetGlobalTransferInfoRequest::create();
                $transferInfoResponse = $client->transfer()->getGlobalTransferInfo($transferInfoRequest);

                if (! $transferInfoResponse->isSuccess()) {
                    throw new \Exception('无法获取全局传输信息: '.implode(', ', $transferInfoResponse->getErrors()));
                }

                $transferData = $transferInfoResponse->getData();
                $downloadLimit = (int) ($transferData['dl_rate_limit'] ?? 0);
                $uploadLimit = (int) ($transferData['up_rate_limit'] ?? 0);

                return [
                    'success' => true,
                    'limits' => [
                        'download' => [
                            'raw_limit' => $downloadLimit,
                            // qBittorrent 用 0 与 -1 都表示不限制，必须用 > 0 判定
                            'is_limited' => $downloadLimit > 0,
                            'formatted_limit' => QbittorrentFormatter::speedLimit($downloadLimit),
                            'limit_level' => $this->limitLevel($downloadLimit),
                        ],
                        'upload' => [
                            'raw_limit' => $uploadLimit,
                            'is_limited' => $uploadLimit > 0,
                            'formatted_limit' => QbittorrentFormatter::speedLimit($uploadLimit),
                            'limit_level' => $this->limitLevel($uploadLimit),
                        ],
                        'summary' => [
                            'has_any_limit' => $downloadLimit > 0 || $uploadLimit > 0,
                            'both_limited' => $downloadLimit > 0 && $uploadLimit > 0,
                            'both_unlimited' => $downloadLimit <= 0 && $uploadLimit <= 0,
                        ],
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
            Log::error('获取全局速度限制失败', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return Response::error('获取全局速度限制失败: '.$e->getMessage());
        }
    }

    /**
     * 根据限制值给出档位描述。
     */
    private function limitLevel(int $limit): string
    {
        if ($limit <= 0) {
            return '无限制';
        }

        if ($limit < 1024 * 1024) {
            return '低速限制';
        }

        if ($limit < 10 * 1024 * 1024) {
            return '中速限制';
        }

        return '高速限制';
    }
}
