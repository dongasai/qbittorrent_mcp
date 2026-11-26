<?php

namespace Tests\Unit;

use App\Services\Mcp\Tools\Support\TorrentMapper;
use PHPUnit\Framework\TestCase;

/**
 * 字段映射回归测试：qBittorrent 5.x 的真实字段名与哨兵值。
 */
class TorrentMapperTest extends TestCase
{
    public function test_row_reads_v5_speed_field_names(): void
    {
        // 5.x 是 dlspeed / upspeed；历史实现读 dl_speed / up_speed，永远取不到
        $row = TorrentMapper::row([
            'hash' => 'abc',
            'name' => 'x',
            'dlspeed' => 1024,
            'upspeed' => 2048,
            'progress' => 0.5,
            'dl_limit' => 0,
            'up_limit' => -1,
        ]);

        $this->assertSame(1024, $row['download_speed']);
        $this->assertSame('1 KB/s', $row['formatted_download_speed']);
        $this->assertSame(2048, $row['upload_speed']);
        $this->assertSame('2 KB/s', $row['formatted_upload_speed']);
        $this->assertSame('50%', $row['progress_percentage']);
        $this->assertSame('无限制', $row['formatted_dl_limit']);
        $this->assertSame('无限制', $row['formatted_up_limit']);
    }

    public function test_row_marks_stopped_up_torrent_finished(): void
    {
        // 本实例 731 个种子是 stoppedUP，历史实现把它算成未完成
        $this->assertTrue(TorrentMapper::row(['state' => 'stoppedUP'])['finished']);
        $this->assertTrue(TorrentMapper::row(['state' => 'stalledUP'])['finished']);
        $this->assertTrue(TorrentMapper::row(['state' => 'pausedUP'])['finished']);
        $this->assertFalse(TorrentMapper::row(['state' => 'downloading'])['finished']);
        $this->assertFalse(TorrentMapper::row(['state' => 'stalledDL'])['finished']);
    }

    public function test_row_marks_stalled(): void
    {
        $this->assertTrue(TorrentMapper::row(['state' => 'stalledDL'])['stalled']);
        $this->assertTrue(TorrentMapper::row(['state' => 'stalledUP'])['stalled']);
        $this->assertFalse(TorrentMapper::row(['state' => 'downloading'])['stalled']);
    }

    public function test_file_row_treats_progress_as_fraction(): void
    {
        // /files 的 progress 是 0..1；历史实现按百分数除以 100，整体进度小 100 倍
        $row = TorrentMapper::fileRow([
            'index' => 2,
            'name' => 'dir/file.mkv',
            'size' => 1958338134,
            'progress' => 0.34203219371103766,
            'priority' => 1,
            'piece_range' => [0, 10],
            'availability' => 0.5,
        ]);

        $this->assertSame(0.34203219371103766, $row['progress']);
        $this->assertSame('34.2%', $row['progress_percentage']);
        $this->assertSame('普通优先级', $row['priority_description']);
        $this->assertSame('dir', $row['path']);
        $this->assertSame('file.mkv', $row['filename']);
    }

    public function test_properties_row_uses_real_v5_keys(): void
    {
        // 真实响应里是 pieces_have / pieces_num / peers / peers_total / total_size
        $row = TorrentMapper::propertiesRow([
            'pieces_have' => 1621,
            'pieces_num' => 8630,
            'peers' => 0,
            'peers_total' => 27,
            'seeds' => 0,
            'seeds_total' => 1,
            'total_size' => 72390265700,
            'is_private' => false,
            'share_ratio' => 1.0863130935313883,
            'completion_date' => -1,
        ]);

        $this->assertSame(1621, $row['pieces_have']);
        $this->assertSame(8630, $row['pieces_num']);
        $this->assertSame(27, $row['peers_total']);
        $this->assertSame(1, $row['seeds_total']);
        $this->assertSame(72390265700, $row['total_size']);
        $this->assertFalse($row['is_private']);
        $this->assertNull($row['completion_time']);
    }

    public function test_properties_row_has_no_legacy_phantom_keys(): void
    {
        // 历史实现里的 num_pieces / piece_count / torrent_hash / creator 在 5.x 里不存在
        // （piece_size / formatted_piece_size 是真实字段，保留）
        $row = TorrentMapper::propertiesRow([]);

        foreach (['num_pieces', 'piece_count', 'torrent_hash', 'creator'] as $phantom) {
            $this->assertArrayNotHasKey($phantom, $row, "幻影字段不该出现在输出里: {$phantom}");
        }
        $this->assertArrayHasKey('pieces_have', $row);
        $this->assertArrayHasKey('pieces_num', $row);
    }

    public function test_peer_row_splits_address_and_decodes_flags(): void
    {
        $row = TorrentMapper::peerRow('101.70.158.228:9202', [
            'client' => 'qBittorrent/4.6.7',
            'connection' => 'μTP',
            'country' => '中国大陆',
            'progress' => 0.020741598680615425,
            'dl_speed' => 9133,
            'up_speed' => 3380,
            'flags' => 'D U H X P',
            'flags_desc' => "D = 您：期待下载╱他：同意上传\nU = 他：期待下载╱您：同意上传",
        ]);

        $this->assertSame('101.70.158.228', $row['ip']);
        $this->assertSame(9202, $row['port']);
        $this->assertSame('2.07%', $row['progress_percentage']);
        $this->assertSame(['D', 'U', 'H', 'X', 'P'], $row['flags']['codes']);
        $this->assertCount(2, $row['flags']['descriptions']);
    }

    public function test_peer_row_splits_ipv6_address(): void
    {
        $row = TorrentMapper::peerRow('[2001:db8::1]:6881', ['progress' => 1]);

        $this->assertSame('2001:db8::1', $row['ip']);
        $this->assertSame(6881, $row['port']);
        $this->assertSame('100%', $row['progress_percentage']);
    }
}
