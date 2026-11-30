<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Command\DrawMesh;
use PHPolygon\Rendering\Command\DrawMeshInstanced;
use PHPolygon\Rendering\Quality\ShadowCascades;
use PHPolygon\Rendering\VioRenderer3D;

/**
 * The sun cascades drawn in one multiview pass (ShadowCascades::$multiview): the same
 * picture as the per-cascade loop, a third of the shadow draw calls. Skipped where the
 * backend has no multiview or layered depth targets.
 */
#[RequiresPhpExtension('vio')]
#[Group('native-gpu')]
#[Group('gpu')]
final class VioShadowMultiviewTest extends TestCase
{
    use ShadowRenderHarness;

    public static function setUpBeforeClass(): void
    {
        self::gpuBoot(['shader_model' => 6]);
        $ctx = self::$gpuCtx;
        if ($ctx === null || !defined('VIO_FEATURE_MULTIVIEW') || !vio_supports_feature($ctx, VIO_FEATURE_MULTIVIEW)
            || !vio_supports_feature($ctx, VIO_FEATURE_RENDER_TARGET_LAYERED)) {
            self::gpuShutdown();
            throw new \PHPUnit\Framework\SkippedWithMessageException('backend has no multiview / layered depth targets');
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::gpuShutdown();
    }

    private static function batch(string $key, float $x, float $z, float $scaleY = 3.0): DrawMeshInstanced
    {
        $m = Mat4::translation($x, 0.5 * $scaleY, $z)->multiply(Mat4::scaling(1.0, $scaleY, 1.0));

        return DrawMeshInstanced::flat('box', 'orange', $m->toArray(), 1, isStatic: true, staticKey: $key);
    }

    /** @param list<object> $draws */
    private function frame(VioRenderer3D $renderer, array $draws, float $eyeX = 0.0): string
    {
        return $this->renderShadowScene($renderer, $draws, new Vec3($eyeX, 5.0, 6.0), new Vec3(0.3, -1.0, 0.2), new Vec3($eyeX, 0.0, 0.0));
    }

    /** @return list<object> */
    private function scene(): array
    {
        return [
            $this->groundDraw(8.0),
            new DrawMesh('box', 'orange', Mat4::translation(-2.0, 1.5, -1.0)->multiply(Mat4::scaling(1.0, 3.0, 1.0))),
            self::batch('near', 3.0, -2.0),
            self::batch('mid', 30.0, 0.0),
            self::batch('far', 100.0, 0.0),
        ];
    }

    public function testOnePassDrawsTheSamePicture(): void
    {
        $loop = $this->shadowRenderer(new ShadowCascades());
        $reference = $this->frame($loop, $this->scene());
        $loopStats = $loop->shadowCascadeDrawStats();
        self::assertFalse($loop->multiviewShadowActive());
        $bare = $this->frame($loop, [$this->groundDraw(8.0)]);

        $mv = $this->shadowRenderer(new ShadowCascades(multiview: true));
        $image = $this->frame($mv, $this->scene());
        $stats = $mv->shadowCascadeDrawStats();
        if (!$mv->multiviewShadowActive()) {
            self::markTestSkipped('multiview shadows could not be set up on this backend (fell back to the per-cascade loop)');
        }

        self::assertSameShadows($bare, $reference, $image, 'one multiview pass and three cascade passes');

        // Every caster is drawn once, not once per cascade it reaches: the loop's largest cascade held them all.
        self::assertSame([max([0, ...$loopStats['draws']]), 0, 0], $stats['draws']);
        self::assertLessThan(array_sum($loopStats['draws']), array_sum($stats['draws']));
    }

    public function testFallsBackWhenCascadeResolutionsDiffer(): void
    {
        $renderer = $this->shadowRenderer(new ShadowCascades(multiview: true, resolutions: [512, 0, 0]));
        $image = $this->frame($renderer, $this->scene());
        self::assertFalse($renderer->multiviewShadowActive(), 'one layered target needs one resolution');
        self::assertSame(self::SW * self::SH * 4, strlen($image));
    }

    public function testStaticCacheWinsOverMultiview(): void
    {
        $renderer = $this->shadowRenderer(new ShadowCascades(multiview: true, staticCache: true));
        $this->frame($renderer, $this->scene());
        self::assertFalse($renderer->multiviewShadowActive());
        self::assertTrue($renderer->staticShadowCacheStats()['active']);
    }

    public function testDefaultIsOff(): void
    {
        self::assertFalse((new ShadowCascades())->multiview);
    }
}
