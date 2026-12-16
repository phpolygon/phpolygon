<?php

declare(strict_types=1);

namespace PHPolygon\Geometry;

use PHPolygon\Component\RollerShutter;
use PHPolygon\Math\Vec3;

/**
 * The two meshes of a roller shutter gate, both with their origin at the middle of the
 * opening's bottom edge (width along X, passage along Z):
 *
 * - the **curtain**: `$slats` slats stacked upward from y = 0, the lowest one the
 *   bottom bar. The curtain is never scaled: a partly open gate draws fewer slats and
 *   lifts them ({@see \PHPolygon\System\RollerShutterSystem}), so the slats and their
 *   texture keep their size. What sticks out above the opening (less than one slat)
 *   is inside the drum housing.
 * - the **housing**: the drum casing above the opening, plus the two guide rails
 *   beside it when the gate has a rail width.
 *
 * UVs are in metres (u along the face, v up from the origin), so a tiling material
 * looks the same on a gate of any size. Ids are built from the dimensions: gates of
 * the same size share their meshes.
 */
final class RollerShutterMesh
{
    /** Share of the slat pitch taken by the recessed joint between two slats. */
    private const float JOINT = 0.12;

    /** Depth of a slat and of the joint, as shares of the curtain thickness (the bottom bar has the full one). */
    private const float SLAT_DEPTH = 0.7;
    private const float JOINT_DEPTH = 0.35;

    /**
     * How far the normals of a slat's faces lean down at its lower edge and up at its upper one:
     * the slat is flat but shades as a rounded one, so the courses read although the joints are
     * only about a centimetre deep.
     */
    private const float BULGE = 0.6;

    /** Slats a curtain needs to cover $closedHeight metres. */
    public static function slatCount(float $closedHeight, float $slatHeight): int
    {
        return $closedHeight <= 0.0 ? 0 : (int) ceil($closedHeight / $slatHeight - 1e-6);
    }

    public static function curtainId(float $width, float $slatHeight, float $thickness, int $slats): string
    {
        return sprintf('roller_curtain_%s_%s_%s_%d', self::mm($width), self::mm($slatHeight), self::mm($thickness), $slats);
    }

    public static function housingId(RollerShutter $shutter): string
    {
        return 'roller_housing_' . implode('_', array_map(self::mm(...), [
            $shutter->width, $shutter->height, $shutter->drumHeight, $shutter->drumDepth,
            $shutter->railWidth, $shutter->railDepth,
        ]));
    }

    /** Register the curtain of this many slats (lazily) if it is not there yet; returns its id. */
    public static function registerCurtain(RollerShutter $shutter, int $slats): string
    {
        $width = $shutter->width;
        $slatHeight = $shutter->slatHeight;
        $thickness = $shutter->thickness;
        $id = self::curtainId($width, $slatHeight, $thickness, $slats);
        if (!MeshRegistry::has($id)) {
            MeshRegistry::registerLazy($id, static fn (): MeshData => self::curtain($width, $slatHeight, $thickness, $slats));
        }

        return $id;
    }

    /** Register the housing of this gate (lazily) if it is not there yet; returns its id. */
    public static function registerHousing(RollerShutter $shutter): string
    {
        $id = self::housingId($shutter);
        if (!MeshRegistry::has($id)) {
            $copy = clone $shutter;
            MeshRegistry::registerLazy($id, static fn (): MeshData => self::housing($copy));
        }

        return $id;
    }

    public static function leafId(RollerShutter $shutter): string
    {
        return 'portcullis_' . implode('_', array_map(self::mm(...), [
            $shutter->width, $shutter->height, $shutter->thickness, $shutter->barWidth, $shutter->barSpacing,
            $shutter->railSpacing, $shutter->railHeight, $shutter->spikeHeight,
        ]));
    }

    /** Register the portcullis leaf of this gate (lazily) if it is not there yet; returns its id. */
    public static function registerLeaf(RollerShutter $shutter): string
    {
        $id = self::leafId($shutter);
        if (!MeshRegistry::has($id)) {
            $copy = clone $shutter;
            MeshRegistry::registerLazy($id, static fn (): MeshData => self::portcullis($copy));
        }

        return $id;
    }

    /**
     * The leaf of a portcullis, origin at the middle of its bottom edge, standing up to the opening's height: evenly spread
     * vertical bars (a spike at each foot) and horizontal rails, all of the gate's thickness.
     */
    public static function portcullis(RollerShutter $shutter): MeshData
    {
        $half = $shutter->width * 0.5;
        $bar = max(0.005, $shutter->barWidth);
        $depth = $shutter->thickness * 0.5;
        $spike = max(0.0, min($shutter->spikeHeight, $shutter->height * 0.5));
        $count = max(2, (int) ceil(($shutter->width - $bar) / max($shutter->barSpacing, $bar * 1.5)) + 1);
        $step = ($shutter->width - $bar) / ($count - 1);

        $boxes = [];
        $spikes = [];
        for ($i = 0; $i < $count; $i++) {
            $x = -$half + $bar * 0.5 + $i * $step;
            $boxes[] = [$x - $bar * 0.5, $x + $bar * 0.5, $spike, $shutter->height, $depth, 0.0];
            if ($spike > 0.0) {
                $tip = new Vec3($x, 0.0, 0.0);
                $spikes[] = ConvexSolidMesh::prism(
                    [new Vec3($x - $bar * 0.5, $spike, -$depth), new Vec3($x + $bar * 0.5, $spike, -$depth), new Vec3($x + $bar * 0.5, $spike, $depth), new Vec3($x - $bar * 0.5, $spike, $depth)],
                    [$tip, $tip, $tip, $tip],
                );
            }
        }
        $rails = max(1, (int) floor($shutter->height / max($shutter->railSpacing, 0.1)));
        for ($r = 0; $r < $rails; $r++) {
            $y = $spike + ($shutter->height - $spike) * (($r + 0.5) / $rails) - $shutter->railHeight * 0.5;
            $boxes[] = [-$half, $half, $y, $y + $shutter->railHeight, $depth * 0.8, 0.0];
        }

        return MeshData::merge(self::boxes($boxes), ...$spikes);
    }

