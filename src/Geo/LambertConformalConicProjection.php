<?php

declare(strict_types=1);

namespace PHPolygon\Geo;

use InvalidArgumentException;

/**
 * Lambert's conformal conic on the sphere, the usual projection of a mid-latitude region: shapes keep their
 * angles, distances are true along the two standard parallels. The origin maps to (0, 0). Latitudes are held just
 * short of the poles, so every position has a finite image.
 */
final readonly class LambertConformalConicProjection implements Projection
{
    private const MAX_LATITUDE = 89.999;

    private float $n;
    private float $f;
    private float $rho0;

    /**
     * @param float $parallel1 first standard parallel, degrees
     * @param float $parallel2 second one; equal to the first for a tangent cone
     */
    public function __construct(
        public float $centralLongitude,
        public float $originLatitude,
        float $parallel1,
        float $parallel2,
        public float $radius = self::EARTH_RADIUS,
    ) {
        $a = deg2rad($parallel1);
        $b = deg2rad($parallel2);
        $n = abs($a - $b) < 1e-9 ? sin($a) : log(cos($a) / cos($b)) / log(self::t($b) / self::t($a));
        if (abs($n) < 1e-9 || abs($parallel1) >= 90.0 || abs($parallel2) >= 90.0) {
            throw new InvalidArgumentException('These standard parallels make no cone; use a cylindrical projection.');
        }
        $this->n = $n;
        $this->f = cos($a) * self::t($a) ** $n / $n;
        $this->rho0 = $this->rho($originLatitude);
    }

    public function project(float $longitude, float $latitude): array
    {
        $delta = fmod($longitude - $this->centralLongitude, 360.0);
        if ($delta > 180.0) {
            $delta -= 360.0;
        } elseif ($delta < -180.0) {
            $delta += 360.0;
        }
        $rho = $this->rho($latitude);
        $theta = $this->n * deg2rad($delta);

        return [$rho * sin($theta), $this->rho0 - $rho * cos($theta)];
    }

    public function unproject(float $x, float $y): array
    {
        $sign = $this->n < 0.0 ? -1.0 : 1.0;
        $rho = $sign * hypot($x, $this->rho0 - $y);
        $theta = atan2($sign * $x, $sign * ($this->rho0 - $y));
        $latitude = rad2deg(2.0 * atan(($this->radius * $this->f / $rho) ** (1.0 / $this->n)) - M_PI / 2);
        $longitude = $this->centralLongitude + rad2deg($theta / $this->n);
        if ($longitude > 180.0) {
            $longitude -= 360.0;
        } elseif ($longitude < -180.0) {
            $longitude += 360.0;
        }

        return [$longitude, $latitude];
    }

    private function rho(float $latitude): float
    {
        $clamped = max(-self::MAX_LATITUDE, min(self::MAX_LATITUDE, $latitude));

        return $this->radius * $this->f / self::t(deg2rad($clamped)) ** $this->n;
    }

    private static function t(float $latitude): float
    {
        return tan(M_PI / 4 + $latitude / 2);
    }
}
