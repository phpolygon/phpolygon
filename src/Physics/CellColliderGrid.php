<?php

declare(strict_types=1);

namespace PHPolygon\Physics;

use PHPolygon\Math\Vec3;

/**
 * Broadphase for STATIC collider boxes of a world that streams in cells: the
 * boxes of a cell arrive as one packed string, live and die with the cell, and
 * only the cells marked active take part in queries. A player looking at the
 * boxes around them pays for the few cells nearby, not for every box of the
 * world.
 *
 * It knows no world geometry: a "cell" is whatever name the caller gives a
 * batch of boxes, and each cell's own AABB is measured from its boxes. The
 * caller decides which cells are active ({@see setActive()}, usually "the
 * cells within physics range of the player") and gets back what changed.
 * Within a cell a lazily built uniform bucket grid on XZ ({@see $bucketSize})
 * narrows the candidates; a box that spans more than {@see MAX_BUCKETS_PER_BOX}
 * buckets (a ground slab, a long wall) goes on a per-cell list that every
 * query of that cell checks.
 *
 * Boxes are identified by a caller-chosen uint32 id; a query returns ids, the
 * caller maps them back to whatever it keeps per collider. Coordinates are
 * stored as float32.
 *
 * Cost (measured 2026-11-14, `benchmarks/streaming-glue.php colliders`): the
 * index of a cell is built on the first query that reaches it, or by
 * {@see prepare()}, at roughly 0.6 microseconds per box on the calling thread;
 * a query over nine active cells of 2000 boxes each takes a few microseconds.
 * {@see prepare()} a big cell inside the streaming time budget, not in the
 * middle of a physics step.
 *
 * Triangles: a cell can also hold collider TRIANGLES (terrain slopes, ramps,
 * stairs, mesh walls) as `n * 36` bytes of f32 ({@see packTriangles()}, three
 * vertices of xyz per triangle, no ids), stored with {@see addTriangles()}
 * and queried with {@see queryTriangles()}, {@see triangleHeight()},
 * {@see raycast()} and {@see sweepCapsule()}. Boxes and triangles of a cell
 * share the cell's name and its active flag, and are indexed independently.
 *
 * Engine wiring: {@see \PHPolygon\System\Physics3DSystem::setColliderSource()}
 * takes a grid, and its character controller (step-up, ramps, snap-down,
 * push-out, void guard) then walks on the active cells. The rigid-body system
 * (`RigidBody3DSystem::resolveStaticCollisions()`) does NOT use it: it still
 * walks every static `BoxCollider3D` of the ECS world. {@see revision()} changes
 * with every add, remove and activation change, which is what a consumer that
 * caches derived data (the physics system caches a triangle BVH) keys on.
 *
 * Versus {@see \PHPolygon\Visibility\SpatialIndex}: that one indexes bounding
 * SPHERES of render entries by handle in fixed 32 m cells for visibility
 * classification, with no activation and no box queries. Versus
 * {@see SpatialHash3D}: a per-frame pair finder that is cleared and refilled.
 */
final class CellColliderGrid
{
    /** Bytes per box in the packed format: 6 f32 + one u32 id. */
    public const int RECORD_BYTES = 28;

    /** A box covering more buckets than this is kept on the cell's "large" list. */
    public const int MAX_BUCKETS_PER_BOX = 16;

    /** How far below the feet {@see sweepCapsule()} reaches (m). */
    public const float SWEEP_SKIN = 0.01;

    /** Bytes per triangle in the packed format: 9 f32. */
    public const int TRIANGLE_BYTES = 36;

    /** @var array<string, ColliderCell> */
    private array $cells = [];

    /** @var array<string, TriangleCell> */
    private array $triCells = [];

    /** @var array<string, true> */
    private array $active = [];

    private int $revision = 0;

    public function __construct(
        private readonly float $bucketSize = 8.0,
    ) {
        if ($bucketSize <= 0.0) {
            throw new \InvalidArgumentException('CellColliderGrid: bucketSize must be positive.');
        }
    }

