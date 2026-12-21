<?php

declare(strict_types=1);

namespace PHPolygon\Character;

use PHPolygon\Geometry\Hand\FingerShape;
use PHPolygon\Geometry\Hand\HandShape;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;

/**
 * The fingers of a kit figure: where the finger joints of {@see HumanoidRig::forSpec()} (`fingers: true`) sit, and the
 * hand poses that bend them as pure functions, so a game can close a hand around a weapon's fore-end or a pistol grip
 * of a given radius.
 *
 * Joints: per hand and digit three, `<digit>_<n>_<side>` with digit thumb, index, middle, ring, little, n = 1..3 and
 * side `r` (the figure's right, -X) or `l`. For the four fingers n = 1 is the knuckle, 2 the middle and 3 the end
 * joint; for the thumb n = 1 is the base joint inside the ball of the thumb, 2 the next and 3 the last one. They are
 * children of `wrist_*` (`index_1_r` > `index_2_r` > `index_3_r`), at rest orientation identity, so a pose entry is a
 * rotation in the wrist's frame. The joints follow the digit chains of {@see HandShape::relaxed()}, the hand the kit
 * builds ({@see HumanoidKit}); a hand a game replaces with `withPart()` keeps its meshes, the joints stay where the
 * kit's hand has them.
 *
 * The rest hand is the relaxed, curled one the mesh is built in: an empty pose. {@see open()} undoes that curl,
 * {@see grip()} closes it around a cylinder. A cylinder lies ACROSS the palm: its axis ({@see gripAxis()}) is the
 * hand's thumb direction, parallel to the knuckle line, as a hand holds a pistol grip or a rail.
 */
final class HumanoidHands
{
    public const array DIGITS = ['thumb', 'index', 'middle', 'ring', 'little'];

    /** Joints per digit. */
    public const int PHALANGES = 3;

    /** A finger pad's half thickness added to a cylinder's radius: the circle the joints follow. */
    private const float PAD = 0.0085;

    /** How far a closed hand swings its thumb in toward the palm (radians, about the hand's Y axis). */
    private const float THUMB_SWING = 0.6;

    /** The most one finger joint bends (radians). */
    private const float MAX_BEND = 1.75;

    private function __construct() {}

    /** Name of a finger joint: `jointName('index', 1, -1)` = `index_1_r`. */
    public static function jointName(string $digit, int $phalanx, int $side): string
    {
        return $digit . '_' . $phalanx . ($side < 0 ? '_r' : '_l');
    }

    /**
     * Every finger joint of both hands in FK order (right hand first), the names {@see HumanoidRig::forSpec()} appends.
     *
     * @return list<string>
     */
    public static function jointNames(): array
    {
        $out = [];
        foreach ([-1, 1] as $side) {
            foreach (self::DIGITS as $digit) {
                for ($n = 1; $n <= self::PHALANGES; $n++) {
                    $out[] = self::jointName($digit, $n, $side);
                }
            }
        }

        return $out;
    }

    /**
     * The digits of one hand in the wrist's frame (the frame the finger joints rotate in), the side's mirror applied.
     * Joint `n` sits at `joints[n - 1]`, segment `n` runs from there along `directions[n - 1]` for `lengths[n - 1]`.
     *
     * @return array<string, array{joints: list<Vec3>, directions: list<Vec3>, lengths: list<float>, radii: list<float>, tip: Vec3}>
     */
    public static function geometry(HumanoidSpec $spec, int $side): array
    {
        $out = [];
        foreach (self::digits($spec) as $name => $digit) {
            $joints = [];
            $directions = [];
            $at = $digit->root;
            foreach ($digit->lengths as $i => $length) {
                $d = $digit->directions[$i]->normalize();
                $joints[] = self::toWrist($spec, $side, $at);
                $directions[] = self::dirToWrist($spec, $side, $d);
                $at = $at->add($d->mul($length));
            }
            $out[$name] = [
                'joints' => $joints, 'directions' => $directions, 'lengths' => $digit->lengths,
                'radii' => $digit->radii, 'tip' => self::toWrist($spec, $side, $at),
            ];
        }

        return $out;
    }

    /**
     * The empty pose: the relaxed, slightly curled hand the mesh is built in.
     *
     * @return array<string, Quaternion> joint => rotation, none
     */
    public static function relaxed(): array
    {
        return [];
    }

    /**
     * The straight, open hand: every digit's rest curl taken out.
     *
     * @return array<string, Quaternion> joint => rotation relative to rest
     */
    public static function open(HumanoidSpec $spec, int $side): array
    {
        $out = [];
        foreach (self::digits($spec) as $name => $digit) {
            $rest = self::restAngles($digit);
            self::chain($out, $spec, $side, $name, array_fill(0, count($rest), 0.0), $rest);
        }

        return $out;
    }

