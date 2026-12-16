<?php

declare(strict_types=1);

namespace PHPolygon\Rendering;

use PHPolygon\Engine;
use PHPolygon\EngineConfig;

/**
 * A child php process that compiles the material shader programs into the on-disk shader cache
 * ({@see EngineConfig::$shaderCachePath}) while the main process keeps rendering its boot screen: one blocking
 * `vio_shader()` call takes seconds on a cold D3D12/DXC cache (minutes on D3D11/FXC) and freezes whatever process
 * makes it. The main process then runs its own stepped warm ({@see Engine::warmMaterialPrograms()}), which only reads the cache.
 *
 * Two halves, one protocol:
 *
 *  - Parent (a game's boot): `isWarm($marker)` to skip a warm cache, `new ShaderCacheWarmer($script, $dir, $marker)`,
 *    `start()`, then `poll()` once per boot frame for `state` (running | done | failed) and `done`/`total`; `kill()` on
 *    timeout. The worker is killed on shutdown, so it never outlives a crashing parent.
 *  - Child (the game's tiny worker script, `$script`): `exit(ShaderCacheWarmer::runChild($argv, $configFactory, $materialBoot))`.
 *    `$configFactory(): EngineConfig` returns the game's own config for a hidden worker (same backend, shader model and
 *    cache directory as the game; `skipSplash`, `offscreen`, no first-launch calibration); `$materialBoot(Engine): void`
 *    registers the game's materials.
 *
 * Protocol: the child writes a JSON progress file atomically (temp file + rename) and, on success, the marker file; the
 * parent touches a heartbeat file, and the child exits when it goes stale (parent crashed or was killed). Exactly ONE
 * worker runs per cache directory: concurrent writers of one cache key are not guaranteed safe.
 *
 * The cache only helps when the main process compiles the same programs: it must register the same materials at the
 * same point, i.e. in {@see Engine::onRegisterMaterials()} (before the first `warmShaders()`), as the worker does.
 * {@see key()} folds everything that decides the programs into the marker name.
 */
final class ShaderCacheWarmer
{
    /** Seconds without a heartbeat after which the child gives up. */
    public const HEARTBEAT_STALE = 20.0;

    /** @var resource|null */
    private $process = null;
    private float $startedAt = 0.0;
    private float $lastBeat = 0.0;
    private bool $registered = false;

    /**
     * @param string $script absolute path of the worker script; it receives `--progress`, `--heartbeat`, `--marker`, `--stale`
     * @param string $dir directory for the progress, heartbeat and log files (created)
     * @param string $marker marker file the child writes on success ({@see markerFile()})
     * @param string $phpBinary php executable that runs the script
     * @param string|null $workingDirectory working directory of the child; null = the parent's (relative paths in the
     *                                      game's config then mean the same in both)
     * @param float $heartbeatStale seconds without a heartbeat after which the child exits
     */
    public function __construct(
        private readonly string $script,
        private readonly string $dir,
        private readonly string $marker,
        private readonly string $phpBinary = PHP_BINARY,
        private readonly ?string $workingDirectory = null,
        private readonly float $heartbeatStale = self::HEARTBEAT_STALE,
    ) {
        @mkdir($dir, 0777, true);
    }

    public function progressFile(): string
    {
        return $this->dir . DIRECTORY_SEPARATOR . 'warm-progress.json';
    }

    public function heartbeatFile(): string
    {
        return $this->dir . DIRECTORY_SEPARATOR . 'warm-heartbeat';
    }

    public function logFile(): string
    {
        return $this->dir . DIRECTORY_SEPARATOR . 'warm-worker.log';
    }

    /** Whether the marker of an earlier successful run for this key exists: the cache is warm, no worker needed. */
    public static function isWarm(string $marker): bool
    {
        return is_file($marker);
    }

    /** Marker path for a key: `<cacheDir>/<name>-<key>.ok` ($name tells the games' caches apart in a shared directory). */
    public static function markerFile(string $cacheDir, string $key, string $name = 'shader-warm'): string
    {
        return rtrim($cacheDir, '\\/') . DIRECTORY_SEPARATOR . "{$name}-{$key}.ok";
    }

