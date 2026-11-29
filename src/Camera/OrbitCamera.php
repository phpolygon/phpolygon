<?php

declare(strict_types=1);

namespace PHPolygon\Camera;

use PHPolygon\Math\Mat4;
use PHPolygon\Math\Rect;
use PHPolygon\Math\Vec3;

/**
 * Free perspective camera that orbits a target on a horizontal plane (the ground,
 * a floor): turn, tilt, pan, stepless zoom towards a pointer, a top view, bounds
 * for the target, and framing of a subject in the part of the screen that panels
 * leave free. Pure math, no GPU; the caller owns it and builds `SetCamera` from
 * `viewMatrix()` / `projectionMatrix()`.
 *
 * Angles are degrees. Yaw 0 looks along -Z and grows counter-clockwise seen from
 * above (as `CameraPose`), kept in [0, 360). Pitch is the elevation of the eye:
 * positive looks down, i.e. `-CameraPose::$pitch` ({@see pose()}).
 *
 * Input methods change goals (or, for drags, the shown values at once);
 * {@see update()} moves the shown values on. `update(0)` jumps to the goals.
 *
 * Framing: with a subject and while nobody has zoomed, panned or centred, the
 * camera keeps the whole subject inside the view area, also after turning or after
 * a resize. {@see fit()} returns to that.
 *
 * The projection is shifted so the target sits in the middle of the view area (an
 * off-centre frustum). Screen-space effects that rebuild view positions from
 * `projection[0][0]` / `[1][1]` alone assume a centred one.
 */
final class OrbitCamera implements OrbitingCamera
{
    private const EPSILON = 1e-3;

    private SmoothGroundView $view;
    private float $yaw;
    private float $goalYaw;
    private float $pitch;
    private float $goalPitch;
    private float $height = 0.0;
    private float $goalHeight = 0.0;
    /** Pitch before the top view; null = top view not chosen. */
    private ?float $beforeTop = null;
    /** The view frames the subject by itself until somebody zooms or moves it. */
    private bool $autoFit = true;
    /** Distance that frames the subject, as of the last update; 0 without one. */
    private float $fitDistance = 0.0;
    private ?float $homeYaw = null;
    private ?OrbitSubject $subject = null;
    private ?Rect $viewArea = null;
    private ?Rect $bounds = null;
    /** False until the first update: there is nothing to move smoothly from. */
    private bool $hasHistory = false;
    private bool $cut = false;

    /**
     * @param ?float $distance start distance; null = the geometric middle of the limits
     * @param float $yaw start yaw in degrees
     */
    public function __construct(
        public readonly OrbitCameraConfig $config = new OrbitCameraConfig(),
        ?float $distance = null,
        float $yaw = 0.0,
    ) {
        $this->view = new SmoothGroundView(
            $distance ?? sqrt($config->minDistance * $config->maxDistance),
            $config->zoomRate,
        );
        $this->yaw = $this->goalYaw = self::wrap($yaw);
        $this->pitch = $this->goalPitch = $config->defaultPitch;
    }

    /**
     * What to frame and which yaw {@see fit()} returns to; null = a free camera.
     * Call {@see fit()} as well when this is a new subject that should be framed
     * even though the view was moved by hand.
     */
    public function setSubject(?OrbitSubject $subject): void
    {
        $this->subject = $subject;
        $this->homeYaw = $subject?->homeYaw === null ? null : self::wrap($subject->homeYaw);
    }

    /**
     * Part of the screen not covered by panels, in the same units as the viewport
     * sizes given to {@see update()} and {@see projectionMatrix()} (and as the
     * pointer position when picking); null = the whole viewport.
     */
    public function setViewArea(?Rect $area): void
    {
        $this->viewArea = $area === null ? null : clone $area;
    }

    /**
     * Rectangle the view centre is held in on every update (Rect x = world x, Rect y
     * = world z); null = unbounded. See {@see OrbitSubject::groundBounds()}.
     */
    public function setBounds(?Rect $bounds): void
    {
        $this->bounds = $bounds === null ? null : clone $bounds;
    }

