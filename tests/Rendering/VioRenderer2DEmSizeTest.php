<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\TextAlign;
use PHPolygon\Rendering\VioRenderer2D;
use PHPolygon\Runtime\Input;
use PHPolygon\UI\UIStyle;
use PHPolygon\UI\Widget\Button;
use PHPolygon\UI\Widget\Label;
use PHPolygon\UI\Widget\Sizing;
use PHPolygon\UI\Widget\TextArea;
use PHPolygon\UI\Widget\VBox;
use PHPolygon\UI\Widget\Widget;
use PHPolygon\UI\Widget\WidgetTree;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Per-em glyph raster (EngineConfig::$fontEmSize) on a real vio context. The em_size
 * cases skip on a php-vio without VIO_HAS_FONT_EM_SIZE, the fallback case skips on one
 * with it: both builds together cover the switch.
 */
#[Group('gpu')]
final class VioRenderer2DEmSizeTest extends TestCase
{
    private const FONTS = __DIR__ . '/../../resources/fonts/';
    private const int W = 640;
    private const int H = 480;
    private const string ARABIC = 'اللغة العربية جميلة جدا وتكتب من اليمين إلى اليسار وتحتاج إلى مساحة كافية بين الأسطر';
    private const string THAI = 'ที่นี่ปั่นจักรยานไปซื้อน้ำผึ้งกับปู่ย่าที่บ้านใกล้ทุ่งหญ้าที่นี่ปั่นจักรยานไปซื้อน้ำผึ้ง';
    private const string CJK = '中文排版需要足够的行距汉字应当清晰地排列';

    private ?\VioContext $ctx = null;

    protected function tearDown(): void
    {
        if ($this->ctx !== null) {
            vio_destroy($this->ctx);
            $this->ctx = null;
        }
    }

    public function testWithoutSupportTheSwitchChangesNothing(): void
    {
        $ctx = $this->context();
        if (VioRenderer2D::vioSupportsFontEmSize()) {
            self::markTestSkipped('this php-vio rasterises per em.');
        }
        $scene = static function (VioRenderer2D $r): void {
            $r->drawTextBox('Hg ' . self::ARABIC, 10.0, 10.0, 400.0, 20.0, Color::white());
        };
        $off = $this->renderer($ctx, false);
        $asked = $this->renderer($ctx, true);

        self::assertFalse($asked->fontEmSizeActive());
        self::assertNull($asked->textLineMetrics('Hg', 20.0));
        self::assertSame(md5($this->frame($off, $scene)), md5($this->frame($asked, $scene)));
        self::assertSame($off->measureTextBox(self::ARABIC, 200.0, 20.0)->height, $asked->measureTextBox(self::ARABIC, 200.0, 20.0)->height);
    }

    public function testOffKeepsTheSizeBasedBox(): void
    {
        $r = $this->renderer($this->context(), false);

        self::assertFalse($r->fontEmSizeActive());
        self::assertNull($r->textLineMetrics(self::ARABIC, 20.0));
        self::assertEqualsWithDelta(48.0, $r->measureTextBox("a\nb", 400.0, 20.0)->height, 1e-6);
    }

    public function testGlyphsFillTheEmAndWidthsStay(): void
    {
        $ctx = $this->emContext();
        $off = $this->renderer($ctx, false);
        $em = $this->renderer($ctx, true);
        self::assertTrue($em->fontEmSizeActive());

        $draw = static function (VioRenderer2D $r): void {
            $r->drawText('H', 20.0, 200.0, 100.0, Color::white());
        };
        // Cap height of Inter: 1490 / 2048 of the em; by pixel height 83 % of that.
        self::assertEqualsWithDelta(72.75, $this->inkHeight($this->frame($em, $draw)), 1.5);
        self::assertEqualsWithDelta(60.1, $this->inkHeight($this->frame($off, $draw)), 1.5);

        foreach (['AVAV To. office', 'Mixed ' . self::CJK, self::ARABIC, self::THAI] as $text) {
            self::assertEqualsWithDelta($off->measureText($text, 24.0)->width, $em->measureText($text, 24.0)->width, 0.01, $text);
        }
        // Fallback glyphs were per em already (normalised copy): same size in both modes.
        $arabic = static function (VioRenderer2D $r): void {
            $r->drawText('لغة', 20.0, 200.0, 100.0, Color::white());
        };
        self::assertEqualsWithDelta($this->inkHeight($this->frame($off, $arabic)), $this->inkHeight($this->frame($em, $arabic)), 1.5);
    }