    /**
     * Cache key: everything that decides the compiled programs. A change of backend, shader model, PHP or php-vio
     * version, engine shader sources, the engine renderer, the game's materials or the graphics settings gives another
     * key, so the worker runs again.
     *
     * The graphics settings count by CONTENT (the `settings` object of the file, not its modification time, not the
     * hardware fingerprint, thermal hint or calibration record): saving an unchanged profile must not throw the cache
     * away. Files and directories are listed by name, size and modification time.
     *
     * @param list<string> $gamePaths files or directories of the game whose content shapes the material set
     * @param string|null $graphicsSettingsFile the game's graphics.json (null / missing = none)
     */
    public static function key(string $backend, int $shaderModel, array $gamePaths, ?string $graphicsSettingsFile = null): string
    {
        $parts = [$backend, (string) $shaderModel, PHP_VERSION, (string) phpversion('vio')];
        $paths = $gamePaths;
        $paths[] = (string) (new \ReflectionClass(VioRenderer3D::class))->getFileName();
        $shaderDir = (new \ReflectionClassConstant(VioRenderer3D::class, 'SHADER_DIR'))->getValue();
        if (is_string($shaderDir)) {
            $paths[] = $shaderDir;
        }
        foreach ($paths as $p) {
            $files = [];
            if (is_dir($p)) {
                $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($p, \FilesystemIterator::SKIP_DOTS));
                foreach ($it as $f) {
                    if ($f instanceof \SplFileInfo && $f->isFile()) {
                        $files[] = $f->getPathname();
                    }
                }
                sort($files);
            } elseif (is_file($p)) {
                $files[] = $p;
            }
            foreach ($files as $f) {
                $parts[] = basename($f) . ':' . filesize($f) . ':' . filemtime($f);
            }
        }
        $parts[] = self::settingsDigest($graphicsSettingsFile);

