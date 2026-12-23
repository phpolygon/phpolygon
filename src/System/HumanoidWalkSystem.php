<?php

declare(strict_types=1);

namespace PHPolygon\System;

use PHPolygon\Character\FigureFooting;
use PHPolygon\Character\HaulRig;
use PHPolygon\Character\HumanoidGait;
use PHPolygon\Character\HumanoidLayout;
use PHPolygon\Character\HumanoidSpec;
use PHPolygon\Component\HumanoidHaul;
use PHPolygon\Component\HumanoidWalker;
use PHPolygon\Component\NameTag;
use PHPolygon\Component\NavMeshAgent;
use PHPolygon\Component\SkinnedPartPoses;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\AbstractSystem;
use PHPolygon\ECS\Entity;
use PHPolygon\ECS\World;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;

/**
 * Walk animation, facing and footing for humanoid figures ({@see HumanoidWalker}).
 *
 * Turns the root to its agent's velocity and writes each limb part's root-local
 * pose ({@see HumanoidGait}). The amplitude scales with speed.
 *
 * With a ground sampler the root is also put on the floor every frame (the height
 * a path leaves on it is not the floor): root Y = max over the sole corners of
 * both feet of (floor under the corner - corner height in the pose). The lowest
 * sole touches, none goes through; the ground part (contact shadow) is moved
 * against the resulting bob. Floor samples are cached per foot.
 *
 * A figure with a {@see HumanoidHaul} holds its grips instead of swinging the
 * arms (also while it stands) and leans its upper body; the legs are untouched.
 *
 * A figure with a {@see SkinnedPartPoses} (one skinned entity instead of part entities) gets the same part poses
 * there; {@see SkinnedPartPoseSystem} builds its bone palette. Parts that exist as entities (a load, a hat) are
 * posed as before.
 *
 * Run it after NavigationSystem and before Transform3DSystem.
 */
class HumanoidWalkSystem extends AbstractSystem
{
    /** How far above the root the floor may lie and still count (a kerb up, not a roof). */
    private const float STEP_UP = 0.6;

    /** A foot's floor sample is reused until the foot moved this far. */
    private const float FOOT_RESAMPLE = 0.15;

    /** The floor gradient is reused until the root moved this far. */
    private const float GRADIENT_RESAMPLE = 1.0;

    /** Half span of the gradient probe, and the steepest gradient believed. */
    private const float PROBE = 0.3;
    private const float MAX_GRADIENT = 0.3;

    private const array LIMB_PARTS = [
        'Leg_0', 'Leg_1', 'Shin_0', 'Shin_1', 'Foot_0', 'Foot_1',
        'Arm_0', 'Arm_1', 'Forearm_0', 'Forearm_1', 'Hand_0', 'Hand_1',
    ];

    /** Stride steps per cycle and amplitude steps of a skinned figure ({@see stridePose()}). */
    private const int PHASE_STEPS = 32;
    private const int AMPLITUDE_STEPS = 8;

    private readonly HumanoidGait $gait;

    /** @var array<string, array<string, array{0: Vec3, 1: Quaternion}>> gait poses by stride step */
    private array $stridePoses = [];

    /** @var (\Closure(float, float, float): ?float)|null */
    private ?\Closure $ground;

    /**
     * Keyed by the root's Transform3D so entries die with the figure.
     *
     * @var \WeakMap<Transform3D, FigureFooting>
     */
    private \WeakMap $state;

    /**
     * Figures whose hands are on grips: the rest poses of the parts that only a
     * haul moves, to put them back. Outlives {@see setGround()}.
     *
     * @var \WeakMap<Transform3D, array<string, array{0: Vec3, 1: Quaternion}>>
     */
    private \WeakMap $held;

    private readonly HaulRig $rig;

    /** False puts every standing figure through the whole step again (A/B and oracle test). */
    public bool $rest = true;

