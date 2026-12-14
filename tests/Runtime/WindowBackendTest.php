<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Runtime;

use PHPUnit\Framework\TestCase;
use PHPolygon\Engine;
use PHPolygon\EngineConfig;
use PHPolygon\Rendering\NullRenderer3D;

/** A windowed engine runs on php-vio only, and says so instead of failing on a missing class. */
final class WindowBackendTest extends TestCase
{
    public function testAWindowWithoutVioIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('php-vio');

        Engine::assertWindowBackend(headless: false, vioLoaded: false);
    }

    public function testHeadlessNeedsNoVioAndVioIsEnoughForAWindow(): void
    {
        $this->expectNotToPerformAssertions();

        Engine::assertWindowBackend(headless: true, vioLoaded: false);
        Engine::assertWindowBackend(headless: false, vioLoaded: true);
    }

    /**
     * The real constructor on a PHP without php-vio: `php -n` loads no ini, and so
     * no extension that is not built in.
     */
    public function testConstructingAWindowedEngineWithoutVioNamesTheExtension(): void
    {
        $code = 'require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';'
            . 'if (extension_loaded("vio")) { echo "VIO-BUILT-IN"; exit; }'
            . 'try { new ' . Engine::class . '(); echo "CONSTRUCTED"; }'
            . 'catch (\RuntimeException $e) { echo "REFUSED: ", $e->getMessage(); }';
        $process = proc_open(
            [PHP_BINARY, '-n', '-r', $code],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            sys_get_temp_dir(),
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        proc_close($process);

        if (str_contains($output, 'VIO-BUILT-IN')) {
            self::markTestSkipped('php-vio is built into this PHP');
        }
        self::assertStringContainsString('REFUSED: PHPolygon needs the php-vio extension', $output);
    }

    public function testOptionsOfTheRemovedRenderersStillConstructAnEngine(): void
    {
        $config = new EngineConfig(headless: true, is3D: true, useNative3D: true, renderBackend3D: 'vulkan');

        $engine = new Engine($config);

        self::assertInstanceOf(NullRenderer3D::class, $engine->renderer3D);
        $lines = Engine::ignoredRendererSettings($config);
        self::assertCount(2, $lines);
        self::assertStringContainsString('useNative3D', $lines[0]);
        self::assertStringContainsString("renderBackend3D 'vulkan'", $lines[1]);
    }

    public function testDefaultAndNullBackendsAreNotReported(): void
    {
        self::assertSame([], Engine::ignoredRendererSettings(new EngineConfig(is3D: true)));
        self::assertSame([], Engine::ignoredRendererSettings(new EngineConfig(is3D: true, renderBackend3D: 'null')));
        // A 2D game has no 3D backend to choose.
        self::assertSame([], Engine::ignoredRendererSettings(new EngineConfig(renderBackend3D: 'metal')));
    }

    public function testAHeadlessEngineHasNoFramebufferToCapture(): void
    {
        $engine = new Engine(new EngineConfig(headless: true));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('headless');

        $engine->captureFramebuffer();
    }
}
