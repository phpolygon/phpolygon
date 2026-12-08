<?php

declare(strict_types=1);

namespace PHPolygon\Character;

use PHPolygon\Component\FigureBodyPart;
use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\Transform3D;
use PHPolygon\Math\Vec3;
use PHPolygon\Scene\SceneBuilder;

/**
 * Declares the body of a controlled character from the shared kit: one entity per
 * part with a {@see FigureBodyPart}, driven by {@see \PHPolygon\System\FirstPersonBodySystem}.
 * Same joints and rest pose as every other figure of the kit.
 *
 * Coordinates are relative to the capsule centre; the sole plane is -height/2.
 */
final class FirstPersonBodyBuilder
{
    /**
     * @param array<string, string> $materials role ({@see FigurePart}) => material id. Needs
     *        shirt, pants, skin, hair, shoe, eye_white, pupil, glint, mouth; chest falls back
     *        to shirt; a hat material adds the cap.
     * @param list<TorsoAttachment> $attachments declared right after the torso
     * @param string $prefix entity names are "<prefix>_<Part>"
     */
    public function __construct(
        private readonly HumanoidKit $kit,
        private readonly array $materials,
        private readonly float $height = 1.8,
        private readonly FirstPersonTuning $tuning = new FirstPersonTuning(),
        private readonly array $attachments = [],
        private readonly string $prefix = 'PlayerBody',
    ) {}

    public function build(SceneBuilder $builder): void
    {
        $kit = $this->kit;
        $d = $kit->spec->body;
        $tuning = $this->tuning;
        $skin = $this->material(FigurePart::SKIN);
        $shirt = $this->material(FigurePart::SHIRT);
        $pants = $this->material(FigurePart::PANTS);
        $hair = $this->material(FigurePart::HAIR);

        $halfH = $this->height * 0.5;
        $sole = -$halfH;
        $hipY = $sole + $d->hipHeight();
        $shoulderY = $sole + $d->shoulderY;
        $neckY = $shoulderY + $tuning->neckPivotAboveShoulder;
        $torsoAt = new Vec3(0.0, $sole + $d->torsoY, 0.0);

        // The torso differs front and back, so it turns by pi like every sided part.
        $this->part($builder, 'Torso', $kit->id(HumanoidKit::TORSO), $this->materials[FigurePart::CHEST] ?? $shirt, new FigureBodyPart(
            part: FigureBodyPart::PART_TORSO,
            pivotOffset: $torsoAt,
            restCenter: Vec3::zero(),
            restYaw: M_PI,
            firstPersonOffset: $this->eyesOffset($d->torsoY),
            firstPersonPitch: $tuning->lean,
        ));

        foreach ($this->attachments as $attachment) {
            $this->part($builder, $attachment->name, $attachment->meshId, $attachment->materialId, new FigureBodyPart(
                part: FigureBodyPart::PART_TORSO,
                pivotOffset: $torsoAt,
                restCenter: $attachment->offset,
                hideInFirstPerson: $attachment->hideInFirstPerson,
            ));
        }

        $this->part($builder, 'Hip', $kit->id(HumanoidKit::PELVIS), $pants, new FigureBodyPart(
            part: FigureBodyPart::PART_HIP,
            pivotOffset: new Vec3(0.0, $sole + $d->pelvisY, 0.0),
            restCenter: Vec3::zero(),
            restYaw: M_PI,
            firstPersonOffset: $this->eyesOffset($d->pelvisY),
            firstPersonPitch: $tuning->lean,
            firstPersonGirth: $tuning->seatGirth,
        ));

        // The neck sits right under the camera: hidden in first person.
        $this->part($builder, 'Neck', $kit->id(HumanoidKit::NECK), $skin, new FigureBodyPart(
            part: FigureBodyPart::PART_NECK,
            pivotOffset: new Vec3(0.0, $sole + $d->neckY, 0.0),
            restCenter: Vec3::zero(),
            hideInFirstPerson: true,
            restYaw: M_PI,
        ));

        // Head and head frame. The round head needs no turn, hair and face do.
        $headCenter = new Vec3(0.0, $shoulderY + $kit->spec->head->centerAboveShoulder - $neckY, 0.0);
        $headParts = [
            ['Head', HumanoidKit::HEAD, $skin, FigureBodyPart::PART_HEAD, 0.0],
            ['Hair', HumanoidKit::HAIR, $hair, FigureBodyPart::PART_HAIR, M_PI],
            ['Eyes', HumanoidKit::EYE, $this->material(FigurePart::EYE_WHITE), FigureBodyPart::PART_HAIR, M_PI],
            ['Pupils', HumanoidKit::PUPIL, $this->material(FigurePart::PUPIL), FigureBodyPart::PART_HAIR, M_PI],
            ['Glints', HumanoidKit::EYE_GLINT, $this->material(FigurePart::GLINT), FigureBodyPart::PART_HAIR, M_PI],
            ['Brows', HumanoidKit::BROW, $hair, FigureBodyPart::PART_HAIR, M_PI],
            ['Nose', HumanoidKit::NOSE, $skin, FigureBodyPart::PART_HAIR, M_PI],
            ['Mouth', HumanoidKit::MOUTH, $this->material(FigurePart::MOUTH), FigureBodyPart::PART_HAIR, M_PI],
        ];
        if (isset($this->materials[FigurePart::HAT])) {
            $headParts[] = ['Cap', HumanoidKit::CAP, $this->materials[FigurePart::HAT], FigureBodyPart::PART_HAIR, M_PI];
        }
        foreach ($headParts as [$name, $kitPart, $material, $part, $restYaw]) {
            $this->part($builder, $name, $kit->id($kitPart), $material, new FigureBodyPart(
                part: $part,
                pivotOffset: new Vec3(0.0, $neckY, 0.0),
                restCenter: $headCenter,
                followsPitch: true,
                hideInFirstPerson: true,
                restYaw: $restYaw,
            ), HumanoidLayout::castsShadow($name));
        }

        $this->arms($builder, $shoulderY, $shirt, $skin);
        $this->legs($builder, $hipY, $pants, $this->material(FigurePart::SHOE));
    }

