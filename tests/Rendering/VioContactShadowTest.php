<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Geometry\CylinderMesh;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Command\DrawMesh;
use PHPolygon\Rendering\Command\SetAmbientLight;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\Command\SetDirectionalLight;
use PHPolygon\Rendering\CubemapRegistry;
use PHPolygon\Rendering\GraphicsSettings;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\Quality\ScreenSpaceAO;
use PHPolygon\Rendering\Quality\ShadowQuality;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\VioRenderer3D;

/**
 * Screen-space contact shadows (MRT composite). Every frame is rendered with and without them
 * (PHPOLYGON_CONTACT_SHADOWS=0); the difference is what they darken. The scenes are boxes and
 * tubes on a flat floor, so the test knows from geometry alone where nothing can occlude the sun
 * (no darkening allowed: speckles) and where an object certainly does (darkening required).
 * Shadow maps are off. PHPOLYGON_TEST_VIO_BACKEND / _ADAPTER pick the context.
 */
#[RequiresPhpExtension('vio')]
#[Group('gpu')]
final class VioContactShadowTest extends TestCase
{
    private const W = 640;
    private const H = 360;
    /** A pixel counts as darkened above this difference (8-bit green). */
    private const DARK = 8;
    private const FOV = 60.0;

    private ?\VioContext $ctx = null;
    private ?VioRenderer3D $renderer = null;

    protected function setUp(): void
    {
        $ctx = VioTestContext::create(self::W, self::H, ['shader_cache' => sys_get_temp_dir() . '/phpolygon-test-shader-cache']);
        if ($ctx === null) {
            $this->markTestSkipped('vio_create(headless) unavailable');
        }
        if (vio_backend_name($ctx) === 'opengl' || !defined('VIO_FEATURE_MRT') || !vio_supports_feature($ctx, VIO_FEATURE_MRT)) {
            vio_destroy($ctx);
            $this->markTestSkipped('contact shadows run on the MRT path only');
        }
        $this->ctx = $ctx;
        putenv('PHPOLYGON_VIO_MRT=1');
        putenv('PHPOLYGON_SSAO=1');
        MeshRegistry::clear();
        MaterialRegistry::clear();
        CubemapRegistry::clear();
        MeshRegistry::register('box', BoxMesh::generate(1.0, 1.0, 1.0));
        MeshRegistry::register('tube', CylinderMesh::generate(0.5, 1.0, 24));
        MaterialRegistry::register('grey', new Material(albedo: new Color(0.5, 0.5, 0.5), roughness: 1.0, useEnvironmentMap: false));
    }

    protected function tearDown(): void
    {
        putenv('PHPOLYGON_VIO_MRT');
        putenv('PHPOLYGON_SSAO');
        putenv('PHPOLYGON_CONTACT_SHADOWS');
        $this->renderer = null;
        MaterialRegistry::clear();
        MeshRegistry::clear();
        if ($this->ctx !== null) {
            vio_destroy($this->ctx);
            $this->ctx = null;
        }
    }

    /**
     * Thin posts close to the camera over a floor that ends against the sky. The march is 0.6 m
     * long and a surface is at most about 0.3 m thick to it, so no floor pixel farther than a
     * metre behind the posts has anything that could shadow it.
     */
    public function testNoSpecklesBehindThinOccludersAndAtTheSkyLine(): void
    {
        $eye = new Vec3(0.0, 1.6, 0.0);
        $target = new Vec3(0.0, 0.6, -4.0);
        $posts = [];
        foreach ([-0.35, 0.0, 0.35] as $x) {
            $posts[] = [new Vec3($x, 0.8, -1.8), new Vec3(0.06, 1.6, 0.06)];
        }
        $added = $this->darkening($eye, $target, new Vec3(0.4, 0.8, 0.35), $posts);

        $speckles = 0;
        $checked = 0;
        $this->eachFloorPixel($eye, $target, static function (int $i, Vec3 $point, float $depth, array $ray) use ($added, $posts, &$speckles, &$checked): void {
            if ($depth < 3.2 || self::rayHitsBox($ray, $posts, 0.03, 100.0)) {
                return;
            }
            $checked++;
            $speckles += $added[$i] > self::DARK ? 1 : 0;
        });

        self::assertGreaterThan(40000, $checked);
        self::assertLessThanOrEqual(4, $speckles, "$speckles of $checked floor pixels darkened where nothing can occlude them");
    }

    /** @return array<string, array{0: Vec3}> direction toward the sun */
    public static function lowSuns(): array
    {
        return [
            'sun to the side' => [new Vec3(0.95, 0.07, 0.3)],
            'sun ahead' => [new Vec3(-0.05, 0.07, -1.0)],
            'sun behind' => [new Vec3(-0.1, 0.06, 1.0)],
        ];
    }

