<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\VioRenderer3D;

/**
 * warmMaterialPrograms() on a real backend: it builds what the first frame after a
 * material change would build, step by step, and leaves that frame nothing to compile.
 * Which adapter ran is the machine's (software adapters prove the sequence, not the cost).
 */
#[RequiresPhpExtension('vio')]
#[Group('native-gpu')]
#[Group('gpu')]
final class VioMaterialWarmTest extends TestCase
{
    protected function setUp(): void
    {
        MaterialRegistry::clear();
    }

    protected function tearDown(): void
    {
        MaterialRegistry::clear();
    }

    /** @return \VioContext */
    private function context(): mixed
    {
        $ctx = @vio_create('auto', ['width' => 32, 'height' => 32, 'headless' => true, 'vsync' => false]);
        if ($ctx === false) {
            $this->markTestSkipped('vio_create(headless) unavailable');
        }
        if (!vio_supports_feature($ctx, VIO_FEATURE_3D_PIPELINE)) {
            vio_destroy($ctx);
            $this->markTestSkipped('backend has no 3D pipeline');
        }
        return $ctx;
    }

    public function testAbandonedWarmIsFinishedByTheNextFrame(): void
    {
        $ctx = $this->context();
        try {
            $renderer = new VioRenderer3D($ctx, 32, 32);
            $renderer->warmShaders();
            MaterialRegistry::register('warm_test_leaf', new Material(alphaCutoff: 0.5));

            $warm = $renderer->warmMaterialPrograms();
            self::assertTrue($warm->valid(), 'a first step is there');
            unset($warm); // abandoned after the first program

            $renderer->beginFrame();
            $renderer->endFrame();
            $programs = array_column($renderer->shaderCompileTimings(), 0);
            self::assertContains('default@+cutout', $programs, 'the frame finished the rebuild');
            self::assertSame([], iterator_to_array($renderer->warmMaterialPrograms(), false), 'and nothing is left');
        } finally {
            vio_destroy($ctx);
        }
    }

    public function testStepsCountUpAndTheFirstFrameFindsNothingToCompile(): void
    {
        $ctx = $this->context();
        try {
            $renderer = new VioRenderer3D($ctx, 32, 32);
            $renderer->warmShaders();

            // Registered after the warm-up, as a game does from its onInit.
            MaterialRegistry::register('warm_test_leaf', new Material(alphaCutoff: 0.5));
            MaterialRegistry::register('warm_test_glass', new Material(alpha: 0.4));

            $steps = [];
            $warm = $renderer->warmMaterialPrograms();
            foreach ($warm as $step) {
                $steps[] = $step;
            }
            self::assertSame(count($steps), $warm->getReturn());
            self::assertNotSame([], $steps, 'new materials leave programs to build');
            $total = $steps[0]->total;
            foreach ($steps as $i => $step) {
                self::assertSame($i + 1, $step->done, 'done runs 1..total without a gap');
                self::assertSame($total, $step->total, 'the total is fixed before the first compile');
                self::assertGreaterThanOrEqual(0.0, $step->ms);
            }
            self::assertSame($total, $steps[count($steps) - 1]->done);
            self::assertContains('default@+cutout', array_map(static fn($s) => $s->program, $steps));

            // Nothing left: neither a second call nor the first frame compiles a program.
            $compiled = count($renderer->shaderCompileTimings());
            self::assertSame([], iterator_to_array($renderer->warmMaterialPrograms(), false));
            $renderer->beginFrame();
            $renderer->endFrame();
            self::assertCount($compiled, $renderer->shaderCompileTimings());
        } finally {
            vio_destroy($ctx);
        }
    }
}
