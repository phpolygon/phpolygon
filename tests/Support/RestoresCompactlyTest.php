<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Support;

use PHPolygon\Component\BoxCollider3D;
use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\Transform3D;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;
use PHPolygon\Scene\EntityDeclaration;
use PHPolygon\Scene\SceneBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Objects that come back from a string must not weigh more than built ones: whole scenes are handed over that way. */
final class RestoresCompactlyTest extends TestCase
{
    private const int COUNT = 2000;

    /** @return iterable<string, array{\Closure(int): object}> */
    public static function objects(): iterable
    {
        yield 'Vec3' => [static fn (int $i): Vec3 => new Vec3($i, 2.0, 3.0)];
        yield 'Quaternion' => [static fn (int $i): Quaternion => new Quaternion($i, 0.0, 0.0, 1.0)];
        yield 'Mat4' => [static fn (int $i): Mat4 => Mat4::translation($i, 2.0, 3.0)];
        yield 'Transform3D' => [static fn (int $i): Transform3D => new Transform3D(position: new Vec3($i, 2.0, 3.0))];
        yield 'MeshRenderer' => [static fn (int $i): MeshRenderer => new MeshRenderer("mesh{$i}", 'paint')];
        yield 'BoxCollider3D' => [static fn (int $i): BoxCollider3D => new BoxCollider3D(new Vec3($i, 1.0, 1.0))];
        $builder = new SceneBuilder();
        yield 'EntityDeclaration' => [static function (int $i) use ($builder): EntityDeclaration {
            $declaration = $builder->entity("e{$i}")->tag('a')->persist();
            $declaration->child('leaf');

            return $declaration;
        }];
    }

    /** @param \Closure(int): object $make */
    #[DataProvider('objects')]
    public function testARestoredObjectEqualsAndWeighsLikeABuiltOne(\Closure $make): void
    {
        $before = memory_get_usage();
        $built = [];
        for ($i = 0; $i < self::COUNT; $i++) {
            $built[] = $make($i);
        }
        $builtBytes = memory_get_usage() - $before;
        $bytes = serialize($built);

        $before = memory_get_usage();
        $restored = unserialize($bytes);
        $restoredBytes = memory_get_usage() - $before;

        self::assertIsArray($restored);
        self::assertSame($bytes, serialize($restored));
        self::assertLessThan($builtBytes * 1.3, $restoredBytes);
    }
}