    /**
     * The packed form {@see add()} takes: n boxes as `n * 24` bytes of f32
     * (min xyz, max xyz per box) followed by `n * 4` bytes of u32 ids. Meant to
     * run in a worker next to the geometry bake.
     *
     * @param iterable<array{0: int, 1: float, 2: float, 3: float, 4: float, 5: float, 6: float}> $boxes id, min xyz, max xyz
     */
    public static function packBoxes(iterable $boxes): string
    {
        $floats = [];
        $ids = [];
        foreach ($boxes as $b) {
            if ($b[1] > $b[4] || $b[2] > $b[5] || $b[3] > $b[6]) {
                throw new \InvalidArgumentException("CellColliderGrid: box {$b[0]} has min above max.");
            }
            $ids[] = $b[0];
            array_push($floats, $b[1], $b[2], $b[3], $b[4], $b[5], $b[6]);
        }

        return ($floats === [] ? '' : pack('g*', ...$floats)) . ($ids === [] ? '' : pack('V*', ...$ids));
    }

    /**
     * Put the boxes of a cell into the grid, replacing what the cell held. It
     * takes part in queries once active (a cell already marked active is
     * active on arrival). Cheap: the bucket index is built on first use (or by
     * {@see prepare()}).
     *
     * @return int number of boxes
     */
    public function add(string $cell, string $packedBoxes): int
    {
        $len = strlen($packedBoxes);
        if ($len % self::RECORD_BYTES !== 0) {
            throw new \InvalidArgumentException("CellColliderGrid: {$len} bytes is not a whole number of 28-byte records.");
        }
        $count = intdiv($len, self::RECORD_BYTES);
        $this->cells[$cell] = new ColliderCell($packedBoxes, $count);
        $this->revision++;

        return $count;
    }

    /**
     * The packed form {@see addTriangles()} takes: `n * 36` bytes of f32, nine floats per triangle (the three vertices).
     * Meant to run in a worker next to the geometry bake.
     *
     * @param iterable<array<int, float|int>> $triangles each a list of nine numbers
     */
    public static function packTriangles(iterable $triangles): string
    {
        $floats = [];
        foreach ($triangles as $t) {
            if (count($t) !== 9) {
                throw new \InvalidArgumentException('CellColliderGrid: a triangle needs nine numbers.');
            }
            array_push($floats, ...array_values($t));
        }

        return $floats === [] ? '' : pack('g*', ...$floats);
    }

    /**
     * Put the triangles of a cell into the grid, replacing the triangles it held (its boxes are untouched). Like boxes they
     * take part in queries once the cell is active; the index is built on first use or by {@see prepare()}.
     *
     * @return int number of triangles
     */
    public function addTriangles(string $cell, string $packedTriangles): int
    {
        $len = strlen($packedTriangles);
        if ($len % self::TRIANGLE_BYTES !== 0) {
            throw new \InvalidArgumentException("CellColliderGrid: {$len} bytes is not a whole number of 36-byte triangles.");
        }
        $count = intdiv($len, self::TRIANGLE_BYTES);
        $this->triCells[$cell] = new TriangleCell($packedTriangles, $count);
        $this->revision++;

        return $count;
    }

    /** Drop a cell with its boxes and its triangles (the cell streamed out). */
    public function remove(string $cell): bool
    {
        $had = isset($this->cells[$cell]) || isset($this->triCells[$cell]);
        unset($this->cells[$cell], $this->triCells[$cell], $this->active[$cell]);
        if ($had) {
            $this->revision++;
        }

        return $had;
    }

    /** Changes with every add, remove and change of the active set: a consumer's cache of derived data is valid while it stays. */
    public function revision(): int
    {
        return $this->revision;
    }

