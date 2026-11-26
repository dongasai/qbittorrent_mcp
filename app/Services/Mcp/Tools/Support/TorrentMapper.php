<?php

namespace App\Services\Mcp\Tools\Support;

/**
 * 把 qBittorrent 原始 `/torrents/info` 行映射成工具输出的统一结构。
 *
 * 关键口径（都以 qBittorrent 5.x 实际响应为准，不要凭 4.x 记忆改名）：
 *   - 速度字段是 dlspeed / upspeed（不是 dl_speed / up_speed）
 *   - dl_limit / up_limit：0 与 -1 都表示「不限制」（不同字段用不同哨兵）
 *   - progress 是 0..1 小数
 *   - completion_on / last_activity 用 -1 表示「未完成 / 不适用」
 */
final class TorrentMapper
{
    /**
     * 单个种子行的归一化输出。
     *
     * @param  array<string, mixed>  $torrent  /torrents/info 的单个元素
     * @return array<string, mixed>
     */
    public static function row(array $torrent): array
    {
        return [
            'hash' => (string) ($torrent['hash'] ?? ''),
            'name' => (string) ($torrent['name'] ?? ''),
            'size' => (int) ($torrent['size'] ?? 0),
            'formatted_size' => QbittorrentFormatter::bytes($torrent['size'] ?? 0),
            'total_size' => (int) ($torrent['total_size'] ?? ($torrent['size'] ?? 0)),
            'formatted_total_size' => QbittorrentFormatter::bytes($torrent['total_size'] ?? ($torrent['size'] ?? 0)),
            'progress' => QbittorrentFormatter::normalizeFraction($torrent['progress'] ?? 0),
            'progress_percentage' => QbittorrentFormatter::percent($torrent['progress'] ?? 0),
            'download_speed' => (int) ($torrent['dlspeed'] ?? 0),
            'formatted_download_speed' => QbittorrentFormatter::speed($torrent['dlspeed'] ?? 0),
            'upload_speed' => (int) ($torrent['upspeed'] ?? 0),
            'formatted_upload_speed' => QbittorrentFormatter::speed($torrent['upspeed'] ?? 0),
            'downloaded' => (int) ($torrent['downloaded'] ?? 0),
            'formatted_downloaded' => QbittorrentFormatter::bytes($torrent['downloaded'] ?? 0),
            'uploaded' => (int) ($torrent['uploaded'] ?? 0),
            'formatted_uploaded' => QbittorrentFormatter::bytes($torrent['uploaded'] ?? 0),
            'ratio' => (float) ($torrent['ratio'] ?? 0),
            'state' => (string) ($torrent['state'] ?? ''),
            'finished' => self::isFinished((string) ($torrent['state'] ?? '')),
            'stalled' => self::isStalled((string) ($torrent['state'] ?? '')),
            'priority' => (int) ($torrent['priority'] ?? 0),
            'eta' => (int) ($torrent['eta'] ?? 0),
            'amount_left' => (int) ($torrent['amount_left'] ?? 0),
            'formatted_amount_left' => QbittorrentFormatter::bytes($torrent['amount_left'] ?? 0),
            'num_seeds' => (int) ($torrent['num_seeds'] ?? 0),
            'num_complete' => (int) ($torrent['num_complete'] ?? 0),
            'num_leechs' => (int) ($torrent['num_leechs'] ?? 0),
            'num_incomplete' => (int) ($torrent['num_incomplete'] ?? 0),
            'category' => (string) ($torrent['category'] ?? ''),
            'tags' => trim((string) ($torrent['tags'] ?? '')),
            'save_path' => (string) ($torrent['save_path'] ?? ''),
            'content_path' => (string) ($torrent['content_path'] ?? ''),
            'added_on' => (int) ($torrent['added_on'] ?? 0),
            'added_time' => QbittorrentFormatter::timestamp($torrent['added_on'] ?? 0),
            'completion_on' => (int) ($torrent['completion_on'] ?? -1),
            'completion_time' => QbittorrentFormatter::timestamp($torrent['completion_on'] ?? 0),
            'last_activity' => (int) ($torrent['last_activity'] ?? 0),
            'last_activity_time' => QbittorrentFormatter::timestamp($torrent['last_activity'] ?? 0),
            'time_active' => (int) ($torrent['time_active'] ?? 0),
            'formatted_time_active' => QbittorrentFormatter::duration($torrent['time_active'] ?? 0),
            'seeding_time' => (int) ($torrent['seeding_time'] ?? 0),
            'formatted_seeding_time' => QbittorrentFormatter::duration($torrent['seeding_time'] ?? 0),
            'tracker' => (string) ($torrent['tracker'] ?? ''),
            'trackers_count' => (int) ($torrent['trackers_count'] ?? 0),
            'is_private' => (bool) ($torrent['private'] ?? false),
            'availability' => (float) ($torrent['availability'] ?? 0),
            'popularity' => (float) ($torrent['popularity'] ?? 0),
            'max_ratio' => (float) ($torrent['max_ratio'] ?? -1),
            'dl_limit' => (int) ($torrent['dl_limit'] ?? 0),
            'formatted_dl_limit' => QbittorrentFormatter::speedLimit($torrent['dl_limit'] ?? 0),
            'up_limit' => (int) ($torrent['up_limit'] ?? 0),
            'formatted_up_limit' => QbittorrentFormatter::speedLimit($torrent['up_limit'] ?? 0),
            'downloaded_session' => (int) ($torrent['downloaded_session'] ?? 0),
            'formatted_downloaded_session' => QbittorrentFormatter::bytes($torrent['downloaded_session'] ?? 0),
            'uploaded_session' => (int) ($torrent['uploaded_session'] ?? 0),
            'formatted_uploaded_session' => QbittorrentFormatter::bytes($torrent['uploaded_session'] ?? 0),
            'force_start' => (bool) ($torrent['force_start'] ?? false),
            'sequential_download' => (bool) ($torrent['seq_dl'] ?? false),
            'first_last_piece_prio' => (bool) ($torrent['f_l_piece_prio'] ?? false),
            'super_seeding' => (bool) ($torrent['super_seeding'] ?? false),
            'auto_tmm' => (bool) ($torrent['auto_tmm'] ?? false),
            'reannounce' => (int) ($torrent['reannounce'] ?? 0),
            'magnet_uri' => (string) ($torrent['magnet_uri'] ?? ''),
        ];
    }

