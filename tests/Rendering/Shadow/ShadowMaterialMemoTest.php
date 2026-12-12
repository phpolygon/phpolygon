<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering\Shadow;

use PHPUnit\Framework\TestCase;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\Shadow\ShadowMaterialMemo;

/** What the shadow collectors read of a material is answered once per id and frame. */
final class ShadowMaterialMemoTest extends TestCase
{
    public function testAnUnseenIdIsNotAnswered(): void
    {
        self::assertNull((new ShadowMaterialMemo())->get('a'));
    }

    public function testTheTupleOfAnOpaqueCasterIsEligible(): void
    {
        $memo = new ShadowMaterialMemo();
        $material = new Material(albedo: new Color(1.0, 1.0, 1.0));

        $tuple = $memo->put('wall', $material, true, false);

        self::assertSame([$material, true, false], $tuple);
        self::assertSame($tuple, $memo->get('wall'));
    }

    public function testGlassBelowTheShadowAlphaAndUnregisteredIdsAreNotEligible(): void
    {
        $memo = new ShadowMaterialMemo();

        self::assertFalse($memo->put('glass', new Material(albedo: new Color(1.0, 1.0, 1.0), alpha: 0.5), true, false)[1]);
        self::assertTrue($memo->put('almost', new Material(albedo: new Color(1.0, 1.0, 1.0), alpha: 0.9), true, false)[1]);
        self::assertSame([null, false, false], $memo->put('missing', null, true, true));
    }

    public function testASurfaceThatNeverCastsIsNotEligibleAndAGlowingOneEmits(): void
    {
        $memo = new ShadowMaterialMemo();
        $material = new Material(albedo: new Color(1.0, 1.0, 1.0), emission: new Color(2.0, 2.0, 2.0));

        self::assertFalse($memo->put('sky_dome', $material, false, true)[1]);
        self::assertSame([$material, true, true], $memo->put('lamp', $material, true, true));
    }

    public function testANewFrameForgetsEverything(): void
    {
        $memo = new ShadowMaterialMemo();
        $memo->put('wall', new Material(albedo: new Color(1.0, 1.0, 1.0)), true, false);

        $memo->beginFrame();

        self::assertNull($memo->get('wall'));
    }
}