    private function material(string $role): string
    {
        return $this->materials[$role]
            ?? throw new \InvalidArgumentException("The first-person body needs a material for the role '{$role}'");
    }

    private function part(SceneBuilder $builder, string $name, string $meshId, string $materialId, FigureBodyPart $body, bool $castShadows = true): void
    {
        $builder->entity("{$this->prefix}_{$name}")
            ->with(new Transform3D(position: Vec3::zero(), scale: new Vec3(1.0, 1.0, 1.0)))
            ->with(new MeshRenderer(meshId: $meshId, materialId: $materialId, castShadows: $castShadows))
            ->with($body);
    }

    /** Where a point of the trunk at $height above the soles ends up in first person, relative to where it is. */
    private function eyesOffset(float $height): Vec3
    {
        $tuning = $this->tuning;
        $d = $height - $tuning->waistY;

        return new Vec3(
            0.0,
            -$d * (1.0 - cos($tuning->lean)) - $tuning->drop,
            $d * sin($tuning->lean) + $tuning->back,
        );
    }

    /**
     * The body faces -Z, so its own left ('L', at -X) is the kit's +X side: the
     * left mesh, turned by pi.
     */
    private static function kitSide(string $side): int
    {
        return $side === 'L' ? 1 : -1;
    }

    private function arms(SceneBuilder $builder, float $shoulderY, string $shirt, string $skin): void
    {
        $kit = $this->kit;
        $d = $kit->spec->body;
        $stance = $kit->spec->stance;
        $tuning = $this->tuning;
        $upper = $kit->id(HumanoidKit::UPPER_ARM);
        $lower = $kit->id(HumanoidKit::FOREARM);

        foreach ([['L', -1.0, FigureBodyPart::PART_ARM_LEFT], ['R', 1.0, FigureBodyPart::PART_ARM_RIGHT]] as [$side, $sign, $chainId]) {
            $pivot = new Vec3($sign * $d->armSpacing, $shoulderY, 0.0);
            $abduction = $sign * $stance->armAbduction;
            $hand = $kit->sided(HumanoidKit::HAND, self::kitSide($side));

            $this->part($builder, "Deltoid_{$side}", $kit->sided(HumanoidKit::DELTOID, self::kitSide($side)), $shirt, new FigureBodyPart(
                part: FigureBodyPart::PART_TORSO,
                pivotOffset: $pivot,
                restCenter: Vec3::zero(),
                restYaw: M_PI,
                firstPersonOffset: $this->eyesOffset($d->shoulderY),
                firstPersonPitch: $tuning->lean,
            ));

            $this->part($builder, "ArmUp_{$side}", $upper, $shirt, new FigureBodyPart(
                part: $chainId,
                pivotOffset: $pivot,
                chainId: $chainId,
                chainRole: FigureBodyPart::CHAIN_UPPER,
                upperLen: $d->upperArmLength,
                lowerLen: $d->forearmLength,
                restYaw: M_PI,
                abduction: $abduction,
                restBend: $stance->elbowRest,
                firstPersonOffset: $this->eyesOffset($d->shoulderY),
                firstPersonPitch: $tuning->armSwing,
            ));

            $this->part($builder, "ArmLo_{$side}", $lower, $skin, new FigureBodyPart(
                part: $side === 'L' ? FigureBodyPart::PART_ARM_LOWER_LEFT : FigureBodyPart::PART_ARM_LOWER_RIGHT,
                pivotOffset: $pivot,
                chainId: $chainId,
                chainRole: FigureBodyPart::CHAIN_LOWER,
                upperLen: $d->upperArmLength,
                lowerLen: $d->forearmLength,
                restYaw: M_PI,
                abduction: $abduction,
                restBend: $stance->elbowRest,
                firstPersonOffset: $this->eyesOffset($d->shoulderY),
                firstPersonPitch: $tuning->armSwing,
            ));

            $this->part($builder, "Hand_{$side}", $hand, $skin, new FigureBodyPart(
                part: $side === 'L' ? FigureBodyPart::PART_HAND_LEFT : FigureBodyPart::PART_HAND_RIGHT,
                pivotOffset: $pivot,
                restCenter: new Vec3(0.0, -$d->handDrop(), 0.0),
                chainId: $chainId,
                chainRole: FigureBodyPart::CHAIN_END,
                upperLen: $d->upperArmLength,
                lowerLen: $d->forearmLength,
                restYaw: M_PI,
                abduction: $abduction,
                restBend: $stance->elbowRest,
                firstPersonOffset: $this->eyesOffset($d->shoulderY),
                firstPersonPitch: $tuning->armSwing,
            ));
        }
    }