    /**
     * Make exactly these cells the active ones (cells that are not loaded are
     * remembered as active and take effect when they arrive).
     *
     * @param iterable<string> $cells
     * @return array{activated: list<string>, deactivated: list<string>}
     */
    public function setActive(iterable $cells): array
    {
        $next = [];
        foreach ($cells as $c) {
            $next[$c] = true;
        }
        $activated = array_keys(array_diff_key($next, $this->active));
        $deactivated = array_keys(array_diff_key($this->active, $next));
        $this->active = $next;
        if ($activated !== [] || $deactivated !== []) {
            $this->revision++;
        }

        return ['activated' => $activated, 'deactivated' => $deactivated];
    }

    public function isActive(string $cell): bool
    {
        return isset($this->active[$cell]) && (isset($this->cells[$cell]) || isset($this->triCells[$cell]));
    }

    /** Whether the cell holds boxes or triangles. */
    public function has(string $cell): bool
    {
        return isset($this->cells[$cell]) || isset($this->triCells[$cell]);
    }

    /** Build the bucket indexes (boxes and triangles) of a cell now, so no query pays for it (a streamer can do this inside its own time budget). */
    public function prepare(string $cell): void
    {
        $c = $this->cells[$cell] ?? null;
        if ($c !== null && !$c->built) {
            $this->build($c);
        }
        $t = $this->triCells[$cell] ?? null;
        if ($t !== null && !$t->built) {
            $this->buildTriangles($t);
        }
    }

    /**
     * Ids of the boxes of ACTIVE cells that overlap the query box (touching
     * faces do not overlap), each once, in no particular order.
     *
     * @return list<int>
     */
    public function query(float $minX, float $minY, float $minZ, float $maxX, float $maxY, float $maxZ): array
    {
        $out = [];
        foreach ($this->boxHits($minX, $minY, $minZ, $maxX, $maxY, $maxZ) as [$c, $i]) {
            $out[] = $c->ids[$i];
        }

        return $out;
    }

    /**
     * Like {@see query()} but returns the boxes themselves: `[id, minX, minY, minZ, maxX, maxY, maxZ]` (float32 values), what a
     * collision routine needs to push a body out. Same overlap rule, same cells.
     *
     * @return list<array{0: int, 1: float, 2: float, 3: float, 4: float, 5: float, 6: float}>
     */
    public function queryBoxes(float $minX, float $minY, float $minZ, float $maxX, float $maxY, float $maxZ): array
    {
        $out = [];
        foreach ($this->boxHits($minX, $minY, $minZ, $maxX, $maxY, $maxZ) as [$c, $i]) {
            $o = $i * 6;
            $b = $c->box;
            $out[] = [$c->ids[$i], $b[$o], $b[$o + 1], $b[$o + 2], $b[$o + 3], $b[$o + 4], $b[$o + 5]];
        }

        return $out;
    }

    /**
     * @return list<array{0: ColliderCell, 1: int}> cell and box index of every overlapping box of the active cells
     */
    private function boxHits(float $minX, float $minY, float $minZ, float $maxX, float $maxY, float $maxZ): array
    {
        $out = [];
        $inv = 1.0 / $this->bucketSize;
        foreach ($this->active as $name => $_) {
            $c = $this->cells[$name] ?? null;
            if ($c === null || $c->count === 0) {
                continue;
            }
            if (!$c->built) {
                $this->build($c);
            }
            if ($maxX <= $c->minX || $minX >= $c->maxX
                || $maxY <= $c->minY || $minY >= $c->maxY
                || $maxZ <= $c->minZ || $minZ >= $c->maxZ
            ) {
                continue;
            }
            $w = $c->width;
            $x0 = max(0, (int) floor(($minX - $c->minX) * $inv));
            $x1 = min($w - 1, (int) floor(($maxX - $c->minX) * $inv));
            $z0 = max(0, (int) floor(($minZ - $c->minZ) * $inv));
            $z1 = min($c->depth - 1, (int) floor(($maxZ - $c->minZ) * $inv));
            // Candidate indices, deduplicated by being array keys: a box sits in every bucket it touches.
            $candidates = array_flip($c->large);
            for ($bz = $z0; $bz <= $z1; $bz++) {
                for ($bx = $x0; $bx <= $x1; $bx++) {
                    foreach ($c->buckets[$bz * $w + $bx] ?? [] as $i) {
                        $candidates[$i] = true;
                    }
                }
            }
            $box = $c->box;
            foreach ($candidates as $i => $_) {
                $o = $i * 6;
                if ($box[$o] < $maxX && $box[$o + 3] > $minX
                    && $box[$o + 1] < $maxY && $box[$o + 4] > $minY
                    && $box[$o + 2] < $maxZ && $box[$o + 5] > $minZ
                ) {
                    $out[] = [$c, $i];
                }
            }
        }

        return $out;
    }

