<?php

declare(strict_types=1);

namespace PHPolygon\Branding;

use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Renderer2DInterface;

/**
 * Configurable studio-intro splash: a horizontal code stream across the whole
 * viewport (each row scrolling independently, deterministic per row) with the
 * studio wordmark typing itself out on top, a blinking caret, a short hold and
 * a fade-out together with the stream.
 *
 * Name, palette, accent and title-specific stream tokens come from a
 * {@see StudioSplashStyle}; the engine holds no studio and no game values.
 *
 * Pure function of `$elapsed`: no clock, no global random state, so a frame can
 * be reproduced headless. Draws only through Renderer2DInterface and leaves the
 * frame lifecycle, input and skipping to the engine.
 *
 * Visible length is fadeIn + animation + hold + fadeOut (3.8 s by default).
 */
final class CodeStreamStudioSplash implements StudioSplashInterface
{
    private readonly float $fadeInSeconds;
    private readonly float $animationSeconds;
    private readonly float $holdSeconds;
    private readonly float $fadeOutSeconds;
    private readonly float $skipGuardSeconds;
    private readonly float $wordmarkFontSize;
    private readonly int $rowCount;

    /** Seconds per typed wordmark character; the word is complete after 70% of the animation. */
    private readonly float $charSeconds;

    /** @var list<string> Wordmark split into characters (UTF-8 safe). */
    private readonly array $wordmarkChars;

    /** @var array<int, bool> Index of every character that starts a word (gets the accent). */
    private readonly array $accentIndices;

    /** @var array<int, array{fontSize:int, speed:float, dir:int, brightness:float, text:string}> */
    private readonly array $rows;

    /**
     * Per-row text width cache, filled on the first render() once the
     * renderer's font is known.
     *
     * @var array<int, float>
     */
    private array $rowTextWidths = [];

    public function __construct(
        private readonly StudioSplashStyle $style,
        float $fadeInSeconds = 0.30,
        float $animationSeconds = 2.5,
        float $holdSeconds = 0.6,
        float $fadeOutSeconds = 0.40,
        float $skipGuardSeconds = 0.4,
        float $wordmarkFontSize = 84.0,
        int $rowCount = 22,
    ) {
        $this->fadeInSeconds = max(0.0, $fadeInSeconds);
        $this->animationSeconds = max(0.1, $animationSeconds);
        $this->holdSeconds = max(0.0, $holdSeconds);
        $this->fadeOutSeconds = max(0.0, $fadeOutSeconds);
        $this->skipGuardSeconds = max(0.0, $skipGuardSeconds);
        $this->wordmarkFontSize = max(16.0, $wordmarkFontSize);
        $this->rowCount = max(4, min(64, $rowCount));

        $chars = preg_split('//u', $style->studioName, -1, PREG_SPLIT_NO_EMPTY);
        $this->wordmarkChars = $chars === false ? [] : $chars;

        $accent = [];
        $wordStart = true;
        foreach ($this->wordmarkChars as $i => $ch) {
            if (trim($ch) === '') {
                $wordStart = true;
                continue;
            }
            if ($wordStart) {
                $accent[$i] = true;
            }
            $wordStart = false;
        }
        $this->accentIndices = $accent;

        $this->charSeconds = ($this->animationSeconds * 0.70) / max(1, count($this->wordmarkChars));
        $this->rows = $this->buildRows();
    }

    public function getStyle(): StudioSplashStyle
    {
        return $this->style;
    }

    public function getDuration(): float
    {
        return $this->fadeInSeconds
             + $this->animationSeconds
             + $this->holdSeconds
             + $this->fadeOutSeconds;
    }

    public function isSkippable(float $elapsed): bool
    {
        return $elapsed >= $this->skipGuardSeconds;
    }

    public function render(Renderer2DInterface $renderer, float $elapsed): void
    {
        $total = $this->getDuration();
        $clamped = max(0.0, min($total, $elapsed));

        // Master alpha: linear fade-in / fade-out.
        if ($clamped < $this->fadeInSeconds && $this->fadeInSeconds > 0.0) {
            $alpha = $clamped / $this->fadeInSeconds;
        } elseif ($clamped > $total - $this->fadeOutSeconds && $this->fadeOutSeconds > 0.0) {
            $alpha = ($total - $clamped) / $this->fadeOutSeconds;
        } else {
            $alpha = 1.0;
        }
        $alpha = max(0.0, min(1.0, $alpha));

        $width = (float)$renderer->getWidth();
        $height = (float)$renderer->getHeight();

        $renderer->drawRect(0.0, 0.0, $width, $height, self::withAlpha($this->style->background, $alpha));

        if ($alpha <= 0.001) {
            return;
        }

        $animElapsed = max(0.0, $clamped - $this->fadeInSeconds);
        $this->drawStream($renderer, $height, $animElapsed, $alpha);
        $this->drawWordmark($renderer, $width, $height, $animElapsed, $alpha);
        $this->drawAttribution($renderer, $width, $height, $alpha);
    }