    /**
     * @param (\Closure(float, float, float): ?float)|null $ground world-space floor height
     *        under (x, z) no higher than maxY, null where there is none. Without it the root
     *        height is left alone.
     * @param string $groundPart name of the figure's ground part
     * @param float $groundPartLift its height above the floor
     * @param bool $plantedFeet legs with planted feet ({@see \PHPolygon\Character\PlantedGait}). The stride phase then
     *        advances at the gait's own rate per metre ({@see HumanoidGait::strideRate()}, tied to the leg length) and
     *        {@see HumanoidWalker::$strideRate} is ignored: a planted foot only stays still at that rate. Needs a
     *        ground sampler for the hip dip; without one the root keeps its height.
     * @param string $loadPart name of an optional child "<figure>_<loadPart>" the game hangs a load on; with
     *        ground-relative grips it is moved against the bob, so hands and load stay together
     * @param list<string> $extraUpperBodyParts names of parts the game added to the upper body (something worn on
     *        the back), so they lean with it
     */
    public function __construct(
        private readonly HumanoidSpec $spec = new HumanoidSpec(),
        ?\Closure $ground = null,
        private readonly float $groundPartLift = 0.0,
        private readonly string $groundPart = 'Shadow',
        bool $plantedFeet = false,
        private readonly string $loadPart = 'Load',
        private readonly array $extraUpperBodyParts = [],
    ) {
        $this->gait = new HumanoidGait($spec, $plantedFeet);
        $this->rig = new HaulRig($spec);
        $this->ground = $ground;
        $this->state = new \WeakMap();
        $this->held = new \WeakMap();
    }

    /** @param (\Closure(float, float, float): ?float)|null $ground see {@see __construct} */
    public function setGround(?\Closure $ground): void
    {
        $this->ground = $ground;
        $this->state = new \WeakMap();
    }

    /** Override to freeze a figure in its current pose (e.g. an inactive area). */
    protected function isFrozen(World $world, Entity $entity): bool
    {
        return false;
    }

    public function update(World $world, float $dt): void
    {
        foreach ($world->query(HumanoidWalker::class, NavMeshAgent::class, Transform3D::class) as $entity) {
            $walker = $entity->get(HumanoidWalker::class);
            $agent = $entity->get(NavMeshAgent::class);
            $root = $entity->get(Transform3D::class);

            if ($this->isFrozen($world, $entity)) {
                continue;
            }

            $vx = $agent->currentVelocity->x;
            $vz = $agent->currentVelocity->z;
            $speed = sqrt($vx * $vx + $vz * $vz);

            $haul = $entity->tryGet(HumanoidHaul::class);
            $haul = $haul instanceof HumanoidHaul && $haul->weight > 0.0 ? $haul : null;

            $moving = $speed > 0.05;
            // A figure that has just stopped is still settling out of its stride.
            $settling = !$moving && $walker->amplitude > 0.0;
            if (!$moving && !$settling && $this->ground === null && $haul === null && !isset($this->held[$root])) {
                continue; // leave the parts as they are
            }

            $state = $this->state[$root] ??= new FigureFooting();
            // A figure that stands where it stood, with the floor already sampled under it, would be put on the floor with
            // the same numbers again: nothing is recomputed or written (the record is made at the end of the step).
            $rest = $state->rest;
            $state->rest = null;
            if ($this->rest && $rest !== null && !$moving && !$settling && $haul === null && !isset($this->held[$root])
                && $rest[0] === $root->position->x && $rest[1] === $root->position->y && $rest[2] === $root->position->z
                && $rest[3] === $root->rotation->x && $rest[4] === $root->rotation->y && $rest[5] === $root->rotation->z
                && $rest[6] === $root->rotation->w
            ) {
                $state->rest = $rest;
                continue;
            }
            $poses = [];
            $sink = $entity->tryGet(SkinnedPartPoses::class);
            // A skinned figure's stride is quantised, so figures in the same step share one pose and one palette.
            $quantise = $sink instanceof SkinnedPartPoses && $haul === null;
            $key = null;
            $released = false;
            if ($moving) {
                $root->rotation = Quaternion::fromEuler(0.0, atan2($vx, $vz), 0.0);
                $walker->phase += $speed * $dt * ($this->gait->strideRate() ?? $walker->strideRate);
                $walker->amplitude = min($speed / $walker->walkSpeed, 1.0);
                $poses = $this->stridePose($walker->phase, $walker->amplitude, $quantise, $key);
                $state->pose = $poses;
            } elseif ($settling) {
                // Stopped: the stride dies out instead of freezing mid-step, ending in the exact stand pose.
                $walker->amplitude = $walker->settleSeconds > 0.0 ? max(0.0, $walker->amplitude - $dt / $walker->settleSeconds) : 0.0;
                $poses = $this->stridePose($walker->phase, $walker->amplitude, $quantise, $key);
                $state->pose = $poses;
            }

            $bob = null;
            if ($this->ground !== null) {
                // A standing figure keeps the pose it stopped in.
                $state->pose ??= $this->gait->pose(0.0, 0.0);
                $bob = $this->stand($state, $root, $state->pose);
                if ($bob !== null) {
                    $poses[$this->groundPart] = [new Vec3(0.0, $this->groundPartLift - $bob, 0.0), Quaternion::identity()];
                }
            }

            if ($haul !== null) {
                $poses = $this->haul($world, $state, $root, $haul, $bob ?? 0.0, $poses);
            } elseif (isset($this->held[$root])) {
                $poses = $this->letGo($state, $root, $poses);
                $released = true;
            }

            if ($sink instanceof SkinnedPartPoses && $poses !== []) {
                $sink->cacheKey = $haul === null && !$released ? $key : null;
            }
            $this->apply($world, $state, $root, $poses, $sink instanceof SkinnedPartPoses ? $sink : null);
            // Both feet need a sample: a foot without one is probed again every step and may find a floor later.
            if (!$moving && !$settling && $haul === null && !$released && $bob !== null && isset($state->feet[0], $state->feet[1])) {
                $state->rest = [$root->position->x, $root->position->y, $root->position->z, $root->rotation->x, $root->rotation->y, $root->rotation->z, $root->rotation->w];
            }
        }
    }

