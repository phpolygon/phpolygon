<?php

declare(strict_types=1);

namespace PHPolygon\Rendering;

use PHPolygon\Rendering\Command\DrawMesh;
use PHPolygon\Rendering\Command\DrawMeshInstanced;

/**
 * {@see OpaqueDrawOrder::sort()} with what does not change from frame to frame kept between frames. The result is
 * the same tuples in the same order, holding THIS frame's command objects (a command is rebuilt every frame, only
 * what it keys on is reused); `PHPOLYGON_PERF_ORDER_CACHE=0` makes the renderer call the plain sort again.
 *
 * Two layers:
 *  - per material id, the answer to "opaque? reactive? which program run? cut-out?" (what the plain sort asks the
 *    registries for once per material and frame). It lives until MaterialRegistry, ShaderProfiles, ProcModeRegistry
 *    or the shader variants change (their version counters).
 *  - the sorted order itself, as indexes into the frame's opaque draws. A moving camera changes the visible set
 *    only now and then (a cell boundary, a batch entering the view), so most frames list the same
 *    (material, mesh, moved) sequence as the one before and take the stored permutation without building and sorting
 *    the keys. The check compares the sequence draw by draw while the tuples are collected, so a frame that differs
 *    anywhere falls back to the full sort and stores the new order.
 *
 * Not cached on purpose: the tuples (they hold this frame's commands and their matrices).
 */
final class OpaqueDrawOrderCache
{
    /** Registry versions the memo was built under. */
    private string $environment = '';

    /** @var array<string, array{0: Material|false, 1: bool, 2: string}> material id => opaque material or false, reactive, program key */
    private array $materialMemo = [];

    /** @var array<string, bool> id => numeric, memoised for the lifetime of the memo */
    private array $numericIds = [];

    private bool $variants = false;
    private bool $motionOfOrder = false;

    /** @var list<string> the last frame's opaque draws in command order: material ids */
    private array $lastMaterials = [];
    /** @var list<string> mesh ids */
    private array $lastMeshes = [];
    /** @var list<int> moved flags */
    private array $lastMoved = [];
    /** @var list<int> indexes into the opaque draws, sorted */
    private array $lastOrder = [];
    private bool $orderValid = false;

    private int $hits = 0;
    private int $misses = 0;

