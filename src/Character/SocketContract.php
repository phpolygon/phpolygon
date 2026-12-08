<?php

declare(strict_types=1);

namespace PHPolygon\Character;

use PHPolygon\Geometry\MeshData;

/**
 * Checks that an authored part still fits the rig. Placement and kinematics use
 * the lengths of the {@see BodyDimensions}, not the mesh: a limb segment must keep
 * its joint plane and length (tight on Y), everything else may be sculpted.
 */
final class SocketContract
{
    public const float JOINT_TOLERANCE = 0.02;
    public const float SCULPT_TOLERANCE = 0.06;

    /**
     * Compare the bounding box of $authored with the kit's procedural default.
     *
     * @return list<string> one message per broken bound, empty when the part fits
     */
    public static function violations(
        HumanoidKit $kit,
        string $id,
        MeshData $authored,
        float $jointTolerance = self::JOINT_TOLERANCE,
        float $sculptTolerance = self::SCULPT_TOLERANCE,
    ): array {
        $isLimb = in_array($kit->partOf($id), HumanoidKit::LIMBS, true);
        $actual = self::bounds($authored);
        $reference = self::bounds($kit->generate($id));

        $violations = [];
        foreach ($reference as $edge => $expected) {
            $joint = $isLimb && $edge[0] === 'y';
            if (abs($actual[$edge] - $expected) <= ($joint ? $jointTolerance : $sculptTolerance)) {
                continue;
            }
            $violations[] = sprintf(
                "'%s' breaks the socket contract on %s: %.4f vs the rig's %.4f (%s)",
                $id,
                $edge,
                $actual[$edge],
                $expected,
                $joint ? 'a limb segment must keep its joint at y=0 and its length' : 'keep the part where the rig puts it',
            );
        }

        return $violations;
    }

    /** @return array<string, float> xMin, xMax, yMin, yMax, zMin, zMax */
    private static function bounds(MeshData $mesh): array
    {
        $out = ['xMin' => INF, 'xMax' => -INF, 'yMin' => INF, 'yMax' => -INF, 'zMin' => INF, 'zMax' => -INF];
        $v = $mesh->vertices;
        for ($i = 0, $n = count($v); $i < $n; $i += 3) {
            $out['xMin'] = min($out['xMin'], $v[$i]);
            $out['xMax'] = max($out['xMax'], $v[$i]);
            $out['yMin'] = min($out['yMin'], $v[$i + 1]);
            $out['yMax'] = max($out['yMax'], $v[$i + 1]);
            $out['zMin'] = min($out['zMin'], $v[$i + 2]);
            $out['zMax'] = max($out['zMax'], $v[$i + 2]);
        }

        return $out;
    }
}
