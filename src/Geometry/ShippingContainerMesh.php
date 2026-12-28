<?php

declare(strict_types=1);

namespace PHPolygon\Geometry;

use InvalidArgumentException;

/**
 * Closed freight container with ISO-like proportions, seen from outside: corrugated side walls and front end,
 * two door leaves with locking bars at the +X end, a frame of posts and rails and eight corner castings.
 *
 * Frame: length along X (doors at +X), width along Z, the origin in the middle of the footprint and y = 0 at the
 * underside, so containers stack by adding their height. The outer bounds are exactly length x height x width.
 *
 * Meant to be generated once per size and drawn many times (instancing): about 770 triangles for the 20 ft
 * default, about 1100 for 40 ft. {@see parts()} returns the pieces separately for games that want their own
 * material on the frame or the bars; {@see generate()} merges them. There is no interior. UVs are planar in
 * metres (times $uvScale), tangents are computed. Pure and deterministic, safe in a worker thread.
 */
final class ShippingContainerMesh
{
    public const LENGTH_20FT = 6.058;
    public const LENGTH_40FT = 12.192;
    public const WIDTH = 2.438;
    public const HEIGHT_STANDARD = 2.591;
    public const HEIGHT_HIGH_CUBE = 2.896;

    public const CASTING_LENGTH = 0.178;
    public const CASTING_HEIGHT = 0.118;
    public const CASTING_WIDTH = 0.162;

    private const BOTTOM_RAIL = 0.16;
    private const TOP_RAIL = 0.11;
    /** How far the castings stand proud of the top rails. */
    private const CASTING_PROUD = 0.006;
    private const RAIL_DEPTH = 0.1;
    /** Outer flat of the corrugation behind the frame's face. */
    private const PANEL_INSET = 0.01;
    private const DOOR_RECESS = 0.06;

    /**
     * @param float $corrugationPitch length of one corrugation; 0 makes flat walls (a distance LOD)
     * @param float $corrugationDepth how far the inner flat lies behind the outer one
     */
    public static function generate(
        float $length = self::LENGTH_20FT,
        float $height = self::HEIGHT_STANDARD,
        float $width = self::WIDTH,
        float $corrugationPitch = 0.278,
        float $corrugationDepth = 0.036,
        float $uvScale = 1.0,
    ): MeshData {
        return MeshData::merge(...array_values(
            self::parts($length, $height, $width, $corrugationPitch, $corrugationDepth, $uvScale),
        ));
    }

    /** @return array{walls: MeshData, doors: MeshData, frame: MeshData, castings: MeshData, hardware: MeshData} */
    public static function parts(
        float $length = self::LENGTH_20FT,
        float $height = self::HEIGHT_STANDARD,
        float $width = self::WIDTH,
        float $corrugationPitch = 0.278,
        float $corrugationDepth = 0.036,
        float $uvScale = 1.0,
    ): array {
        if ($length < 1.0 || $height < 1.0 || $width < 1.0) {
            throw new InvalidArgumentException('A container needs at least 1 m in every dimension.');
        }
        if ($corrugationPitch < 0.0 || ($corrugationPitch > 0.0 && $corrugationPitch < 0.05)) {
            throw new InvalidArgumentException('Corrugation pitch must be 0 (flat) or at least 0.05 m.');
        }
        if ($corrugationDepth < 0.0 || $corrugationDepth > self::RAIL_DEPTH - self::PANEL_INSET) {
            throw new InvalidArgumentException('Corrugation depth must lie between 0 and 0.09 m.');
        }

        $hl = $length / 2.0;
        $hw = $width / 2.0;

        return [
            'walls' => self::walls($hl, $hw, $height, $corrugationPitch, $corrugationDepth, $uvScale),
            'doors' => self::doors($hl, $hw, $height, $uvScale),
            'frame' => self::frame($hl, $hw, $height, $uvScale),
            'castings' => self::castings($hl, $hw, $height, $uvScale),
            'hardware' => self::hardware($hl, $hw, $height, $uvScale),
        ];
    }

