<?php

namespace App\Services\Mcp\Tools\Support;

/**
 * qBittorrent 输出格式化与枚举归一化。
 *
 * 集中放三件以前散落在 12 个 Tool 里、并且各自写错的三类逻辑：
 * 1. 数值格式化（字节 / 速度 / 时长 / 时间戳 / 进度百分比）
 * 2. 枚举到中文描述（tracker 状态、文件优先级、分片状态）
 * 3. 从 qBittorrent 响应里取值的口径修正（-1 表示不限制、progress 是 0..1 小数）
 *
 * 枚举取值一律以 qbit_wiki/WebUI-API-(qBittorrent-5.0).md 为准。
 */
final class QbittorrentFormatter
{
    /**
     * 字节数转可读字符串。
     *
     * 接受负数与浮点（qBittorrent 里 -1 常表示不限制），负值统一返回 0 B，
     * 避免历史实现里 `$bytes >= 1024` 对负数不生效、把 -1 原样打印成 "-1 B"。
     */
    public static function bytes(int|float|null $bytes): string
    {
        $value = (float) ($bytes ?? 0);

        if ($value <= 0) {
            return '0 B';
        }

        $units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
        $unit = 0;

        while ($value >= 1024 && $unit < count($units) - 1) {
            $value /= 1024;
            $unit++;
        }

        return round($value, 2).' '.$units[$unit];
    }

    /**
     * 速度限制（字节/秒）转可读字符串：小于等于 0 表示不限制。
     *
     * 注意 qBittorrent 用 -1 与 0 都表示「不限制」（部分字段 -1，部分字段 0），
     * 因此这里用 `<= 0` 判定，而不是只判 `=== 0`。
     */
    public static function speedLimit(int|float|null $bytesPerSecond): string
    {
        $value = (float) ($bytesPerSecond ?? 0);

        return $value > 0 ? self::bytes($value).'/s' : '无限制';
    }

    /**
     * 实时速度（字节/秒）转可读字符串：0 就是 0 B/s，不能显示成「无限制」。
     */
    public static function speed(int|float|null $bytesPerSecond): string
    {
        return self::bytes(max(0, (float) ($bytesPerSecond ?? 0))).'/s';
    }

    /**
     * 秒数转中文时长；负数/未知返回「未知」。
     */
    public static function duration(int|float|null $seconds): string
    {
        $value = (int) ($seconds ?? 0);

        if ($value < 0) {
            return '未知';
        }

        if ($value < 60) {
            return $value.'秒';
        }

        $parts = [];
        $days = intdiv($value, 86400);
        $hours = intdiv($value % 86400, 3600);
        $minutes = intdiv($value % 3600, 60);
        $secs = $value % 60;

        if ($days > 0) {
            $parts[] = $days.'天';
        }
        if ($hours > 0) {
            $parts[] = $hours.'小时';
        }
        if ($minutes > 0) {
            $parts[] = $minutes.'分钟';
        }
        if ($secs > 0 && $days === 0) {
            $parts[] = $secs.'秒';
        }

        return implode(' ', $parts) ?: '小于1分钟';
    }

    /**
     * Unix 时间戳转可读时间；0 / -1 视为「未知」。
     *
     * qBittorrent 用 -1 表示「未完成 / 不适用」，历史实现直接把它当成 1970 年输出。
     *
     * 输出 ISO 8601（带 +00:00 偏移），因为本应用 config/app.php 的时区是 UTC：
     * 只给 "Y-m-d H:i:s" 时，用户会以为是本地时间，实际差 8 小时且无从察觉。
     * 需要别的格式时显式传 $format 并自行约定时区。
     */
    public static function timestamp(int|float|null $timestamp, string $format = DATE_ATOM): ?string
    {
        $value = (int) ($timestamp ?? 0);

        if ($value <= 0) {
            return null;
        }

        return date($format, $value);
    }

    /**
     * 进度小数（0..1）转百分比字符串，如 0.1898 → "18.98%"。
     *
     * 全仓库 qBittorrent 的 progress 字段一律是 0..1 小数（/torrents/info、
     * /torrents/files、peer progress 都是），不存在「百分数」口径。
     */
    public static function percent(int|float|null $fraction, int $precision = 2): string
    {
        $value = (float) ($fraction ?? 0);

        return round($value * 100, $precision).'%';
    }