    /**
     * Quiet line centred near the bottom edge on a background strip so the
     * stream does not run through it. Foreground at reduced alpha: present,
     * never competing with the wordmark.
     */
    private function drawAttribution(Renderer2DInterface $renderer, float $width, float $height, float $masterAlpha): void
    {
        $text = $this->style->attribution;
        if ($text === '') {
            return;
        }
        if ($this->style->streamFontId !== '') {
            $renderer->setFont($this->style->streamFontId);
        }
        $size = 15.0;
        $cy = $height - 36.0;
        $textW = $renderer->measureText($text, $size)->width;
        $renderer->drawRect(
            $width / 2.0 - $textW / 2.0 - 18.0,
            $cy - $size / 2.0 - 8.0,
            $textW + 36.0,
            $size + 16.0,
            self::withAlpha($this->style->background, 0.85 * $masterAlpha),
        );
        $renderer->drawTextCentered($text, $width / 2.0, $cy, $size, self::withAlpha($this->style->foreground, 0.6 * $masterAlpha));
    }

    // Stream

    /**
     * Pre-compute per-row config. A small inline LCG seeded by the row index
     * keeps the result identical on every launch without touching PHP's
     * global mt_rand state.
     *
     * @return array<int, array{fontSize:int, speed:float, dir:int, brightness:float, text:string}>
     */
    private function buildRows(): array
    {
        $rows = [];
        for ($i = 0; $i < $this->rowCount; $i++) {
            $r = self::lcg(0x9E3779B9 ^ ($i * 0x85EBCA77));

            $r = self::lcg($r);
            $fontSize = 11 + $r % 7;                    // 11..17
            $r = self::lcg($r);
            $speed = 30.0 + (float)($r % 110);          // 30..139 px/s
            $r = self::lcg($r);
            $dir = ($r % 2) === 0 ? -1 : 1;
            $r = self::lcg($r);
            $bright = 0.20 + (float)($r % 50) / 100;    // 0.20..0.69
            $r = self::lcg($r);

            $rows[] = [
                'fontSize' => $fontSize,
                'speed' => $speed,
                'dir' => $dir,
                'brightness' => $bright,
                'text' => $this->generateRowText($r),
            ];
        }
        return $rows;
    }

    /**
     * Concatenate 28 tokens from generic language, title-specific and
     * hex/symbol pools: 50% language, 35% title tokens, 15% noise. Without
     * title tokens that share goes to the language pool.
     */
    private function generateRowText(int $seed): string
    {
        $lang = [
            'function ', 'def ', 'fn ', 'class ', 'return ', '<?php ', 'let ',
            'public ', 'private ', 'static ', '::', '->', 'import ', 'use ',
            'foreach (', 'for ', 'if (', 'elif ', 'match ', 'impl ', 'mut ',
            'const ', 'string ', 'int ', 'float ', 'bool ', '=> ', 'pub ',
            'println!(', 'echo ', 'print(', 'self.', '} ', '{ ', 'async ',
        ];
        $hex = [
            '0xA3F4', '0xDEAD', '0xBEEF', '0xCAFE', '0xFF00', '0x1337',
            '0b1010', 'NULL', 'true', 'false', '++', '--', '==', '!==',
            '~~', '<<', '>>', '&&', '||', '###', '~~~', '...', '[01]',
            '{==}', '##||',
        ];
        $domain = $this->style->streamTokens;
        if ($domain === []) {
            $domain = $lang;
        }

        $tokens = '';
        $rng = $seed;
        for ($t = 0; $t < 28; $t++) {
            $rng = self::lcg($rng);
            $bucket = $rng % 100;
            if ($bucket < 50) {
                $pool = $lang;
            } elseif ($bucket < 85) {
                $pool = $domain;
            } else {
                $pool = $hex;
            }
            $rng = self::lcg($rng);
            $tokens .= $pool[$rng % count($pool)];
            // Occasional separator so neighbouring identifiers do not fuse.
            $rng = self::lcg($rng);
            if ($rng % 4 === 0) {
                $tokens .= ' ';
            }
        }
        return $tokens;
    }