    private static function walls(float $hl, float $hw, float $height, float $pitch, float $depth, float $uvScale): MeshData
    {
        $acc = new MeshAccumulator($uvScale);
        $y0 = self::BOTTOM_RAIL;
        $y1 = $height - self::CASTING_PROUD - self::TOP_RAIL;

        // Sides, between the corner posts.
        $x = $hl - self::CASTING_LENGTH;
        foreach ([1.0, -1.0] as $side) {
            $profile = self::profile(-$x, $x, $pitch, $depth);
            for ($i = 1, $n = count($profile); $i < $n; $i++) {
                [$a, $da] = $profile[$i - 1];
                [$b, $db] = $profile[$i];
                $za = $side * ($hw - self::PANEL_INSET - $da);
                $zb = $side * ($hw - self::PANEL_INSET - $db);
                $acc->quad([$a, $y0, $za], [$b, $y0, $zb], [$b, $y1, $zb], [$a, $y1, $za], [0.0, 0.0, $side]);
            }
        }

        // Front end (-X).
        $z = $hw - self::CASTING_WIDTH;
        $profile = self::profile(-$z, $z, $pitch, $depth);
        for ($i = 1, $n = count($profile); $i < $n; $i++) {
            [$a, $da] = $profile[$i - 1];
            [$b, $db] = $profile[$i];
            $xa = -($hl - self::PANEL_INSET - $da);
            $xb = -($hl - self::PANEL_INSET - $db);
            $acc->quad([$xa, $y0, $a], [$xb, $y0, $b], [$xb, $y1, $b], [$xa, $y1, $a], [-1.0, 0.0, 0.0]);
        }

        // Roof and floor, inside the rails.
        $rx = $hl - self::RAIL_DEPTH;
        $rz = $hw - self::RAIL_DEPTH;
        foreach ([[$height - 2.0 * self::CASTING_PROUD, 1.0], [0.03, -1.0]] as [$y, $up]) {
            $acc->quad([-$rx, $y, -$rz], [$rx, $y, -$rz], [$rx, $y, $rz], [-$rx, $y, $rz], [0.0, $up, 0.0]);
        }

        return $acc->build()->withComputedTangents();
    }

    /**
     * Trapezoid corrugation between two positions as [position, depth behind the outer flat] points. A whole
     * number of pitches is fitted into the span; it starts and ends on the outer flat.
     *
     * @return list<array{float, float}>
     */
    private static function profile(float $from, float $to, float $pitch, float $depth): array
    {
        if ($pitch <= 0.0) {
            return [[$from, 0.0], [$to, 0.0]];
        }
        $count = max(1, (int) round(($to - $from) / $pitch));
        $step = ($to - $from) / $count;
        $points = [[$from, 0.0]];
        for ($k = 0; $k < $count; $k++) {
            foreach ([[0.3, 0.0], [0.45, $depth], [0.75, $depth], [0.9, 0.0]] as [$t, $d]) {
                $points[] = [$from + ($k + $t) * $step, $d];
            }
        }
        $points[] = [$to, 0.0];

        return $points;
    }

    private static function doors(float $hl, float $hw, float $height, float $uvScale): MeshData
    {
        $acc = new MeshAccumulator($uvScale);
        $x = $hl - self::DOOR_RECESS;
        $z = $hw - self::CASTING_WIDTH;
        $y0 = self::BOTTOM_RAIL;
        $y1 = $height - self::CASTING_PROUD - self::TOP_RAIL;

        // Backing sheet that shows as the seams, with the two leaves standing proud of it.
        $acc->quad([$x, $y0, -$z], [$x, $y0, $z], [$x, $y1, $z], [$x, $y1, -$z], [1.0, 0.0, 0.0]);
        foreach ([[-$z + 0.02, -0.006], [0.006, $z - 0.02]] as [$z0, $z1]) {
            self::box($acc, $x, $x + 0.012, $y0 + 0.02, $y1 - 0.02, $z0, $z1, MetricMesh::FACE_NEG_X);
        }

        return $acc->build()->withComputedTangents();
    }

    private static function frame(float $hl, float $hw, float $height, float $uvScale): MeshData
    {
        $acc = new MeshAccumulator($uvScale);
        $rails = [
            [0.0, self::BOTTOM_RAIL],
            [$height - self::CASTING_PROUD - self::TOP_RAIL, $height - self::CASTING_PROUD],
        ];
        $x = $hl - self::CASTING_LENGTH;
        $z = $hw - self::CASTING_WIDTH;
        foreach ($rails as [$y0, $y1]) {
            foreach ([[$hw - self::RAIL_DEPTH, $hw], [-$hw, -$hw + self::RAIL_DEPTH]] as [$z0, $z1]) {
                self::box($acc, -$x, $x, $y0, $y1, $z0, $z1, MetricMesh::FACE_POS_X | MetricMesh::FACE_NEG_X);
            }
            foreach ([[$hl - self::RAIL_DEPTH, $hl], [-$hl, -$hl + self::RAIL_DEPTH]] as [$x0, $x1]) {
                self::box($acc, $x0, $x1, $y0, $y1, -$z, $z, MetricMesh::FACE_POS_Z | MetricMesh::FACE_NEG_Z);
            }
        }
        // Corner posts, the continuation of the castings.
        foreach ([[$x, $hl], [-$hl, -$x]] as [$x0, $x1]) {
            foreach ([[$z, $hw], [-$hw, -$z]] as [$z0, $z1]) {
                self::box(
                    $acc,
                    $x0,
                    $x1,
                    self::CASTING_HEIGHT,
                    $height - self::CASTING_HEIGHT,
                    $z0,
                    $z1,
                    MetricMesh::FACE_POS_Y | MetricMesh::FACE_NEG_Y,
                );
            }
        }

        return $acc->build()->withComputedTangents();
    }

