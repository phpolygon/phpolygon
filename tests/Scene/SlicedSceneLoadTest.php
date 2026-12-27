<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Scene;

use PHPolygon\Component\Transform3D;
use PHPolygon\Engine;
use PHPolygon\EngineConfig;
use PHPolygon\Runtime\Warmup\Slice;
use PHPolygon\Runtime\Warmup\SlicedWarmupTask;
use PHPolygon\Runtime\Warmup\WarmupRunner;
use PHPolygon\Scene\Scene;
use PHPolygon\Scene\SceneBuilder;
use PHPUnit\Framework\TestCase;

/** A progressive scene load driven in slices: the build may pause, the world never gets a half loaded scene. */
final class SlicedSceneLoadTest extends TestCase
{
    public function testTheBuildPausesAndTheWorldIsFilledInOneGo(): void
    {
        $engine = new Engine(new EngineConfig(headless: true));
        $scene = new class extends Scene {
            public static int $built = 0;
            public static int $loaded = 0;

            public function getName(): string
            {
                return 'sliced';
            }

            public function build(SceneBuilder $builder): void
            {
                foreach (['a', 'b', 'c'] as $name) {
                    $builder->entity($name)->with(new Transform3D());
                    self::$built++;
                }
            }

            public function onLoad(Engine $engine): void
            {
                foreach (['d', 'e'] as $name) {
                    (new SceneBuilder())->entity($name);
                    self::$loaded++;
                }
            }
        };
        $engine->scenes->register('sliced', $scene::class);

        $runner = new WarmupRunner(static fn(): float => 0.0);
        $runner->add(new SlicedWarmupTask('load', static function () use ($engine): void {
            $gen = $engine->scenes->loadSceneProgressive('sliced');
            while ($gen->valid()) {
                $gen->next();
            }
        }, sliceSeconds: 0.0, clock: static fn(): float => 0.0));

        $seen = [];
        while ($runner->step(0.0)) {
            $seen[] = [$scene::$built, $scene::$loaded];
        }

        // Paused before each of the three declarations, never once materializing had begun.
        $this->assertSame([[0, 0], [1, 0], [2, 0]], $seen);
        $this->assertSame(2, $scene::$loaded);
        $this->assertSame(WarmupRunner::DONE, $runner->results()['load']['status']);
    }
}
