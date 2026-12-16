<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPolygon\EngineConfig;
use PHPolygon\Rendering\ShaderCacheWarmer;
use PHPUnit\Framework\TestCase;

/**
 * The shader cache warmer's protocol, with a stand-in child (no engine, no GPU) and the real child entry point on a
 * headless engine. Every child is killed in tearDown and every wait has a hard cap.
 */
final class ShaderCacheWarmerTest extends TestCase
{
    private string $dir;
    private string $child;
    /** @var list<ShaderCacheWarmer> */
    private array $warmers = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'phpolygon_warm_' . uniqid();
        mkdir($this->dir, 0777, true);
        $this->child = __DIR__ . DIRECTORY_SEPARATOR . 'fixtures' . DIRECTORY_SEPARATOR . 'shader_cache_warm_child.php';
    }

    protected function tearDown(): void
    {
        foreach ($this->warmers as $w) {
            $w->kill();
        }
        // The children may still hold a handle for a moment on Windows.
        usleep(150_000);
        $this->removeTree($this->dir);
    }

    private function removeTree(string $path): void
    {
        foreach (glob($path . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
            is_dir($f) ? $this->removeTree($f) : @unlink($f);
        }
        @rmdir($path);
    }

    private function warmer(float $stale = ShaderCacheWarmer::HEARTBEAT_STALE): ShaderCacheWarmer
    {
        $w = new ShaderCacheWarmer($this->child, $this->dir . DIRECTORY_SEPARATOR . 'worker', $this->marker(), PHP_BINARY, null, $stale);
        $this->warmers[] = $w;

        return $w;
    }

    private function marker(): string
    {
        return ShaderCacheWarmer::markerFile($this->dir, 'k1', 'test-warm');
    }

    /** @return array{state: string, done: int, total: int, program: string, elapsed: float} */
    private function waitForEnd(ShaderCacheWarmer $w, float $cap = 20.0): array
    {
        $deadline = microtime(true) + $cap;
        do {
            $s = $w->poll();
            if ($s['state'] !== 'running') {
                return $s;
            }
            usleep(50_000);
        } while (microtime(true) < $deadline);
        $this->fail('the worker did not finish within ' . $cap . ' s');
    }

    public function testMarkerFileNamesTheKeyAndTheGame(): void
    {
        $this->assertSame($this->dir . DIRECTORY_SEPARATOR . 'x-warm-abc.ok', ShaderCacheWarmer::markerFile($this->dir . DIRECTORY_SEPARATOR, 'abc', 'x-warm'));
    }

    public function testWorkerThatFinishesReportsProgressWritesTheMarker(): void
    {
        $this->assertFalse(ShaderCacheWarmer::isWarm($this->marker()));
        $w = $this->warmer();
        $this->assertTrue($w->start(['--mode=ok']));

        $s = $this->waitForEnd($w);

        $this->assertSame('done', $s['state']);
        $this->assertSame(3, $s['done']);
        $this->assertSame(3, $s['total']);
        $this->assertTrue(ShaderCacheWarmer::isWarm($this->marker()));
    }

    public function testWorkerThatReportsFailureIsFailed(): void
    {
        $w = $this->warmer();
        $this->assertTrue($w->start(['--mode=fail']));

        $s = $this->waitForEnd($w);

        $this->assertSame('failed', $s['state']);
        $this->assertSame('boom', $s['program']);
        $this->assertFalse(ShaderCacheWarmer::isWarm($this->marker()));
    }

    public function testWorkerThatDiesWithoutAStateIsFailed(): void
    {
        $w = $this->warmer();
        $this->assertTrue($w->start(['--mode=die']));

        $this->assertSame('failed', $this->waitForEnd($w)['state']);
    }

    public function testWorkerExitsWhenTheHeartbeatGoesStale(): void
    {
        $w = $this->warmer(stale: 1.0);
        $this->assertTrue($w->start(['--mode=hang']));
        $gone = $this->dir . DIRECTORY_SEPARATOR . 'worker' . DIRECTORY_SEPARATOR . 'warm-progress.json.gone';

        // The parent does not poll (no heartbeat): the child must notice within a few seconds.
        $deadline = microtime(true) + 15.0;
        while (!is_file($gone) && microtime(true) < $deadline) {
            usleep(100_000);
        }

        $this->assertFileExists($gone, 'the child left on its own after the heartbeat went stale');
    }

    public function testAHeartbeatCaughtBeingRewrittenIsNotStale(): void
    {
        $beat = $this->dir . DIRECTORY_SEPARATOR . 'warm-heartbeat';
        // Truncated, not yet written: only the whole-second modification time is left to go by.
        file_put_contents($beat, '');
        touch($beat, time() - 1);
        $this->assertFalse(ShaderCacheWarmer::parentGone($beat, 1.0), 'written less than a second ago, for all it says');
        touch($beat, time() - 5);
        $this->assertTrue(ShaderCacheWarmer::parentGone($beat, 1.0));
        file_put_contents($beat, (string) (microtime(true) - 2.0));
        $this->assertTrue(ShaderCacheWarmer::parentGone($beat, 1.0));
        unlink($beat);
        $this->assertTrue(ShaderCacheWarmer::parentGone($beat, 1.0));
    }

    public function testWorkerKeepsRunningWhileTheParentPollsAndKillStopsIt(): void
    {
        $w = $this->warmer(stale: 1.0);
        $this->assertTrue($w->start(['--mode=hang']));
        $gone = $this->dir . DIRECTORY_SEPARATOR . 'worker' . DIRECTORY_SEPARATOR . 'warm-progress.json.gone';

        $end = microtime(true) + 2.5; // more than twice the stale time, with a beat every 0.5 s
        $last = ['state' => 'running'];
        while (microtime(true) < $end) {
            $last = $w->poll();
            usleep(100_000);
        }
        $this->assertSame('running', $last['state']);
        $this->assertSame(1, $last['done']);
        $this->assertFileDoesNotExist($gone, 'polling keeps the child alive');

        $w->kill();
        $w->kill(); // idempotent
        $this->assertSame('failed', $w->poll()['state'], 'a killed worker without a result is failed');
    }

    public function testStartFailsCleanlyWhenTheLogCannotBeOpened(): void
    {
        $blocker = $this->dir . DIRECTORY_SEPARATOR . 'file-not-dir';
        file_put_contents($blocker, 'x');
        $w = new ShaderCacheWarmer($this->child, $blocker . DIRECTORY_SEPARATOR . 'worker', $this->marker());
        $this->warmers[] = $w;

        $this->assertFalse(@$w->start(['--mode=ok']));
    }

    public function testKeyIgnoresSettingsFileTimeAndFingerprintButNotContent(): void
    {
        $game = $this->dir . DIRECTORY_SEPARATOR . 'materials';
        mkdir($game);
        file_put_contents($game . DIRECTORY_SEPARATOR . 'a.php', '<?php // a');
        $settings = $this->dir . DIRECTORY_SEPARATOR . 'graphics.json';
        file_put_contents($settings, json_encode(['version' => 1, 'hardwareFingerprint' => 'aaa', 'settings' => ['renderScale' => 1.0, 'shadowQuality' => 'high']]));

        $base = ShaderCacheWarmer::key('d3d12', 6, [$game], $settings);
        $this->assertSame($base, ShaderCacheWarmer::key('d3d12', 6, [$game], $settings), 'stable');

        // Saved again, same profile, other fingerprint and a touched time stamp: same key.
        file_put_contents($settings, json_encode(['version' => 1, 'hardwareFingerprint' => 'bbb', 'calibration' => ['status' => 'ok'], 'settings' => ['renderScale' => 1.0, 'shadowQuality' => 'high']]));
        touch($settings, time() + 100);
        $this->assertSame($base, ShaderCacheWarmer::key('d3d12', 6, [$game], $settings));

        // Another profile: another key.
        file_put_contents($settings, json_encode(['settings' => ['renderScale' => 0.8, 'shadowQuality' => 'high']]));
        $this->assertNotSame($base, ShaderCacheWarmer::key('d3d12', 6, [$game], $settings));
    }

    public function testKeyChangesWithBackendShaderModelAndGameFiles(): void
    {
        $game = $this->dir . DIRECTORY_SEPARATOR . 'materials';
        mkdir($game);
        file_put_contents($game . DIRECTORY_SEPARATOR . 'a.php', '<?php // a');
        $base = ShaderCacheWarmer::key('d3d12', 6, [$game]);

        $this->assertNotSame($base, ShaderCacheWarmer::key('d3d11', 6, [$game]));
        $this->assertNotSame($base, ShaderCacheWarmer::key('d3d12', 0, [$game]));
        file_put_contents($game . DIRECTORY_SEPARATOR . 'a.php', '<?php // a, longer now');
        $this->assertNotSame($base, ShaderCacheWarmer::key('d3d12', 6, [$game]));
    }

    public function testParseArgs(): void
    {
        $opt = ShaderCacheWarmer::parseArgs(['worker.php', '--progress=p.json', '--heartbeat=hb', '--marker=m.ok', '--stale=2.5', '--other']);
        $this->assertSame(['progress' => 'p.json', 'heartbeat' => 'hb', 'marker' => 'm.ok', 'stale' => 2.5], $opt);
        $this->assertSame('', ShaderCacheWarmer::parseArgs(['worker.php'])['progress']);
    }

    public function testParentGoneForMissingOrStaleHeartbeat(): void
    {
        $hb = $this->dir . DIRECTORY_SEPARATOR . 'hb';
        $this->assertFalse(ShaderCacheWarmer::parentGone('', 1.0), 'no heartbeat file configured: never gone');
        $this->assertTrue(ShaderCacheWarmer::parentGone($hb, 1.0), 'missing file');
        file_put_contents($hb, (string) microtime(true));
        $this->assertFalse(ShaderCacheWarmer::parentGone($hb, 1.0));
        file_put_contents($hb, (string) (microtime(true) - 5.0));
        $this->assertTrue(ShaderCacheWarmer::parentGone($hb, 1.0));
    }

    // --- the real child entry point, on a headless engine (no GPU) ---

    private function workerConfig(): EngineConfig
    {
        return new EngineConfig(headless: true, skipSplash: true, offscreen: true, firstLaunchCalibration: false);
    }

    public function testRunChildRegistersMaterialsReportsDoneAndWritesTheMarker(): void
    {
        $progress = $this->dir . DIRECTORY_SEPARATOR . 'p.json';
        $marker = $this->dir . DIRECTORY_SEPARATOR . 'm.ok';
        $booted = 0;

        $code = ShaderCacheWarmer::runChild(
            ['worker.php', '--progress=' . $progress, '--marker=' . $marker],
            fn(): EngineConfig => $this->workerConfig(),
            function () use (&$booted): void {
                $booted++;
            },
        );

        $this->assertSame(0, $code);
        $this->assertSame(1, $booted, 'the material boot ran once');
        $state = json_decode((string) file_get_contents($progress), true);
        $this->assertIsArray($state);
        $this->assertSame('done', $state['state']);
        $this->assertFileExists($marker);
    }

    public function testRunChildRefusesAConfigThatWouldShowAWindowOrCalibrate(): void
    {
        $progress = $this->dir . DIRECTORY_SEPARATOR . 'p.json';

        $code = @ShaderCacheWarmer::runChild(
            ['worker.php', '--progress=' . $progress],
            static fn(): EngineConfig => new EngineConfig(headless: true, firstLaunchCalibration: true),
            static function (): void {},
        );

        $this->assertSame(2, $code);
        $state = json_decode((string) file_get_contents($progress), true);
        $this->assertIsArray($state);
        $this->assertSame('failed', $state['state']);
    }

    public function testRunChildWithoutProgressArgumentIsAUsageError(): void
    {
        $this->assertSame(2, @ShaderCacheWarmer::runChild(['worker.php'], fn(): EngineConfig => $this->workerConfig(), static function (): void {}));
    }
}