    /**
     * The hand closed around a cylinder of the given radius (metres, its axis along {@see gripAxis()}, its centre at
     * {@see gripCenter()}): each digit's segments follow a circle of the cylinder's radius plus a finger pad, as
     * chords of it, so a thin pipe is wrapped tight and a thick one holds the fingers apart. No joint bends past 100
     * degrees: a radius below about 1.5 cm is a fist.
     *
     * @return array<string, Quaternion> joint => rotation relative to rest
     */
    public static function grip(HumanoidSpec $spec, int $side, float $radius): array
    {
        if ($radius <= 0.0) {
            throw new \InvalidArgumentException('HumanoidHands::grip: the radius must be positive.');
        }
        $k = self::scale($spec);
        $circle = $radius + self::PAD * $k;
        $out = [];
        foreach (self::digits($spec) as $name => $digit) {
            $rest = self::restAngles($digit);
            $target = [];
            $before = 0.0;
            foreach ($digit->lengths as $i => $length) {
                $arc = 2.0 * asin(min(1.0, $length / (2.0 * $circle)));
                // A chord of the circle: it lies at the angle of the arc before it plus half its own.
                $target[] = $before + $arc / 2.0;
                $before += $arc;
            }
            // Joint bend limit: clamp the turn at each joint, which moves every segment behind it.
            $clamped = [];
            $shift = 0.0;
            foreach ($target as $i => $angle) {
                $turn = $angle - ($target[$i - 1] ?? 0.0);
                $shift += min($turn, self::MAX_BEND) - $turn;
                $clamped[] = $angle + $shift;
            }
            self::chain($out, $spec, $side, $name, $clamped, $rest);
            if ($name === 'thumb') {
                // Opposition: the thumb swings in toward the palm before it curls, as it does against the fingers.
                $first = self::jointName('thumb', 1, $side);
                $swing = Quaternion::fromAxisAngle(new Vec3(0.0, 1.0, 0.0), ($side < 0 ? 1.0 : -1.0) * self::THUMB_SWING);
                $out[$first] = $swing->multiply($out[$first]);
            }
        }

        return $out;
    }

    /**
     * Where a cylinder's axis lies in a closed hand: a point of the axis in the wrist's frame, measured from the wrist
     * joint (`jointMatrix(wrist) * translation(result)` is it in the figure's frame). Put the weapon's axis here and
     * the closed fingers touch it.
     */
    public static function gripCenter(HumanoidSpec $spec, int $side, float $radius): Vec3
    {
        $k = self::scale($spec);
        $knuckles = [];
        foreach (self::digits($spec) as $name => $digit) {
            if ($name !== 'thumb') {
                $knuckles[] = $digit->root;
            }
        }
        $n = count($knuckles);
        $x = 0.0;
        $y = 0.0;
        foreach ($knuckles as $p) {
            $x += $p->x / $n;
            $y += $p->y / $n;
        }
        $center = new Vec3($x + $radius + self::PAD * $k, $y, 0.0);

        return self::toWrist($spec, $side, $center);
    }

    /** The axis a gripped cylinder lies along, in the wrist's frame (the direction of the thumb side, unit length). */
    public static function gripAxis(HumanoidSpec $spec, int $side): Vec3
    {
        return self::dirToWrist($spec, $side, new Vec3(0.0, 0.0, 1.0));
    }

    /** The hand's scale against the 0.185 m hand the shape tables are written for. */
    private static function scale(HumanoidSpec $spec): float
    {
        return $spec->profiles->handLength / 0.185;
    }

    /** @return array<string, FingerShape> */
    private static function digits(HumanoidSpec $spec): array
    {
        $p = $spec->profiles;
        $shape = HandShape::relaxed($p->handLength, $p->handThickness);
        $out = ['thumb' => $shape->thumb ?? throw new \LogicException('HumanoidHands: the hand shape has no thumb.')];
        foreach (['index', 'middle', 'ring', 'little'] as $i => $name) {
            $out[$name] = $shape->fingers[$i];
        }

        return $out;
    }

    /**
     * Each segment's angle in the hand's flexion plane (radians from "straight along the finger root's pull toward the
     * wrist's -Y", positive toward the palm), as the relaxed hand has it.
     *
     * @return list<float>
     */
    private static function restAngles(FingerShape $digit): array
    {
        $out = [];
        foreach ($digit->directions as $d) {
            $u = $d->normalize();
            $out[] = atan2($u->x, -$u->y);
        }

        return $out;
    }

    /**
     * Turns segment angles (absolute, from the hand's -Y) into joint rotations relative to the rest angles: joint n
     * bends by the difference of its segment's turn against the segment before it. The axis is the hand's Z, carried
     * to the wrist's frame; a left hand is the mirror, so its angle flips.
     *
     * @param array<string, Quaternion> $out
     * @param list<float> $target
     * @param list<float> $rest
     */
    private static function chain(array &$out, HumanoidSpec $spec, int $side, string $digit, array $target, array $rest): void
    {
        $axis = self::dirToWrist($spec, $side, new Vec3(0.0, 0.0, 1.0));
        $sign = $side < 0 ? 1.0 : -1.0;
        $before = 0.0;
        foreach ($target as $i => $angle) {
            $turn = $angle - $rest[$i];
            $out[self::jointName($digit, $i + 1, $side)] = Quaternion::fromAxisAngle($axis, $sign * ($turn - $before));
            $before = $turn;
        }
    }

    /** A point of the hand's frame (palm +X, fingers -Y, thumb +Z) in the wrist's frame, relative to the wrist. */
    private static function toWrist(HumanoidSpec $spec, int $side, Vec3 $p): Vec3
    {
        $r = self::pronation($spec)->rotateVec3($p);

        return $side > 0 ? new Vec3(-$r->x, $r->y, $r->z) : $r;
    }

    private static function dirToWrist(HumanoidSpec $spec, int $side, Vec3 $d): Vec3
    {
        return self::toWrist($spec, $side, $d);
    }

    /** What the kit turns the right hand by about the forearm ({@see HumanoidKit}). */
    private static function pronation(HumanoidSpec $spec): Quaternion
    {
        return Quaternion::fromAxisAngle(new Vec3(0.0, 1.0, 0.0), $spec->profiles->handPronation);
    }
}
