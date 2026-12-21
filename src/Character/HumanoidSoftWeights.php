<?php

declare(strict_types=1);

namespace PHPolygon\Character;

use PHPolygon\Animation\PoseRig;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;

/**
 * Smooth joint weights of a kit figure, per vertex, from where the vertex sits relative to the rig's rest joints, so
 * the weights of two overlapping parts agree at the same place (a jacket and the trousers at the waist, a sleeve and
 * the arm) and a figure with garment pieces needs no per-garment weights.
 *
 * A part is bound to a CHAIN of joints: it starts with all its weight on the first joint of the chain and every link
 * (an "op") moves a share of it on to the next joint. The share is a smoothstep of the vertex's distance along the
 * link's axis from a plane near the joint: 0 more than `h` before the plane, 1 more than `h` behind it, so a seam
 * is blended over `2h` and nothing further away is touched. Links that start at the same joint (the two legs at the
 * hip, the five digits at the wrist) form a group: their shares are limited to what the joint has, so a vertex
 * between them splits evenly instead of favouring the first. A link may be limited to a cylinder around its axis
 * (`r0` full, fading to nothing at `r1`) so a pelvis vertex far from the thigh stays with the pelvis.
 *
 * A link is a plain list so the table travels in a worker payload:
 * `[from, to, cx, cy, cz, ux, uy, uz, h, group, r0, r1]` (joint indices, the plane's centre and unit axis, the half
 * width of the blend, the group id or -1, the lateral radii or -1 for none).
 *
 * Linear blending of two joints that turn against each other shrinks what lies between them: the distance of a vertex
 * from the axis of rotation grows by `sqrt(1 - 2w(1-w)(1-cos(theta)))`, 0.5 at w = 0.5 and 120 degrees. The zones here
 * are narrow (centimetres) for that reason: only the thin slab of surface at the joint is pinched, and the kit's
 * overlapping round limb ends hide it. A wider blend collapses a shoulder cap (the rejected 50/50 weighting).
 *
 * Which links a part gets is by its layout name (`Torso`, `Deltoid_0`, ...; a garment piece "Torso:jacket" is its
 * base part), where along them by position. A part without a table (the face parts, the cap) stays rigid.
 */
final class HumanoidSoftWeights
{
    public const string RIGID = 'rigid';
    public const string SOFT = 'soft';

    /** Half width of a hard step: weights switch within a tenth of a millimetre. */
    private const float HARD = 1e-4;

    /** Weights below this are dropped before the strongest four are kept. */
    private const float FLOOR = 1e-4;

    private function __construct() {}

