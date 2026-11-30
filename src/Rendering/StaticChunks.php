<?php

declare(strict_types=1);

namespace PHPolygon\Rendering;

use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Command\DrawMesh;
use PHPolygon\Rendering\Command\DrawMeshInstanced;
use PHPolygon\Visibility\EntryKind;
use PHPolygon\Visibility\VisibilityService;

/**
 * Static chunks: groups of mesh entities that stand still, culled as ONE unit and drawn from
 * command records cached between frames.
 *
 * Without chunks every visible mesh entity costs the same work every frame: a visibility entry, a
 * sphere / LOD / material lookup, a draw object. For thousands of entities that never move that is
 * pure repetition. A game that knows which entities form a unit (a city block, a room, a streamed
 * cell) hands them over once:
 *
 * ```php
 * $chunks = StaticChunks::forWorld($world);
 * $chunks->define('block:12:7', $entityIds);           // after the first Transform3DSystem update
 * $chunks->release('block:12:7');                      // back to ordinary entities
 * $chunks->invalidate('block:12:7');                   // after a change nobody reported (below)
 * ```
 *
 * ## What changes for a member
 *
 * - It has no SpatialIndex entry of its own; the chunk has ONE (bounding sphere of the members, kind
 *   {@see EntryKind::Chunk}). The camera frustum, the fog cap and the sun's caster volume are tested
 *   against that sphere, so a chunk is drawn whole or not at all (members of a partly visible chunk
 *   are drawn too; the renderer's own culling still drops instanced groups by their bounds).
 * - {@see \PHPolygon\System\Renderer3DSystem} appends the chunk's cached commands instead of walking
 *   the members: `DrawMesh` objects reused frame after frame, and, per (mesh, material, castShadows),
 *   one {@see DrawMeshInstanced} with packed matrices and a bound where the members are
 *   {@see MeshRenderer::$batchable} (a group of one stays a `DrawMesh`). The batches are per chunk,
 *   not merged across chunks as the per-entity batching does: pick chunks that repeat their pieces.
 * - Screen-size LOD runs per chunk: the chunk is dropped when even its largest member, seen from
 *   the nearest point of the chunk, would be below the ratio. That keeps at least what the
 *   per-entity test keeps; far members of a near chunk are no longer dropped one by one.
 * - Shadow casters outside the view but inside the sun volume, and the planar mirror's extra
 *   draws, come from the same chunks (shadow-only records, built once).
 *
 * ## What rebuilds the records
 *
 * Reported automatically: `MeshRenderer::$visible`, `$meshId`, `$materialId` and `$castShadows`
 * (set hooks), detaching a Transform3D or MeshRenderer, and a member being destroyed. A member whose
 * world matrix is replaced (it MOVED) leaves the chunk for good and becomes an ordinary entity, so
 * its motion vector works. Not reported: `batchable`, `batchTransparent`, `excludeFromGbuffer`,
 * `renderLayers`, `shaderParams`, `hiddenFromMainCamera`, dormancy
 * ({@see World::setEntityDormant()}) and a re-registered material under the same id (alpha changes
 * which list a draw belongs to): call {@see invalidate()} after those. Moves are seen through
 * {@see \PHPolygon\System\Transform3DSystem}; without one on the world nothing moves.
 *
 * A chunk with no member left costs nothing. Without any chunk this class is never created by the
 * engine, and the visibility service pays an empty-array check.
 */
final class StaticChunks
{
    /** @var \WeakMap<World, self>|null */
    private static ?\WeakMap $instances = null;

    public static function forWorld(World $world): self
    {
        self::$instances ??= new \WeakMap();
        if (!isset(self::$instances[$world])) {
            $visibility = VisibilityService::forWorld($world);
            $chunks = new self($world, $visibility);
            $visibility->attachChunks($chunks);
            self::$instances[$world] = $chunks;
        }

        return self::$instances[$world];
    }

    /** The registry of $world when {@see forWorld()} ever created one; never creates. */
    public static function existing(World $world): ?self
    {
        return self::$instances[$world] ?? null;
    }

    /** @var array<string, StaticChunk> */
    private array $byKey = [];

    /** @var array<int, StaticChunk> chunk handle (negative) => chunk */
    private array $byHandle = [];

    /** @var array<int, StaticChunk> entity id => chunk */
    private array $memberChunk = [];

