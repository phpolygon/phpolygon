<?php

declare(strict_types=1);

namespace PHPolygon\Animation;

use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;

/**
 * One key pose of a figure: a rotation per joint, relative to the joint's rest
 * orientation in its {@see PoseRig}, plus an offset of the root joints (a pelvis bob,
 * sitting down) and, per joint, an optional translation from its rig offset (a sliding
 * gate, a piston, a trolley). A joint the pose does not name stays at rest. Immutable.
 *
 * The per-frame path works on plain arrays ({@see raw()}, {@see blendRaw()}), the
 * object methods are for authoring and tests; both give the same numbers. Index 2 of a
 * raw pose (the translations) is only there when a joint is translated.
 *
 * @phpstan-type RawQuat array{0: float, 1: float, 2: float, 3: float}
 * @phpstan-type RawVec array{0: float, 1: float, 2: float}
 * @phpstan-type RawPose array{0: array<string, RawQuat>, 1: RawVec|null, 2?: array<string, RawVec>}
 */
final class Pose
{
    /** @var RawPose|null */
    private ?array $raw = null;

    /** @var array<string, RawVec>|null the angles given to {@see degrees()}, null for other poses */
    private ?array $authoredDegrees = null;

    /**
     * @param array<string, Quaternion> $rotations joint name => rotation relative to rest
     * @param array<string, Vec3> $translations joint name => translation from the rig offset,
     *                                          in the parent's frame
     */
    public function __construct(
        public readonly array $rotations = [],
        public readonly ?Vec3 $rootOffset = null,
        public readonly array $translations = [],
    ) {
    }

    /**
     * Authoring shorthand: angles in degrees per joint as [x, y, z], combined like
     * {@see Quaternion::fromEuler()} (pitch about X, yaw about Y, roll about Z; Y·X·Z).
     *
     * @param array<string, array{0: float|int, 1?: float|int, 2?: float|int}> $degrees
     * @param array<string, Vec3> $translations
     */
    public static function degrees(array $degrees, ?Vec3 $rootOffset = null, array $translations = []): self
    {
        $rotations = [];
        $authored = [];
        foreach ($degrees as $joint => $angles) {
            $a = [(float) $angles[0], (float) ($angles[1] ?? 0.0), (float) ($angles[2] ?? 0.0)];
            $authored[$joint] = $a;
            $rotations[$joint] = Quaternion::fromEuler(deg2rad($a[0]), deg2rad($a[1]), deg2rad($a[2]));
        }
        $pose = new self($rotations, $rootOffset, $translations);
        $pose->authoredDegrees = $authored;
        return $pose;
    }

    /**
     * The angles in degrees this pose was authored with ({@see degrees()}), or null when
     * it was built from quaternions (those cannot be turned back into the same numbers).
     * A pose without any rotation gives [].
     *
     * @return array<string, RawVec>|null
     */
    public function authoredDegrees(): ?array
    {
        return $this->authoredDegrees ?? ($this->rotations === [] ? [] : null);
    }

    /** @param RawPose $raw */
    public static function fromRaw(array $raw): self
    {
        $rotations = [];
        foreach ($raw[0] as $joint => $q) {
            $rotations[$joint] = new Quaternion($q[0], $q[1], $q[2], $q[3]);
        }
        $root = $raw[1];
        $translations = [];
        foreach ($raw[2] ?? [] as $joint => $t) {
            $translations[$joint] = new Vec3($t[0], $t[1], $t[2]);
        }
        return new self($rotations, $root === null ? null : new Vec3($root[0], $root[1], $root[2]), $translations);
    }

    public function rotation(string $joint): Quaternion
    {
        return $this->rotations[$joint] ?? Quaternion::identity();
    }

    public function translation(string $joint): Vec3
    {
        return $this->translations[$joint] ?? Vec3::zero();
    }

    /** @return RawPose */
    public function raw(): array
    {
        if ($this->raw === null) {
            $rotations = [];
            foreach ($this->rotations as $joint => $q) {
                $rotations[$joint] = [$q->x, $q->y, $q->z, $q->w];
            }
            $root = $this->rootOffset;
            $raw = [$rotations, $root === null ? null : [$root->x, $root->y, $root->z]];
            if ($this->translations !== []) {
                $translations = [];
                foreach ($this->translations as $joint => $t) {
                    $translations[$joint] = [$t->x, $t->y, $t->z];
                }
                $raw[2] = $translations;
            }
            $this->raw = $raw;
        }
        return $this->raw;
    }

    /**
     * $a at $t = 0, $b at $t = 1: rotations slerped per joint (a joint only one of them
     * names blends against rest), root offsets and joint translations lerped.
     */
    public static function blend(self $a, self $b, float $t): self
    {
        if ($t <= 0.0) {
            return $a;
        }
        if ($t >= 1.0) {
            return $b;
        }
        return self::fromRaw(self::blendRaw($a->raw(), $b->raw(), $t));
    }

    /**
     * {@see blend()} on raw poses.
     *
     * @param RawPose $a
     * @param RawPose $b
     * @return RawPose
     */
    public static function blendRaw(array $a, array $b, float $t): array
    {
        if ($t <= 0.0) {
            return $a;
        }
        if ($t >= 1.0) {
            return $b;
        }
        $identity = [0.0, 0.0, 0.0, 1.0];
        $rotations = [];
        foreach ($a[0] + $b[0] as $joint => $_) {
            $rotations[$joint] = QuatMath::slerp($a[0][$joint] ?? $identity, $b[0][$joint] ?? $identity, $t);
        }
        $root = null;
        if ($a[1] !== null || $b[1] !== null) {
            [$ax, $ay, $az] = $a[1] ?? [0.0, 0.0, 0.0];
            [$bx, $by, $bz] = $b[1] ?? [0.0, 0.0, 0.0];
            $root = [$ax + ($bx - $ax) * $t, $ay + ($by - $ay) * $t, $az + ($bz - $az) * $t];
        }
        if (!isset($a[2]) && !isset($b[2])) {
            return [$rotations, $root];
        }
        $translations = [];
        foreach (($a[2] ?? []) + ($b[2] ?? []) as $joint => $_) {
            [$ax, $ay, $az] = $a[2][$joint] ?? [0.0, 0.0, 0.0];
            [$bx, $by, $bz] = $b[2][$joint] ?? [0.0, 0.0, 0.0];
            $translations[$joint] = [$ax + ($bx - $ax) * $t, $ay + ($by - $ay) * $t, $az + ($bz - $az) * $t];
        }
        return [$rotations, $root, $translations];
    }
}
