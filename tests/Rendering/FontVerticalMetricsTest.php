<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPolygon\EngineConfig;
use PHPolygon\Rendering\Text\FontVerticalMetrics;
use PHPolygon\Rendering\TextLineMetrics;
use PHPUnit\Framework\TestCase;

/** The hhea metrics and the line box arithmetic of the em_size text mode. No GPU. */
final class FontVerticalMetricsTest extends TestCase
{
    private const FONTS = __DIR__ . '/../../resources/fonts/';

    public function testTheSwitchIsOffByDefault(): void
    {
        self::assertFalse((new EngineConfig())->fontEmSize);
        self::assertTrue((new EngineConfig(fontEmSize: true))->fontEmSize);
    }

    public function testReadsTheEngineFonts(): void
    {
        $inter = FontVerticalMetrics::fromFile(self::FONTS . 'Inter-Regular.ttf');
        self::assertNotNull($inter);
        self::assertEqualsWithDelta(0.96875, $inter->ascent, 1e-4);
        self::assertEqualsWithDelta(0.24121, $inter->descent, 1e-4);
        self::assertSame(0.0, $inter->lineGap);

        $arabic = FontVerticalMetrics::fromFile(self::FONTS . 'noto-sans-arabic/NotoSansArabic-Regular.ttf');
        self::assertNotNull($arabic);
        self::assertEqualsWithDelta(1.374, $arabic->ascent, 1e-4);
        self::assertEqualsWithDelta(0.738, $arabic->descent, 1e-4);

        $cff = FontVerticalMetrics::fromFile(self::FONTS . 'noto-sans-cjk/NotoSansSC-Regular.otf');
        self::assertNotNull($cff);
        self::assertEqualsWithDelta(1.448, $cff->ascent + $cff->descent + $cff->lineGap, 1e-3);
    }

    public function testReadsTheFirstFaceOfACollection(): void
    {
        $font = (string) file_get_contents(self::FONTS . 'Inter-Regular.ttf');
        $shift = 16;
        $count = (ord($font[4]) << 8) | ord($font[5]);
        for ($i = 0; $i < $count; $i++) {
            $at = 12 + 16 * $i + 8;
            $offset = unpack('N', substr($font, $at, 4));
            self::assertIsArray($offset);
            $font = substr_replace($font, pack('N', $offset[1] + $shift), $at, 4);
        }
        $path = sys_get_temp_dir() . '/phpolygon-ttc-' . bin2hex(random_bytes(6)) . '.ttc';
        file_put_contents($path, 'ttcf' . pack('NNN', 0x00010000, 1, $shift) . $font);
        try {
            self::assertEquals(
                FontVerticalMetrics::fromFile(self::FONTS . 'Inter-Regular.ttf'),
                FontVerticalMetrics::fromFile($path),
            );
        } finally {
            unlink($path);
        }
    }

    public function testAnythingElseHasNoMetrics(): void
    {
        self::assertNull(FontVerticalMetrics::fromFile(__FILE__));
        self::assertNull(FontVerticalMetrics::fromFile(__DIR__ . '/no-such-font.ttf'));
    }

    public function testTheOffsetsPlaceTheLineBox(): void
    {
        // Baseline of a drawText() at y: TOP y + 12, MIDDLE y + 12 - 9, BOTTOM y + 12 - 18.
        $m = new TextLineMetrics(20.0, ascent: 28.0, descent: 14.0, pitch: 42.0, topBaseline: 12.0, alignHeight: 18.0);

        self::assertSame(100.0 + 28.0, 100.0 + $m->topOffset() + 12.0, 'TOP: box starts at y');
        $middleBaseline = 100.0 + $m->middleOffset() + 12.0 - 9.0;
        self::assertSame(100.0, ($middleBaseline - 28.0 + $middleBaseline + 14.0) / 2.0, 'MIDDLE: box centred on y');
        self::assertSame(100.0, 100.0 + $m->bottomOffset() + 12.0 - 18.0 + 14.0, 'BOTTOM: box ends at y');
    }

    public function testOnlyABoxBeyondTheWidgetsEstimateIsTall(): void
    {
        self::assertFalse((new TextLineMetrics(100.0, 96.9, 24.2, 121.1, 61.0, 95.0))->isTall(), 'Inter');
        self::assertTrue((new TextLineMetrics(100.0, 116.0, 28.8, 144.8, 61.0, 95.0))->isTall(), 'CJK');
    }
}
