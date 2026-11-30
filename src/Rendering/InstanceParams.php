<?php

declare(strict_types=1);

namespace PHPolygon\Rendering;

use PHPolygon\Math\Mat4;

/**
 * Three free floats per instance of an instanced draw, in the unused m[0..2].w of its
 * matrix: no new vertex layout, no second buffer, and a batch that changes stays one
 * draw. Read as `v_instance_params` by snippets after
 * {@see ProcModeShaderRegistry::enableInstanceParams()}. A matrix carrying them is
 * only good for an instanced draw: a single draw takes {@see Command\DrawMesh::$params}.
 *
 * ## The 4th float
 *
 * A fourth float rides in `m[15]` (the matrix's w) as `-value`: {@see withExtra()} / {@see writeExtra()}, read
 * as `v_instance_extra` (a flat float, 0 without) by the fragment stage and, for velocity, by the vertex stages.
 * A plain matrix has w = 1, so `m[15] < 0.5` is the marker and a layout without it is untouched; a per-instance
 * albedo slot (bindless, `m[15] > 1.5`) and the extra exclude one another. The vertex stages put w back to 1,
 * so the matrix stays affine. `$value` must be >= 0 and, to survive a float32, below 2^24 when it is an
 * integer (a palette or tint index; an RGBA6 packing like the particles' fits).
 *
 * ## Velocity for extrapolation
 *
 * A simulation that ticks slower than the display (a crowd at 20 Hz) can let the shader finish the motion:
 * {@see packVelocity()} puts a planar velocity into the 4th float (12 bits per axis over +-`$range` m/s: 4 mm/s
 * steps at 8 m/s), {@see VioRenderer3D::setInstanceMotion()} says how many seconds have passed since the tick,
 * and the mesh, G-buffer and shadow vertex stages move each such instance by `velocity * seconds` in x and z,
 * so the main, G-buffer and shadow passes agree. It shares the 4th float with a tint index: a frame that
 * extrapolates uses it for velocity on every instanced draw of a program (the stages test `>= 1`, index 0 stays
 * still), so give such batches their own material or switch the extrapolation off ({@see VioRenderer3D::setInstanceMotion()} 0).
 * Needs {@see ProcModeShaderRegistry::enableInstanceParams()}, like the three params. The sum is the same as
 * adding `velocity * dt` to the matrix on the CPU ({@see extrapolated()} is that mirror, for tests and non-vio backends).
 */
final class InstanceParams
{
    private function __construct() {}

    public static function matrix(Mat4 $matrix, float $a, float $b = 0.0, float $c = 0.0): Mat4
    {
        $values = $matrix->toArray();
        $values[3] = $a;
        $values[7] = $b;
        $values[11] = $c;

        return new Mat4($values);
    }

    /** The matrix with its 4th float set ({@see withExtra()}'s counterpart for the flat and packed forms: {@see writeExtra()}). */
    public static function withExtra(Mat4 $matrix, float $value): Mat4
    {
        if ($value < 0.0) {
            throw new \InvalidArgumentException('InstanceParams: the 4th float must be >= 0.');
        }
        $values = $matrix->toArray();
        $values[15] = -$value;

        return new Mat4($values);
    }

    /**
     * Set the 4th float of instance $instance in a flat matrix buffer.
     *
     * @param array<int, float> $flat
     */
    public static function writeExtra(array &$flat, int $instance, float $value): void
    {
        if ($value < 0.0) {
            throw new \InvalidArgumentException('InstanceParams: the 4th float must be >= 0.');
        }
        $flat[$instance * 16 + 15] = -$value;
    }

    /** Largest value {@see packVelocity()} makes: 4095 * 4096 + 4095 + 1 = 2^24. */
    public const float VELOCITY_MAX_PACKED = 16777216.0;

    /**
     * A planar velocity (x, z in m/s) as the 4th float: 12 bits per axis over `-$range .. +$range`, so
     * the result is an integer in 1 .. 2^24 and exact in a float32 (it is offset by one so no velocity
     * packs to 0, which means "no 4th float"). Values outside the range clamp.
     */
    public static function packVelocity(float $vx, float $vz, float $range = 8.0): float
    {
        $q = static fn (float $v): int => (int) round((max(-$range, min($range, $v)) / $range * 0.5 + 0.5) * 4095.0);

        return (float) ($q($vx) * 4096 + $q($vz) + 1);
    }

    /**
     * What the shaders read back from {@see packVelocity()}.
     *
     * @return array{0: float, 1: float} x, z in m/s
     */
    public static function unpackVelocity(float $packed, float $range = 8.0): array
    {
        $pv = floor($packed + 0.25) - 1.0;
        $qx = floor($pv / 4096.0);
        $qz = $pv - $qx * 4096.0;

        return [($qx / 4095.0 * 2.0 - 1.0) * $range, ($qz / 4095.0 * 2.0 - 1.0) * $range];
    }

    /**
     * CPU mirror of the shaders' extrapolation: the matrix moved by its packed velocity over $seconds.
     * A matrix without a 4th float comes back unchanged.
     */
    public static function extrapolated(Mat4 $matrix, float $seconds, float $range = 8.0): Mat4
    {
        $values = $matrix->toArray();
        if ($values[15] >= 0.5 || $seconds <= 0.0 || -$values[15] < 1.0) {
            return $matrix;
        }
        [$vx, $vz] = self::unpackVelocity(-$values[15], $range);
        $values[12] += $vx * $seconds;
        $values[14] += $vz * $seconds;
        $values[15] = 1.0;

        return new Mat4($values);
    }

    /**
     * Write them into a flat matrix buffer ({@see Command\DrawMeshInstanced::flat()}).
     *
     * @param array<int, float> $flat
     */
    public static function write(array &$flat, int $instance, float $a, float $b = 0.0, float $c = 0.0): void
    {
        $offset = $instance * 16;
        $flat[$offset + 3] = $a;
        $flat[$offset + 7] = $b;
        $flat[$offset + 11] = $c;
    }
}