    /**
     * The link tables of a rig: part name => start joint and links.
     *
     * @param bool $soft smooth the body's seams (waist, neck, shoulders, elbows, wrists, hips, knees, ankles)
     * @param bool $fingers bind the hands to the finger joints of the rig (`HumanoidRig::forSpec($spec, true)`)
     * @param bool $smoothFingers with fingers: blend at the finger joints (else a hard step per phalanx)
     * @return array<string, array{0: int, 1: list<list<float|int>>}> part => [start joint index, links]
     */
    public static function tables(HumanoidSpec $spec, PoseRig $rig, bool $soft, bool $fingers, bool $smoothFingers): array
    {
        $d = $spec->body;
        $k = $d->shoulderY / 1.36;
        $names = $rig->jointNames();
        $index = array_flip($names);
        $world = $rig->solveRaw([[], null]);
        $pos = static fn (string $j): Vec3 => new Vec3($world[$j][0], $world[$j][1], $world[$j][2]);
        $dir = static fn (string $a, string $b): Vec3 => $pos($b)->sub($pos($a))->normalize();
        $up = new Vec3(0.0, 1.0, 0.0);
        $down = new Vec3(0.0, -1.0, 0.0);
        $link = static fn (string $from, string $to, Vec3 $c, Vec3 $u, float $h, int $group = -1, float $r0 = -1.0, float $r1 = -1.0, float ...$chain): array
            => self::link($index[$from], $index[$to], $c, $u, $h, $group, $r0, $r1, ...$chain);
        $table = [];

        if ($soft) {
            $chinY = $d->shoulderY + $spec->head->centerAboveShoulder - $spec->head->height / 2.0;
            $waist = [
                $link(HumanoidRig::PELVIS, HumanoidRig::SPINE, new Vec3(0.0, $world[HumanoidRig::SPINE][1] - 0.03 * $k, 0.0), $up, 0.05 * $k),
                $link(HumanoidRig::SPINE, HumanoidRig::CHEST, new Vec3(0.0, $world[HumanoidRig::CHEST][1] - 0.07 * $k, 0.0), $up, 0.07 * $k),
            ];
            $neck = $link(HumanoidRig::CHEST, HumanoidRig::NECK, new Vec3(0.0, $d->shoulderY + 0.08 * $k, 0.0), $up, 0.04 * $k);
            $head = $link(HumanoidRig::NECK, HumanoidRig::HEAD, new Vec3(0.0, $chinY + 0.025 * $k, 0.0), $up, 0.04 * $k);
            // The collar follows the neck where the neck follows the chest: both parts blend at the same plane.
            $table['Torso'] = [$index[HumanoidRig::PELVIS], [...$waist, $neck]];
            $hips = [];
            foreach ([-1, 1] as $i => $side) {
                $hip = HumanoidRig::side('hip', $side);
                $hips[] = $link(HumanoidRig::PELVIS, $hip, $pos($hip), $down->add($dir($hip, HumanoidRig::side('knee', $side)))->normalize(), 0.06 * $k, 1, 0.085 * $k, 0.13 * $k);
            }
            $table['Hip'] = [$index[HumanoidRig::PELVIS], [...$waist, ...$hips]];
            $table['Neck'] = [$index[HumanoidRig::CHEST], [$neck, $head]];
            $table['Head'] = [$index[HumanoidRig::NECK], [$head]];
            foreach ([-1, 1] as $i => $side) {
                $s = HumanoidRig::side('shoulder', $side);
                $e = HumanoidRig::side('elbow', $side);
                $w = HumanoidRig::side('wrist', $side);
                $h = HumanoidRig::side('hip', $side);
                $kn = HumanoidRig::side('knee', $side);
                $a = HumanoidRig::side('ankle', $side);
                $shoulder = $link(HumanoidRig::CHEST, $s, $pos($s), $down->add($dir($s, $e))->normalize(), 0.07 * $k);
                $elbow = $link($s, $e, $pos($e), $dir($s, $e)->add($dir($e, $w))->normalize(), 0.035 * $k);
                $wrist = $link($e, $w, $pos($w), $dir($e, $w), 0.025 * $k);
                $hipLink = $link(HumanoidRig::PELVIS, $h, $pos($h), $down->add($dir($h, $kn))->normalize(), 0.06 * $k);
                $knee = $link($h, $kn, $pos($kn), $dir($h, $kn)->add($dir($kn, $a))->normalize(), 0.045 * $k);
                $ankle = $link($kn, $a, $pos($a), $dir($kn, $a), 0.04 * $k);
                $table["Deltoid_{$i}"] = [$index[HumanoidRig::CHEST], [$shoulder]];
                $table["Arm_{$i}"] = [$index[HumanoidRig::CHEST], [$shoulder, $elbow]];
                $table["Forearm_{$i}"] = [$index[$s], [$elbow, $wrist]];
                $table["Hand_{$i}"] = [$index[$e], [$wrist]];
                $table["Leg_{$i}"] = [$index[HumanoidRig::PELVIS], [...$waist, $hipLink, $knee]];
                $table["Shin_{$i}"] = [$index[$h], [$knee, $ankle]];
                $table["Foot_{$i}"] = [$index[$kn], [$ankle]];
            }
        }

        if ($fingers) {
            foreach ([-1, 1] as $i => $side) {
                $wrist = HumanoidRig::side('wrist', $side);
                $q = $world[$wrist];
                $rotation = new Quaternion($q[3], $q[4], $q[5], $q[6]);
                $first = [];
                $rest = [];
                foreach (HumanoidHands::geometry($spec, $side) as $digit => $g) {
                    $joint = static fn (int $n): string => HumanoidHands::jointName($digit, $n, $side);
                    $p = [$pos($joint(1)), $pos($joint(2)), $pos($joint(3))];
                    $tip = $pos($wrist)->add($rotation->rotateVec3($g['tip']));
                    $u = [$p[1]->sub($p[0])->normalize(), $p[2]->sub($p[1])->normalize(), $tip->sub($p[2])->normalize()];
                    $thumb = $digit === 'thumb';
                    $width = $g['radii'][0] * 1.25;
                    $hard = static fn (float $h): float => $smoothFingers ? $h * $k : self::HARD;
                    $reach = static fn (float $r0, float $r1): array => $smoothFingers ? [$r0 * $k, $r1 * $k] : [$r0 * $k, $r0 * $k + self::HARD];
                    [$r0, $r1] = $thumb ? $reach(0.016, 0.026) : $reach($width, $width + 0.007);
                    // The digit's own polyline limits every link: a curled fingertip is far from the first segment's line.
                    $chain = self::flatten([$p[0], $p[1], $p[2], $tip]);
                    $first[] = $link($wrist, $joint(1), $p[0], $u[0], $hard($thumb ? 0.012 : 0.008), 2 + $i, $r0, $r1, ...$chain);
                    [$r0, $r1] = $reach($width, $width + 0.007);
                    $rest[] = $link($joint(1), $joint(2), $p[1], $u[0]->add($u[1])->normalize(), $hard(0.006), -1, $r0, $r1, ...$chain);
                    $rest[] = $link($joint(2), $joint(3), $p[2], $u[1]->add($u[2])->normalize(), $hard(0.005), -1, $r0, $r1, ...$chain);
                }
                // Rigid weights keep the whole hand on the wrist; soft ones already start it on the elbow.
                $existing = $table["Hand_{$i}"] ?? [$index[$wrist], []];
                $table["Hand_{$i}"] = [$existing[0], [...$existing[1], ...$first, ...$rest]];
            }
        }

        return $table;
    }

