<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Character;

use PHPolygon\Character\FigureMergeRequest;
use PHPolygon\Character\FigureMerger;
use PHPolygon\Character\FigurePart;
use PHPolygon\Character\FigureSkin;
use PHPolygon\Character\HumanoidDetail;
use PHPolygon\Character\HumanoidKit;
use PHPolygon\Character\HumanoidLayout;
use PHPolygon\Character\HumanoidRig;
use PHPolygon\Character\HumanoidSoftWeights;
use PHPolygon\Character\HumanoidSpec;
use PHPolygon\Geometry\MeshData;
use PHPolygon\Geometry\PackedMeshData;
use PHPolygon\Geometry\SkinnedMeshData;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;
use PHPUnit\Framework\TestCase;

/**
 * Soft joint weights on the real kit meshes (`HumanoidLayout::merged(..., skinned: true, weights: 'soft')`): weights
 * that sum to one, a rest pose that is still the rest pose, no more shrinking at the extreme poses than the numbers
 * below, and seams that stay closed where the rigid figure opens up. The kit is built once per class (its hand takes
 * seconds); the meshes are the real loft meshes, not boxes, because volume is the point.
 *
 * The tolerances were measured on the default kit (2026-12-21) and sit a little outside what came out; they are the
 * contract, not a wish. A linear blend of two joints shrinks what lies between them (cos of half the angle at the
 * middle of the blend), so none of these ratios is 1.
 */
final class SoftWeightsTest extends TestCase
{
    private const array MATERIALS = [
        FigurePart::CHEST => 'm', FigurePart::SHIRT => 'm', FigurePart::PANTS => 'm', FigurePart::SKIN => 'm',
        FigurePart::HAIR => 'm', FigurePart::SHOE => 'm', FigurePart::EYE_WHITE => 'm', FigurePart::PUPIL => 'm',
        FigurePart::GLINT => 'm', FigurePart::MOUTH => 'm',
    ];

    private static HumanoidSpec $spec;
    private static HumanoidLayout $layout;
    /** @var array<string, string> */
    private static array $packed;
    /** @var array<string, FigurePart> */
    private static array $parts = [];
    /** @var array<string, SkinnedMeshData> */
    private static array $cache = [];
    private static FigureSkin $rigid;
    private static FigureSkin $soft;

    public static function setUpBeforeClass(): void
    {
        self::$spec = new HumanoidSpec();
        $kit = new HumanoidKit(self::$spec);
        self::$layout = new HumanoidLayout($kit);
        self::$packed = $kit->packedMeshes();
        foreach (self::$layout->parts(self::MATERIALS, 0.0, null, false) as $part) {
            self::$parts[$part->name] = $part;
        }
        self::$rigid = FigureSkin::forSpec(self::$spec);
        self::$soft = FigureSkin::forSpec(self::$spec, HumanoidSoftWeights::SOFT);
    }

    /** One part merged alone with the given skin, as mesh with weights. */
    private static function part(string $name, FigureSkin $skin, ?FigurePart $as = null): SkinnedMeshData
    {
        $key = $name . '|' . spl_object_id($skin) . '|' . ($as?->name ?? '');
        if (!isset(self::$cache[$key])) {
            $part = $as ?? self::$parts[$name];
            $group = FigureMergeRequest::ofPacked('t', [$part], self::$packed, null, $skin)->run()->groups[0];
            self::$cache[$key] = new SkinnedMeshData(
                $group->mesh(),
                array_values(unpack('C*', (string) $group->joints) ?: []),
                array_values(unpack('g*', (string) $group->weights) ?: []),
                $skin->jointNames,
                $skin->inverseBind,
            );
        }

        return self::$cache[$key];
    }

    /** @return array{0: array<string, array{0: float, 1: float, 2: float, 3: float}>, 1: null} a raw pose */
    private static function pose(string $joint, float $x, float $y, float $z, float $degrees, ?string $second = null): array
    {
        $q = Quaternion::fromAxisAngle((new Vec3($x, $y, $z))->normalize(), deg2rad($degrees));
        $rotations = [$joint => [$q->x, $q->y, $q->z, $q->w]];
        if ($second !== null) {
            $rotations[$second] = $rotations[$joint];
        }

        return [$rotations, null];
    }