    /** Height of the plane the target lies on; the shown height follows smoothly. */
    public function setGroundHeight(float $height): void
    {
        $this->goalHeight = $height;
    }

    public function groundHeight(): float
    {
        return $this->goalHeight;
    }

    /** Distance to the target the camera is heading for; smaller = closer. */
    public function distance(): float
    {
        return $this->view->goalZoom();
    }

    public function shownDistance(): float
    {
        return $this->view->zoom();
    }

    /** Yaw the camera is heading for, in degrees. */
    public function yaw(): float
    {
        return $this->goalYaw;
    }

    public function shownYaw(): float
    {
        return $this->yaw;
    }

    /** Pitch the camera is heading for, in degrees. */
    public function pitch(): float
    {
        return $this->goalPitch;
    }

    public function shownPitch(): float
    {
        return $this->pitch;
    }

    /** The shown target: what is in the middle of the view area. */
    public function target(): Vec3
    {
        [$x, $z] = $this->view->center();

        return new Vec3($x, $this->height, $z);
    }

    /**
     * The anchor keeps its place on screen exactly when it lies on the plane at the
     * target's height and yaw, pitch and height are at rest.
     */
    public function zoomBy(float $steps, ?Vec3 $anchor = null): void
    {
        $distance = max(
            $this->config->minDistance,
            min(
                max($this->config->maxDistance, $this->fitDistance),
                $this->view->goalZoom() / $this->config->zoomStep ** $steps,
            ),
        );
        if ($distance === $this->view->goalZoom()) {
            return;
        }
        $this->autoFit = false;
        if ($anchor !== null) {
            [$x, $z] = $this->view->center();
            if (hypot($anchor->x - $x, $anchor->z - $z) > $this->config->anchorReach * $this->view->zoom()) {
                $anchor = null;
            }
        }
        $this->view->zoomTo($distance, $anchor === null ? null : [$anchor->x, $anchor->z]);
    }

    public function pan(float $dx, float $dz): void
    {
        $this->autoFit = false;
        $length = hypot($dx, $dz);
        $limit = $this->view->zoom() * $this->config->panLimit;
        if ($length > $limit) {
            $dx *= $limit / $length;
            $dz *= $limit / $length;
        }
        $this->view->pan($dx, $dz);
    }

    /** Move smoothly so this point (x, z) is in the middle of the view area. */
    public function centerOn(Vec3 $point): void
    {
        $this->autoFit = false;
        $this->view->centerOn($point->x, $point->z);
    }

    /** Turns and tilts at once. A tilt leaves the top view; turning does not end the framing. */
    public function orbit(float $yawDegrees, float $pitchDegrees): void
    {
        $this->yaw = $this->goalYaw = self::wrap($this->goalYaw + $yawDegrees);
        if ($pitchDegrees !== 0.0) {
            $this->beforeTop = null;
            $this->pitch = $this->goalPitch = $this->clampPitch($this->goalPitch + $pitchDegrees);
        }
    }

    /** Turn by `$steps` yaw steps, smoothly. */
    public function rotate(int $steps): void
    {
        $this->goalYaw = self::wrap($this->goalYaw + $steps * $this->config->yawStep);
    }

    /** Tilt by `$steps` pitch steps, smoothly; positive looks down more steeply. */
    public function tilt(int $steps): void
    {
        $this->beforeTop = null;
        $this->goalPitch = $this->clampPitch($this->goalPitch + $steps * $this->config->pitchStep);
    }

    public function isTopView(): bool
    {
        return $this->beforeTop !== null;
    }

    /** Switch to the top view, or back to the pitch before it. */
    public function toggleTopView(): void
    {
        if ($this->beforeTop !== null) {
            $this->goalPitch = $this->beforeTop;
            $this->beforeTop = null;

            return;
        }
        $this->beforeTop = $this->goalPitch;
        $this->goalPitch = $this->config->topPitch;
    }

