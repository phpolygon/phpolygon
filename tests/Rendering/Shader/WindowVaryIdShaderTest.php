<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering\Shader;

use PHPolygon\Testing\Shader\HeadlessShaderHarness;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * Material::$windowVaryId on the real mesh shader: the window cells of a flat quad are seeded by the draw's own id
 * (u_draw_params, i.e. DrawMesh::$params), so the same id gives the same cells, different ids give different cells, and
 * a material without the id keeps its world-position seed.
 */
#[RequiresPhpExtension('vio')]
#[Group('gpu')]
final class WindowVaryIdShaderTest extends TestCase
{
    private ?HeadlessShaderHarness $h = null;

    protected function setUp(): void
    {
        $this->h = HeadlessShaderHarness::open(32, 32);
        if ($this->h === null) {
            $this->markTestSkipped('No vio context available.');
        }
    }

    protected function tearDown(): void
    {
        $this->h?->close();
        $this->h = null;
    }

    private function pipeline(bool $instanceParams): \VioPipeline
    {
        $h = $this->h;
        $this->assertNotNull($h);
        $base = __DIR__ . '/../../../resources/shaders/source/vio/';
        $vert = (string) file_get_contents($base . 'mesh3d.vert.glsl');
        $frag = (string) file_get_contents($base . 'mesh3d.frag.glsl');
        if ($instanceParams) {
            $define = "#define PHPOLYGON_INSTANCE_PARAMS 1\n";
            $vert = (string) preg_replace('/^(\s*#version[^\n]*\n)/', '$1' . $define, $vert, 1);
            $frag = (string) preg_replace('/^(\s*#version[^\n]*\n)/', '$1' . $define, $frag, 1);
        }

        return $h->createPipeline($h->compileShaderFromSource('window_vary_id_' . (int) $instanceParams, $vert, $frag));
    }

    /**
     * A 2 x 2 cell flat card (UV 0..1, grid 0.5) lit by its emission, with the given vary mode and id.
     *
     * @param \VioPipeline $pipeline
     */
    private function render(mixed $pipeline, float $vary, float $id): string
    {
        $h = $this->h;
        $this->assertNotNull($h);

        return $h->renderAndRead($pipeline, $h->fullscreenQuad(), function (HeadlessShaderHarness $h) use ($vary, $id): void {
            MeshShaderHeadlessTest::setNeutralMeshUniforms($h, 32, 32);
            $h->setUniform('u_albedo', [0.0, 0.0, 0.0]);
            $h->setUniform('u_ambient_intensity', 0.0);
            $h->setUniform('u_dir_lights[0].intensity', 0.0);
            $h->setUniform('u_emission', [2.0, 2.0, 2.0]);
            $h->setUniform('u_emissive_look', [0.5, 0.0, 1.0]); // half the cells lit, grid in UV
            $h->setUniform('u_window_grid', [0.5, 0.5, 0.0, 0.0]);
            $h->setUniform('u_window_room', 0.0);
            $h->setUniform('u_window_vary', $vary);
            $h->setUniform('u_draw_params', [0.0, 0.0, $id]);
        });
    }

    public function testSameIdSameCellsDifferentIdsDifferentCells(): void
    {
        $pipeline = $this->pipeline(true);

        $a1 = $this->render($pipeline, 4.0, 7.0);
        $a2 = $this->render($pipeline, 4.0, 7.0);
        $this->assertSame($a1, $a2, 'the same id draws the same cells');

        $images = [];
        foreach ([1.0, 2.0, 3.0, 4.0, 5.0, 6.0, 7.0, 8.0] as $id) {
            $images[md5($this->render($pipeline, 4.0, $id))] = true;
        }
        $this->assertGreaterThan(1, count($images), 'different ids give different cells (8 ids, a 2 x 2 card)');
    }

    public function testComponentChoiceReadsTheMatchingChannel(): void
    {
        $pipeline = $this->pipeline(true);
        $h = $this->h;
        $this->assertNotNull($h);
        $render = function (float $vary, array $params) use ($pipeline, $h): string {
            return $h->renderAndRead($pipeline, $h->fullscreenQuad(), function (HeadlessShaderHarness $h) use ($vary, $params): void {
                MeshShaderHeadlessTest::setNeutralMeshUniforms($h, 32, 32);
                $h->setUniform('u_albedo', [0.0, 0.0, 0.0]);
                $h->setUniform('u_ambient_intensity', 0.0);
                $h->setUniform('u_dir_lights[0].intensity', 0.0);
                $h->setUniform('u_emission', [2.0, 2.0, 2.0]);
                $h->setUniform('u_emissive_look', [0.5, 0.0, 1.0]);
                $h->setUniform('u_window_grid', [0.5, 0.5, 0.0, 0.0]);
                $h->setUniform('u_window_room', 0.0);
                $h->setUniform('u_window_vary', $vary);
                $h->setUniform('u_draw_params', $params);
            });
        };

        // Mode 2 reads x, mode 4 reads z: the same id in the matching channel gives the same picture.
        $this->assertSame($render(2.0, [5.0, 0.0, 0.0]), $render(4.0, [0.0, 0.0, 5.0]));
        $this->assertSame($render(3.0, [0.0, 5.0, 0.0]), $render(4.0, [0.0, 0.0, 5.0]));
    }

    public function testWithoutInstanceParamsTheIdModeFallsBackToTheWorldSeed(): void
    {
        $pipeline = $this->pipeline(false);

        // No v_instance_params compiled in: id mode (2 .. 4) behaves like the world-position mode (1).
        $this->assertSame($this->render($pipeline, 1.0, 3.0), $this->render($pipeline, 4.0, 3.0));
    }
}
