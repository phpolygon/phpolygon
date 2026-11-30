<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Geometry\MeshData;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Geometry\VatBaker;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Command\DrawMesh;
use PHPolygon\Rendering\Command\DrawMeshInstanced;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\ProcModeShaderRegistry;
use PHPolygon\Rendering\Quality\ShadowCascades;
use PHPolygon\Rendering\VioRenderer3D;

/**
 * Baked (vertex animation texture) casters in the sun's shadow: with
 * ShadowCascades::$vatCasters the shadow is that of the baked pose, not of the
 * rest pose (instanced) or none at all (a single draw). The baked pose lifts a box
 * 5 m up and 4 m to the side; the picture is compared with the same box placed
 * there as an ordinary mesh.
 */
#[RequiresPhpExtension('vio')]
#[Group('native-gpu')]
#[Group('gpu')]
final class VioShadowVatTest extends TestCase
{
    use ShadowRenderHarness;

    private static ?\VioTexture $vatTexture = null;

    public static function setUpBeforeClass(): void
    {
        self::gpuBoot(['shader_model' => 6, 'shader_cache' => sys_get_temp_dir() . '/phpolygon-test-shader-cache']);
        $ctx = self::$gpuCtx;
        if ($ctx === null || !function_exists('vio_texture_units') || vio_texture_units($ctx)['units'] <= 17) {
            self::gpuShutdown();
            throw new \PHPUnit\Framework\SkippedWithMessageException('needs more than 17 texture units');
        }
        ProcModeShaderRegistry::clear();
        $box = BoxMesh::generate(1.0, 1.0, 1.0);
        $moved = $box->vertices;
        for ($i = 0; $i < count($moved); $i += 3) {
            $moved[$i] += 4.0;
            $moved[$i + 1] += 5.0;
        }
        $frame = new MeshData($moved, $box->normals, $box->uvs, $box->indices);
        $bake = VatBaker::bake([$frame, $frame]);
        $tex = vio_texture($ctx, ['data' => $bake['rgba'], 'width' => $bake['width'], 'height' => $bake['height'], 'filter' => VIO_FILTER_NEAREST]);
        if ($tex === false) {
            self::gpuShutdown();
            throw new \PHPUnit\Framework\SkippedWithMessageException('vio_texture failed');
        }
        self::$vatTexture = $tex;
        MaterialRegistry::register('vat', new Material(
            albedo: new Color(0.9, 0.4, 0.15),
            roughness: 1.0,
            useEnvironmentMap: false,
            vatTexture: 'vat_box',
            vatInfo: [2.0, 1.0, ...$bake['min'], ...$bake['extent']],
        ));
    }

    public static function tearDownAfterClass(): void
    {
        self::$vatTexture = null;
        ProcModeShaderRegistry::clear();
        self::gpuShutdown();
    }

    private function vatRenderer(bool $vatCasters): VioRenderer3D
    {
        $renderer = $this->shadowRenderer(new ShadowCascades(vatCasters: $vatCasters));
        self::assertNotNull(self::$vatTexture);
        $renderer->registerGpuTexture('vat_box', self::$vatTexture);

        return $renderer;
    }

    /** @param list<object> $draws */
    private function frame(VioRenderer3D $renderer, array $draws): string
    {
        // The sun straight down: the shadow lies under the baked box, 5 m below it.
        return $this->renderShadowScene($renderer, [$this->groundDraw(20.0), ...$draws], new Vec3(2.0, 9.0, 13.0), new Vec3(0.0, -1.0, 0.0), new Vec3(2.0, 1.0, 0.0));
    }

    public function testBakedPoseCastsItsShadowWhenEnabled(): void
    {
        $vatDraw = new DrawMesh('box', 'vat', Mat4::identity());
        $reference = new DrawMesh('box', 'orange', Mat4::translation(4.0, 5.0, 0.0));

        $off = $this->frame($this->vatRenderer(false), [$vatDraw]);
        $on = $this->frame($this->vatRenderer(true), [$vatDraw]);
        $placed = $this->frame($this->vatRenderer(false), [$reference]);

        self::assertGreaterThan(400, self::imageDiff($off, $on), 'enabled: a shadow that was not there');
        // The same pose as a plain mesh: its shadow and its picture. The bake quantises positions
        // to 16 bits, so a few edge pixels may differ, not the picture.
        self::assertLessThan(self::imageDiff($off, $on) / 4, self::imageDiff($placed, $on), 'it is the shadow of the baked pose');
    }

    public function testInstancedBatchCastsTheBakedPoseNotTheRestPose(): void
    {
        $batch = static fn (string $key): DrawMeshInstanced => DrawMeshInstanced::flat('box', 'vat', Mat4::identity()->toArray(), 1, isStatic: true, staticKey: $key);
        $reference = new DrawMesh('box', 'orange', Mat4::translation(4.0, 5.0, 0.0));

        $off = $this->frame($this->vatRenderer(false), [$batch('o')]);
        $on = $this->frame($this->vatRenderer(true), [$batch('n')]);
        $placed = $this->frame($this->vatRenderer(false), [$reference]);

        self::assertGreaterThan(400, self::imageDiff($off, $on), 'off: the rest pose casts under the origin, on: under the baked pose');
        self::assertLessThan(self::imageDiff($off, $on) / 4, self::imageDiff($placed, $on));
    }

    public function testDefaultKeepsTheOldBehaviour(): void
    {
        $renderer = $this->vatRenderer(false);
        $this->frame($renderer, [new DrawMesh('box', 'vat', Mat4::identity())]);
        self::assertSame(['draws' => [1, 1, 1], 'instances' => [1, 1, 1]], $renderer->shadowCascadeDrawStats(), 'a single VAT draw casts nothing without the setting (only the ground)');
        self::assertFalse((new ShadowCascades())->vatCasters);
    }
}
