<?php

declare(strict_types=1);

namespace PHPolygon\Rendering;

use PHPolygon\Rendering\Command\AddPointLight;
use PHPolygon\Rendering\Command\DrawMesh;
use PHPolygon\Rendering\Command\DrawMeshInstanced;

/**
 * Cheap light contribution of emissive meshes (neon tubes, signs, lit panels): a point light at the centre of
 * each emissive draw, in the emission's colour, sized by the draw's bounding sphere. It is an approximation of an
 * area light (the light of a tube is that of a point at its middle, a little too concentrated close by), enough to
 * make a neon sign light the wet street and the wall beside it without the game placing a light per sign. Pure: it
 * returns commands; the caller adds them to the frame (and, with SetLightFalloff physical, the intensity is the
 * radiance at 1 m, so $gain is in those units).
 *
 * Instanced batches ({@see DrawMeshInstanced}: lit windows, signs, lamps in a kit batch) light too: up to
 * `$maxPerBatch` instances of an emissive batch, evenly spread through it, each a light like a single draw
 * (the sphere is the mesh's local sphere moved and scaled by the instance matrix). A batch of many thousand
 * instances therefore costs `$maxPerBatch` unpacked matrices, not thousands, and a packed batch with a
 * `staticKey` (what {@see CellInstanceBuffers} emits) remembers its lights while the sampled matrices,
 * count and material stay the same ({@see clearCache()}); the memo holds the lights, never the batch's bytes.
 */
final class EmissiveLights
{
    private function __construct() {}

    /** Largest number of remembered batches. */
    private const int MEMO_MAX = 256;

    /** @var array<string, array{0: string, 1: list<array{0: float, 1: AddPointLight}>}> staticKey => [sampled bytes + look, lights] */
    private static array $memo = [];

    /** Forget every remembered batch (a scene change, or a test). */
    public static function clearCache(): void
    {
        self::$memo = [];
    }

    /**
     * @param iterable<object> $commands the frame's draw commands (DrawMesh are read, others ignored)
     * @param float $gain         scales the light: intensity = emission luminance x gain x sqrt(sphere area)
     * @param float $reach        light radius = bounding radius x $reach, at least $minRadius
     * @param float $threshold    emission luminance below which a draw does not light anything
     * @param int   $max          at most this many lights, the strongest first (the Light Grid handles many, but not unboundedly)
     * @param int   $maxPerBatch  at most this many instances of one instanced batch light; 0 (default) ignores instanced batches, as before
     * @return list<AddPointLight>
     */
    public static function fromDraws(iterable $commands, float $gain = 1.0, float $reach = 6.0, float $threshold = 0.5, float $minRadius = 3.0, int $max = 64, int $maxPerBatch = 0): array
    {
        $candidates = [];
        foreach ($commands as $cmd) {
            if ($cmd instanceof DrawMeshInstanced) {
                if ($maxPerBatch > 0 && !$cmd->hasStorageBuffer()) {
                    array_push($candidates, ...self::instancedCandidates($cmd, $gain, $reach, $threshold, $minRadius, $maxPerBatch));
                }
                continue;
            }
            if (!$cmd instanceof DrawMesh) {
                continue;
            }
            $material = MaterialRegistry::get($cmd->materialId);
            if ($material === null) {
                continue;
            }
            $e = $material->emission;
            $luma = 0.2126 * $e->r + 0.7152 * $e->g + 0.0722 * $e->b;
            if ($luma < $threshold) {
                continue;
            }
            $sphere = MeshBounds::worldSphere($cmd->meshId, $cmd->modelMatrix);
            if ($sphere === null) {
                continue;
            }
            $size = max(0.05, $sphere['radius']);
            $strength = $luma * $gain * sqrt($size);
            $peak = max($e->r, $e->g, $e->b, 1e-6);
            $candidates[] = [$strength, new AddPointLight(
                new \PHPolygon\Math\Vec3($sphere['cx'], $sphere['cy'], $sphere['cz']),
                new Color($e->r / $peak, $e->g / $peak, $e->b / $peak),
                $strength,
                max($minRadius, $size * $reach),
            )];
        }
        usort($candidates, static fn (array $a, array $b): int => $b[0] <=> $a[0]);

        return array_map(static fn (array $c): AddPointLight => $c[1], array_slice($candidates, 0, max(0, $max)));
    }

