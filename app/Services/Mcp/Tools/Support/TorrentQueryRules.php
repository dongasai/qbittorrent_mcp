<?php

namespace App\Services\Mcp\Tools\Support;

/**
 * `/torrents/info` 的枚举与字段校验。
 *
 * 为什么要本地校验（都是实测出来的）：
 * - 非法 `sort` 会让 qBittorrent 返回 HTTP 400 与一句非 JSON 的「"sort" 参数无效」，
 *   经客户端包装后变成难以定位的错误字符串；
 * - 非法 `filter` 更糟：qBittorrent **静默忽略**它并返回全部 4000+ 条种子，
 *   调用方会以为过滤生效了。所以必须在这里先拦下来。
 */
final class TorrentQueryRules
{
    /**
     * 合法的 filter 取值（WebUI-API 5.0）。
     *
     * @var array<int, string>
     */
    public const FILTERS = [
        'all',
        'downloading',
        'seeding',
        'completed',
        'stopped',
        'active',
        'inactive',
        'running',
        'stalled',
        'stalled_uploading',
        'stalled_downloading',
        'errored',
    ];

    /**
     * 实测可排序的字段（逐个用 asc/desc 首条对比验证过）。
     *
     * @var array<int, string>
     */
    public const SORT_FIELDS = [
        'name',
        'size',
        'total_size',
        'progress',
        'dlspeed',
        'upspeed',
        'added_on',
        'completion_on',
        'last_activity',
        'time_active',
        'seeding_time',
        'ratio',
        'num_seeds',
        'num_complete',
        'num_leechs',
        'num_incomplete',
        'eta',
        'state',
        'category',
        'tags',
        'save_path',
        'priority',
        'availability',
        'popularity',
        'trackers_count',
        'downloaded',
        'uploaded',
        'amount_left',
    ];

    /**
     * 文件列表（`/torrents/files`）允许排序的字段。
     *
     * 只放 `TorrentMapper::fileRow()` 真正输出的键，避免用户排序一个
     * 输出里根本不存在的字段却得到「没报错但顺序不变」的假成功。
     *
     * @var array<int, string>
     */
    public const FILE_SORT_FIELDS = [
        'index',
        'name',
        'size',
        'progress',
        'priority',
        'availability',
        'path',
        'filename',
    ];

    /**
     * 文件列表的默认排序：按大小从大到小（清理场景第一眼要看大文件）。
     */
    public const FILE_DEFAULT_SORT = 'size';

    /**
     * 解析文件列表的排序参数，把「没传」和「显式传」区分开。
     *
     * - `sort` 与 `reverse` 都没传 → `size` 降序（默认「文件从大到小」）
     * - 只传了 `sort` → 该字段升序（保持显式调用方的直觉，不偷偷反过来）
     * - 传了 `reverse` → 以传入值为准
     * - `sort=index` + `reverse=false` 可回到种子内原始文件顺序
     *
     * @return array{sort: string, reverse: bool, defaulted: bool}
     */
    public static function resolveFileSort(?string $sort, ?bool $reverse): array
    {
        $sortProvided = $sort !== null && trim($sort) !== '';
        $sortField = $sortProvided ? strtolower(trim($sort)) : self::FILE_DEFAULT_SORT;

        if ($reverse !== null) {
            $reverseValue = $reverse;
        } else {
            $reverseValue = ! $sortProvided;
        }

        return [
            'sort' => $sortField,
            'reverse' => $reverseValue,
            'defaulted' => ! $sortProvided && $reverse === null,
        ];
    }

    /**
     * 校验 filter，返回 null 表示合法。
     */
    public static function validateFilter(string $filter): ?string
    {
        if (in_array(strtolower($filter), self::FILTERS, true)) {
            return null;
        }

        return sprintf(
            'filter 只能是 %s，收到「%s」。注意非法 filter 会被 qBittorrent 静默忽略并返回全量列表',
            implode(' / ', self::FILTERS),
            $filter
        );
    }

    /**
     * 按种子名做本地关键字匹配。
     *
     * 为什么必须本地匹配：`/torrents/info` 的 `?name=` 参数**不生效**（实测带上它
     * 依旧返回全部 4172 条），上游没有按名字检索的能力，只能在拿到全量后自己筛。
     *
     * 规则：多个空格分隔的关键字取「与」（全部命中才算）；大小写不敏感，
     * 用 stripos 做字节级匹配——中文不受影响，只有 ASCII 大小写被折叠。
     *
     * @param  string  $name  种子名
     * @param  string  $keyword  调用方传入的关键字，可能含多个词
     */
    public static function matchName(string $name, string $keyword): bool
    {
        $needles = preg_split('/\s+/u', trim($keyword), -1, PREG_SPLIT_NO_EMPTY);

        if (! is_array($needles) || $needles === []) {
            return true;
        }

        foreach ($needles as $needle) {
            if (stripos($name, $needle) === false) {
                return false;
            }
        }

        return true;
    }

    /**
     * 本地排序（服务端排序在 name 模式下不可用，因为要先拿全量再过滤）。
     *
     * @param  array<int, array<string, mixed>>  $torrents
     * @return array<int, array<string, mixed>>
     */
    public static function sortRows(array $torrents, string $sort, bool $reverse): array
    {
        if ($sort === '') {
            return $torrents;
        }

        $field = strtolower($sort);

        usort($torrents, static function (array $a, array $b) use ($field): int {
            return self::compareValues($a[$field] ?? null, $b[$field] ?? null);
        });

        return $reverse ? array_reverse($torrents) : $torrents;
    }

    /**
     * 文件列表本地排序。
     *
     * qBittorrent 的 `/torrents/files` **没有排序参数**，返回顺序就是种子内的
     * 文件索引顺序；想按大小/进度看文件必须先拿全量再本地排，然后才能分页
     * （否则会先被 offset 截断再排序，等于随机取样）。
     *
     * @param  array<int, array<string, mixed>>  $files
     * @return array<int, array<string, mixed>>
     */
    public static function sortFiles(array $files, string $sort, bool $reverse): array
    {
        if ($sort === '') {
            return $files;
        }

        $field = strtolower($sort);

        usort($files, static function (array $a, array $b) use ($field): int {
            return self::compareValues($a[$field] ?? null, $b[$field] ?? null);
        });

        return $reverse ? array_reverse($files) : $files;
    }

    /**
     * 校验文件列表 sort 字段，返回 null 表示合法。
     */
    public static function validateFileSort(string $sort): ?string
    {
        if ($sort === '') {
            return null;
        }

        if (in_array(strtolower($sort), self::FILE_SORT_FIELDS, true)) {
            return null;
        }

        return sprintf(
            'sort 只能是 %s，收到「%s」',
            implode(' / ', self::FILE_SORT_FIELDS),
            $sort
        );
    }

    /**
     * 数字按大小、其余按字节序比较（与 `sortRows` 同一口径）。
     *
     * @param  mixed  $left
     * @param  mixed  $right
     */
    private static function compareValues($left, $right): int
    {
        if (is_numeric($left) && is_numeric($right)) {
            return ((float) $left) <=> ((float) $right);
        }

        return strcmp((string) $left, (string) $right);
    }

    /**
     * 校验 sort 字段，返回 null 表示合法。
     */
    public static function validateSort(string $sort): ?string
    {
        if ($sort === '') {
            return null;
        }

        if (in_array(strtolower($sort), self::SORT_FIELDS, true)) {
            return null;
        }

        return sprintf(
            'sort 只能是 %s，收到「%s」',
            implode(' / ', self::SORT_FIELDS),
            $sort
        );
    }
}