    private function drawStream(Renderer2DInterface $renderer, float $height, float $animElapsed, float $masterAlpha): void
    {
        if ($this->style->streamFontId !== '') {
            $renderer->setFont($this->style->streamFontId);
        }

        $rowSpacing = $height / (float)($this->rowCount + 1);

        foreach ($this->rows as $i => $row) {
            $fontSize = $row['fontSize'];
            $y = $rowSpacing * (float)($i + 1) - (float)$fontSize / 2.0;

            // measureText is renderer-side, so the width is cached on first sight.
            if (!isset($this->rowTextWidths[$i])) {
                $this->rowTextWidths[$i] = $renderer->measureText($row['text'], (float)$fontSize)->width;
            }
            $textW = $this->rowTextWidths[$i];
            if ($textW < 1.0) {
                continue;
            }

            // Draw the string twice, the second copy one text width over, so
            // the wrap is seamless.
            $offset = fmod($animElapsed * $row['speed'], $textW);
            if ($offset < 0.0) {
                $offset += $textW;
            }
            $xLeft = $row['dir'] > 0 ? -$offset : $offset - $textW;
            $xRight = $row['dir'] > 0 ? -$offset + $textW : $offset;

            $color = self::withAlpha($this->style->streamColor, $row['brightness'] * $masterAlpha);
            $renderer->drawText($row['text'], $xLeft, $y, (float)$fontSize, $color);
            $renderer->drawText($row['text'], $xRight, $y, (float)$fontSize, $color);
        }
    }

    // Wordmark

    private function drawWordmark(Renderer2DInterface $renderer, float $width, float $height, float $animElapsed, float $masterAlpha): void
    {
        $totalChars = count($this->wordmarkChars);
        if ($totalChars === 0) {
            return;
        }
        if ($animElapsed >= $this->animationSeconds) {
            $typedChars = $totalChars;
        } else {
            $typedChars = min($totalChars, (int)floor($animElapsed / max(0.0001, $this->charSeconds)));
        }
        if ($typedChars <= 0) {
            return;
        }

        if ($this->style->wordmarkFontId !== '') {
            $renderer->setFont($this->style->wordmarkFontId);
        }
        $fontSize = $this->wordmarkFontSize;
        $cx = $width / 2.0;
        $textY = $height / 2.0 - $fontSize / 2.0;

        $fullWidth = $renderer->measureText($this->style->studioName, $fontSize)->width;

        // Backdrop sized to the full wordmark so it does not grow while typing.
        $padX = 24.0;
        $padY = 14.0;
        $renderer->drawRect(
            $cx - $fullWidth / 2.0 - $padX,
            $textY - $padY,
            $fullWidth + 2.0 * $padX,
            $fontSize + 2.0 * $padY,
            self::withAlpha($this->style->background, 0.78 * $masterAlpha),
        );

        // Per-character drawing keeps the accent in sync with the typed
        // prefix; centring uses the full width so characters never slide.
        // Pair kerning is lost: for aggressively kerned faces measure prefixes.
        $fg = self::withAlpha($this->style->foreground, $masterAlpha);
        $accent = self::withAlpha($this->style->accent, $masterAlpha);

        $cursorX = $cx - $fullWidth / 2.0;
        for ($i = 0; $i < $typedChars; $i++) {
            $ch = $this->wordmarkChars[$i];
            $renderer->drawText($ch, $cursorX, $textY, $fontSize, isset($this->accentIndices[$i]) ? $accent : $fg);
            $cursorX += $renderer->measureText($ch, $fontSize)->width;
        }

        // Blinking caret until the word is complete.
        if ($typedChars < $totalChars && ((int)floor($animElapsed * 3.0)) % 2 === 0) {
            $caretW = max(2.0, $fontSize * 0.06);
            $caretH = $fontSize * 0.85;
            $caretY = $textY + ($fontSize - $caretH) / 2.0 + 2.0;
            $renderer->drawRect($cursorX + 2.0, $caretY, $caretW, $caretH, $accent);
        }
    }

    // Helpers

    /**
     * Park-Miller 31-bit LCG step; result in [1, 2^31 - 2]. The product stays
     * below 2^47, so it never overflows into float and breaks determinism.
     */
    private static function lcg(int $state): int
    {
        $state = $state & 0x7FFFFFFF;
        if ($state <= 0) {
            $state = 1;
        }
        return ($state * 48271) % 0x7FFFFFFF;
    }

    private static function withAlpha(Color $c, float $multiplier): Color
    {
        return new Color($c->r, $c->g, $c->b, $c->a * $multiplier);
    }
}
