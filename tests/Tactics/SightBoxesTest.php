<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Tactics;

use PHPolygon\Component\BoxCollider3D;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Math\Rng;
use PHPolygon\Math\Vec3;
use PHPolygon\Physics\Raycaster3D;
use PHPolygon\System\Physics3DSystem;
use PHPolygon\Tactics\SightBoxes;
use PHPolygon\Tactics\TacticalLimits;
use PHPUnit\Framework\TestCase;

class SightBoxesTest extends TestCase
{
    public function testItAnswersLikeTheRaycasterOnTheWorld(): void
    {
        $rng = new Rng(5);
        $world = new World();
        $world->addSystem(new Physics3DSystem());
        for ($i = 0; $i < 40; $i++) {
            $world->createEntity()
                ->attach(new Transform3D(new Vec3($rng->floatRange(-15.0, 15.0), 1.0, $rng->floatRange(-15.0, 15.0))))
                ->attach(new BoxCollider3D(
                    size: new Vec3($rng->floatRange(0.3, 4.0), $rng->floatRange(0.5, 3.0), $rng->floatRange(0.3, 4.0)),
                    isTrigger: $i % 9 === 0,
                ));
        }
        $world->update(1.0 / 60.0);
        $boxes = SightBoxes::fromWorld($world);
        $copy = SightBoxes::fromString($boxes->toString());
        $raycaster = new Raycaster3D();

        $blocked = 0;
        for ($i = 0; $i < 600; $i++) {
            $from = new Vec3($rng->floatRange(-18.0, 18.0), $rng->floatRange(0.2, 2.0), $rng->floatRange(-18.0, 18.0));
            $to = new Vec3($rng->floatRange(-18.0, 18.0), $rng->floatRange(0.2, 2.0), $rng->floatRange(-18.0, 18.0));
            $expected = $raycaster->segmentBlocked($world, $from, $to);
            $this->assertSame($expected, $boxes->blocks($from, $to), "segment {$i}");
            $this->assertSame($expected, $copy->blocks($from, $to), "copied, segment {$i}");
            $blocked += $expected ? 1 : 0;
        }
        $this->assertGreaterThan(100, $blocked);
        $this->assertLessThan(500, $blocked);
    }

    public function testBoxesCanBeAddedByHandAndCountAsARevision(): void
    {
        $boxes = new SightBoxes();
        $from = new Vec3(0.0, 1.0, -5.0);
        $to = new Vec3(0.0, 1.0, 5.0);
        $this->assertFalse($boxes->blocks($from, $to));
        $before = $boxes->revision();

        $boxes->add(new Vec3(-1.0, 0.0, -0.5), new Vec3(1.0, 2.0, 0.5));

        $this->assertTrue($boxes->blocks($from, $to));
        $this->assertGreaterThan($before, $boxes->revision());
    }

    public function testLimitsForbidNearZonesAndAnythingAnObserverSees(): void
    {
        $boxes = new SightBoxes();
        $boxes->add(new Vec3(-2.0, 0.0, 14.0), new Vec3(2.0, 3.0, 15.0));
        $limits = new TacticalLimits(minDistance: 8.0, excluded: [[20.0, -5.0, 30.0, 5.0]], hidden: true);
        $observer = [new Vec3(0.0, 1.6, 0.0)];

        $this->assertTrue($limits->permits(new Vec3(0.0, 0.0, 17.0), $observer, $boxes), 'behind the wall');
        $this->assertFalse($limits->permits(new Vec3(10.0, 0.0, 0.0), $observer, $boxes), 'in plain sight');
        $this->assertFalse($limits->permits(new Vec3(2.2, 0.0, 17.0), $observer, $boxes), 'a shoulder shows');
        $this->assertFalse($limits->permits(new Vec3(25.0, 0.0, 0.0), [], $boxes), 'excluded zone');
        $this->assertFalse($limits->permits(new Vec3(5.0, 0.0, 0.0), $observer, new SightBoxes()), 'too near');
        $open = new TacticalLimits();
        $this->assertTrue($open->permits(new Vec3(0.1, 0.0, 0.0), $observer, $boxes), 'no limits by default');
        $this->assertFalse((new TacticalLimits(maxDistance: 5.0))->permits(new Vec3(0.0, 0.0, 6.0), $observer, $boxes));
    }
}
