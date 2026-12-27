<?php

declare(strict_types=1);

namespace PHPolygon\Visibility;

/**
 * XZ grid of bounding spheres, {@see CELL_SIZE} metre cells, flat per-cell
 * handle sets. Holds no component references and no ECS dependency - it is
 * driven purely by register()/update()/remove(), so {@see VisibilityService}
 * (World attach/detach, Transform3DSystem's moved list, MeshRenderer's
 * visible/meshId hooks) and later phases (batches, emitters, lights) can all
 * feed it the same way.
 *
 * There is no periodic full rebuild - unlike Renderer3DSystem's former 256 m
 * bins (rebuilt every 30 frames), every entry is kept current by whoever
 * calls update()/remove() in response to an actual change. A stale entry
 * only exists between an event happening and its caller observing it, not
 * between rebuild boundaries.
 */
final class SpatialIndex
{
    /** Cell size in world units (XZ only - Y is unbounded within a cell). */
    public const float CELL_SIZE = 32.0;

    /**
     * Bumped on every register()/remove() that changes the index (a register()
     * of an entry identical to the one held leaves it alone; a replacing one
     * can bump it twice - the magnitude never matters, only whether it
     * changed). Lets VisibilityService memoize a frame's
     * classification: if the camera/light and this version are both
     * unchanged since the last beginFrame() call, nothing in the index could
     * have moved either, so reclassifying would just repeat the same work -
     * see VisibilityService::beginFrame()'s "Phase 3 traffic" is Camera3DSystem
     * AND Renderer3DSystem (and others) all calling beginFrameFrom() every
     * frame, by design, so order-independence doesn't cost a second
     * classification pass each time.
     */
    private int $version = 0;

    public function version(): int
    {
        return $this->version;
    }

    /**
     * One entry per registered handle. "Eintrag = Handle, Art, Kugel, Flags,
     * Besitzer" per the visibility plan: kind and owner are carried from
     * registration but unused by Phase 2's own queries - they let a later
     * phase register batches/emitters/lights here without reshaping entries
     * again.
     *
     * @var array<int, array{
     *     kind: EntryKind,
     *     owner: ?int,
     *     cellKey: string,
     *     x: float, y: float, z: float,
     *     radius: float,
     *     unbounded: bool,
     *     alwaysVisible: bool,
     *     castsShadow: bool,
     * }>
     */
    private array $entries = [];

    /**
     * Flat per-cell sparse sets of handles, keyed "cx,cz" (same convention as
     * Renderer3DSystem's former bins). Bounded entries only - see
     * $unboundedHandles for entries whose extent isn't known.
     *
     * @var array<string, array<int, true>>
     */
    private array $cells = [];

    /**
     * Per-cell Y range and largest member radius, maintained incrementally:
     * extended in O(1) on register()/grow. A removal or a shrink only marks the
     * cell ({@see $staleBounds}): until the bounds are next read they can be too
     * large, never too small. Used to inflate
     * a cell's XZ test bounds by its largest member's radius the same way
     * Renderer3DSystem's old per-bin AABB did - without it, a large object
     * (e.g. a kilometre-wide water plane) registered near one cell's centre
     * would make that cell look only CELL_SIZE wide and pop out when the
     * camera reached the object's far edge.
     *
     * @var array<string, array{loY: float, hiY: float, maxRadius: float}>
     */
    private array $cellBounds = [];

    /**
     * Cells whose bounds an entry that left or shrank may have defined. They are recomputed once, when read
     * ({@see freshCellBounds()}): a cell can lose thousands of members in one frame (renderers handed over to
     * instancing), and scanning it after each of them costs members times removals.
     *
     * @var array<string, true>
     */
    private array $staleBounds = [];

    /**
     * Cell coordinates [cx, cz] per occupied cell key, kept beside $cells so classify() does not
     * split and convert the key of every cell on every pass.
     *
     * @var array<string, array{0: int, 1: int}>
     */
    private array $cellCoords = [];

    /**
     * Padded test box [lx, hx, ly, hy, lz, hz] per occupied cell, derived from $cellCoords and $cellBounds
     * the first time classify() needs it and dropped whenever those bounds change, so a frame pays for the
     * cells that changed, not for every cell.
     *
     * @var array<string, array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float}>
     */
    private array $cellBox = [];

    /**
     * Handles whose world extent isn't known (registered with $unbounded -
     * typically a mesh id not yet in MeshRegistry). Excluded from $cells /
     * $cellBounds entirely so they can never inflate a cell's test bounds;
     * a classification pass always treats them as visible instead.
     *
     * @var array<int, true>
     */
    private array $unboundedHandles = [];