    /**
     * Triangles of the ACTIVE cells whose bounding box overlaps the query box (touching does not count), each once, as nine
     * floats (ax ay az bx by bz cx cy cz). The bounding box test is coarse on purpose: a caller that needs exact contact tests
     * the triangles itself.
     *
     * @return list<array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float, 6: float, 7: float, 8: float}>
     */
    public function queryTriangles(float $minX, float $minY, float $minZ, float $maxX, float $maxY, float $maxZ): array
    {
        $out = [];
        $inv = 1.0 / $this->bucketSize;
        foreach ($this->active as $name => $_) {
            $c = $this->triCells[$name] ?? null;
            if ($c === null || $c->count === 0) {
                continue;
            }
            if (!$c->built) {
                $this->buildTriangles($c);
            }
            if ($maxX <= $c->minX || $minX >= $c->maxX
                || $maxY <= $c->minY || $minY >= $c->maxY
                || $maxZ <= $c->minZ || $minZ >= $c->maxZ
            ) {
                continue;
            }
            $w = $c->width;
            $x0 = max(0, (int) floor(($minX - $c->minX) * $inv));
            $x1 = min($w - 1, (int) floor(($maxX - $c->minX) * $inv));
            $z0 = max(0, (int) floor(($minZ - $c->minZ) * $inv));
            $z1 = min($c->depth - 1, (int) floor(($maxZ - $c->minZ) * $inv));
            $candidates = array_flip($c->large);
            for ($bz = $z0; $bz <= $z1; $bz++) {
                for ($bx = $x0; $bx <= $x1; $bx++) {
                    foreach ($c->buckets[$bz * $w + $bx] ?? [] as $i) {
                        $candidates[$i] = true;
                    }
                }
            }
            $t = $c->tri;
            foreach ($candidates as $i => $_) {
                $o = $i * 9;
                $tx0 = min($t[$o], $t[$o + 3], $t[$o + 6]);
                $tx1 = max($t[$o], $t[$o + 3], $t[$o + 6]);
                $ty0 = min($t[$o + 1], $t[$o + 4], $t[$o + 7]);
                $ty1 = max($t[$o + 1], $t[$o + 4], $t[$o + 7]);
                $tz0 = min($t[$o + 2], $t[$o + 5], $t[$o + 8]);
                $tz1 = max($t[$o + 2], $t[$o + 5], $t[$o + 8]);
                if ($tx0 < $maxX && $tx1 > $minX && $ty0 < $maxY && $ty1 > $minY && $tz0 < $maxZ && $tz1 > $minZ) {
                    $out[] = [$t[$o], $t[$o + 1], $t[$o + 2], $t[$o + 3], $t[$o + 4], $t[$o + 5], $t[$o + 6], $t[$o + 7], $t[$o + 8]];
                }
            }
        }

        return $out;
    }

    /**
     * The triangles of {@see queryTriangles()} as {@see Triangle} objects (what {@see BVH::build()} takes), degenerate ones left out.
     *
     * @return list<Triangle>
     */
    public function queryTriangleObjects(float $minX, float $minY, float $minZ, float $maxX, float $maxY, float $maxZ): array
    {
        $out = [];
        foreach ($this->queryTriangles($minX, $minY, $minZ, $maxX, $maxY, $maxZ) as $t) {
            $tri = new Triangle(new Vec3($t[0], $t[1], $t[2]), new Vec3($t[3], $t[4], $t[5]), new Vec3($t[6], $t[7], $t[8]));
            if (!$tri->isDegenerate()) {
                $out[] = $tri;
            }
        }

        return $out;
    }

