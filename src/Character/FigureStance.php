<?php

declare(strict_types=1);

namespace PHPolygon\Character;

use PHPolygon\Component\HumanoidHaul;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;

/**
 * Facing and footing of a standing figure.
 *
 * Yaw convention: 0 = facing -Z, facing = (-sin yaw, 0, -cos yaw). The kit's
 * front is its local +Z, so an unrotated figure has yaw {@see YAW_UNROTATED}.
 */
final class FigureStance
{
    public const float YAW_UNROTATED = M_PI;

    public function __construct(public readonly HumanoidLayout $layout) {}

    /** Turns the kit's local +Z front onto the facing of $yaw; exactly identity when unrotated. */
    public static function bodyRotation(float $yaw): Quaternion
    {
        $turn = fmod($yaw - self::YAW_UNROTATED, 2.0 * M_PI);
        if (abs($turn) < 1e-9 || abs(abs($turn) - 2.0 * M_PI) < 1e-9) {
            return Quaternion::identity();
        }

        return Quaternion::fromEuler(0.0, $turn, 0.0);
    }

    /** Facing yaw of a body rotation, the inverse of {@see bodyRotation()}. Only the heading counts. */
    public static function yawOf(Quaternion $rotation): float
    {
        $front = $rotation->rotateVec3(new Vec3(0.0, 0.0, 1.0));
        if (abs($front->x) < 1e-9 && abs($front->z) < 1e-9) {
            return self::YAW_UNROTATED;
        }

        return atan2(-$front->x, -$front->z);
    }

    /**
     * Ground under each shoe of a figure standing at $pos and facing $yaw,
     * relative to $pos->y (index 0 = the shoe at -X, 1 = at +X; a side without
     * ground is missing). Empty = no ground: the figure stands flat on $pos.
     *
     * @param callable(float, float): ?float $groundY world x, z => floor y
     * @return array<int, float>
     */
    public function soleHeights(callable $groundY, Vec3 $pos, float $yaw): array
    {
        $turn = self::bodyRotation($yaw);
        $soles = [];
        foreach ([-1, 1] as $i => $side) {
            $sole = $this->soleGround($groundY, $pos->x, $pos->z, $side, $turn);
            if ($sole !== null) {
                $soles[$i] = $sole - $pos->y;
            }
        }

        return $soles;
    }

    /**
     * {@see soleHeights()} around the full circle (step k = yaw k*2pi/N), so a
     * figure can be re-posed at any facing without a ground sampler.
     *
     * @param callable(float, float): ?float $groundY
     * @return list<array<int, float>>
     */
    public function soleTable(callable $groundY, Vec3 $pos): array
    {
        $steps = $this->layout->kit->spec->stance->soleTableSteps;
        $table = [];
        for ($k = 0; $k < $steps; $k++) {
            $table[] = $this->soleHeights($groundY, $pos, $k * 2.0 * M_PI / $steps);
        }

        return $table;
    }

    /**
     * Sole heights at any yaw from a {@see soleTable()}, linear between the two
     * neighbouring steps. Empty table = flat ground.
     *
     * @param list<array<int, float>> $table
     * @return array<int, float>
     */
    public static function solesAt(array $table, float $yaw): array
    {
        $n = count($table);
        if ($n === 0) {
            return [];
        }
        $t = fmod($yaw / (2.0 * M_PI) * $n, (float) $n);
        if ($t < 0.0) {
            $t += $n;
        }
        $k0 = (int) floor($t) % $n;
        $k1 = ($k0 + 1) % $n;
        $f = $t - floor($t);
        $soles = [];
        foreach ([0, 1] as $i) {
            $a = $table[$k0][$i] ?? null;
            $b = $table[$k1][$i] ?? null;
            if ($a !== null && $b !== null) {
                $soles[$i] = $a + ($b - $a) * $f;
            } elseif ($a !== null || $b !== null) {
                $soles[$i] = $a ?? $b;
            }
        }

        return $soles;
    }

    /**
     * How far the sole plane lies above the anchor: the lower shoe's ground (0 when flat).
     *
     * @param array<int, float> $soles
     */
    public static function standLift(array $soles): float
    {
        return $soles === [] ? 0.0 : min($soles);
    }