    private static function castings(float $hl, float $hw, float $height, float $uvScale): MeshData
    {
        $acc = new MeshAccumulator($uvScale);
        $x = $hl - self::CASTING_LENGTH;
        $z = $hw - self::CASTING_WIDTH;
        foreach ([[$x, $hl], [-$hl, -$x]] as [$x0, $x1]) {
            foreach ([[0.0, self::CASTING_HEIGHT], [$height - self::CASTING_HEIGHT, $height]] as [$y0, $y1]) {
                foreach ([[$z, $hw], [-$hw, -$z]] as [$z0, $z1]) {
                    self::box($acc, $x0, $x1, $y0, $y1, $z0, $z1);
                }
            }
        }

        return $acc->build()->withComputedTangents();
    }

    /** Locking bars with their keepers and handles on the door leaves. */
    private static function hardware(float $hl, float $hw, float $height, float $uvScale): MeshData
    {
        $acc = new MeshAccumulator($uvScale);
        $leaf = $hw - self::CASTING_WIDTH;
        $face = $hl - self::DOOR_RECESS + 0.012;
        $low = self::BOTTOM_RAIL + 0.1;
        $high = $height - self::CASTING_PROUD - self::TOP_RAIL - 0.1;
        $handleY = $height * 0.45;
        $hidden = MetricMesh::FACE_NEG_X;

        foreach ([-0.72, -0.28, 0.28, 0.72] as $at) {
            $z = $at * $leaf;
            // The bar runs into the rails, its ends are never seen.
            self::box($acc, $face, $face + 0.032, 0.06, $height - 0.06, $z - 0.017, $z + 0.017, $hidden | MetricMesh::FACE_POS_Y | MetricMesh::FACE_NEG_Y);
            foreach ([$low, $high] as $y) {
                self::box($acc, $face, $face + 0.04, $y - 0.025, $y + 0.025, $z - 0.045, $z + 0.045, $hidden);
            }
            // Handles point from the bar towards the middle of its leaf.
            $end = $z + (abs($at) > 0.5 ? ($at > 0.0 ? -0.3 : 0.3) : ($at > 0.0 ? 0.3 : -0.3));
            self::box($acc, $face + 0.028, $face + 0.044, $handleY - 0.015, $handleY + 0.015, min($z, $end), max($z, $end), $hidden);
        }

        return $acc->build()->withComputedTangents();
    }

    /** Axis-aligned box without the faces named in `$skip` ({@see MetricMesh} FACE_* bits). */
    private static function box(MeshAccumulator $acc, float $x0, float $x1, float $y0, float $y1, float $z0, float $z1, int $skip = 0): void
    {
        $faces = [
            MetricMesh::FACE_POS_X => [[[$x1, $y0, $z0], [$x1, $y1, $z0], [$x1, $y1, $z1], [$x1, $y0, $z1]], [1.0, 0.0, 0.0]],
            MetricMesh::FACE_NEG_X => [[[$x0, $y0, $z0], [$x0, $y1, $z0], [$x0, $y1, $z1], [$x0, $y0, $z1]], [-1.0, 0.0, 0.0]],
            MetricMesh::FACE_POS_Y => [[[$x0, $y1, $z0], [$x1, $y1, $z0], [$x1, $y1, $z1], [$x0, $y1, $z1]], [0.0, 1.0, 0.0]],
            MetricMesh::FACE_NEG_Y => [[[$x0, $y0, $z0], [$x1, $y0, $z0], [$x1, $y0, $z1], [$x0, $y0, $z1]], [0.0, -1.0, 0.0]],
            MetricMesh::FACE_POS_Z => [[[$x0, $y0, $z1], [$x1, $y0, $z1], [$x1, $y1, $z1], [$x0, $y1, $z1]], [0.0, 0.0, 1.0]],
            MetricMesh::FACE_NEG_Z => [[[$x0, $y0, $z0], [$x1, $y0, $z0], [$x1, $y1, $z0], [$x0, $y1, $z0]], [0.0, 0.0, -1.0]],
        ];
        foreach ($faces as $bit => [$corners, $normal]) {
            if (($skip & $bit) === 0) {
                $acc->quad($corners[0], $corners[1], $corners[2], $corners[3], $normal);
            }
        }
    }
}