    /** A bare floor cannot shadow itself, however flat the sun stands. */
    #[DataProvider('lowSuns')]
    public function testABareFloorUnderALowSunStaysClean(Vec3 $toSun): void
    {
        $added = $this->darkening(new Vec3(0.0, 8.0, 0.0), new Vec3(0.0, 7.0, -6.0), $toSun, []);

        $dark = count(array_filter($added, static fn(int $d): bool => $d > self::DARK));
        self::assertLessThanOrEqual(4, $dark, "$dark pixels of a bare floor darkened");
    }

    /** @return array<string, array{0: float}> elevation of the sun in degrees */
    public static function elevations(): array
    {
        return ['low sun' => [10.0], 'middle sun' => [25.0], 'high sun' => [50.0]];
    }

    /** Small objects resting on the floor keep their contact shadow, at a low sun as well. */
    #[DataProvider('elevations')]
    public function testSmallObjectsStayGrounded(float $elevation): void
    {
        $eye = new Vec3(0.0, 1.2, 0.0);
        $target = new Vec3(0.0, 0.0, -2.0);
        $toSun = new Vec3(cos(deg2rad($elevation)), sin(deg2rad($elevation)), 0.0);
        $boxes = [];
        foreach ([-0.5, 0.2] as $x) {
            $boxes[] = [new Vec3($x, 0.05, -1.8), new Vec3(0.12, 0.1, 0.2)];
        }
        $added = $this->darkening($eye, $target, $toSun, $boxes);

        $shadowed = 0;
        $darkened = 0;
        $this->eachFloorPixel($eye, $target, static function (int $i, Vec3 $point, float $depth, array $ray) use ($added, $boxes, $toSun, &$shadowed, &$darkened): void {
            // Seen directly (not behind a box) and certainly in its shadow: the sun ray from the
            // floor hits the box, well inside its outline and well before the march ends.
            if (self::rayHitsBox($ray, $boxes, 0.01, 100.0) || !self::segmentHitsBox($point, $toSun, 0.05, 0.4, $boxes, -0.015)) {
                return;
            }
            $shadowed++;
            $darkened += $added[$i] > self::DARK ? 1 : 0;
        });

        self::assertGreaterThan(40, $shadowed, 'the scene shows floor in the shadow of the boxes');
        self::assertGreaterThan(0.85, $darkened / $shadowed, "$darkened of $shadowed shadowed floor pixels darkened");
    }

    /**
     * Occluders thinner than a march step (a row of thin tubes in front of one another) are met by
     * some pixels' samples and missed by their neighbours'. That has to average out: hardly any
     * pixel may stand out from its 3x3 neighbourhood.
     */
    public function testTheMarchPatternIsFiltered(): void
    {
        $eye = new Vec3(0.0, 1.5, 0.0);
        $target = new Vec3(0.0, 0.9, -2.0);
        $draws = [];
        for ($i = 0; $i < 8; $i++) {
            $draws[] = new DrawMesh('tube', 'grey', Mat4::translation(0.05 + 0.03 * $i, 1.2 - 0.025 * $i, -0.7 - 0.07 * $i)
                ->multiply(Mat4::scaling(0.025, 0.22, 0.025)));
        }
        // Posts that stand on the floor: the far end of their shadow is where the march runs out.
        $posts = [[new Vec3(-0.45, 0.4, -1.8), new Vec3(0.1, 0.8, 0.1)], [new Vec3(-0.15, 0.4, -1.8), new Vec3(0.1, 0.8, 0.1)]];
        $added = $this->darkening($eye, $target, new Vec3(0.4, 0.8, 0.35), $posts, $draws);

        $dark = 0;
        $standingOut = 0;
        for ($y = 1; $y < self::H - 1; $y++) {
            for ($x = 1; $x < self::W - 1; $x++) {
                $i = $y * self::W + $x;
                $around = [
                    $added[$i - self::W - 1], $added[$i - self::W], $added[$i - self::W + 1],
                    $added[$i - 1], $added[$i], $added[$i + 1],
                    $added[$i + self::W - 1], $added[$i + self::W], $added[$i + self::W + 1],
                ];
                $dark += $added[$i] > self::DARK ? 1 : 0;
                sort($around);
                $standingOut += abs($added[$i] - $around[4]) > self::DARK ? 1 : 0;
            }
        }

        self::assertGreaterThan(500, $dark, 'the contact shadows are there');
        self::assertLessThan(0.02, $standingOut / $dark, "$standingOut pixels stand out from their neighbourhood, $dark darkened");
    }

