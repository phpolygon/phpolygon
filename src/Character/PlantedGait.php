<?php

declare(strict_types=1);

namespace PHPolygon\Character;

/**
 * Walking legs with planted feet. The walk is solved in foot space first and the leg follows by two-link IK:
 *
 * - Stance: the rigid shoe rolls over its back-bottom edge, lies flat, then rolls over its front-bottom edge, following a
 *   foot pitch curve. The edge in contact never moves on the ground, so the foot neither slides nor turns.
 * - Swing: one smooth Hermite curve from toe-off to the next heel strike with non-negative forward velocities (no step back
 *   after toe-off, no overshoot past the strike point) plus a lift, and the shoe never goes below the floor.
 * - Both legs share one hip height profile, calibrated so the whole stance stays within reach of the leg: an unreachable foot
 *   would hang in the air with a locked knee. The profile is a lift of the whole figure ({@see rootLift()}), because the
 *   hip pivots stay at the standing hip height.
 *
 * Coordinates: z is forward (the figure travels toward +Z), y is up. The cycle is a fraction 0..1, one cycle = two steps;
 * a leg's own phase 0 is its heel strike. One cycle covers {@see cycleDistance()} metres of ground, which ties the phase to
 * the distance walked: that is what keeps the planted foot still. Legs shorter than the reference take shorter, faster steps.
 */
final class PlantedGait
{
    /** Leg length (thigh + calf) the authored cycle distance belongs to; shorter legs raise the cadence. */
    public const float REFERENCE_LEG = 0.85;

    /**
     * Distance of one cycle (two steps) for a leg of the reference length, in metres. Tuned: a reference gait of
     * another game uses 1.42 m; 1.3 m keeps the hip dip of the engine's default body at about 5.5 cm instead of
     * 7.1 cm (measured 2026-12-12, headless).
     */
    public const float REFERENCE_CYCLE = 1.3;

    /**
     * Largest cadence factor for short legs (tuned; the reference gait caps at 1.45). Below a leg of about 0.53 m the
     * step stops shrinking; legs under about 0.45 m are outside the range the tests cover (the swing foot is lifted by
     * a few cm and the hip dips deeper).
     */
    public const float MAX_CADENCE_FACTOR = 1.6;

    /** Fraction of a leg's cycle spent in stance. */
    private const float STANCE = 0.6;

    /**
     * Foot pitch at heel strike and at toe-off (toes up positive), degrees. Tuned for a rigid shoe without a toe joint:
     * the reference gait rolls 18 / 46 degrees over a ball joint, the whole shoe would lift its heel too far at that.
     */
    private const float HEEL_DEG = 14.0;
    private const float PUSH_DEG = 28.0;

    /** Heel contact point lands this far behind the centred position (m), scaled by the leg length (tuned, reference -0.035). */
    private const float BIAS = -0.02;

    /** Peak lift of the swing ankle above its Hermite curve (tuned, reference 0.025) and smallest pelvis dip (m) for the reference leg. */
    private const float LIFT = 0.03;
    private const float BOB_MIN = 0.03;

    /** Knee flexion at mid-stance, degrees. */
    private const float KNEE_BASE_DEG = 3.0;

    private readonly float $heelBack;
    private readonly float $toeFront;
    private readonly float $ankleHeight;
    private readonly float $upper;
    private readonly float $lower;
    private readonly float $scale;
    private readonly float $cycle;
    private readonly float $z0;
    private readonly float $hipHigh;
    private readonly float $bob;

