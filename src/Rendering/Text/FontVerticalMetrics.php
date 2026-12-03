<?php

declare(strict_types=1);

namespace PHPolygon\Rendering\Text;

/**
 * Ascender, descender and line gap of a font file as shares of its EM, read from the
 * `head` and `hhea` tables - the values php-vio (stb_truetype) takes its natural line
 * height from. Only those bytes are read, so a large CJK face costs no more than a
 * small one. TrueType, OpenType (CFF) and the first face of a collection (.ttc);
 * stream wrappers such as phar:// work.
 */
final readonly class FontVerticalMetrics
{
    public function __construct(
        /** Height above the baseline, per EM. */
        public float $ascent,
        /** Depth below the baseline, per EM, positive. */
        public float $descent,
        /** Extra leading between two lines, per EM. */
        public float $lineGap,
    ) {}

    public static function fromFile(string $path): ?self
    {
        $header = self::read($path, 0, 16);
        if ($header === null) {
            return null;
        }
        $start = 0;
        if (substr($header, 0, 4) === 'ttcf') {
            $start = self::u32($header, 12);
            $header = self::read($path, $start, 12);
            if ($header === null) {
                return null;
            }
        }
        $tag = substr($header, 0, 4);
        if ($tag !== "\x00\x01\x00\x00" && $tag !== 'OTTO' && $tag !== 'true') {
            return null;
        }
        $count = self::u16($header, 4);
        $directory = $count > 0 ? self::read($path, $start + 12, 16 * $count) : null;
        if ($directory === null) {
            return null;
        }
        $offsets = [];
        for ($i = 0; $i < $count; $i++) {
            $offsets[substr($directory, 16 * $i, 4)] = self::u32($directory, 16 * $i + 8);
        }
        if (!isset($offsets['head'], $offsets['hhea'])) {
            return null;
        }
        $head = self::read($path, $offsets['head'], 20);
        $hhea = self::read($path, $offsets['hhea'], 10);
        if ($head === null || $hhea === null) {
            return null;
        }
        $upem = self::u16($head, 18);
        $ascender = self::s16($hhea, 4);
        $descender = self::s16($hhea, 6);
        if ($upem <= 0 || $ascender - $descender <= 0) {
            return null;
        }

        return new self($ascender / $upem, -$descender / $upem, max(0, self::s16($hhea, 8)) / $upem);
    }

    private static function read(string $path, int $offset, int $length): ?string
    {
        if ($length < 1) {
            return null;
        }
        $bytes = @file_get_contents($path, false, null, $offset, $length);

        return is_string($bytes) && strlen($bytes) === $length ? $bytes : null;
    }

    private static function u16(string $bytes, int $at): int
    {
        return (ord($bytes[$at]) << 8) | ord($bytes[$at + 1]);
    }

    private static function s16(string $bytes, int $at): int
    {
        $value = self::u16($bytes, $at);

        return $value >= 0x8000 ? $value - 0x10000 : $value;
    }

    private static function u32(string $bytes, int $at): int
    {
        return (self::u16($bytes, $at) << 16) | self::u16($bytes, $at + 2);
    }
}
