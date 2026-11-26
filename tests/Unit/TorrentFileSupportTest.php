<?php

namespace Tests\Unit;

use App\Services\Mcp\Tools\Support\TorrentFileSupport;
use PHPUnit\Framework\TestCase;

/**
 * 添加种子前的本地解析回归测试：infohash 必须与 qBittorrent 算出来的一致，
 * 否则「加完回读核对」会永远对不上。
 */
class TorrentFileSupportTest extends TestCase
{
    /**
     * 按字典序编码一个最小 bencode，供测试用例现场生成种子字节。
     *
     * @param  array<string, mixed>  $value
     */
    private static function bencode(mixed $value): string
    {
        if (is_int($value)) {
            return 'i'.$value.'e';
        }

        if (is_string($value)) {
            return strlen($value).':'.$value;
        }

        if (is_array($value)) {
            $out = 'd';
            ksort($value);

            foreach ($value as $key => $item) {
                $out .= self::bencode((string) $key).self::bencode($item);
            }

            return $out.'e';
        }

        return '';
    }

    public function test_inspect_torrent_returns_sha1_of_info_dict(): void
    {
        $info = [
            'length' => 1234,
            'name' => 'demo.bin',
            'piece length' => 16384,
            'pieces' => str_repeat("\x00", 20),
        ];

        $contents = self::bencode(['announce' => 'udp://tracker.example:6969/announce', 'info' => $info]);

        $inspected = TorrentFileSupport::inspectTorrent($contents);

        $this->assertNull($inspected['error']);
        $this->assertSame(sha1(self::bencode($info)), $inspected['infohash']);
        $this->assertSame('demo.bin', $inspected['name']);
        $this->assertSame(1234, $inspected['length']);
    }

    public function test_inspect_torrent_only_hashes_top_level_info(): void
    {
        // 顶层之外出现同名字段不能被当成 info 段，否则 infohash 会算错
        $info = ['name' => 'a', 'piece length' => 16384, 'pieces' => str_repeat("\x00", 20), 'length' => 16384];
        $contents = self::bencode(['info' => $info, 'meta' => ['info' => 'decoy']]);

        $inspected = TorrentFileSupport::inspectTorrent($contents);

        $this->assertSame(sha1(self::bencode($info)), $inspected['infohash']);
    }

    public function test_inspect_torrent_rejects_garbage(): void
    {
        $this->assertSame('种子内容为空', TorrentFileSupport::inspectTorrent('')['error']);
        $this->assertNotNull(TorrentFileSupport::inspectTorrent('hello world')['error']);
        $this->assertNotNull(TorrentFileSupport::inspectTorrent('d4:name4:demoe')['error']);
    }

    public function test_infohash_from_magnet_accepts_hex_and_base32(): void
    {
        $hex = str_repeat('A', 40);

        $this->assertSame(strtolower($hex), TorrentFileSupport::infohashFromMagnet('magnet:?xt=urn:btih:'.$hex.'&dn=x'));
        $this->assertSame(
            '6162636465666768696a6b6c6d6e6f7071727374',
            TorrentFileSupport::infohashFromMagnet('magnet:?xt=urn:btih:MFRGGZDFMZTWQ2LKNNWG23TPOBYXE43U')
        );

        $this->assertNull(TorrentFileSupport::infohashFromMagnet('magnet:?xt=urn:sha1:abc'));
        $this->assertNull(TorrentFileSupport::infohashFromMagnet('magnet:?xt=urn:btih:not-a-hash'));
    }

    public function test_display_name_from_magnet_keeps_plus_as_literal(): void
    {
        $this->assertSame('间谍', TorrentFileSupport::displayNameFromMagnet(
            'magnet:?xt=urn:btih:'.str_repeat('A', 40).'&dn=%E9%97%B4%E8%B0%8D'
        ));

        // `+` 在磁力链接里是字面量，不能按 urlencode 翻成空格
        $this->assertSame('a+b', TorrentFileSupport::displayNameFromMagnet(
            'magnet:?xt=urn:btih:'.str_repeat('A', 40).'&dn=a+b'
        ));

        $this->assertNull(TorrentFileSupport::displayNameFromMagnet('magnet:?xt=urn:btih:'.str_repeat('A', 40)));
    }
}
