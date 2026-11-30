<?php

declare(strict_types=1);

namespace PHPolygon\Geometry;

use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;

/**
 * A straight bar with a square cross-section between two points: braces, rafters,
 * rails, arms. A {@see BoxMesh} of $thickness x $thickness x length, turned and
 * moved so that its ends sit on the two points; two sides stay upright.
 */
final class BeamMesh
{
    private function __construct() {}

    public static function generate(Vec3 $from, Vec3 $to, float $thickness): MeshData
    {
        $way = $to->sub($from);
        $middle = $from->add($way->mul(0.5));

        return BoxMesh::generate($thickness, $thickness, $way->length())->transformed(
            Mat4::translation($middle->x, $middle->y, $middle->z)
                ->multiply(Mat4::rotationY(atan2($way->x, $way->z)))
                ->multiply(Mat4::rotationX(-atan2($way->y, hypot($way->x, $way->z)))),
        );
    }
}