    /**
     * Highest triangle surface at (x, z) at or below `$maxY`, null when no triangle of an active cell covers the point. Edges
     * count as inside. Triangles are read as height fields over XZ: a vertical wall has no height and never answers.
     */
    public function triangleHeight(float $x, float $z, float $maxY): ?float
    {
        $best = null;
        $inv = 1.0 / $this->bucketSize;
        foreach ($this->active as $name => $_) {
            $c = $this->triCells[$name] ?? null;
            if ($c === null || $c->count === 0) {
                continue;
            }
            if (!$c->built) {
                $this->buildTriangles($c);
            }
            if ($x < $c->minX || $x > $c->maxX || $z < $c->minZ || $z > $c->maxZ) {
                continue;
            }
            $bx = min($c->width - 1, (int) (($x - $c->minX) * $inv));
            $bz = min($c->depth - 1, (int) (($z - $c->minZ) * $inv));
            $t = $c->tri;
            $candidates = array_flip($c->large);
            foreach ($c->buckets[$bz * $c->width + $bx] ?? [] as $i) {
                $candidates[$i] = true;
            }
            foreach ($candidates as $i => $_) {
                $o = $i * 9;
                $h = self::heightIn($t[$o], $t[$o + 1], $t[$o + 2], $t[$o + 3], $t[$o + 4], $t[$o + 5], $t[$o + 6], $t[$o + 7], $t[$o + 8], $x, $z);
                if ($h !== null && $h <= $maxY && ($best === null || $h > $best)) {
                    $best = $h;
                }
            }
        }

        return $best;
    }

    /**
     * First thing a ray hits among the boxes and triangles of the active cells (triangles are two-sided), or null. The ray is
     * clipped to `$maxDistance`; the direction need not be normalised.
     *
     * @return array{distance: float, kind: 'box'|'triangle', id: int}|null `id` is the box id, or -1 for a triangle
     */
    public function raycast(float $ox, float $oy, float $oz, float $dx, float $dy, float $dz, float $maxDistance): ?array
    {
        $len = sqrt($dx * $dx + $dy * $dy + $dz * $dz);
        if ($len < 1e-12 || $maxDistance <= 0.0) {
            return null;
        }
        $dx /= $len;
        $dy /= $len;
        $dz /= $len;
        $ex = $ox + $dx * $maxDistance;
        $ey = $oy + $dy * $maxDistance;
        $ez = $oz + $dz * $maxDistance;
        $pad = 1e-4;
        $minX = min($ox, $ex) - $pad;
        $minY = min($oy, $ey) - $pad;
        $minZ = min($oz, $ez) - $pad;
        $maxX = max($ox, $ex) + $pad;
        $maxY = max($oy, $ey) + $pad;
        $maxZ = max($oz, $ez) + $pad;

        $best = null;
        foreach ($this->queryBoxes($minX, $minY, $minZ, $maxX, $maxY, $maxZ) as $b) {
            $t = self::rayBox($ox, $oy, $oz, $dx, $dy, $dz, $b[1], $b[2], $b[3], $b[4], $b[5], $b[6]);
            if ($t !== null && $t <= $maxDistance && ($best === null || $t < $best['distance'])) {
                $best = ['distance' => $t, 'kind' => 'box', 'id' => $b[0]];
            }
        }
        foreach ($this->queryTriangles($minX, $minY, $minZ, $maxX, $maxY, $maxZ) as $tr) {
            $t = self::rayTriangle($ox, $oy, $oz, $dx, $dy, $dz, $tr);
            if ($t !== null && $t <= $maxDistance && ($best === null || $t < $best['distance'])) {
                $best = ['distance' => $t, 'kind' => 'triangle', 'id' => -1];
            }
        }

        return $best;
    }

