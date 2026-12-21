<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Animation;

use PHPolygon\Animation\Pose;
use PHPolygon\Animation\PoseRig;
use PHPolygon\Animation\SkinAssetLoader;
use PHPolygon\Animation\SkinDocument;
use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Math\Vec3;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SkinDocumentTest extends TestCase
{
    private function rig(): PoseRig
    {
        return (new PoseRig())
            ->joint('root', null, new Vec3(0.0, 0.0, 0.0))
            ->joint('arm', 'root', new Vec3(1.0, 0.0, 0.0));
    }

    /** @return array<string, mixed> */
    private function data(): array
    {
        return [
            '_version' => 1,
            'id' => 'box_skin',
            'rig' => 'figure',
            'mesh' => ['source' => 'asset', 'name' => 'box'],
            'vertexCount' => 24,
            'fallback' => 'root',
            'weights' => [
                ['v' => 3, 'w' => ['root' => 0.25, 'arm' => 0.75]],
                ['v' => 7, 'w' => ['arm' => 1.0]],
            ],
        ];
    }

    public function testRoundTripKeepsEveryField(): void
    {
        $doc = SkinDocument::fromArray($this->data());

        self::assertSame('box_skin', $doc->id);
        self::assertSame('figure', $doc->rig);
        self::assertSame('asset', $doc->meshSource);
        self::assertSame('box', $doc->meshName);
        self::assertSame(24, $doc->vertexCount);
        self::assertEquals($this->data(), SkinDocument::fromJson($doc->toJson())->toArray());
    }

    public function testUnlistedVerticesBindToTheFallbackJoint(): void
    {
        $influences = SkinDocument::fromArray($this->data())->influences();

        self::assertCount(24, $influences);
        self::assertSame(['root' => 1.0], $influences[0]);
        self::assertSame(['root' => 0.25, 'arm' => 0.75], $influences[3]);
        self::assertSame(['arm' => 1.0], $influences[7]);
    }

    public function testBuildingFromDenseInfluencesOmitsWhatTheFallbackAlreadySays(): void
    {
        $dense = array_fill(0, 24, ['root' => 1.0]);
        $dense[5] = ['arm' => 0.5, 'root' => 0.5];

        $doc = SkinDocument::fromInfluences('s', 'figure', 'code', 'humanoid.torso', $dense, 'root');

        self::assertSame([['v' => 5, 'w' => ['arm' => 0.5, 'root' => 0.5]]], $doc->toArray()['weights']);
        self::assertSame($dense, $doc->influences());
    }

    /** @return iterable<string, array{0: callable(array<string, mixed>): array<string, mixed>, 1: string}> */
    public static function invalid(): iterable
    {
        yield 'version' => [static fn (array $d): array => ['_version' => 2] + $d, '_version'];
        yield 'unknown key' => [static fn (array $d): array => $d + ['extra' => 1], 'extra'];
        yield 'mesh source' => [static function (array $d): array {
            $d['mesh']['source'] = 'cloud';
            return $d;
        }, 'mesh.source'];
        yield 'vertex out of range' => [static function (array $d): array {
            $d['weights'][0]['v'] = 24;
            return $d;
        }, 'weights[0].v'];
        yield 'vertex twice' => [static function (array $d): array {
            $d['weights'][1]['v'] = 3;
            return $d;
        }, 'twice'];
        yield 'more than four joints' => [static function (array $d): array {
            $d['weights'][0]['w'] = ['a' => 0.2, 'b' => 0.2, 'c' => 0.2, 'd' => 0.2, 'e' => 0.2];
            return $d;
        }, 'at most 4'];
        yield 'does not sum to one' => [static function (array $d): array {
            $d['weights'][0]['w'] = ['root' => 0.5, 'arm' => 0.4];
            return $d;
        }, 'sum to 1'];
        yield 'zero weight' => [static function (array $d): array {
            $d['weights'][0]['w'] = ['root' => 1.0, 'arm' => 0.0];
            return $d;
        }, 'positive'];
        yield 'empty fallback' => [static function (array $d): array {
            $d['fallback'] = '';
            return $d;
        }, 'fallback'];
        yield 'no vertices' => [static function (array $d): array {
            $d['vertexCount'] = 0;
            return $d;
        }, 'vertexCount'];
    }

    /** @param callable(array<string, mixed>): array<string, mixed> $mutate */
    #[DataProvider('invalid')]
    public function testRefusesADocumentThatCouldNotBeUsed(callable $mutate, string $mentions): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/' . preg_quote($mentions, '/') . '/');
        SkinDocument::fromArray($mutate($this->data()));
    }

    public function testBindsToARigAndSkinsLikeSkinnedMeshData(): void
    {
        $mesh = BoxMesh::generate(1.0, 1.0, 1.0);
        $count = $mesh->vertexCount();
        $dense = [];
        for ($v = 0; $v < $count; $v++) {
            // Left of the box follows the root, right of it the arm.
            $dense[] = $mesh->vertices[$v * 3] < 0.0 ? ['root' => 1.0] : ['arm' => 1.0];
        }
        $doc = SkinDocument::fromInfluences('box_skin', 'figure', 'asset', 'box', $dense, 'root');

        $skinned = $doc->toSkinnedMesh($mesh, $this->rig());

        $rig = $this->rig();
        $rest = $skinned->skin($skinned->palette($rig, [[], null]));
        self::assertEqualsWithDelta($mesh->vertices, $rest->vertices, 1e-9);

        $bent = Pose::degrees(['arm' => [0.0, 0.0, 90.0]])->raw();
        $moved = $skinned->skin($skinned->palette($rig, $bent));
        $untouched = 0;
        for ($v = 0; $v < $count; $v++) {
            if ($mesh->vertices[$v * 3] < 0.0) {
                self::assertEqualsWithDelta($mesh->vertices[$v * 3 + 1], $moved->vertices[$v * 3 + 1], 1e-9);
                $untouched++;
            }
        }
        self::assertGreaterThan(0, $untouched);
        self::assertNotEqualsWithDelta($rest->vertices, $moved->vertices, 1e-6);
    }

    public function testRefusesAMeshWithAnotherVertexCountOrAJointTheRigLacks(): void
    {
        $doc = SkinDocument::fromArray($this->data());
        try {
            $doc->toSkinnedMesh(BoxMesh::generate(1.0, 1.0, 1.0), (new PoseRig())->joint('root', null, new Vec3(0.0, 0.0, 0.0)));
            self::fail('arm is not in the rig');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString("'arm'", $e->getMessage());
        }

        $other = new SkinDocument('s', 'figure', 'asset', 'box', 3, 'root', []);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('24');
        $other->toSkinnedMesh(BoxMesh::generate(1.0, 1.0, 1.0), $this->rig());
    }

    public function testLoaderReadsAFileAndNamesItInErrors(): void
    {
        $dir = sys_get_temp_dir() . '/skin-doc-' . uniqid();
        mkdir($dir);
        $path = $dir . '/box' . SkinAssetLoader::SUFFIX;
        $doc = SkinDocument::fromArray($this->data());
        SkinAssetLoader::saveFile($path, $doc);

        self::assertEquals($doc->toArray(), SkinAssetLoader::loadFile($path)->toArray());

        file_put_contents($path, '{"_version":1}');
        try {
            SkinAssetLoader::loadFile($path);
            self::fail('an incomplete document must not load');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString($path, $e->getMessage());
        } finally {
            unlink($path);
            rmdir($dir);
        }
    }
}
