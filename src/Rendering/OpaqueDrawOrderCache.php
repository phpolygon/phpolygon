<?php

declare(strict_types=1);

namespace PHPolygon\Rendering;

use PHPolygon\Rendering\Command\DrawMesh;
use PHPolygon\Rendering\Command\DrawMeshInstanced;

/**
 * {@see OpaqueDrawOrder::sort()} with the per-material answers kept between frames. The result is the same tuples in
 * the same order, holding THIS frame's command objects; `PHPOLYGON_PERF_ORDER_CACHE=0` makes the renderer call the
 * plain sort again.
 *
 * What lives across frames: per material id "opaque? reactive? which program run? numeric?" (the plain sort asks the
 * registries for it once per material and frame), until MaterialRegistry, ShaderProfiles, ProcModeRegistry or the
 * shader variants change (their version counters), and per mesh id "numeric?".
 *
 * What does not: the order itself. A camera that walks changes the visible set nearly every frame (measured with
 * benchmarks/order-cache-walk.php: a stored permutation hit 0 to 28 % of the frames, and a miss then cost more than the
 * plain sort), so the key sequence is rebuilt and sorted each frame, as in the plain sort.
 */
final class OpaqueDrawOrderCache
{
    /** Registry versions the memo was built under. */
    private string $environment = '';

    /** @var array<string, array{0: Material|false, 1: bool, 2: string, 3: bool}> material id => opaque material or false, reactive, program key prefix, numeric id */
    private array $materialMemo = [];

    /** @var array<string, bool> mesh id => numeric */
    private array $numericMeshes = [];

    private bool $variants = false;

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
        $memo = &$this->materialMemo;
        $opaque = [];
        $keys = [];
        $numeric = false;
        foreach ($commands as $cmd) {
            if (!$cmd instanceof DrawMesh && !$cmd instanceof DrawMeshInstanced) {
                continue;
            }
            $materialId = $cmd->materialId;
            $info = $memo[$materialId] ?? $this->resolveMaterial($materialId);
            $material = $info[0];
            if ($material === false) {
                continue;
            }
            if ($motion && $info[1]) {
                $reactive = true;
            }
            $meshId = $cmd->meshId;
            $moved = $motion && $cmd instanceof DrawMesh && $cmd->prevModelMatrix !== null ? 1 : 0;
            $keys[] = $variants ? "{$info[2]}\0{$materialId}\0{$meshId}\0{$moved}" : "{$materialId}\0{$meshId}\0{$moved}";
            $opaque[] = [$materialId, $meshId, $cmd, $material, $moved];
            $numeric = $numeric || $info[3] || ($this->numericMeshes[$meshId] ??= is_numeric($meshId));
        }

        if ($numeric) {
            // <=> compares two numeric strings by value, not by bytes: the comparator sort of the plain path.
            usort($opaque, static fn (array $a, array $b): int => ($a[0] <=> $b[0]) ?: ($a[1] <=> $b[1]) ?: ($a[4] <=> $b[4]));

            return $opaque;
        }

        asort($keys, SORT_STRING);
        $sorted = [];
        foreach ($keys as $i => $_) {
            $sorted[] = $opaque[$i];
        }

        return $sorted;
    }

    /** Forget everything (a test, or a renderer that is told its registries were rebuilt). */
    public function reset(): void
    {
        $this->environment = '';
        $this->materialMemo = [];
        $this->numericMeshes = [];
    }

    private function syncEnvironment(): void
    {
        $profiles = ShaderProfiles::names() !== [];
        $variants = ProcModeShaderRegistry::hasVariants() || $profiles;
        $environment = MaterialRegistry::version() . ':' . ShaderProfiles::version() . ':' . ProcModeRegistry::version()
            . ':' . ProcModeShaderRegistry::variantsVersion() . ($variants ? 'v' : 'p');
        if ($environment !== $this->environment || count($this->numericMeshes) > 8192) {
            $this->environment = $environment;
            $this->materialMemo = [];
            $this->numericMeshes = [];
        }
        $this->variants = $variants;
    }

    /** @return array{0: Material|false, 1: bool, 2: string, 3: bool} */
    private function resolveMaterial(string $materialId): array
    {
        $found = MaterialRegistry::get($materialId);
        if ($found === null || $found->alpha < 1.0) {
            return $this->materialMemo[$materialId] = [false, false, '', false];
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

        return $this->materialMemo[$materialId] = [$found, $found->reactive > 0.0, $program, is_numeric($materialId)];
    }
}
