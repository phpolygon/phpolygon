<?php

declare(strict_types=1);

namespace PHPolygon\Camera;

use Closure;
use PHPolygon\Math\ScreenPointUnprojector;
use PHPolygon\Math\Vec2;
use PHPolygon\Runtime\InputInterface;

/**
 * Mouse control of a {@see GroundCamera}: drag to pan so the ground under the
 * pointer comes along, drag to orbit, wheel to zoom towards the pointer, and a
 * click when the pointer was released without having dragged.
 *
 * Call {@see update()} once per RENDERED frame (press edges and the wheel are
 * per-frame), while the unprojector of the frame's camera is at hand. Pointer
 * position, unprojector viewport and the camera's view area share one coordinate
 * space.
 */
final class CameraPointerControl
{
    /** Button that holds the view; null = none. */
    private ?int $grab = null;
    /** Pointer position the view has followed up to. */
    private ?Vec2 $grabbedAt = null;
    private bool $dragging = false;
    /** Whether the running drag turns and tilts instead of panning. */
    private bool $orbiting = false;
    private ?GroundCamera $grabbedCamera = null;
    private int|string|null $grabbedView = null;

    public function __construct(
        public readonly CameraPointerConfig $config = new CameraPointerConfig(),
    ) {}

    /**
     * @param ?ScreenPointUnprojector $unprojector of the camera on screen; without it nothing pans
     *     and the wheel zooms without an anchor
     * @param bool $overUi the pointer is over a panel: no drag starts, the wheel does nothing and a
     *     release is no click. A running drag goes on.
     * @param float $pixelScale screen units per logical pixel (the UI scale factor)
     * @param (Closure(int, Vec2): bool)|null $canGrab asked on a press (button, pointer) whether it
     *     may move the camera; false leaves it to somebody else, such as an editor
     * @param int|string|null $view anything naming what is shown; a drag ends when it or the camera changes
     * @return ?PointerClick a click released in this frame
     */
    public function update(
        GroundCamera $camera,
        InputInterface $input,
        ?ScreenPointUnprojector $unprojector,
        bool $overUi = false,
        float $pixelScale = 1.0,
        ?Closure $canGrab = null,
        int|string|null $view = null,
    ): ?PointerClick {
        $pointer = $input->getMousePosition();
        if ($this->grab !== null && ($this->grabbedCamera !== $camera || $this->grabbedView !== $view)) {
            $this->cancel();
        }
        if ($this->grab === null && !$overUi) {
            $this->press($camera, $input, $pointer, $canGrab, $view);
        }
        $click = $this->drag($camera, $input, $unprojector, $pointer, $overUi, $pixelScale > 0.0 ? $pixelScale : 1.0);
        if (!$overUi) {
            $max = $this->config->maxScroll;
            $scroll = max(-$max, min($max, $input->getScrollY()));
            if ($scroll !== 0.0) {
                $camera->zoomBy(
                    $scroll,
                    $unprojector?->screenToGround($pointer->x, $pointer->y, $camera->groundHeight()),
                );
            }
        }

        return $click;
    }

    /** Let go of the view; the held button does nothing until it is pressed again. */
    public function cancel(): void
    {
        $this->grab = null;
        $this->grabbedAt = null;
        $this->grabbedCamera = null;
        $this->grabbedView = null;
        $this->dragging = false;
        $this->orbiting = false;
    }

    /** The button that holds the view, null while none does. */
    public function grabbedButton(): ?int
    {
        return $this->grab;
    }

    /** Whether the held button has moved the pointer far enough to move the camera. */
    public function isDragging(): bool
    {
        return $this->dragging;
    }

    /** Whether the held button turns and tilts instead of panning. */
    public function isOrbiting(): bool
    {
        return $this->orbiting;
    }

    /** @param (Closure(int, Vec2): bool)|null $canGrab */
    private function press(
        GroundCamera $camera,
        InputInterface $input,
        Vec2 $pointer,
        ?Closure $canGrab,
        int|string|null $view,
    ): void {
        $buttons = array_merge($this->config->panButtons, $this->config->orbitButtons);
        // Two buttons in one frame: the lower number wins, whatever order the config lists them in.
        sort($buttons);
        foreach ($buttons as $button) {
            if (!$input->isMouseButtonPressed($button) || ($canGrab !== null && !$canGrab($button, $pointer))) {
                continue;
            }
            $this->grab = $button;
            $this->grabbedAt = $pointer;
            $this->grabbedCamera = $camera;
            $this->grabbedView = $view;
            $this->orbiting = $camera instanceof OrbitingCamera
                && (in_array($button, $this->config->orbitButtons, true)
                    || in_array($button, $this->config->modifiedOrbitButtons, true) && $this->modifierHeld($input));
            $this->dragging = in_array($button, $this->config->immediateButtons, true);

            return;
        }
    }

    private function drag(
        GroundCamera $camera,
        InputInterface $input,
        ?ScreenPointUnprojector $unprojector,
        Vec2 $pointer,
        bool $overUi,
        float $pixelScale,
    ): ?PointerClick {
        $button = $this->grab;
        $from = $this->grabbedAt;
        if ($button === null || $from === null) {
            return null;
        }
        $this->dragging = $this->dragging
            || hypot($pointer->x - $from->x, $pointer->y - $from->y) > $this->config->dragThreshold * $pixelScale;
        if ($this->dragging && !$from->equals($pointer)) {
            if ($this->orbiting && $camera instanceof OrbitingCamera) {
                // The scene follows the pointer; dragging down looks down more steeply.
                $camera->orbit(
                    -($pointer->x - $from->x) / $pixelScale * $this->config->yawDegreesPerPixel,
                    ($pointer->y - $from->y) / $pixelScale * $this->config->pitchDegreesPerPixel,
                );
            } else {
                $old = $unprojector?->screenToGround($from->x, $from->y, $camera->groundHeight());
                $new = $unprojector?->screenToGround($pointer->x, $pointer->y, $camera->groundHeight());
                if ($old !== null && $new !== null) {
                    $camera->pan($old->x - $new->x, $old->z - $new->z);
                }
            }
            $this->grabbedAt = $pointer;
        }
        if ($input->isMouseButtonDown($button)) {
            return null;
        }
        $click = !$this->dragging && !$overUi && in_array($button, $this->config->clickButtons, true)
            ? new PointerClick($button, $pointer)
            : null;
        $this->cancel();

        return $click;
    }

    private function modifierHeld(InputInterface $input): bool
    {
        foreach ($this->config->orbitModifierKeys as $key) {
            if ($input->isKeyDown($key)) {
                return true;
            }
        }

        return false;
    }
}