    /**
     * `/torrents/files` 单个文件行。
     *
     * progress 是 0..1 小数（官方文档写 "percentage/100"），不是百分数。
     *
     * @param  array<string, mixed>  $file
     * @return array<string, mixed>
     */
    public static function fileRow(array $file): array
    {
        $progress = QbittorrentFormatter::normalizeFraction($file['progress'] ?? 0);

        return [
            'index' => (int) ($file['index'] ?? 0),
            'name' => (string) ($file['name'] ?? ''),
            'size' => (int) ($file['size'] ?? 0),
            'formatted_size' => QbittorrentFormatter::bytes($file['size'] ?? 0),
            'progress' => $progress,
            'progress_percentage' => QbittorrentFormatter::percent($progress),
            'priority' => (int) ($file['priority'] ?? 1),
            'priority_description' => QbittorrentFormatter::filePriority($file['priority'] ?? 1),
            'is_seed' => (bool) ($file['is_seed'] ?? false),
            'piece_range' => $file['piece_range'] ?? [],
            'availability' => (float) ($file['availability'] ?? 0),
            'path' => dirname((string) ($file['name'] ?? '')),
            'filename' => basename((string) ($file['name'] ?? '')),
        ];
    }

    /**
     * `/torrents/properties` 的归一化输出。
     *
     * 字段名以 qBittorrent 5.x 实际响应为准（pieces_have / pieces_num / peers /
     * peers_total / total_size / is_private），历史实现有一半键名根本不存在，
     * 靠 `?? 0` 静默吞成 0。
     *
     * @param  array<string, mixed>  $properties
     * @return array<string, mixed>
     */
    public static function propertiesRow(array $properties): array
    {
        return [
            'save_path' => (string) ($properties['save_path'] ?? ''),
            'creation_date' => (int) ($properties['creation_date'] ?? 0),
            'creation_time' => QbittorrentFormatter::timestamp($properties['creation_date'] ?? 0),
            'comment' => (string) ($properties['comment'] ?? ''),
            'created_by' => (string) ($properties['created_by'] ?? ''),
            'is_private' => (bool) ($properties['is_private'] ?? false),
            'total_wasted' => (int) ($properties['total_wasted'] ?? 0),
            'formatted_total_wasted' => QbittorrentFormatter::bytes($properties['total_wasted'] ?? 0),
            'total_uploaded' => (int) ($properties['total_uploaded'] ?? 0),
            'formatted_total_uploaded' => QbittorrentFormatter::bytes($properties['total_uploaded'] ?? 0),
            'total_downloaded' => (int) ($properties['total_downloaded'] ?? 0),
            'formatted_total_downloaded' => QbittorrentFormatter::bytes($properties['total_downloaded'] ?? 0),
            'total_size' => (int) ($properties['total_size'] ?? 0),
            'formatted_total_size' => QbittorrentFormatter::bytes($properties['total_size'] ?? 0),
            'up_limit' => (int) ($properties['up_limit'] ?? 0),
            'formatted_up_limit' => QbittorrentFormatter::speedLimit($properties['up_limit'] ?? 0),
            'dl_limit' => (int) ($properties['dl_limit'] ?? 0),
            'formatted_dl_limit' => QbittorrentFormatter::speedLimit($properties['dl_limit'] ?? 0),
            'time_elapsed' => (int) ($properties['time_elapsed'] ?? 0),
            'formatted_time_elapsed' => QbittorrentFormatter::duration($properties['time_elapsed'] ?? 0),
            'seeding_time' => (int) ($properties['seeding_time'] ?? 0),
            'formatted_seeding_time' => QbittorrentFormatter::duration($properties['seeding_time'] ?? 0),
            'nb_connections' => (int) ($properties['nb_connections'] ?? 0),
            'nb_connections_limit' => (int) ($properties['nb_connections_limit'] ?? 0),
            'peers' => (int) ($properties['peers'] ?? 0),
            'peers_total' => (int) ($properties['peers_total'] ?? 0),
            'seeds' => (int) ($properties['seeds'] ?? 0),
            'seeds_total' => (int) ($properties['seeds_total'] ?? 0),
            'share_ratio' => (float) ($properties['share_ratio'] ?? 0),
            'addition_date' => (int) ($properties['addition_date'] ?? 0),
            'addition_time' => QbittorrentFormatter::timestamp($properties['addition_date'] ?? 0),
            'completion_date' => (int) ($properties['completion_date'] ?? -1),
            'completion_time' => QbittorrentFormatter::timestamp($properties['completion_date'] ?? 0),
            'piece_size' => (int) ($properties['piece_size'] ?? 0),
            'formatted_piece_size' => QbittorrentFormatter::bytes($properties['piece_size'] ?? 0),
            'pieces_have' => (int) ($properties['pieces_have'] ?? 0),
            'pieces_num' => (int) ($properties['pieces_num'] ?? 0),
            'progress' => QbittorrentFormatter::normalizeFraction($properties['progress'] ?? 0),
            'progress_percentage' => QbittorrentFormatter::percent($properties['progress'] ?? 0),
            'has_metadata' => (bool) ($properties['has_metadata'] ?? false),
            'infohash_v1' => (string) ($properties['infohash_v1'] ?? ''),
            'infohash_v2' => (string) ($properties['infohash_v2'] ?? ''),
        ];
    }

