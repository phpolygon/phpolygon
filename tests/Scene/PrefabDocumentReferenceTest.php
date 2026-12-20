<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Scene;

use PHPolygon\Component\SignalSwitch;
use PHPolygon\ECS\World;
use PHPolygon\Scene\EntityDeclaration;
use PHPolygon\Scene\Prefab;
use PHPolygon\Scene\SceneBuilder;
use PHPUnit\Framework\TestCase;

/** References between a prefab's anchor and its parts, next to the placing document's own. */
class PrefabDocumentReferenceTest extends TestCase
{
    public function test_references_from_and_to_the_anchor_resolve_per_instance(): void
    {
        $builder = new SceneBuilder();
        $builder->beginDocument();
        // The placing document uses the very ids the prefab uses inside.
        $first = $builder->prefabInstance(new SelfWiredRig(), 'A')->sourceId(2);
        $builder->prefabInstance(new SelfWiredRig(), 'B');
        $builder->entity('Watcher')->sourceId(1)->with(new SignalSwitch(source: 2));
        $builder->endDocument();

        $this->assertSame(1, $first->getPrefabSourceId());
        $this->assertSame(2, $first->getSourceId());

        $world = new World();
        $ids = $builder->materialize($world);

        $this->assertSame([], $builder->unresolvedReferences());
        // Names repeat across the instances, ids are handed out in declaration order.
        $anchorA = $ids['A'];
        $anchorB = $ids['B'];
        foreach ([$anchorA, $anchorB] as $anchor) {
            $lever = $anchor + 1;
            $lamp = $anchor + 2;
            $this->assertSame($lever, $world->getComponent($anchor, SignalSwitch::class)->source);
            $this->assertSame($anchor, $world->getComponent($lamp, SignalSwitch::class)->source);
        }
        $this->assertSame($anchorA, $world->getComponent($ids['Watcher'], SignalSwitch::class)->source);
    }

    public function test_an_override_on_the_anchor_refers_to_the_placing_document(): void
    {
        $builder = new SceneBuilder();
        $builder->beginDocument();
        $builder->entity('Outside')->sourceId(2);
        $builder->prefabInstance(new SelfWiredRig(), 'A')->withOverride(new SignalSwitch(source: 2));
        $builder->endDocument();

        $world = new World();
        $ids = $builder->materialize($world);

        $this->assertSame($ids['Outside'], $world->getComponent($ids['A'], SignalSwitch::class)->source);
    }

    public function test_a_placed_prefab_resolves_the_same_way(): void
    {
        $builder = new SceneBuilder();
        $builder->beginDocument();
        $builder->spawn(new SelfWiredRig())->place()->sourceId(9);
        $builder->entity('Watcher')->with(new SignalSwitch(source: 9));
        $builder->endDocument();

        $world = new World();
        $ids = $builder->materialize($world);

        $this->assertSame([], $builder->unresolvedReferences());
        $this->assertSame($ids['SelfWiredRig'], $world->getComponent($ids['Watcher'], SignalSwitch::class)->source);
        $this->assertSame($ids['Lever'], $world->getComponent($ids['SelfWiredRig'], SignalSwitch::class)->source);
    }
}

class SelfWiredRig extends Prefab
{
    public function build(SceneBuilder $builder): EntityDeclaration
    {
        $builder->beginDocument();
        $rig = $builder->entity($this->getInstanceName())->sourceId(1)->with(new SignalSwitch(source: 2));
        $rig->child('Lever')->sourceId(2);
        $rig->child('Lamp')->with(new SignalSwitch(source: 1));
        $builder->endDocument();

        return $rig;
    }
}