    /**
     * Broadphase of a capsule moving from `$from` to `$to` (feet points, an upright capsule of `$radius` and `$height`): every box
     * and triangle whose bounding box overlaps the volume the capsule sweeps. It is the candidate set a character controller
     * resolves against, not an exact time of impact.
     *
     * @return array{boxes: list<array{0: int, 1: float, 2: float, 3: float, 4: float, 5: float, 6: float}>, triangles: list<array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float, 6: float, 7: float, 8: float}>}
     */
    public function sweepCapsule(Vec3 $from, Vec3 $to, float $radius, float $height): array
    {
        $minX = min($from->x, $to->x) - $radius;
        $maxX = max($from->x, $to->x) + $radius;
        // A skin below the feet: a floor the capsule rests on touches its bottom and must be a candidate.
        $minY = min($from->y, $to->y) - self::SWEEP_SKIN;
        $maxY = max($from->y, $to->y) + $height;
        $minZ = min($from->z, $to->z) - $radius;
        $maxZ = max($from->z, $to->z) + $radius;

        return [
            'boxes' => $this->queryBoxes($minX, $minY, $minZ, $maxX, $maxY, $maxZ),
            'triangles' => $this->queryTriangles($minX, $minY, $minZ, $maxX, $maxY, $maxZ),
        ];
    }

    /** Cells that hold boxes or triangles. */
    public function cellCount(): int
    {
        return count($this->cells + $this->triCells);
    }

    public function activeCellCount(): int
    {
        return count(array_intersect_key($this->active, $this->cells + $this->triCells));
    }

    /** Triangles in all loaded cells. */
    public function triangleCount(): int
    {
        $n = 0;
        foreach ($this->triCells as $c) {
            $n += $c->count;
        }

        return $n;
    }

    /** Triangles in active, loaded cells: what a query can reach. */
    public function activeTriangleCount(): int
    {
        $n = 0;
        foreach ($this->active as $name => $_) {
            $n += isset($this->triCells[$name]) ? $this->triCells[$name]->count : 0;
        }

        return $n;
    }

    /** Boxes in all loaded cells. */
    public function colliderCount(): int
    {
        $n = 0;
        foreach ($this->cells as $c) {
            $n += $c->count;
        }

        return $n;
    }

    /** Boxes in active, loaded cells: what a query can reach. */
    public function activeColliderCount(): int
    {
        $n = 0;
        foreach ($this->active as $name => $_) {
            $n += $this->cells[$name]->count ?? 0;
        }

        return $n;
    }

    private function build(ColliderCell $c): void
    {
        $n = $c->count;
        $box = $n === 0 ? [] : self::unpackFloats(substr($c->packed, 0, $n * 24));
        $ids = $n === 0 ? [] : self::unpackInts(substr($c->packed, $n * 24));

        $minX = $minY = $minZ = INF;
        $maxX = $maxY = $maxZ = -INF;
        for ($o = 0, $end = $n * 6; $o < $end; $o += 6) {
            if ($box[$o] < $minX) { $minX = $box[$o]; }
            if ($box[$o + 1] < $minY) { $minY = $box[$o + 1]; }
            if ($box[$o + 2] < $minZ) { $minZ = $box[$o + 2]; }
            if ($box[$o + 3] > $maxX) { $maxX = $box[$o + 3]; }
            if ($box[$o + 4] > $maxY) { $maxY = $box[$o + 4]; }
            if ($box[$o + 5] > $maxZ) { $maxZ = $box[$o + 5]; }
        }
        if ($n === 0) {
            $minX = $minY = $minZ = $maxX = $maxY = $maxZ = 0.0;
        }

        $inv = 1.0 / $this->bucketSize;
        // Offsets from the cell minimum are never negative, so a plain int cast floors them.
        $w = (int) (($maxX - $minX) * $inv) + 1;
        $depth = (int) (($maxZ - $minZ) * $inv) + 1;
        $buckets = [];
        $large = [];
        for ($i = 0; $i < $n; $i++) {
            $o = $i * 6;
            $x0 = (int) (($box[$o] - $minX) * $inv);
            $x1 = (int) (($box[$o + 3] - $minX) * $inv);
            $z0 = (int) (($box[$o + 2] - $minZ) * $inv);
            $z1 = (int) (($box[$o + 5] - $minZ) * $inv);
            if (($x1 - $x0 + 1) * ($z1 - $z0 + 1) > self::MAX_BUCKETS_PER_BOX) {
                $large[] = $i;
                continue;
            }
            for ($bz = $z0; $bz <= $z1; $bz++) {
                for ($bx = $x0; $bx <= $x1; $bx++) {
                    $buckets[$bz * $w + $bx][] = $i;
                }
            }
        }

        $c->box = $box;
        $c->ids = $ids;
        $c->buckets = $buckets;
        $c->large = $large;
        $c->minX = $minX;
        $c->minY = $minY;
        $c->minZ = $minZ;
        $c->maxX = $maxX;
        $c->maxY = $maxY;
        $c->maxZ = $maxZ;
        $c->width = $w;
        $c->depth = $depth;
        $c->built = true;
        // The packed source is no longer needed once indexed.
        $c->packed = '';
    }

