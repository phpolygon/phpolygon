<?php

declare(strict_types=1);

namespace PHPolygon\Tests\UI\Menu;

use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Effects\EffectRegistry;
use PHPolygon\Rendering\Renderer2DInterface;
use PHPolygon\UI\Menu\BackdropLayer;
use PHPolygon\UI\Menu\Menu;
use PHPolygon\UI\Menu\MenuBackdrop;
use PHPolygon\UI\Menu\MenuBackdropClock;
use PHPolygon\UI\Menu\MenuItem;
use PHPolygon\UI\Menu\MenuRenderer;
use PHPolygon\UI\Menu\MenuStyle;
use PHPolygon\UI\Menu\ParallaxBackdrop;
use PHPUnit\Framework\TestCase;

final class MenuBackdropTest extends TestCase
{
    protected function setUp(): void
    {
        EffectRegistry::setReducedMotion(false);
    }

    protected function tearDown(): void
    {
        EffectRegistry::setReducedMotion(false);
    }

    /** @var list<array<int, float|string>> offsets the layers of the last {@see render()} were drawn at */
    private array $drawn = [];

    private function backdrop(float $driftX = 10.0, float $wrapX = 0.0, float $depth = 0.5): ParallaxBackdrop
    {
        return (new ParallaxBackdrop())->addLayer(new BackdropLayer(
            function (Renderer2DInterface $r, float $w, float $h, float $dx, float $dy): void {
                $this->drawn[] = [$dx, $dy];
            },
            depth: $depth,
            driftX: $driftX,
            wrapX: $wrapX,
        ));
    }

    /** @return list<array<int, float|string>> */
    private function render(ParallaxBackdrop $backdrop, float $time, bool $reduced): array
    {
        $this->drawn = [];
        $backdrop->draw(new LoggingRenderer2D(1280, 720), $time, $reduced);

        return $this->drawn;
    }

    public function testLayersDriftWithTime(): void
    {
        $backdrop = $this->backdrop(10.0);
        self::assertSame([[0.0, 0.0]], $this->render($backdrop, 0.0, false));
        self::assertSame([[50.0, 0.0]], $this->render($backdrop, 5.0, false));
    }

    public function testWrapDrawsSeamlessCopies(): void
    {
        $backdrop = $this->backdrop(100.0, 800.0);
        $copies = $this->render($backdrop, 10.0, false);          // 1000 px of drift = 200 after the loop
        self::assertSame([[-600.0, 0.0], [200.0, 0.0], [1000.0, 0.0]], $copies);
    }

    public function testPointerShiftsLayersByDepth(): void
    {
        $far = $this->backdrop(0.0, 0.0, 0.0);
        $near = $this->backdrop(0.0, 0.0, 1.0);
        $far->setPointer(1.0, -1.0);
        $near->setPointer(1.0, -1.0);
        self::assertSame([[0.0, 0.0]], $this->render($far, 0.0, false));
        self::assertSame([[24.0, -24.0]], $this->render($near, 0.0, false));

        $near->setPointerPixels(1280.0, 720.0, 1280.0, 720.0);
        self::assertSame([[24.0, 24.0]], $this->render($near, 0.0, false));
    }

    public function testReducedMotionDrawsTheSameStillFrameWhateverTheTime(): void
    {
        $backdrop = $this->backdrop(37.0, 640.0, 1.0);
        $backdrop->addLayer(new BackdropLayer(function (Renderer2DInterface $r, float $w, float $h, float $dx, float $dy): void {
            $this->drawn[] = ['sway', $dx, $dy];
        }, swayX: 5.0, swayY: 3.0, swayPeriod: 2.0));
        $backdrop->setPointer(0.7, 0.2);
        $a = $this->render($backdrop, 0.0, true);
        $b = $this->render($backdrop, 123.456, true);
        self::assertSame($a, $b);
        self::assertNotSame($a, $this->render($backdrop, 3.3, false));
    }

    public function testSwayNeverExceedsTwoHertz(): void
    {
        $layer = new BackdropLayer(static function (): void {}, swayX: 10.0, swayPeriod: 0.01);
        // A period below 0.5 s is raised to 0.5 s: one full cycle needs a whole half second.
        [$quarter] = $layer->offsetAt(0.125);
        [$half] = $layer->offsetAt(0.5);
        self::assertEqualsWithDelta(10.0, $quarter, 1e-9);
        self::assertEqualsWithDelta(0.0, $half, 1e-9);
    }

    public function testClockFollowsTheEnginesReducedMotionSetting(): void
    {
        $clock = new MenuBackdropClock();
        $clock->advance(1.5);
        $clock->advance(0.5);
        self::assertSame(2.0, $clock->time());
        self::assertFalse($clock->reducedMotion());

        EffectRegistry::setReducedMotion(true);
        $clock->advance(10.0);
        self::assertSame(0.0, $clock->time());
        self::assertTrue($clock->reducedMotion());

        EffectRegistry::setReducedMotion(false);
        self::assertSame(2.0, $clock->time(), 'the time it had before is still there');
        $clock->reset();
        self::assertSame(0.0, $clock->time());
    }

    public function testRendererDrawsTheBackdropFirstAndPassesTimeAndFlag(): void
    {
        $seen = [];
        $backdrop = new class ($seen) implements MenuBackdrop {
            /** @param list<string> $seen */
            public function __construct(private array &$seen) {}

            public function draw(Renderer2DInterface $renderer, float $time, bool $reducedMotion): void
            {
                $this->seen[] = sprintf('%.1f %s', $time, $reducedMotion ? 'reduced' : 'full');
                $renderer->drawRect(0.0, 0.0, 10.0, 10.0, Color::rgba(1, 2, 3));
            }
        };
        $clock = new MenuBackdropClock();
        $clock->advance(2.5);
        $renderer = new LoggingRenderer2D(1280, 720);
        MenuRenderer::draw($renderer, new Menu('m', [MenuItem::action('a', 'A')]), new MenuStyle(), backdrop: $backdrop, clock: $clock);
        self::assertSame(['2.5 full'], $seen);
        // First thing in the log is the save of the whole draw, then the backdrop's own save, its rect, the restore.
        self::assertSame(['save', 'save'], array_slice($renderer->log, 0, 2));
        self::assertStringStartsWith('rect 0 0 10 10', $renderer->log[2]);
        self::assertSame('restore', $renderer->log[3]);

        EffectRegistry::setReducedMotion(true);
        MenuRenderer::draw(new LoggingRenderer2D(1280, 720), new Menu('m', [MenuItem::action('a', 'A')]), new MenuStyle(), backdrop: $backdrop, clock: $clock);
        self::assertSame(['2.5 full', '0.0 reduced'], $seen);
    }

    public function testWithoutAClockTheBackdropGetsTimeZeroAndTheEngineSetting(): void
    {
        $seen = [];
        $backdrop = new class ($seen) implements MenuBackdrop {
            /** @param list<string> $seen */
            public function __construct(private array &$seen) {}

            public function draw(Renderer2DInterface $renderer, float $time, bool $reducedMotion): void
            {
                $this->seen[] = sprintf('%.1f %s', $time, $reducedMotion ? 'reduced' : 'full');
            }
        };
        EffectRegistry::setReducedMotion(true);
        MenuRenderer::draw(new LoggingRenderer2D(1280, 720), new Menu('m', [MenuItem::action('a', 'A')]), new MenuStyle(), backdrop: $backdrop);
        self::assertSame(['0.0 reduced'], $seen);
    }
}