    /**
     * What the contact shadows darken, per pixel: green of the frame without them minus with them.
     *
     * @param list<array{0: Vec3, 1: Vec3}> $boxes centre and size
     * @param list<DrawMesh>                $draws further geometry
     * @return list<int>
     */
    private function darkening(Vec3 $eye, Vec3 $target, Vec3 $toSun, array $boxes, array $draws = []): array
    {
        self::assertNotNull($this->ctx);
        $list = new RenderCommandList();
        $list->add(new SetCamera(
            Mat4::lookAt($eye, $target, new Vec3(0.0, 1.0, 0.0)),
            Mat4::perspective(deg2rad(self::FOV), self::W / self::H, 0.1, 200.0),
        ));
        $list->add(new SetAmbientLight(new Color(1.0, 1.0, 1.0), 0.2));
        $list->add(new SetDirectionalLight(new Vec3(-$toSun->x, -$toSun->y, -$toSun->z), new Color(1.0, 1.0, 1.0), 3.0));
        // The floor: top face at y = 0, its far edge against the sky at z = -60.
        $list->add(new DrawMesh('box', 'grey', Mat4::translation(0.0, -0.5, -25.0)->multiply(Mat4::scaling(80.0, 1.0, 70.0))));
        foreach ($boxes as [$centre, $size]) {
            $list->add(new DrawMesh('box', 'grey', Mat4::translation($centre->x, $centre->y, $centre->z)
                ->multiply(Mat4::scaling($size->x, $size->y, $size->z))));
        }
        foreach ($draws as $draw) {
            $list->add($draw);
        }

        $this->renderer ??= new VioRenderer3D($this->ctx, self::W, self::H);
        $this->renderer->applySettings(new GraphicsSettings(
            shadowQuality: ShadowQuality::Off,
            ambientOcclusion: ScreenSpaceAO::Medium,
            bloom: false,
        ));
        $clear = new Color(0.3, 0.4, 0.6, 1.0);
        putenv('PHPOLYGON_CONTACT_SHADOWS=0');
        $without = $this->renderer->renderToImage($list, self::W, self::H, $clear);
        putenv('PHPOLYGON_CONTACT_SHADOWS');
        $with = $this->renderer->renderToImage($list, self::W, self::H, $clear);
        self::assertTrue($this->renderer->mrtActive(), 'the frame took the MRT path');
        self::assertSame(self::W * self::H * 4, strlen($with));

        $added = [];
        for ($i = 0, $n = self::W * self::H; $i < $n; $i++) {
            $added[] = ord($without[$i * 4 + 1]) - ord($with[$i * 4 + 1]);
        }

        return $added;
    }

    /**
     * Calls $visit(pixel index, floor point, view depth, view ray) for every pixel whose view ray
     * reaches the floor plane y = 0 within its extent.
     *
     * @param callable(int, Vec3, float, array{0: Vec3, 1: Vec3}): void $visit
     */
    private function eachFloorPixel(Vec3 $eye, Vec3 $target, callable $visit): void
    {
        $f = $target->sub($eye)->normalize();
        $r = $f->cross(new Vec3(0.0, 1.0, 0.0))->normalize();
        $u = $r->cross($f);
        $half = tan(deg2rad(self::FOV) / 2.0);
        for ($y = 0; $y < self::H; $y++) {
            for ($x = 0; $x < self::W; $x++) {
                $sx = (($x + 0.5) / self::W * 2.0 - 1.0) * $half * self::W / self::H;
                $sy = (1.0 - ($y + 0.5) / self::H * 2.0) * $half;
                $dir = new Vec3($f->x + $r->x * $sx + $u->x * $sy, $f->y + $r->y * $sx + $u->y * $sy, $f->z + $r->z * $sx + $u->z * $sy);
                if ($dir->y >= -1.0e-4) {
                    continue;
                }
                $depth = -$eye->y / $dir->y;
                $point = new Vec3($eye->x + $dir->x * $depth, 0.0, $eye->z + $dir->z * $depth);
                if ($point->z < -59.0 || abs($point->x) > 39.0) {
                    continue;
                }
                $visit($y * self::W + $x, $point, $depth, [$eye, $dir]);
            }
        }
    }

    /**
     * @param array{0: Vec3, 1: Vec3}       $ray   origin and direction
     * @param list<array{0: Vec3, 1: Vec3}> $boxes
     */
    private static function rayHitsBox(array $ray, array $boxes, float $grow, float $reach): bool
    {
        // Only up to the floor: t < depth of the floor point, i.e. where the ray is above y = 0.
        $toFloor = -$ray[0]->y / $ray[1]->y;

        return self::segmentHitsBox($ray[0], $ray[1], 0.0, min($reach, $toFloor - 1.0e-3), $boxes, $grow);
    }

    /** @param list<array{0: Vec3, 1: Vec3}> $boxes */
    private static function segmentHitsBox(Vec3 $o, Vec3 $d, float $from, float $to, array $boxes, float $grow): bool
    {
        foreach ($boxes as [$centre, $size]) {
            $near = $from;
            $far = $to;
            foreach ([[$o->x, $d->x, $centre->x, $size->x], [$o->y, $d->y, $centre->y, $size->y], [$o->z, $d->z, $centre->z, $size->z]] as [$p, $v, $c, $s]) {
                $min = $c - $s / 2.0 - $grow;
                $max = $c + $s / 2.0 + $grow;
                if (abs($v) < 1.0e-9) {
                    if ($p < $min || $p > $max) {
                        continue 2;
                    }
                    continue;
                }
                $a = ($min - $p) / $v;
                $b = ($max - $p) / $v;
                $near = max($near, min($a, $b));
                $far = min($far, max($a, $b));
            }
            if ($near <= $far) {
                return true;
            }
        }

        return false;
    }
}