    private int $nextHandle = -1;

    /** @var array<string, true> chunks that need a rebuild before the next classification */
    private array $dirty = [];

    private function __construct(
        private readonly World $world,
        private readonly VisibilityService $visibility,
    ) {}

    /**
     * Hands $entityIds over to a chunk under $key (defining the key again replaces the chunk). The
     * entities must have their Transform3D world matrix computed (a Transform3DSystem update ran)
     * and a MeshRenderer. An entity already in another chunk moves to this one.
     *
     * @param list<int> $entityIds
     * @param bool $shadowStatic mark the chunk's instanced groups {@see DrawMeshInstanced::$shadowStatic}
     *                           (cached static shadow maps, when ShadowCascades::$staticCache is on)
     * @param bool $groupInstancing false (default): batchable members join the frame's batching across
     *                           ALL visible entities and chunks, exactly like per-entity draws (fewest
     *                           draws; the renderer packs their matrices every frame). true: each chunk
     *                           keeps its own instanced groups with packed matrices and a bound, built
     *                           once (no per-frame packing, culled per group; more draws when a chunk
     *                           holds few repeats)
     */
    public function define(string $key, array $entityIds, bool $shadowStatic = false, bool $groupInstancing = false): void
    {
        if (isset($this->byKey[$key])) {
            $this->release($key);
        }
        $chunk = new StaticChunk($key, $this->nextHandle--, $shadowStatic, $groupInstancing);
        foreach ($entityIds as $id) {
            $previous = $this->memberChunk[$id] ?? null;
            if ($previous !== null) {
                $this->detachMember($id);
                $this->dirty[$previous->key] = true; // loses a member: its records and entry follow
            }
            $chunk->members[$id] = $id;
            $this->memberChunk[$id] = $chunk;
        }
        $this->byKey[$key] = $chunk;
        $this->byHandle[$chunk->handle] = $chunk;
        $this->visibility->claimMembers(array_values($chunk->members), $chunk->handle);
        $this->build($chunk);
    }

    /** Returns the members to the per-entity path and drops the chunk. */
    public function release(string $key): void
    {
        $chunk = $this->byKey[$key] ?? null;
        if ($chunk === null) {
            return;
        }
        unset($this->byKey[$key], $this->byHandle[$chunk->handle], $this->dirty[$key]);
        $this->visibility->forgetChunk($chunk->handle);
        foreach ($chunk->members as $id) {
            unset($this->memberChunk[$id]);
            $this->visibility->releaseMember($id);
        }
    }

    /** Rebuilds the records of $key before the next frame is classified. */
    public function invalidate(string $key): void
    {
        if (isset($this->byKey[$key])) {
            $this->dirty[$key] = true;
        }
    }

    public function has(string $key): bool
    {
        return isset($this->byKey[$key]);
    }

    /** Number of chunks. */
    public function count(): int
    {
        return count($this->byKey);
    }

    /** Entities currently owned by chunks. */
    public function memberCount(): int
    {
        return count($this->memberChunk);
    }

    /**
     * Entities the chunk owns now (moved or destroyed ones are gone).
     *
     * @return list<int>
     */
    public function members(string $key): array
    {
        return isset($this->byKey[$key]) ? array_values($this->byKey[$key]->members) : [];
    }

    /** Whether $entityId is owned by a chunk. */
    public function owns(int $entityId): bool
    {
        return isset($this->memberChunk[$entityId]);
    }

    /** Members of $key that left because their world matrix was replaced (0 for an unknown key). */
    public function evictions(string $key): int
    {
        return $this->byKey[$key]->evictions ?? 0;
    }

    /** How often the records of $key were built (tests; 0 for an unknown key). */
    public function buildCount(string $key): int
    {
        return $this->byKey[$key]->builds ?? 0;
    }

    /** Forget every chunk without touching the entities (the world was cleared). */
    public function clear(): void
    {
        foreach (array_keys($this->byKey) as $key) {
            $chunk = $this->byKey[$key];
            unset($this->byKey[$key], $this->byHandle[$chunk->handle]);
            $this->visibility->forgetChunk($chunk->handle);
            foreach ($chunk->members as $id) {
                unset($this->memberChunk[$id]);
                $this->visibility->releaseMember($id);
            }
        }
        $this->dirty = [];
    }

    // --- Called by VisibilityService ---

