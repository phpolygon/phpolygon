<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use PHPolygon\Rendering\VioRenderer2D;
use ReflectionProperty;

/**
 * A string that needs a fallback opens only the fallbacks that draw characters of
 * it. Every opened font costs PHP memory per size (a CJK face 10-24 MB, php-vio
 * 2.53.0); opening the whole chain for any uncovered character took an interface
 * with many text sizes past its memory limit in a language that needs one small
 * fallback.
 */
#[RequiresPhpExtension('vio')]
#[Group('gpu')]
final class VioRenderer2DFallbackAtlasTest extends TestCase
{
    private const string FONTS = __DIR__ . '/../../resources/fonts';

    /** Chain order of a consumer that lists the CJK faces before the others. */
    private const array FALLBACKS = [
        'sc' => '/noto-sans-cjk/NotoSansSC-Regular.otf',
        'kr' => '/noto-sans-cjk/NotoSansKR-Regular.otf',
        'arabic' => '/noto-sans-arabic/NotoSansArabic-Regular.ttf',
        'thai' => '/noto-sans-thai/NotoSansThai-Regular.ttf',
    ];

    private ?\VioContext $ctx = null;

    protected function setUp(): void
    {
        if (!function_exists('vio_font_face') || !function_exists('vio_font_has_glyph')) {
            self::markTestSkipped('php-vio without vio_font_face');
        }
        $this->ctx = VioTestContext::create(64, 64);
        if ($this->ctx === null) {
            self::markTestSkipped('vio_create(headless) unavailable');
        }
    }

    protected function tearDown(): void
    {
        if ($this->ctx !== null) {
            vio_destroy($this->ctx);
            $this->ctx = null;
        }
    }

    /** @param list<string> $fallbacks */
    private function renderer(array $fallbacks = ['sc', 'kr', 'arabic', 'thai'], bool $emSize = false): VioRenderer2D
    {
        assert($this->ctx !== null);
        $renderer = new VioRenderer2D($this->ctx, fontEmSizeRequested: $emSize);
        $renderer->loadFont('regular', self::FONTS . '/Inter-Regular.ttf');
        foreach ($fallbacks as $name) {
            $renderer->loadFont($name, self::FONTS . self::FALLBACKS[$name]);
            $renderer->addFallbackFont('regular', $name);
        }
        $renderer->setFont('regular');

        return $renderer;
    }

    /** @return list<string> names of the fonts the renderer has opened, sorted */
    private function opened(VioRenderer2D $renderer): array
    {
        /** @var array<string, \VioFont> $cache */
        $cache = (new ReflectionProperty(VioRenderer2D::class, 'fontCache'))->getValue($renderer);
        $names = array_values(array_unique(array_map(
            static fn (string $key): string => explode(':', $key)[0],
            array_keys($cache),
        )));
        sort($names);

        return $names;
    }

    public function testArabicTextOpensOnlyTheArabicFallback(): void
    {
        $renderer = $this->renderer();
        foreach ([12.0, 20.0, 32.0] as $size) {
            $renderer->measureText('حاول مجددًا f($a)', $size);
        }

        self::assertSame(['arabic', 'regular'], $this->opened($renderer));
    }

    public function testAHanCharacterOpensOnlyTheFirstFaceThatHasIt(): void
    {
        $renderer = $this->renderer();
        $renderer->measureText('保存 Save', 16.0);

        self::assertSame(['regular', 'sc'], $this->opened($renderer));
    }

    public function testEveryScriptOfAStringGetsItsFallback(): void
    {
        $renderer = $this->renderer();
        $renderer->measureText('한 ก م', 16.0);

        self::assertSame(['arabic', 'kr', 'regular', 'thai'], $this->opened($renderer));
    }

    public function testACharacterNoFontHasOpensNoFallback(): void
    {
        $renderer = $this->renderer();
        // U+0E81 (Lao) is in none of these fonts, and a line break is never drawn.
        $renderer->measureTextBox("\u{0E81}\na", 400.0, 16.0);

        self::assertSame(['regular'], $this->opened($renderer));
    }

    public function testTheWidthIsThatOfTheWholeChain(): void
    {
        $text = 'تلميح (0/3) – $language';
        $all = $this->renderer()->measureText($text, 24.0)->width;
        $only = $this->renderer(['arabic'])->measureText($text, 24.0)->width;

        self::assertGreaterThan(0.0, $all);
        self::assertSame($only, $all);
    }

    public function testLineMetricsOpenOnlyTheFallbackInUse(): void
    {
        if (!VioRenderer2D::vioSupportsFontEmSize()) {
            self::markTestSkipped('php-vio without em_size fonts');
        }
        $renderer = $this->renderer(emSize: true);
        self::assertNotNull($renderer->textLineMetrics('مرحبا', 16.0));

        self::assertSame(['arabic', 'regular'], $this->opened($renderer));
    }
}
