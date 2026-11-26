<?php

namespace Tests\Unit;

use App\Services\Mcp\Tools\Support\TorrentActionSupport;
use App\Services\Mcp\Tools\Support\TorrentMapper;
use App\Services\Mcp\Tools\Support\TorrentQueryRules;
use PHPUnit\Framework\TestCase;

/**
 * 写操作与查询参数校验的回归测试。
 *
 * 覆盖的都是「错一次就会毁数据或静默误报」的点：
 * 1. 非法 filter 被 qBittorrent 静默忽略 → 必须本地拦截
 * 2. 非法 sort 返回 400 非 JSON → 必须本地拦截并给出可选值
 * 3. hashes 解析（单个 / | 分隔 / all）
 * 4. 文件优先级只接受 0/1/6/7
 * 5. stopped* / paused* 都算「已停止」
 */
class TorrentActionsTest extends TestCase
{
    public function test_parse_single_hash(): void
    {
        $parsed = TorrentActionSupport::parseHashes('ABCDEF0123456789ABCDEF0123456789ABCDEF01');

        $this->assertFalse($parsed['all']);
        $this->assertSame(['ABCDEF0123456789ABCDEF0123456789ABCDEF01'], $parsed['hashes']);
    }

    public function test_parse_multiple_hashes(): void
    {
        $parsed = TorrentActionSupport::parseHashes('aaa|bbb | ccc');

        $this->assertFalse($parsed['all']);
        $this->assertSame(['aaa', 'bbb', 'ccc'], $parsed['hashes']);
    }

    public function test_parse_all_is_case_insensitive_and_drops_empty_segments(): void
    {
        $this->assertSame(['all' => true, 'hashes' => []], TorrentActionSupport::parseHashes('ALL'));
        $this->assertSame(['all' => true, 'hashes' => []], TorrentActionSupport::parseHashes(' all '));
        $this->assertSame(['all' => false, 'hashes' => []], TorrentActionSupport::parseHashes('||  ||'));
    }

    public function test_invalid_hashes_detected(): void
    {
        $this->assertSame([], TorrentActionSupport::invalidHashes(['25471726c856b3d3f57c4eeef36c6dd4badf5e36']));
        $this->assertSame(['zzz'], TorrentActionSupport::invalidHashes(['25471726c856b3d3f57c4eeef36c6dd4badf5e36', 'zzz']));
        $this->assertSame(['123'], TorrentActionSupport::invalidHashes(['123']));
    }

    public function test_priority_validation_accepts_only_official_values(): void
    {
        foreach ([0, 1, 6, 7] as $priority) {
            $this->assertNull(TorrentActionSupport::validatePriority($priority));
        }

        // qBittorrent 对 2/3/4/5 一律 400「优先级无效」，本地必须先拦
        foreach ([2, 3, 4, 5, 8, -1] as $priority) {
            $this->assertNotNull(TorrentActionSupport::validatePriority($priority));
        }
    }

    public function test_priority_labels(): void
    {
        $this->assertSame('不下载', TorrentActionSupport::FILE_PRIORITIES[0]);
        $this->assertSame('普通优先级', TorrentActionSupport::FILE_PRIORITIES[1]);
        $this->assertSame('高优先级', TorrentActionSupport::FILE_PRIORITIES[6]);
        $this->assertSame('最高优先级', TorrentActionSupport::FILE_PRIORITIES[7]);
    }

    public function test_stopped_state_covers_both_stopped_and_paused_families(): void
    {
        // 5.x 用 stoppedUP / stoppedDL，旧版用 pausedUP / pausedDL，两者都算已停止
        $this->assertTrue(TorrentActionSupport::isStoppedState('stoppedDL'));
        $this->assertTrue(TorrentActionSupport::isStoppedState('stoppedUP'));
        $this->assertTrue(TorrentActionSupport::isStoppedState('pausedDL'));
        $this->assertTrue(TorrentActionSupport::isStoppedState('pausedUP'));
        $this->assertFalse(TorrentActionSupport::isStoppedState('metaDL'));
        $this->assertFalse(TorrentActionSupport::isStoppedState('downloading'));
        $this->assertFalse(TorrentActionSupport::isStoppedState('stalledDL'));
        $this->assertFalse(TorrentActionSupport::isStoppedState('uploading'));
    }