    /**
     * The weights of one vertex: `[joint index, weight]`, at most four, heaviest first, summing to 1.
     *
     * @param list<list<float|int>> $links
     * @return list<array{0: int, 1: float}>
     */
    public static function weigh(int $start, array $links, float $x, float $y, float $z): array
    {
        $w = [$start => 1.0];
        $n = count($links);
        for ($i = 0; $i < $n;) {
            $group = (int) $links[$i][9];
            $j = $i + 1;
            if ($group >= 0) {
                while ($j < $n && (int) $links[$j][9] === $group) {
                    $j++;
                }
            }
            $from = (int) $links[$i][0];
            $have = $w[$from] ?? 0.0;
            if ($have > 0.0) {
                $amounts = [];
                $sum = 0.0;
                for ($m = $i; $m < $j; $m++) {
                    $l = $links[$m];
                    $dx = $x - $l[2];
                    $dy = $y - $l[3];
                    $dz = $z - $l[4];
                    $along = $dx * $l[5] + $dy * $l[6] + $dz * $l[7];
                    $h = $l[8];
                    if ($along <= -$h) {
                        continue;
                    }
                    $t = 0.5 + 0.5 * $along / $h;
                    $s = $t >= 1.0 ? 1.0 : $t * $t * (3.0 - 2.0 * $t);
                    if ($l[10] >= 0.0) {
                        if (isset($l[12])) {
                            $dist = self::distanceToChain($l, $x, $y, $z);
                        } else {
                            $ax = $dx - $along * $l[5];
                            $ay = $dy - $along * $l[6];
                            $az = $dz - $along * $l[7];
                            $dist = sqrt($ax * $ax + $ay * $ay + $az * $az);
                        }
                        if ($dist >= $l[11]) {
                            continue;
                        }
                        if ($dist > $l[10]) {
                            $f = ($dist - $l[10]) / ($l[11] - $l[10]);
                            $s *= 1.0 - $f * $f * (3.0 - 2.0 * $f);
                        }
                    }
                    $amounts[$m] = $s;
                    $sum += $s;
                }
                if ($sum > 0.0) {
                    $scale = $sum > 1.0 ? 1.0 / $sum : 1.0;
                    foreach ($amounts as $m => $a) {
                        $to = (int) $links[$m][1];
                        $w[$to] = ($w[$to] ?? 0.0) + $have * $a * $scale;
                    }
                    $w[$from] = $have * (1.0 - min($sum, 1.0));
                }
            }
            $i = $j;
        }

        arsort($w);
        $kept = [];
        $total = 0.0;
        foreach ($w as $joint => $weight) {
            if ($weight < self::FLOOR || count($kept) === 4) {
                break;
            }
            $kept[] = [(int) $joint, $weight];
            $total += $weight;
        }

        return array_map(static fn (array $e): array => [$e[0], $e[1] / $total], $kept);
    }

    /**
     * One link: from joint, to joint, plane point, axis, half width, group, lateral radii, then the digit polyline (x, y, z each).
     *
     * @param float ...$chain
     * @return list<float|int>
     */
    private static function link(int $from, int $to, Vec3 $c, Vec3 $u, float $h, int $group, float $r0, float $r1, float ...$chain): array
    {
        return [$from, $to, $c->x, $c->y, $c->z, $u->x, $u->y, $u->z, $h, $group, $r0, $r1, ...array_values($chain)];
    }

    /**
     * @param list<Vec3> $points
     * @return list<float>
     */
    private static function flatten(array $points): array
    {
        $out = [];
        foreach ($points as $p) {
            array_push($out, $p->x, $p->y, $p->z);
        }

        return $out;
    }

    /**
     * Distance from a point to the polyline a link carries from index 12 on (x, y, z per point): the digit a finger
     * link belongs to, so a curled fingertip far from its first segment still counts as that finger's.
     *
     * @param list<float|int> $link
     */
    private static function distanceToChain(array $link, float $x, float $y, float $z): float
    {
        $best = INF;
        for ($i = 12, $n = count($link) - 3; $i < $n; $i += 3) {
            $ax = $link[$i];
            $ay = $link[$i + 1];
            $az = $link[$i + 2];
            $bx = $link[$i + 3] - $ax;
            $by = $link[$i + 4] - $ay;
            $bz = $link[$i + 5] - $az;
            $length = $bx * $bx + $by * $by + $bz * $bz;
            $t = $length > 0.0 ? max(0.0, min(1.0, (($x - $ax) * $bx + ($y - $ay) * $by + ($z - $az) * $bz) / $length)) : 0.0;
            $best = min($best, ($x - $ax - $t * $bx) ** 2 + ($y - $ay - $t * $by) ** 2 + ($z - $az - $t * $bz) ** 2);
        }

        return sqrt($best);
    }
}
