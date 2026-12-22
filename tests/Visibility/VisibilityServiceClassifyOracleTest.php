<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Visibility;

use PHPUnit\Framework\TestCase;
use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Rendering\MeshBounds;
use PHPolygon\Rendering\SunCasterVolume;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Frustum;
use PHPolygon\System\Transform3DSystem;
use PHPolygon\Visibility\VisibilityService;

/**
 * The classification (cells, exact sphere test, fog cap) against a brute-force test of every entity,
 * for scenes with many entities per cell and for a camera that moves and entities that move.
 */
final class VisibilityServiceClassifyOracleTest extends TestCase
{
    protected function setUp(): void
    {
        MeshRegistry::clear();
        MeshRegistry::register('box', BoxMesh::generate(1.0, 1.0, 1.0));
    }

    protected function tearDown(): void
    {
        MeshRegistry::clear();
    }

    /** @return list<int> */
    private static function oracle(World $world, Mat4 $view, Mat4 $projection, ?float $fogFar): array
    {
        $planes = Frustum::planes($projection, $view);
        $eye = $view->inverse()->getTranslation();
        $out = [];
        foreach ($world->query(Transform3D::class, MeshRenderer::class) as $entity) {
            $t = $entity->get(Transform3D::class);
            $m = $entity->get(MeshRenderer::class);
            if (!$m->visible) {
                continue;
            }
            $s = MeshBounds::worldSphere($m->meshId, $t->worldMatrix);
            self::assertNotNull($s);
            if (Frustum::sphereOutside($planes, $s['cx'], $s['cy'], $s['cz'], $s['radius'])) {
                continue;
            }
            if ($fogFar !== null) {
                $d = sqrt(($s['cx'] - $eye->x) ** 2 + ($s['cy'] - $eye->y) ** 2 + ($s['cz'] - $eye->z) ** 2);
                if ($d - $s['radius'] > $fogFar) {
                    continue;
                }
            }
            $out[] = $entity->id;
        }
        sort($out);
        return $out;
    }

    /** @return array{0: World, 1: list<\PHPolygon\ECS\Entity>} */
    private static function scene(int $count): array
    {
        $world = new World();
        $world->addSystem(new Transform3DSystem());
        $entities = [];
        for ($i = 0; $i < $count; $i++) {
            $scale = 0.5 + mt_rand(0, 40) / 4.0;
            $entities[] = $world->createEntity()
                ->attach(new Transform3D(
                    new Vec3(mt_rand(-300, 300) / 2.0, mt_rand(-10, 40) / 2.0, mt_rand(-300, 300) / 2.0),
                    scale: new Vec3($scale, $scale, $scale),
                ))
                ->attach(new MeshRenderer('box', 'm'));
        }
        return [$world, $entities];
    }

    public function testVisibleSetMatchesBruteForceWithAndWithoutFog(): void
    {
        mt_srand(77);
        [$world, ] = self::scene(900);
        $service = VisibilityService::forWorld($world);
        $projection = Mat4::perspective(deg2rad(70.0), 1.6, 0.1, 400.0);

        foreach ([null, 120.0, 40.0] as $fogFar) {
            foreach ([[0.0, 6.0, 0.0, 1.0, 6.0, -1.0], [20.0, 12.0, 30.0, -30.0, 0.0, -40.0], [-60.0, 3.0, 10.0, 60.0, 3.0, 10.0]] as [$ex, $ey, $ez, $tx, $ty, $tz]) {
                $view = Mat4::lookAt(new Vec3($ex, $ey, $ez), new Vec3($tx, $ty, $tz), new Vec3(0.0, 1.0, 0.0));
                $service->beginFrame($view, $projection, null, $fogFar);
                $got = $service->visibleEntities();
                sort($got);
                self::assertSame(self::oracle($world, $view, $projection, $fogFar), $got, 'fog ' . var_export($fogFar, true));
            }
        }
    }

    public function testShadowOnlySetMatchesBruteForce(): void
    {
        mt_srand(79);
        [$world, $entities] = self::scene(900);
        // Some entities do not cast, some are dormant.
        foreach ($entities as $i => $e) {
            if ($i % 7 === 0) {
                $e->get(MeshRenderer::class)->castShadows = false;
            }
            if ($i % 11 === 0) {
                $world->setEntityDormant($e->id, true);
            }
        }
        $service = VisibilityService::forWorld($world);
        $projection = Mat4::perspective(deg2rad(70.0), 1.6, 0.1, 400.0);
        $light = new Vec3(-0.4, -1.0, -0.3);

        foreach ([0.0, 3.0] as $minRadius) {
            $service->setMinShadowCasterRadius($minRadius);
            foreach ([[0.0, 6.0, 0.0, 1.0, 6.0, -1.0], [20.0, 12.0, 30.0, -30.0, 0.0, -40.0]] as [$ex, $ey, $ez, $tx, $ty, $tz]) {
                $view = Mat4::lookAt(new Vec3($ex, $ey, $ez), new Vec3($tx, $ty, $tz), new Vec3(0.0, 1.0, 0.0));
                $service->beginFrame($view, $projection, $light, 90.0);
                $visible = array_flip($service->visibleEntities());
                $planes = SunCasterVolume::planes($light, new Vec3($ex, $ey, $ez));
                self::assertNotNull($planes);
                $expected = [];
                foreach ($entities as $e) {
                    $m = $e->get(MeshRenderer::class);
                    $s = MeshBounds::worldSphere($m->meshId, $e->get(Transform3D::class)->worldMatrix);
                    self::assertNotNull($s);
                    if (isset($visible[$e->id]) || !$m->castShadows || $world->isDormant($e->id) || $s['radius'] < $minRadius) {
                        continue;
                    }
                    if (!Frustum::sphereOutside($planes, $s['cx'], $s['cy'], $s['cz'], $s['radius'])) {
                        $expected[] = $e->id;
                    }
                }
                sort($expected);
                $got = $service->shadowOnlyEntities();
                sort($got);
                self::assertSame($expected, $got, "min radius $minRadius");
                self::assertNotSame([], $expected);
            }
        }
    }

    public function testMovingEntitiesUnderAStaticCameraUpdateTheVisibleSet(): void
    {
        mt_srand(78);
        [$world, $entities] = self::scene(300);
        $service = VisibilityService::forWorld($world);
        $view = Mat4::lookAt(new Vec3(0.0, 6.0, 0.0), new Vec3(0.0, 6.0, -1.0), new Vec3(0.0, 1.0, 0.0));
        $projection = Mat4::perspective(deg2rad(70.0), 1.6, 0.1, 400.0);

        for ($frame = 0; $frame < 25; $frame++) {
            for ($k = 0; $k < 12; $k++) {
                $e = $entities[mt_rand(0, count($entities) - 1)];
                $t = $e->get(Transform3D::class);
                $p = $t->position;
                // Some move out of or into the view, some are rewritten unchanged.
                $t->position = mt_rand(0, 2) === 0 ? $p : new Vec3($p->x + mt_rand(-400, 400) / 10.0, $p->y, $p->z + mt_rand(-400, 400) / 10.0);
            }
            $world->update(1.0 / 60.0);
            $service->beginFrame($view, $projection, null, 90.0);
            $got = $service->visibleEntities();
            sort($got);
            self::assertSame(self::oracle($world, $view, $projection, 90.0), $got, "frame $frame");
        }
    }
}
