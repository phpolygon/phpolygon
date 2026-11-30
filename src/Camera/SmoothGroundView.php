<?php

declare(strict_types=1);

namespace PHPolygon\Camera;

use InvalidArgumentException;

/**
 * Stepless zoom and a view centre on the ground (x, z) that follow their goals
 * smoothly. The zoom is any positive size that grows when the camera moves away:
 * the half-height of an orthographic view, or the distance of a perspective one.
 *
 * Zooming towards an anchor (the point under the pointer) keeps that point at the
 * same place on screen for the whole motion: centre and zoom scale about it.
 *
 * Without elapsed time (`advance(0)`) the view jumps to its goals. The same total
 * time gives the same zoom whatever the frame rate.
 */
final class SmoothGroundView
{
    /** Share of the remaining way per second, as the rate of the exponential. */
    public const DEFAULT_RATE = 16.0;

    private const EPSILON = 1e-3;

    private float $zoom;
    private float $goalZoom;
    private float $x = 0.0;
    private float $z = 0.0;
    private float $goalX = 0.0;
    private float $goalZ = 0.0;
    /** @var array{0: float, 1: float}|null point that stays put while zooming */
    private ?array $anchor = null;

    public function __construct(float $zoom, private readonly float $rate = self::DEFAULT_RATE)
    {
        self::requirePositive('zoom', $zoom);
        self::requirePositive('rate', $rate);
        $this->zoom = $zoom;
        $this->goalZoom = $zoom;
    }

    /** The zoom on screen. */
    public function zoom(): float
    {
        return $this->zoom;
    }

    /** The zoom the view is heading for. */
    public function goalZoom(): float
    {
        return $this->goalZoom;
    }

    /** @return array{0: float, 1: float} view centre on screen (x, z) */
    public function center(): array
    {
        return [$this->x, $this->z];
    }

    /**
     * @param array{0: float, 1: float}|null $anchor point (x, z) that keeps its place on screen;
     *     it replaces a centre the view was still moving to
     */
    public function zoomTo(float $zoom, ?array $anchor = null): void
    {
        self::requirePositive('zoom', $zoom);
        $this->goalZoom = $zoom;
        $this->anchor = $anchor;
        if ($anchor !== null) {
            $this->goalX = $this->x;
            $this->goalZ = $this->z;
        }
    }

    /** Move smoothly to this centre; ends an anchored zoom's grip on the centre. */
    public function centerOn(float $x, float $z): void
    {
        $this->goalX = $x;
        $this->goalZ = $z;
        $this->anchor = null;
    }

    /** Move the centre at once (a mouse drag). */
    public function pan(float $dx, float $dz): void
    {
        $this->x += $dx;
        $this->z += $dz;
        $this->goalX = $this->x;
        $this->goalZ = $this->z;
        $this->anchor = null;
    }

    /** Set zoom and centre at once, shown and goal. */
    public function snap(float $zoom, float $x, float $z): void
    {
        self::requirePositive('zoom', $zoom);
        $this->zoom = $this->goalZoom = $zoom;
        $this->x = $this->goalX = $x;
        $this->z = $this->goalZ = $z;
        $this->anchor = null;
    }

    /** Keep the centre (shown and goal) inside a rectangle on the ground. */
    public function clamp(float $minX, float $maxX, float $minZ, float $maxZ): void
    {
        $this->x = max($minX, min($maxX, $this->x));
        $this->z = max($minZ, min($maxZ, $this->z));
        $this->goalX = max($minX, min($maxX, $this->goalX));
        $this->goalZ = max($minZ, min($maxZ, $this->goalZ));
    }

    public function advance(float $dt): void
    {
        $share = $dt <= 0.0 ? 1.0 : 1.0 - exp(-$this->rate * $dt);
        $before = $this->zoom;
        // Even in proportion, not in world units: far and near feel the same.
        $this->zoom = $share >= 1.0
            ? $this->goalZoom
            : $before * ($this->goalZoom / $before) ** $share;
        if (abs($this->zoom - $this->goalZoom) < self::EPSILON) {
            $this->zoom = $this->goalZoom;
        }
        if ($this->anchor !== null) {
            $factor = $this->zoom / $before;
            $this->x = $this->anchor[0] - ($this->anchor[0] - $this->x) * $factor;
            $this->z = $this->anchor[1] - ($this->anchor[1] - $this->z) * $factor;
            $this->goalX = $this->x;
            $this->goalZ = $this->z;
            if ($this->zoom === $this->goalZoom) {
                $this->anchor = null;
            }

            return;
        }
        $this->x += ($this->goalX - $this->x) * $share;
        $this->z += ($this->goalZ - $this->z) * $share;
        if (abs($this->goalX - $this->x) + abs($this->goalZ - $this->z) < self::EPSILON) {
            $this->x = $this->goalX;
            $this->z = $this->goalZ;
        }
    }

    private static function requirePositive(string $name, float $value): void
    {
        if (!is_finite($value) || $value <= 0.0) {
            throw new InvalidArgumentException("SmoothGroundView {$name} must be a finite number > 0, got {$value}.");
        }
    }
}