    private function buildTriangles(TriangleCell $c): void
    {
        $n = $c->count;
        $t = $n === 0 ? [] : self::unpackFloats($c->packed);
        $minX = $minY = $minZ = INF;
        $maxX = $maxY = $maxZ = -INF;
        for ($o = 0, $end = $n * 9; $o < $end; $o += 9) {
            for ($k = 0; $k < 9; $k += 3) {
                $x = $t[$o + $k];
                $y = $t[$o + $k + 1];
                $z = $t[$o + $k + 2];
                if ($x < $minX) { $minX = $x; }
                if ($x > $maxX) { $maxX = $x; }
                if ($y < $minY) { $minY = $y; }
                if ($y > $maxY) { $maxY = $y; }
                if ($z < $minZ) { $minZ = $z; }
                if ($z > $maxZ) { $maxZ = $z; }
            }
        }
        if ($n === 0) {
            $minX = $minY = $minZ = $maxX = $maxY = $maxZ = 0.0;
        }

        $inv = 1.0 / $this->bucketSize;
        $w = (int) (($maxX - $minX) * $inv) + 1;
        $depth = (int) (($maxZ - $minZ) * $inv) + 1;
        $buckets = [];
        $large = [];
        for ($i = 0; $i < $n; $i++) {
            $o = $i * 9;
            $x0 = (int) ((min($t[$o], $t[$o + 3], $t[$o + 6]) - $minX) * $inv);
            $x1 = (int) ((max($t[$o], $t[$o + 3], $t[$o + 6]) - $minX) * $inv);
            $z0 = (int) ((min($t[$o + 2], $t[$o + 5], $t[$o + 8]) - $minZ) * $inv);
            $z1 = (int) ((max($t[$o + 2], $t[$o + 5], $t[$o + 8]) - $minZ) * $inv);
            if (($x1 - $x0 + 1) * ($z1 - $z0 + 1) > self::MAX_BUCKETS_PER_BOX) {
                $large[] = $i;
                continue;
            }
            for ($bz = $z0; $bz <= $z1; $bz++) {
                for ($bx = $x0; $bx <= $x1; $bx++) {
                    $buckets[$bz * $w + $bx][] = $i;
                }
            }
        }

        $c->tri = $t;
        $c->buckets = $buckets;
        $c->large = $large;
        $c->minX = $minX;
        $c->minY = $minY;
        $c->minZ = $minZ;
        $c->maxX = $maxX;
        $c->maxY = $maxY;
        $c->maxZ = $maxZ;
        $c->width = $w;
        $c->depth = $depth;
        $c->built = true;
        $c->packed = '';
    }

