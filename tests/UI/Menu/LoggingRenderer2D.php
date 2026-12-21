<?php

declare(strict_types=1);

namespace PHPolygon\Tests\UI\Menu;

use PHPolygon\Math\Vec2;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\NullRenderer2D;

/**
 * NullRenderer2D that writes every 2D draw call into a list of plain strings, in call order. Menu tests
 * compare that list: byte-for-byte against a recorded run for the legacy path, by entry for the new options.
 * Text is 0.6 * size wide per byte (the NullRenderer2D estimate).
 */
final class LoggingRenderer2D extends NullRenderer2D
{
    /** @var list<string> */
    public array $log = [];

    public function drawRect(float $x, float $y, float $w, float $h, Color $color): void
    {
        $this->log[] = sprintf('rect %s %s %s %s %s', self::n($x), self::n($y), self::n($w), self::n($h), self::c($color));
    }

    public function drawRectOutline(float $x, float $y, float $w, float $h, Color $color, float $lineWidth = 1.0): void
    {
        $this->log[] = sprintf('rectOutline %s %s %s %s %s %s', self::n($x), self::n($y), self::n($w), self::n($h), self::c($color), self::n($lineWidth));
    }

    public function drawRoundedRect(float $x, float $y, float $w, float $h, float $radius, Color $color): void
    {
        $this->log[] = sprintf('rounded %s %s %s %s r%s %s', self::n($x), self::n($y), self::n($w), self::n($h), self::n($radius), self::c($color));
    }

    public function drawRoundedRectOutline(float $x, float $y, float $w, float $h, float $radius, Color $color, float $lineWidth = 1.0): void
    {
        $this->log[] = sprintf('roundedOutline %s %s %s %s r%s %s %s', self::n($x), self::n($y), self::n($w), self::n($h), self::n($radius), self::c($color), self::n($lineWidth));
    }

    public function drawLine(Vec2 $from, Vec2 $to, Color $color, float $width = 1.0): void
    {
        $this->log[] = sprintf('line %s,%s %s,%s %s %s', self::n($from->x), self::n($from->y), self::n($to->x), self::n($to->y), self::c($color), self::n($width));
    }

    public function drawText(string $text, float $x, float $y, float $size, Color $color): void
    {
        $this->log[] = sprintf('text "%s" %s %s %s %s', $text, self::n($x), self::n($y), self::n($size), self::c($color));
    }

    public function drawTextBox(string $text, float $x, float $y, float $breakWidth, float $size, Color $color): void
    {
        $this->log[] = sprintf('box "%s" %s %s w%s %s %s', $text, self::n($x), self::n($y), self::n($breakWidth), self::n($size), self::c($color));
    }

    public function drawCircle(float $cx, float $cy, float $r, Color $color): void
    {
        $this->log[] = sprintf('circle %s %s %s %s', self::n($cx), self::n($cy), self::n($r), self::c($color));
    }

    public function drawCircleOutline(float $cx, float $cy, float $r, Color $color, float $lineWidth = 1.0): void
    {
        $this->log[] = sprintf('circleOutline %s %s %s %s %s', self::n($cx), self::n($cy), self::n($r), self::c($color), self::n($lineWidth));
    }

    public function drawArc(float $cx, float $cy, float $r, float $startAngle, float $endAngle, Color $color, int $direction = 0): void
    {
        $this->log[] = sprintf('arc %s %s %s %s %s %s %d', self::n($cx), self::n($cy), self::n($r), self::n($startAngle), self::n($endAngle), self::c($color), $direction);
    }

    public function drawTextCentered(string $text, float $cx, float $cy, float $size, Color $color): void
    {
        $this->log[] = sprintf('textCentered "%s" %s %s %s %s', $text, self::n($cx), self::n($cy), self::n($size), self::c($color));
    }

    public function drawSprite(\PHPolygon\Rendering\Texture $texture, ?\PHPolygon\Math\Rect $srcRegion, float $x, float $y, float $w, float $h, float $opacity = 1.0): void
    {
        $this->log[] = sprintf('sprite %s %s %s %s %s', self::n($x), self::n($y), self::n($w), self::n($h), self::n($opacity));
    }

    public function pushTransform(\PHPolygon\Math\Mat3 $matrix): void
    {
        $this->log[] = 'pushTransform';
    }

    public function popTransform(): void
    {
        $this->log[] = 'popTransform';
    }

    public function pushScissor(float $x, float $y, float $w, float $h): void
    {
        $this->log[] = sprintf('pushScissor %s %s %s %s', self::n($x), self::n($y), self::n($w), self::n($h));
    }

    public function popScissor(): void
    {
        $this->log[] = 'popScissor';
    }

    public function setGlobalAlpha(float $alpha): void
    {
        $this->log[] = 'alpha ' . self::n($alpha);
    }

    public function setFontRenderScale(float $scale): void
    {
        $this->log[] = 'fontScale ' . self::n($scale);
    }

    public function saveState(): void
    {
        $this->log[] = 'save';
    }

    public function restoreState(): void
    {
        $this->log[] = 'restore';
    }

    public function setFont(string $name): void
    {
        $this->log[] = 'font ' . $name;
    }

    public function setTextAlign(int $align): void
    {
        $this->log[] = 'align ' . $align;
    }

    /** @return list<string> entries that start with $kind */
    public function of(string $kind): array
    {
        return array_values(array_filter($this->log, static fn(string $line): bool => str_starts_with($line, $kind . ' ')));
    }

    private static function n(float $v): string
    {
        return rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.');
    }

    private static function c(Color $c): string
    {
        return sprintf('#%s,%s,%s,%s', self::n($c->r), self::n($c->g), self::n($c->b), self::n($c->a));
    }
}