    public function testEveryLoadUsesTheOptionAndNoCopy(): void
    {
        $r = $this->renderer($this->emContext(), true);
        $r->loadSdfFont('sdf', self::FONTS . 'Inter-Regular.ttf');
        $r->preloadFontAsync('later', self::FONTS . 'noto-sans-cjk/NotoSansSC-Regular.otf');
        $r->addFallbackFont('default', 'later');
        $r->warmFonts(['default', 'noto-sans-thai'], [14.0, 18.0]);
        foreach (['sdf', 'later'] as $name) {
            $r->setFont($name);
            self::assertGreaterThan(0.0, $r->measureText('Hg', 32.0)->width, "$name is there on first use");
        }

        $cache = (new \ReflectionProperty(VioRenderer2D::class, 'fontCache'))->getValue($r);
        self::assertIsArray($cache);
        self::assertGreaterThanOrEqual(6, count($cache));
        foreach ($cache as $key => $font) {
            self::assertInstanceOf(\VioFont::class, $font);
            self::assertStringNotContainsString('#em', (string) $key);
            self::assertTrue(vio_font_info($font)['em_size'], (string) $key);
        }
        self::assertSame([], (new \ReflectionProperty(VioRenderer2D::class, 'fontFiles'))->getValue($r), 'no normalised copy');
        self::assertSame([], (new \ReflectionProperty(VioRenderer2D::class, 'pendingFontLoads'))->getValue($r));
        self::assertGreaterThan(0.0, vio_font_info($cache[array_key_first(array_filter($cache, static fn (string $k): bool => str_starts_with($k, 'sdf:'), ARRAY_FILTER_USE_KEY))])['sdf']);
    }

    public function testTheBoxTakesItsLinesFromTheFontsThatDrawThem(): void
    {
        $ctx = $this->emContext();
        $r = $this->renderer($ctx, true);

        // The primary's pitch is the one vio_text uses for a '\n'.
        $font = vio_font($ctx, self::FONTS . 'Inter-Regular.ttf', 100.0, 1.0, ['em_size' => true]);
        self::assertInstanceOf(\VioFont::class, $font);
        $natural = vio_text_measure($font, "H\nH")['height'] / 2.0;
        self::assertEqualsWithDelta($natural, $r->textLineMetrics('Hg', 100.0)?->pitch, 0.01);

        self::assertEqualsWithDelta(121.0, $r->textLineMetrics('Latin, with a dash', 100.0)?->pitch, 0.1);
        self::assertEqualsWithDelta(144.8, $r->textLineMetrics(self::CJK, 100.0)?->pitch, 0.1, 'not the Arabic box');
        self::assertEqualsWithDelta(151.1, $r->textLineMetrics(self::THAI, 100.0)?->pitch, 0.1);
        self::assertEqualsWithDelta(211.2, $r->textLineMetrics('Hg ' . self::ARABIC, 100.0)?->pitch, 0.1);
        self::assertEqualsWithDelta(2 * 211.2, $r->measureTextBox("لغة\nHg", 4000.0, 100.0)->height, 0.2);
    }

    public function testTheLineBoxFollowsTheFallbackChain(): void
    {
        $r = $this->renderer($this->emContext(), true);
        self::assertEqualsWithDelta(211.2, $r->textLineMetrics('لغة', 100.0)?->pitch, 0.1);
        $r->clearFallbackFonts();
        self::assertEqualsWithDelta(121.0, $r->textLineMetrics('لغة', 100.0)?->pitch, 0.1, 'no stale box');
        $r->addFallbackFont('default', 'noto-sans-arabic');
        self::assertEqualsWithDelta(211.2, $r->textLineMetrics('لغة', 100.0)?->pitch, 0.1);
    }

