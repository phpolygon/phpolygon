<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering\Shader;

use PHPolygon\Testing\Shader\HeadlessShaderHarness;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * The sky gradient's city glow (SetSky::$cityGlow*): off it is the previous image to the byte, on it adds light that
 * is strongest at the horizon, fades upwards and stops at the ground.
 */
#[RequiresPhpExtension('vio')]
#[Group('gpu')]
final class SkyCityGlowShaderTest extends TestCase
{
    private ?HeadlessShaderHarness $h = null;

    protected function setUp(): void
    {
        $this->h = HeadlessShaderHarness::open(16, 16);
        if ($this->h === null) {
            $this->markTestSkipped('No vio context available.');
        }
    }

    protected function tearDown(): void
    {
        $this->h?->close();
        $this->h = null;
    }

    /**
     * Renders the gradient with an identity inverse view-projection: the view ray of a pixel is normalize(ndc.x, ndc.y, 1),
     * so the middle row looks at the horizon and the top row about 40 degrees up, the bottom row 40 degrees down.
     *
     * @param array{0: float, 1: float, 2: float} $glow premultiplied glow colour
     * @return string RGBA bytes
     */
    private function render(array $glow, float $height = 0.25): string
    {
        $h = $this->h;
        $this->assertNotNull($h);
        $shader = $h->compileShaderFromFiles('vio/atmosphere.vert.glsl', 'vio/sky_gradient.frag.glsl');
        $pipeline = $h->createPipeline($shader);

        return $h->renderAndRead($pipeline, $h->fullscreenQuad(), function (HeadlessShaderHarness $h) use ($glow, $height): void {
            $h->setUniform('u_sky_inv_vp', [1.0, 0.0, 0.0, 0.0, 0.0, 1.0, 0.0, 0.0, 0.0, 0.0, 1.0, 0.0, 0.0, 0.0, 0.0, 1.0]);
            $h->setUniform('u_zenith_color', [0.10, 0.12, 0.20]);
            $h->setUniform('u_horizon_color', [0.10, 0.10, 0.14]);
            $h->setUniform('u_ground_color', [0.05, 0.05, 0.05]);
            $h->setUniform('u_sun_direction', [0.0, -1.0, 0.0]); // night
            $h->setUniform('u_sun_color', [1.0, 1.0, 1.0]);
            $h->setUniform('u_high_fog', 0.0);
            $h->setUniform('u_physical_sky', 0.0);
            $h->setUniform('u_linear_output', 0);
            $h->setUniform('u_city_glow', $glow);
            $h->setUniform('u_city_glow_height', $height);
        });
    }

    public function testNoGlowIsTheUnchangedGradient(): void
    {
        $h = $this->h;
        $this->assertNotNull($h);
        $off = $this->render([0.0, 0.0, 0.0]);
        // A glow of black adds nothing either: the branch is skipped and the image is identical.
        $this->assertSame($off, $this->render([0.0, 0.0, 0.0], 0.05));
        [$r, $g, $b] = $h->samplePixel($off, 8, 8);
        $this->assertEqualsWithDelta(0.10, $r, 0.02, 'the horizon colour of the authored gradient');
        $this->assertEqualsWithDelta(0.14, $b, 0.02);
    }

    public function testGlowIsStrongestAtTheHorizonFadesUpwardsAndStopsAtTheGround(): void
    {
        $h = $this->h;
        $this->assertNotNull($h);
        $off = $this->render([0.0, 0.0, 0.0]);
        $on = $this->render([0.50, 0.25, 0.10]);

        // Row 8 of 16 is (just below) the horizon; rows near the top are high in the sky; the last rows look at the ground.
        $horizon = $h->samplePixel($on, 8, 7)[0] - $h->samplePixel($off, 8, 7)[0];
        $high = $h->samplePixel($on, 8, 1)[0] - $h->samplePixel($off, 8, 1)[0];
        $ground = $h->samplePixel($on, 8, 14)[0] - $h->samplePixel($off, 8, 14)[0];

        $this->assertGreaterThan(0.2, $horizon, 'the glow lights the horizon (red +0.5 at full strength)');
        $this->assertLessThan($horizon * 0.5, $high, 'and fades with height');
        $this->assertEqualsWithDelta(0.0, $ground, 0.01, 'and does not light the ground');

        // The colour is the glow's: more red than blue.
        $px = $h->samplePixel($on, 8, 7);
        $px0 = $h->samplePixel($off, 8, 7);
        $this->assertGreaterThan($px[2] - $px0[2], $px[0] - $px0[0]);
    }

    public function testSmallerHeightHugsTheHorizon(): void
    {
        $h = $this->h;
        $this->assertNotNull($h);
        $off = $this->render([0.0, 0.0, 0.0]);
        $wide = $this->render([0.4, 0.4, 0.4], 0.6);
        $tight = $this->render([0.4, 0.4, 0.4], 0.05);

        $row = 3; // a few degrees above the horizon in this view
        $dWide = $h->samplePixel($wide, 8, $row)[0] - $h->samplePixel($off, 8, $row)[0];
        $dTight = $h->samplePixel($tight, 8, $row)[0] - $h->samplePixel($off, 8, $row)[0];
        $this->assertGreaterThan($dTight, $dWide);
    }
}