    public function __construct(BodyDimensions $body)
    {
        // The shoe is a box centred footForward ahead of the ankle; its bottom edges are the rocker pivots.
        $this->heelBack = $body->footDepth / 2.0 - $body->footForward;
        $this->toeFront = $body->footDepth / 2.0 + $body->footForward;
        $this->ankleHeight = $body->ankleHeight;
        $this->upper = $body->thighLength;
        $this->lower = $body->calfLength;
        $leg = $this->upper + $this->lower;
        $this->scale = max(0.3, min(1.5, $leg / self::REFERENCE_LEG));
        $this->cycle = self::REFERENCE_CYCLE / max(1.0, min(self::MAX_CADENCE_FACTOR, self::REFERENCE_LEG / max(0.1, $leg)));

        // Heel contact point: centres the ankle travel of the stance under the hip.
        $s = self::STANCE;
        $start = $this->heelRocker(deg2rad(self::HEEL_DEG));
        $end = $this->ballRocker(deg2rad(-self::PUSH_DEG));
        $this->z0 = ($start[0] - $this->footLength() + $end[0] + $this->cycle * $s) / 2.0 + self::BIAS * $this->scale;

        // Hip height at mid-stance and the smallest dip that keeps the whole stance within reach.
        $max = ($leg) * 0.998;
        $high = $this->ankleHeight + $this->chain(deg2rad(self::KNEE_BASE_DEG));
        $bob = self::BOB_MIN * $this->scale;
        for ($i = 0; $i <= 60; $i++) {
            $p = $s * $i / 60.0;
            [$z, $y] = $this->stanceFoot($p);
            $zr = $z - $this->cycle * $p;
            $highest = $y + sqrt(max(0.0, $max * $max - $zr * $zr));
            $weight = self::dip($p);
            if ($weight > 0.2) {
                $bob = max($bob, ($high - $highest) / $weight);
            } else {
                $high = min($high, $highest + $bob * $weight);
            }
        }
        $this->hipHigh = $high;
        $this->bob = $bob;
    }

    /** Ground distance of one cycle (two steps), metres. */
    public function cycleDistance(): float
    {
        return $this->cycle;
    }

    /** Stride phase advance in radians per metre walked: the rate that keeps the feet planted. */
    public function strideRate(): float
    {
        return 2.0 * M_PI / $this->cycle;
    }

    /**
     * Height of the hip above the floor at cycle fraction $cycle, relative to the standing hip height (<= 0: the figure sinks
     * a little while walking, most in double support). Add it to the root height when nothing puts the feet on the floor.
     */
    public function rootLift(float $cycle): float
    {
        $p = $this->ownPhase($cycle, 0);

        return $this->hipHigh - $this->bob * self::dip($p) - ($this->ankleHeight + $this->upper + $this->lower);
    }

    /**
     * One leg at cycle fraction $cycle; leg 0 trails leg 1 by half a cycle (leg 1 strikes with its heel at cycle 0).
     * Angles are rotations about X as the part poses use them: a forward swing is negative, the knee flexes positive.
     *
     * @return array{upper: float, knee: float, footPitch: float, ankleZ: float, ankleY: float, reach: float}
     *         ankle position relative to the hip joint (z forward, y up), foot rotation about X (toes up = negative),
     *         and reach = the share of the leg length the foot path asked for before the clamp (> 1 = out of reach)
     */
    public function leg(float $cycle, int $leg): array
    {
        $p = $this->ownPhase($cycle, $leg);
        [$z, $y, $pitch] = $this->footPath($p);
        $hip = $this->hipHigh - $this->bob * self::dip($p);
        $zr = $z - $this->cycle * $p;
        $yr = $y - $hip;

        $length = $this->upper + $this->lower;
        $max = $length * 0.998;
        $reach = hypot($zr, $yr) / $max;
        if ($reach > 1.0) { // end of swing: lift the ankle instead of locking the knee
            $zr = max(-$max, min($max, $zr));
            $yr = -sqrt(max(0.0, $max * $max - $zr * $zr));
        }
        $d = max(1e-6, hypot($zr, $yr));
        $cosKnee = ($this->upper ** 2 + $this->lower ** 2 - $d * $d) / (2.0 * $this->upper * $this->lower);
        $knee = M_PI - acos(max(-1.0, min(1.0, $cosKnee)));
        $cosHip = ($this->upper ** 2 + $d * $d - $this->lower ** 2) / (2.0 * $this->upper * $d);
        $offset = acos(max(-1.0, min(1.0, $cosHip)));

        return [
            'upper' => atan2(-$zr, -$yr) - $offset,
            'knee' => $knee,
            'footPitch' => -$pitch,
            'ankleZ' => $zr,
            'ankleY' => $yr,
            'reach' => $reach,
        ];
    }

