<?php

declare(strict_types=1);

namespace PHPolygon\Tests\UI\Widget;

use PHPolygon\Math\Rect;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\NullRenderer2D;
use PHPolygon\UI\UIStyle;
use PHPolygon\UI\Widget\Button;
use PHPolygon\UI\Widget\Label;
use PHPolygon\UI\Widget\WidgetSerializer;
use PHPUnit\Framework\TestCase;

/** Records every draw call a button makes, in order. */
final class ButtonCallRecorder extends NullRenderer2D
{
    /** @var list<array<string, mixed>> */
    public array $calls = [];

    public function drawRoundedRect(float $x, float $y, float $w, float $h, float $radius, Color $color): void
    {
        $this->calls[] = ['op' => 'fill', 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h, 'color' => $color];
    }

    public function drawRoundedRectOutline(float $x, float $y, float $w, float $h, float $radius, Color $color, float $lineWidth = 1.0): void
    {
        $this->calls[] = ['op' => 'border', 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h, 'color' => $color, 'lw' => $lineWidth];
    }

    public function drawRect(float $x, float $y, float $w, float $h, Color $color): void
    {
        $this->calls[] = ['op' => 'rect', 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h, 'color' => $color];
    }

    public function drawText(string $text, float $x, float $y, float $size, Color $color): void
    {
        $this->calls[] = ['op' => 'text', 'text' => $text, 'x' => $x, 'y' => $y, 'color' => $color];
    }

    /** @return list<string> */
    public function ops(): array
    {
        return array_map(static fn(array $c): string => (string) $c['op'], $this->calls);
    }

    /** @return array<string, mixed> */
    public function first(string $op): array
    {
        foreach ($this->calls as $c) {
            if ($c['op'] === $op) {
                return $c;
            }
        }
        throw new \RuntimeException("no $op call");
    }
}

class ButtonVariantTest extends TestCase
{
    private UIStyle $style;

    protected function setUp(): void
    {
        $this->style = UIStyle::dark();
    }

    private function button(?string $variant, bool $hovered = false, bool $pressed = false, bool $enabled = true): Button
    {
        $b = new Button('Save');
        if ($variant !== null) {
            $b->variant = $variant;
        }
        $b->hovered = $hovered;
        $b->pressed = $pressed;
        $b->enabled = $enabled;
        $b->setBounds(new Rect(10.0, 20.0, 120.0, 30.0));

        return $b;
    }

    private function draw(Button $b): ButtonCallRecorder
    {
        $r = new ButtonCallRecorder();
        $b->draw($r, $this->style);

        return $r;
    }

    private function assertColor(Color $expected, mixed $actual): void
    {
        $this->assertInstanceOf(Color::class, $actual);
        $this->assertEqualsWithDelta($expected->r, $actual->r, 1e-9);
        $this->assertEqualsWithDelta($expected->g, $actual->g, 1e-9);
        $this->assertEqualsWithDelta($expected->b, $actual->b, 1e-9);
        $this->assertEqualsWithDelta($expected->a, $actual->a, 1e-9);
    }

    public function test_ghost_draw_calls_are_unchanged_without_variant(): void
    {
        $s = $this->style;

        $rest = $this->draw($this->button(null));
        $this->assertSame(['text'], $rest->ops());
        $this->assertColor($s->textColor, $rest->first('text')['color']);

        $hover = $this->draw($this->button(null, hovered: true));
        $this->assertSame(['fill', 'text'], $hover->ops());
        $this->assertColor($s->hoverColor, $hover->first('fill')['color']);

        $press = $this->draw($this->button(null, hovered: true, pressed: true));
        $this->assertColor($s->hoverColor->lighten(0.10), $press->first('fill')['color']);

        $off = $this->draw($this->button(null, hovered: true, enabled: false));
        $this->assertSame(['text'], $off->ops());
        $this->assertColor($s->textColor->withAlpha(0.5), $off->first('text')['color']);
        $this->assertSame(70.0, $off->first('text')['x']);
        $this->assertSame(35.0, $off->first('text')['y']);
    }