    /**
     * Handles registered with $alwaysVisible (bypassing classification
     * outright - unused by Phase 2's own MeshRenderer-driven registration,
     * reserved for a future producer). Excluded from $cells / $cellBounds
     * exactly like $unboundedHandles.
     *
     * @var array<int, true>
     */
    private array $alwaysVisibleHandles = [];

    public static function cellKeyFor(float $x, float $z): string
    {
        $cx = (int) floor($x / self::CELL_SIZE);
        $cz = (int) floor($z / self::CELL_SIZE);
        return $cx . ',' . $cz;
    }

    /**
     * Registers (or re-registers, replacing any previous entry under the
     * same handle - see remove()) a handle at a world-space position with a
     * bounding sphere radius. $unbounded means the radius is not meaningful
     * (the real extent isn't known): the entry is kept out of every cell's
     * AABB and always passes the exact sphere test.
     */
    public function register(
        int $handle,
        float $x,
        float $y,
        float $z,
        float $radius,
        bool $unbounded = false,
        bool $alwaysVisible = false,
        bool $castsShadow = true,
        EntryKind $kind = EntryKind::Entity,
        ?int $owner = null,
    ): void {
        $cellKey = self::cellKeyFor($x, $z);
        $old = $this->entries[$handle] ?? null;
        if ($old !== null
            && $old['x'] === $x && $old['y'] === $y && $old['z'] === $z && $old['radius'] === $radius
            && $old['kind'] === $kind && $old['owner'] === $owner && $old['castsShadow'] === $castsShadow
            && $old['unbounded'] === $unbounded && $old['alwaysVisible'] === $alwaysVisible
        ) {
            // Nothing changed (a moved list also carries entities whose bounds did not):
            // the index stays as it is, so the memo of the frame stays valid.
            return;
        }
        if ($old !== null && $old['cellKey'] === $cellKey && !$unbounded && !$alwaysVisible && !$old['unbounded'] && !$old['alwaysVisible']) {
            $this->moveWithinCell($handle, $old, $cellKey, $x, $y, $z, $radius, $castsShadow, $kind, $owner);
            return;
        }
        $this->remove($handle);
        $this->version++;

        $this->entries[$handle] = [
            'kind' => $kind,
            'owner' => $owner,
            'cellKey' => $cellKey,
            'x' => $x,
            'y' => $y,
            'z' => $z,
            'radius' => $radius,
            'unbounded' => $unbounded,
            'alwaysVisible' => $alwaysVisible,
            'castsShadow' => $castsShadow,
        ];

        // Neither needs cell membership: unbounded because its extent isn't
        // known (never cull it), alwaysVisible because it bypasses
        // classification outright (e.g. a future skybox-like producer) -
        // putting either in a cell would only let it inflate that cell's
        // bounds for every sibling entry for no benefit.
        if ($unbounded) {
            $this->unboundedHandles[$handle] = true;
        }
        if ($alwaysVisible) {
            $this->alwaysVisibleHandles[$handle] = true;
        }
        if ($unbounded || $alwaysVisible) {
            return;
        }
        $this->cells[$cellKey][$handle] = true;
        $this->cellCoords[$cellKey] ??= [(int) floor($x / self::CELL_SIZE), (int) floor($z / self::CELL_SIZE)];
        $this->growCellBounds($cellKey, $y, $radius);
    }

    /**
     * Moves/resizes an already-registered handle. A no-op for a handle that
     * was never registered (or already removed) - a caller draining a moved
     * list that races a detach must not resurrect a dead entry.
     */
    public function update(int $handle, float $x, float $y, float $z, ?float $radius = null): void
    {
        $entry = $this->entries[$handle] ?? null;
        if ($entry === null) {
            return;
        }
        $this->register(
            $handle,
            $x,
            $y,
            $z,
            $radius ?? $entry['radius'],
            $entry['unbounded'],
            $entry['alwaysVisible'],
            $entry['castsShadow'],
            $entry['kind'],
            $entry['owner'],
        );
    }

    public function remove(int $handle): void
    {
        $entry = $this->entries[$handle] ?? null;
        if ($entry === null) {
            return;
        }
        $this->version++;
        unset($this->entries[$handle], $this->unboundedHandles[$handle], $this->alwaysVisibleHandles[$handle]);

        $cellKey = $entry['cellKey'];
        if (!isset($this->cells[$cellKey])) {
            return; // was unbounded - never had a cell
        }
        unset($this->cells[$cellKey][$handle]);
        if ($this->cells[$cellKey] === []) {
            unset($this->cells[$cellKey], $this->cellBounds[$cellKey], $this->cellCoords[$cellKey], $this->cellBox[$cellKey], $this->staleBounds[$cellKey]);
            return;
        }
        // The removed entry may have been the one defining the cell's Y
        // range or largest radius.
        $this->markStale($cellKey);
    }

