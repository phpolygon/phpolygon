<?php

declare(strict_types=1);

namespace PHPolygon\System;

use PHPolygon\Component\Grazer;
use PHPolygon\Component\PosePlayer;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\AbstractSystem;
use PHPolygon\ECS\World;
use PHPolygon\Math\KeyedRandom;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;
use PHPolygon\Scene\Layout\Zone;

/**
 * Moves every {@see Grazer}: graze, walk to a new spot, graze; flee from threats. Deterministic (the choices come from the
 * animal's seed and how many spots it has chosen, no random state), pairwise inside a herd, so meant for herds of tens of
 * animals. Dormant animals are not touched. A walk stops early rather than entering a keep-out zone or another animal's space.
 */
class HerdSystem extends AbstractSystem
{
    /** Tries for a new spot before the animal stays where it is and grazes on. */
    private const int SPOT_TRIES = 8;

    /**
     * @param list<Zone> $keepOut                       areas no animal walks into (ponds, houses, paths), XZ only
     * @param (\Closure(): list<Vec3>)|null $threats    positions animals with a flee radius run from
     * @param (\Closure(float, float): float)|null $ground height at x, z; null keeps the animal's height
     */
    public function __construct(
        private readonly array $keepOut = [],
        private readonly ?\Closure $threats = null,
        private readonly ?\Closure $ground = null,
    ) {}

    public function update(World $world, float $dt): void
    {
        if ($dt <= 0.0) {
            return;
        }
        $herds = [];
        foreach ($world->query(Grazer::class, Transform3D::class) as $entity) {
            $grazer = $entity->get(Grazer::class);
            $transform = $entity->get(Transform3D::class);
            $herds[$grazer->herd][] = [$entity, $grazer, $transform];
        }
        $threats = $this->threats !== null ? ($this->threats)() : [];
        foreach ($herds as $members) {
            $middle = Vec3::zero();
            foreach ($members as [, , $transform]) {
                $middle = $middle->add($transform->position);
            }
            $middle = $middle->mul(1.0 / count($members));
            foreach ($members as $index => [$entity, $grazer, $transform]) {
                $this->advance($grazer, $transform, $index, $members, $middle, $threats, $dt);
                if ($grazer->grazeClip !== '' || $grazer->walkClip !== '') {
                    $player = $entity->tryGet(PosePlayer::class);
                    $clip = $grazer->state === Grazer::GRAZING ? $grazer->grazeClip : $grazer->walkClip;
                    if ($player !== null && $clip !== '' && $player->clip !== $clip) {
                        $player->play($clip, 0.4);
                    }
                }
            }
        }
    }

    /**
     * @param array<int, array{0: \PHPolygon\ECS\Entity, 1: Grazer, 2: Transform3D}> $members
     * @param list<Vec3> $threats
     */
    private function advance(Grazer $grazer, Transform3D $transform, int $index, array $members, Vec3 $middle, array $threats, float $dt): void
    {
        $at = $transform->position;
        $grazer->home ??= new Vec3($at->x, $at->y, $at->z);
        // Start from the way the animal was placed, so it does not snap round at its first step.
        if ($grazer->yaw === null) {
            $forward = $transform->rotation->rotateVec3(new Vec3(0.0, 0.0, 1.0));
            $grazer->yaw = atan2($forward->x, $forward->z) - $grazer->yawOffset;
        }
        $grazer->time += $dt;
        if ($grazer->graze < 0.0) {
            // The first pause is shorter and different per animal, so the herd does not start walking as one.
            $grazer->graze = KeyedRandom::between("graze:{$grazer->seed}:0", 0.0, $grazer->grazeMax);
        }

        $threat = $this->threatNear($grazer, $at, $threats);
        if ($threat !== null) {
            $away = new Vec3($at->x - $threat->x, 0.0, $at->z - $threat->z);
            $length = sqrt($away->x * $away->x + $away->z * $away->z);
            $dir = $length > 1e-6 ? new Vec3($away->x / $length, 0.0, $away->z / $length) : new Vec3(1.0, 0.0, 0.0);
            $spot = $this->inPasture($grazer, new Vec3($at->x + $dir->x * $grazer->fleeRadius, $at->y, $at->z + $dir->z * $grazer->fleeRadius));
            $this->enter($grazer, Grazer::FLEEING);
            $grazer->target = $spot;
        }

        if ($grazer->state === Grazer::GRAZING) {
            if ($grazer->time >= $grazer->graze) {
                $spot = $this->newSpot($grazer, $at, $middle);
                if ($spot !== null) {
                    $grazer->target = $spot;
                    $this->enter($grazer, Grazer::WALKING);
                } else {
                    $grazer->time = 0.0;
                }
            }
        }

        if ($grazer->state !== Grazer::GRAZING && $grazer->target !== null) {
            $this->walk($grazer, $transform, $index, $members, $dt);
        }
    }

