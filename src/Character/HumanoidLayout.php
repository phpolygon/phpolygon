<?php

declare(strict_types=1);

namespace PHPolygon\Character;

use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;

/**
 * The standing part layout of a figure: which kit mesh sits where, under which
 * name and role. Parts are a flat list (no bone hierarchy), so instanced
 * collectors can draw them with one level of parenting.
 *
 * Part order and names are stable: the optional ground part, Torso, Hip, Neck,
 * Head, Hair, Eyes, Pupils, Glints, Brows, Nose, Mouth, Cap, then per side i
 * (0 = at -X, the figure's own right; 1 = at +X) Deltoid_i, Leg_i, Shin_i,
 * Foot_i, Arm_i, Forearm_i, Hand_i. A naked kit keeps names and order and only
 * gives the garment parts the role {@see FigurePart::SKIN}; a coarse
 * {@see HumanoidDetail} without a face leaves out Eyes to Mouth.
 *
 * The rest pose can be fused into a few meshes, one per material: {@see merged()}.
 */
final class HumanoidLayout
{
    /** Parts on the head: they turn with it, also when it leads the body. */
    public const array HEAD_PARTS = ['Head', 'Hair', 'Eyes', 'Pupils', 'Glints', 'Brows', 'Nose', 'Mouth', 'Cap'];

    /** Parts above the hips that lean with the upper body ({@see HaulRig}); the arms are posed by their own joints. */
    public const array UPPER_BODY_PARTS = ['Torso', 'Neck', ...self::HEAD_PARTS, 'Deltoid_0', 'Deltoid_1'];

    /** Face parts lie inside the head's silhouette, their shadow adds nothing. */
    private const array NO_SHADOW = ['Eyes', 'Pupils', 'Glints', 'Brows', 'Nose', 'Mouth'];

    /** Roles a naked body turns into skin. */
    private const array GARMENT_ROLES = [FigurePart::CHEST, FigurePart::PANTS, FigurePart::SHIRT, FigurePart::SHOE];

    /** [name, kit part, role] of the parts that share the head frame. */
    private const array HEAD_FRAME_PARTS = [
        ['Hair', HumanoidKit::HAIR, FigurePart::HAIR],
        ['Eyes', HumanoidKit::EYE, FigurePart::EYE_WHITE],
        ['Pupils', HumanoidKit::PUPIL, FigurePart::PUPIL],
        ['Glints', HumanoidKit::EYE_GLINT, FigurePart::GLINT],
        ['Brows', HumanoidKit::BROW, FigurePart::HAIR],
        ['Nose', HumanoidKit::NOSE, FigurePart::SKIN],
        ['Mouth', HumanoidKit::MOUTH, FigurePart::MOUTH],
        ['Cap', HumanoidKit::CAP, FigurePart::HAT],
    ];

    /**
     * @param ?FigurePart $groundPart A part listed first, e.g. a contact shadow
     *        (role {@see FigurePart::GROUND}); its mesh comes from the game.
     */
    public function __construct(
        public readonly HumanoidKit $kit,
        public readonly ?FigurePart $groundPart = null,
    ) {}

    public static function castsShadow(string $part): bool
    {
        return !in_array($part, self::NO_SHADOW, true);
    }

    /** Entity name of one part of the figure "$figure". */
    public static function partName(string $figure, string $part): string
    {
        return "{$figure}_{$part}";
    }

    /** The arm's abduction for one side (-1 / +1 = sign of X): the hand swings away from the hip. */
    public function armBase(int $side): Quaternion
    {
        return $this->kit->spec->stance->armBase($side);
    }

    /**
     * An arm pose for one side: the rest abduction, the upper arm swung forward
     * (+Z) by $pitch and the elbow bent forward by $elbowBend (default: rest).
     *
     * @return array{0: Quaternion, 1: Quaternion} upper arm, forearm
     */
    public function armPose(int $side, float $pitch = 0.0, ?float $elbowBend = null): array
    {
        $elbowBend ??= $this->kit->spec->stance->elbowRest;
        $xAxis = new Vec3(1.0, 0.0, 0.0);
        $upper = $this->armBase($side)->multiply(Quaternion::fromAxisAngle($xAxis, -$pitch));

        return [$upper, $upper->multiply(Quaternion::fromAxisAngle($xAxis, -$elbowBend))];
    }