    /** A member's component changed or went away: rebuild the records. */
    public function memberChanged(int $entityId): void
    {
        $chunk = $this->memberChunk[$entityId] ?? null;
        if ($chunk !== null) {
            $this->dirty[$chunk->key] = true;
        }
    }

    /** Transform3DSystem reported $entityId: a replaced world matrix evicts it from its chunk. */
    public function memberMoved(int $entityId): void
    {
        $chunk = $this->memberChunk[$entityId] ?? null;
        if ($chunk === null) {
            return;
        }
        $transform = $this->world->tryGetComponent($entityId, Transform3D::class);
        if ($transform instanceof Transform3D && ($chunk->matrixOf[$entityId] ?? null) === $transform->worldMatrix) {
            return; // recomputed to the same instance: not a move
        }
        $this->detachMember($entityId);
        $this->dirty[$chunk->key] = true;
        if (++$chunk->evictions === 1) {
            \PHPolygon\Log\Log::engine(sprintf(
                'static chunk "%s" lost entity %d: its world matrix was replaced (it moved, or define() ran before the first Transform3DSystem update)',
                $chunk->key,
                $entityId,
            ));
        }
        $this->visibility->releaseMember($entityId);
    }

    /** Rebuilds the dirty chunks; the visibility service calls it before it classifies. */
    public function refresh(): void
    {
        if ($this->dirty === []) {
            return;
        }
        $dirty = $this->dirty;
        $this->dirty = [];
        foreach ($dirty as $key => $_) {
            $chunk = $this->byKey[$key] ?? null;
            if ($chunk !== null) {
                $this->build($chunk);
            }
        }
    }

    // --- Called by Renderer3DSystem ---

    /**
     * The cached camera-pass commands of a chunk handle (opaque and transparent draws, shared objects).
     *
     * @return list<object>
     */
    public function commands(int $handle): array
    {
        return $this->byHandle[$handle]->main ?? [];
    }

    /**
     * Batchable members of a chunk handle for the frame's cross-chunk batching, per key
     * (mesh|material|castShadows): the component of the first member and the matrices.
     *
     * @return array<string, array{0: MeshRenderer, 1: list<Mat4>}>
     */
    public function batches(int $handle): array
    {
        return $this->byHandle[$handle]->batches ?? [];
    }

    /**
     * The cached shadow-only commands of a chunk handle (casters outside the view).
     *
     * @return list<object>
     */
    public function shadowCommands(int $handle): array
    {
        return $this->byHandle[$handle]->shadow ?? [];
    }

    /**
     * Shadow-only, shadowless draws of the members whose layers meet $layerMask (a planar mirror).
     *
     * @return list<DrawMesh>
     */
    public function mirrorCommands(int $handle, int $layerMask): array
    {
        $chunk = $this->byHandle[$handle] ?? null;
        if ($chunk === null) {
            return [];
        }
        if (isset($chunk->mirror[$layerMask])) {
            return $chunk->mirror[$layerMask];
        }
        $out = [];
        foreach ($chunk->records as $r) {
            if ($r->hidden || ($r->layers & $layerMask) === 0) {
                continue;
            }
            $out[] = new DrawMesh($r->mesh, $r->material, $r->matrix, castShadows: false, params: $r->params, shadowOnly: true, layers: $r->layers);
        }

        return $chunk->mirror[$layerMask] = $out;
    }

    /**
     * Whether screen-size LOD drops the whole chunk: it is farther than $near from the camera and
     * even its largest member would project below $ratio from the nearest point of the chunk.
     */
    public function lodDrops(int $handle, Vec3 $camera, float $near, float $ratio): bool
    {
        $chunk = $this->byHandle[$handle] ?? null;
        $entry = $chunk === null ? null : $this->visibility->index()->entry($handle);
        if ($chunk === null || $entry === null || $entry['unbounded']) {
            return false;
        }
        $dx = $entry['x'] - $camera->x;
        $dy = $entry['y'] - $camera->y;
        $dz = $entry['z'] - $camera->z;
        $nearest = sqrt($dx * $dx + $dy * $dy + $dz * $dz) - $entry['radius'];

        return $nearest > $near && $chunk->maxRadius < $ratio * $nearest;
    }

    // --- internals ---

    private function detachMember(int $entityId): void
    {
        $chunk = $this->memberChunk[$entityId] ?? null;
        unset($this->memberChunk[$entityId]);
        if ($chunk !== null) {
            unset($chunk->members[$entityId], $chunk->matrixOf[$entityId]);
        }
    }

