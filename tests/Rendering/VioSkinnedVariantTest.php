<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\TestCase;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\ProcModeRegistry;
use PHPolygon\Rendering\ProcModeShaderRegistry;
use PHPolygon\Rendering\VioRenderer3D;

/**
 * The programs skinned materials draw with follow the frame's light-grid choice, and a
 * rebuild of the mesh programs forgets the skinned ones. No GPU: the renderer is never
 * constructed.
 */
final class VioSkinnedVariantTest extends TestCase
{
    protected function setUp(): void
    {
        ProcModeShaderRegistry::clear();
        ProcModeRegistry::clear();
        ProcModeRegistry::map('pond', 2);
        ProcModeShaderRegistry::defineVariant('water', [2]);
    }

    protected function tearDown(): void
    {
        ProcModeShaderRegistry::clear();
        ProcModeRegistry::clear();
    }

    private static function renderer(bool $gridless, bool $gridSuffix, string $frameBase): VioRenderer3D
    {
        $renderer = (new \ReflectionClass(VioRenderer3D::class))->newInstanceWithoutConstructor();
        self::set($renderer, 'gridlessFrame', $gridless);
        self::set($renderer, 'gridSuffixFrame', $gridSuffix);
        self::set($renderer, 'frameBaseVariant', $frameBase);

        return $renderer;
    }

    private static function set(VioRenderer3D $renderer, string $property, mixed $value): void
    {
        (new \ReflectionProperty(VioRenderer3D::class, $property))->setValue($renderer, $value);
    }

    private static function variantOf(VioRenderer3D $renderer, string $materialId): string
    {
        return (string) (new \ReflectionMethod(VioRenderer3D::class, 'skinVariantOf'))->invoke($renderer, new Material(), $materialId);
    }

    public function testAGameVariantTakesTheTwinOfTheFramesGridChoice(): void
    {
        $base = ProcModeShaderRegistry::BASE_VARIANT;

        self::assertSame('water', self::variantOf(self::renderer(false, false, $base), 'pond'));
        self::assertSame('water+nogrid', self::variantOf(self::renderer(true, false, ProcModeShaderRegistry::NOGRID_VARIANT), 'pond'));
        self::assertSame('water+grid', self::variantOf(self::renderer(false, true, ProcModeShaderRegistry::GRID_VARIANT), 'pond'));
    }

    public function testABaseMaterialTakesTheFramesBaseProgram(): void
    {
        self::assertSame(
            ProcModeShaderRegistry::GRID_VARIANT,
            self::variantOf(self::renderer(false, true, ProcModeShaderRegistry::GRID_VARIANT), 'plain'),
        );
    }

    public function testDroppingTheMeshProgramsForgetsTheSkinnedOnes(): void
    {
        $renderer = self::renderer(false, false, ProcModeShaderRegistry::BASE_VARIANT);
        self::set($renderer, 'gridGateOn', false);
        self::set($renderer, 'skinningReady', true);

        (new \ReflectionMethod(VioRenderer3D::class, 'dropMeshPrograms'))->invoke($renderer);

        self::assertNull((new \ReflectionProperty(VioRenderer3D::class, 'skinningReady'))->getValue($renderer));
    }
}
