<?php

declare(strict_types=1);

namespace PHPolygon\Geometry\Hand;

use PHPolygon\Geometry\Implicit\DistanceGrid;
use PHPolygon\Geometry\Implicit\SurfaceNets;
use PHPolygon\Geometry\MeshData;
use PHPolygon\Geometry\MeshDecimator;
use PHPolygon\Geometry\TubeLoftMesh;
use PHPolygon\Geometry\TubeStation;
use PHPolygon\Math\Vec3;
use PHPolygon\Runtime\PerfProfiler;

/**
 * Build a hand from a {@see HandShape}: ONE seamless skin – a cupped palm with
 * the ball of the thumb and the pad of the little finger, jointed fingers with
 * knuckles and soft tips, a thumb with its web – plus nails as geometry (one
 * mesh, one material).
 *
 * The skin is a distance field ({@see DistanceGrid}): every digit is blended
 * into the palm with a fillet, but not into its neighbours, so the fingers stay
 * separate. It is extracted with {@see SurfaceNets} and reduced to the triangle
 * budget with {@see MeshDecimator}. That costs several seconds – generate once
 * and keep the mesh (bake it, or cache it).
 *
 * Frame: wrist joint at the origin, fingers toward −Y, palm toward +X, thumb
 * toward +Z (a right hand; {@see MeshData::mirrored()} gives the left). The palm
 * starts slightly above the wrist so it can nest into a forearm.
 */
final class HandMesh
{
    /** Lattice spacing of the distance field (metres, for an adult hand). */
    private const float CELL = 0.0019;
    /** Fillet where a finger, and where the thumb, grows out of the palm. */
    private const float FINGER_BLEND = 0.0055;
    private const float THUMB_BLEND = 0.0120;

    /**
     * @param int $triangles Budget of the skin; the nails come on top (about 70 each).
     */
    public static function generate(HandShape $shape, int $triangles = 2600): MeshData
    {
        return PerfProfiler::section('mesh.generate.hand', static fn(): MeshData
            => self::generateImpl($shape, max(200, $triangles)));
    }

    private static function generateImpl(HandShape $shape, int $triangles): MeshData
    {
        // The sampled fields are released before the decimation needs memory.
        $mesh = MeshDecimator::decimate(self::skin($shape), $triangles);
        $digits = $shape->fingers;
        if ($shape->thumb !== null) {
            $digits[] = $shape->thumb;
        }

        return MeshData::merge($mesh, ...array_map(self::nail(...), $digits));
    }

    /** The dense surface of palm, pads and digits. */
    private static function skin(HandShape $shape): MeshData
    {
        $digits = $shape->fingers;
        if ($shape->thumb !== null) {
            $digits[] = $shape->thumb;
        }

        [$min, $max] = self::bounds($shape);
        $scale = ($max->y - $min->y) / 0.23; // the adult preset spans about this
        // The cuff only widens the box: it must not change the resolution.
        foreach ($shape->cuff as $s) {
            $r = max($s->sidePos, $s->sideNeg, $s->up, $s->down) * 2.0 + 0.004;
            $min = new Vec3(min($min->x, $s->center->x - $r), min($min->y, $s->center->y - $r), min($min->z, $s->center->z - $r));
            $max = new Vec3(max($max->x, $s->center->x + $r), max($max->y, $s->center->y + $r), max($max->z, $s->center->z + $r));
        }
        $grid = new DistanceGrid($min, $max, self::CELL * $scale);

        $palmUp = new Vec3(1.0, 0.0, 0.0);
        $palm = $grid->blank();
        $palm->addTube($shape->palm, $palmUp);
        foreach ([$shape->thenar, $shape->hypothenar] as $pad) {
            if (count($pad) >= 2) {
                $field = $grid->blank();
                $field->addTube($pad, $palmUp);
                $palm->smoothUnion($field, 0.008 * $scale);
            }
        }

        if (count($shape->cuff) >= 2) {
            $field = $grid->blank();
            $field->addTube($shape->cuff, $shape->cuffUp ?? $palmUp);
            $palm->smoothUnion($field, 0.005 * $scale);
        }

        $skin = clone $palm;
        foreach ($digits as $digit) {
            $field = $grid->blank();
            $field->addTube(self::stations($digit), $digit->pad);
            $blend = $digit === $shape->thumb ? self::THUMB_BLEND : self::FINGER_BLEND;
            // Blend each digit with the palm on its own, then join hard: the
            // fillet never reaches across to the neighbouring finger.
            $joined = clone $palm;
            $joined->smoothUnion($field, $blend * $scale);
            $skin->union($joined);
        }

        return SurfaceNets::generate($skin);
    }