    public function testWrappedArabicAndThaiLinesDoNotTouch(): void
    {
        $r = $this->renderer($this->emContext(), true);
        // The same line twice: marks above and letters below the baseline meet in between.
        foreach (['Arabic' => 'لُغَةٌ مُجَرَّبَةٌ في الإلى', 'Thai' => 'ที่นี่ปั่นปู่ฎุญฐู'] as $script => $line) {
            $text = $line . "\n" . $line;
            $box = $r->measureTextBox($text, 600.0, 48.0);
            $pitch = $r->textLineMetrics($text, 48.0)?->pitch;
            self::assertNotNull($pitch);
            self::assertEqualsWithDelta(2 * $pitch, $box->height, 0.01, $script);
            $draw = static fn (string $t, float $y): \Closure => static function (VioRenderer2D $r) use ($t, $y): void {
                $r->drawTextBox($t, 20.0, $y, 600.0, 48.0, Color::white());
            };
            [$top, $bottom] = $this->inkRows($this->frame($r, $draw($line, 60.0))) ?? self::fail("no $script ink");
            // The second line is the first one moved down by the pitch.
            self::assertLessThan($top + $pitch - 1, $bottom, "$script lines touch");
            [$allTop, $allBottom] = $this->inkRows($this->frame($r, $draw($text, 60.0))) ?? self::fail("no $script ink");
            self::assertEqualsWithDelta($bottom + $pitch, $allBottom, 1.5, $script);
            self::assertGreaterThanOrEqual(60, $allTop, "$script above its box");
            self::assertLessThanOrEqual((int) ceil(60.0 + $box->height), $allBottom, "$script below its box");
        }
    }

    /** TOP, MIDDLE and BOTTOM keep their place relative to the glyphs. */
    public function testVerticalAnchoringScalesWithTheGlyphs(): void
    {
        $ctx = $this->emContext();
        $off = $this->renderer($ctx, false);
        $em = $this->renderer($ctx, true);
        $anchors = [
            'top' => TextAlign::LEFT | TextAlign::TOP,
            'middle' => TextAlign::LEFT | TextAlign::MIDDLE,
            'bottom' => TextAlign::LEFT | TextAlign::BOTTOM,
            'centred' => 0,
        ];
        foreach ($anchors as $name => $align) {
            $relative = [];
            foreach (['off' => $off, 'em' => $em] as $mode => $r) {
                $pixels = $this->frame($r, static function (VioRenderer2D $r) use ($align): void {
                    if ($align === 0) {
                        $r->drawTextCentered('H', 100.0, 200.0, 100.0, Color::white());
                        return;
                    }
                    $r->setTextAlign($align);
                    $r->drawText('H', 20.0, 200.0, 100.0, Color::white());
                });
                [$top, $bottom] = $this->inkRows($pixels) ?? self::fail("no ink, $name $mode");
                $relative[$mode] = [($top - 200) / ($bottom - $top + 1), ($bottom - 200) / ($bottom - $top + 1)];
            }
            self::assertEqualsWithDelta($relative['off'][0], $relative['em'][0], 0.04, "$name: cap top");
            self::assertEqualsWithDelta($relative['off'][1], $relative['em'][1], 0.04, "$name: baseline");
        }
    }

