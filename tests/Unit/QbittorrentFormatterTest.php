<?php

namespace Tests\Unit;

use App\Services\Mcp\Tools\Support\QbittorrentFormatter;
use PHPUnit\Framework\TestCase;

/**
 * 输出格式化与枚举归一化的回归测试。
 *
 * 覆盖历史上真实出过的三类错误：
 * 1. -1 / 0 混用作「不限制」哨兵，导致 -1 B 或「100 KB/s」错位输出
 * 2. tracker 状态码整体错位一格（0 当成正常、4 当成禁用）
 * 3. pieceState 把「下载中(1)」当成「已下载」，downloaded_pieces 恒为 0
 */
class QbittorrentFormatterTest extends TestCase
{
    public function test_bytes_handles_zero_and_negative_sentinels(): void
    {
        $this->assertSame('0 B', QbittorrentFormatter::bytes(0));
        $this->assertSame('0 B', QbittorrentFormatter::bytes(-1));
        $this->assertSame('0 B', QbittorrentFormatter::bytes(null));
        $this->assertSame('1 KB', QbittorrentFormatter::bytes(1024));
        $this->assertSame('1.96 GB', QbittorrentFormatter::bytes(2109855566));
    }

    public function test_speed_limit_treats_zero_and_minus_one_as_unlimited(): void
    {
        // qBittorrent 里 dl_limit 用 0、up_limit 常用 -1，两者都表示不限制
        $this->assertSame('无限制', QbittorrentFormatter::speedLimit(0));
        $this->assertSame('无限制', QbittorrentFormatter::speedLimit(-1));
        $this->assertSame('100 KB/s', QbittorrentFormatter::speedLimit(102400));
    }

    public function test_speed_zero_is_not_unlimited(): void
    {
        // 实时速度 0 表示「没在传」，不是「不限制」
        $this->assertSame('0 B/s', QbittorrentFormatter::speed(0));
        $this->assertSame('1.35 MB/s', QbittorrentFormatter::speed(1415056));
    }

    public function test_percent_treats_input_as_fraction(): void
    {
        // 0..1 小数口径：0.1898 → 18.98%，不再按百分数除以 100
        $this->assertSame('18.98%', QbittorrentFormatter::percent(0.18981311494205497));
        $this->assertSame('100%', QbittorrentFormatter::percent(1));
        $this->assertSame('0%', QbittorrentFormatter::percent(0));
    }

    public function test_normalize_fraction_tolerates_percent_input(): void
    {
        $this->assertSame(0.18981311494205497, QbittorrentFormatter::normalizeFraction(0.18981311494205497));
        $this->assertSame(0.5, QbittorrentFormatter::normalizeFraction(50));
        $this->assertSame(1.0, QbittorrentFormatter::normalizeFraction(100));
        $this->assertSame(0.0, QbittorrentFormatter::normalizeFraction(-5));
    }

    public function test_timestamp_treats_non_positive_as_unknown(): void
    {
        $this->assertNull(QbittorrentFormatter::timestamp(0));
        $this->assertNull(QbittorrentFormatter::timestamp(-1));
        $this->assertSame(date(DATE_ATOM, 1788840318), QbittorrentFormatter::timestamp(1788840318));
        $this->assertStringContainsString('+00:00', QbittorrentFormatter::timestamp(1788840318));
    }

    public function test_duration(): void
    {
        $this->assertSame('未知', QbittorrentFormatter::duration(-1));
        $this->assertSame('30秒', QbittorrentFormatter::duration(30));
        $this->assertSame('1天 2小时 3分钟', QbittorrentFormatter::duration(86400 + 7200 + 180 + 15));
    }

    public function test_tracker_status_mapping_matches_official_enum(): void
    {
        // WebUI-API 5.0：0 禁用 / 1 尚未联系 / 2 正常 / 3 更新中 / 4 已联系但不可用
        $this->assertSame('已禁用（DHT/PeX/LSD 等特殊项）', QbittorrentFormatter::trackerStatus(0));
        $this->assertSame('尚未联系', QbittorrentFormatter::trackerStatus(1));
        $this->assertSame('正常工作', QbittorrentFormatter::trackerStatus(2));
        $this->assertSame('正在更新', QbittorrentFormatter::trackerStatus(3));
        $this->assertSame('已联系但不可用', QbittorrentFormatter::trackerStatus(4));
        $this->assertSame('未知状态', QbittorrentFormatter::trackerStatus(9));
    }

    public function test_piece_state_mapping(): void
    {
        $this->assertSame('未下载', QbittorrentFormatter::pieceState(0));
        $this->assertSame('下载中', QbittorrentFormatter::pieceState(1));
        $this->assertSame('已下载', QbittorrentFormatter::pieceState(2));
    }

    public function test_file_priority_mapping(): void
    {
        $this->assertSame('不下载', QbittorrentFormatter::filePriority(0));
        $this->assertSame('普通优先级', QbittorrentFormatter::filePriority(1));
        $this->assertSame('高优先级', QbittorrentFormatter::filePriority(6));
        $this->assertSame('最高优先级', QbittorrentFormatter::filePriority(7));
        $this->assertSame('优先级 3', QbittorrentFormatter::filePriority(3));
    }

    public function test_decode_peer_flags_parses_letter_string_and_desc(): void
    {
        $desc = "D = 您：期待下载╱他：同意上传\nU = 他：期待下载╱您：同意上传\nH = 来自 DHT 的下载者";

        $decoded = QbittorrentFormatter::decodePeerFlags('D U H', $desc);

        $this->assertSame('D U H', $decoded['raw']);
        $this->assertSame(['D', 'U', 'H'], $decoded['codes']);
        $this->assertCount(3, $decoded['descriptions']);
        $this->assertSame('D', $decoded['descriptions'][0]['code']);
        $this->assertSame('您：期待下载╱他：同意上传', $decoded['descriptions'][0]['description']);
    }

    public function test_decode_peer_flags_never_coerces_letter_string_to_zero(): void
    {
        // 历史实现把 "D U H X P" 当整数强转，得到 0；这里必须保留字母串
        $decoded = QbittorrentFormatter::decodePeerFlags('D U H X P');

        $this->assertSame('D U H X P', $decoded['raw']);
        $this->assertSame(['D', 'U', 'H', 'X', 'P'], $decoded['codes']);
    }

    public function test_decode_peer_flags_supports_legacy_integer_mask(): void
    {
        // 老版本是整数位掩码：0x01 choked + 0x02 interesting + 0x20 supports_extensions
        $decoded = QbittorrentFormatter::decodePeerFlags(0x23);

        $this->assertSame(['choked', 'interesting', 'supports_extensions'], $decoded['codes']);
    }
}
