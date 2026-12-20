<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Animation;

use PHPolygon\Animation\Pose;
use PHPolygon\Animation\PoseAssetLoader;
use PHPolygon\Animation\PoseClip;
use PHPolygon\Animation\PoseDocument;
use PHPolygon\Animation\PoseFigure;
use PHPolygon\Animation\PoseLibrary;
use PHPolygon\Animation\PosePart;
use PHPolygon\Animation\PoseRig;
use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\PosePlayer;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Geometry\SkinnedMeshData;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;
use PHPolygon\System\PosePlayerSystem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PoseDocumentTest extends TestCase
{
    protected function setUp(): void
    {
        PoseLibrary::clear();
    }

    protected function tearDown(): void
    {
        PoseLibrary::clear();
    }

    private function document(): PoseDocument
    {
        $rig = (new PoseRig())
            ->joint('base', null, new Vec3(0.0, 0.1, 0.0))
            ->jointDegrees('leaf', 'base', new Vec3(0.0, 1.0, 0.0), [0.1, 33.3, -12.7])
            ->joint('knob', 'leaf', new Vec3(0.3, 0.0, 0.0), Quaternion::fromEuler(0.2, 0.0, 0.0));

        return new PoseDocument('gate', $rig, [
            'open' => PoseClip::keyframes([
                [0.0, Pose::degrees(['leaf' => [0.1, 0.0, 0.0]])],
                [1.5, Pose::degrees(['knob' => [89.999999, -0.3, 1e-7]], new Vec3(0.0, 0.05, 0.0), ['leaf' => new Vec3(0.0, 2.2, 0.0)])],
            ], loop: false),
            // No duration: the player does not loop it, the file keeps what was authored.
            'hold' => PoseClip::keyframes([[0.0, new Pose()]], loop: true, smooth: false),
        ], ['leaf' => new PosePart('box', 'steel', new Vec3(0.0, 0.5, 0.0)), 'knob' => new PosePart('ball', 'brass')]);
    }

    public function testRoundTripKeepsTheAuthoredValuesThroughJsonText(): void
    {
        $data = $this->document()->toArray();
        $json = $this->document()->toJson();
        $loaded = PoseDocument::fromJson($json);

        $this->assertSame($data, $loaded->toArray());
        $this->assertSame($json, $loaded->toJson());
        $this->assertSame([89.999999, -0.3, 1.0E-7], $data['clips']['open']['keys'][1]['rotations']['knob']);
        $this->assertSame([0.1, 33.3, -12.7], $data['joints'][1]['rest']);
        $this->assertCount(4, $data['joints'][2]['restQuat']);
        $this->assertTrue($data['clips']['hold']['loop']);
    }

    public function testLoadedClipsAndRigGiveTheSameNumbersAsTheCodeBuiltOnes(): void
    {
        $code = $this->document();
        $path = sys_get_temp_dir() . '/phpolygon_pose_' . bin2hex(random_bytes(6)) . PoseAssetLoader::SUFFIX;
        file_put_contents($path, $code->toJson());
        try {
            PoseAssetLoader::loadFile($path);
        } finally {
            unlink($path);
        }

        $rig = PoseLibrary::rig('gate');
        $this->assertNotNull($rig);
        foreach ($code->clips as $name => $clip) {
            $loaded = PoseLibrary::clip("gate/{$name}");
            $this->assertNotNull($loaded);
            $this->assertSame($clip->duration, $loaded->duration);
            $this->assertSame($clip->loop, $loaded->loop);
            for ($t = -0.2; $t < 2.0; $t += 0.07) {
                $this->assertSame($clip->sampleRaw($t), $loaded->sampleRaw($t));
                $this->assertSame($code->rig->solveRaw($clip->sampleRaw($t)), $rig->solveRaw($loaded->sampleRaw($t)));
            }
        }
    }

    public function testRegisterAllReportsBrokenFilesAndRepeatedIds(): void
    {
        $dir = sys_get_temp_dir() . '/phpolygon_poses_' . bin2hex(random_bytes(6));
        mkdir($dir);
        file_put_contents("{$dir}/a.pose.json", $this->document()->toJson());
        file_put_contents("{$dir}/b.pose.json", '{');
        file_put_contents("{$dir}/c.pose.json", $this->document()->toJson());
        $failed = [];
        try {
            $documents = PoseAssetLoader::registerAll($dir, function (string $path) use (&$failed): void {
                $failed[] = basename($path);
            });
        } finally {
            array_map(unlink(...), glob("{$dir}/*") ?: []);
            rmdir($dir);
        }
        $this->assertSame(['gate'], array_keys($documents));
        $this->assertSame(['b.pose.json', 'c.pose.json'], $failed);
    }

    public function testProceduralClipsAndQuaternionPosesCannotBeSaved(): void
    {
        $rig = (new PoseRig())->joint('a', null, new Vec3(0.0, 0.0, 0.0));
        $clips = [
            'procedural' => PoseClip::procedural(1.0, true, static fn (float $t): Pose => new Pose()),
            'quaternions' => PoseClip::keyframes([[0.0, new Pose(['a' => Quaternion::identity()])]]),
        ];
        foreach ($clips as $word => $clip) {
            try {
                (new PoseDocument('x', $rig, ['c' => $clip]))->toArray();
                $this->fail("{$word} clip was saved");
            } catch (\LogicException $e) {
                $this->assertStringContainsString($word, $e->getMessage());
            }
        }
    }

    public function testSavingAClipThatPosesAJointTheRigLacksFails(): void
    {
        $rig = (new PoseRig())->joint('a', null, new Vec3(0.0, 0.0, 0.0));
        $this->expectExceptionMessage('clips.c.keys[0].rotations.b');
        (new PoseDocument('x', $rig, ['c' => PoseClip::keyframes([[0.0, Pose::degrees(['b' => [1]])]])]))->toArray();
    }

    /** @return iterable<string, array{0: \Closure, 1: string}> */
    public static function invalid(): iterable
    {
        yield 'version' => [fn (array &$d) => $d['_version'] = 2, '_version'];
        yield 'unknown field' => [fn (array &$d) => $d['extra'] = 1, 'extra is not a known field'];
        yield 'missing id' => [function (array &$d): void { unset($d['id']); }, 'id is missing'];
        yield 'numeric joint name' => [fn (array &$d) => $d['joints'][0]['name'] = '7', 'joints[0].name'];
        yield 'duplicate joint' => [fn (array &$d) => $d['joints'][1]['name'] = 'base', 'defined twice'];
        yield 'parent order' => [fn (array &$d) => $d['joints'][0]['parent'] = 'leaf', 'joints[0].parent'];
        yield 'short vector' => [fn (array &$d) => $d['joints'][0]['offset'] = [1, 2], 'joints[0].offset'];
        yield 'rest twice' => [fn (array &$d) => $d['joints'][1]['restQuat'] = [0, 0, 0, 1], 'both'];
        yield 'not a unit quaternion' => [fn (array &$d) => $d['joints'][2]['restQuat'] = [0, 0, 0, 2], 'unit quaternion'];
        yield 'empty mesh id' => [fn (array &$d) => $d['joints'][1]['part']['mesh'] = '', 'part.mesh'];
        yield 'slash in clip name' => [fn (array &$d) => $d['clips']['a/b'] = $d['clips']['open'], "without '/'"];
        yield 'no keys' => [fn (array &$d) => $d['clips']['open']['keys'] = [], 'clips.open.keys'];
        yield 'loop not bool' => [fn (array &$d) => $d['clips']['open']['loop'] = 1, 'clips.open.loop'];
        yield 'keys out of order' => [fn (array &$d) => $d['clips']['open']['keys'][0]['time'] = 9, 'keys[1].time'];
        yield 'unknown joint' => [fn (array &$d) => $d['clips']['open']['keys'][0]['translations'] = ['nope' => [0, 0, 0]], 'translations.nope'];
        yield 'not a number' => [fn (array &$d) => $d['clips']['open']['keys'][0]['rotations']['leaf'] = [0, 'x', 0], 'rotations.leaf[1]'];
        yield 'infinite' => [fn (array &$d) => $d['clips']['open']['keys'][0]['rootOffset'] = [INF, 0, 0], 'finite'];
    }

    #[DataProvider('invalid')]
    public function testInvalidDataNamesThePath(\Closure $break, string $message): void
    {
        $data = $this->document()->toArray();
        $break($data);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        PoseDocument::fromArray($data);
    }

    public function testTranslationMovesAJointAndItsChildrenInTheParentsFrame(): void
    {
        $rig = (new PoseRig())
            ->joint('arm', null, new Vec3(0.0, 1.0, 0.0))
            ->joint('piston', 'arm', new Vec3(1.0, 0.0, 0.0))
            ->joint('tip', 'piston', new Vec3(1.0, 0.0, 0.0));
        // The arm is turned a quarter about Z: its local X points up.
        $joints = $rig->solve(Pose::degrees(['arm' => [0, 0, 90]], translations: ['piston' => new Vec3(0.5, 0.0, 0.0), 'arm' => new Vec3(0.0, 0.0, 2.0)]));

        $this->assertTrue($joints['arm'][0]->equals(new Vec3(0.0, 1.0, 2.0), 1e-12));
        $this->assertTrue($joints['piston'][0]->equals(new Vec3(0.0, 2.5, 2.0), 1e-12));
        $this->assertTrue($joints['tip'][0]->equals(new Vec3(0.0, 3.5, 2.0), 1e-12));
    }

    public function testTranslationsBlendAgainstZeroAndSurviveRawPoses(): void
    {
        $a = new Pose(translations: ['x' => new Vec3(2.0, 0.0, 0.0)]);
        $b = new Pose(translations: ['y' => new Vec3(0.0, 4.0, 0.0)]);
        $mid = Pose::blend($a, $b, 0.25);

        $this->assertTrue($mid->translation('x')->equals(new Vec3(1.5, 0.0, 0.0), 1e-12));
        $this->assertTrue($mid->translation('y')->equals(new Vec3(0.0, 1.0, 0.0), 1e-12));
        $this->assertEquals($mid->raw(), Pose::fromRaw($mid->raw())->raw());
        // Untranslated poses keep the two-element raw form.
        $this->assertCount(2, Pose::blendRaw((new Pose())->raw(), Pose::degrees(['x' => [10]])->raw(), 0.5));
        $this->assertSame([2.0, 0.0, 0.0], PoseClip::keyframes([[0.0, $a], [1.0, $b]])->sampleRaw(0.0)[2]['x'] ?? null);
    }

    public function testTranslationMovesSkinnedVertices(): void
    {
        $rig = (new PoseRig())->joint('a', null, new Vec3(0.0, 0.0, 0.0));
        $mesh = BoxMesh::generate(1.0, 1.0, 1.0);
        $skin = SkinnedMeshData::fromInfluences($mesh, array_fill(0, $mesh->vertexCount(), ['a' => 1.0]), $rig);
        $moved = $skin->skin($skin->palette($rig, (new Pose(translations: ['a' => new Vec3(0.0, 3.0, 0.0)]))->raw()));

        $this->assertEqualsWithDelta($mesh->vertices[1] + 3.0, $moved->vertices[1], 1e-9);
    }

    public function testASpawnedFigurePlaysTheClipOnItsParts(): void
    {
        $document = $this->document();
        $document->register();
        $world = new World();
        $world->createEntity(); // the figure's ids do not start at 1
        $root = PoseFigure::spawn($world, $document, new Vec3(5.0, 0.0, 0.0), clip: 'open');

        $player = $world->getComponent($root, PosePlayer::class);
        $this->assertSame('gate/open', $player->clip);
        $this->assertSame(['base', 'leaf', 'knob'], array_keys($player->bindings));
        // An offset part hangs on a child of its joint, one without sits on the joint.
        $leaf = $world->getComponent($player->bindings['leaf'], Transform3D::class);
        $this->assertFalse($world->hasComponent($player->bindings['leaf'], MeshRenderer::class));
        $this->assertCount(1, $leaf->childEntityIds);
        $this->assertSame('box', $world->getComponent($leaf->childEntityIds[0], MeshRenderer::class)->meshId);
        $this->assertSame('ball', $world->getComponent($player->bindings['knob'], MeshRenderer::class)->meshId);

        $system = new PosePlayerSystem();
        $system->update($world, 2.0);
        // Base 0.1 + root offset 0.05, leaf offset 1.0 + translation 2.2.
        $this->assertEqualsWithDelta(3.35, $leaf->position->y, 1e-9);
    }
}
