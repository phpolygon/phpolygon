<?php

declare(strict_types=1);

namespace PHPolygon\Tests\UI;

use PHPUnit\Framework\TestCase;
use PHPolygon\Math\Rect;
use PHPolygon\UI\UIStyle;
use PHPolygon\UI\Widget\Button;
use PHPolygon\UI\Widget\Label;
use PHPolygon\UI\Widget\Stepper;
use PHPolygon\UI\Widget\WidgetCodeGenerator;
use PHPolygon\UI\Widget\WidgetSerializer;

final class StepperTest extends TestCase
{
    private static function stepper(int $value, int $min, int $max, int $step): Stepper
    {
        $stepper = new Stepper();
        $stepper->value = $value;
        $stepper->min = $min;
        $stepper->max = $max;
        $stepper->step = $step;
        $stepper->refresh();

        return $stepper;
    }

    public function testPressesStepInMultiplesAndReport(): void
    {
        $stepper = self::stepper(7300, 5000, 100000, 5000);
        $events = [];
        $stepper->on('step', function (int $direction) use (&$events): void { $events[] = "step $direction"; });
        $stepper->on('change', function (int $value) use (&$events): void { $events[] = "change $value"; });

        $stepper->more()->emit('click');
        self::assertSame(10000, $stepper->value);
        $stepper->less()->emit('click');
        $stepper->less()->emit('click');
        self::assertSame(5000, $stepper->value);
        self::assertSame(['step 1', 'change 10000', 'step -1', 'change 5000', 'step -1'], $events);
    }

    public function testButtonsGreyOutAtTheLimits(): void
    {
        $stepper = self::stepper(0, 0, 2, 1);
        self::assertFalse($stepper->less()->enabled);
        self::assertTrue($stepper->more()->enabled);
        $stepper->nudge(5);
        self::assertSame(2, $stepper->value);
        self::assertTrue($stepper->less()->enabled);
        self::assertFalse($stepper->more()->enabled);
    }

    public function testLimitsCanBeLeftToTheHost(): void
    {
        $stepper = new Stepper();
        $stepper->disableAtLimits = false;
        $stepper->refresh();

        self::assertTrue($stepper->less()->enabled);
    }

    public function testADisabledStepperDoesNothing(): void
    {
        $stepper = self::stepper(1, 0, 5, 1);
        $stepper->enabled = false;
        $stepper->refresh();
        $stepper->nudge(1);

        self::assertSame(1, $stepper->value);
        self::assertFalse($stepper->more()->enabled);
    }

    public function testTheFormatterWritesTheText(): void
    {
        $stepper = self::stepper(3, 0, 8, 1);
        self::assertSame('3', $stepper->display()->text);
        $stepper->setFormatter(static fn (int $v): string => "$v of 8");
        self::assertSame('3 of 8', $stepper->display()->text);
        $stepper->nudge(1);
        self::assertSame('4 of 8', $stepper->display()->text);
    }

    public function testHostButtonsAreUsedAndLeftUnwired(): void
    {
        $less = new Button('less');
        $display = new Label();
        $more = new Button('more');
        $stepper = new Stepper($less, $display, $more);
        $stepper->max = 5;

        self::assertSame([$less, $display, $more], $stepper->getChildren());
        $more->emit('click');
        self::assertSame(0, $stepper->value);
        $stepper->nudge(1);
        self::assertSame(1, $stepper->value);
        self::assertSame('1', $display->text);
    }

    public function testLaysOutThreePartsInARow(): void
    {
        $stepper = self::stepper(1, 0, 5, 1);
        $style = new UIStyle();
        $stepper->measure(300.0, 40.0, $style);
        $stepper->setBounds(new Rect(0.0, 0.0, 300.0, 40.0));
        $stepper->layout($style);

        $x = array_map(static fn ($w): float => $w->getBounds()->x, $stepper->getChildren());
        self::assertTrue($x[0] < $x[1] && $x[1] < $x[2]);
    }

    public function testSerialisationDoesNotDoubleTheParts(): void
    {
        $serializer = new WidgetSerializer();
        $stepper = self::stepper(4, 1, 9, 2);
        $data = $serializer->toArray($stepper);
        self::assertArrayNotHasKey('children', $data);

        $copy = $serializer->fromArray($data);
        self::assertInstanceOf(Stepper::class, $copy);
        self::assertCount(3, $copy->getChildren());
        self::assertSame([4, 1, 9, 2], [$copy->value, $copy->min, $copy->max, $copy->step]);

        $copy = $serializer->fromArray($data + ['children' => [['_widget' => Label::class]]]);
        self::assertCount(3, $copy->getChildren());

        $code = (new WidgetCodeGenerator())->generate($data + ['children' => [['_widget' => Label::class]]], 'Layout', 'App');
        self::assertStringNotContainsString('addChild', $code);
    }
}