    /**
     * 归一化为 0..1 的进度小数：兼容上游偶尔回传百分数（>1）的情况。
     */
    public static function normalizeFraction(int|float|null $progress): float
    {
        $value = (float) ($progress ?? 0);

        if ($value > 1) {
            $value /= 100;
        }

        return max(0.0, min(1.0, $value));
    }

    /**
     * Tracker 状态码转中文。取值见 WebUI-API 5.0：
     * 0 已禁用（DHT/PeX/LSD 使用） / 1 尚未联系 / 2 正常工作 / 3 正在更新 / 4 已联系但不可用。
     */
    public static function trackerStatus(int|string|null $status): string
    {
        return match ((int) $status) {
            0 => '已禁用（DHT/PeX/LSD 等特殊项）',
            1 => '尚未联系',
            2 => '正常工作',
            3 => '正在更新',
            4 => '已联系但不可用',
            default => '未知状态',
        };
    }

    /**
     * 文件优先级转中文：0 不下载 / 1 普通 / 6 高 / 7 最高。
     */
    public static function filePriority(int|string|null $priority): string
    {
        return match ((int) $priority) {
            0 => '不下载',
            1 => '普通优先级',
            6 => '高优先级',
            7 => '最高优先级',
            default => '优先级 '.(int) $priority,
        };
    }

    /**
     * 分片状态码转中文：0 未下载 / 1 下载中 / 2 已下载。
     *
     * 注意：判断「是否已下载」必须用 2，历史实现错写成 1（把下载中当成已下载），
     * 导致 downloaded_pieces 恒为 0。
     */
    public static function pieceState(int|string|null $state): string
    {
        return match ((int) $state) {
            0 => '未下载',
            1 => '下载中',
            2 => '已下载',
            default => '未知状态',
        };
    }

    /**
     * 解析 /sync/torrentPeers 的 flags 字段。
     *
     * qBittorrent 5.x 回传的是形如 "D U H X P" 的字母串，并附带 flags_desc
     * （中文图例，一行一条 "D = 您：期待下载╱他：同意上传"）。老版本可能回传
     * 整数位掩码。这里两种都接住，绝不把 "D U H X P" 当整数强转成 0。
     *
     * @return array{raw: string|int|null, codes: array<int, string>, descriptions: array<int, array{code: string, description: string}>}
     */
    public static function decodePeerFlags(mixed $flags, ?string $flagsDesc = null): array
    {
        $result = [
            'raw' => is_string($flags) || is_int($flags) ? $flags : null,
            'codes' => [],
            'descriptions' => [],
        ];

        if (is_int($flags)) {
            $result['codes'] = self::decodeLegacyPeerFlagBits($flags);

            return $result;
        }

        if (! is_string($flags) || trim($flags) === '') {
            return $result;
        }

        $result['codes'] = array_values(array_filter(preg_split('/\s+/', trim($flags)) ?: []));

        if ($flagsDesc === null || trim($flagsDesc) === '') {
            return $result;
        }

        foreach (preg_split('/\r\n|\r|\n/', $flagsDesc) ?: [] as $line) {
            $line = trim($line);

            if ($line === '' || ! str_contains($line, '=')) {
                continue;
            }

            [$code, $description] = array_map('trim', explode('=', $line, 2));

            if ($code === '') {
                continue;
            }

            $result['descriptions'][] = [
                'code' => $code,
                'description' => $description,
            ];
        }

        return $result;
    }

    /**
     * 老版本整数位掩码解码（仅在服务端回传整数时使用）。
     *
     * @return array<int, string>
     */
    private static function decodeLegacyPeerFlagBits(int $bits): array
    {
        $known = [
            0x01 => 'choked',
            0x02 => 'interesting',
            0x04 => 'on_parole',
            0x08 => 'remote_interested',
            0x10 => 'remote_choked',
            0x20 => 'supports_extensions',
            0x40 => 'local_connection',
        ];

        $codes = [];

        foreach ($known as $bit => $name) {
            if (($bits & $bit) !== 0) {
                $codes[] = $name;
            }
        }

        return $codes;
    }
}