    /** @param array<int, array{0: \PHPolygon\ECS\Entity, 1: Grazer, 2: Transform3D}> $members */
    private function walk(Grazer $grazer, Transform3D $transform, int $index, array $members, float $dt): void
    {
        $at = $transform->position;
        $target = $grazer->target ?? $at;
        $dx = $target->x - $at->x;
        $dz = $target->z - $at->z;
        $distance = sqrt($dx * $dx + $dz * $dz);
        if ($distance < 0.05) {
            $this->arrive($grazer);

            return;
        }
        // Turn toward the target; only walk once roughly facing it, so no sliding sideways.
        $wanted = atan2($dx, $dz);
        $yaw = $grazer->yaw ?? 0.0;
        $delta = atan2(sin($wanted - $yaw), cos($wanted - $yaw));
        $turn = $grazer->turnRate * $dt * ($grazer->state === Grazer::FLEEING ? 2.0 : 1.0);
        $yaw += max(-$turn, min($turn, $delta));
        $grazer->yaw = $yaw;
        $transform->rotation = Quaternion::fromEuler(0.0, $yaw + $grazer->yawOffset, 0.0);
        if (abs($delta) > M_PI_2) {
            return;
        }
        $speed = $grazer->speed * ($grazer->state === Grazer::FLEEING ? $grazer->fleeSpeed : 1.0);
        $step = min($distance, $speed * $dt);
        $x = $at->x + $dx / $distance * $step;
        $z = $at->z + $dz / $distance * $step;
        if ($this->blocked($at, $x, $z, $grazer, $index, $members)) {
            $this->arrive($grazer);

            return;
        }
        $y = $this->ground !== null ? ($this->ground)($x, $z) : $at->y;
        $transform->position = new Vec3($x, $y, $z);
        if ($step >= $distance - 1e-9) {
            $this->arrive($grazer);
        }
    }

    /**
     * A step into a keep-out zone, or closer to an animal that is already within the spacing.
     *
     * @param array<int, array{0: \PHPolygon\ECS\Entity, 1: Grazer, 2: Transform3D}> $members
     */
    private function blocked(Vec3 $from, float $x, float $z, Grazer $grazer, int $index, array $members): bool
    {
        $to = new Vec3($x, $from->y, $z);
        foreach ($this->keepOut as $zone) {
            if ($zone->containsXZ($to) && !$zone->containsXZ($from)) {
                return true;
            }
        }
        foreach ($members as $other => [, , $transform]) {
            if ($other === $index) {
                continue;
            }
            $p = $transform->position;
            $now = ($p->x - $from->x) ** 2 + ($p->z - $from->z) ** 2;
            $then = ($p->x - $x) ** 2 + ($p->z - $z) ** 2;
            if ($then < $grazer->spacing ** 2 && $then < $now) {
                return true;
            }
        }

        return false;
    }

    private function arrive(Grazer $grazer): void
    {
        $grazer->target = null;
        $grazer->graze = KeyedRandom::between("graze:{$grazer->seed}:{$grazer->choices}", $grazer->grazeMin, $grazer->grazeMax);
        $this->enter($grazer, Grazer::GRAZING);
    }

    private function enter(Grazer $grazer, string $state): void
    {
        if ($grazer->state !== $state) {
            $grazer->state = $state;
            $grazer->time = 0.0;
        }
    }

    private function newSpot(Grazer $grazer, Vec3 $at, Vec3 $middle): ?Vec3
    {
        $home = $grazer->home ?? $at;
        for ($try = 0; $try < self::SPOT_TRIES; $try++) {
            $key = "spot:{$grazer->seed}:{$grazer->choices}:{$try}";
            $angle = KeyedRandom::between($key . ':a', 0.0, 2.0 * M_PI);
            $reach = sqrt(KeyedRandom::between($key . ':r', 0.0, 1.0)) * $grazer->radius;
            $x = $home->x + cos($angle) * $reach;
            $z = $home->z + sin($angle) * $reach;
            $x += ($middle->x - $x) * $grazer->cohesion;
            $z += ($middle->z - $z) * $grazer->cohesion;
            $spot = $this->inPasture($grazer, new Vec3($x, $at->y, $z));
            foreach ($this->keepOut as $zone) {
                if ($zone->containsXZ($spot)) {
                    continue 2;
                }
            }
            $grazer->choices++;

            return $spot;
        }
        $grazer->choices++;

        return null;
    }

    private function inPasture(Grazer $grazer, Vec3 $spot): Vec3
    {
        $home = $grazer->home ?? $spot;
        $dx = $spot->x - $home->x;
        $dz = $spot->z - $home->z;
        $distance = sqrt($dx * $dx + $dz * $dz);
        if ($distance <= $grazer->radius || $distance < 1e-9) {
            return $spot;
        }
        $scale = $grazer->radius / $distance;

        return new Vec3($home->x + $dx * $scale, $spot->y, $home->z + $dz * $scale);
    }

    /** @param list<Vec3> $threats */
    private function threatNear(Grazer $grazer, Vec3 $at, array $threats): ?Vec3
    {
        if ($grazer->fleeRadius <= 0.0) {
            return null;
        }
        $near = null;
        $best = $grazer->fleeRadius ** 2;
        foreach ($threats as $threat) {
            $d = ($threat->x - $at->x) ** 2 + ($threat->z - $at->z) ** 2;
            if ($d < $best) {
                $best = $d;
                $near = $threat;
            }
        }

        return $near;
    }
}
