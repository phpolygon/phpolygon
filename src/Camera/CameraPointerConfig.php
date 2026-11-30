<?php

declare(strict_types=1);

namespace PHPolygon\Camera;

use InvalidArgumentException;
use PHPolygon\Runtime\KeyModifiers;

/**
 * Which mouse buttons and keys move a camera through {@see CameraPointerControl},
 * and how sensitive that is. Buttons use the GLFW numbers (0 left, 1 right,
 * 2 middle). Immutable.
 *
 * Defaults: left drags pan (a press without a drag is a click), right drags orbit,
 * the middle button pans at once and orbits with Shift held.
 */
final readonly class CameraPointerConfig
{
    public const BUTTON_LEFT = 0;
    public const BUTTON_RIGHT = 1;
    public const BUTTON_MIDDLE = 2;

    /**
     * @param list<int> $panButtons buttons that drag the ground
     * @param list<int> $orbitButtons buttons that turn and tilt; they pan a camera that cannot orbit
     * @param list<int> $modifiedOrbitButtons pan buttons that orbit while a modifier key is held at the press
     * @param list<int> $orbitModifierKeys keys of which any one counts as the modifier
     * @param list<int> $clickButtons buttons whose release without a drag is reported as a click
     * @param list<int> $immediateButtons buttons that drag from the first pixel and so never click
     * @param float $dragThreshold how far the pointer may travel during a click, in logical pixels
     * @param float $yawDegreesPerPixel orbit sensitivity per logical pixel; negative inverts
     * @param float $pitchDegreesPerPixel tilt sensitivity per logical pixel; negative inverts
     * @param float $maxScroll largest wheel movement that counts in one frame
     */
    public function __construct(
        public array $panButtons = [self::BUTTON_LEFT, self::BUTTON_MIDDLE],
        public array $orbitButtons = [self::BUTTON_RIGHT],
        public array $modifiedOrbitButtons = [self::BUTTON_MIDDLE],
        public array $orbitModifierKeys = [KeyModifiers::KEY_LEFT_SHIFT, KeyModifiers::KEY_RIGHT_SHIFT],
        public array $clickButtons = [self::BUTTON_LEFT],
        public array $immediateButtons = [self::BUTTON_MIDDLE],
        public float $dragThreshold = 6.0,
        public float $yawDegreesPerPixel = 0.35,
        public float $pitchDegreesPerPixel = 0.35,
        public float $maxScroll = 5.0,
    ) {
        self::ensure(array_intersect($panButtons, $orbitButtons) === [], 'a button cannot both pan and orbit');
        self::ensure(array_diff($modifiedOrbitButtons, $panButtons) === [], 'modifiedOrbitButtons must be pan buttons');
        $dragButtons = array_merge($panButtons, $orbitButtons);
        self::ensure(array_diff($clickButtons, $dragButtons) === [], 'clickButtons must pan or orbit');
        self::ensure(array_diff($immediateButtons, $dragButtons) === [], 'immediateButtons must pan or orbit');
        self::ensure(array_intersect($clickButtons, $immediateButtons) === [], 'an immediate button never clicks');
        self::ensure($dragThreshold >= 0.0, 'dragThreshold must be >= 0');
        self::ensure($maxScroll >= 0.0, 'maxScroll must be >= 0');
        self::ensure(is_finite($yawDegreesPerPixel) && is_finite($pitchDegreesPerPixel), 'sensitivities must be finite');
    }

    private static function ensure(bool $holds, string $message): void
    {
        if (!$holds) {
            throw new InvalidArgumentException("CameraPointerConfig: {$message}.");
        }
    }
}