    /** Back to the framed view: default pitch, the subject's home yaw, framing on. */
    public function fit(): void
    {
        $this->autoFit = true;
        $this->beforeTop = null;
        $this->goalPitch = $this->config->defaultPitch;
        $this->goalYaw = $this->homeYaw ?? $this->goalYaw;
    }

    /** Whether the framed view applies (turned back to it counts only without a home yaw). */
    public function isFitted(): bool
    {
        return $this->autoFit && $this->goalPitch === $this->config->defaultPitch
            && ($this->homeYaw === null || $this->goalYaw === $this->homeYaw);
    }

    /**
     * Put the camera somewhere at once - typically where another camera stands, so
     * that the next updates fly from there to the goal. The distance is not limited,
     * the pitch is. The target's height becomes the ground height.
     */
    public function snapTo(float $yaw, float $pitch, float $distance, Vec3 $target): void
    {
        $this->view->snap($distance, $target->x, $target->z);
        $this->yaw = $this->goalYaw = self::wrap($yaw);
        $this->pitch = $this->goalPitch = $this->clampPitch($pitch);
        $this->height = $this->goalHeight = $target->y;
        $this->beforeTop = null;
        $this->hasHistory = true;
        $this->cut = true;
    }

    /**
     * Forget where the camera was: the next {@see update()} jumps to the goals
     * instead of moving there (the view was hidden, or another world is shown).
     */
    public function forgetHistory(): void
    {
        $this->hasHistory = false;
    }

    /**
     * True once after the camera jumped ({@see snapTo()}, or the first update after
     * construction or {@see forgetHistory()}): pass it as `SetCamera::$cut`. Smooth
     * motion and drags are no cut, however far the eye travels per frame.
     */
    public function consumeCut(): bool
    {
        $cut = $this->cut;
        $this->cut = false;

        return $cut;
    }

    /** Move the camera on by `$dt` seconds. 0 or less jumps to the goals. */
    public function update(float $dt, int $viewportWidth, int $viewportHeight): void
    {
        $arriving = !$this->hasHistory;
        $this->hasHistory = true;
        if ($arriving) {
            $this->cut = true;
            $this->yaw = $this->goalYaw;
            $this->pitch = $this->goalPitch;
            $this->height = $this->goalHeight;
        }

        $subject = $this->subject;
        $this->fitDistance = $subject === null
            ? 0.0
            : $this->fittingDistance($subject, max(1, $viewportWidth), max(1, $viewportHeight));
        if ($subject !== null && $this->autoFit) {
            if ($arriving) {
                $this->view->snap($this->fitDistance, $subject->center->x, $subject->center->z);
            } else {
                $this->view->zoomTo($this->fitDistance);
                $this->view->centerOn($subject->center->x, $subject->center->z);
            }
        }
        $this->view->advance($arriving ? 0.0 : $dt);
        if ($this->bounds !== null) {
            $this->view->clamp(
                $this->bounds->left(),
                $this->bounds->right(),
                $this->bounds->top(),
                $this->bounds->bottom(),
            );
        }
        $this->turn($dt);
    }

    /** Where the camera stands (shown). */
    public function eye(): Vec3
    {
        $target = $this->target();
        $distance = $this->view->zoom();
        $yaw = deg2rad($this->yaw);
        $pitch = deg2rad($this->pitch);

        return new Vec3(
            $target->x + $distance * cos($pitch) * sin($yaw),
            $target->y + $distance * sin($pitch),
            $target->z + $distance * cos($pitch) * cos($yaw),
        );
    }

    /** The shown placement as a `CameraPose` (radians), e.g. as the origin of a flight. */
    public function pose(): CameraPose
    {
        return new CameraPose($this->eye(), deg2rad($this->yaw), -deg2rad($this->pitch));
    }

    /** Unit direction on the ground that points right on screen, at the goal yaw. */
    public function groundRight(): Vec3
    {
        $yaw = deg2rad($this->goalYaw);

        return new Vec3(cos($yaw), 0.0, -sin($yaw));
    }