    private function legs(SceneBuilder $builder, float $hipY, string $pants, string $shoe): void
    {
        $kit = $this->kit;
        $d = $kit->spec->body;
        $tuning = $this->tuning;

        foreach ([['L', -1.0, FigureBodyPart::PART_LEG_LEFT], ['R', 1.0, FigureBodyPart::PART_LEG_RIGHT]] as [$side, $sign, $chainId]) {
            $pivot = new Vec3($sign * $d->legSpacing, $hipY, 0.0);
            $upper = $kit->sided(HumanoidKit::THIGH, self::kitSide($side));
            $lower = $kit->sided(HumanoidKit::CALF, self::kitSide($side));
            $foot = $kit->sided(HumanoidKit::FOOT, self::kitSide($side));
            $eyes = new Vec3(-$sign * $tuning->legsIn, 0.0, $tuning->back);

            $this->part($builder, "ThighUp_{$side}", $upper, $pants, new FigureBodyPart(
                part: $chainId,
                pivotOffset: $pivot,
                chainId: $chainId,
                chainRole: FigureBodyPart::CHAIN_UPPER,
                upperLen: $d->thighLength,
                lowerLen: $d->calfLength,
                restYaw: M_PI,
                firstPersonOffset: $eyes,
                firstPersonGirth: $tuning->thighGirth,
            ));

            $this->part($builder, "Calf_{$side}", $lower, $pants, new FigureBodyPart(
                part: $side === 'L' ? FigureBodyPart::PART_LEG_LOWER_LEFT : FigureBodyPart::PART_LEG_LOWER_RIGHT,
                pivotOffset: $pivot,
                chainId: $chainId,
                chainRole: FigureBodyPart::CHAIN_LOWER,
                upperLen: $d->thighLength,
                lowerLen: $d->calfLength,
                restYaw: M_PI,
                firstPersonOffset: $eyes,
            ));

            $this->part($builder, "Foot_{$side}", $foot, $shoe, new FigureBodyPart(
                part: $side === 'L' ? FigureBodyPart::PART_FOOT_LEFT : FigureBodyPart::PART_FOOT_RIGHT,
                pivotOffset: $pivot,
                // Toe forward (-Z); the sole lands on the sole plane.
                restCenter: new Vec3(0.0, -$d->footDrop(), -$d->footForward),
                chainId: $chainId,
                chainRole: FigureBodyPart::CHAIN_END,
                upperLen: $d->thighLength,
                lowerLen: $d->calfLength,
                restYaw: M_PI,
                firstPersonOffset: $eyes,
            ));
        }
    }
}