    /**
     * The arm of one side (-1 / +1 = sign of X) reaching for a grip with the hand's centre, from the rest shoulder.
     * Use it to check that a load's grips are within reach (`reach` <= 1).
     *
     * @return array{upper: Quaternion, lower: Quaternion, elbow: Vec3, hand: Vec3, reach: float} see
     *         {@see HaulRig::armReach()}
     */
    public function armReach(int $side, Vec3 $grip, ?Vec3 $elbowPole = null): array
    {
        $d = $this->kit->spec->body;
        $pole = $elbowPole ?? new Vec3(0.25, -0.15, -1.0);

        return HaulRig::armReach($d, new Vec3($side * $d->armSpacing, $d->shoulderY, 0.0), $grip, new Vec3($side * $pole->x, $pole->y, $pole->z));
    }

    /**
     * Every part without materials (registers missing kit meshes; with `$registerMeshes` false only the ids are
     * named, nothing is built or registered). $armPitch and $elbowBend pose both arms ({@see armPose()}).
     *
     * @return list<FigurePart>
     */
    public function geometry(float $armPitch = 0.0, ?float $elbowBend = null, bool $registerMeshes = true): array
    {
        $kit = $this->kit;
        $id = $registerMeshes ? $kit->id(...) : $kit->meshId(...);
        $sided = $registerMeshes ? $kit->sided(...) : static fn (string $part, int $side): string => $kit->meshId(HumanoidKit::sidedPart($part, $side));
        $d = $kit->spec->body;
        $one = new Vec3(1.0, 1.0, 1.0);
        $identity = Quaternion::identity();
        $hipJointY = $d->hipHeight();
        $shoulderY = $d->shoulderY;
        $arm = $id(HumanoidKit::UPPER_ARM);
        $fore = $id(HumanoidKit::FOREARM);
        $headPos = new Vec3(0.0, $shoulderY + $kit->spec->head->centerAboveShoulder, 0.0);

        // A naked body wears nothing: what is cloth in the clothed look is skin here.
        $naked = $kit->spec->naked;
        $face = $kit->spec->detail->face;
        $part = static fn (string $name, Vec3 $pos, string $mesh, string $role, ?Quaternion $rot = null): FigurePart
            => new FigurePart($name, $pos, $rot ?? $identity, $one, $mesh, $naked && in_array($role, self::GARMENT_ROLES, true) ? FigurePart::SKIN : $role, self::castsShadow($name));

        $parts = $this->groundPart !== null ? [$this->groundPart] : [];
        $parts[] = $part('Torso', new Vec3(0.0, $d->torsoY, 0.0), $id(HumanoidKit::TORSO), FigurePart::CHEST);
        $parts[] = $part('Hip', new Vec3(0.0, $d->pelvisY, 0.0), $id(HumanoidKit::PELVIS), FigurePart::PANTS);
        $parts[] = $part('Neck', new Vec3(0.0, $d->neckY, 0.0), $id(HumanoidKit::NECK), FigurePart::SKIN);
        $parts[] = $part('Head', $headPos, $id(HumanoidKit::HEAD), FigurePart::SKIN);
        foreach (self::HEAD_FRAME_PARTS as [$name, $kitPart, $role]) {
            if (!$face && in_array($name, self::NO_SHADOW, true)) {
                continue;
            }
            $parts[] = $part($name, $headPos, $id($kitPart), $role);
        }

        // Mirrored limbs, each side with its own sided mesh.
        foreach ([-1, 1] as $i => $side) {
            $lx = $side * $d->legSpacing;
            $ax = $side * $d->armSpacing;
            $thigh = $sided(HumanoidKit::THIGH, $side);
            $calf = $sided(HumanoidKit::CALF, $side);
            $foot = $sided(HumanoidKit::FOOT, $side);
            $hand = $sided(HumanoidKit::HAND, $side);
            $parts[] = $part("Deltoid_{$i}", new Vec3($ax, $shoulderY, 0.0), $sided(HumanoidKit::DELTOID, $side), FigurePart::SHIRT);
            $parts[] = $part("Leg_{$i}", new Vec3($lx, $hipJointY, 0.0), $thigh, FigurePart::PANTS);
            $parts[] = $part("Shin_{$i}", new Vec3($lx, $hipJointY - $d->thighLength, 0.0), $calf, FigurePart::PANTS);
            $parts[] = $part("Foot_{$i}", new Vec3($lx, $hipJointY - $d->thighLength - $d->calfLength - $d->footDrop(), $d->footForward), $foot, FigurePart::SHOE);
            [$upperQ, $lowerQ] = $this->armPose($side, $armPitch, $elbowBend);
            $shoulder = new Vec3($ax, $shoulderY, 0.0);
            $elbow = $shoulder->add($upperQ->rotateVec3(new Vec3(0.0, -$d->upperArmLength, 0.0)));
            $handPos = $elbow->add($lowerQ->rotateVec3(new Vec3(0.0, -$d->forearmLength - $d->handDrop(), 0.0)));
            $parts[] = $part("Arm_{$i}", $shoulder, $arm, FigurePart::SHIRT, $upperQ);
            $parts[] = $part("Forearm_{$i}", $elbow, $fore, FigurePart::SKIN, $lowerQ);
            $parts[] = $part("Hand_{$i}", $handPos, $hand, FigurePart::SKIN, $lowerQ);
        }

        return $parts;
    }

