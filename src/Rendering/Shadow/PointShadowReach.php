<?php

declare(strict_types=1);

namespace PHPolygon\Rendering\Shadow;

/**
 * Which instances of a packed batch can reach a shadowed point light, so a light's cube
 * is signed by those only: an instance moving elsewhere in the same batch no longer
 * redraws it. Pure PHP, no GPU.
 *
 * An instance is the sphere `translation, mesh radius * largest axis stretch` (the mesh
 * radius measured from its origin), grown by what the shadow vertex stage adds on top of
 * the matrix: the foliage sway. Nothing else moves a vertex of a local shadow map, except
 * the instance motion of velocity-carrying instances, which {@see movesBetweenTicks()}
 * reports so the caller can sign the whole batch instead.
 *
 * The spheres of a batch are derived once per content and kept while it keeps coming.
 */
final class PointShadowReach
{
    /**
     * Largest batch tested instance by instance; a larger one is signed whole. A design
     * value, not a measured break-even.
     */
    public const int MAX_INSTANCES = 4096;

    /** Upper bound of the sway's `lean + oscillation` term times its 0.0009 factor (shadow.vert foliageSway). */
    private const float SWAY_FACTOR = 0.00135;

    /**
     * @var array<string, array{records: string, spheres: list<float>, moves: bool, tokens: array<string, string>, frame: int}>
     *      per batch content: its bytes, x y z r per instance, whether one carries a velocity, tokens per light
     */
    private array $batches = [];

    private int $frame = 0;

    /** Start a frame: content that did not come in the last one is forgotten. */
    public function beginFrame(): void
    {
        foreach ($this->batches as $key => $batch) {
            if ($batch['frame'] < $this->frame) {
                unset($this->batches[$key]);
            }
        }
        $this->frame++;
    }

    /**
     * Take the first $count column-major f32 matrices of $packed. Returns the handle for the
     * other methods, or null when the batch cannot be told apart by instance (empty, too
     * large, fewer bytes than instances, unknown radius).
     */
    public function batch(string $packed, int $count, ?float $meshRadius): ?string
    {
        if ($meshRadius === null || $count <= 0 || $count > self::MAX_INSTANCES || strlen($packed) < $count * 64) {
            return null;
        }
        $records = strlen($packed) === $count * 64 ? $packed : substr($packed, 0, $count * 64);
        $key = hash('xxh128', $records) . ':' . $meshRadius;
        if (isset($this->batches[$key])) {
            $this->batches[$key]['frame'] = $this->frame;

            return $key;
        }
        $floats = unpack('f*', $records);
        if ($floats === false) {
            return null;
        }
        /** @var list<float> $m */
        $m = array_values($floats);
        $spheres = [];
        $moves = false;
        for ($i = 0, $o = 0; $i < $count; $i++, $o += 16) {
            array_push($spheres, $m[$o + 12], $m[$o + 13], $m[$o + 14], $meshRadius * self::stretch($m, $o));
            // InstanceParams::withExtra() carries the packed velocity as -m[15] (>= 1).
            $moves = $moves || $m[$o + 15] <= -1.0;
        }
        $this->batches[$key] = ['records' => $records, 'spheres' => $spheres, 'moves' => $moves, 'tokens' => [], 'frame' => $this->frame];

        return $key;
    }

    /** Whether an instance of the batch is moved on by the shader between simulation ticks. */
    public function movesBetweenTicks(string $key): bool
    {
        return $this->batches[$key]['moves'] ?? true;
    }

    /**
     * Signature of the instances of the batch that reach the sphere; '' when none does.
     *
     * @param float $sway wind intensity times foliage motion when the batch sways in the shadow, else 0
     */
    public function token(string $key, float $x, float $y, float $z, float $radius, float $sway = 0.0): string
    {
        if (!isset($this->batches[$key])) {
            return '';
        }
        $light = "$x,$y,$z,$radius,$sway";
        $cached = $this->batches[$key]['tokens'][$light] ?? null;
        if ($cached !== null) {
            return $cached;
        }
        $spheres = $this->batches[$key]['spheres'];
        $records = $this->batches[$key]['records'];
        $in = '';
        $n = intdiv(count($spheres), 4);
        for ($i = 0, $o = 0; $i < $n; $i++, $o += 4) {
            if (self::reaches($spheres[$o], $spheres[$o + 1], $spheres[$o + 2], $spheres[$o + 3], $x, $y, $z, $radius, $sway)) {
                $in .= substr($records, $i * 64, 64);
            }
        }
        $token = $in === '' ? '' : intdiv(strlen($in), 64) . ':' . hash('xxh128', $in);
        // A light that moves every frame must not grow the table without end.
        if (count($this->batches[$key]['tokens']) >= 32) {
            $this->batches[$key]['tokens'] = [];
        }

        return $this->batches[$key]['tokens'][$light] = $token;
    }

    /**
     * Whether a caster sphere (grown by its sway) touches a light's sphere. A NaN keeps the caster.
     *
     * @param float $r    caster radius around ($cx, $cy, $cz)
     * @param float $sway wind intensity times foliage motion, 0 for a caster that does not sway
     */
    public static function reaches(float $cx, float $cy, float $cz, float $r, float $x, float $y, float $z, float $radius, float $sway = 0.0): bool
    {
        $dx = $cx - $x;
        $dy = $cy - $y;
        $dz = $cz - $z;
        $reach = $radius + ($r + self::SWAY_FACTOR * $r * $r * abs($sway)) * 1.02;

        return !($dx * $dx + $dy * $dy + $dz * $dz > $reach * $reach);
    }

    /**
     * Upper bound of how far the 3x3 part of the matrix at $m[$o ..] stretches a vector: the
     * longest column for orthogonal columns (rotation times scale), the Frobenius norm for
     * sheared ones.
     *
     * @param list<float> $m
     */
    private static function stretch(array $m, int $o): float
    {
        $a = $m[$o] * $m[$o] + $m[$o + 1] * $m[$o + 1] + $m[$o + 2] * $m[$o + 2];
        $b = $m[$o + 4] * $m[$o + 4] + $m[$o + 5] * $m[$o + 5] + $m[$o + 6] * $m[$o + 6];
        $c = $m[$o + 8] * $m[$o + 8] + $m[$o + 9] * $m[$o + 9] + $m[$o + 10] * $m[$o + 10];
        $ab = $m[$o] * $m[$o + 4] + $m[$o + 1] * $m[$o + 5] + $m[$o + 2] * $m[$o + 6];
        $ac = $m[$o] * $m[$o + 8] + $m[$o + 1] * $m[$o + 9] + $m[$o + 2] * $m[$o + 10];
        $bc = $m[$o + 4] * $m[$o + 8] + $m[$o + 5] * $m[$o + 9] + $m[$o + 6] * $m[$o + 10];
        if ($ab * $ab > 1.0e-6 * $a * $b || $ac * $ac > 1.0e-6 * $a * $c || $bc * $bc > 1.0e-6 * $b * $c) {
            return sqrt($a + $b + $c);
        }

        return sqrt(max($a, $b, $c));
    }
}
