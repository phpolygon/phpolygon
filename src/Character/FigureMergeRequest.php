<?php

declare(strict_types=1);

namespace PHPolygon\Character;

use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Geometry\PackedMeshData;
use PHPolygon\Math\Mat4;

/**
 * A figure waiting to be fused: everything {@see FigureMerger} needs as plain data (packed source meshes, matrices,
 * group numbers, with a skin the joint weights per placement), plus what the main thread keeps to read the answer
 * (which material and which parts sit in which group, the rest frames, the skeleton). Build it with
 * {@see HumanoidLayout::mergeRequest()}; the kit meshes are looked up there, so a worker never needs the mesh
 * registry or the kit. {@see HumanoidLayout::mergeRequestPacked()} builds it without touching the registry at all.
 */
final readonly class FigureMergeRequest
{
    /**
     * @param array{meshes: list<string>, placements: list<array{0: int, 1: int, 2: list<float>, 3?: array{0: float, 1: float}}>, groups: int, skin?: list<list<array{0: int, 1: float}>>, softSkin?: array<int, array{0: int, 1: list<list<float|int>>}>} $payload
     * @param list<array{materialId: string, castShadows: bool, parts: list<string>}> $groups
     * @param list<FigurePart> $parts
     */
    private function __construct(
        private string $idPrefix,
        private array $payload,
        private array $groups,
        private array $parts,
        private ?FigureSkin $skin = null,
    ) {}

    /**
     * @param list<FigurePart> $parts parts with a material, in layout order; their meshes must be registered
     * @param ?FigureSkin $skin bind every part to its joints ({@see HumanoidRig}): the answer then carries skin streams
     * @throws \LogicException when a part names a mesh that is not registered
     */
    public static function of(string $idPrefix, array $parts, ?PaletteBinding $palette = null, ?FigureSkin $skin = null): self
    {
        $packed = [];
        foreach ($parts as $part) {
            if (!isset($packed[$part->meshId])) {
                $source = MeshRegistry::get($part->meshId)
                    ?? throw new \LogicException("FigureMergeRequest: mesh '{$part->meshId}' is not registered.");
                $packed[$part->meshId] = PackedMeshData::fromMeshData($source->withoutUnusedTail())->pack();
            }
        }

        return self::ofPacked($idPrefix, $parts, $packed, $palette, $skin);
    }

    /**
     * {@see of()} from meshes that are already packed: touches no registry, so it runs on a worker thread without
     * building or registering anything there (`HumanoidKit::packedMeshes()` on the main thread, once).
     *
     * @param list<FigurePart> $parts parts with a material, in layout order
     * @param array<string, string> $packedMeshes mesh id => {@see PackedMeshData::pack()} string
     * @throws \LogicException when a part names a mesh that is not in $packedMeshes
     */
    public static function ofPacked(string $idPrefix, array $parts, array $packedMeshes, ?PaletteBinding $palette = null, ?FigureSkin $skin = null): self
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
        /** @var list<list<array{0: int, 1: float}>> $influences */
        $influences = [];
        /** @var array<int, array{0: int, 1: list<list<float|int>>}> $softSkin placement index => start joint and links */
        $softSkin = [];
        foreach ($parts as $part) {
            if ($part->materialId === '') {
                throw new \InvalidArgumentException("FigureMergeRequest: part '{$part->name}' has no material.");
            }
            if (!isset($meshIndex[$part->meshId])) {
                $meshIndex[$part->meshId] = count($meshes);
                $meshes[] = $packedMeshes[$part->meshId]
                    ?? throw new \LogicException("FigureMergeRequest: mesh '{$part->meshId}' is not registered.");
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
            if ($skin !== null) {
                // A part with links gets its weights per vertex in the merger: its rigid slot stays empty here.
                $table = $skin->table($part->name);
                if ($table !== null) {
                    $softSkin[count($influences)] = $table;
                    $influences[] = [];
                } else {
                    $influences[] = $skin->influences($part->name);
                }
            }
        }

        /** @var list<array{materialId: string, castShadows: bool, parts: list<string>}> $groups */
        $groups = [];
        foreach ($groupKeys as $g => [$materialId, $castShadows]) {
            $groups[] = ['materialId' => $materialId, 'castShadows' => $castShadows, 'parts' => $groupParts[$g]];
        }
        $payload = ['meshes' => $meshes, 'placements' => $placements, 'groups' => count($groups)];
        if ($skin !== null) {
            $payload['skin'] = $influences;
            if ($softSkin !== []) {
                $payload['softSkin'] = $softSkin;
            }
        }

        return new self($idPrefix, $payload, $groups, $parts, $skin);
    }

    /**
     * The job's input: scalars, strings and arrays of those, safe to hand to a worker thread
     * (`AsyncJobPool` handler `PHPolygon\Character\FigureMerger::job`).
     *
     * @return array{meshes: list<string>, placements: list<array{0: int, 1: int, 2: list<float>, 3?: array{0: float, 1: float}}>, groups: int, skin?: list<list<array{0: int, 1: float}>>, softSkin?: array<int, array{0: int, 1: list<list<float|int>>}>}
     */
    public function payload(): array
    {
        return $this->payload;
    }

    /** True when the answer carries skin streams ({@see HumanoidLayout::merged()} with `skinned: true`). */
    public function isSkinned(): bool
    {
        return $this->skin !== null;
    }

    /** Merge on this thread. */
    public function run(): MergedFigure
    {
        return $this->finish($this->skin !== null ? FigureMerger::mergeSkinned($this->payload) : FigureMerger::merge($this->payload));
    }

    /**
     * Read the answer of {@see FigureMerger::job()} (or {@see FigureMerger::merge()} / {@see FigureMerger::mergeSkinned()}).
     *
     * @param list<string>|list<array{0: string, 1: string, 2: string}> $packed per group, in group order: the packed
     *        mesh, for a skinned request the mesh, the joint bytes and the weight bytes
     */
    public function finish(array $packed): MergedFigure
    {
        if (count($packed) !== count($this->groups)) {
            throw new \InvalidArgumentException('FigureMergeRequest: expected ' . count($this->groups) . ' meshes, got ' . count($packed) . '.');
        }
        $groups = [];
        foreach ($this->groups as $i => $g) {
            $answer = $packed[$i];
            if ($this->skin !== null) {
                if (!is_array($answer)) {
                    throw new \InvalidArgumentException('FigureMergeRequest: a skinned request needs skinned answers (FigureMerger::mergeSkinned).');
                }
                $groups[] = MergedFigureGroup::fromSkinned($this->idPrefix, $g['materialId'], $g['castShadows'], $g['parts'], $answer[0], $answer[1], $answer[2], $this->skin);
                continue;
            }
            if (!is_string($answer)) {
                throw new \InvalidArgumentException('FigureMergeRequest: an unskinned request takes one packed mesh per group.');
            }
            $groups[] = MergedFigureGroup::fromPacked($this->idPrefix, $g['materialId'], $g['castShadows'], $g['parts'], $answer);
        }
        $frames = [];
        foreach ($this->parts as $part) {
            $frames[$part->name] = $part;
        }

        return new MergedFigure($groups, $frames, $this->skin);
    }
}
