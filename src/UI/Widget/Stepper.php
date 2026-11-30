<?php

declare(strict_types=1);

namespace PHPolygon\UI\Widget;

use Closure;
use PHPolygon\Math\SteppedValue;
use PHPolygon\UI\UIStyle;

/**
 * An amount control: a minus button, the value and a plus button in a row, for
 * quantities too coarse or too wide in range for a {@see Slider}. Values move in
 * multiples of {@see $step} within {@see $min}..{@see $max} ({@see SteppedValue}).
 *
 * A press emits 'step' (int -1 or +1) and, if the value moved, 'change' (int). A
 * host that rebuilds its UI from its own state sets $value every time and applies
 * the change itself.
 *
 * The three parts are ordinary widgets: size them, give them ids for focus and
 * screen readers ({@see Widget::$accessibleId}) and an accessible label ("-" and
 * "+" say little). Buttons the host passes in (its own button class) are not
 * wired: the host calls {@see nudge()} from them. The value text comes from
 * {@see setFormatter()}.
 */
final class Stepper extends HBox implements SelfComposedWidget
{
    public int $value = 0;
    public int $min = 0;
    public int $max = PHP_INT_MAX;
    public int $step = 1;
    /** Grey out the button that cannot move the value any further. False leaves `enabled` to the host. */
    public bool $disableAtLimits = true;

    private readonly Button $less;
    private readonly Label $display;
    private readonly Button $more;

    /** @var (Closure(int): string)|null */
    private ?Closure $formatter = null;

    public function __construct(?Button $less = null, ?Label $display = null, ?Button $more = null, float $spacing = 4.0)
    {
        parent::__construct($spacing);
        $this->crossAlign = 'center';
        $this->less = $less ?? $this->button("\u{2212}", -1);
        $this->display = $display ?? $this->label();
        $this->more = $more ?? $this->button('+', 1);
        $this->addChild($this->less);
        $this->addChild($this->display);
        $this->addChild($this->more);
    }

    public function less(): Button
    {
        return $this->less;
    }

    public function display(): Label
    {
        return $this->display;
    }

    public function more(): Button
    {
        return $this->more;
    }

    /** @param (Closure(int): string)|null $formatter value to text; null = the plain number */
    public function setFormatter(?Closure $formatter): static
    {
        $this->formatter = $formatter;
        $this->refresh();

        return $this;
    }

    /** One press of minus (-1) or plus (+1); several steps at once with a larger number. */
    public function nudge(int $steps): void
    {
        if (!$this->enabled || $steps === 0) {
            return;
        }
        $this->emit('step', $steps);
        $next = SteppedValue::step($this->value, $steps, $this->step, $this->min, $this->max);
        if ($next !== $this->value) {
            $this->value = $next;
            $this->refresh();
            $this->emit('change', $next);
        }
    }

    /** Bring the text and the buttons up to date after properties changed; measure() does it too. */
    public function refresh(): void
    {
        $this->display->text = $this->formatter === null ? (string) $this->value : ($this->formatter)($this->value);
        if ($this->disableAtLimits) {
            $this->less->enabled = $this->enabled && $this->value > min($this->min, $this->max);
            $this->more->enabled = $this->enabled && $this->value < $this->max;
        }
    }

    public function measure(float $availableWidth, float $availableHeight, UIStyle $style): void
    {
        $this->refresh();
        parent::measure($availableWidth, $availableHeight, $style);
    }

    private function button(string $label, int $direction): Button
    {
        $button = new Button($label);
        $button->on('click', function () use ($direction): void {
            $this->nudge($direction);
        });

        return $button;
    }

    private function label(): Label
    {
        $label = new Label();
        $label->align = 'center';
        $label->valign = 'center';
        $label->sizing = Sizing::fixed(64.0, 24.0);

        return $label;
    }
}