    /**
     * Ankle (ground z, height) and foot pitch (toes up positive, radians) of a leg at its own phase.
     *
     * @return array{0: float, 1: float, 2: float}
     */
    public function footPath(float $p): array
    {
        $s = self::STANCE;
        if ($p <= $s) {
            return $this->stanceFoot($p);
        }
        $e = 0.004;
        $a = $this->stanceFoot($s);
        $a2 = $this->stanceFoot($s - $e);
        $b = $this->stanceFoot(0.0);
        $b2 = $this->stanceFoot($e);
        $b[0] += $this->cycle;
        $b2[0] += $this->cycle;
        $w = 1.0 - $s;
        $u = ($p - $s) / $w;
        $u2 = $u * $u;
        $u3 = $u2 * $u;
        $out = [];
        foreach ([0, 1] as $c) {
            $m0 = ($a[$c] - $a2[$c]) / $e;
            $m1 = ($b2[$c] - $b[$c]) / $e;
            if ($c === 0) { // forward travel only: no overshoot past the strike point, no step back after toe-off
                $m0 = max(0.0, $m0);
                $m1 = max(0.0, $m1);
            }
            $out[$c] = (2 * $u3 - 3 * $u2 + 1) * $a[$c] + ($u3 - 2 * $u2 + $u) * $w * $m0 + (-2 * $u3 + 3 * $u2) * $b[$c] + ($u3 - $u2) * $w * $m1;
        }
        $out[1] += self::LIFT * $this->scale * sin(M_PI * $u) ** 2;
        // Toes down at toe-off, heel up at the strike; the shoe never dips below the floor on the way.
        $pitch = $a[2] + ($b[2] - $a[2]) * self::smooth($u);
        $out[1] = max($out[1], $this->lowestAnkle($pitch));

        return [$out[0], $out[1], $pitch];
    }

    /**
     * Planted foot: ankle (ground z, height) and pitch at stance phase 0..STANCE.
     *
     * @return array{0: float, 1: float, 2: float}
     */
    private function stanceFoot(float $p): array
    {
        $s = self::STANCE;
        $f = $p / $s;
        $pitch = deg2rad(self::HEEL_DEG) * (1.0 - self::smooth($f / 0.2)) - deg2rad(self::PUSH_DEG) * self::smooth(($f - 0.6) / 0.4);
        $w = self::smooth(($f - 0.42) / 0.16); // heel pivot -> front pivot while the foot lies flat
        $h = $this->heelRocker(max(0.0, $pitch));
        $b = $this->ballRocker(min(0.0, $pitch));
        $ahead = $this->footLength();

        return [(1.0 - $w) * ($this->z0 - $h[0]) + $w * ($this->z0 + $ahead - $b[0]), (1.0 - $w) * $h[1] + $w * $b[1], $pitch];
    }

    /**
     * [pivot z - ankle z, ankle height above the pivot] of a shoe pitched by $a (toes up) about its back-bottom edge.
     *
     * @return array{0: float, 1: float}
     */
    private function heelRocker(float $a): array
    {
        return [$this->ankleHeight * sin($a) - $this->heelBack * cos($a), $this->ankleHeight * cos($a) + $this->heelBack * sin($a)];
    }

    /**
     * The same for a shoe pitched about its front-bottom edge.
     *
     * @return array{0: float, 1: float}
     */
    private function ballRocker(float $a): array
    {
        return [$this->toeFront * cos($a) + $this->ankleHeight * sin($a), $this->ankleHeight * cos($a) - $this->toeFront * sin($a)];
    }

    /** Sole length: the front edge lies this far ahead of the heel edge on flat ground. */
    private function footLength(): float
    {
        return $this->heelBack + $this->toeFront;
    }

    /** Lowest ankle height at which no sole edge of a shoe pitched by $a is below the floor. */
    private function lowestAnkle(float $a): float
    {
        return $this->ankleHeight * cos($a) + ($a >= 0.0 ? $this->heelBack * sin($a) : -$this->toeFront * sin($a));
    }

    /** Leg chain length (hip to ankle) at a knee flexion. */
    private function chain(float $knee): float
    {
        return sqrt($this->upper ** 2 + $this->lower ** 2 + 2.0 * $this->upper * $this->lower * cos($knee));
    }

    /** Own phase 0..1 of a leg: leg 1 leads, leg 0 trails by half a cycle. */
    private function ownPhase(float $cycle, int $leg): float
    {
        $p = fmod($cycle + ($leg === 0 ? 0.5 : 0.0), 1.0);

        return $p < 0.0 ? $p + 1.0 : $p;
    }

    /** Shape of the pelvis dip over a leg's phase: 1 in double support, 0 at mid-stance; narrow so the stance knee stays long. */
    private static function dip(float $p): float
    {
        return (0.5 + 0.5 * cos(4.0 * M_PI * ($p - 0.04))) ** 1.5;
    }

    private static function smooth(float $x): float
    {
        $x = max(0.0, min(1.0, $x));

        return $x * $x * (3.0 - 2.0 * $x);
    }
}