    /**
     * @param list<object> $commands the frame's command list
     * @param bool $motion see {@see OpaqueDrawOrder::sort()}
     * @param bool $reactive see {@see OpaqueDrawOrder::sort()}
     * @param-out bool $reactive
     * @return list<array{0: string, 1: string, 2: DrawMesh|DrawMeshInstanced, 3: Material, 4: int}>
     */
    public function sort(array $commands, bool $motion, ?bool &$reactive = null): array
    {
        $this->syncEnvironment();
        $reactive = false;
        $variants = $this->variants;
        $matches = $this->orderValid && $motion === $this->motionOfOrder;
        $lastMaterials = $this->lastMaterials;
        $lastMeshes = $this->lastMeshes;
        $lastMoved = $this->lastMoved;
        $opaque = [];
        $materials = [];
        $meshes = [];
        $moves = [];
        $n = 0;
        foreach ($commands as $cmd) {
            if (!$cmd instanceof DrawMesh && !$cmd instanceof DrawMeshInstanced) {
                continue;
            }
            $materialId = $cmd->materialId;
            $info = $this->materialMemo[$materialId] ?? $this->resolveMaterial($materialId);
            $material = $info[0];
            if ($material === false) {
                continue;
            }
            if ($motion && $info[1]) {
                $reactive = true;
            }
            $meshId = $cmd->meshId;
            $moved = $motion && $cmd instanceof DrawMesh && $cmd->prevModelMatrix !== null ? 1 : 0;
            $opaque[] = [$materialId, $meshId, $cmd, $material, $moved];
            $materials[] = $materialId;
            $meshes[] = $meshId;
            $moves[] = $moved;
            if ($matches) {
                $matches = ($lastMaterials[$n] ?? null) === $materialId && ($lastMeshes[$n] ?? null) === $meshId && ($lastMoved[$n] ?? null) === $moved;
            }
            $n++;
        }

        if ($matches && $n === count($lastMaterials)) {
            $this->hits++;
            $sorted = [];
            foreach ($this->lastOrder as $i) {
                $sorted[] = $opaque[$i];
            }

            return $sorted;
        }
        $this->misses++;

        $keys = [];
        $numeric = false;
        foreach ($opaque as $i => [$materialId, $meshId]) {
            $key = $materialId . "\0" . $meshId . "\0" . $moves[$i];
            if ($variants) {
                $key = $this->materialMemo[$materialId][2] . "\0" . $key;
            }
            $keys[$i] = $key;
            $numeric = $numeric || ($this->numericIds[$materialId] ??= is_numeric($materialId)) || ($this->numericIds[$meshId] ??= is_numeric($meshId));
        }

        if ($numeric) {
            // The comparator sort of the plain path: <=> compares two numeric strings by value, not by bytes.
            $indexes = array_keys($opaque);
            usort($indexes, static fn (int $a, int $b): int => ($opaque[$a][0] <=> $opaque[$b][0]) ?: ($opaque[$a][1] <=> $opaque[$b][1]) ?: ($opaque[$a][4] <=> $opaque[$b][4]));
            $order = $indexes;
        } else {
            asort($keys, SORT_STRING);
            $order = array_keys($keys);
        }

        $sorted = [];
        foreach ($order as $i) {
            $sorted[] = $opaque[$i];
        }
        $this->lastMaterials = $materials;
        $this->lastMeshes = $meshes;
        $this->lastMoved = $moves;
        $this->lastOrder = $order;
        $this->motionOfOrder = $motion;
        $this->orderValid = true;

        return $sorted;
    }

    /** @return array{hits: int, misses: int} frames that took the stored order, frames that sorted */
    public function stats(): array
    {
        return ['hits' => $this->hits, 'misses' => $this->misses];
    }

    /** Forget everything (a test, or a renderer that is told its registries were rebuilt). */
    public function reset(): void
    {
        $this->environment = '';
        $this->materialMemo = [];
        $this->numericIds = [];
        $this->orderValid = false;
    }

    private function syncEnvironment(): void
    {
        $profiles = ShaderProfiles::names() !== [];
        $variants = ProcModeShaderRegistry::hasVariants() || $profiles;
        $environment = MaterialRegistry::version() . ':' . ShaderProfiles::version() . ':' . ProcModeRegistry::version()
            . ':' . ProcModeShaderRegistry::variantsVersion() . ($variants ? 'v' : 'p');
        if ($environment !== $this->environment) {
            $this->environment = $environment;
            $this->materialMemo = [];
            $this->numericIds = [];
            $this->orderValid = false;
        }
        $this->variants = $variants;
    }

    /** @return array{0: Material|false, 1: bool, 2: string} */
    private function resolveMaterial(string $materialId): array
    {
        $found = MaterialRegistry::get($materialId);
        if ($found === null || $found->alpha < 1.0) {
            return $this->materialMemo[$materialId] = [false, false, ''];
        }
        $program = '';
        if ($this->variants) {
            $profiles = ShaderProfiles::names() !== [];
            $program = ProcModeShaderRegistry::sortVariantOf(ProcModeRegistry::resolve($materialId));
            // Shader profiles and cut-out twins are programs of their own too.
            if ($program === ProcModeShaderRegistry::BASE_VARIANT && $profiles) {
                $program = 'profile:' . (ShaderProfiles::profileOf($materialId, $found) ?? '');
            }
            if (VioRenderer3D::needsCutout($found)) {
                $program .= '+cutout';
            }
        }

        return $this->materialMemo[$materialId] = [$found, $found->reactive > 0.0, $program];
    }
}