    /**
     * `/sync/torrentPeers` 的单个 peer（map 里 key 是 "ip:port"）。
     *
     * @param  array<string, mixed>  $peer
     * @return array<string, mixed>
     */
    public static function peerRow(string $address, array $peer): array
    {
        [$ip, $port] = self::splitHostPort($address);
        $progress = QbittorrentFormatter::normalizeFraction($peer['progress'] ?? 0);

        $flags = QbittorrentFormatter::decodePeerFlags(
            $peer['flags'] ?? null,
            is_string($peer['flags_desc'] ?? null) ? $peer['flags_desc'] : null
        );

        return [
            'address' => $address,
            'ip' => (string) ($peer['ip'] ?? $ip),
            'port' => (int) ($peer['port'] ?? $port),
            'client' => (string) ($peer['client'] ?? ''),
            'connection' => (string) ($peer['connection'] ?? ''),
            'country' => (string) ($peer['country'] ?? ''),
            'country_code' => (string) ($peer['country_code'] ?? ''),
            'progress' => $progress,
            'progress_percentage' => QbittorrentFormatter::percent($progress),
            'download_speed' => (int) ($peer['dl_speed'] ?? 0),
            'formatted_download_speed' => QbittorrentFormatter::speed($peer['dl_speed'] ?? 0),
            'upload_speed' => (int) ($peer['up_speed'] ?? 0),
            'formatted_upload_speed' => QbittorrentFormatter::speed($peer['up_speed'] ?? 0),
            'downloaded' => (int) ($peer['downloaded'] ?? 0),
            'formatted_downloaded' => QbittorrentFormatter::bytes($peer['downloaded'] ?? 0),
            'uploaded' => (int) ($peer['uploaded'] ?? 0),
            'formatted_uploaded' => QbittorrentFormatter::bytes($peer['uploaded'] ?? 0),
            'flags' => $flags,
            'relevance' => (float) ($peer['relevance'] ?? 0),
            'files' => (string) ($peer['files'] ?? ''),
        ];
    }

