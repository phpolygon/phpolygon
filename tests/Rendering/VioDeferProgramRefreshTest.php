<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Math\Mat4;
use PHPolygon\Rendering\Command\DrawMesh;
use PHPolygon\Rendering\GraphicsSettings;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\ProcModeShaderRegistry;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\VioRenderer3D;

/**
 * VioRenderer3D::deferProgramRefresh(): frames between the steps of a stepped warm do not finish the rebuild.
 * Which adapter ran is the machine's (software adapters prove the sequence, not the cost).
 */
#[RequiresPhpExtension('vio')]
#[Group('native-gpu')]
#[Group('gpu')]
final class VioDeferProgramRefreshTest extends TestCase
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

    public function testDeferredFramesLeaveTheRebuildToTheSteppedWarm(): void
    {
        $ctx = $this->context();
        try {
            $renderer = new VioRenderer3D($ctx, 32, 32);
            $renderer->warmShaders();
            MaterialRegistry::register('defer_test_leaf', new Material(alphaCutoff: 0.5));

            $renderer->deferProgramRefresh(true);
            $before = count($renderer->shaderCompileTimings());
            $renderer->beginFrame();
            $renderer->endFrame();
            self::assertCount($before, $renderer->shaderCompileTimings(), 'a deferred frame compiles nothing');

            // The change stayed pending: the stepped warm still has the whole rebuild to do.
            $steps = iterator_to_array($renderer->warmMaterialPrograms(), false);
            self::assertNotSame([], $steps);
            self::assertContains('default@+cutout', array_map(static fn($s) => $s->program, $steps));

            // Nothing left afterwards, for a deferred and for a normal frame.
            $renderer->beginFrame();
            $renderer->endFrame();
            $renderer->deferProgramRefresh(false);
            $compiled = count($renderer->shaderCompileTimings());
            $renderer->beginFrame();
            $renderer->endFrame();
            self::assertCount($compiled, $renderer->shaderCompileTimings());
        } finally {
            vio_destroy($ctx);
        }
    }

    public function testADeferredFrameDrawsNoMeshAndBuildsNothingForIt(): void
    {
        $ctx = $this->context();
        try {
            $renderer = new VioRenderer3D($ctx, 32, 32);
            $renderer->warmShaders();
            MeshRegistry::register('defer_test_box', BoxMesh::generate(1.0, 1.0, 1.0));
            MaterialRegistry::register('defer_test_leaf', new Material(alphaCutoff: 0.5));
            $commands = new RenderCommandList();
            $commands->add(new DrawMesh('defer_test_box', 'defer_test_leaf', Mat4::identity()));

            $renderer->deferProgramRefresh(true);
            $before = count($renderer->shaderCompileTimings());
            $renderer->beginFrame();
            $renderer->render($commands);
            $renderer->endFrame();

            self::assertCount($before, $renderer->shaderCompileTimings(), 'drawing a deferred frame compiles nothing');
        } finally {
            vio_destroy($ctx);
            MeshRegistry::clear();
        }
    }

    public function testAWarmedSurfaceCutCompilesNothingWhenItStarts(): void
    {
        $ctx = $this->context();
        try {
            ProcModeShaderRegistry::enableInstanceParams();
            ProcModeShaderRegistry::registerSurfaceGlsl('', "#ifdef PHPOLYGON_SURFACE_CUT\n    if (v_instance_params.x > 0.5) {\n        discard;\n    }\n#endif\n", '', '');
            $renderer = new VioRenderer3D($ctx, 32, 32);
            MeshRegistry::register('defer_test_box', BoxMesh::generate(1.0, 1.0, 1.0));
            MaterialRegistry::register('defer_test_wall', new Material());
            iterator_to_array($renderer->warmMaterialPrograms(true), false);
            $commands = new RenderCommandList();
            $commands->add(new DrawMesh('defer_test_box', 'defer_test_wall', Mat4::identity()));

            ProcModeShaderRegistry::setSurfaceCut(true);
            $before = count($renderer->shaderCompileTimings());
            $renderer->beginFrame();
            $renderer->render($commands);
            $renderer->endFrame();

            self::assertCount($before, $renderer->shaderCompileTimings(), 'the first frame of the cut compiles nothing');
        } finally {
            vio_destroy($ctx);
            MeshRegistry::clear();
            ProcModeShaderRegistry::clear();
        }
    }

    public function testAWarmWithoutEarlierShadersStepsThroughEveryProgram(): void
    {
        $ctx = $this->context();
        try {
            $renderer = new VioRenderer3D($ctx, 32, 32);
            MaterialRegistry::register('defer_test_leaf', new Material(alphaCutoff: 0.5));
            $renderer->deferProgramRefresh(true);

            $steps = iterator_to_array($renderer->warmMaterialPrograms(), false);

            $programs = array_map(static fn($s) => $s->program, $steps);
            self::assertGreaterThan(5, count(array_keys($programs, 'base', true)), 'one step per base program');
            $fractions = array_map(static fn($s) => $s->done / $s->total, $steps);
            self::assertLessThanOrEqual(1.0, max($fractions));
            $compiled = count($renderer->shaderCompileTimings());
            $renderer->deferProgramRefresh(false);
            $renderer->beginFrame();
            $renderer->endFrame();
            self::assertCount($compiled, $renderer->shaderCompileTimings(), 'nothing left for the first frame');
        } finally {
            vio_destroy($ctx);
        }
    }

    public function testDrawingDespiteTheDeferralCompilesFirstAndPutsItBack(): void
    {
        $ctx = $this->context();
        try {
            $renderer = new VioRenderer3D($ctx, 32, 32);
            $renderer->deferProgramRefresh(true);
            $deferred = new \ReflectionProperty(VioRenderer3D::class, 'programRefreshDeferred');
            $steps = 0;

            $restore = $renderer->drawDespiteDeferral(static function () use (&$steps): void {
                $steps++;
            });

            self::assertFalse($deferred->getValue($renderer), 'frames must be drawn now');
            self::assertGreaterThan(5, $steps);
            self::assertNotEmpty($renderer->shaderCompileTimings());
            $restore();
            self::assertTrue($deferred->getValue($renderer));
        } finally {
            vio_destroy($ctx);
        }
    }

    public function testASettingCompiledIntoTheProgramsIsRebuiltInStepsWhileDeferred(): void
    {
        $ctx = $this->context();
        try {
            $renderer = new VioRenderer3D($ctx, 32, 32);
            $renderer->warmShaders();
            $settings = new GraphicsSettings();
            $renderer->deferProgramRefresh(true);
            $renderer->applySettings($settings->with(bindlessMaterials: !$settings->bindlessMaterials));
            $before = count($renderer->shaderCompileTimings());

            // A deferred frame leaves the whole rebuild alone: the window keeps answering.
            $renderer->beginFrame();
            $renderer->endFrame();
            self::assertCount($before, $renderer->shaderCompileTimings(), 'a deferred frame compiles nothing');

            $steps = iterator_to_array($renderer->warmMaterialPrograms(), false);
            self::assertGreaterThan(5, count(array_keys(array_map(static fn($s) => $s->program, $steps), 'base', true)), 'one step per base program');
            self::assertGreaterThan($before, count($renderer->shaderCompileTimings()));

            // Nothing left for the first normal frame.
            $renderer->deferProgramRefresh(false);
            $compiled = count($renderer->shaderCompileTimings());
            $renderer->beginFrame();
            $renderer->endFrame();
            self::assertCount($compiled, $renderer->shaderCompileTimings(), 'nothing left for the first frame');
        } finally {
            vio_destroy($ctx);
        }
    }

    public function testASettingCompiledIntoTheProgramsStillRebuildsInTheFrameWithoutTheOption(): void
    {
        $ctx = $this->context();
        try {
            $renderer = new VioRenderer3D($ctx, 32, 32);
            $renderer->warmShaders();
            $settings = new GraphicsSettings();
            $renderer->applySettings($settings->with(bindlessMaterials: !$settings->bindlessMaterials));
            $before = count($renderer->shaderCompileTimings());

            $renderer->beginFrame();
            $renderer->endFrame();

            self::assertGreaterThan($before, count($renderer->shaderCompileTimings()), 'the default behaviour is unchanged');
        } finally {
            vio_destroy($ctx);
        }
    }

    public function testWithoutTheOptionTheFirstFrameRebuilds(): void
    {
        $ctx = $this->context();
        try {
            $renderer = new VioRenderer3D($ctx, 32, 32);
            $renderer->warmShaders();
            MaterialRegistry::register('defer_test_leaf', new Material(alphaCutoff: 0.5));
            $before = count($renderer->shaderCompileTimings());

            $renderer->beginFrame();
            $renderer->endFrame();

            self::assertGreaterThan($before, count($renderer->shaderCompileTimings()), 'the default behaviour is unchanged');
        } finally {
            vio_destroy($ctx);
        }
    }
}