    /**
     * Hands on the grips: replaces the gait's arms and leans the upper body. Runs
     * after {@see stand()}, so root height and bob are final.
     *
     * @param array<string, array{0: Vec3, 1: Quaternion}> $poses
     * @return array<string, array{0: Vec3, 1: Quaternion}>
     */
    private function haul(World $world, FigureFooting $state, Transform3D $root, HumanoidHaul $haul, float $bob, array $poses): array
    {
        if (!isset($this->held[$root])) {
            // The load and the game's own parts have no rest pose in the spec: remember theirs.
            $rest = [];
            $children = $this->children($world, $state, $root);
            foreach ([$this->loadPart, ...$this->extraUpperBodyParts] as $name) {
                if (isset($children[$name])) {
                    $rest[$name] = [$children[$name]->position, $children[$name]->rotation];
                }
            }
            $this->held[$root] = $rest;
        }
        $rest = $this->held[$root];

        $grips = HaulRig::localGrips($haul, $root->position, $root->rotation, $bob, $root->scale);
        $base = $poses + ($state->pose ?? $this->gait->pose(0.0, 0.0));
        $poses = $this->rig->pose($haul, $grips, $base) + $poses;

        $lean = $haul->lean * max(0.0, min(1.0, $haul->weight));
        foreach ($this->extraUpperBodyParts as $name) {
            if (isset($rest[$name])) {
                $poses[$name] = $this->rig->leanPose($rest[$name][0], $rest[$name][1], $lean);
            }
        }
        if (isset($rest[$this->loadPart])) {
            [$position, $rotation] = $rest[$this->loadPart];
            $drop = $haul->groundRelative && !$haul->worldSpace ? $bob : 0.0;
            $poses[$this->loadPart] = [new Vec3($position->x, $position->y - $drop, $position->z), $rotation];
        }

        return $poses;
    }

    /**
     * The grips were released: arms back to the gait, everything else back to rest.
     *
     * @param array<string, array{0: Vec3, 1: Quaternion}> $poses
     * @return array<string, array{0: Vec3, 1: Quaternion}>
     */
    private function letGo(FigureFooting $state, Transform3D $root, array $poses): array
    {
        $poses += $this->held[$root] + $this->rig->upperRest() + ($state->pose ?? $this->gait->pose(0.0, 0.0));
        unset($this->held[$root]);

        return $poses;
    }

