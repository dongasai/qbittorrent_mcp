<?php

namespace App\Services\Mcp\Tools\Support;

use PhpQbittorrent\Client;

/**
 * 写操作类工具（暂停 / 恢复 / 删除 / 文件优先级）共用的解析与核对逻辑。
 *
 * 几条实测得来、必须遵守的 qBittorrent 行为：
 * 1. `/torrents/stop|start|delete` 对**不存在的 hash** 也返回 200，不会报错。
 *    所以「请求成功」不等于「操作生效」，必须回读状态核对。
 * 2. `/torrents/delete` 的 `deleteFiles` 只有 `true` 与「其它值」两种语义
 *    （其它值等于不删数据），必须显式传字符串 `true`/`false`。
 * 3. `/torrents/filePrio` 只接受 priority ∈ {0,1,6,7}，非法值 400「优先级无效」，
 *    文件 id 不存在 409「文件 ID 无效」。这里先在本地校验，给出可读错误。
 */
final class TorrentActionSupport
{
    /**
     * 合法的文件优先级（qBittorrent 5.x）：0 不下载 / 1 普通 / 6 高 / 7 最高。
     *
     * @var array<int, string>
     */
    public const FILE_PRIORITIES = [
        0 => '不下载',
        1 => '普通优先级',
        6 => '高优先级',
        7 => '最高优先级',
    ];

    /**
     * 解析 hashes 参数：`all` 保持原样，否则按 `|` 拆成非空哈希数组。
     *
     * @return array{all: bool, hashes: array<int, string>}
     */
    public static function parseHashes(string $hashes): array
    {
        $trimmed = trim($hashes);

        if (strtolower($trimmed) === 'all') {
            return ['all' => true, 'hashes' => []];
        }

        $list = array_values(array_filter(
            array_map('trim', explode('|', $trimmed)),
            static fn (string $hash): bool => $hash !== ''
        ));

        return ['all' => false, 'hashes' => $list];
    }

    /**
     * 校验哈希格式（40 位十六进制）。
     *
     * @param  array<int, string>  $hashes
     */
    public static function invalidHashes(array $hashes): array
    {
        return array_values(array_filter(
            $hashes,
            static fn (string $hash): bool => preg_match('/^[a-fA-F0-9]{40}$/', $hash) !== 1
        ));
    }

    /**
     * 读取这批种子的现场快照（hash => 精简状态行）。
     *
     * 用 `hashes` 过滤只取需要的行，避免拉 48 MB 的全量列表。
     *
     * @param  array<int, string>  $hashes
     * @return array<string, array{hash: string, name: string, state: string, progress_percentage: string, finished: bool}>
     */
    public static function snapshot(Client $client, array $hashes): array
    {
        if ($hashes === []) {
            return [];
        }

        $response = $client->torrents()->get('/info', ['hashes' => implode('|', $hashes)]);

        if (! $response->isSuccess()) {
            return [];
        }

        $rows = json_decode($response->getRawResponse(), true);
        $snapshot = [];

        foreach ((array) $rows as $row) {
            $hash = strtolower((string) ($row['hash'] ?? ''));

            if ($hash === '') {
                continue;
            }

            $snapshot[$hash] = [
                'hash' => $hash,
                'name' => (string) ($row['name'] ?? ''),
                'state' => (string) ($row['state'] ?? ''),
                'progress_percentage' => QbittorrentFormatter::percent($row['progress'] ?? 0),
                'finished' => TorrentMapper::isFinished((string) ($row['state'] ?? '')),
            ];
        }

        return $snapshot;
    }

    /**
     * 判断某个 state 是否算「已停止」（qBittorrent 用 stopped* 代替旧 paused*）。
     */
    public static function isStoppedState(string $state): bool
    {
        return str_starts_with($state, 'stopped') || str_starts_with($state, 'paused');
    }

    /**
     * 轮询读取状态，直到所有目标 hash 都满足 $tester 或次数用尽。
     *
     * 实测延迟（本实例多次采样）：start 约 300 ms 离开 stopped*；stop 更慢，
     * 约 800 ms 才从 metaDL / downloading 变成 stoppedDL。POST 返回 200 后立刻回读
     * 往往还是旧值，不轮询就会把「已成功」误报成「未生效」。
     * 但实测延迟抖动很大：stop 有时 0.5 s 落地，有时 3.5 s 还没落地。因此默认
     * 24 次 × 250 ms ≈ 6 s 上限；仍未落地时如实返回 `settled=false`，由调用方决定
     * 是否再查一次，绝不把「还没落地」伪装成「失败」。
     *
     * @param  array<int, string>  $hashes
     * @param  callable(string): bool  $tester
     * @return array{snapshot: array<string, array<string, mixed>>, settled: bool}
     */
    public static function pollUntil(Client $client, array $hashes, callable $tester, int $attempts = 24, int $sleepMicros = 250000): array
    {
        $snapshot = [];
        $settled = false;

        for ($attempt = 1; $attempt <= max(1, $attempts); $attempt++) {
            $snapshot = self::snapshot($client, $hashes);

            $settled = $hashes !== [] && count(array_filter(
                $hashes,
                static fn (string $hash): bool => isset($snapshot[strtolower($hash)])
                    && $tester($snapshot[strtolower($hash)]['state'])
            )) === count($hashes);

            if ($settled) {
                break;
            }

            if ($attempt < $attempts) {
                usleep($sleepMicros);
            }
        }

        return ['snapshot' => $snapshot, 'settled' => $settled];
    }

    /**
     * 校验文件优先级，返回 null 表示合法，否则返回错误文案。
     */
    public static function validatePriority(int $priority): ?string
    {
        if (array_key_exists($priority, self::FILE_PRIORITIES)) {
            return null;
        }

        return sprintf(
            'priority 只能是 %s，收到 %d',
            implode(' / ', array_keys(self::FILE_PRIORITIES)),
            $priority
        );
    }
}
