<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use PHPolygon\Geometry\MeshData;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Command\DrawMesh;
use PHPolygon\Rendering\Command\DrawMeshInstanced;
use PHPolygon\Rendering\Command\SetAmbientLight;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\Command\SetDirectionalLight;
use PHPolygon\Rendering\GraphicsSettings;
use PHPolygon\Rendering\Ktx2Container;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\ProcModeShaderRegistry;
use PHPolygon\Rendering\Quality\AntiAliasing;
use PHPolygon\Rendering\Quality\ScreenSpaceAO;
use PHPolygon\Rendering\Quality\ShadowQuality;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\VioRenderer3D;
use PHPolygon\Rendering\VioTextureManager;

/**
 * Material::$albedoSrgb / $emissionSrgb on the vio mesh shader. The reference of an sRGB texel 128 is a
 * linear texel 55 (the sRGB curve: 0.2158 * 255); a texture sampled as stored reads 128.
 */
#[RequiresPhpExtension('vio')]
#[Group('native-gpu')]
#[Group('gpu')]
final class VioSrgbTextureTest extends TestCase
{
    private const SIZE = 64;
    private const VK_FORMAT_R8G8B8A8_UNORM = 37;
    private const VK_FORMAT_R8G8B8A8_SRGB = 43;

    private ?\VioContext $ctx = null;
    private VioRenderer3D $renderer;
    private VioTextureManager $textures;
    private string $dir = '';

    protected function setUp(): void
    {
        MeshRegistry::clear();
        MaterialRegistry::clear();
        ProcModeShaderRegistry::clear();
        // A wall facing +Z with UVs, image row 0 = v 0 = top.
        MeshRegistry::register('wall', new MeshData(
            [-1.0, -1.0, 0.0, 1.0, -1.0, 0.0, 1.0, 1.0, 0.0, -1.0, 1.0, 0.0],
            array_merge(...array_fill(0, 4, [0.0, 0.0, 1.0])),
            [0.0, 1.0, 1.0, 1.0, 1.0, 0.0, 0.0, 0.0],
            [0, 1, 2, 0, 2, 3],
        ));
        $this->dir = sys_get_temp_dir() . '/phpolygon-srgb-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        unset($this->renderer, $this->textures);
        if ($this->ctx !== null) {
            vio_destroy($this->ctx);
            $this->ctx = null;
        }
        MaterialRegistry::clear();
        MeshRegistry::clear();
        ProcModeShaderRegistry::clear();
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
    }

    /** @return array<string, array{bool}> */
    public static function paths(): array
    {
        return ['bound' => [false], 'bindless' => [true]];
    }

    #[DataProvider('paths')]
    public function testAnOptedInAlbedoIsSampledDecoded(bool $bindless): void
    {
        $this->boot($bindless);
        $this->requireSrgb();
        $mid = $this->png('mid', 128, 128, 128);
        $decoded = $this->png('decoded', 55, 55, 55);
        $white = new Material(albedo: new Color(1.0, 1.0, 1.0), roughness: 1.0, useEnvironmentMap: false);

        $stored = $this->shot($white->withAlbedoTexture($mid));
        $optedIn = $this->shot($white->withAlbedoTexture($mid)->withSrgbTextures());
        $reference = $this->shot($white->withAlbedoTexture($decoded));
        // The same file again as stored: opting in did not replace the linear upload.
        $again = $this->shot($white->withAlbedoTexture($mid));

        fprintf(STDERR, "[srgb albedo%s] stored %d, opted in %d, linear 55 %d\n", $bindless ? ', bindless' : '', $this->centre($stored), $this->centre($optedIn), $this->centre($reference));
        self::assertGreaterThan($this->centre($reference) + 20, $this->centre($stored));
        self::assertLessThanOrEqual(1, $this->maxDiff($optedIn, $reference));
        self::assertSame($stored, $again);
        self::assertTrue($this->textures->has($mid));
        self::assertTrue($this->textures->hasSrgb($mid));
    }