    /** Unit direction on the ground that points up on screen (away from the eye), at the goal yaw. */
    public function groundForward(): Vec3
    {
        $yaw = deg2rad($this->goalYaw);

        return new Vec3(-sin($yaw), 0.0, -cos($yaw));
    }

    public function viewMatrix(): Mat4
    {
        return Mat4::lookAt($this->eye(), $this->target(), new Vec3(0.0, 1.0, 0.0));
    }

    /** Perspective whose centre lies in the middle of the view area. */
    public function projectionMatrix(int $viewportWidth, int $viewportHeight): Mat4
    {
        $width = max(1, $viewportWidth);
        $height = max(1, $viewportHeight);
        $perspective = Mat4::perspective(
            deg2rad($this->config->fov),
            $width / $height,
            $this->config->near,
            $this->config->far,
        );
        $area = $this->viewArea;
        if ($area === null) {
            return $perspective;
        }

        return Mat4::translation(
            ($area->x + $area->width / 2) / $width * 2.0 - 1.0,
            1.0 - ($area->y + $area->height / 2) / $height * 2.0,
            0.0,
        )->multiply($perspective);
    }

    /** Distance at which the subject, margin and rise included, fits into the view area. */
    private function fittingDistance(OrbitSubject $subject, int $viewportWidth, int $viewportHeight): float
    {
        $areaWidth = $this->viewArea === null ? (float) $viewportWidth : $this->viewArea->width;
        $areaHeight = $this->viewArea === null ? (float) $viewportHeight : $this->viewArea->height;
        $tangent = tan(deg2rad($this->config->fov) / 2);
        // Both measured in viewport heights: the aspect ratio is part of the area's width.
        $across = $tangent * max(1.0, $areaWidth) / $viewportHeight;
        $upward = $tangent * max(1.0, $areaHeight) / $viewportHeight;
        $yaw = deg2rad($this->goalYaw);
        $pitch = deg2rad($this->goalPitch);
        $forward = new Vec3(-cos($pitch) * sin($yaw), -sin($pitch), -cos($pitch) * cos($yaw));
        $right = new Vec3(cos($yaw), 0.0, -sin($yaw));
        $up = $right->cross($forward);
        $distance = $this->config->minDistance;
        foreach ([-1, 1] as $sx) {
            foreach ([-1, 1] as $sz) {
                foreach ([0.0, $subject->rise] as $height) {
                    $corner = new Vec3(
                        $sx * ($subject->halfX + $subject->margin),
                        $height,
                        $sz * ($subject->halfZ + $subject->margin),
                    );
                    $depth = $corner->dot($forward);
                    $distance = max(
                        $distance,
                        abs($corner->dot($right)) / $across - $depth,
                        abs($corner->dot($up)) / $upward - $depth,
                    );
                }
            }
        }

        return $distance;
    }

    private function turn(float $dt): void
    {
        $share = $dt <= 0.0 ? 1.0 : 1.0 - exp(-$this->config->turnRate * $dt);
        $lift = $dt <= 0.0 ? 1.0 : 1.0 - exp(-$this->config->heightRate * $dt);
        $rest = self::wrap($this->goalYaw - $this->yaw);
        // The short way round.
        $rest = $rest > 180.0 ? $rest - 360.0 : $rest;
        $this->yaw = abs($rest) * (1.0 - $share) < self::EPSILON
            ? $this->goalYaw
            : self::wrap($this->yaw + $rest * $share);
        $this->pitch += ($this->goalPitch - $this->pitch) * $share;
        if (abs($this->goalPitch - $this->pitch) < self::EPSILON) {
            $this->pitch = $this->goalPitch;
        }
        $this->height += ($this->goalHeight - $this->height) * $lift;
        if (abs($this->goalHeight - $this->height) < self::EPSILON) {
            $this->height = $this->goalHeight;
        }
    }

    private function clampPitch(float $pitch): float
    {
        return max($this->config->minPitch, min($this->config->maxPitch, $pitch));
    }

    private static function wrap(float $angle): float
    {
        $angle = fmod($angle, 360.0);

        return $angle < 0.0 ? $angle + 360.0 : $angle;
    }
}