    /**
     * The lights of one instanced batch, remembered while it is unchanged.
     *
     * @return list<array{0: float, 1: AddPointLight}>
     */
    private static function instancedCandidates(DrawMeshInstanced $cmd, float $gain, float $reach, float $threshold, float $minRadius, int $maxPerBatch): array
    {
        $material = MaterialRegistry::get($cmd->materialId);
        if ($material === null) {
            return [];
        }
        $e = $material->emission;
        $luma = 0.2126 * $e->r + 0.7152 * $e->g + 0.0722 * $e->b;
        $count = $cmd->effectiveInstanceCount();
        if ($luma < $threshold || $count <= 0) {
            return [];
        }
        $local = MeshBounds::localSphere($cmd->meshId);
        if ($local === null) {
            return [];
        }

        $step = max(1, intdiv($count + $maxPerBatch - 1, $maxPerBatch));

        // Same sampled matrices, count, material and look as last time: the same lights. The fingerprint
        // is exactly what the lights are made from (at most $maxPerBatch matrices), so it is cheap however
        // big the batch is, and it keeps no reference to the batch's bytes.
        $memoKey = $cmd->packedMatrices !== '' ? $cmd->staticKey : null;
        $fingerprint = '';
        if ($memoKey !== null) {
            for ($i = 0; $i < $count; $i += $step) {
                $fingerprint .= substr($cmd->packedMatrices, $i * 64, 64);
            }
            $fingerprint .= '|' . $count . '|' . $cmd->materialId . '|' . $gain . '|' . $reach . '|' . $minRadius . '|' . $maxPerBatch . '|' . $luma . '|' . $local['radius'];
            $hit = self::$memo[$memoKey] ?? null;
            if ($hit !== null && $hit[0] === $fingerprint) {
                return $hit[1];
            }
        }

        $peak = max($e->r, $e->g, $e->b, 1e-6);
        $color = new Color($e->r / $peak, $e->g / $peak, $e->b / $peak);
        $out = [];
        for ($i = 0; $i < $count; $i += $step) {
            $m = self::instanceMatrix($cmd, $i);
            if ($m === null) {
                break;
            }
            $cx = $local['cx'];
            $cy = $local['cy'];
            $cz = $local['cz'];
            $scale = max(
                sqrt($m[0] * $m[0] + $m[1] * $m[1] + $m[2] * $m[2]),
                sqrt($m[4] * $m[4] + $m[5] * $m[5] + $m[6] * $m[6]),
                sqrt($m[8] * $m[8] + $m[9] * $m[9] + $m[10] * $m[10]),
            );
            $size = max(0.05, $local['radius'] * $scale);
            $strength = $luma * $gain * sqrt($size);
            $out[] = [$strength, new AddPointLight(
                new \PHPolygon\Math\Vec3(
                    $m[0] * $cx + $m[4] * $cy + $m[8] * $cz + $m[12],
                    $m[1] * $cx + $m[5] * $cy + $m[9] * $cz + $m[13],
                    $m[2] * $cx + $m[6] * $cy + $m[10] * $cz + $m[14],
                ),
                $color,
                $strength,
                max($minRadius, $size * $reach),
            )];
        }
        if ($memoKey !== null) {
            if (count(self::$memo) >= self::MEMO_MAX) {
                self::$memo = [];
            }
            self::$memo[$memoKey] = [$fingerprint, $out];
        }

        return $out;
    }

    /**
     * Instance $i as 16 column-major floats, from whichever storage the batch uses.
     *
     * @return list<float>|null
     */
    private static function instanceMatrix(DrawMeshInstanced $cmd, int $i): ?array
    {
        if ($cmd->packedMatrices !== '') {
            $m = strlen($cmd->packedMatrices) >= ($i + 1) * 64 ? unpack('g16', $cmd->packedMatrices, $i * 64) : false;
            if ($m === false) {
                return null;
            }
            $out = [];
            foreach ($m as $f) {
                if (is_float($f)) {
                    $out[] = $f;
                }
            }

            return count($out) === 16 ? $out : null;
        }
        if ($cmd->flatMatrices !== []) {
            $m = array_values(array_slice($cmd->flatMatrices, $i * 16, 16));

            return count($m) === 16 ? $m : null;
        }

        return isset($cmd->matrices[$i]) ? array_values($cmd->matrices[$i]->toArray()) : null;
    }
}
