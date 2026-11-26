<?php

namespace App\Http\Controllers;

use App\Services\QbittorrentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use PhpQbittorrent\Enum\TorrentState;
use PhpQbittorrent\Request\Application\GetBuildInfoRequest;
use PhpQbittorrent\Request\Application\GetVersionRequest;
use PhpQbittorrent\Request\Application\GetWebApiVersionRequest;
use PhpQbittorrent\Request\Transfer\GetGlobalTransferInfoRequest;

/**
 * qBittorrent 状态总览（只读）。
 *
 * 只调用 qBittorrent 的 GET 端点（app/version、app/webapiVersion、app/buildInfo、
 * transfer/info、torrents/info），不做任何写操作。
 *
 * 注意：torrents/info 会返回全部种子。实测 4051 个种子约 46MB JSON、
 * 仅 json_decode 峰值就 118MB，因此这里**不走**客户端的对象化列表
 * （它会为每个种子构造 TorrentInfo 对象，内存翻倍），改为直接解析原始 JSON。
 */
class QbittorrentStatusController extends Controller
{
    /**
     * 首页：状态看板。
     *
     * @return \Illuminate\View\View
     */
    public function index()
    {
        return view('qbit-status', [
            'data' => $this->collect(),
        ]);
    }

    /**
     * JSON 版本，便于外部探针（GET /status.json）。
     */
    public function json(): JsonResponse
    {
        return response()->json($this->collect());
    }

    /**
     * 采集一次完整快照。
     *
     * 全量 torrents/info 实测约 46MB、解析峰值 118MB、耗时 ~2.4s，
     * 每次都拉一遍会让首页很慢且吃内存，所以结果缓存 10 秒。
     *
     * @return array<string, mixed>
     */
    private function collect(): array
    {
        return Cache::remember('qbit.status.snapshot', 10, fn (): array => $this->fetchSnapshot());
    }

    /**
     * 真正打 qBittorrent 采集一次。
     *
     * @return array<string, mixed>
     */
    private function fetchSnapshot(): array
    {
        $service = QbittorrentService::getInstance();

        $base = [
            'server' => $service->getServerConfig(),
            'fetched_at' => now()->toDateTimeString(),
            'ok' => false,
            'error' => null,
            'app' => null,
            'transfer' => null,
            'stats' => null,
            'torrents' => [],
        ];

        $startedAt = microtime(true);

        try {
            $snapshot = $service->executeWithAuth(function ($client): array {
                $version = $client->application()->getVersion(GetVersionRequest::create());
                $apiVersion = $client->application()->getWebApiVersion(GetWebApiVersionRequest::create());
                $build = $client->application()->getBuildInfo(GetBuildInfoRequest::create());
                $transfer = $client->transfer()->getGlobalTransferInfo(GetGlobalTransferInfoRequest::create());

                // 服务端排序：只要前 30 条，但响应体仍是全部种子（qBittorrent 没有字段裁剪）
                $list = $client->torrents()->get('/info', [
                    'sort' => 'progress',
                    'reverse' => 'true',
                ]);

                $rawTorrents = $list->isSuccess()
                    ? json_decode($list->getRawResponse(), true)
                    : null;

                return [
                    'app' => [
                        'version' => $version->isSuccess() ? $version->getVersion() : null,
                        'api_version' => $apiVersion->isSuccess() ? $apiVersion->getVersion() : null,
                        'build' => $build->isSuccess() ? $build->getBuildInfo() : null,
                    ],
                    'transfer' => $transfer->isSuccess() ? [
                        'download_speed_human' => $transfer->getFormattedDownloadSpeed(),
                        'upload_speed_human' => $transfer->getFormattedUploadSpeed(),
                        'download_limit_human' => $transfer->getFormattedDownloadRateLimit(),
                        'upload_limit_human' => $transfer->getFormattedUploadRateLimit(),
                        'total_downloaded_human' => $transfer->getFormattedDownloadedData(),
                        'total_uploaded_human' => $transfer->getFormattedUploadedData(),
                        'connection_status' => $transfer->getConnectionStatus(),
                        'dht_nodes' => $transfer->getDhtNodes(),
                        'ratio' => $transfer->getTransferRatio(),
                    ] : null,
                    'stats' => is_array($rawTorrents) ? $this->statsFromRaw($rawTorrents) : null,
                    'torrents' => is_array($rawTorrents) ? $this->topFromRaw($rawTorrents) : [],
                ];
            });

            $base['ok'] = true;
            $base['app'] = $snapshot['app'];
            $base['transfer'] = $snapshot['transfer'];
            $base['stats'] = $snapshot['stats'];
            $base['torrents'] = $snapshot['torrents'];
        } catch (\Throwable $e) {
            Log::warning('qBittorrent 状态页采集失败', [
                'error' => $e->getMessage(),
                'base_url' => $base['server']['base_url'] ?? null,
            ]);
            $base['error'] = $e->getMessage();
        } finally {
            $base['elapsed_ms'] = (int) round((microtime(true) - $startedAt) * 1000);
        }

        return $base;
    }

