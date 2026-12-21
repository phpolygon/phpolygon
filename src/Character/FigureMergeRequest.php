<?php

declare(strict_types=1);

namespace PHPolygon\Character;

use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Geometry\PackedMeshData;
use PHPolygon\Math\Mat4;

/**
 * A figure waiting to be fused: everything {@see FigureMerger} needs as plain data (packed source meshes, matrices,
 * group numbers), plus what the main thread keeps to read the answer (which material and which parts sit in which
 * group, the rest frames). Build it with {@see HumanoidLayout::mergeRequest()}; the kit meshes are looked up there,
 * so a worker never needs the mesh registry or the kit.
 */
final readonly class FigureMergeRequest
{
    /**
     * @param array{meshes: list<string>, placements: list<array{0: int, 1: int, 2: list<float>, 3?: array{0: float, 1: float}}>, groups: int} $payload
     * @param list<array{materialId: string, castShadows: bool, parts: list<string>}> $groups
     * @param list<FigurePart> $parts
     */
    private function __construct(
        private string $idPrefix,
        private array $payload,
        private array $groups,
        private array $parts,
    ) {}

    /**
     * @param list<FigurePart> $parts parts with a material, in layout order; their meshes must be registered
     * @throws \LogicException when a part names a mesh that is not registered
     */
    public static function of(string $idPrefix, array $parts, ?PaletteBinding $palette = null): self
    {
        $meshes = [];
        $meshIndex = [];
        $groupIndex = [];
        /** @var list<array{string, bool}> $groupKeys material id and shadow flag per group */
        $groupKeys = [];
        /** @var list<list<string>> $groupParts */
        $groupParts = [];
        /** @var list<array{0: int, 1: int, 2: list<float>, 3?: array{0: float, 1: float}}> $placements */
        $placements = [];
        foreach ($parts as $part) {
            if ($part->materialId === '') {
                throw new \InvalidArgumentException("FigureMergeRequest: part '{$part->name}' has no material.");
            }
            if (!isset($meshIndex[$part->meshId])) {
                $source = MeshRegistry::get($part->meshId)
                    ?? throw new \LogicException("FigureMergeRequest: mesh '{$part->meshId}' is not registered.");
                $meshIndex[$part->meshId] = count($meshes);
                $meshes[] = PackedMeshData::fromMeshData($source->withoutUnusedTail())->pack();
            }
            // One mesh per material; a part that must not cast a shadow cannot share a mesh with one that does.
            $inPalette = $palette !== null && $palette->palette->has($part->materialId);
            $materialId = $inPalette ? $palette->materialId : $part->materialId;
            $key = $materialId . "\0" . ($inPalette && $palette->unifyShadows ? '*' : ($part->castShadows ? '1' : '0'));
            if (!isset($groupIndex[$key])) {
                $groupIndex[$key] = count($groupKeys);
                $groupKeys[] = [$materialId, $part->castShadows];
                $groupParts[] = [];
            } elseif ($part->castShadows) {
                // A unified group casts when any of its parts does.
                $groupKeys[$groupIndex[$key]] = [$materialId, true];
            }
            $g = $groupIndex[$key];
            $groupParts[$g][] = $part->name;
            $placement = [$g, $meshIndex[$part->meshId], array_values(Mat4::trs($part->position, $part->rotation, $part->scale)->toArray())];
            if ($inPalette) {
                $placement[3] = $palette->palette->uv($part->materialId);
            }
            $placements[] = $placement;
        }

        /** @var list<array{materialId: string, castShadows: bool, parts: list<string>}> $groups */
        $groups = [];
        foreach ($groupKeys as $g => [$materialId, $castShadows]) {
            $groups[] = ['materialId' => $materialId, 'castShadows' => $castShadows, 'parts' => $groupParts[$g]];
        }

        return new self($idPrefix, ['meshes' => $meshes, 'placements' => $placements, 'groups' => count($groups)], $groups, $parts);
    }

    /**
     * The job's input: scalars, strings and arrays of those, safe to hand to a worker thread
     * (`AsyncJobPool` handler `PHPolygon\Character\FigureMerger::job`).
     *
     * @return array{meshes: list<string>, placements: list<array{0: int, 1: int, 2: list<float>, 3?: array{0: float, 1: float}}>, groups: int}
     */
    public function payload(): array
    {
        return $this->payload;
    }

    /** Merge on this thread. */
    public function run(): MergedFigure
    {
        return $this->finish(FigureMerger::merge($this->payload));
    }

    /**
     * Read the answer of {@see FigureMerger::job()} (or {@see FigureMerger::merge()}).
     *
     * @param list<string> $packed one packed mesh per group, in group order
     */
    public function finish(array $packed): MergedFigure
    {
        if (count($packed) !== count($this->groups)) {
            throw new \InvalidArgumentException('FigureMergeRequest: expected ' . count($this->groups) . ' meshes, got ' . count($packed) . '.');
        }
        $groups = [];
        foreach ($this->groups as $i => $g) {
            $groups[] = MergedFigureGroup::fromPacked($this->idPrefix, $g['materialId'], $g['castShadows'], $g['parts'], $packed[$i]);
        }
        $frames = [];
        foreach ($this->parts as $part) {
            $frames[$part->name] = $part;
        }

        return new MergedFigure($groups, $frames);
    }
}