    /**
     * The parts a figure wears, with materials. A part whose role has no entry is
     * left out (no cap, no ground part). Skin forearms and hands take the material of
     * {@see FigurePart::FOREARM} / {@see FigurePart::HAND} when the caller gives one (sleeves, gloves).
     *
     * @param array<string, string> $materials role => material id
     * @return list<FigurePart>
     */
    public function parts(array $materials, float $armPitch = 0.0, ?float $elbowBend = null, bool $registerMeshes = true): array
    {
        $parts = [];
        foreach ($this->geometry($armPitch, $elbowBend, $registerMeshes) as $part) {
            $material = ($part->role === FigurePart::SKIN ? $materials[self::limbRole($part->name)] ?? null : null) ?? $materials[$part->role] ?? null;
            if ($material !== null) {
                $parts[] = $part->withMaterial($material);
            }
        }

        return $parts;
    }

    /** The override role of a skin part: forearms and hands have one, everything else none (an unmatched key). */
    private static function limbRole(string $name): string
    {
        return match (true) {
            str_starts_with($name, 'Forearm_') => FigurePart::FOREARM,
            str_starts_with($name, 'Hand_') => FigurePart::HAND,
            default => '',
        };
    }

    /**
     * The rest pose as a merge job: the parts of {@see parts()} (the ground part is left out, it stays an entity of
     * its own), their kit meshes resolved NOW on this thread (so authored assets win) and packed into plain data.
     * Run it inline ({@see FigureMergeRequest::run()}) or hand {@see FigureMergeRequest::payload()} to a worker
     * (`FigureMerger::job`) and give the result to {@see FigureMergeRequest::finish()}.
     *
     * With `$skinned` every part is bound to its joint of {@see HumanoidRig} (rigid, shoulder caps shared with the
     * chest) and the answer is a skinned figure; that needs the rest pose of the spec, so `$armPitch` must be 0 and
     * `$elbowBend` null.
     *
     * @param array<string, string> $materials role => material id; roles that share a material share a mesh
     * @throws \InvalidArgumentException for a skinned request with a posed arm
     */
    public function mergeRequest(array $materials, float $armPitch = 0.0, ?float $elbowBend = null, ?PaletteBinding $palette = null, bool $skinned = false, string $weights = HumanoidSoftWeights::RIGID, bool $fingers = false): FigureMergeRequest
    {
        return FigureMergeRequest::of($this->kit->idPrefix(), $this->mergeParts($materials, $armPitch, $elbowBend, true, $skinned), $palette, $skinned ? FigureSkin::forSpec($this->kit->spec, $weights, $fingers) : self::needsSkin($weights, $fingers));
    }