    public function test_valid_filters_pass(): void
    {
        foreach (TorrentQueryRules::FILTERS as $filter) {
            $this->assertNull(TorrentQueryRules::validateFilter($filter));
        }

        $this->assertNull(TorrentQueryRules::validateFilter('COMPLETED'));
    }

    public function test_invalid_filter_rejected_because_qbt_silently_ignores_it(): void
    {
        // 实测：filter=bogus 时 qBittorrent 返回 200 且返回全部 4044 条，不报错
        $error = TorrentQueryRules::validateFilter('bogus');

        $this->assertNotNull($error);
        $this->assertStringContainsString('bogus', $error);
        $this->assertStringContainsString('completed', $error);
    }

    public function test_sort_fields_cover_the_verified_list(): void
    {
        foreach (['size', 'name', 'progress', 'dlspeed', 'upspeed', 'added_on', 'ratio', 'eta',
            'state', 'category', 'tags', 'save_path', 'priority', 'availability', 'popularity',
            'time_active', 'seeding_time', 'completion_on', 'last_activity', 'trackers_count',
            'total_size', 'downloaded', 'uploaded'] as $field) {
            $this->assertNull(TorrentQueryRules::validateSort($field), "应支持排序字段: {$field}");
        }

        // 空 sort 表示不排序
        $this->assertNull(TorrentQueryRules::validateSort(''));
    }

    public function test_invalid_sort_rejected_with_suggestion(): void
    {
        // 实测：qBittorrent 对非法 sort 返回 400「"sort" 参数无效」，且响应体不是 JSON
        $error = TorrentQueryRules::validateSort('not_a_field');

        $this->assertNotNull($error);
        $this->assertStringContainsString('not_a_field', $error);
        $this->assertStringContainsString('size', $error);
    }

    public function test_match_name_is_case_insensitive_and_and_semantics(): void
    {
        // 单个关键字，ASCII 大小写折叠
        $this->assertTrue(TorrentQueryRules::matchName('[NC-Raws] 间谍过家家 - 08', 'nc-raws'));
        $this->assertTrue(TorrentQueryRules::matchName('[NC-Raws] 间谍过家家 - 08', 'NC-RAWS'));

        // 中文照常匹配
        $this->assertTrue(TorrentQueryRules::matchName('[NC-Raws] 间谍过家家 - 08', '间谍'));
        $this->assertFalse(TorrentQueryRules::matchName('[NC-Raws] 间谍过家家 - 08', '海贼'));

        // 多个关键字取「与」：必须全部命中
        $this->assertTrue(TorrentQueryRules::matchName('[NC-Raws] 间谍过家家 - 08', '间谍 08'));
        $this->assertFalse(TorrentQueryRules::matchName('[NC-Raws] 间谍过家家 - 08', '间谍 99'));

        // 空关键字视为不过滤
        $this->assertTrue(TorrentQueryRules::matchName('任意名字', ''));
        $this->assertTrue(TorrentQueryRules::matchName('任意名字', '   '));
    }

    public function test_sort_rows_sorts_locally_and_reverses(): void
    {
        $rows = [
            ['name' => 'b', 'size' => 300],
            ['name' => 'a', 'size' => 100],
            ['name' => 'c', 'size' => 200],
        ];

        $byName = TorrentQueryRules::sortRows($rows, 'name', false);
        $this->assertSame(['a', 'b', 'c'], array_column($byName, 'name'));

        $bySizeDesc = TorrentQueryRules::sortRows($rows, 'size', true);
        $this->assertSame([300, 200, 100], array_column($bySizeDesc, 'size'));

        // 空 sort 原样返回（顺序不做保证，只保证长度与内容一致）
        $this->assertCount(3, TorrentQueryRules::sortRows($rows, '', false));
    }

