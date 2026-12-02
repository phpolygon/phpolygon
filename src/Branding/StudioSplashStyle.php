<?php

declare(strict_types=1);

namespace PHPolygon\Branding;

use PHPolygon\Rendering\Color;

/**
 * Look of a {@see CodeStreamStudioSplash}: studio name, palette, accent and
 * the vocabulary of the code stream. Immutable; the engine ships no studio
 * and no game, a game passes its own values or starts from a preset.
 *
 * Palette rule of the presets: a constant core (deep petrol background,
 * warm off-white wordmark) plus exactly ONE accent. The accent colours the
 * first letter of every word of the studio name and, dimmed, the code
 * stream, so two accents never appear in the same splash.
 */
final class StudioSplashStyle
{
    /** Deep petrol, a tiny blue lift on near-black (#0A1217). */
    public const array BACKGROUND = [0.04, 0.07, 0.09];

    /** Warm off-white (#F2F2EB). */
    public const array FOREGROUND = [0.95, 0.95, 0.92];

    /** Signal mint (#4DD9BF). */
    public const array ACCENT_MINT = [0.30, 0.85, 0.75];

    /** Rescue gold (#F5D475). */
    public const array ACCENT_GOLD = [0.96, 0.83, 0.46];

    /** Alpha of the accent for the code stream; the master fade scales it further. */
    public const float STREAM_ALPHA = 0.45;

    /**
     * @param string       $studioName   Wordmark text. The first letter of each
     *                                   word is drawn in the accent colour.
     * @param Color        $background   Full-viewport fill.
     * @param Color        $foreground   Wordmark and attribution text.
     * @param Color        $accent       The single accent colour.
     * @param Color        $streamColor  Code stream tint (usually a dimmed accent).
     * @param list<string> $streamTokens Title-specific tokens mixed into the
     *                                   code stream (identifiers, symbols). Empty
     *                                   keeps only the generic vocabulary.
     * @param string       $attribution  Optional quiet line at the bottom edge,
     *                                   e.g. technology credits. '' = none.
     * @param string       $wordmarkFontId Font id for the wordmark.
     * @param string       $streamFontId   Font id for stream and attribution.
     */
    public function __construct(
        public readonly string $studioName,
        public readonly Color $background,
        public readonly Color $foreground,
        public readonly Color $accent,
        public readonly Color $streamColor,
        public readonly array $streamTokens = [],
        public readonly string $attribution = '',
        public readonly string $wordmarkFontId = 'semibold',
        public readonly string $streamFontId = 'regular',
    ) {
    }

    /**
     * Signal Mint accent, the default for new titles.
     *
     * @param list<string> $streamTokens
     */
    public static function mint(string $studioName, array $streamTokens = [], string $attribution = ''): self
    {
        return self::withAccent($studioName, new Color(...self::ACCENT_MINT), $streamTokens, $attribution);
    }

    /**
     * Rescue Gold accent.
     *
     * @param list<string> $streamTokens
     */
    public static function gold(string $studioName, array $streamTokens = [], string $attribution = ''): self
    {
        return self::withAccent($studioName, new Color(...self::ACCENT_GOLD), $streamTokens, $attribution);
    }

    /**
     * Core palette with a custom accent; the stream tint follows the accent.
     *
     * @param list<string> $streamTokens
     */
    public static function withAccent(string $studioName, Color $accent, array $streamTokens = [], string $attribution = ''): self
    {
        return new self(
            studioName: $studioName,
            background: new Color(...self::BACKGROUND),
            foreground: new Color(...self::FOREGROUND),
            accent: $accent,
            streamColor: new Color($accent->r, $accent->g, $accent->b, self::STREAM_ALPHA),
            streamTokens: $streamTokens,
            attribution: $attribution,
        );
    }
}
