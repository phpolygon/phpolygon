<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Visibility;

use PHPUnit\Framework\TestCase;
use PHPolygon\Component\DirectionalLight;
use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\Command\SetFog;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\System\LightConeSystem;
use PHPolygon\Visibility\VisibilityService;

/**
 * One real classification per rendered frame, however many render-phase systems ask for it and in
 * whatever mix of entry points (beginFrameFrom() with the frame's fog and sun, the view-only
 * LightConeSystem::cones()). A caller that knows less than the others must not evict the frame's
 * memo - that cost two extra classifications per frame in a real scene.
 */
final class VisibilityOncePerFrameTest extends TestCase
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

    private static function camera(float $x = 0.0): SetCamera
    {
        return new SetCamera(
            Mat4::lookAt(new Vec3($x, 0.0, 0.0), new Vec3($x, 0.0, -1.0), new Vec3(0.0, 1.0, 0.0)),
            Mat4::perspective(deg2rad(60.0), 1.0, 0.1, 500.0),
        );
    }

    private static function frameCommands(SetCamera $camera): RenderCommandList
    {
        $commands = new RenderCommandList();
        $commands->add($camera);
        $commands->add(new SetFog(new Color(0.5, 0.5, 0.5), 20.0, 300.0));
        return $commands;
    }

    private static function world(): World
    {
        $world = new World();
        $world->createEntity()
            ->attach(new Transform3D(new Vec3(0.0, 0.0, -10.0)))
            ->attach(new MeshRenderer('box', 'm'));
        $world->createEntity()->attach(new DirectionalLight(
            direction: new Vec3(0.0, -1.0, 0.0),
            color: new Color(1.0, 1.0, 1.0),
            intensity: 1.0,
        ));
        return $world;
    }

    /** One frame the way the render phase runs it: camera system, grass, light cones, particles, renderer. */
    private static function runFrame(World $world, VisibilityService $service, SetCamera $camera): void
    {
        $commands = self::frameCommands($camera);
        $service->beginFrameFrom($world, $commands);           // Camera3DSystem
        $service->beginFrameFrom($world, $commands);           // GrassSystem
        LightConeSystem::cones($world, $camera);               // LightConeSystem (view only)
        $service->beginFrameFrom($world, $commands);           // ParticleSystem
        $service->beginFrameFrom($world, $commands);           // Renderer3DSystem
    }

    public function testManySystemsInOneFrameClassifyExactlyOnce(): void
    {
        $world = self::world();
        $service = VisibilityService::forWorld($world);

        $before = $service->memoStats();
        self::runFrame($world, $service, self::camera());
        $after = $service->memoStats();

        self::assertSame(1, $after['viewMisses'] - $before['viewMisses'], 'one view classification for the whole frame');
        self::assertSame(1, $after['casterMisses'] - $before['casterMisses'], 'one caster classification for the whole frame');
        self::assertSame(4, $after['viewHits'] - $before['viewHits']);
    }

    public function testAMovingCameraReclassifiesOncePerFrame(): void
    {
        $world = self::world();
        $service = VisibilityService::forWorld($world);
        self::runFrame($world, $service, self::camera());

        $before = $service->memoStats();
        for ($frame = 1; $frame <= 5; $frame++) {
            self::runFrame($world, $service, self::camera(0.5 * $frame));
        }
        $after = $service->memoStats();

        self::assertSame(5, $after['viewMisses'] - $before['viewMisses'], 'exactly one classification per frame');
        self::assertSame(20, $after['viewHits'] - $before['viewHits']);
    }

    public function testTheViewOnlyCallKeepsTheFramesFogCap(): void
    {
        $world = self::world();
        $service = VisibilityService::forWorld($world);
        // A second box beyond the 300 m fog cap but inside the 500 m far plane.
        $far = $world->createEntity()
            ->attach(new Transform3D(new Vec3(0.0, 0.0, -400.0)))
            ->attach(new MeshRenderer('box', 'm'));

        $camera = self::camera();
        $service->beginFrameFrom($world, self::frameCommands($camera));
        self::assertNotContains($far->id, $service->visibleEntities());

        LightConeSystem::cones($world, $camera);

        self::assertNotContains($far->id, $service->visibleEntities(), 'the view-only call must not lift the fog cap');
    }

    public function testTheViewOnlyCallAloneStillBehavesLikeBeginFrame(): void
    {
        $world = self::world();
        $service = VisibilityService::forWorld($world);
        $camera = self::camera();

        $service->beginFrameForView($camera->viewMatrix, $camera->projectionMatrix);

        self::assertCount(1, $service->visibleEntities());
        self::assertSame(1, $service->memoStats()['viewMisses']);
    }
}
