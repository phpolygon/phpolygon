<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Branding;

use PHPolygon\Branding\CodeStreamStudioSplash;
use PHPolygon\Branding\StudioSplashInterface;
use PHPolygon\Branding\StudioSplashStyle;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\NullRenderer2D;
use PHPUnit\Framework\TestCase;

/** Records draw calls of the splash; geometry comes from NullRenderer2D's text estimate. */
final class RecordingSplashRenderer extends NullRenderer2D
{
    /** @var list<array{string, float, float, Color}> text, x, y, colour */
    public array $texts = [];
    /** @var list<array{float, float, float, float, Color}> */
    public array $rects = [];
    /** @var list<string> */
    public array $fonts = [];

    public function drawRect(float $x, float $y, float $w, float $h, Color $color): void
    {
        $this->rects[] = [$x, $y, $w, $h, $color];
    }

    public function drawText(string $text, float $x, float $y, float $size, Color $color): void
    {
        $this->texts[] = [$text, $x, $y, $color];
    }

    public function drawTextCentered(string $text, float $cx, float $cy, float $size, Color $color): void
    {
        $this->texts[] = [$text, $cx, $cy, $color];
    }

    public function setFont(string $name): void
    {
        $this->fonts[] = $name;
    }
}

final class CodeStreamStudioSplashTest extends TestCase
{
    private function splash(?StudioSplashStyle $style = null): CodeStreamStudioSplash
    {
        return new CodeStreamStudioSplash($style ?? StudioSplashStyle::mint('Acme Studio'));
    }

    public function testImplementsInterface(): void
    {
        $this->assertInstanceOf(StudioSplashInterface::class, $this->splash());
    }

    public function testDefaultDurationIsSumOfPhases(): void
    {
        $this->assertEqualsWithDelta(3.8, $this->splash()->getDuration(), 1e-9);
    }

    public function testCustomTimingsAndClamping(): void
    {
        $s = new CodeStreamStudioSplash(StudioSplashStyle::mint('X'), fadeInSeconds: -1.0, animationSeconds: 0.0, holdSeconds: 1.0, fadeOutSeconds: 0.5);
        // fadeIn clamps to 0, animation to 0.1
        $this->assertEqualsWithDelta(1.6, $s->getDuration(), 1e-9);
    }

    public function testSkipGuard(): void
    {
        $s = $this->splash();
        $this->assertFalse($s->isSkippable(0.0));
        $this->assertFalse($s->isSkippable(0.39));
        $this->assertTrue($s->isSkippable(0.4));
        $this->assertTrue($s->isSkippable(3.0));
    }

    public function testAccentPresetsUseOneAccent(): void
    {
        $mint = StudioSplashStyle::mint('Acme');
        $gold = StudioSplashStyle::gold('Acme');

        $this->assertEquals(new Color(0.30, 0.85, 0.75), $mint->accent);
        $this->assertEquals(new Color(0.96, 0.83, 0.46), $gold->accent);

        foreach ([$mint, $gold] as $style) {
            // Core is constant, stream is the dimmed accent, never the other one.
            $this->assertEquals(new Color(0.04, 0.07, 0.09), $style->background);
            $this->assertEquals(new Color(0.95, 0.95, 0.92), $style->foreground);
            $this->assertSame($style->accent->r, $style->streamColor->r);
            $this->assertSame($style->accent->g, $style->streamColor->g);
            $this->assertSame($style->accent->b, $style->streamColor->b);
            $this->assertSame(StudioSplashStyle::STREAM_ALPHA, $style->streamColor->a);
        }
    }

    public function testPresetCarriesTokensAndAttribution(): void
    {
        $style = StudioSplashStyle::gold('Acme', ['hack()'], 'Powered by X');
        $this->assertSame(['hack()'], $style->streamTokens);
        $this->assertSame('Powered by X', $style->attribution);
        $this->assertSame('semibold', $style->wordmarkFontId);
        $this->assertSame('regular', $style->streamFontId);
    }

    public function testFirstFrameIsTransparentBackgroundOnly(): void
    {
        $r = new RecordingSplashRenderer(800, 600);
        $this->splash()->render($r, 0.0);

        $this->assertCount(1, $r->rects);
        $this->assertSame([0.0, 0.0, 800.0, 600.0], array_slice($r->rects[0], 0, 4));
        $this->assertSame(0.0, $r->rects[0][4]->a);
        $this->assertSame([], $r->texts);
    }

