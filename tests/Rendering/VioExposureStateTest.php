<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use PHPolygon\Rendering\BackendConventions;
use PHPolygon\Rendering\PostProcess\AutoExposure;
use PHPolygon\Rendering\PostProcess\VioImageChain;

/**
 * The exposure step samples the state of the last frame. In the first frame nothing has written it: without a
 * clear it is read while still in its render-target state and holds whatever the memory held.
 */
#[RequiresPhpExtension('vio')]
#[Group('native-gpu')]
#[Group('gpu')]
final class VioExposureStateTest extends TestCase
{
    public function testTheStateReadInTheFirstFrameIsCleared(): void
    {
        $ctx = VioTestContext::create(64, 64);
        if ($ctx === null) {
            $this->markTestSkipped('vio_create(headless) unavailable');
        }
        $chain = new VioImageChain($ctx, BackendConventions::forContext($ctx));
        $scene = vio_render_target($ctx, ['width' => 16, 'height' => 16, 'hdr' => true]);
        self::assertNotFalse($scene);
        $quad = vio_mesh($ctx, [
            'vertices' => [-1.0, -1.0, 0.0, 0.0, 1.0, -1.0, 1.0, 0.0, 1.0, 1.0, 1.0, 1.0, -1.0, 1.0, 0.0, 1.0],
            'layout' => [VIO_FLOAT2, VIO_FLOAT2],
            'indices' => [0, 1, 2, 0, 2, 3],
        ]);
        self::assertNotFalse($quad);

        vio_begin($ctx);
        vio_bind_render_target($ctx, $scene);
        vio_clear($ctx, 0.2, 0.2, 0.2, 1.0);
        vio_unbind_render_target($ctx);
        $state = $chain->exposure(vio_render_target_texture($scene), 16, 16, new AutoExposure(), 0.0, false, $quad);
        self::assertNotNull($state);
        $targets = (new \ReflectionProperty($chain, 'exposureState'))->getValue($chain);
        self::assertIsArray($targets);
        // The first step writes the second target; the first one is what it read.
        $previous = vio_read_render_target($targets[0]);
        vio_end($ctx);

        self::assertNotFalse($previous);
        self::assertSame([0, 255, 0, 255], array_values((array) unpack('C4', $previous)));
    }
}