    /**
     * World transform of every part (incl. the ground part) of a figure standing
     * on the anchor $pos, facing $yaw. The figure stands on its lower shoe and
     * folds the other leg onto the higher ground ($soles); everything turns about
     * the anchor's vertical axis. The head parts turn by $headYaw (default: with
     * the body). With $haul the hands are on its grips and the upper body
     * leans ({@see HaulRig}).
     *
     * @param array<int, float> $soles
     * @return array<string, array{0: Vec3, 1: Quaternion, 2: Vec3, 3: string}> name => [position, rotation, scale, mesh id]
     */
    public function standingTransforms(Vec3 $pos, float $yaw, array $soles = [], ?float $headYaw = null, ?HumanoidHaul $haul = null): array
    {
        $maxLift = $this->layout->kit->spec->stance->maxLegLift;
        $legSpacing = $this->layout->kit->spec->body->legSpacing;
        $g = $pos->y + self::standLift($soles);
        $legPose = [];
        foreach ($soles as $i => $sole) {
            $lift = min($maxLift, $sole - self::standLift($soles));
            if ($lift > 1e-4) {
                foreach ($this->foldLeg(($i === 0 ? -1 : 1) * $legSpacing, $lift) as $name => $pose) {
                    $legPose["{$name}_{$i}"] = $pose;
                }
            }
        }

        $turn = self::bodyRotation($yaw);
        $headTurn = $headYaw === null ? $turn : self::bodyRotation($headYaw);
        $parts = $this->layout->geometry();
        $haulPose = [];
        if ($haul !== null && $haul->weight > 0.0) {
            $rest = [];
            foreach ($parts as $p) {
                $rest[$p->name] = [$p->position, $p->rotation];
            }
            $grips = HaulRig::localGrips($haul, new Vec3($pos->x, $g, $pos->z), $turn);
            $haulPose = (new HaulRig($this->layout->kit->spec))->pose($haul, $grips, $rest);
        }
        $out = [];
        foreach ($parts as $p) {
            $t = in_array($p->name, HumanoidLayout::HEAD_PARTS, true) ? $headTurn : $turn;
            [$local, $rotation] = $haulPose[$p->name] ?? $legPose[$p->name] ?? [$p->position, $p->rotation];
            // A leaning head sits ahead of the axis: it stays on the body and only turns about itself.
            $offset = (isset($haulPose[$p->name]) ? $turn : $t)->rotateVec3($local);
            $out[$p->name] = [
                new Vec3($pos->x + $offset->x, $g + $offset->y, $pos->z + $offset->z),
                $t->multiply($rotation),
                $p->scale,
                $p->meshId,
            ];
        }

        return $out;
    }

    /**
     * Highest ground under the four sole corners of one shoe, so no corner sinks in.
     *
     * @param callable(float, float): ?float $groundY
     */
    private function soleGround(callable $groundY, float $x, float $z, int $side, Quaternion $rotation): ?float
    {
        $d = $this->layout->kit->spec->body;
        $best = null;
        $fx = $side * $d->legSpacing;
        $fz = $d->footForward;
        $hw = $d->footWidth / 2.0;
        $hd = $d->footDepth / 2.0;
        foreach ([[-$hw, -$hd], [$hw, -$hd], [-$hw, $hd], [$hw, $hd]] as [$dx, $dz]) {
            $c = $rotation->rotateVec3(new Vec3($fx + $dx, 0.0, $fz + $dz));
            $y = $groundY($x + $c->x, $z + $c->z);
            if ($y !== null && is_finite($y) && ($best === null || $y > $best)) {
                $best = $y;
            }
        }

        return $best;
    }

    /**
     * Fold a standing leg so its shoe rests $lift higher: the hip stays, the knee
     * bends forward (+Z). Plain 2-bone IK in the sagittal plane; the foot stays level.
     *
     * @return array{Leg: array{0: Vec3, 1: Quaternion}, Shin: array{0: Vec3, 1: Quaternion}, Foot: array{0: Vec3, 1: Quaternion}}
     */
    private function foldLeg(float $lx, float $lift): array
    {
        $d = $this->layout->kit->spec->body;
        $l1 = $d->thighLength;
        $l2 = $d->calfLength;
        $hip = new Vec3($lx, $d->hipHeight(), 0.0);
        $reach = $l1 + $l2 - $lift;
        $alpha = acos(max(-1.0, min(1.0, ($l1 * $l1 + $reach * $reach - $l2 * $l2) / (2.0 * $l1 * $reach))));
        $knee = $hip->add(new Vec3(0.0, -$l1 * cos($alpha), $l1 * sin($alpha)));
        $ankle = $hip->add(new Vec3(0.0, -$reach, 0.0));
        $calf = $ankle->sub($knee);
        $xAxis = new Vec3(1.0, 0.0, 0.0);

        // A segment hangs along -Y; rotating it by phi about X points it at
        // (0, -cos phi, -sin phi), so phi = atan2(-dz, -dy).
        return [
            'Leg' => [$hip, Quaternion::fromAxisAngle($xAxis, -$alpha)],
            'Shin' => [$knee, Quaternion::fromAxisAngle($xAxis, atan2(-$calf->z, -$calf->y))],
            'Foot' => [$ankle->add(new Vec3(0.0, -$d->footDrop(), $d->footForward)), Quaternion::identity()],
        ];
    }
}