    public function has(int $handle): bool
    {
        return isset($this->entries[$handle]);
    }

    /**
     * @return array{
     *     kind: EntryKind, owner: ?int, cellKey: string,
     *     x: float, y: float, z: float, radius: float,
     *     unbounded: bool, alwaysVisible: bool, castsShadow: bool,
     * }|null
     */
    public function entry(int $handle): ?array
    {
        return $this->entries[$handle] ?? null;
    }

    /** @return list<int> Every registered handle, regardless of kind. */
    public function allHandles(): array
    {
        return array_keys($this->entries);
    }

    /** @return list<int> Handles excluded from cell classification - unknown extent, never culled. */
    public function unboundedHandles(): array
    {
        return array_keys($this->unboundedHandles);
    }

    /** @return list<int> Handles excluded from cell classification - always visible by flag. */
    public function alwaysVisibleHandles(): array
    {
        return array_keys($this->alwaysVisibleHandles);
    }

    /** @return list<string> Every occupied (bounded) cell key. */
    public function cellKeys(): array
    {
        return array_keys($this->cells);
    }

    /** @return list<int> Handles registered in one cell. */
    public function handlesInCell(string $cellKey): array
    {
        return array_keys($this->cells[$cellKey] ?? []);
    }

    /**
     * Classifies every occupied cell against a frustum's planes: a cell is
     * OUTSIDE (absent from both returned sets - the caller skips it and
     * every handle in it), INSIDE (every member passes without an exact
     * per-entity test), or INTERSECTED (members need the exact test).
     *
     * Cell world bounds are its geometric XZ square inflated by the cell's
     * largest member radius (so a sphere poking past its own cell's edge is
     * not wrongly dropped), with the real Y range from $cellBounds.
     *
     * @param list<array{0:float,1:float,2:float,3:float}> $planes
     * @return array{0: array<string, true>, 1: array<string, true>} [insideCellKeys, intersectedCellKeys]
     */
    public function classify(array $planes): array
    {
        $inside = [];
        $intersected = [];
        foreach ($this->cells as $cellKey => $_) {
            [$lx, $hx, $ly, $hy, $lz, $hz] = $this->cellBox[$cellKey] ??= $this->buildCellBox($cellKey);

            $allInside = true;
            $outside = false;
            foreach ($planes as $p) {
                $nx = $p[0]; $ny = $p[1]; $nz = $p[2]; $d = $p[3];
                $farX = $nx >= 0.0 ? $hx : $lx;
                $farY = $ny >= 0.0 ? $hy : $ly;
                $farZ = $nz >= 0.0 ? $hz : $lz;
                if ($nx * $farX + $ny * $farY + $nz * $farZ + $d < 0.0) {
                    $outside = true;
                    break;
                }
                $nearX = $nx >= 0.0 ? $lx : $hx;
                $nearY = $ny >= 0.0 ? $ly : $hy;
                $nearZ = $nz >= 0.0 ? $lz : $hz;
                if ($nx * $nearX + $ny * $nearY + $nz * $nearZ + $d < 0.0) {
                    $allInside = false;
                }
            }
            if ($outside) {
                continue;
            }
            if ($allInside) {
                $inside[$cellKey] = true;
            } else {
                $intersected[$cellKey] = true;
            }
        }
        return [$inside, $intersected];
    }

    /** @return array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float} [lx, hx, ly, hy, lz, hz] */
    private function buildCellBox(string $cellKey): array
    {
        [$cx, $cz] = $this->cellCoords[$cellKey];
        $bounds = $this->freshCellBounds($cellKey);
        $pad = $bounds['maxRadius'];
        return [
            $cx * self::CELL_SIZE - $pad,
            ($cx + 1) * self::CELL_SIZE + $pad,
            $bounds['loY'],
            $bounds['hiY'],
            $cz * self::CELL_SIZE - $pad,
            ($cz + 1) * self::CELL_SIZE + $pad,
        ];
    }

    /**
     * The members of one cell as the index keeps them (handle => true), without the copy of
     * {@see handlesInCell()}: for a classification loop that visits every handle of a cell.
     *
     * @return array<int, true>
     */
    public function cellMembers(string $cellKey): array
    {
        return $this->cells[$cellKey] ?? [];
    }

    /**
     * Every entry by handle, as the index keeps them (not a copy until written to): for a loop
     * that reads many entries and would otherwise pay a method call for each.
     *
     * @return array<int, array{
     *     kind: EntryKind, owner: ?int, cellKey: string,
     *     x: float, y: float, z: float, radius: float,
     *     unbounded: bool, alwaysVisible: bool, castsShadow: bool,
     * }>
     */
    public function entryMap(): array
    {
        return $this->entries;
    }