        return substr(md5(implode('|', $parts)), 0, 16);
    }

    /** Content digest of the `settings` object of a graphics.json ('' without the file). */
    private static function settingsDigest(?string $file): string
    {
        if ($file === null || !is_file($file)) {
            return '';
        }
        $decoded = json_decode((string) file_get_contents($file), true);
        if (!is_array($decoded)) {
            return '';
        }
        $settings = is_array($decoded['settings'] ?? null) ? $decoded['settings'] : $decoded;
        unset($settings['hardwareFingerprint'], $settings['thermalHint'], $settings['calibration'], $settings['version']);

        return md5((string) json_encode($settings));
    }

    /**
     * Start the child. False when the process could not be created (the caller falls back to the in-process warm).
     *
     * @param list<string> $extraArgs further arguments for the script, after the protocol ones
     */
    public function start(array $extraArgs = []): bool
    {
        @unlink($this->progressFile());
        $this->beat(true);
        $cmd = [
            $this->phpBinary, $this->script,
            '--progress=' . $this->progressFile(),
            '--heartbeat=' . $this->heartbeatFile(),
            '--marker=' . $this->marker,
            '--stale=' . $this->heartbeatStale,
            ...$extraArgs,
        ];
        $log = fopen($this->logFile(), 'wb');
        if ($log === false) {
            return false;
        }
        $spec = [0 => ['pipe', 'r'], 1 => $log, 2 => $log];
        $proc = @proc_open($cmd, $spec, $pipes, $this->workingDirectory, null, ['bypass_shell' => true, 'create_process_group' => true]);
        if (!is_resource($proc)) {
            return false;
        }
        if (isset($pipes[0]) && is_resource($pipes[0])) {
            fclose($pipes[0]);
        }
        $this->process = $proc;
        $this->startedAt = microtime(true);
        if (!$this->registered) {
            $this->registered = true;
            register_shutdown_function(fn() => $this->kill());
        }

        return true;
    }

    /**
     * Touch the heartbeat (at most twice a second) and read the progress.
     *
     * @return array{state: string, done: int, total: int, program: string, elapsed: float} state: running | done | failed
     */
    public function poll(): array
    {
        $this->beat();
        $elapsed = microtime(true) - $this->startedAt;
        $p = $this->readProgress();
        $alive = $this->process !== null && proc_get_status($this->process)['running'];
        $state = 'running';
        if ($p['state'] === 'done') {
            $state = 'done';
        } elseif ($p['state'] === 'failed' || !$alive) {
            // Exited without 'done': a late read after the last write may still say done.
            $p = $this->readProgress();
            $state = $p['state'] === 'done' ? 'done' : 'failed';
        }
        if ($state !== 'running') {
            $this->kill();
        }

        return ['state' => $state, 'done' => $p['done'], 'total' => $p['total'], 'program' => $p['program'], 'elapsed' => $elapsed];
    }

    /** Terminate the child if it still runs; safe to call repeatedly and from a shutdown function. */
    public function kill(): void
    {
        if ($this->process === null) {
            return;
        }
        $proc = $this->process;
        $this->process = null;
        if (proc_get_status($proc)['running']) {
            @proc_terminate($proc);
        }
        @proc_close($proc);
    }

    /** @return array{state: string, done: int, total: int, program: string} */
    private function readProgress(): array
    {
        $j = null;
        for ($i = 0; $i < 3 && !is_array($j); $i++) {
            // A read can hit the instant of the writer's rename (Windows): once more, a moment later.
            $raw = @file_get_contents($this->progressFile());
            $j = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($j) && is_file($this->progressFile())) {
                usleep(2_000);
            } elseif (!is_array($j)) {
                break;
            }
        }
        if (!is_array($j)) {
            return ['state' => 'running', 'done' => 0, 'total' => 0, 'program' => ''];
        }

        return [
            'state' => is_string($j['state'] ?? null) ? $j['state'] : 'running',
            'done' => is_numeric($j['done'] ?? null) ? (int) $j['done'] : 0,
            'total' => is_numeric($j['total'] ?? null) ? (int) $j['total'] : 0,
            'program' => is_string($j['program'] ?? null) ? $j['program'] : '',
        ];
    }

    private function beat(bool $force = false): void
    {
        $now = microtime(true);
        if ($force || $now - $this->lastBeat >= 0.5) {
            $this->lastBeat = $now;
            @file_put_contents($this->heartbeatFile(), (string) $now);
        }
    }

    // --- child side ---------------------------------------------------------------------------------------------------

    /**
     * The worker script's whole job: `exit(ShaderCacheWarmer::runChild($argv, $configFactory, $materialBoot));`.
     * Opens the hidden offscreen engine, registers the materials in {@see Engine::onRegisterMaterials()} (so the
     * cache holds the programs of the same omission set the game compiles), builds every program with progress, writes
     * the marker and the final progress state. Exits early, without a marker, when the parent's heartbeat goes stale.
     *
     * @param list<string> $argv the script's `$argv`
     * @param callable(): EngineConfig $configFactory the game's config for a worker (`skipSplash`, `offscreen`, no first-launch calibration)
     * @param callable(Engine): void $materialBoot registers the game's materials (MaterialRegistry, ShaderProfiles, snippets)
     * @return int process exit code: 0 done (or the parent went away), 1 failed, 2 bad arguments or config
     */
    public static function runChild(array $argv, callable $configFactory, callable $materialBoot): int
    {
        $opt = self::parseArgs($argv);
        if ($opt['progress'] === '') {
            fwrite(STDERR, "shader cache warmer: --progress is required\n");
            return 2;
        }
        $write = self::progressWriter($opt['progress']);
        $write(['state' => 'running', 'done' => 0, 'total' => 0, 'program' => '']);

        $config = $configFactory();
        if (!$config->skipSplash || !$config->offscreen || $config->firstLaunchCalibration) {
            fwrite(STDERR, "shader cache warmer: the worker config must set skipSplash, offscreen and no firstLaunchCalibration\n");
            $write(['state' => 'failed', 'done' => 0, 'total' => 0, 'program' => 'bad worker config']);
            return 2;
        }

        $exit = 0;
        $engine = new Engine($config);
        $engine->onRegisterMaterials($materialBoot);
        $finished = false;
        $engine->onUpdate(function (Engine $engine) use ($write, $opt, &$finished, &$exit): void {
            // stop() takes effect after the tick: a second tick must not overwrite the result.
            if ($finished) {
                return;
            }
            $finished = true;
            try {
                $total = 0;
                $done = 0;
                // The materials are registered already, so warmShaders() builds the final mesh programs once;
                // the stepped plan afterwards finds (almost) nothing left.
                $renderer = $engine->renderer3D;
                if ($renderer instanceof VioRenderer3D) {
                    $renderer->warmShaders(static function (int $d, int $t, string $program) use ($write, &$done, &$total): void {
                        $done = $d;
                        $total = $t;
                        $write(['state' => 'running', 'done' => $d, 'total' => $t, 'program' => $program]);
                    });
                }
                foreach ($engine->warmMaterialPrograms() as $step) {
                    $done = $step->done;
                    $total = $step->total;
                    $write(['state' => 'running', 'done' => $done, 'total' => $total, 'program' => $step->program]);
                    if (self::parentGone($opt['heartbeat'], $opt['stale'])) {
                        $engine->stop();

                        return;
                    }
                }
                if ($opt['marker'] !== '') {
                    @mkdir(dirname($opt['marker']), 0777, true);
                    file_put_contents($opt['marker'], date('c'));
                }
                $write(['state' => 'done', 'done' => $done, 'total' => $total, 'program' => '']);
            } catch (\Throwable $e) {
                fwrite(STDERR, 'shader cache warmer: ' . $e->getMessage() . "\n");
                $write(['state' => 'failed', 'done' => 0, 'total' => 0, 'program' => $e->getMessage()]);
                $exit = 1;
            }
            $engine->stop();
        });
        $engine->run();

        return $exit;
    }

    /** @return \Closure(array<mixed>): void */
    private static function progressWriter(string $file): \Closure
    {
        return static function (array $state) use ($file): void {
            self::writeProgress($file, $state);
        };
    }

    /**
     * Write a progress state atomically: a temp file renamed over the target. On Windows the rename fails while the
     * parent has the target open for reading (and a lost final "done" would read as a failed worker), so it is retried
     * for a short while; the last resort is a direct write.
     *
     * @param array<mixed> $state state, done, total, program
     */
    public static function writeProgress(string $file, array $state): void
    {
        $tmp = $file . '.tmp';
        file_put_contents($tmp, json_encode($state + ['ts' => microtime(true)]));
        for ($i = 0; $i < 40; $i++) {
            if (@rename($tmp, $file)) {
                return;
            }
            usleep(5_000);
        }
        file_put_contents($file, json_encode($state + ['ts' => microtime(true)]));
        @unlink($tmp);
    }

    /**
     * Whether the parent has gone: the heartbeat file is missing or older than $stale seconds. No heartbeat file
     * given = never gone.
     */
    public static function parentGone(string $heartbeatFile, float $stale = self::HEARTBEAT_STALE): bool
    {
        if ($heartbeatFile === '') {
            return false;
        }
        clearstatcache(true, $heartbeatFile);
        // The parent writes its microtime into the file (finer than the file system's modification time).
        $raw = @file_get_contents($heartbeatFile);
        if (is_string($raw) && is_numeric(trim($raw))) {
            return microtime(true) - (float) trim($raw) > $stale;
        }
        // Empty while the parent rewrites it: the modification time counts, which is cut to whole seconds, so the write
        // may be up to a second younger than it says.
        $t = @filemtime($heartbeatFile);

        return $t === false || microtime(true) - ($t + 1.0) > $stale;
    }

    /**
     * The protocol arguments of the worker script.
     *
     * @param list<string> $argv
     * @return array{progress: string, heartbeat: string, marker: string, stale: float}
     */
    public static function parseArgs(array $argv): array
    {
        $opt = ['progress' => '', 'heartbeat' => '', 'marker' => '', 'stale' => self::HEARTBEAT_STALE];
        foreach (array_slice($argv, 1) as $a) {
            if (preg_match('/^--(progress|heartbeat|marker)=(.+)$/', $a, $m) === 1) {
                $opt[$m[1]] = $m[2];
            } elseif (preg_match('/^--stale=([0-9.]+)$/', $a, $m) === 1) {
                $opt['stale'] = (float) $m[1];
            }
        }

        return $opt;
    }
}