    /**
     * @param array{0: array<string, array{0: float, 1: float, 2: float, 3: float}>, 1: null} $raw
     * @return list<float> posed positions
     */
    private static function posed(SkinnedMeshData $mesh, FigureSkin $skin, array $raw): array
    {
        $rig = HumanoidRig::forSpec(self::$spec);

        return $mesh->skin(SkinnedMeshData::paletteFor($rig, $raw, $skin->jointNames, $skin->inverseBind))->vertices;
    }

    private static function joint(string $name): Vec3
    {
        $w = HumanoidRig::forSpec(self::$spec)->solveRaw([[], null])[$name];

        return new Vec3($w[0], $w[1], $w[2]);
    }

    /**
     * Mean distance of the vertices within $reach of a joint at rest, posed against rest: the "radius" of a part
     * about its joint. A rigid part keeps it at exactly 1.
     *
     * @param array{0: array<string, array{0: float, 1: float, 2: float, 3: float}>, 1: null} $raw
     */
    private static function radiusRatio(string $part, string $joint, array $raw, float $reach = 0.09): float
    {
        $mesh = self::part($part, self::$soft);
        $rest = $mesh->mesh->vertices;
        $posed = self::posed($mesh, self::$soft, $raw);
        $c = self::joint($joint);
        $solved = HumanoidRig::forSpec(self::$spec)->solveRaw($raw)[$joint];
        $sumRest = 0.0;
        $sumPosed = 0.0;
        for ($i = 0; $i < count($rest); $i += 3) {
            $d = sqrt(($rest[$i] - $c->x) ** 2 + ($rest[$i + 1] - $c->y) ** 2 + ($rest[$i + 2] - $c->z) ** 2);
            if ($d > $reach) {
                continue;
            }
            $sumRest += $d;
            $sumPosed += sqrt(($posed[$i] - $solved[0]) ** 2 + ($posed[$i + 1] - $solved[1]) ** 2 + ($posed[$i + 2] - $solved[2]) ** 2);
        }
        self::assertGreaterThan(0.0, $sumRest, "part {$part} has no vertex within {$reach} m of {$joint}");

        return $sumPosed / $sumRest;
    }

    private static function volume(MeshData $m): float
    {
        $v = 0.0;
        $p = $m->vertices;
        $i = $m->indices;
        for ($k = 0, $n = count($i); $k < $n; $k += 3) {
            [$a, $b, $c] = [$i[$k] * 3, $i[$k + 1] * 3, $i[$k + 2] * 3];
            $v += ($p[$a] * ($p[$b + 1] * $p[$c + 2] - $p[$b + 2] * $p[$c + 1]) - $p[$a + 1] * ($p[$b] * $p[$c + 2] - $p[$b + 2] * $p[$c]) + $p[$a + 2] * ($p[$b] * $p[$c + 1] - $p[$b + 1] * $p[$c])) / 6.0;
        }

        return $v;
    }

    /** @param array{0: array<string, array{0: float, 1: float, 2: float, 3: float}>, 1: null} $raw */
    private static function volumeRatio(string $part, array $raw): float
    {
        $mesh = self::part($part, self::$soft);
        $posed = new MeshData(self::posed($mesh, self::$soft, $raw), $mesh->mesh->normals, $mesh->mesh->uvs, $mesh->mesh->indices);

        return self::volume($posed) / self::volume($mesh->mesh);
    }

