<?php

declare(strict_types=1);

namespace PHPolygon\Runtime;

use RuntimeException;

/**
 * The window surface the engine works with. This base class keeps the state and
 * opens nothing on screen; the engine's windows are {@see VioMainWindow}
 * (php-vio) and {@see NullWindow} (headless).
 */
class Window
{
    private bool $fullscreen = false;
    private bool $borderless = false;

    public function __construct(
        protected int $width,
        protected int $height,
        protected string $title,
        protected bool $vsync = true,
        protected bool $resizable = true,
    ) {}

    public function initialize(InputInterface $input): void {}

    public function shouldClose(): bool
    {
        return false;
    }

    public function pollEvents(): void {}

    public function swapBuffers(): void {}

    public function getWidth(): int
    {
        return $this->width;
    }

    public function getHeight(): int
    {
        return $this->height;
    }

    public function getFramebufferWidth(): int
    {
        return $this->width;
    }

    public function getFramebufferHeight(): int
    {
        return $this->height;
    }

    public function getContentScaleX(): float
    {
        return 1.0;
    }

    public function getContentScaleY(): float
    {
        return 1.0;
    }

    public function getPixelRatio(): float
    {
        return 1.0;
    }

    public function getHandle(): object
    {
        throw new RuntimeException('This window has no native handle');
    }

    public function setTitle(string $title): void
    {
        $this->title = $title;
    }

    public function isFullscreen(): bool
    {
        return $this->fullscreen;
    }

    public function isBorderless(): bool
    {
        return $this->borderless;
    }

    public function setFullscreen(): void
    {
        $this->fullscreen = true;
        $this->borderless = false;
    }

    public function setBorderless(): void
    {
        $this->borderless = true;
        $this->fullscreen = false;
    }

    public function setWindowed(): void
    {
        $this->fullscreen = false;
        $this->borderless = false;
    }

    /**
     * Resize the window (only in windowed mode).
     */
    public function setSize(int $width, int $height): void
    {
        $this->width = $width;
        $this->height = $height;
    }

    /**
     * Toggle between fullscreen and windowed mode.
     */
    public function toggleFullscreen(): void
    {
        if ($this->fullscreen) {
            $this->setWindowed();
        } else {
            $this->setFullscreen();
        }
    }

    public function setVsync(bool $vsync): void
    {
        $this->vsync = $vsync;
    }

    public function isVsync(): bool
    {
        return $this->vsync;
    }

    public function setCursorDisabled(): void {}

    public function setCursorNormal(): void {}

    /**
     * Set the window icon ({@see \PHPolygon\Runtime\WindowIcon}). Returns whether
     * the platform took it.
     */
    public function setIcon(\PHPolygon\Icon\WindowIconSet $icon): bool
    {
        return false;
    }

    public function destroy(): void {}

    public function __destruct()
    {
        $this->destroy();
    }
}
