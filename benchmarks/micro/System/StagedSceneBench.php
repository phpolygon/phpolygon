<?php

declare(strict_types=1);

namespace PHPolygon\Benchmarks\Micro\System;

use PHPolygon\Component\BoxCollider3D;
use PHPolygon\Component\CharacterController3D;
use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\StagedDemonstration;
use PHPolygon\Component\StagedMover;
use PHPolygon\Component\StagedPart;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Math\Vec3;
use PHPolygon\System\StagedSceneSystem;

/**
 * CPU cost of one StagedSceneSystem update: 10 areas with 4 keys each, 3,000 parts with box
 * colliders and 40 repeating movers. Idle = every key settled, nobody near a repeat; the other
 * case keeps one demonstration running, which evaluates every part.
 *
 * Run:
 *   vendor/bin/phpbench run benchmarks/micro/System/StagedSceneBench.php --report=aggregate
 */
final class StagedSceneBench
{
    private const int AREAS = 10;
    private const int KEYS_PER_AREA = 4;
    private const int PARTS_PER_AREA = 300;

    private World $world;
    private StagedSceneSystem $system;

    public function setUpIdle(): void
    {
        $this->build(demonstrate: false);
    }

    public function setUpDemonstrating(): void
    {
        $this->build(demonstrate: true);
    }

    /**
     * @BeforeMethods("setUpIdle")
     * @Revs(1000)
     * @Iterations(5)
     */
    public function benchIdle(): void
    {
        $this->system->update($this->world, 1.0 / 60.0);
    }

    /**
     * @BeforeMethods("setUpDemonstrating")
     * @Revs(1000)
     * @Iterations(5)
     */
    public function benchDemonstrating(): void
    {
        $this->system->update($this->world, 1.0 / 60.0);
    }

    private function build(bool $demonstrate): void
    {
        $this->world = new World();
        $player = $this->world->createEntity();
        $player->attach(new Transform3D(new Vec3(0.0, 1.0, 0.0)));
        $player->attach(new CharacterController3D());

        for ($a = 0; $a < self::AREAS; $a++) {
            $x = $a * 100.0;
            $keys = [];
            for ($k = 0; $k < self::KEYS_PER_AREA; $k++) {
                $keys[] = $key = "area{$a}_{$k}";
                $this->world->createEntity()->attach(new StagedDemonstration($key, new Vec3($x, 0.0, 0.0), duration: 1.0e9));
                $mover = $this->world->createEntity();
                $mover->attach(new Transform3D(new Vec3($x, 0.0, $k)));
                $mover->attach(new StagedMover($key, end: new Vec3($x, 0.0, $k + 5.0), duration: 2.0, repeats: true));
            }
            for ($p = 0; $p < self::PARTS_PER_AREA; $p++) {
                $part = $this->world->createEntity();
                $part->attach(new Transform3D(new Vec3($x, 0.0, $p * 0.1)));
                $part->attach(new MeshRenderer('box', 'box', visible: false));
                $part->attach(new BoxCollider3D(isTrigger: true));
                $part->attach($p % 3 === 0
                    ? new StagedPart(countKeys: $keys, minCount: 2, group: "area{$a}_route_" . ($p % 12))
                    : new StagedPart($keys[$p % self::KEYS_PER_AREA], onAt: 0.01 * $p));
            }
        }

        $reached = [];
        for ($a = 0; $a < self::AREAS; $a++) {
            for ($k = $demonstrate && $a === 0 ? 1 : 0; $k < self::KEYS_PER_AREA; $k++) {
                $reached["area{$a}_{$k}"] = true;
            }
        }
        $this->system = new StagedSceneSystem(static function (string $key) use (&$reached): bool {
            return isset($reached[$key]);
        });
        // No repeat during the measurement.
        $this->system->repeatInterval = 1.0e12;
        $this->system->update($this->world, 1.0 / 60.0);
        if ($demonstrate) {
            $reached['area0_0'] = true;
            $this->system->completed('area0_0');
        }
        $this->system->update($this->world, 1.0 / 60.0);
    }
}