    public function testWidgetsHoldTallScripts(): void
    {
        $r = $this->renderer($this->emContext(), true);
        $thai = 'ที่ปั่นน้ำผึ้ง';
        $wrapped = new Label(self::ARABIC);
        $wrapped->wrap = true;
        $wrapped->sizing = Sizing::wrap();
        $wrapped->sizing->fillWidth = true;
        $area = new TextArea('', $thai . "\nلغة عربية");
        $area->rows = 2;
        foreach ([new Label('لغة عربية'), new Label($thai), new Label('中文汉字'), new Button('متابعة'), new Button($thai), $wrapped, $area] as $widget) {
            $name = $widget::class . ' ' . ($widget instanceof Label ? $widget->text : ($widget instanceof Button ? $widget->label : ''));
            $root = new VBox();
            $root->addChild(new class extends Widget {
                public function measure(float $availableWidth, float $availableHeight, UIStyle $style): void
                {
                    $this->measuredWidth = 1.0;
                    $this->measuredHeight = 80.0;
                }

                public function layout(UIStyle $style): void {}

                public function draw(\PHPolygon\Rendering\Renderer2DInterface $renderer, UIStyle $style): void {}
            });
            $root->addChild($widget);
            $style = new UIStyle(fontSize: 24.0, fontName: 'default');
            if ($widget instanceof TextArea) {
                // Only the text may show: no field fill, no border.
                $style->backgroundColor = new Color(0.0, 0.0, 0.0, 0.0);
                $style->borderColor = new Color(0.0, 0.0, 0.0, 0.0);
            }
            $tree = new WidgetTree($root, $r, new Input(), 300.0, 460.0, $style);
            $pixels = $this->frame($r, static function () use ($tree): void {
                $tree->performLayout();
                $tree->draw();
            });
            $b = $widget->getBounds();
            [$top, $bottom] = $this->inkRows($pixels) ?? self::fail("nothing drawn: $name");
            self::assertGreaterThanOrEqual((int) floor($b->y), $top, "$name sticks out above");
            self::assertLessThanOrEqual((int) ceil($b->y + $b->height), $bottom, "$name sticks out below");
        }
    }

    private function context(): \VioContext
    {
        if (!function_exists('vio_read_pixels')) {
            self::markTestSkipped('vio extension not available.');
        }
        $this->ctx = VioTestContext::create(self::W, self::H) ?? self::markTestSkipped('no vio context.');

        return $this->ctx;
    }

    private function emContext(): \VioContext
    {
        if (!VioRenderer2D::vioSupportsFontEmSize()) {
            self::markTestSkipped('php-vio without VIO_HAS_FONT_EM_SIZE.');
        }

        return $this->context();
    }

    private function renderer(\VioContext $ctx, bool $em): VioRenderer2D
    {
        $r = new VioRenderer2D($ctx, 4096, $em);
        $r->loadFont('default', self::FONTS . 'Inter-Regular.ttf');
        foreach ([
            'noto-sans-sc' => 'noto-sans-cjk/NotoSansSC-Regular.otf',
            'noto-sans-arabic' => 'noto-sans-arabic/NotoSansArabic-Regular.ttf',
            'noto-sans-thai' => 'noto-sans-thai/NotoSansThai-Regular.ttf',
        ] as $name => $file) {
            $r->loadFont($name, self::FONTS . $file);
            $r->addFallbackFont('default', $name);
        }
        $r->setFont('default');

        return $r;
    }

    /** @param callable(VioRenderer2D): void $draw */
    private function frame(VioRenderer2D $r, callable $draw): string
    {
        // A few frames: the lazy glyph atlas fills on the first.
        for ($i = 0; $i < 3; $i++) {
            $r->beginFrame();
            $r->setFont('default');
            $r->setTextAlign(TextAlign::DEFAULT);
            $draw($r);
            $r->endFrame();
        }
        $pixels = vio_read_pixels($r->getContext());
        self::assertIsString($pixels);
        self::assertSame(self::W * self::H * 4, strlen($pixels));

        return $pixels;
    }

    /** @return list<array{int, int}> first and last row of every band of inked rows, top down */
    private function bands(string $pixels): array
    {
        $bands = [];
        $start = null;
        for ($y = 0; $y <= self::H; $y++) {
            $ink = false;
            for ($x = 0; $y < self::H && $x < self::W; $x++) {
                if (ord($pixels[($y * self::W + $x) * 4 + 1]) > 96) {
                    $ink = true;
                    break;
                }
            }
            if ($ink) {
                $start ??= $y;
            } elseif ($start !== null) {
                $bands[] = [$start, $y - 1];
                $start = null;
            }
        }

        return $bands;
    }

    /** @return array{int, int}|null topmost and bottommost inked row */
    private function inkRows(string $pixels): ?array
    {
        $bands = $this->bands($pixels);

        return $bands === [] ? null : [$bands[0][0], $bands[count($bands) - 1][1]];
    }

    private function inkHeight(string $pixels): int
    {
        [$top, $bottom] = $this->inkRows($pixels) ?? self::fail('no ink');

        return $bottom - $top + 1;
    }
}
