<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\TestCase;
use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Geometry\SkinnedMeshData;
use PHPolygon\Geometry\SkinnedMeshRegistry;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Command\DrawMeshInstanced;
use PHPolygon\Rendering\Command\DrawSkinnedMesh;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\VioRenderer3D;

/**
 * What the casters of the shadowed point lights' array contribute to a cube's signature, for
 * the two caster kinds that have no packed matrix string of their own: persistent instance
 * buffers and skinned meshes. No GPU: the renderer is never constructed.
 */
final class PointShadowCasterTokenTest extends TestCase
{
    protected function tearDown(): void
    {
        SkinnedMeshRegistry::clear();
    }

    private static function batchToken(string $packed, string|object $data, string $frame): string
    {
        $cmd = DrawMeshInstanced::fromInstanceBuffer('box', 'white', new \stdClass(), 2, 0, $packed);

        return (string) (new \ReflectionMethod(VioRenderer3D::class, 'pointShadowBatchToken'))->invoke(null, $cmd, $data, 2, $frame);
    }

    public function testABufferBatchIsSignedByTheBytesItsCommandCarries(): void
    {
        $a = str_repeat("\1", 128);
        $b = str_repeat("\2", 128);

        self::assertSame(self::batchToken($a, new \stdClass(), '1'), self::batchToken($a, new \stdClass(), '2'), 'unchanged bytes keep the cube');
        self::assertNotSame(self::batchToken($a, new \stdClass(), '1'), self::batchToken($b, new \stdClass(), '1'), 'changed bytes redraw it');
    }

    public function testABufferBatchWithoutBytesRedrawsEveryFrame(): void
    {
        self::assertNotSame(self::batchToken('', new \stdClass(), '1'), self::batchToken('', new \stdClass(), '2'));
    }

    public function testAPackedBatchIsSignedByItsString(): void
    {
        self::assertSame(self::batchToken('', 'abc', '1'), self::batchToken('', 'abc', '2'));
        self::assertNotSame(self::batchToken('', 'abc', '1'), self::batchToken('', 'abd', '1'));
    }

    public function testASkinnedCasterIsSignedByPoseAndPlace(): void
    {
        $token = static function (float $x, float $bend): string {
            $palette = array_values(Mat4::translation(0.0, $bend, 0.0)->toArray());
            $cmd = DrawSkinnedMesh::single('body', 'white', Mat4::translation($x, 0.0, 0.0), $palette);

            return (string) (new \ReflectionMethod(VioRenderer3D::class, 'pointShadowSkinToken'))->invoke(null, $cmd, new Material());
        };

        self::assertSame($token(1.0, 0.0), $token(1.0, 0.0));
        self::assertNotSame($token(1.0, 0.0), $token(2.0, 0.0), 'moved');
        self::assertNotSame($token(1.0, 0.0), $token(1.0, 0.5), 'posed differently');
    }

    public function testASkinnedCasterOutsideTheLightIsLeftOut(): void
    {
        $mesh = BoxMesh::generate(1.0, 1.0, 1.0);
        $vertices = $mesh->vertexCount();
        SkinnedMeshRegistry::register('body', new SkinnedMeshData(
            $mesh,
            array_fill(0, $vertices * SkinnedMeshData::INFLUENCES, 0),
            array_merge(...array_fill(0, $vertices, [1.0, 0.0, 0.0, 0.0])),
            ['root'],
            [Mat4::identity()],
        ), ['min' => [-0.5, -0.5, -0.5], 'max' => [0.5, 0.5, 0.5]]);
        $renderer = (new \ReflectionClass(VioRenderer3D::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(VioRenderer3D::class, 'skinCommandReachesSphere');
        $cmd = DrawSkinnedMesh::single('body', 'white', Mat4::translation(10.0, 0.0, 0.0), array_values(Mat4::identity()->toArray()));

        self::assertFalse($method->invoke($renderer, $cmd, new Vec3(0.0, 0.0, 0.0), 5.0));
        self::assertTrue($method->invoke($renderer, $cmd, new Vec3(0.0, 0.0, 0.0), 9.5));
    }
}