    public function test_unknown_variant_draws_as_ghost(): void
    {
        foreach ([[false, false], [true, false], [true, true]] as [$h, $p]) {
            $a = $this->draw($this->button(null, $h, $p));
            $b = $this->draw($this->button('nonsense', $h, $p));
            $this->assertEquals($a->calls, $b->calls);
        }
    }

    public function test_primary_fill_and_label_colours(): void
    {
        $s = $this->style;
        $rest = $this->draw($this->button(Button::VARIANT_PRIMARY));
        $this->assertSame(['fill', 'text'], $rest->ops());
        $this->assertColor($s->accentColor, $rest->first('fill')['color']);
        $this->assertColor($s->onAccentColor, $rest->first('text')['color']);

        $hover = $this->draw($this->button(Button::VARIANT_PRIMARY, hovered: true));
        $this->assertColor($s->accentColor->lighten(0.08), $hover->first('fill')['color']);
        $press = $this->draw($this->button(Button::VARIANT_PRIMARY, hovered: true, pressed: true));
        $this->assertColor($s->accentColor->lighten(0.16), $press->first('fill')['color']);
    }

    public function test_primary_disabled(): void
    {
        $r = $this->draw($this->button(Button::VARIANT_PRIMARY, hovered: true, enabled: false));
        $this->assertColor($this->style->disabledColor, $r->first('fill')['color']);
        $this->assertColor($this->style->disabledTextColor, $r->first('text')['color']);
    }

    public function test_secondary_border_text_and_hover(): void
    {
        $s = $this->style;
        $rest = $this->draw($this->button(Button::VARIANT_SECONDARY));
        $this->assertSame(['border', 'text'], $rest->ops());
        $this->assertColor($s->borderColor, $rest->first('border')['color']);
        $this->assertSame($s->borderWidth, $rest->first('border')['lw']);
        $this->assertColor($s->textColor, $rest->first('text')['color']);

        $hover = $this->draw($this->button(Button::VARIANT_SECONDARY, hovered: true));
        $this->assertSame(['fill', 'border', 'text'], $hover->ops());
        $this->assertColor($s->hoverColor, $hover->first('fill')['color']);

        $press = $this->draw($this->button(Button::VARIANT_SECONDARY, hovered: true, pressed: true));
        $this->assertColor($s->hoverColor->lighten(0.10), $press->first('fill')['color']);
    }

    public function test_secondary_disabled_dims_border_and_text(): void
    {
        $s = $this->style;
        $r = $this->draw($this->button(Button::VARIANT_SECONDARY, hovered: true, enabled: false));
        $this->assertSame(['border', 'text'], $r->ops());
        $this->assertColor($s->borderColor->withAlpha($s->borderColor->a * 0.5), $r->first('border')['color']);
        $this->assertColor($s->textColor->withAlpha(0.5), $r->first('text')['color']);
    }

    public function test_danger_uses_danger_colour(): void
    {
        $s = $this->style;
        $rest = $this->draw($this->button(Button::VARIANT_DANGER));
        $this->assertSame(['border', 'text'], $rest->ops());
        $this->assertColor($s->dangerColor, $rest->first('border')['color']);
        $this->assertColor($s->dangerColor, $rest->first('text')['color']);

        $hover = $this->draw($this->button(Button::VARIANT_DANGER, hovered: true));
        $this->assertColor($s->dangerColor->withAlpha(0.18), $hover->first('fill')['color']);

        $off = $this->draw($this->button(Button::VARIANT_DANGER, hovered: true, enabled: false));
        $this->assertSame(['border', 'text'], $off->ops());
        $this->assertColor($s->dangerColor->withAlpha(0.5), $off->first('text')['color']);
    }

