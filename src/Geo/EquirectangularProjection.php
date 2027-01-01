<?php

declare(strict_types=1);

namespace PHPolygon\Geo;

/** Plate carree: longitude and latitude as x and y, distances true along the standard parallel. */
final readonly class EquirectangularProjection implements Projection
{
    private float $scale;

    public function __construct(
        public float $centralLongitude = 0.0,
        float $standardParallel = 0.0,
        public float $radius = self::EARTH_RADIUS,
    ) {
        $this->scale = cos(deg2rad($standardParallel));
    }

    public function project(float $longitude, float $latitude): array
    {
        $delta = $longitude - $this->centralLongitude;
        // Only wrap beyond the seam, so that +180 and -180 stay on their own sides.
        if ($delta > 180.0) {
            $delta -= 360.0;
        } elseif ($delta < -180.0) {
            $delta += 360.0;
        }

        return [$this->radius * $this->scale * deg2rad($delta), $this->radius * deg2rad($latitude)];
    }

    public function unproject(float $x, float $y): array
    {
        $longitude = $this->centralLongitude + rad2deg($x / ($this->radius * $this->scale));
        if ($longitude > 180.0) {
            $longitude -= 360.0;
        } elseif ($longitude < -180.0) {
            $longitude += 360.0;
        }

        return [$longitude, rad2deg($y / $this->radius)];
    }
}
