<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPUnit\Framework\TestCase;
use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\SignalSpin;
use PHPolygon\Component\SignalSwitch;
use PHPolygon\Component\SignalTrack;
use PHPolygon\Component\SignalTrackItem;
use PHPolygon\Component\Signals;
use PHPolygon\Component\StagedSignal;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\Serializer\AttributeSerializer;
use PHPolygon\ECS\World;
use PHPolygon\Math\Vec3;
use PHPolygon\Motion\TrackEnd;
use PHPolygon\Scene\SceneBuilder;
use PHPolygon\System\SignalMotionSystem;
use PHPolygon\System\StagedSceneSystem;
use PHPolygon\System\Transform3DSystem;

/**
 * Machines declared as scene content, where no entity id exists yet: the track takes its marked children as pool,
 * parts listen to the nearest ancestor with signals, and a track can go back to its start when switched off.
 */
class SignalWiringTest extends TestCase
{
    /**
     * A machine from a scene: a root with signals and a track, two marked items (the first with a lamp), a child
     * that is no item, and a roller below an intermediate node.
     *
     * @return array{0: World, 1: array<string, int>, 2: SignalTrack, 3: Signals}
     */
    private function machine(bool $rewind = false): array
    {
        $builder = new SceneBuilder();
        $track = new SignalTrack([new Vec3(0, 0, 0), new Vec3(10, 0, 0)], speed: 1.0, end: TrackEnd::Loop, runChannel: 'run');
        $track->startDistances = [4.0, 1.0];
        $track->rewindWhenOff = $rewind;
        $signals = new Signals();

        $root = $builder->entity('root')->with(new Transform3D())->with($signals)->with($track);
        $first = $root->child('first')->with(new Transform3D())->with(new MeshRenderer('box', 'mat'))->with(new SignalTrackItem());
        $first->child('lamp')->with(new Transform3D())->with(new MeshRenderer('lamp', 'mat'))->with(new SignalSwitch('labelled'));
        $root->child('casing')->with(new Transform3D())->with(new MeshRenderer('box', 'mat'));
        $root->child('second')->with(new Transform3D())->with(new MeshRenderer('box', 'mat'))->with(new SignalTrackItem());
        $root->child('node')->with(new Transform3D())
            ->child('roller')->with(new Transform3D())->with(new SignalSpin(new Vec3(0, 0, 1), speed: 1.0, runChannel: 'run'));

        $world = new World();
        $ids = $builder->materialize($world);
        $world->addSystem(new Transform3DSystem());
        $world->addSystem(new SignalMotionSystem());

        // The builder materialises copies of the declared components.
        return [$world, $ids, $world->getComponent($ids['root'], SignalTrack::class), $world->getComponent($ids['root'], Signals::class)];
    }

    private static function simulate(World $world, float $seconds): void
    {
        for ($i = 0, $n = (int) round($seconds * 20.0); $i < $n; $i++) {
            $world->update(0.05);
        }
    }

    private static function x(World $world, int $id): float
    {
        return $world->getComponent($id, Transform3D::class)->position->x;
    }

    private static function visible(World $world, int $id): bool
    {
        return $world->getComponent($id, MeshRenderer::class)->visible;
    }

    public function testATrackWithoutItemsTakesItsMarkedChildrenInDeclaredOrder(): void
    {
        [$world, $ids, $track] = $this->machine();
        $world->update(0.05);

        self::assertSame([$ids['first'], $ids['second']], $track->items);
        self::assertEqualsWithDelta(4.0, self::x($world, $ids['first']), 1e-9);
        self::assertEqualsWithDelta(1.0, self::x($world, $ids['second']), 1e-9);
        self::assertTrue(self::visible($world, $ids['casing']), 'an unmarked child is no item');
        self::assertEqualsWithDelta(0.0, self::x($world, $ids['casing']), 1e-9);
    }

    public function testAnAuthoredPoolIsKept(): void
    {
        [$world, $ids, $track] = $this->machine();
        $track->items = [$ids['second']];
        $world->update(0.05);

        self::assertSame([$ids['second']], $track->items);
    }

    public function testPartsListenToTheNearestAncestorWithSignals(): void
    {
        [$world, $ids, , $signals] = $this->machine();
        $signals->set('run', true);
        $signals->set('labelled', true);
        self::simulate($world, 1.0);

        $spin = $world->getComponent($ids['roller'], SignalSpin::class);
        self::assertGreaterThan(0.9, $spin->angle);
        self::assertNull($spin->source, 'resolved when read, nothing is written into the component');
        self::assertTrue(self::visible($world, $ids['lamp']));

        $signals->set('labelled', false);
        $world->update(0.05);
        self::assertFalse(self::visible($world, $ids['lamp']));
    }