    #[DataProvider('paths')]
    public function testPerInstanceAlbedoTexturesFollowTheMaterial(bool $bindless): void
    {
        $this->boot($bindless);
        $this->requireSrgb();
        $mid = $this->png('mid', 128, 128, 128);
        $decoded = $this->png('decoded', 55, 55, 55);
        $white = new Material(albedo: new Color(1.0, 1.0, 1.0), roughness: 1.0, useEnvironmentMap: false);
        $draw = static fn (string $texture): DrawMeshInstanced => new DrawMeshInstanced('wall', 'surface', [Mat4::identity()], albedoTextures: [$texture]);

        $optedIn = $this->shot($white->withSrgbTextures(), draw: $draw($mid));
        $reference = $this->shot($white, draw: $draw($decoded));
        $stored = $this->shot($white, draw: $draw($mid));

        self::assertLessThanOrEqual(1, $this->maxDiff($optedIn, $reference));
        self::assertGreaterThan($this->centre($reference) + 20, $this->centre($stored));
    }

    public function testTheEmissionTextureHasItsOwnFlag(): void
    {
        $this->boot(false);
        $this->requireSrgb();
        $mid = $this->png('mid', 128, 128, 128);
        $decoded = $this->png('decoded', 55, 55, 55);
        $dark = new Material(albedo: new Color(0.0, 0.0, 0.0), roughness: 1.0, emission: new Color(0.9, 0.9, 0.9), useEnvironmentMap: false);

        $stored = $this->shot($dark->withEmissionTexture($mid), sun: 0.0, ambient: 0.0);
        $albedoOnly = $this->shot($dark->withEmissionTexture($mid)->withSrgbTextures(emission: false), sun: 0.0, ambient: 0.0);
        $optedIn = $this->shot($dark->withEmissionTexture($mid)->withSrgbTextures(albedo: false), sun: 0.0, ambient: 0.0);
        $reference = $this->shot($dark->withEmissionTexture($decoded), sun: 0.0, ambient: 0.0);

        fprintf(STDERR, "[srgb emission] stored %d, opted in %d, linear 55 %d\n", $this->centre($stored), $this->centre($optedIn), $this->centre($reference));
        self::assertSame($stored, $albedoOnly);
        self::assertLessThanOrEqual(1, $this->maxDiff($optedIn, $reference));
        self::assertGreaterThan($this->centre($reference) + 20, $this->centre($stored));
    }

    public function testDataMapsStayLinear(): void
    {
        $this->boot(false);
        $this->requireSrgb();
        // A tilted normal and mid-range ORM factors: a decoded read of either would change the image.
        $normal = $this->png('normal', 180, 128, 230);
        $orm = $this->png('orm', 200, 128, 128);
        $base = new Material(albedo: new Color(0.7, 0.5, 0.3), roughness: 1.0, metallic: 1.0, useEnvironmentMap: false);
        $material = $base->withNormalTexture($normal)->withOrmTexture($orm)->withDetailNormal($normal, 1.0);

        $plain = $this->shot($material);
        $flagged = $this->shot($material->withSrgbTextures());

        self::assertNotSame($this->shot($base), $plain, 'the maps do change the image');
        self::assertSame($plain, $flagged);
        self::assertFalse($this->textures->hasSrgb($normal));
        self::assertFalse($this->textures->hasSrgb($orm));
    }

    public function testAnSrgbKtx2ContainerIsHonouredWhenOptedInOnly(): void
    {
        $this->boot(false);
        $this->requireSrgb();
        $srgb = $this->ktx2('tagged', self::VK_FORMAT_R8G8B8A8_SRGB, 128);
        $unorm = $this->ktx2('untagged', self::VK_FORMAT_R8G8B8A8_UNORM, 128);
        $decoded = $this->png('decoded', 55, 55, 55);
        $stored = $this->png('stored', 128, 128, 128);
        $white = new Material(albedo: new Color(1.0, 1.0, 1.0), roughness: 1.0, useEnvironmentMap: false);

        $reference = $this->shot($white->withAlbedoTexture($decoded));
        $asStored = $this->shot($white->withAlbedoTexture($stored));

        self::assertLessThanOrEqual(1, $this->maxDiff($this->shot($white->withAlbedoTexture($srgb)->withSrgbTextures()), $reference));
        self::assertLessThanOrEqual(1, $this->maxDiff($this->shot($white->withAlbedoTexture($srgb)), $asStored), 'not opted in: as before');
        self::assertLessThanOrEqual(1, $this->maxDiff($this->shot($white->withAlbedoTexture($unorm)->withSrgbTextures()), $asStored), 'a linear container stays linear');
    }

