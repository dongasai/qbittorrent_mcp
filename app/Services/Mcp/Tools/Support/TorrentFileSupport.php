<?php

namespace App\Services\Mcp\Tools\Support;

/**
 * 添加种子时的本地解析工具：磁力链接 infohash、.torrent 文件 info 段 SHA1。
 *
 * 为什么需要它：`/torrents/add` 无论成功失败都返回 HTTP 200，body 只有
 * `Ok.` / `Fails.` 两个词（实测）。要知道「到底加进去了哪一条」，只能靠
 * 调用前自己算出预期的 infohash，再回读 `/torrents/info` 核对。
 *
 * 这里的 bencode 解析器只为取 info 段的原始字节（infohash = SHA1(info)），
 * 不做完整解码——避免「重新编码后字节序与原文件不一致」导致 hash 算错。
 */
final class TorrentFileSupport
{
    /**
     * 单个 .torrent 文件允许的最大体积（正常种子远小于此）。
     */
    public const MAX_TORRENT_BYTES = 10 * 1024 * 1024;

    /**
     * 从磁力链接里取 infohash，返回小写 40 位十六进制；取不到返回 null。
     *
     * 支持两种写法：`xt=urn:btih:<40 位十六进制>` 与 `xt=urn:btih:<32 位 base32>`。
     */
    public static function infohashFromMagnet(string $magnet): ?string
    {
        if (preg_match('/xt=urn:btih:([a-zA-Z0-9]+)/i', $magnet, $m) !== 1) {
            return null;
        }

        $value = $m[1];

        if (preg_match('/^[a-fA-F0-9]{40}$/', $value) === 1) {
            return strtolower($value);
        }

        if (preg_match('/^[a-zA-Z2-7]{32}$/', $value) === 1) {
            return self::base32ToHex($value);
        }

        return null;
    }

    /**
     * 从磁力链接的 `dn` 参数取显示名（取不到返回 null）。
     */
    public static function displayNameFromMagnet(string $magnet): ?string
    {
        if (preg_match('/[?&]dn=([^&]+)/', $magnet, $m) !== 1) {
            return null;
        }

        // 磁力链接里 `+` 是字面量，不能按 urlencode 的规则翻成空格，所以先换占位符
        $decoded = urldecode(str_replace('+', '%2B', $m[1]));

        return $decoded === '' ? null : $decoded;
    }

    /**
     * 解析 .torrent 字节，返回 infohash / name / length 信息。
     *
     * @return array{infohash: string|null, name: string|null, length: int|null, error: string|null}
     */
    public static function inspectTorrent(string $contents): array
    {
        if ($contents === '') {
            return ['infohash' => null, 'name' => null, 'length' => null, 'error' => '种子内容为空'];
        }

        $pos = 0;
        $infoSpan = null;

        try {
            $decoded = self::decodeValue($contents, $pos, $infoSpan, 0);
        } catch (\Throwable $e) {
            return ['infohash' => null, 'name' => null, 'length' => null, 'error' => '不是合法的 bencode 种子: '.$e->getMessage()];
        }

        if (! is_array($decoded) || $infoSpan === null) {
            return ['infohash' => null, 'name' => null, 'length' => null, 'error' => '缺少 info 段，不是合法的种子文件'];
        }

        $infoRaw = substr($contents, $infoSpan[0], $infoSpan[1] - $infoSpan[0]);

        if ($infoRaw === '') {
            return ['infohash' => null, 'name' => null, 'length' => null, 'error' => 'info 段为空'];
        }

        $name = $decoded['info']['name'] ?? null;
        $length = $decoded['info']['length'] ?? null;

        return [
            'infohash' => sha1($infoRaw),
            'name' => is_string($name) ? $name : null,
            'length' => is_int($length) ? $length : null,
            'error' => null,
        ];
    }

    /**
     * 32 位 base32 转 40 位小写十六进制。
     */
    public static function base32ToHex(string $base32): ?string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $upper = strtoupper($base32);
        $bits = '';

        for ($i = 0, $len = strlen($upper); $i < $len; $i++) {
            $index = strpos($alphabet, $upper[$i]);

            if ($index === false) {
                return null;
            }

            $bits .= str_pad(decbin($index), 5, '0', STR_PAD_LEFT);
        }

        // 32 个字符共 160 bit，正好是 40 位十六进制，尾部残留的填充位直接丢弃
        if (strlen($bits) < 160) {
            return null;
        }

        $hex = '';

        for ($i = 0; $i < 160; $i += 4) {
            $hex .= dechex(bindec(substr($bits, $i, 4)));
        }

        return $hex;
    }

    /**
     * 递归解析 bencode，顺带记录顶层 dict 里 `info` 键的原始字节区间。
     *
     * @param  array{0: int, 1: int}|null  $infoSpan
     */
    private static function decodeValue(string $data, int &$pos, ?array &$infoSpan, int $depth): mixed
    {
        if ($depth > 64) {
            throw new \RuntimeException('bencode 嵌套过深');
        }

        $length = strlen($data);

        if ($pos >= $length) {
            throw new \RuntimeException('数据在 '.$pos.' 处意外结束');
        }

        $char = $data[$pos];

        if ($char === 'i') {
            $end = strpos($data, 'e', $pos);

            if ($end === false) {
                throw new \RuntimeException('整数缺少结束符');
            }

            $number = substr($data, $pos + 1, $end - $pos - 1);
            $pos = $end + 1;

            if (! preg_match('/^-?\d+$/', $number)) {
                throw new \RuntimeException('整数格式非法');
            }

            return (int) $number;
        }

        if ($char === 'l') {
            $pos++;
            $list = [];

            while ($pos < $length && $data[$pos] !== 'e') {
                $list[] = self::decodeValue($data, $pos, $infoSpan, $depth + 1);
            }

            if ($pos >= $length) {
                throw new \RuntimeException('列表缺少结束符');
            }

            $pos++;

            return $list;
        }

        if ($char === 'd') {
            $pos++;
            $dict = [];
            $isTopLevel = $depth === 0;

            while ($pos < $length && $data[$pos] !== 'e') {
                $key = self::decodeValue($data, $pos, $infoSpan, $depth + 1);

                if (! is_string($key)) {
                    throw new \RuntimeException('字典键必须是字符串');
                }

                if ($isTopLevel && $key === 'info' && $infoSpan === null) {
                    $valueStart = $pos;
                    $value = self::decodeValue($data, $pos, $infoSpan, $depth + 1);
                    $infoSpan = [$valueStart, $pos];
                    $dict[$key] = $value;

                    continue;
                }

                $dict[$key] = self::decodeValue($data, $pos, $infoSpan, $depth + 1);
            }

            if ($pos >= $length) {
                throw new \RuntimeException('字典缺少结束符');
            }

            $pos++;

            return $dict;
        }

        if ($char >= '0' && $char <= '9') {
            $colon = strpos($data, ':', $pos);

            if ($colon === false) {
                throw new \RuntimeException('字符串缺少长度分隔符');
            }

            $rawLength = substr($data, $pos, $colon - $pos);

            if (! preg_match('/^\d+$/', $rawLength)) {
                throw new \RuntimeException('字符串长度非法');
            }

            $size = (int) $rawLength;
            $pos = $colon + 1;

            if ($pos + $size > $length) {
                throw new \RuntimeException('字符串越界');
            }

            $result = substr($data, $pos, $size);
            $pos += $size;

            return $result;
        }

        throw new \RuntimeException('未知的 bencode 记号「'.$char.'」');
    }
}
