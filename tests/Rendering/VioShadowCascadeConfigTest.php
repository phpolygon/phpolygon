<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use PHPolygon\Math\Mat4;
use PHPolygon\Rendering\Command\DrawMesh;
use PHPolygon\Rendering\Quality\ShadowCascades;

/**
 * Cascade layout of the sun shadow (GraphicsSettings::$shadowCascades): count,
 * extents, resolution per cascade, shadowDistance. The default layout is the
 * renderer's historic one; a smaller layout is compared on a scene that lies
 * inside the first cascade, where every layout selects the same depth map.
 * One renderer serves the class: each test swaps its settings, so the deferred
 * rebuild of the shadow targets is what every comparison goes through.
 */
#[RequiresPhpExtension('vio')]
#[Group('native-gpu')]
#[Group('gpu')]
final class VioShadowCascadeConfigTest extends TestCase
{
    use ShadowRenderHarness;

    public static function setUpBeforeClass(): void
    {
        self::gpuBoot();
    }

    public static function tearDownAfterClass(): void
    {
        self::gpuShutdown();
    }

    /** Camera 6 m from the scene: everything stays inside the first cascade's blend-free range (13 m). */
    /** @param list<object> $draws */
    private function frame(\PHPolygon\Rendering\VioRenderer3D $renderer, array $draws): string
    {
        return $this->renderShadowScene($renderer, $draws, new \PHPolygon\Math\Vec3(0.0, 5.0, 6.0));
    }

    /** @return list<DrawMesh> a ground (8 m) and two boxes around the origin */
    private function nearScene(): array
    {
        return [
            $this->groundDraw(8.0),
            new DrawMesh('box', 'orange', Mat4::translation(0.0, 0.5, 0.0)),
            new DrawMesh('box', 'orange', Mat4::translation(3.0, 1.0, -2.0)),
        ];
    }

    public function testDefaultLayoutIsThreeHistoricCascades(): void
    {
        $renderer = $this->shadowRenderer();
        $this->frame($renderer, $this->nearScene());

        self::assertSame([15.0, 50.0, 150.0], self::rendererProperty($renderer, 'cascadeSizes'));
        $targets = self::cascadeTargets($renderer);
        self::assertCount(3, $targets);
        foreach ($targets as $t) {
            self::assertSame(1024, self::targetWidth($t), 'tier resolution (Low)');
        }
    }

    public function testFewerCascadesDrawTheSameWhereTheFirstCascadeDecides(): void
    {
        $three = $this->frame($this->shadowRenderer(), $this->nearScene());
        $ground = $this->frame($this->shadowRenderer(), [$this->groundDraw(8.0)]);

        $renderer = $this->shadowRenderer(new ShadowCascades([15.0]));
        $oneImage = $this->frame($renderer, $this->nearScene());
        self::assertCount(1, self::cascadeTargets($renderer));
        $two = $this->frame($this->shadowRenderer(new ShadowCascades([15.0, 50.0])), $this->nearScene());

        self::assertSame(md5($three), md5($oneImage), 'one cascade: pixel-identical inside the first cascade');
        self::assertSame(md5($three), md5($two), 'two cascades: pixel-identical inside the first cascade');
        // The shadows are really there: a lit scene is not an empty one.
        self::assertGreaterThan(0, self::imageDiff($three, $ground));
    }

    public function testCascadeResolutionIsPerCascade(): void
    {
        $renderer = $this->shadowRenderer(new ShadowCascades(resolutions: [512, 0, 2048]));
        $this->frame($renderer, $this->nearScene());

        $targets = self::cascadeTargets($renderer);
        self::assertSame([512, 1024, 2048], array_map(self::targetWidth(...), $targets));
        self::assertSame([512, 2048, 2048], self::rendererProperty($renderer, 'cascadeSnapRes'), 'own resolution snaps to its own texels, the rest keeps the 2048 grid');
    }

    public function testShadowDistanceCapsCascadesOnlyWhenHonoured(): void
    {
        $renderer = $this->shadowRenderer(new ShadowCascades(), shadowDistance: 40.0);
        $this->frame($renderer, $this->nearScene());
        self::assertSame([15.0, 50.0, 150.0], self::rendererProperty($renderer, 'cascadeSizes'), 'default: shadowDistance is not read');

        $renderer = $this->shadowRenderer(new ShadowCascades(honourShadowDistance: true), shadowDistance: 40.0);
        $this->frame($renderer, $this->nearScene());
        self::assertSame([15.0, 40.0], self::rendererProperty($renderer, 'cascadeSizes'));
        self::assertCount(2, self::cascadeTargets($renderer));
    }

    public function testChangingTheLayoutRebuildsTheTargetsAtTheNextFrame(): void
    {
        $renderer = $this->shadowRenderer();
        $before = $this->frame($renderer, $this->nearScene());
        self::assertCount(3, self::cascadeTargets($renderer));

        $renderer = $this->shadowRenderer(new ShadowCascades([15.0, 50.0]));
        // Deferred: nothing is freed while a frame may still be open.
        self::assertCount(3, self::cascadeTargets($renderer));

        $after = $this->frame($renderer, $this->nearScene());
        self::assertSame([15.0, 50.0], self::rendererProperty($renderer, 'cascadeSizes'));
        self::assertCount(2, self::cascadeTargets($renderer));
        self::assertSame(md5($before), md5($after));

        $renderer = $this->shadowRenderer();
        $this->frame($renderer, $this->nearScene());
        self::assertCount(3, self::cascadeTargets($renderer), 'back to the default layout');
    }
}