    public function testRigidStaysTheDefaultAndTheBytesAreTheOldOnes(): void
    {
        // The merge before this feature: every vertex of a placement carries the placement's rigid influences.
        $parts = array_values(array_filter(self::$layout->parts(self::MATERIALS, 0.0, null, false), static fn (FigurePart $p): bool => $p->role !== FigurePart::GROUND));
        $request = FigureMergeRequest::ofPacked('t', $parts, self::$packed, null, self::$rigid);
        $payload = $request->payload();
        self::assertSame(['meshes', 'placements', 'groups', 'skin'], array_keys($payload), 'a rigid payload keeps its old shape');
        $merged = FigureMerger::mergeSkinned($payload);
        $joints = array_fill(0, $payload['groups'], '');
        $weights = array_fill(0, $payload['groups'], '');
        foreach ($payload['placements'] as $i => $placement) {
            $n = PackedMeshData::unpack($payload['meshes'][$placement[1]])->vertexCount;
            $slots = $payload['skin'][$i];
            $j = '';
            $w = [];
            for ($k = 0; $k < 4; $k++) {
                $j .= pack('C', $slots[$k][0] ?? 0);
                $w[] = $slots[$k][1] ?? 0.0;
            }
            $joints[$placement[0]] .= str_repeat($j, $n);
            $weights[$placement[0]] .= str_repeat(pack('g4', ...$w), $n);
        }
        foreach ($merged as $g => $answer) {
            self::assertSame($joints[$g], $answer[1]);
            self::assertSame($weights[$g], $answer[2]);
        }
        self::assertFalse(self::$rigid->isSoft());
        self::assertSame(HumanoidRig::forSpec(self::$spec)->jointNames(), self::$rigid->jointNames);
    }

    public function testASoftFigureHasOtherIdsThanARigidOne(): void
    {
        $rigid = self::$layout->mergeRequestPacked(self::MATERIALS, self::$packed, skinned: true)->run();
        $soft = self::$layout->mergeRequestPacked(self::MATERIALS, self::$packed, skinned: true, weights: HumanoidSoftWeights::SOFT)->run();
        self::assertCount(count($rigid->groups), $soft->groups);
        $differing = 0;
        foreach ($rigid->groups as $i => $g) {
            self::assertSame($g->packed, $soft->groups[$i]->packed, 'the geometry is the same, only the weights differ');
            $differs = $g->weights !== $soft->groups[$i]->weights;
            self::assertSame($differs, $g->meshId !== $soft->groups[$i]->meshId, 'the id follows the weights');
            $differing += $differs ? 1 : 0;
        }
        self::assertGreaterThan(0, $differing);
        self::assertTrue($soft->isSkinned());
    }

    public function testSoftWeightsNeedASkinnedFigureAndKnowTwoModes(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        self::$layout->mergeRequestPacked(self::MATERIALS, self::$packed, weights: HumanoidSoftWeights::SOFT);
    }

    public function testAnUnknownWeightsModeIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        FigureSkin::forSpec(self::$spec, 'smooth');
    }

    public function testEveryVertexHasFiniteWeightsThatSumToOne(): void
    {
        $count = count(self::$soft->jointNames);
        foreach (array_keys(self::$parts) as $name) {
            $mesh = self::part($name, self::$soft);
            for ($v = 0, $n = $mesh->mesh->vertexCount(); $v < $n; $v++) {
                $sum = 0.0;
                $last = 2.0;
                for ($k = 0; $k < 4; $k++) {
                    $w = $mesh->weights[$v * 4 + $k];
                    self::assertFalse(is_nan($w) || is_infinite($w), "{$name} vertex {$v}");
                    self::assertGreaterThanOrEqual(0.0, $w);
                    self::assertLessThanOrEqual($last + 1e-7, $w, "{$name} vertex {$v}: heaviest first");
                    $last = $w;
                    $sum += $w;
                    self::assertLessThan($count, $mesh->joints[$v * 4 + $k]);
                    if ($w === 0.0) {
                        self::assertSame(0, $mesh->joints[$v * 4 + $k], 'an unused slot is joint 0');
                    }
                }
                self::assertEqualsWithDelta(1.0, $sum, 2e-6, "{$name} vertex {$v}");
            }
        }
    }

    public function testTheRestPoseIsStillTheRestPose(): void
    {
        $rig = HumanoidRig::forSpec(self::$spec);
        $palette = SkinnedMeshData::paletteFor($rig, [[], null], self::$soft->jointNames, self::$soft->inverseBind);
        foreach (['Torso', 'Hip', 'Deltoid_0', 'Arm_1', 'Forearm_0', 'Hand_0', 'Leg_1', 'Shin_0', 'Foot_1', 'Neck', 'Head'] as $name) {
            $mesh = self::part($name, self::$soft);
            $skinned = $mesh->skin($palette)->vertices;
            foreach ($mesh->mesh->vertices as $i => $x) {
                self::assertEqualsWithDelta($x, $skinned[$i], 1e-5, "{$name} component {$i}");
            }
        }
    }

    public function testPartsAwayFromTheSeamsStayRigid(): void
    {
        // The face, the hair and the cap have no links; the middle of a limb is one joint.
        foreach (['Eyes', 'Mouth', 'Hair', 'Nose'] as $name) {
            self::assertSame(self::part($name, self::$rigid)->weights, self::part($name, self::$soft)->weights, $name);
        }
        $index = array_flip(self::$soft->jointNames);
        $mesh = self::part('Forearm_0', self::$soft);
        $middle = 0;
        for ($v = 0; $v < $mesh->mesh->vertexCount(); $v++) {
            $y = $mesh->mesh->vertices[$v * 3 + 1];
            $elbow = self::joint('elbow_r')->y;
            if (abs($y - ($elbow - 0.13)) < 0.03) {
                $middle++;
                self::assertSame($index['elbow_r'], $mesh->joints[$v * 4]);
                self::assertSame(1.0, $mesh->weights[$v * 4]);
            }
        }
        self::assertGreaterThan(10, $middle);
    }

    public function testAGarmentPieceIsWeightedLikeItsBasePart(): void
    {
        $base = self::$parts['Torso'];
        $jacket = new FigurePart('Torso:jacket', $base->position, $base->rotation, $base->scale, $base->meshId, $base->role, $base->castShadows, $base->materialId);
        $a = self::part('Torso', self::$soft);
        $b = self::part('Torso:jacket', self::$soft, $jacket);
        self::assertSame($a->weights, $b->weights);
        self::assertSame($a->joints, $b->joints);
        // The rigid skin takes the suffix too.
        self::assertSame(self::part('Torso', self::$rigid)->weights, self::part('Torso:jacket', self::$rigid, $jacket)->weights);
    }

    public function testTheSameShapeAtTheSamePlaceGetsTheSameWeightsWhoseNameItHas(): void
    {
        // Weights come from where a vertex is, not which part it belongs to: the pelvis and the torso agree at the waist.
        $skin = self::$soft;
        $p = new Vec3(0.02, 0.94, 0.05);
        self::assertEquals($skin->weightsAt('Torso', $p), $skin->weightsAt('Hip', $p));
        $q = new Vec3(0.13, 1.3, 0.0);
        self::assertEquals($skin->weightsAt('Arm_1', $q), $skin->weightsAt('Deltoid_1', $q));
    }

    public function testTheWorkerPathGivesTheSameBytesAsTheCallingThread(): void
    {
        $request = self::$layout->mergeRequestPacked(self::MATERIALS, self::$packed, skinned: true, weights: HumanoidSoftWeights::SOFT);
        // A worker gets the payload through serialisation (the same data, rebuilt).
        $payload = unserialize(serialize($request->payload()));
        self::assertSame(FigureMerger::mergeSkinned($request->payload()), FigureMerger::mergeSkinned($payload));
        $inline = $request->run();
        $viaJob = $request->finish(FigureMerger::mergeSkinned($payload));
        foreach ($inline->groups as $i => $g) {
            self::assertSame($g->meshId, $viaJob->groups[$i]->meshId);
            self::assertSame($g->joints, $viaJob->groups[$i]->joints);
            self::assertSame($g->weights, $viaJob->groups[$i]->weights);
        }
    }

    public function testAFingeredFigureHasFiniteNormalisedWeightsAndMovesItsFingersWithTheirJoints(): void
    {
        $skin = FigureSkin::forSpec(self::$spec, HumanoidSoftWeights::SOFT, true);
        self::assertCount(47, $skin->jointNames);
        $hand = self::part('Hand_0', $skin);
        $onFingers = 0;
        for ($v = 0, $n = $hand->mesh->vertexCount(); $v < $n; $v++) {
            $sum = 0.0;
            for ($k = 0; $k < 4; $k++) {
                $w = $hand->weights[$v * 4 + $k];
                self::assertFalse(is_nan($w), "vertex {$v}");
                $sum += $w;
                if ($w > 0.5 && $hand->joints[$v * 4 + $k] >= 17) {
                    $onFingers++;
                }
            }
            self::assertEqualsWithDelta(1.0, $sum, 2e-6, "vertex {$v}");
        }
        self::assertGreaterThan(100, $onFingers, 'a good part of the hand follows the finger joints');
    }

    public function testFingersAreOptInAndTheWorkerPathKeepsTheirBytes(): void
    {
        self::assertCount(17, FigureSkin::forSpec(self::$spec, HumanoidSoftWeights::SOFT)->jointNames);
        $fingered = self::$layout->mergeRequestPacked(self::MATERIALS, self::$packed, skinned: true, weights: HumanoidSoftWeights::SOFT, fingers: true);
        $plain = self::$layout->mergeRequestPacked(self::MATERIALS, self::$packed, skinned: true, weights: HumanoidSoftWeights::SOFT);
        $ids = array_map(static fn ($g): string => $g->meshId, $fingered->run()->groups);
        self::assertNotSame($ids, array_map(static fn ($g): string => $g->meshId, $plain->run()->groups));
        $payload = unserialize(serialize($fingered->payload()));
        self::assertSame(FigureMerger::mergeSkinned($fingered->payload()), FigureMerger::mergeSkinned($payload));
    }

    public function testSoftAndFingeredBytesAreTheSameOnWorkerThreads(): void
    {
        $ran = [];
        foreach ([[HumanoidSoftWeights::SOFT, false], [HumanoidSoftWeights::SOFT, true], [HumanoidSoftWeights::RIGID, true]] as [$weights, $fingers]) {
            $payload = self::$layout->mergeRequestPacked(self::MATERIALS, self::$packed, skinned: true, weights: $weights, fingers: $fingers)->payload();
            $expected = FigureMerger::mergeSkinned($payload);
            foreach ([0, 2] as $workers) {
                if ($workers > 0 && !\PHPolygon\Thread\ParallelCapability::isAvailable()) {
                    continue;
                }
                $pool = new \PHPolygon\Thread\AsyncJobPool($workers, '512M', 60.0, 1);
                $pool->register('merge', FigureMerger::class . '::job');
                $pool->submit('a', 0, 0, 'merge', $payload);
                $answer = null;
                $deadline = hrtime(true) + 90_000_000_000;
                while ($answer === null && hrtime(true) < $deadline) {
                    foreach ($pool->collect() as $r) {
                        self::assertTrue($r->isOk(), (string) $r->error);
                        $answer = $r->value;
                    }
                    usleep(1000);
                }
                $pool->shutdown();
                self::assertSame($expected, $answer, "{$weights} fingers=" . ($fingers ? 'yes' : 'no') . " workers={$workers}");
                $ran[] = $workers;
            }
        }
        if (!\PHPolygon\Thread\ParallelCapability::isAvailable()) {
            self::markTestIncomplete('ext-parallel (ZTS) not available: only the inline pool ran');
        }
        self::assertSame([0, 2, 0, 2, 0, 2], $ran);
    }

    public function testTheGameBuildingARequestWithOfGetsTheSamePayloadAsOfPacked(): void
    {
        $skin = FigureSkin::forSpec(self::$spec, HumanoidSoftWeights::SOFT, true);
        // mergeRequest() builds and registers the kit meshes and goes through of(): the path of a game that merges in its thread.
        $viaRegistry = self::$layout->mergeRequest(self::MATERIALS, skinned: true, weights: HumanoidSoftWeights::SOFT, fingers: true)->payload();
        $packed = self::$layout->mergeRequestPacked(self::MATERIALS, self::$packed, skinned: true, weights: HumanoidSoftWeights::SOFT, fingers: true)->payload();
        self::assertSame($packed['softSkin'], $viaRegistry['softSkin']);
        self::assertSame(FigureMerger::mergeSkinned($packed), FigureMerger::mergeSkinned($viaRegistry));
        // The game rebuilds a skin from its cache with the three-argument constructor: that is a rigid skin.
        $rebuilt = new FigureSkin($skin->jointNames, $skin->inverseBind, $skin->bounds);
        self::assertFalse($rebuilt->isSoft());
    }

    public function testRigidWeightsWithFingersKeepTheWholeHandOnTheWristUntilAFingerStep(): void
    {
        $skin = FigureSkin::forSpec(self::$spec, HumanoidSoftWeights::RIGID, true);
        $wrist = array_search('wrist_r', $skin->jointNames, true);
        $hand = self::part('Hand_0', $skin);
        $onWrist = 0;
        for ($v = 0, $n = $hand->mesh->vertexCount(); $v < $n; $v++) {
            $sum = 0.0;
            for ($k = 0; $k < 4; $k++) {
                $sum += $hand->weights[$v * 4 + $k];
            }
            self::assertEqualsWithDelta(1.0, $sum, 2e-6);
            if ($hand->joints[$v * 4] === $wrist && $hand->weights[$v * 4] > 0.999) {
                $onWrist++;
            }
        }
        self::assertGreaterThan(100, $onWrist, 'the palm stays on the wrist');
    }

    public function testBothHandsFollowTheirFingers(): void
    {
        $skin = FigureSkin::forSpec(self::$spec, HumanoidSoftWeights::SOFT, true);
        foreach (['Hand_0' => '_r', 'Hand_1' => '_l'] as $name => $suffix) {
            $hand = self::part($name, $skin);
            $mine = 0;
            for ($v = 0, $n = $hand->mesh->vertexCount(); $v < $n; $v++) {
                $joint = $skin->jointNames[$hand->joints[$v * 4]];
                if ($hand->weights[$v * 4] > 0.5 && str_ends_with($joint, $suffix) && preg_match('/^(thumb|index|middle|ring|little)_/', $joint) === 1) {
                    $mine++;
                }
            }
            self::assertGreaterThan(100, $mine, $name);
        }
    }

    public function testDetailLevelsKeepTheSkeletonAndGetSoftWeightsToo(): void
    {
        foreach ([HumanoidDetail::medium(), HumanoidDetail::low()] as $detail) {
            $spec = (new HumanoidSpec())->withDetail($detail);
            $skin = FigureSkin::forSpec($spec, HumanoidSoftWeights::SOFT);
            self::assertSame(self::$soft->jointNames, $skin->jointNames);
            self::assertSame(self::$soft->inverseBind, $skin->inverseBind);
            self::assertSame(self::$soft->tables, $skin->tables, 'the links come from the rig, not from the mesh detail');
        }
        // A naked body weights the same places.
        $naked = FigureSkin::forSpec((new HumanoidSpec())->asNaked(), HumanoidSoftWeights::SOFT);
        self::assertSame(self::$soft->tables, $naked->tables);
    }

    public function testTheShoulderCapKeepsItsRadiusWhereTheFiftyFiftyOneCollapsed(): void
    {
        // Rejected before: 50/50 between chest and arm lost 65 % of the cap's radius at 0.6 rad and more.
        $at90 = self::radiusRatio('Deltoid_0', 'shoulder_r', self::pose('shoulder_r', 1, 0, 0, -90));
        $at150 = self::radiusRatio('Deltoid_0', 'shoulder_r', self::pose('shoulder_r', 1, 0, 0, -150));
        $side = self::radiusRatio('Deltoid_0', 'shoulder_r', self::pose('shoulder_r', 0, 0, 1, -90));
        self::assertGreaterThan(0.85, $at90, 'raised 90 degrees');
        self::assertGreaterThan(0.75, $at150, 'raised 150 degrees');
        self::assertGreaterThan(0.85, $side, 'out to the side');
        self::assertGreaterThan(0.85, self::radiusRatio('Arm_0', 'shoulder_r', self::pose('shoulder_r', 1, 0, 0, -90)));
        self::assertGreaterThan(0.72, self::volumeRatio('Deltoid_0', self::pose('shoulder_r', 1, 0, 0, -150)));
        self::assertGreaterThan(0.85, self::volumeRatio('Deltoid_0', self::pose('shoulder_r', 1, 0, 0, -90)));
        self::assertGreaterThan(0.98, self::volumeRatio('Arm_0', self::pose('shoulder_r', 1, 0, 0, -150)));
    }

    public function testTheElbowBentAHundredAndTwentyDegreesKeepsItsWidth(): void
    {
        $bend = self::pose('elbow_r', 1, 0, 0, -120);
        self::assertGreaterThan(0.78, self::radiusRatio('Arm_0', 'elbow_r', $bend));
        self::assertGreaterThan(0.85, self::radiusRatio('Forearm_0', 'elbow_r', $bend));
        self::assertGreaterThan(0.95, self::volumeRatio('Arm_0', $bend));
        self::assertGreaterThan(0.85, self::volumeRatio('Forearm_0', $bend));
    }

    public function testHipKneeAndWaistKeepTheirVolume(): void
    {
        $hip = self::pose('hip_r', 1, 0, 0, -90);
        self::assertGreaterThan(0.90, self::radiusRatio('Leg_0', 'hip_r', $hip));
        self::assertGreaterThan(0.88, self::volumeRatio('Hip', $hip));
        self::assertGreaterThan(0.90, self::volumeRatio('Leg_0', $hip));
        $knee = self::pose('knee_r', 1, 0, 0, 120);
        self::assertGreaterThan(0.84, self::radiusRatio('Leg_0', 'knee_r', $knee));
        self::assertGreaterThan(0.88, self::volumeRatio('Shin_0', $knee));
        self::assertGreaterThan(0.88, self::volumeRatio('Leg_0', $knee));
        $twist = self::pose('spine', 0, 1, 0, 25, 'chest');
        self::assertGreaterThan(0.97, self::volumeRatio('Torso', $twist));
        self::assertGreaterThan(0.95, self::volumeRatio('Hip', $twist));
        $bend = self::pose('spine', 1, 0, 0, -45);
        self::assertGreaterThan(0.95, self::volumeRatio('Torso', $bend));
        self::assertGreaterThan(0.93, self::volumeRatio('Hip', $bend));
    }

    /** @return array<string, array{0: array{0: array<string, array{0: float, 1: float, 2: float, 3: float}>, 1: null}}> */
    public static function eightPoses(): array
    {
        return [
            'arm forward 90' => [self::pose('shoulder_r', 1, 0, 0, -90, 'shoulder_l')],
            'arm raised 150' => [self::pose('shoulder_r', 1, 0, 0, -150, 'shoulder_l')],
            'elbow 120' => [self::pose('elbow_r', 1, 0, 0, -120, 'elbow_l')],
            'wrist 60' => [self::pose('wrist_r', 1, 0, 0, -60, 'wrist_l')],
            'hip 90' => [self::pose('hip_r', 1, 0, 0, -90, 'hip_l')],
            'knee 120' => [self::pose('knee_r', 1, 0, 0, 120, 'knee_l')],
            'torso twist 45' => [self::pose('spine', 0, 1, 0, 22, 'chest')],
            'waist bend 45' => [self::pose('spine', 1, 0, 0, -45)],
        ];
    }

    /**
     * "Closed" means: two vertices of neighbouring parts that touch at rest (within 1 cm) are still within 4 cm of
     * each other when posed, and the soft figure never opens wider than the rigid one does. Rigid opens 7 to 16 cm
     * at the joints (the overlapping limb ends hide it); soft stays within 3.6 cm (measured).
     *
     * @param array{0: array<string, array{0: float, 1: float, 2: float, 3: float}>, 1: null} $raw
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('eightPoses')]
    public function testSeamsStayClosedAtEightPoses(array $raw): void
    {
        foreach ([['Torso', 'Hip'], ['Torso', 'Neck'], ['Neck', 'Head'], ['Deltoid_0', 'Arm_0'], ['Arm_0', 'Forearm_0'], ['Forearm_0', 'Hand_0'], ['Hip', 'Leg_0'], ['Leg_0', 'Shin_0'], ['Shin_0', 'Foot_0']] as [$a, $b]) {
            $pairs = self::touching($a, $b);
            self::assertNotSame([], $pairs, "{$a} and {$b} touch at rest");
            $soft = self::separation($a, $b, $pairs, self::$soft, $raw);
            $rigid = self::separation($a, $b, $pairs, self::$rigid, $raw);
            self::assertLessThan(0.04, $soft, "{$a} - {$b} soft");
            self::assertLessThanOrEqual(max($rigid, 0.012), $soft, "{$a} - {$b}: soft is no more open than rigid (or 1.2 cm)");
        }
    }

    /** @return list<array{0: int, 1: int}> vertex index (x3) pairs of two parts within 1 cm at rest */
    private static function touching(string $a, string $b): array
    {
        $ra = self::part($a, self::$rigid)->mesh->vertices;
        $rb = self::part($b, self::$rigid)->mesh->vertices;
        $cells = [];
        for ($j = 0, $n = count($rb); $j < $n; $j += 3) {
            $cells[(int) floor($rb[$j] * 100) . ',' . (int) floor($rb[$j + 1] * 100) . ',' . (int) floor($rb[$j + 2] * 100)][] = $j;
        }
        $pairs = [];
        for ($i = 0, $n = count($ra); $i < $n; $i += 3) {
            [$cx, $cy, $cz] = [(int) floor($ra[$i] * 100), (int) floor($ra[$i + 1] * 100), (int) floor($ra[$i + 2] * 100)];
            $best = null;
            $bestDistance = 0.01;
            for ($dx = -1; $dx <= 1; $dx++) {
                for ($dy = -1; $dy <= 1; $dy++) {
                    for ($dz = -1; $dz <= 1; $dz++) {
                        foreach ($cells[($cx + $dx) . ',' . ($cy + $dy) . ',' . ($cz + $dz)] ?? [] as $j) {
                            $d = sqrt(($ra[$i] - $rb[$j]) ** 2 + ($ra[$i + 1] - $rb[$j + 1]) ** 2 + ($ra[$i + 2] - $rb[$j + 2]) ** 2);
                            if ($d < $bestDistance) {
                                $bestDistance = $d;
                                $best = $j;
                            }
                        }
                    }
                }
            }
            if ($best !== null) {
                $pairs[] = [$i, $best];
            }
        }

        return $pairs;
    }

    /**
     * @param list<array{0: int, 1: int}> $pairs
     * @param array{0: array<string, array{0: float, 1: float, 2: float, 3: float}>, 1: null} $raw
     */
    private static function separation(string $a, string $b, array $pairs, FigureSkin $skin, array $raw): float
    {
        $pa = self::posed(self::part($a, $skin), $skin, $raw);
        $pb = self::posed(self::part($b, $skin), $skin, $raw);
        $max = 0.0;
        foreach ($pairs as [$i, $j]) {
            $max = max($max, sqrt(($pa[$i] - $pb[$j]) ** 2 + ($pa[$i + 1] - $pb[$j + 1]) ** 2 + ($pa[$i + 2] - $pb[$j + 2]) ** 2));
        }

        return $max;
    }
}
