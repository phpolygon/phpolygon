<?php

declare(strict_types=1);

namespace PHPolygon\Math;

/**
 * The `u_normal_matrix` of a single draw: the nine floats of the rows of `inverse(model)`
 * that a mat3 uploaded column-major is made of (the columns of transpose(inverse(model))).
 *
 * {@see fromFloats()} is {@see Mat4::inverse()} written for the nine entries that are used:
 * the same cofactor terms, the same expression order, the same near-singular fallback, so
 * the floats are the same bits - only the seven unused entries and the intermediate Mat4
 * are not built. A test compares the bytes of both over random, non-uniform and
 * near-singular matrices; do not reorder an expression here without keeping it in step
 * with Mat4::inverse().
 */
final class NormalMatrix
{
    private function __construct() {}

    /**
     * The reference: through a whole inverse Mat4.
     *
     * @return list<float>
     */
    public static function viaInverse(Mat4 $model): array
    {
        $m = $model->inverse()->toArray();

        return [
            $m[0], $m[4], $m[8],
            $m[1], $m[5], $m[9],
            $m[2], $m[6], $m[10],
        ];
    }

    /**
     * @param array<float> $m the 16 column-major floats of the model matrix ({@see Mat4::toArray()})
     * @return list<float>
     */
    public static function fromFloats(array $m): array
    {
        $b00 = $m[0]  * $m[5]  - $m[1]  * $m[4];
        $b01 = $m[0]  * $m[6]  - $m[2]  * $m[4];
        $b02 = $m[0]  * $m[7]  - $m[3]  * $m[4];
        $b03 = $m[1]  * $m[6]  - $m[2]  * $m[5];
        $b04 = $m[1]  * $m[7]  - $m[3]  * $m[5];
        $b05 = $m[2]  * $m[7]  - $m[3]  * $m[6];
        $b06 = $m[8]  * $m[13] - $m[9]  * $m[12];
        $b07 = $m[8]  * $m[14] - $m[10] * $m[12];
        $b08 = $m[8]  * $m[15] - $m[11] * $m[12];
        $b09 = $m[9]  * $m[14] - $m[10] * $m[13];
        $b10 = $m[9]  * $m[15] - $m[11] * $m[13];
        $b11 = $m[10] * $m[15] - $m[11] * $m[14];

        $det = $b00*$b11 - $b01*$b10 + $b02*$b09 + $b03*$b08 - $b04*$b07 + $b05*$b06;

        if (abs($det) < 1e-10) {
            // Mat4::inverse() answers the identity: its rows are the identity's.
            return [1.0, 0.0, 0.0, 0.0, 1.0, 0.0, 0.0, 0.0, 1.0];
        }

        $invDet = 1.0 / $det;

        return [
            ( $m[5]*$b11  - $m[6]*$b10  + $m[7]*$b09)  * $invDet,
            (-$m[4]*$b11  + $m[6]*$b08  - $m[7]*$b07)  * $invDet,
            ( $m[4]*$b10  - $m[5]*$b08  + $m[7]*$b06)  * $invDet,
            (-$m[1]*$b11  + $m[2]*$b10  - $m[3]*$b09)  * $invDet,
            ( $m[0]*$b11  - $m[2]*$b08  + $m[3]*$b07)  * $invDet,
            (-$m[0]*$b10  + $m[1]*$b08  - $m[3]*$b06)  * $invDet,
            ( $m[13]*$b05 - $m[14]*$b04 + $m[15]*$b03) * $invDet,
            (-$m[12]*$b05 + $m[14]*$b02 - $m[15]*$b01) * $invDet,
            ( $m[12]*$b04 - $m[13]*$b02 + $m[15]*$b00) * $invDet,
        ];
    }
}