    public static function curtain(float $width, float $slatHeight, float $thickness, int $slats): MeshData
    {
        $half = $width * 0.5;
        $joint = $slatHeight * self::JOINT;
        $boxes = [];
        for ($i = 0; $i < $slats; $i++) {
            $y = $i * $slatHeight;
            if ($i === 0) {
                $boxes[] = [-$half, $half, $y, $y + $slatHeight, $thickness * 0.5, 0.0];
                continue;
            }
            $boxes[] = [-$half, $half, $y, $y + $joint, $thickness * self::JOINT_DEPTH * 0.5, 0.0];
            $boxes[] = [-$half, $half, $y + $joint, $y + $slatHeight, $thickness * self::SLAT_DEPTH * 0.5, self::BULGE];
        }

        return self::boxes($boxes);
    }

    public static function housing(RollerShutter $shutter): MeshData
    {
        $half = $shutter->width * 0.5;
        $outer = $half + $shutter->railWidth;
        $boxes = [[-$outer, $outer, $shutter->height, $shutter->height + $shutter->drumHeight, $shutter->drumDepth * 0.5, 0.0]];
        if ($shutter->railWidth > 0.0) {
            $boxes[] = [-$outer, -$half, 0.0, $shutter->height, $shutter->railDepth * 0.5, 0.0];
            $boxes[] = [$half, $outer, 0.0, $shutter->height, $shutter->railDepth * 0.5, 0.0];
        }

        return self::boxes($boxes);
    }

    private static function mm(float $metres): string
    {
        return (string) (int) round($metres * 1000.0);
    }

    /**
     * Boxes `[x0, x1, y0, y1, halfDepth, bulge]` (centred on z = 0) as one mesh,
     * counter-clockwise seen from outside, UVs in metres. A bulge above 0 leans the normals of
     * the two faces across the passage ({@see BULGE}).
     *
     * @param list<array{float, float, float, float, float, float}> $boxes
     */
    private static function boxes(array $boxes): MeshData
    {
        $vertices = [];
        $normals = [];
        $uvs = [];
        $indices = [];
        foreach ($boxes as [$x0, $x1, $y0, $y1, $z, $bulge]) {
            $length = sqrt(1.0 + $bulge * $bulge);
            // Four corners per face, the face normal, and the two axes its UVs run along.
            $faces = [
                [[[$x1, $y0, -$z], [$x1, $y1, -$z], [$x1, $y1, $z], [$x1, $y0, $z]], [1.0, 0.0, 0.0], 2, 1],
                [[[$x0, $y0, $z], [$x0, $y1, $z], [$x0, $y1, -$z], [$x0, $y0, -$z]], [-1.0, 0.0, 0.0], 2, 1],
                [[[$x0, $y1, -$z], [$x0, $y1, $z], [$x1, $y1, $z], [$x1, $y1, -$z]], [0.0, 1.0, 0.0], 0, 2],
                [[[$x0, $y0, $z], [$x0, $y0, -$z], [$x1, $y0, -$z], [$x1, $y0, $z]], [0.0, -1.0, 0.0], 0, 2],
                [[[$x0, $y0, $z], [$x1, $y0, $z], [$x1, $y1, $z], [$x0, $y1, $z]], [0.0, 0.0, 1.0], 0, 1],
                [[[$x1, $y0, -$z], [$x0, $y0, -$z], [$x0, $y1, -$z], [$x1, $y1, -$z]], [0.0, 0.0, -1.0], 0, 1],
            ];
            foreach ($faces as [$corners, $normal, $u, $v]) {
                $base = intdiv(count($vertices), 3);
                foreach ($corners as $corner) {
                    array_push($vertices, $corner[0], $corner[1], $corner[2]);
                    if ($bulge > 0.0 && $normal[2] !== 0.0) {
                        array_push($normals, 0.0, ($corner[1] === $y0 ? -$bulge : $bulge) / $length, $normal[2] / $length);
                    } else {
                        array_push($normals, ...$normal);
                    }
                    array_push($uvs, $corner[$u], $corner[$v]);
                }
                array_push($indices, $base, $base + 1, $base + 2, $base, $base + 2, $base + 3);
            }
        }

        return new MeshData($vertices, $normals, $uvs, $indices);
    }
}
