<?php

declare(strict_types=1);

namespace PHPolygon\Character;

use PHPolygon\Geometry\SkinnedMeshData;

/**
 * What a skinned merge needs besides the parts: the skeleton's joint names and inverse bind matrices (from the
 * rest pose of {@see HumanoidRig}), the bounds that hold every pose, and the joint weights of a layout part.
 * Plain data, built on the calling thread; the weights travel to a worker inside the payload.
 */
final readonly class FigureSkin
{
    /**
     * @param list<string> $jointNames
     * @param list<list<float>> $inverseBind
     * @param array{min: array{0: float, 1: float, 2: float}, max: array{0: float, 1: float, 2: float}} $bounds
     */
    public function __construct(
        public array $jointNames,
        public array $inverseBind,
        public array $bounds,
    ) {}

    /** The skin of {@see HumanoidRig::forSpec()}. */
    public static function forSpec(HumanoidSpec $spec): self
    {
        $rig = HumanoidRig::forSpec($spec);

        return new self($rig->jointNames(), SkinnedMeshData::restInverseBind($rig), HumanoidRig::bounds($spec));
    }

    /**
     * The weights of a layout part as `[joint index, weight]`, at most four, heaviest first, summing to 1.
     *
     * @return list<array{0: int, 1: float}>
     * @throws \InvalidArgumentException for a part {@see HumanoidRig::influences()} does not know
     */
    public function influences(string $part): array
    {
        $byJoint = HumanoidRig::influences($part) ?? throw new \InvalidArgumentException("FigureSkin: part '{$part}' is not rigged.");
        arsort($byJoint);
        $index = array_flip($this->jointNames);
        $out = [];
        foreach (array_slice($byJoint, 0, SkinnedMeshData::INFLUENCES, true) as $joint => $weight) {
            $out[] = [$index[$joint] ?? throw new \InvalidArgumentException("FigureSkin: no joint '{$joint}'."), (float) $weight];
        }

        return $out;
    }
}