    /**
     * Put the root on the floor for the pose. Returns the bob (root height above
     * the floor under the root), or null when there is no floor here.
     *
     * @param array<string, array{0: Vec3, 1: Quaternion}> $poses
     */
    private function stand(FigureFooting $state, Transform3D $root, array $poses): ?float
    {
        $p = $root->position;
        $maxY = $p->y + self::STEP_UP;

        [$gx, $gz] = $this->gradientAt($state, $p, $maxY);

        $d = $this->spec->body;
        $hw = $d->footWidth / 2.0;
        $hh = $d->footHeight / 2.0;
        $hd = $d->footDepth / 2.0;
        // Plain rotation matrices instead of a Vec3 per corner: this runs for
        // every figure every frame.
        $r = self::basis($root->rotation);
        $rootY = null;
        $underRoot = [];
        foreach ([0, 1] as $i) {
            if (!isset($poses["Foot_{$i}"])) {
                continue;
            }
            [$footPos, $footRot] = $poses["Foot_{$i}"];
            $floor = $this->footFloor(
                $state,
                $i,
                $p->x + $r[0] * $footPos->x + $r[1] * $footPos->y + $r[2] * $footPos->z,
                $p->z + $r[6] * $footPos->x + $r[7] * $footPos->y + $r[8] * $footPos->z,
                $maxY,
            );
            if ($floor === null) {
                continue;
            }
            [$sx, $sz, $sy] = $floor;
            $underRoot[] = $sy + $gx * ($p->x - $sx) + $gz * ($p->z - $sz);
            $f = self::basis($footRot);
            foreach ([[-$hw, -$hd], [$hw, -$hd], [-$hw, $hd], [$hw, $hd]] as [$cx, $cz]) {
                $lx = $footPos->x + $f[0] * $cx - $f[1] * $hh + $f[2] * $cz;
                $ly = $footPos->y + $f[3] * $cx - $f[4] * $hh + $f[5] * $cz;
                $lz = $footPos->z + $f[6] * $cx - $f[7] * $hh + $f[8] * $cz;
                $x = $p->x + $r[0] * $lx + $r[1] * $ly + $r[2] * $lz;
                $z = $p->z + $r[6] * $lx + $r[7] * $ly + $r[8] * $lz;
                $need = $sy + $gx * ($x - $sx) + $gz * ($z - $sz) - $ly;
                if ($rootY === null || $need > $rootY) {
                    $rootY = $need;
                }
            }
        }
        if ($rootY === null || $underRoot === [] || !is_finite($rootY)) {
            return null;
        }

        $root->position = new Vec3($p->x, $rootY, $p->z);

        return $rootY - array_sum($underRoot) / count($underRoot);
    }

    /**
     * Row-major 3x3 rotation matrix of a unit quaternion.
     *
     * @return array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float, 6: float, 7: float, 8: float}
     */
    private static function basis(Quaternion $q): array
    {
        $x = $q->x;
        $y = $q->y;
        $z = $q->z;
        $w = $q->w;

        return [
            1.0 - 2.0 * ($y * $y + $z * $z), 2.0 * ($x * $y - $w * $z), 2.0 * ($x * $z + $w * $y),
            2.0 * ($x * $y + $w * $z), 1.0 - 2.0 * ($x * $x + $z * $z), 2.0 * ($y * $z - $w * $x),
            2.0 * ($x * $z - $w * $y), 2.0 * ($y * $z + $w * $x), 1.0 - 2.0 * ($x * $x + $y * $y),
        ];
    }

    /**
     * Floor under a foot, re-sampled only when the foot moved.
     *
     * @return array{0: float, 1: float, 2: float}|null sample x, z, floor y
     */
    private function footFloor(FigureFooting $state, int $foot, float $x, float $z, float $maxY): ?array
    {
        $cached = $state->feet[$foot] ?? null;
        if ($cached !== null && ($x - $cached[0]) ** 2 + ($z - $cached[1]) ** 2 < self::FOOT_RESAMPLE ** 2) {
            return $cached;
        }
        $y = $this->ground === null ? null : ($this->ground)($x, $z, $maxY);
        if ($y === null || !is_finite($y)) {
            return $cached;
        }

        return $state->feet[$foot] = [$x, $z, $y];
    }