    public function test_link_has_underline_sized_to_text(): void
    {
        $s = $this->style;
        $r = $this->draw($this->button(Button::VARIANT_LINK));
        $this->assertSame(['text', 'rect'], $r->ops());
        $w = Label::textWidth('Save', $s->fontSize);
        $line = $r->first('rect');
        $this->assertEqualsWithDelta($w, $line['w'], 1e-9);
        $this->assertSame(1.0, $line['h']);
        $this->assertEqualsWithDelta(10.0 + (120.0 - $w) / 2.0, $line['x'], 1e-9);
        $this->assertColor($s->accentColor, $r->first('text')['color']);
        $this->assertColor($s->accentColor, $line['color']);

        $hover = $this->draw($this->button(Button::VARIANT_LINK, hovered: true));
        $this->assertColor($s->accentColor->lighten(0.15), $hover->first('text')['color']);

        $off = $this->draw($this->button(Button::VARIANT_LINK, enabled: false));
        $this->assertColor($s->accentColor->withAlpha(0.5), $off->first('text')['color']);
    }

    public function test_link_underline_follows_align(): void
    {
        $w = Label::textWidth('Save', $this->style->fontSize);
        $b = $this->button(Button::VARIANT_LINK);
        $b->align = 'left';
        $this->assertEqualsWithDelta(10.0 + $b->padding->left, $this->draw($b)->first('rect')['x'], 1e-9);
        $b->align = 'right';
        $this->assertEqualsWithDelta(130.0 - $b->padding->right - $w, $this->draw($b)->first('rect')['x'], 1e-9);
    }

    public function test_flat_suppresses_fill_and_border_but_keeps_label(): void
    {
        $p = $this->button(Button::VARIANT_PRIMARY);
        $p->flat = true;
        $this->assertSame(['text'], $this->draw($p)->ops());

        $d = $this->button(Button::VARIANT_DANGER, hovered: true);
        $d->flat = true;
        $this->assertSame(['text'], $this->draw($d)->ops());
    }

    public function test_variant_does_not_change_measure(): void
    {
        $a = new Button('Save');
        $b = new Button('Save');
        $b->variant = Button::VARIANT_PRIMARY;
        $a->measure(500.0, 500.0, $this->style);
        $b->measure(500.0, 500.0, $this->style);
        $this->assertSame($a->getMeasuredWidth(), $b->getMeasuredWidth());
        $this->assertSame($a->getMeasuredHeight(), $b->getMeasuredHeight());
    }

    public function test_variant_round_trips_through_serializer(): void
    {
        $ser = new WidgetSerializer();
        $b = new Button('Go');
        $b->variant = Button::VARIANT_DANGER;
        $data = $ser->toArray($b);
        $this->assertSame('danger', $data['variant']);
        $back = $ser->fromArray($data);
        $this->assertInstanceOf(Button::class, $back);
        $this->assertSame('danger', $back->variant);

        // The default is omitted from compact output and survives a round trip.
        $this->assertArrayNotHasKey('variant', $ser->toArray(new Button('Go')));
        $plain = $ser->fromArray($ser->toArray(new Button('Go')));
        $this->assertInstanceOf(Button::class, $plain);
        $this->assertSame('ghost', $plain->variant);
    }

    public function test_variant_is_bindable(): void
    {
        $ser = new WidgetSerializer();
        $w = $ser->fromArray(['_widget' => Button::class, 'label' => 'x', 'variant' => ['$bind' => 'ui.kind']]);
        $this->assertSame(['variant' => 'ui.kind'], $w->bindings);
        $this->assertSame(['$bind' => 'ui.kind'], $ser->toArray($w)['variant']);
    }

    public function test_role_colours_exist_and_survive_text_scale(): void
    {
        $s = UIStyle::dark();
        $this->assertNotEquals($s->dangerColor, $s->successColor);
        $this->assertNotEquals($s->onAccentColor, UIStyle::light()->onAccentColor);
        $scaled = $s->withTextScale(2.0);
        $this->assertSame(32.0, $scaled->fontSize);
        $this->assertEquals($s->infoColor, $scaled->infoColor);
        $this->assertEquals($s->warningColor, $scaled->warningColor);
    }
}