    public function testAKtx2SiblingStandsInForTheImageInBothColourSpaces(): void
    {
        $this->boot(false);
        $this->requireSrgb();
        // The image says 255, its sibling 128: what is sampled shows which one was taken.
        $image = $this->png('plate', 255, 255, 255);
        $this->ktx2('plate', self::VK_FORMAT_R8G8B8A8_SRGB, 128);
        $decoded = $this->png('decoded', 55, 55, 55);
        $white = new Material(albedo: new Color(1.0, 1.0, 1.0), roughness: 1.0, useEnvironmentMap: false);

        self::assertLessThanOrEqual(1, $this->maxDiff($this->shot($white->withAlbedoTexture($image)->withSrgbTextures()), $this->shot($white->withAlbedoTexture($decoded))));
    }

    public function testRawPixelsNeedTheirOwnSrgbUpload(): void
    {
        $this->boot(false);
        $this->requireSrgb();
        $pixels = str_repeat("\x80\x80\x80\xff", 16);
        self::assertTrue($this->textures->loadRgbaSrgb('encoded', 4, 4, $pixels));
        $this->textures->loadRgba('plate', 4, 4, $pixels);
        $decoded = $this->png('decoded', 55, 55, 55);
        $stored = $this->png('stored', 128, 128, 128);
        $white = new Material(albedo: new Color(1.0, 1.0, 1.0), roughness: 1.0, useEnvironmentMap: false);

        self::assertLessThanOrEqual(1, $this->maxDiff($this->shot($white->withAlbedoTexture('encoded')->withSrgbTextures()), $this->shot($white->withAlbedoTexture($decoded))));
        self::assertFalse($this->textures->has('encoded'), 'no linear upload beside it');
        // A plate that came in through loadRgba() keeps its pixels as stored.
        self::assertLessThanOrEqual(1, $this->maxDiff($this->shot($white->withAlbedoTexture('plate')->withSrgbTextures()), $this->shot($white->withAlbedoTexture($stored))));
        self::assertFalse($this->textures->hasSrgb('plate'));
    }

    public function testAPreloadTakesOnlyTheSrgbUploadAndUnloadReleasesIt(): void
    {
        $this->boot(false);
        $this->requireSrgb();
        $mid = $this->png('mid', 128, 128, 128);
        self::assertTrue($this->textures->loadSrgb('wallpaper', $mid));
        self::assertFalse($this->textures->has('wallpaper'));
        $material = (new Material(albedo: new Color(1.0, 1.0, 1.0), roughness: 1.0, useEnvironmentMap: false))
            ->withAlbedoTexture('wallpaper')->withSrgbTextures();

        $first = $this->shot($material);
        self::assertFalse($this->textures->has('wallpaper'), 'drawing it needed no linear upload');
        $upload = $this->textures->srgbTexture('wallpaper');
        self::assertNotNull($upload);
        $weak = \WeakReference::create($upload);
        unset($upload);

        $this->textures->unload('wallpaper');
        // Any resolve after the removal drops the renderer's reference.
        $this->shot($material->withAlbedoTexture($this->png('other', 40, 40, 40)));
        self::assertNull($weak->get(), 'the sRGB upload is gone with the unload');

        self::assertTrue($this->textures->loadSrgb('wallpaper', $mid));
        self::assertSame($first, $this->shot($material));
    }