    /**
     * Floor gradient around the figure, clamped: a probe straddling a kerb must
     * not read as a cliff.
     *
     * @return array{0: float, 1: float}
     */
    private function gradientAt(FigureFooting $state, Vec3 $p, float $maxY): array
    {
        $cached = $state->gradient;
        if ($cached !== null && ($p->x - $cached[0]) ** 2 + ($p->z - $cached[1]) ** 2 < self::GRADIENT_RESAMPLE ** 2) {
            return [$cached[2], $cached[3]];
        }
        $ground = $this->ground;
        if ($ground === null) {
            return [0.0, 0.0];
        }
        $slope = static function (?float $a, ?float $b): float {
            if ($a === null || $b === null || !is_finite($a) || !is_finite($b)) {
                return 0.0;
            }

            return max(-self::MAX_GRADIENT, min(self::MAX_GRADIENT, ($b - $a) / (2.0 * self::PROBE)));
        };
        $gx = $slope($ground($p->x - self::PROBE, $p->z, $maxY), $ground($p->x + self::PROBE, $p->z, $maxY));
        $gz = $slope($ground($p->x, $p->z - self::PROBE, $maxY), $ground($p->x, $p->z + self::PROBE, $maxY));
        $state->gradient = [$p->x, $p->z, $gx, $gz];

        return [$gx, $gz];
    }

    /**
     * The gait's limb poses. With `$quantise` the phase snaps to {@see PHASE_STEPS} steps per cycle and the amplitude to
     * {@see AMPLITUDE_STEPS}, the poses are cached per step and `$key` names the step.
     *
     * @return array<string, array{0: Vec3, 1: Quaternion}>
     */
    private function stridePose(float $phase, float $amplitude, bool $quantise, ?string &$key): array
    {
        if (!$quantise) {
            return $amplitude > 0.0 ? $this->gait->pose($phase, $amplitude) : $this->gait->pose(0.0, 0.0);
        }
        if ($amplitude <= 0.0) {
            $key = 'rest';

            return $this->stridePoses[$key] ??= $this->gait->pose(0.0, 0.0);
        }
        $step = 2.0 * M_PI / self::PHASE_STEPS;
        $q = (((int) round($phase / $step)) % self::PHASE_STEPS + self::PHASE_STEPS) % self::PHASE_STEPS;
        $a = (int) round($amplitude * self::AMPLITUDE_STEPS);
        $key = "{$q}:{$a}";

        return $this->stridePoses[$key] ??= $this->gait->pose($q * $step, $a / self::AMPLITUDE_STEPS);
    }

    /** @param array<string, array{0: Vec3, 1: Quaternion}> $poses */
    private function apply(World $world, FigureFooting $state, Transform3D $root, array $poses, ?SkinnedPartPoses $sink): void
    {
        if ($poses === []) {
            return;
        }
        // A skinned figure has no part entities for the limbs: its poses go to the sink the palette is built from.
        // Parts without a joint (contact shadow, the load, worn extras) are not part of the palette.
        $sink?->write(array_diff_key($poses, [$this->groundPart => true, $this->loadPart => true, ...array_fill_keys($this->extraUpperBodyParts, true)]));
        $children = $this->children($world, $state, $root);

        foreach ($poses as $name => [$pos, $rot]) {
            $part = $children[$name] ?? null;
            if ($part !== null) {
                $part->position = $pos;
                $part->rotation = $rot;
            }
        }
    }

    /** @return array<string, Transform3D> the figure's parts by part name, looked up once */
    private function children(World $world, FigureFooting $state, Transform3D $root): array
    {
        if ($state->children === null) {
            $state->children = [];
            $names = [
                ...self::LIMB_PARTS,
                ...HumanoidLayout::UPPER_BODY_PARTS,
                ...$this->extraUpperBodyParts,
                $this->loadPart,
                $this->groundPart,
            ];
            foreach ($root->childEntityIds as $childId) {
                $tag = $world->tryGetComponent($childId, NameTag::class);
                $transform = $world->tryGetComponent($childId, Transform3D::class);
                if (!$tag instanceof NameTag || !$transform instanceof Transform3D) {
                    continue;
                }
                foreach ($names as $name) {
                    if (str_ends_with($tag->name, "_{$name}")) {
                        $state->children[$name] = $transform;
                        break;
                    }
                }
            }
        }

        return $state->children;
    }
}