    public function testOwnSignalsAndAnExplicitSourceComeBeforeAncestors(): void
    {
        [$world, $ids, , $signals] = $this->machine();
        $signals->set('run', true);
        $world->attachComponent($ids['node'], new Signals(['run' => false]));
        $other = $world->createEntity();
        $other->attach(new Signals(['labelled' => true]));
        $world->getComponent($ids['lamp'], SignalSwitch::class)->source = $other->id;
        self::simulate($world, 1.0);

        self::assertSame(0.0, $world->getComponent($ids['roller'], SignalSpin::class)->angle, 'the nearer signals win');
        self::assertTrue(self::visible($world, $ids['lamp']), 'an explicit source wins');
    }

    public function testASwitchInsideAnItemWritesAgainAfterTheTrackShowedTheItem(): void
    {
        [$world, $ids, $track] = $this->machine();
        $world->update(0.05);
        self::assertFalse(self::visible($world, $ids['lamp']), 'its channel is off');

        $track->clearItems();
        $world->update(0.05);

        self::assertTrue(self::visible($world, $ids['first']));
        self::assertFalse(self::visible($world, $ids['lamp']), 'showing the item must not leave its switched part lit');
    }

    public function testASwitchedOffTrackWithRewindGoesBackToItsStartPlaces(): void
    {
        [$world, $ids, $track, $signals] = $this->machine(rewind: true);
        $signals->set('run', true);
        self::simulate($world, 2.0);
        self::assertEqualsWithDelta(6.0, self::x($world, $ids['first']), 0.05);

        $signals->set('run', false);
        $world->update(0.05);

        self::assertEqualsWithDelta(4.0, self::x($world, $ids['first']), 1e-9);
        self::assertEqualsWithDelta(1.0, self::x($world, $ids['second']), 1e-9);
        self::assertSame(0.0, $track->travel);
        self::assertSame(0.0, $track->drive);
        self::assertFalse(self::visible($world, $ids['lamp']));

        $signals->set('run', true);
        self::simulate($world, 1.0);
        self::assertEqualsWithDelta(5.0, self::x($world, $ids['first']), 0.05, 'and starts over from there');
    }

    public function testWithoutRewindAHaltedTrackStandsWhereItIs(): void
    {
        [$world, $ids, , $signals] = $this->machine();
        $signals->set('run', true);
        self::simulate($world, 2.0);
        $signals->set('run', false);
        self::simulate($world, 1.0);

        self::assertEqualsWithDelta(6.0, self::x($world, $ids['first']), 0.05);
    }

    public function testRewindIgnoresTheHaltChannelAndAPausedSystem(): void
    {
        [$world, $ids, $track, $signals] = $this->machine(rewind: true);
        $track->haltChannel = 'blocked';
        $signals->set('run', true);
        self::simulate($world, 2.0);
        $signals->set('blocked', true);
        self::simulate($world, 1.0);
        self::assertEqualsWithDelta(6.0, self::x($world, $ids['first']), 0.05, 'halted, not switched off');

        $system = null;
        foreach ($world->getSystems() as $candidate) {
            $system = $candidate instanceof SignalMotionSystem ? $candidate : $system;
        }
        self::assertNotNull($system);
        $system->timeScale = 0.0;
        $world->update(0.05);
        self::assertEqualsWithDelta(6.0, self::x($world, $ids['first']), 0.05, 'a pause switches nothing off');
    }

    public function testAStagedSignalWritesTheSignalsOfItsNearestAncestor(): void
    {
        $builder = new SceneBuilder();
        $root = $builder->entity('root')->with(new Transform3D())->with(new Signals());
        $root->child('switch')->with(new Transform3D())->with(new StagedSignal('belt', 'run'));
        $world = new World();
        $ids = $builder->materialize($world);
        $signals = $world->getComponent($ids['root'], Signals::class);
        $world->addSystem(new StagedSceneSystem(fn (string $key): bool => true));
        $world->update(0.05);

        self::assertTrue($signals->get('run'));
        self::assertNull($world->getComponent($ids['switch'], StagedSignal::class)->source);
    }

    public function testTheNewDataSurvivesTheJsonRoundTrip(): void
    {
        $serializer = new AttributeSerializer();
        $track = new SignalTrack([new Vec3(0, 0, 0), new Vec3(1, 0, 0)]);
        $track->rewindWhenOff = true;
        foreach ([$track, new SignalTrackItem()] as $component) {
            $json = json_encode($serializer->toArray($component), JSON_THROW_ON_ERROR);
            /** @var array<string, mixed> $data */
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            $copy = $serializer->fromArray($data, $component::class);

            self::assertEquals($serializer->toArray($component), $serializer->toArray($copy));
        }
    }
}
