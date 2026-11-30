<?php

declare(strict_types=1);

namespace PHPolygon\Physics;

use PHPolygon\Math\Vec3;

/**
 * Questions a character controller asks the static world below and around it: what is the highest surface under this point,
 * is a body standing inside a solid, where is the nearest free standing spot. It reads the same sources the physics tick
 * collides with (the ECS boxes, rotated boxes and mesh BVHs of that tick, an optional {@see CellColliderGrid} of streamed
 * cells, an optional heightmap callback) and holds no state of its own: build one per tick.
 *
 * It exists for the two cases a streamed world adds to character physics:
 *  - the VOID GUARD: a cell has not arrived yet, so there is no support below at all, and the controller must hold the
 *    character instead of letting it fall out of the world ({@see highest()} null = nothing below);
 *  - the PUSH-OUT after a teleport: the character was placed inside a collider that streamed in around it
 *    ({@see pushOut()}).
 *
 * Positions are FEET points; the `$radius` footprint is a square (the controller's AABB), like the boxes it tests.
 */
final class GroundQuery
{
    /** Tolerance when comparing surface heights with the feet (m). */
    private const float EPS = 0.01;

    /** Slack taken off the radius when sampling the footprint, so touching a wall does not count as standing on it (m). */
    private const float FOOTPRINT_SKIN = 0.02;

    /** Directions tried per ring of the push-out search. */
    private const int PUSH_DIRECTIONS = 16;

    /** Spacing of the push-out rings (m). */
    private const float PUSH_RING = 0.5;

    /** How far {@see pushOut()} searches by default (m). */
    public const float PUSH_MAX_RADIUS = 24.0;

    /**
     * @param list<array{entityId: int, min: Vec3, max: Vec3}> $boxes         unrotated solid boxes of the ECS
     * @param list<array{entityId: int, bvh: BVH}>              $meshes        solid meshes of the ECS
     * @param list<array{entityId: int, box: OrientedBox}>      $rotatedBoxes  solid rotated boxes of the ECS
     * @param (\Closure(float, float): ?float)|null             $heightAt      terrain height at (x, z) or null where there is none (heightmaps)
     */
    public function __construct(
        private readonly ?CellColliderGrid $grid = null,
        private readonly array $boxes = [],
        private readonly array $meshes = [],
        private readonly array $rotatedBoxes = [],
        private readonly ?\Closure $heightAt = null,
    ) {}

    /**
     * Highest walkable surface under (x, z) at or below `$fromY`, no deeper than `$depth` below it; null when there is none (the
     * void). Box tops under the footprint, near-horizontal mesh triangles at the point, rotated box tops, grid triangles,
     * heightmap terrain.
     */
    public function highest(float $x, float $z, float $radius, float $fromY, float $depth = 600.0): ?float
    {
        $r = max(0.0, $radius - self::FOOTPRINT_SKIN);
        $limit = $fromY + self::EPS;
        $low = $fromY - $depth;
        $best = null;

        foreach ($this->boxes as $b) {
            $top = $b['max']->y;
            if ($top > $limit || $top < $low || ($best !== null && $top <= $best)) {
                continue;
            }
            if ($x + $r <= $b['min']->x || $x - $r >= $b['max']->x || $z + $r <= $b['min']->z || $z - $r >= $b['max']->z) {
                continue;
            }
            $best = $top;
        }
        foreach ($this->rotatedBoxes as $rb) {
            $box = $rb['box'];
            if ($x < $box->min->x || $x > $box->max->x || $z < $box->min->z || $z > $box->max->z) {
                continue;
            }
            $y = $box->surfaceAt($x, $z);
            if ($y !== null && $y <= $limit && $y >= $low && ($best === null || $y > $best)) {
                $best = $y;
            }
        }
        if ($this->meshes !== []) {
            $qmin = new Vec3($x - 0.01, $low, $z - 0.01);
            $qmax = new Vec3($x + 0.01, $limit, $z + 0.01);
            foreach ($this->meshes as $mc) {
                foreach ($mc['bvh']->query($qmin, $qmax) as $tri) {
                    if (abs($tri->normal->y) < 0.5) {
                        continue;
                    }
                    $y = self::planeHeightAt($tri, $x, $z);
                    if ($y !== null && $y <= $limit && $y >= $low && ($best === null || $y > $best)) {
                        $best = $y;
                    }
                }
            }
        }
        if ($this->grid !== null) {
            foreach ($this->grid->queryBoxes($x - $r, $low, $z - $r, $x + $r, $limit, $z + $r) as $b) {
                if ($b[5] <= $limit && ($best === null || $b[5] > $best)) {
                    $best = $b[5];
                }
            }
            $t = $this->grid->triangleHeight($x, $z, $limit);
            if ($t !== null && $t >= $low && ($best === null || $t > $best)) {
                $best = $t;
            }
        }
        if ($this->heightAt !== null) {
            $h = ($this->heightAt)($x, $z);
            if ($h !== null && $h <= $limit && $h >= $low && ($best === null || $h > $best)) {
                $best = $h;
            }
        }

        return $best;
    }

