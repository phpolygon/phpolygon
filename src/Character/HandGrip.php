<?php

declare(strict_types=1);

namespace PHPolygon\Character;

use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;

/**
 * What one hand of an aim pose does: stay relaxed, open, or close around a cylinder (a fore-end, a pistol grip, a
 * rail). Pass it to {@see HumanoidMotion::aimPose()}; the fingers only move on a rig with finger joints
 * (`HumanoidRig::forSpec($spec, true)`), the wrist turn and the placement of the grip work on any rig.
 *
 * For a cylinder the grip target of the aim pose is the cylinder's AXIS (a point on it), not the hand's centre: the
 * hand is placed so that the closed fingers lie on the cylinder's surface ({@see HumanoidHands::gripCenter()}). With an
 * axis the wrist is turned so the cylinder lies along it, in the same frame as the grip target (relative to the point
 * between the shoulders, +Z forward, turned with the aim pitch); without one the wrist stays as the arm gives it.
 */
final readonly class HandGrip
{
    public const string RELAXED = 'relaxed';
    public const string OPEN = 'open';
    public const string CYLINDER = 'cylinder';

    private function __construct(
        public string $kind,
        public float $radius = 0.0,
        public ?Vec3 $axis = null,
    ) {}

    /** The relaxed hand of the rest pose: the aim pose puts the hand's centre on the grip target, as it always did. */
    public static function relaxed(): self
    {
        return new self(self::RELAXED);
    }

    /** The straight, open hand. */
    public static function open(): self
    {
        return new self(self::OPEN);
    }

    /**
     * The hand closed around a cylinder.
     *
     * @param float $radius the cylinder's radius in metres (a pistol grip about 0.015 to 0.02, a rifle fore-end 0.02 to 0.03)
     * @param ?Vec3 $axis the cylinder's direction (any sign); null keeps the wrist as the arm gives it
     */
    public static function cylinder(float $radius, ?Vec3 $axis = null): self
    {
        if ($radius <= 0.0) {
            throw new \InvalidArgumentException('HandGrip::cylinder: the radius must be positive.');
        }

        return new self(self::CYLINDER, $radius, $axis);
    }

    /**
     * The finger rotations of this hand.
     *
     * @return array<string, Quaternion> finger joint => rotation relative to rest (empty for a relaxed hand)
     */
    public function fingers(HumanoidSpec $spec, int $side): array
    {
        return match ($this->kind) {
            self::OPEN => HumanoidHands::open($spec, $side),
            self::CYLINDER => HumanoidHands::grip($spec, $side, $this->radius),
            default => HumanoidHands::relaxed(),
        };
    }
}