    /** Interpolated height of a triangle at (x, z), null outside it (edges count as inside) or when it is vertical. */
    private static function heightIn(float $ax, float $ay, float $az, float $bx, float $by, float $bz, float $cx, float $cy, float $cz, float $x, float $z): ?float
    {
        $det = ($bz - $cz) * ($ax - $cx) + ($cx - $bx) * ($az - $cz);
        if (abs($det) < 1e-9) {
            return null;
        }
        $l1 = (($bz - $cz) * ($x - $cx) + ($cx - $bx) * ($z - $cz)) / $det;
        $l2 = (($cz - $az) * ($x - $cx) + ($ax - $cx) * ($z - $cz)) / $det;
        $l3 = 1.0 - $l1 - $l2;
        $e = -1e-6;
        if ($l1 < $e || $l2 < $e || $l3 < $e) {
            return null;
        }

        return $l1 * $ay + $l2 * $by + $l3 * $cy;
    }

    /** Slab test of a ray against a box: the entry distance (0 when the origin is inside), or null. */
    private static function rayBox(float $ox, float $oy, float $oz, float $dx, float $dy, float $dz, float $x0, float $y0, float $z0, float $x1, float $y1, float $z1): ?float
    {
        $tmin = 0.0;
        $tmax = INF;
        foreach ([[$ox, $dx, $x0, $x1], [$oy, $dy, $y0, $y1], [$oz, $dz, $z0, $z1]] as [$o, $d, $lo, $hi]) {
            if (abs($d) < 1e-12) {
                if ($o < $lo || $o > $hi) {
                    return null;
                }
                continue;
            }
            $t1 = ($lo - $o) / $d;
            $t2 = ($hi - $o) / $d;
            if ($t1 > $t2) {
                [$t1, $t2] = [$t2, $t1];
            }
            $tmin = max($tmin, $t1);
            $tmax = min($tmax, $t2);
            if ($tmin > $tmax) {
                return null;
            }
        }

        return $tmin;
    }

    /**
     * Moller-Trumbore, two-sided.
     *
     * @param array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float, 6: float, 7: float, 8: float} $tr
     */
    private static function rayTriangle(float $ox, float $oy, float $oz, float $dx, float $dy, float $dz, array $tr): ?float
    {
        $e1x = $tr[3] - $tr[0];
        $e1y = $tr[4] - $tr[1];
        $e1z = $tr[5] - $tr[2];
        $e2x = $tr[6] - $tr[0];
        $e2y = $tr[7] - $tr[1];
        $e2z = $tr[8] - $tr[2];
        $px = $dy * $e2z - $dz * $e2y;
        $py = $dz * $e2x - $dx * $e2z;
        $pz = $dx * $e2y - $dy * $e2x;
        $det = $e1x * $px + $e1y * $py + $e1z * $pz;
        if (abs($det) < 1e-12) {
            return null;
        }
        $inv = 1.0 / $det;
        $tx = $ox - $tr[0];
        $ty = $oy - $tr[1];
        $tz = $oz - $tr[2];
        $u = ($tx * $px + $ty * $py + $tz * $pz) * $inv;
        if ($u < 0.0 || $u > 1.0) {
            return null;
        }
        $qx = $ty * $e1z - $tz * $e1y;
        $qy = $tz * $e1x - $tx * $e1z;
        $qz = $tx * $e1y - $ty * $e1x;
        $v = ($dx * $qx + $dy * $qy + $dz * $qz) * $inv;
        if ($v < 0.0 || $u + $v > 1.0) {
            return null;
        }
        $t = ($e2x * $qx + $e2y * $qy + $e2z * $qz) * $inv;

        return $t >= 0.0 ? $t : null;
    }

    /** @return list<float> */
    private static function unpackFloats(string $bytes): array
    {
        $u = unpack('g*', $bytes);

        /** @var list<float> */
        return $u === false ? [] : array_values($u);
    }

    /** @return list<int> */
    private static function unpackInts(string $bytes): array
    {
        $u = unpack('V*', $bytes);

        /** @var list<int> */
        return $u === false ? [] : array_values($u);
    }
}
