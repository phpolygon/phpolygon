<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Material;
use PHPUnit\Framework\TestCase;

/** Material::$windowVaryId: off by default, set by withWindowVaryId(), kept through the other with*() copies. */
final class MaterialWindowVaryIdTest extends TestCase
{
    public function testOffByDefault(): void
    {
        $this->assertSame(-1, (new Material())->windowVaryId);
        $this->assertSame(-1, Material::default()->withWindowGrid(1.2, 1.4, uv: true, vary: true)->windowVaryId);
    }

    public function testWithWindowVaryIdSetsTheComponentAndClamps(): void
    {
        $m = new Material();
        $this->assertSame(2, $m->withWindowVaryId()->windowVaryId);
        $this->assertSame(0, $m->withWindowVaryId(0)->windowVaryId);
        $this->assertSame(2, $m->withWindowVaryId(9)->windowVaryId);
        $this->assertSame(-1, $m->withWindowVaryId(2)->withWindowVaryId(-5)->windowVaryId);
    }

    public function testItSurvivesTheOtherCopies(): void
    {
        $m = (new Material(emission: new Color(1.0, 1.0, 1.0)))->withWindowVaryId(1)->withWindowGrid(1.2, 1.4, uv: true)->withWindowRoom()->withGrime(0.5);

        $this->assertSame(1, $m->windowVaryId);
        $this->assertTrue($m->windowUv);
        $this->assertTrue($m->windowRoom);
    }
}