    public function test_file_sort_fields_only_cover_what_file_row_outputs(): void
    {
        foreach (TorrentQueryRules::FILE_SORT_FIELDS as $field) {
            $this->assertNull(TorrentQueryRules::validateFileSort($field), "应支持文件排序字段: {$field}");
        }

        // fileRow 实际输出的键必须都能排序，避免「不报错但顺序不变」的假成功
        $row = TorrentMapper::fileRow(['index' => 3, 'name' => 'a/b.mkv', 'size' => 1024, 'progress' => 1, 'priority' => 1]);
        foreach (TorrentQueryRules::FILE_SORT_FIELDS as $field) {
            $this->assertArrayHasKey($field, $row, "fileRow 缺少排序字段: {$field}");
        }

        $this->assertNull(TorrentQueryRules::validateFileSort(''));
        $this->assertStringContainsString('priority', (string) TorrentQueryRules::validateFileSort('bogus'));
    }

    public function test_sort_files_orders_locally_then_slices(): void
    {
        $files = [
            ['index' => 0, 'name' => 'b.zip', 'size' => 300],
            ['index' => 1, 'name' => 'a.zip', 'size' => 100],
            ['index' => 2, 'name' => 'c.zip', 'size' => 200],
            ['index' => 3, 'name' => 'd.zip', 'size' => 50],
        ];

        $bySizeDesc = TorrentQueryRules::sortFiles($files, 'size', true);
        $this->assertSame([300, 200, 100, 50], array_column($bySizeDesc, 'size'));

        // 先排序后分页：前 2 条必须是全量里最大的两个，而不是原始顺序的前两个
        $topTwo = array_slice($bySizeDesc, 0, 2);
        $this->assertSame(['b.zip', 'c.zip'], array_column($topTwo, 'name'));

        $byName = TorrentQueryRules::sortFiles($files, 'name', false);
        $this->assertSame(['a.zip', 'b.zip', 'c.zip', 'd.zip'], array_column($byName, 'name'));

        $this->assertCount(4, TorrentQueryRules::sortFiles($files, '', false));
    }

    public function test_file_sort_defaults_to_size_descending(): void
    {
        // 什么都不传 → size 降序（文件从大到小）
        $default = TorrentQueryRules::resolveFileSort(null, null);
        $this->assertSame('size', $default['sort']);
        $this->assertTrue($default['reverse']);
        $this->assertTrue($default['defaulted']);

        // 空字符串等同于没传
        $empty = TorrentQueryRules::resolveFileSort('  ', null);
        $this->assertSame('size', $empty['sort']);
        $this->assertTrue($empty['reverse']);

        // 显式传 sort 不偷偷反向：size 还是升序，要降序得自己传 reverse
        $explicit = TorrentQueryRules::resolveFileSort('size', null);
        $this->assertSame('size', $explicit['sort']);
        $this->assertFalse($explicit['reverse']);
        $this->assertFalse($explicit['defaulted']);

        // 显式 reverse 永远以传入值为准（sort=index + reverse=false 可回到原始顺序）
        $raw = TorrentQueryRules::resolveFileSort('index', false);
        $this->assertSame('index', $raw['sort']);
        $this->assertFalse($raw['reverse']);
        $this->assertFalse($raw['defaulted']);

        // 大小写归一
        $this->assertSame('size', TorrentQueryRules::resolveFileSort('SIZE', true)['sort']);
    }

    public function test_default_size_desc_order_matches_sorted_full_list(): void
    {
        // 默认排序的产物必须与显式 size+reverse 完全一致
        $files = [
            ['index' => 0, 'name' => 'small.bin', 'size' => 10],
            ['index' => 1, 'name' => 'big.bin', 'size' => 9000],
            ['index' => 2, 'name' => 'mid.bin', 'size' => 500],
        ];

        $default = TorrentQueryRules::resolveFileSort(null, null);
        $byDefault = array_slice(TorrentQueryRules::sortFiles($files, $default['sort'], $default['reverse']), 0, 3);
        $explicit = TorrentQueryRules::sortFiles($files, 'size', true);

        $this->assertSame(array_column($explicit, 'name'), array_column($byDefault, 'name'));
        $this->assertSame(['big.bin', 'mid.bin', 'small.bin'], array_column($byDefault, 'name'));

        // 只取 1 条：拿到的是全局最大，而不是原始顺序第一条
        $this->assertSame('big.bin', array_slice(TorrentQueryRules::sortFiles($files, $default['sort'], $default['reverse']), 0, 1)[0]['name']);
    }
}