    /**
     * 从原始 torrents/info 数组计算聚合统计。
     *
     * @param  array<int, array<string, mixed>>  $torrents
     * @return array<string, mixed>
     */
    private function statsFromRaw(array $torrents): array
    {
        $stats = [
            'total_count' => count($torrents),
            'total_size' => 0,
            'active_count' => 0,
            'completed_count' => 0,
            'downloading_count' => 0,
            'uploading_count' => 0,
            'paused_count' => 0,
            'stalled_count' => 0,
            'errored_count' => 0,
        ];

        foreach ($torrents as $torrent) {
            $stats['total_size'] += (int) ($torrent['size'] ?? 0);

            $state = TorrentState::fromString((string) ($torrent['state'] ?? 'unknown'));

            if ($state->isActive()) {
                $stats['active_count']++;
            }
            if ($state->isCompleted()) {
                $stats['completed_count']++;
            }
            if ($state->isDownloading()) {
                $stats['downloading_count']++;
            }
            if ($state->isUploading()) {
                $stats['uploading_count']++;
            }
            if ($state->isPaused()) {
                $stats['paused_count']++;
            }
            if (in_array($state, [TorrentState::STALLED_DL, TorrentState::STALLED_UP], true)) {
                $stats['stalled_count']++;
            }
            if ($state->isError()) {
                $stats['errored_count']++;
            }
        }

        return $stats;
    }

    /**
     * 从原始数组里取前 30 条用于表格展示。
     *
     * @param  array<int, array<string, mixed>>  $torrents
     * @return array<int, array<string, mixed>>
     */
    private function topFromRaw(array $torrents): array
    {
        $rows = [];

        foreach (array_slice($torrents, 0, 30) as $torrent) {
            $state = TorrentState::fromString((string) ($torrent['state'] ?? 'unknown'));
            $progress = (float) ($torrent['progress'] ?? 0);

            $rows[] = [
                'name' => (string) ($torrent['name'] ?? ''),
                'hash' => (string) ($torrent['hash'] ?? ''),
                'size' => $this->formatBytes((int) ($torrent['size'] ?? 0)),
                'progress' => number_format($progress * 100, 2).'%',
                'progress_raw' => $progress,
                'state' => $state->value,
                'state_label' => $state->getDisplayName(),
                'state_color' => $state->getColor(),
                'download_speed' => $this->formatBytes((int) ($torrent['dlspeed'] ?? 0)).'/s',
                'upload_speed' => $this->formatBytes((int) ($torrent['upspeed'] ?? 0)).'/s',
                'ratio' => number_format((float) ($torrent['ratio'] ?? 0), 2),
                'seeds' => (int) ($torrent['num_seeds'] ?? 0),
                'leechs' => (int) ($torrent['num_leechs'] ?? 0),
                'category' => (string) ($torrent['category'] ?? ''),
            ];
        }

        return $rows;
    }

    /**
     * 人类可读的字节数。
     */
    private function formatBytes(int $bytes): string
    {
        if ($bytes <= 0) {
            return '0 B';
        }

        $units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
        $power = (int) min(count($units) - 1, floor(log($bytes, 1024)));

        return number_format($bytes / (1024 ** $power), 2).' '.$units[$power];
    }
}