    /**
     * Whether a body of `$radius` x `$height` standing with its feet at (x, feetY, z) intersects a solid box. A box whose top is
     * within `$stepHeight` of the feet does not count: the body could step onto it.
     */
    public function overlapsSolid(float $x, float $feetY, float $z, float $radius, float $height, float $stepHeight): bool
    {
        $lo = $feetY + $stepHeight + self::EPS;
        $hi = $feetY + $height - self::EPS;
        if ($hi <= $lo) {
            return false;
        }
        foreach ($this->boxes as $b) {
            if ($b['max']->y > $lo
                && $b['min']->y < $hi
                && $x + $radius > $b['min']->x && $x - $radius < $b['max']->x
                && $z + $radius > $b['min']->z && $z - $radius < $b['max']->z
            ) {
                return true;
            }
        }
        if ($this->grid !== null) {
            foreach ($this->grid->queryBoxes($x - $radius, $lo, $z - $radius, $x + $radius, $hi, $z + $radius) as $b) {
                if ($b[5] > $lo) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Nearest free standing spot for a body that stands inside a solid: rings of growing radius (every 0.5 m, 16 directions),
     * the support at a candidate being the highest surface at or below the current feet plus the step height, free when the
     * body does not overlap a solid there. Null when the body is already free or nothing free lies within `$maxRadius`.
     *
     * @return array{0: float, 1: float, 2: float}|null x, feet y, z
     */
    public function pushOut(float $x, float $feetY, float $z, float $radius, float $height, float $stepHeight, float $maxRadius = self::PUSH_MAX_RADIUS): ?array
    {
        if (!$this->overlapsSolid($x, $feetY, $z, $radius, $height, $stepHeight)) {
            return null;
        }
        for ($ring = 1; $ring * self::PUSH_RING <= $maxRadius; $ring++) {
            $rad = $ring * self::PUSH_RING;
            for ($k = 0; $k < self::PUSH_DIRECTIONS; $k++) {
                $a = $k * M_PI * 2.0 / self::PUSH_DIRECTIONS;
                $cx = $x + cos($a) * $rad;
                $cz = $z + sin($a) * $rad;
                $g = $this->highest($cx, $cz, $radius, $feetY + $stepHeight);
                if ($g === null || $this->overlapsSolid($cx, $g, $cz, $radius, $height, $stepHeight)) {
                    continue;
                }

                return [$cx, $g, $cz];
            }
        }

        return null;
    }

    private static function planeHeightAt(Triangle $t, float $x, float $z): ?float
    {
        $a = $t->v0;
        $b = $t->v1;
        $c = $t->v2;
        $den = ($b->z - $c->z) * ($a->x - $c->x) + ($c->x - $b->x) * ($a->z - $c->z);
        if (abs($den) < 1e-12) {
            return null;
        }
        $w1 = (($b->z - $c->z) * ($x - $c->x) + ($c->x - $b->x) * ($z - $c->z)) / $den;
        $w2 = (($c->z - $a->z) * ($x - $c->x) + ($a->x - $c->x) * ($z - $c->z)) / $den;
        $w3 = 1.0 - $w1 - $w2;
        $eps = 1e-6;
        if ($w1 < -$eps || $w2 < -$eps || $w3 < -$eps) {
            return null;
        }

        return $w1 * $a->y + $w2 * $b->y + $w3 * $c->y;
    }
}