    /**
     * 拆分 "ip:port"，IPv6 形如 "[::1]:6881" 也能拆。
     *
     * @return array{0: string, 1: int}
     */
    private static function splitHostPort(string $address): array
    {
        if (preg_match('/^\[([^\]]+)\]:(\d+)$/', $address, $matches) === 1) {
            return [$matches[1], (int) $matches[2]];
        }

        if (substr_count($address, ':') === 1) {
            [$host, $port] = explode(':', $address, 2);

            return [$host, (int) $port];
        }

        return [$address, 0];
    }

    /**
     * 读取某几个文件的优先级快照（用于写操作前后核对）。
     *
     * @param  array<int, int>  $indexes
     * @return array<int, array{name: string, priority: int, priority_description: string}>
     */
    public static function filePriorityMap(\PhpQbittorrent\Client $client, string $hash, array $indexes): array
    {
        $response = $client->torrents()->get('/files', ['hash' => $hash]);

        if (! $response->isSuccess()) {
            return [];
        }

        $files = json_decode($response->getRawResponse(), true);
        $map = [];

        foreach ((array) $files as $file) {
            $index = (int) ($file['index'] ?? -1);

            if ($index < 0 || ! in_array($index, $indexes, true)) {
                continue;
            }

            $priority = (int) ($file['priority'] ?? 1);

            $map[$index] = [
                'name' => (string) ($file['name'] ?? ''),
                'priority' => $priority,
                'priority_description' => QbittorrentFormatter::filePriority($priority),
            ];
        }

        return $map;
    }

    /**
     * state 是否属于「已完成」的一族。
     *
     * qBittorrent 5.x 在本实例实测出现过的完成态：uploading / stalledUP /
     * stoppedUP（5.x 用 stoppedUP 取代旧的 pausedUP）/ pausedUP / queuedUP /
     * forcedUP / checkingUP，外加历史上的 completed。
     *
     * 历史实现只认 completed 与 stalled_uploading —— 后者根本不是 5.x 的 state
     * 取值，所以 731 个 stoppedUP 种子全被标成 finished=false。
     */
    public static function isFinished(string $state): bool
    {
        return in_array($state, [
            'uploading',
            'stalledUP',
            'stoppedUP',
            'pausedUP',
            'queuedUP',
            'forcedUP',
            'checkingUP',
            'completed',
        ], true);
    }

    /**
     * state 是否属于停滞一族（stalled 前缀）。
     */
    public static function isStalled(string $state): bool
    {
        return str_starts_with($state, 'stalled');
    }
}