    /**
     * {@see mergeRequest()} that touches no mesh registry: the kit meshes come packed
     * ({@see HumanoidKit::packedMeshes()}, built once on the main thread), nothing is built or registered here. Safe
     * on a worker thread that can rebuild the layout (a {@see HumanoidSpec} is plain data; a kit with
     * {@see HumanoidKit::withPart()} closures is not, build those requests on the main thread).
     *
     * @param array<string, string> $materials role => material id
     * @param array<string, string> $packedMeshes mesh id => packed string, see {@see HumanoidKit::packedMeshes()}
     */
    public function mergeRequestPacked(array $materials, array $packedMeshes, float $armPitch = 0.0, ?float $elbowBend = null, ?PaletteBinding $palette = null, bool $skinned = false, string $weights = HumanoidSoftWeights::RIGID, bool $fingers = false): FigureMergeRequest
    {
        return FigureMergeRequest::ofPacked($this->kit->idPrefix(), $this->mergeParts($materials, $armPitch, $elbowBend, false, $skinned), $packedMeshes, $palette, $skinned ? FigureSkin::forSpec($this->kit->spec, $weights, $fingers) : self::needsSkin($weights, $fingers));
    }

    /** Weights and fingers are a skinned figure's: asking for them without `skinned` is a mistake, not a silent no-op. */
    private static function needsSkin(string $weights, bool $fingers): null
    {
        if ($weights !== HumanoidSoftWeights::RIGID || $fingers) {
            throw new \InvalidArgumentException('HumanoidLayout: soft weights and fingers belong to a skinned figure (skinned: true).');
        }

        return null;
    }

    /**
     * @param array<string, string> $materials
     * @return list<FigurePart>
     */
    private function mergeParts(array $materials, float $armPitch, ?float $elbowBend, bool $registerMeshes, bool $skinned): array
    {
        if ($skinned && ($armPitch !== 0.0 || $elbowBend !== null)) {
            throw new \InvalidArgumentException('HumanoidLayout: a skinned figure is bound at the rest pose of its spec; pose the arms with the rig, not with armPitch / elbowBend.');
        }

        return array_values(array_filter(
            $this->parts($materials, $armPitch, $elbowBend, $registerMeshes),
            static fn (FigurePart $p): bool => $p->role !== FigurePart::GROUND,
        ));
    }

    /**
     * The rest pose fused into one mesh per material (and shadow flag): the figure as a handful of entities instead
     * of one per part. Same parts, materials and shadow flags as {@see parts()}; the pose is fixed, so the figure
     * cannot walk or swing its arms, but {@see MergedFigure::anchor()} keeps every part's rest frame for sockets.
     * With a {@see PaletteBinding} the parts whose material is a palette entry join ONE mesh (one entity per figure,
     * see {@see \PHPolygon\Rendering\SurfacePalette}); without it the output is what it always was.
     *
     * With `$skinned` the same meshes (same vertices, same order) come with joint weights on the {@see HumanoidRig}
     * skeleton and draw through one {@see MergedFigure::skinnedRenderer()}: the figure walks, aims and idles through
     * the pose system, still as ONE entity. `$weights` ({@see HumanoidSoftWeights::RIGID}, the default, or
     * {@see HumanoidSoftWeights::SOFT}) and `$fingers` (the 47-joint rig with finger joints) need `$skinned`.
     *
     * @param array<string, string> $materials role => material id
     */
    public function merged(array $materials, float $armPitch = 0.0, ?float $elbowBend = null, ?PaletteBinding $palette = null, bool $skinned = false, string $weights = HumanoidSoftWeights::RIGID, bool $fingers = false): MergedFigure
    {
        return $this->mergeRequest($materials, $armPitch, $elbowBend, $palette, $skinned, $weights, $fingers)->run();
    }
}
