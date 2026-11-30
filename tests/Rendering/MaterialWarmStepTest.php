<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\TestCase;
use PHPolygon\Rendering\MaterialWarmStep;

final class MaterialWarmStepTest extends TestCase
{
    public function testLabelAndFractionFollowTheProgressHelpers(): void
    {
        $step = new MaterialWarmStep(3, 6, 'default@+cutout', 12.5);
        self::assertSame('Compiling materials 3 / 6 (50 %)', $step->label());
        self::assertSame('Building 3 / 6 (50 %)', $step->label('Building'));
        self::assertEqualsWithDelta(0.74, $step->fraction(0.5, 0.98), 1e-9);
    }

    public function testTheLastStepFillsTheBar(): void
    {
        $step = new MaterialWarmStep(6, 6, 'default_mrt@+cutout', 1.0);
        self::assertSame('Compiling materials 6 / 6 (100 %)', $step->label());
        self::assertEqualsWithDelta(0.98, $step->fraction(0.5, 0.98), 1e-9);
    }
}
