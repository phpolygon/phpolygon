<?php

declare(strict_types=1);

namespace PHPolygon\Character;

use PHPolygon\Geometry\SkinnedMeshData;
use PHPolygon\Math\Vec3;

/**
 * What a skinned merge needs besides the parts: the skeleton's joint names and inverse bind matrices (from the
 * rest pose of {@see HumanoidRig}), the bounds that hold every pose, and the joint weights of a layout part.
 * Plain data, built on the calling thread; the weights travel to a worker inside the payload.
 *
 * Weights are rigid by default (every part on one joint, the bytes the merge has always had). With
 * `weights: HumanoidSoftWeights::SOFT` the seams of the body are blended per vertex ({@see HumanoidSoftWeights}),
 * with `fingers: true` the skeleton carries the finger joints of {@see HumanoidHands} and the hands are bound to
 * them; the two are independent. Either changes the joint bytes, the weight bytes or the joint list, so the merged
 * meshes get other content-addressed ids than the rigid figure's.
 */
final readonly class FigureSkin
{
    /**
     * @param list<string> $jointNames
     * @param list<list<float>> $inverseBind
     * @param array{min: array{0: float, 1: float, 2: float}, max: array{0: float, 1: float, 2: float}} $bounds
     * @param ?array<string, array{0: int, 1: list<list<float|int>>}> $tables per part the start joint and the links of
     *        {@see HumanoidSoftWeights::tables()}; null = every part rigid. Only a merge request reads it: a skin
     *        rebuilt from cached joint names, bind and bounds (the three arguments above) draws the same.
     */
    public function __construct(
        public array $jointNames,
        public array $inverseBind,
        public array $bounds,
        public ?array $tables = null,
    ) {}

    /**
     * The skin of {@see HumanoidRig::forSpec()}.
     *
     * @param string $weights {@see HumanoidSoftWeights::RIGID} (default) or {@see HumanoidSoftWeights::SOFT}
     * @param bool $fingers add the finger joints and bind the hands to them (a rig with fingers is needed to pose it)
     * @param bool $smoothFingers with `$fingers`: blend at the finger joints (default) or a hard step per phalanx
     * @throws \InvalidArgumentException for another weights mode
     */
    public static function forSpec(HumanoidSpec $spec, string $weights = HumanoidSoftWeights::RIGID, bool $fingers = false, bool $smoothFingers = true): self
    {
        if ($weights !== HumanoidSoftWeights::RIGID && $weights !== HumanoidSoftWeights::SOFT) {
            throw new \InvalidArgumentException("FigureSkin: weights must be 'rigid' or 'soft', got '{$weights}'.");
        }
        $soft = $weights === HumanoidSoftWeights::SOFT;
        $rig = HumanoidRig::forSpec($spec, $fingers);
        $tables = $soft || $fingers ? HumanoidSoftWeights::tables($spec, $rig, $soft, $fingers, $smoothFingers) : null;

        return new self($rig->jointNames(), SkinnedMeshData::restInverseBind($rig), HumanoidRig::bounds($spec), $tables);
    }

    /** True when some part has per-vertex weights. */
    public function isSoft(): bool
    {
        return $this->tables !== null;
    }

    /**
     * The weights of a layout part as `[joint index, weight]`, at most four, heaviest first, summing to 1: the rigid
     * binding ({@see HumanoidRig::influences()}); a part name may carry a garment suffix ("Torso:jacket").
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

    /**
     * The start joint and links of a part with per-vertex weights ({@see HumanoidSoftWeights}), null for a rigid part.
     * A garment suffix ("Torso:jacket") is ignored.
     *
     * @return array{0: int, 1: list<list<float|int>>}|null
     */
    public function table(string $part): ?array
    {
        return $this->tables[explode(':', $part, 2)[0]] ?? null;
    }

    /**
     * The weights of one point of a part, in the figure's rest frame: what the merge gives a vertex of that part
     * there. For tools (an editor's weight preview) and tests; a rigid part has the same weights everywhere.
     *
     * @return list<array{0: int, 1: float}> `[joint index, weight]`, at most four, heaviest first, summing to 1
     */
    public function weightsAt(string $part, Vec3 $restPoint): array
    {
        $table = $this->table($part);
        if ($table === null) {
            return $this->influences($part);
        }

        return HumanoidSoftWeights::weigh($table[0], $table[1], $restPoint->x, $restPoint->y, $restPoint->z);
    }
}