    public function testBackgroundUsesStyleColour(): void
    {
        $bg = new Color(0.1, 0.2, 0.3);
        $style = new StudioSplashStyle('Acme', $bg, new Color(1, 1, 1), new Color(1, 0, 0), new Color(1, 0, 0, 0.5));
        $r = new RecordingSplashRenderer();
        $this->splash($style)->render($r, 1.0);

        $c = $r->rects[0][4];
        $this->assertSame([0.1, 0.2, 0.3, 1.0], [$c->r, $c->g, $c->b, $c->a]);
    }

    public function testMidFrameDrawsStreamAndPartialWordmark(): void
    {
        $r = new RecordingSplashRenderer(1280, 720);
        // 0.3 fade + 1.0 s animation: 12 chars at 2.5*0.7/12 s each => 6 typed.
        $this->splash(StudioSplashStyle::mint('Mennen Games'))->render($r, 1.3);

        $this->assertContains('semibold', $r->fonts);
        $this->assertContains('regular', $r->fonts);

        $single = array_values(array_filter($r->texts, static fn(array $t) => mb_strlen($t[0]) === 1));
        $this->assertSame(['M', 'e', 'n', 'n', 'e', 'n'], array_map(static fn(array $t) => $t[0], $single));

        // Stream rows: 22 rows, two copies each.
        $stream = array_filter($r->texts, static fn(array $t) => mb_strlen($t[0]) > 1);
        $this->assertCount(44, $stream);
    }

    public function testAccentOnlyOnWordInitials(): void
    {
        $style = StudioSplashStyle::gold('Mennen Games');
        $r = new RecordingSplashRenderer();
        $this->splash($style)->render($r, 3.0);

        $single = array_values(array_filter($r->texts, static fn(array $t) => mb_strlen($t[0]) === 1));
        $this->assertCount(12, $single);
        foreach ($single as $i => [$ch, , , $color]) {
            $isInitial = $i === 0 || $i === 7;
            $this->assertEqualsWithDelta($isInitial ? $style->accent->g : $style->foreground->g, $color->g, 1e-9, "char #$i '$ch'");
        }
    }

    public function testNoCaretOnceWordIsComplete(): void
    {
        $r = new RecordingSplashRenderer();
        $this->splash()->render($r, 3.0);
        // Rects: full-viewport fill + wordmark backdrop only.
        $this->assertCount(2, $r->rects);
    }

    public function testAttributionDrawnOnlyWhenSet(): void
    {
        $plain = new RecordingSplashRenderer();
        $this->splash()->render($plain, 2.0);
        $texts = array_map(static fn(array $t) => $t[0], $plain->texts);
        $this->assertNotContains('Powered by X', $texts);

        $with = new RecordingSplashRenderer();
        $this->splash(StudioSplashStyle::mint('Acme', [], 'Powered by X'))->render($with, 2.0);
        $texts = array_map(static fn(array $t) => $t[0], $with->texts);
        $this->assertContains('Powered by X', $texts);
    }

    public function testStreamTokensAppearInRows(): void
    {
        $r = new RecordingSplashRenderer();
        $this->splash(StudioSplashStyle::mint('Acme', ['ZZ_TITLE_TOKEN()']))->render($r, 2.0);
        $joined = implode('', array_map(static fn(array $t) => $t[0], $r->texts));
        $this->assertStringContainsString('ZZ_TITLE_TOKEN()', $joined);
    }

    public function testRenderIsDeterministicAcrossInstances(): void
    {
        $a = new RecordingSplashRenderer();
        $b = new RecordingSplashRenderer();
        $this->splash()->render($a, 1.7);
        $this->splash()->render($b, 1.7);
        $this->assertEquals($a->texts, $b->texts);
        $this->assertEquals($a->rects, $b->rects);
    }

    public function testStreamMovesWithElapsedTime(): void
    {
        $a = new RecordingSplashRenderer();
        $b = new RecordingSplashRenderer();
        $splash = $this->splash();
        $splash->render($a, 1.0);
        $splash->render($b, 1.5);
        $this->assertNotEquals($a->texts[0][1], $b->texts[0][1]);
    }

    public function testFadeOutEndsTransparent(): void
    {
        $r = new RecordingSplashRenderer();
        $s = $this->splash();
        $s->render($r, $s->getDuration());
        $this->assertCount(1, $r->rects);
        $this->assertSame(0.0, $r->rects[0][4]->a);
        $this->assertSame([], $r->texts);
    }

    public function testElapsedBeyondDurationIsClamped(): void
    {
        $a = new RecordingSplashRenderer();
        $s = $this->splash();
        $s->render($a, 999.0);
        $this->assertCount(1, $a->rects);
    }

    public function testEngineConfigAcceptsSplash(): void
    {
        $splash = $this->splash();
        $config = new \PHPolygon\EngineConfig(studioSplash: $splash);
        $this->assertSame($splash, $config->studioSplash);
    }
}