    /** Derives the chunk's records and index entry from the current component state of its members. */
    private function build(StaticChunk $chunk): void
    {
        $chunk->builds++;
        $chunk->records = [];
        $chunk->batches = [];
        $chunk->matrixOf = [];
        $chunk->mirror = [];
        $unbounded = false;
        $anyCast = false;
        $spheres = [];
        foreach ($chunk->members as $id) {
            if (!$this->world->isAlive($id)) {
                $this->detachMember($id);
                continue;
            }
            $transform = $this->world->tryGetComponent($id, Transform3D::class);
            $mesh = $this->world->tryGetComponent($id, MeshRenderer::class);
            if (!$transform instanceof Transform3D || !$mesh instanceof MeshRenderer) {
                continue;
            }
            $chunk->matrixOf[$id] = $transform->worldMatrix;
            if (!$mesh->visible || $this->world->isDormant($id)) {
                continue;
            }
            $material = MaterialRegistry::get($mesh->materialId);
            $sphere = MeshBounds::worldSphere($mesh->meshId, $transform->worldMatrix);
            if ($sphere === null) {
                $unbounded = true;
            } else {
                $spheres[] = $sphere;
            }
            $anyCast = $anyCast || $mesh->castShadows;
            $chunk->records[] = new StaticChunkRecord(
                mesh: $mesh->meshId,
                material: $mesh->materialId,
                matrix: $transform->worldMatrix,
                cast: $mesh->castShadows,
                params: $mesh->shaderParams,
                layers: $mesh->renderLayers,
                hidden: $mesh->hiddenFromMainCamera,
                gbuffer: $mesh->excludeFromGbuffer,
                batch: $mesh->batchable,
                batchTransparent: $mesh->batchTransparent,
                transparent: $material !== null && $material->alpha < 1.0,
                sphere: $sphere,
                component: $mesh,
            );
        }

        $chunk->main = $this->mainCommands($chunk);
        $chunk->shadow = $this->shadowRecords($chunk);

        $index = $this->visibility->index();
        if ($chunk->records === []) {
            $index->remove($chunk->handle);
            $chunk->maxRadius = 0.0;
            return;
        }
        if ($unbounded || $spheres === []) {
            $index->register($chunk->handle, 0.0, 0.0, 0.0, 0.0, unbounded: true, castsShadow: $anyCast, kind: EntryKind::Chunk);
            $chunk->maxRadius = 0.0;
            return;
        }
        $chunk->maxRadius = 0.0;
        foreach ($spheres as $s) {
            $chunk->maxRadius = max($chunk->maxRadius, $s['radius']);
        }
        [$cx, $cy, $cz, $radius] = self::enclosing($spheres);
        $index->register($chunk->handle, $cx, $cy, $cz, $radius, castsShadow: $anyCast, kind: EntryKind::Chunk);
    }

    /**
     * What the per-entity path would emit for the members, merged per chunk.
     *
     * @return list<object>
     */
    private function mainCommands(StaticChunk $chunk): array
    {
        $out = [];
        /** @var array<string, non-empty-list<StaticChunkRecord>> $groups */
        $groups = [];
        foreach ($chunk->records as $r) {
            if ($r->hidden) {
                $out[] = new DrawMesh($r->mesh, $r->material, $r->matrix, castShadows: $r->cast, params: $r->params, shadowOnly: true, layers: $r->layers);
                continue;
            }
            $batchable = $r->batch && (!$r->transparent || $r->batchTransparent) && !$r->gbuffer
                && $r->layers === RenderLayers::WORLD && $r->params === null;
            if (!$batchable) {
                $out[] = new DrawMesh($r->mesh, $r->material, $r->matrix, $r->gbuffer, null, $r->cast, $r->params, layers: $r->layers);
                continue;
            }
            $groupKey = $r->mesh . '|' . $r->material . '|' . ($r->cast ? '1' : '0');
            if (!$chunk->groupInstancing) {
                $chunk->batches[$groupKey][0] ??= $r->component;
                $chunk->batches[$groupKey][1][] = $r->matrix;
                continue;
            }
            $groups[$groupKey][] = $r;
        }
        foreach ($groups as $members) {
            $first = $members[0];
            if (count($members) === 1) {
                $out[] = new DrawMesh($first->mesh, $first->material, $first->matrix, castShadows: $first->cast);
                continue;
            }
            $out[] = $this->instanced($chunk, $members, $first->cast, $first->transparent, false);
        }

        return $out;
    }