    public function testWithoutTheFeatureTheFlagsChangeNothing(): void
    {
        $this->boot(false);
        if ($this->textures->srgbAvailable()) {
            $this->markTestSkipped('this php-vio has sRGB textures');
        }
        $mid = $this->png('mid', 128, 128, 128);
        $material = new Material(albedo: new Color(1.0, 1.0, 1.0), roughness: 1.0, emission: new Color(0.2, 0.2, 0.2), useEnvironmentMap: false, albedoTexture: $mid, emissionTexture: $mid);

        self::assertSame($this->shot($material), $this->shot($material->withSrgbTextures()));
        self::assertFalse($this->textures->loadSrgb($mid));
        self::assertNull($this->textures->srgbTexture($mid));
        self::assertTrue($this->textures->loadRgbaSrgb('plate', 4, 4, str_repeat("\x80\x80\x80\xff", 16)));
        self::assertTrue($this->textures->has('plate'), 'it is a loadRgba() upload then');
    }

    private function boot(bool $bindless): void
    {
        $this->ctx = VioTestContext::create(self::SIZE, self::SIZE, ['shader_cache' => sys_get_temp_dir() . '/phpolygon-test-shader-cache']);
        if ($this->ctx === null) {
            $this->markTestSkipped('vio_create(headless) unavailable');
        }
        $settings = new GraphicsSettings(shadowQuality: ShadowQuality::Off, antiAliasing: AntiAliasing::Off, bloom: false, ambientOcclusion: ScreenSpaceAO::Off, bindlessMaterials: $bindless);
        $this->textures = new VioTextureManager($this->ctx);
        $this->renderer = new VioRenderer3D($this->ctx, self::SIZE, self::SIZE);
        $this->renderer->setTextureManager($this->textures);
        $this->renderer->applySettings($settings);
        if ($bindless && !$this->renderer->bindlessSupported()) {
            $this->markTestSkipped('no bindless materials on this backend');
        }
    }

    private function requireSrgb(): void
    {
        if (!$this->textures->srgbAvailable()) {
            $this->markTestSkipped('php-vio without VIO_FEATURE_TEXTURE_SRGB');
        }
    }

    private function png(string $name, int $r, int $g, int $b): string
    {
        $image = imagecreatetruecolor(4, 4);
        imagefilledrectangle($image, 0, 0, 3, 3, (int) imagecolorallocate($image, $r, $g, $b));
        $path = $this->dir . '/' . $name . '.png';
        imagepng($image, $path);

        return $path;
    }

    private function ktx2(string $name, int $vkFormat, int $grey): string
    {
        $path = $this->dir . '/' . $name . '.ktx2';
        file_put_contents($path, Ktx2Container::build($vkFormat, 1, 4, 4, [str_repeat(chr($grey) . chr($grey) . chr($grey) . "\xff", 16)]));

        return $path;
    }

    private function shot(Material $material, float $sun = 1.0, float $ambient = 0.3, ?DrawMeshInstanced $draw = null): string
    {
        MaterialRegistry::register('surface', $material);
        $list = new RenderCommandList();
        $list->add(new SetCamera(Mat4::lookAt(new Vec3(0.0, 0.0, 3.0), new Vec3(0.0, 0.0, 0.0), new Vec3(0.0, 1.0, 0.0)), Mat4::perspective(0.8, 1.0, 0.1, 10.0)));
        $list->add(new SetAmbientLight(new Color(1.0, 1.0, 1.0), $ambient));
        $list->add(new SetDirectionalLight(new Vec3(-0.3, -0.4, -0.85), new Color(1.0, 1.0, 1.0), $sun));
        $list->add($draw ?? new DrawMesh('wall', 'surface', Mat4::identity()));
        $black = new Color(0.0, 0.0, 0.0);
        // The first image after a material change may rebuild programs (material maps).
        $this->renderer->renderToImage($list, self::SIZE, self::SIZE, $black);

        return $this->renderer->renderToImage($list, self::SIZE, self::SIZE, $black);
    }

    private function maxDiff(string $a, string $b): int
    {
        $max = 0;
        for ($i = 0, $n = strlen($a); $i < $n; $i++) {
            $max = max($max, abs(ord($a[$i]) - ord($b[$i])));
        }

        return $max;
    }

    /** Green of the middle of the wall. */
    private function centre(string $img): int
    {
        return ord($img[(self::SIZE / 2 * self::SIZE + self::SIZE / 2) * 4 + 1]);
    }
}
