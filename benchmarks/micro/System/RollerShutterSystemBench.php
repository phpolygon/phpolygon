<?php

declare(strict_types=1);

namespace PHPolygon\Benchmarks\Micro\System;

use PHPolygon\Component\CharacterController3D;
use PHPolygon\Component\RollerShutter;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;
use PHPolygon\Prefab\Door\DoorBuilder;
use PHPolygon\Prefab\Door\DoorMaterials;
use PHPolygon\Scene\SceneBuilder;
use PHPolygon\System\RollerShutterSystem;

/**
 * CPU cost of one RollerShutterSystem update with 30 gates and 40 characters. Idle = every
 * gate at rest and nobody near; moving = every gate going up and down.
 *
 * Run:
 *   vendor/bin/phpbench run benchmarks/micro/System/RollerShutterSystemBench.php --report=aggregate
 */
final class RollerShutterSystemBench
{
    private const int GATES = 30;
    private const int BODIES = 40;

    private World $world;
    private RollerShutterSystem $system;
    /** @var list<RollerShutter> */
    private array $shutters = [];
    private int $tick = 0;

    public function setUp(): void
    {
        $this->world = new World();
        $scene = new SceneBuilder();
        $names = [];
        for ($i = 0; $i < self::GATES; $i++) {
            $names[] = DoorBuilder::rollerShutter(4.0, 4.0)->withPrefix("Gate{$i}")->build(
                $scene,
                new Vec3($i * 10.0, 2.0, 0.0),
                Quaternion::fromAxisAngle(new Vec3(0.0, 1.0, 0.0), deg2rad(18.0)),
                new DoorMaterials(panel: 'slats', frame: 'casing'),
            )->entityNames[0];
        }
        $ids = $scene->materialize($this->world);
        $this->shutters = array_map(
            fn (string $name): RollerShutter => $this->world->getComponent($ids[$name], RollerShutter::class),
            $names,
        );
        for ($i = 0; $i < self::BODIES; $i++) {
            $this->world->createEntity()
                ->attach(new Transform3D(new Vec3($i * 7.0, 0.9, 50.0)))
                ->attach(new CharacterController3D());
        }
        $this->system = new RollerShutterSystem();
        $this->system->update($this->world, 1.0 / 60.0);
    }

    /**
     * @BeforeMethods("setUp")
     * @Revs(1000)
     * @Iterations(5)
     */
    public function benchIdle(): void
    {
        $this->system->update($this->world, 1.0 / 60.0);
    }

    /**
     * @BeforeMethods("setUp")
     * @Revs(1000)
     * @Iterations(5)
     */
    public function benchMoving(): void
    {
        // Four seconds up, then down again: the curtains never rest for long.
        if ($this->tick++ % 240 === 0) {
            foreach ($this->shutters as $shutter) {
                $shutter->isHeld() ? $shutter->release() : $shutter->hold();
                $shutter->close();
            }
        }
        $this->system->update($this->world, 1.0 / 60.0);
    }
}