    /** @return array{Vec3, Vec3} the box the field is sampled in */
    private static function bounds(HandShape $shape): array
    {
        $tubes = [$shape->palm, $shape->thenar, $shape->hypothenar];
        foreach ($shape->fingers as $finger) {
            $tubes[] = self::stations($finger);
        }
        if ($shape->thumb !== null) {
            $tubes[] = self::stations($shape->thumb);
        }
        $min = [INF, INF, INF];
        $max = [-INF, -INF, -INF];
        foreach ($tubes as $tube) {
            foreach ($tube as $s) {
                $r = max($s->sidePos, $s->sideNeg, $s->up, $s->down) * 1.5 + 0.004;
                foreach ([$s->center->x, $s->center->y, $s->center->z] as $axis => $value) {
                    $min[$axis] = min($min[$axis], $value - $r);
                    $max[$axis] = max($max[$axis], $value + $r);
                }
            }
        }

        return [new Vec3(...$min), new Vec3(...$max)];
    }

    /**
     * The cross-sections of a digit: swollen knuckles, slimmer shafts, a soft
     * pad at the tip that is flat under the nail.
     *
     * @return list<TubeStation>
     */
    private static function stations(FingerShape $finger): array
    {
        [$joints, $directions] = self::joints($finger);
        $count = count($finger->lengths);
        // One section: radius across, toward the pad, toward the back.
        $station = static fn (Vec3 $at, float $side, float $pad, float $back): TubeStation
            => new TubeStation($at, $side, $side, $pad, $back);

        $r0 = $finger->radii[0];
        $stations = [
            $station($joints[0]->sub($directions[0]->mul($finger->rootDepth)), $r0 * 0.95, $r0 * 0.85, $r0 * 0.80),
        ];
        for ($i = 0; $i < $count; $i++) {
            $a = $joints[$i];
            $d = $directions[$i];
            $l = $finger->lengths[$i];
            $from = $finger->radii[$i];
            $to = $finger->radii[$i + 1];
            $stations[] = $station($a, $from * 1.02, $from * 0.95, $from * ($i === 0 ? 1.06 : 1.05));
            if ($i < $count - 1) {
                $mid = ($from + $to) / 2.0;
                $stations[] = $station($a->add($d->mul($l * 0.30)), $mid * 0.93, $mid * 0.99, $mid * 0.86);
                $stations[] = $station($a->add($d->mul($l * 0.72)), $mid * 0.91, $mid * 0.96, $mid * 0.85);
            } else {
                $stations[] = $station($a->add($d->mul($l * 0.45)), $from * 0.91, $from * 0.99, $from * 0.80);
                // The rounded end reaches the joint chain's tip.
                $stations[] = $station($a->add($d->mul(max(0.55 * $l, $l - $to * 0.85))), $to * 0.96, $to * 1.00, $to * 0.78);
            }
        }

        return $stations;
    }

    /** @return array{list<Vec3>, list<Vec3>} joint centres (incl. the tip) and segment directions */
    private static function joints(FingerShape $finger): array
    {
        $joints = [$finger->root];
        $directions = [];
        foreach ($finger->lengths as $i => $length) {
            $directions[] = $finger->directions[$i]->normalize();
            $joints[] = $joints[$i]->add($directions[$i]->mul($length));
        }

        return [$joints, $directions];
    }

    /** The nail: a thin, rounded plate on the back of the last segment, barely proud of it. */
    private static function nail(FingerShape $finger): MeshData
    {
        [$joints, $directions] = self::joints($finger);
        $count = count($finger->lengths);
        $d = $directions[$count - 1];
        $a = $joints[$count - 1];
        $l = $finger->lengths[$count - 1];
        $from = $finger->radii[$count - 1];
        $tip = $finger->radii[$count];
        $back = $finger->pad->sub($d->mul($d->dot($finger->pad)))->normalize()->mul(-1.0);

        $stations = [];
        foreach ([[0.44, 0.42], [0.56, 0.62], [0.74, 0.62], [0.84, 0.46]] as [$along, $width]) {
            // The finger's back surface here (see the tip sections in stations()).
            $surface = $along < 0.45
                ? $from * 0.80
                : $from * 0.80 + ($tip * 0.78 - $from * 0.80) * min(1.0, ($along - 0.45) / 0.30);
            $stations[] = new TubeStation(
                $a->add($d->mul($l * $along))->add($back->mul($surface - $tip * 0.13)),
                $tip * $width,
                $tip * $width,
                $tip * 0.13,
                $tip * 0.20,
                0.25,
            );
        }

        return TubeLoftMesh::generate($stations, $back, 8, $l * 0.05, $l * 0.05, 1);
    }
}
