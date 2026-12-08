<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Character;

use PHPolygon\Character\HumanoidKit;
use PHPolygon\Character\KitBaker;
use PHPolygon\Character\SocketContract;
use PHPolygon\Geometry\MeshAssetLoader;
use PHPolygon\Geometry\MeshData;
use PHPUnit\Framework\TestCase;

final class KitBakerTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phpolygon_kit_' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
    }

    public function testBakedAssetsLoadBackAndAreNotOverwrittenWithoutForce(): void
    {
        $kit = new HumanoidKit();
        $args = ['bake.php', '--only=char_torso,char_mouth'];
        $log = '';
        $print = static function (string $text) use (&$log): void {
            $log .= $text;
        };

        self::assertSame(0, KitBaker::run($args, $kit, $this->dir, $print));
        $baker = new KitBaker($kit, $this->dir);
        self::assertFileExists($baker->path('char_torso'));
        self::assertFileDoesNotExist($baker->path('char_head'));
        self::assertEqualsWithDelta(
            $kit->generate('char_torso')->vertices,
            MeshAssetLoader::loadFile($baker->path('char_torso'))->vertices,
            1e-9,
        );

        file_put_contents($baker->path('char_torso'), 'edited');
        file_put_contents($baker->path('char_mouth'), 'edited');
        $log = '';
        self::assertSame(0, KitBaker::run(['bake.php', '--list'], $kit, $this->dir, $print));
        self::assertStringContainsString('procedural fallback', $log);
        self::assertSame('edited', file_get_contents($baker->path('char_torso')));
    }

    public function testOutRedirectsAndUnknownIdsFail(): void
    {
        $kit = new HumanoidKit();
        $quiet = static function (string $text): void {};

        self::assertSame(0, KitBaker::run(['x', "--out={$this->dir}", '--only=char_nose'], $kit, '/nowhere', $quiet));
        self::assertFileExists("{$this->dir}/char_nose.mesh.json");
        self::assertSame(1, KitBaker::run(['x', '--only=char_wing'], $kit, $this->dir, $quiet));
    }

    public function testCheckReportsMissingAndChangedAssets(): void
    {
        $kit = new HumanoidKit();
        $baker = new KitBaker($kit, $this->dir);
        $quiet = static function (string $text): void {};
        self::assertSame(0, KitBaker::run(['x'], $kit, $this->dir, $quiet));
        self::assertSame([], $baker->differing());
        self::assertSame(0, KitBaker::run(['x', '--check'], $kit, $this->dir, $quiet));

        // Line endings are not a difference.
        $torso = $baker->path('char_torso');
        file_put_contents($torso, str_replace("\n", "\r\n", (string) file_get_contents($torso)));
        self::assertSame([], $baker->differing());

        $data = json_decode((string) file_get_contents($baker->path('char_nose')), true);
        self::assertIsArray($data);
        $data['raw']['vertices'][0] += 1e-9;
        file_put_contents($baker->path('char_nose'), json_encode($data));
        unlink($baker->path('char_mouth'));

        self::assertSame(['char_nose', 'char_mouth'], $baker->differing());
        self::assertSame(1, KitBaker::run(['x', '--check'], $kit, $this->dir, $quiet));
        self::assertFileDoesNotExist($baker->path('char_mouth'));
    }

    public function testSocketContractAcceptsDefaultsAndCatchesAShortenedLimb(): void
    {
        $kit = new HumanoidKit();
        $arm = $kit->generate('char_upperarm');
        self::assertSame([], SocketContract::violations($kit, 'char_upperarm', $arm));

        $vertices = $arm->vertices;
        for ($i = 1, $n = count($vertices); $i < $n; $i += 3) {
            $vertices[$i] *= 0.8;
        }
        $short = new MeshData($vertices, $arm->normals, $arm->uvs, $arm->indices);
        $violations = SocketContract::violations($kit, 'char_upperarm', $short);

        self::assertNotSame([], $violations);
        self::assertStringContainsString('yMin', implode("\n", $violations));
    }
}
