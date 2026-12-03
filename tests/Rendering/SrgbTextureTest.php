<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\TestCase;
use PHPolygon\Rendering\Ktx2Container;
use PHPolygon\Rendering\Material;
use PHPolygon\Testing\NullTextureManager;

/** The opt-in sRGB texture flags without a GPU: material copies, container formats, backends without the feature. */
final class SrgbTextureTest extends TestCase
{
    public function testMaterialsSampleTexturesAsStoredByDefault(): void
    {
        $material = new Material();

        self::assertFalse($material->albedoSrgb);
        self::assertFalse($material->emissionSrgb);
    }

    public function testTheFlagsSurviveOtherCopies(): void
    {
        $material = (new Material())->withSrgbTextures()
            ->withOrmTexture('orm')
            ->withAlbedoTexture('albedo')
            ->withNormalTexture('normal')
            ->withEmissionTexture('glow');

        self::assertTrue($material->albedoSrgb);
        self::assertTrue($material->emissionSrgb);

        $albedoOnly = $material->withSrgbTextures(emission: false)->withDetailNormal('detail');
        self::assertTrue($albedoOnly->albedoSrgb);
        self::assertFalse($albedoOnly->emissionSrgb);
        self::assertSame('detail', $albedoOnly->detailNormalTexture);
    }

    public function testContainerFormatsAreToldApart(): void
    {
        $level = [str_repeat("\0", 64)];
        foreach ([29 => true, 37 => false, 43 => true, 44 => false, 50 => true] as $format => $srgb) {
            self::assertSame($srgb, Ktx2Container::isSrgb(Ktx2Container::build($format, 1, 4, 4, $level)), "vkFormat {$format}");
        }
        $block = [str_repeat("\0", 16)];
        self::assertFalse(Ktx2Container::isSrgb(Ktx2Container::bc7(4, 4, $block)));
        self::assertTrue(Ktx2Container::isSrgb(Ktx2Container::bc7(4, 4, $block, vkFormat: Ktx2Container::VK_FORMAT_BC7_SRGB)));
        self::assertTrue(Ktx2Container::isSrgb(Ktx2Container::build(158, 1, 4, 4, $block)), 'ASTC 4x4 sRGB');
        self::assertFalse(Ktx2Container::isSrgb(Ktx2Container::build(157, 1, 4, 4, $block)), 'ASTC 4x4 UNORM');
        self::assertFalse(Ktx2Container::isSrgb('not a container'));
    }

    public function testABackendWithoutSrgbTexturesSaysSoAndKeepsLoadingRawPixels(): void
    {
        $textures = new NullTextureManager();

        self::assertFalse($textures->srgbAvailable());
        self::assertFalse($textures->loadSrgb('albedo'));
        self::assertTrue($textures->loadRgbaSrgb('plate', 2, 2, str_repeat("\x80", 16)));
        self::assertTrue($textures->has('plate'));
    }
}