    /**
     * The extent a cell's members can have: its XZ square, and the Y range of its members' spheres
     * (centres lie within the square and between the Y bounds). Null for a cell without members.
     *
     * @return array{minX: float, maxX: float, loY: float, hiY: float, minZ: float, maxZ: float, maxRadius: float}|null
     */
    public function cellExtent(string $cellKey): ?array
    {
        $coords = $this->cellCoords[$cellKey] ?? null;
        if ($coords === null) {
            return null;
        }
        $b = $this->freshCellBounds($cellKey);
        return [
            'minX' => $coords[0] * self::CELL_SIZE,
            'maxX' => ($coords[0] + 1) * self::CELL_SIZE,
            'loY' => $b['loY'],
            'hiY' => $b['hiY'],
            'minZ' => $coords[1] * self::CELL_SIZE,
            'maxZ' => ($coords[1] + 1) * self::CELL_SIZE,
            'maxRadius' => $b['maxRadius'],
        ];
    }

    /**
     * A bounded handle that stays in its cell: what remove() + register() would leave behind,
     * without scanning the cell for the bounds the old entry may have defined. The handle goes
     * to the end of the cell, as it would after the remove.
     *
     * @param array{kind: EntryKind, owner: ?int, cellKey: string, x: float, y: float, z: float, radius: float, unbounded: bool, alwaysVisible: bool, castsShadow: bool} $old
     */
    private function moveWithinCell(int $handle, array $old, string $cellKey, float $x, float $y, float $z, float $radius, bool $castsShadow, EntryKind $kind, ?int $owner): void
    {
        $this->version++;
        $this->entries[$handle] = [
            'kind' => $kind,
            'owner' => $owner,
            'cellKey' => $cellKey,
            'x' => $x,
            'y' => $y,
            'z' => $z,
            'radius' => $radius,
            'unbounded' => false,
            'alwaysVisible' => false,
            'castsShadow' => $castsShadow,
        ];
        unset($this->cells[$cellKey][$handle]);
        $this->cells[$cellKey][$handle] = true;

        $b = $this->cellBounds[$cellKey];
        // Only an old entry sitting on an edge of the bounds can shrink them.
        if ($old['y'] - $old['radius'] <= $b['loY'] || $old['y'] + $old['radius'] >= $b['hiY'] || $old['radius'] >= $b['maxRadius']) {
            $this->markStale($cellKey);
            return;
        }
        $this->growCellBounds($cellKey, $y, $radius);
    }

    private function growCellBounds(string $cellKey, float $y, float $radius): void
    {
        $lo = $y - $radius;
        $hi = $y + $radius;
        if (!isset($this->cellBounds[$cellKey])) {
            $this->cellBounds[$cellKey] = ['loY' => $lo, 'hiY' => $hi, 'maxRadius' => $radius];
            unset($this->cellBox[$cellKey]);
            return;
        }
        $b = &$this->cellBounds[$cellKey];
        if ($lo < $b['loY'] || $hi > $b['hiY'] || $radius > $b['maxRadius']) {
            unset($this->cellBox[$cellKey]);
            if ($lo < $b['loY']) { $b['loY'] = $lo; }
            if ($hi > $b['hiY']) { $b['hiY'] = $hi; }
            if ($radius > $b['maxRadius']) { $b['maxRadius'] = $radius; }
        }
        unset($b);
    }

    private function markStale(string $cellKey): void
    {
        $this->staleBounds[$cellKey] = true;
        unset($this->cellBox[$cellKey]);
    }

    /** @return array{loY: float, hiY: float, maxRadius: float} */
    private function freshCellBounds(string $cellKey): array
    {
        if (isset($this->staleBounds[$cellKey])) {
            $this->rebuildCellBounds($cellKey);
        }
        return $this->cellBounds[$cellKey];
    }

    private function rebuildCellBounds(string $cellKey): void
    {
        unset($this->staleBounds[$cellKey]);
        $loY = PHP_FLOAT_MAX;
        $hiY = -PHP_FLOAT_MAX;
        $maxRadius = 0.0;
        foreach ($this->cells[$cellKey] as $handle => $_) {
            $entry = $this->entries[$handle];
            $lo = $entry['y'] - $entry['radius'];
            $hi = $entry['y'] + $entry['radius'];
            if ($lo < $loY) { $loY = $lo; }
            if ($hi > $hiY) { $hiY = $hi; }
            if ($entry['radius'] > $maxRadius) { $maxRadius = $entry['radius']; }
        }
        $this->cellBounds[$cellKey] = ['loY' => $loY, 'hiY' => $hiY, 'maxRadius' => $maxRadius];
        unset($this->cellBox[$cellKey]);
    }
}