    /**
     * Shadow-only records: every caster once, as the single shadow-only draws of the per-entity path; with
     * group instancing grouped per (mesh, material) where it repeats (those groups stay out of the
     * ray-traced scene, which reads the single draws).
     *
     * @return list<object>
     */
    private function shadowRecords(StaticChunk $chunk): array
    {
        $out = [];
        /** @var array<string, non-empty-list<StaticChunkRecord>> $groups */
        $groups = [];
        foreach ($chunk->records as $r) {
            if (!$r->cast) {
                continue;
            }
            if ($r->hidden || $r->layers !== RenderLayers::WORLD) {
                $out[] = new DrawMesh($r->mesh, $r->material, $r->matrix, castShadows: true, shadowOnly: true, layers: $r->layers);
                continue;
            }
            if (!$chunk->groupInstancing) {
                // The same single shadow-only draws as the per-entity path: the ray-traced scene reads them.
                $out[] = new DrawMesh($r->mesh, $r->material, $r->matrix, castShadows: true, shadowOnly: true, layers: $r->layers);
                continue;
            }
            $groups[$r->mesh . '|' . $r->material][] = $r;
        }
        foreach ($groups as $members) {
            $first = $members[0];
            if (count($members) === 1) {
                $out[] = new DrawMesh($first->mesh, $first->material, $first->matrix, castShadows: true, shadowOnly: true, layers: $first->layers);
                continue;
            }
            $out[] = $this->instanced($chunk, $members, true, false, true);
        }

        return $out;
    }

    /**
     * @param non-empty-list<StaticChunkRecord> $members
     */
    private function instanced(StaticChunk $chunk, array $members, bool $cast, bool $transparent, bool $shadowOnly): DrawMeshInstanced
    {
        $first = $members[0];
        $matrices = array_map(static fn (StaticChunkRecord $m): Mat4 => $m->matrix, $members);
        $radius = BatchBounds::meshRadius($first->mesh);
        $bounds = null;
        if ($radius !== null) {
            // The sphere around the origins of the instances, grown by the mesh's origin radius times
            // the largest axis scale, exactly what the renderer derives for a batch of CPU matrices.
            $points = [];
            foreach ($matrices as $m) {
                $t = $m->getTranslation();
                $points[] = ['cx' => $t->x, 'cy' => $t->y, 'cz' => $t->z, 'radius' => $radius * MeshBounds::maxAxisScale($m)];
            }
            [$bx, $by, $bz, $br] = self::enclosing($points);
            $bounds = new BatchBounds($bx, $by, $bz, $br);
        }
        $packed = '';
        if (!$transparent) {
            foreach ($matrices as $m) {
                $packed .= pack('g16', ...$m->toArray());
            }
        }

        return new DrawMeshInstanced(
            $first->mesh,
            $first->material,
            $transparent ? $matrices : [],
            instanceCount: count($matrices),
            packedMatrices: $packed,
            castShadows: $cast,
            bounds: $bounds ?? BatchBounds::unbounded(),
            shadowOnly: $shadowOnly,
            shadowStatic: $chunk->shadowStatic && $cast,
        );
    }

    /**
     * A sphere around spheres: the centre of their centres, grown until every one fits.
     *
     * @param non-empty-list<array{cx: float, cy: float, cz: float, radius: float}> $spheres
     * @return array{0: float, 1: float, 2: float, 3: float}
     */
    private static function enclosing(array $spheres): array
    {
        $n = max(1, count($spheres));
        $x = $y = $z = 0.0;
        foreach ($spheres as $s) {
            $x += $s['cx'];
            $y += $s['cy'];
            $z += $s['cz'];
        }
        $x /= $n;
        $y /= $n;
        $z /= $n;
        $radius = 0.0;
        foreach ($spheres as $s) {
            $dx = $s['cx'] - $x;
            $dy = $s['cy'] - $y;
            $dz = $s['cz'] - $z;
            $radius = max($radius, sqrt($dx * $dx + $dy * $dy + $dz * $dz) + $s['radius']);
        }

        return [$x, $y, $z, $radius];
    }
}
