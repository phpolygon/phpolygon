<?php

declare(strict_types=1);

namespace PHPolygon\Rendering;

use PHPolygon\Engine;
use PHPolygon\Event\EventDispatcher;
use PHPolygon\Event\GraphicsSettingsChanged;
use PHPolygon\Event\TargetFpsChanged;
use PHPolygon\Rendering\Effect2D\EffectRenderer2DInterface;
use PHPolygon\Rendering\Effects\EffectRegistry;
use PHPolygon\Rendering\Quality\BenchmarkResult;
use PHPolygon\Rendering\Quality\GraphicsAutoTuner;
use PHPolygon\Rendering\Quality\HostLoadProbe;
use PHPolygon\Rendering\Quality\QualityMode;
use PHPolygon\Rendering\Quality\ShaderQuality;
use PHPolygon\Rendering\Quality\TourBenchmark;
use PHPolygon\Log\Log;
use PHPolygon\Runtime\ThermalProfile;
use PHPolygon\Runtime\VioMainWindow;
use PHPolygon\Scene\Scene;

/**
 * Manages the player's graphics settings: persistence, hardware fingerprinting,
 * and propagation to all renderer backends.
 *
 * Lifecycle:
 *   1. Engine constructs this with default settings + persistence path
 *   2. Engine calls applyToRenderer() once the 3D renderer has been created
 *   3. UI / game code uses update(callable) or set*() helpers - every change
 *      emits GraphicsSettingsChanged and is persisted to disk
 *
 * Backwards compatibility:
 *   Games that never call this manager simply use the default GraphicsSettings,
 *   which mirror the engine's pre-existing rendering behaviour. No graphics.json
 *   is written until update() is called or recalibrate() succeeds.
 */
class GraphicsSettingsManager
{
    private GraphicsSettings $settings;
    private string $path;
    private string $hardwareFingerprint;
    private bool $recommendRecalibration = false;
    /** A settings file was there when this run started. */
    private readonly bool $hasStoredSettings;
    private ?Engine $engine = null;
    private ?EventDispatcher $events = null;
    /**
     * Persisted marker that ThermalMonitor's initial hardware ceiling has
     * already been applied to this save file. Stored under the top-level
     * "thermalHint" key in graphics.json so it survives settings rewrites.
     *
     * Once set, applyInitialCeiling() is a no-op - the user is free to raise
     * targetFps in the options panel without the engine clobbering it on
     * the next boot.
     */
    private ?string $thermalHint = null;

    /** @var list<string> one-time settings migrations already spent on this file, persisted under "migrations" */
    private array $migrations = [];

    /** Most expensive shader tier this GPU may get, see {@see capShaderQuality()}. */
    private ShaderQuality $maxShaderQuality = ShaderQuality::Full;

    /** Calibration runs that were discarded for system load before the engine stops asking at start-up. */
    public const MAX_DISCARDED_CALIBRATIONS = 3;

    /** 'ok' | 'discarded' (measured under load, settings unchanged) | null (no calibration recorded). Persisted under "calibration". */
    private ?string $calibrationStatus = null;
    private int $discardedCalibrations = 0;

    public function __construct(
        string $path = 'saves/graphics.json',
        ?GraphicsSettings $defaults = null,
    ) {
        // A relative path is fixed against the working directory NOW (the config docblock always said so): a game that
        // changes its directory later must still find, and write, the same file.
        $this->path = self::absolute($path);
        $this->settings = $defaults ?? new GraphicsSettings();
        $this->hardwareFingerprint = self::computeHardwareFingerprint();
        $this->hasStoredSettings = file_exists($this->path);
        $this->load();
    }

    public function bindEngine(Engine $engine): void
    {
        $this->engine = $engine;
        $this->events = $engine->events;
    }

    public function settings(): GraphicsSettings
    {
        return $this->settings;
    }

    /** Whether a settings file existed when this run started; false on a first run, also after this run saved one. */
    public function hasStoredSettings(): bool
    {
        return $this->hasStoredSettings;
    }

    /**
     * First-run default for a GPU that cannot take the Full mesh program: on a run without a saved settings file,
     * with an adapter in $class, set and persist the shader tier. Saved settings are never touched. Call it from
     * onInit (the device is open there), before anything draws a lit mesh. Persisting it also means the engine's
     * first-launch calibration does not run for this player.
     *
     * @param array{name: string, type: string, vendorId: int}|null $adapter default: the adapter of the engine's window
     */
    public function applyFirstRunShaderQuality(ShaderQuality $tier, GpuClass $class, ?array $adapter = null): bool
    {
        if ($this->hasStoredSettings) {
            return false;
        }
        $adapter ??= $this->activeAdapter();
        if ($adapter === null || !$class->matches($adapter)) {
            return false;
        }
        $this->update(fn(GraphicsSettings $s): GraphicsSettings => $s->with(shaderQuality: $tier));
        if (Log::$hooks) {
            Log::settings("first run on {$adapter['name']}: shader quality {$tier->value}");
        }

        return true;
    }

    /**
     * One-time correction of a SAVED shader tier, for players whose file was written before their GPU had a safe
     * first-run default: on an adapter in $class, a stored $from becomes $to. $migration names the correction; once
     * spent it never runs again for this file, so a tier the player chooses afterwards stays. It is spent
     *  - on the first matching adapter, whatever tier is stored there,
     *  - on a run without a saved settings file (nothing to correct; the marker goes out with the next save, this
     *    call creates no file and leaves the first-launch calibration alone).
     * On another adapter or without a named one it stays open. Call it from onInit, after
     * {@see applyFirstRunShaderQuality()} and before anything draws a lit mesh.
     *
     * @param array{name: string, type: string, vendorId: int}|null $adapter default: the adapter of the engine's window
     * @return bool whether the tier was changed
     */
    public function migrateShaderQuality(string $migration, ShaderQuality $from, ShaderQuality $to, GpuClass $class, ?array $adapter = null): bool
    {
        if (in_array($migration, $this->migrations, true)) {
            return false;
        }
        if (!$this->hasStoredSettings) {
            $this->migrations[] = $migration;
            if (file_exists($this->path)) {
                $this->save();
            }

            return false;
        }
        $adapter ??= $this->activeAdapter();
        if ($adapter === null || !$class->matches($adapter)) {
            return false;
        }
        $this->migrations[] = $migration;
        if ($this->settings->shaderQuality !== $from || $from === $to) {
            $this->save();

            return false;
        }
        $this->update(fn(GraphicsSettings $s): GraphicsSettings => $s->with(shaderQuality: $to));
        if (Log::$hooks) {
            Log::settings("migration {$migration} on {$adapter['name']}: shader quality {$from->value} -> {$to->value}");
        }

        return true;
    }

    /**
     * Lock the shader tiers above $max on an adapter in $class, for a GPU that cannot take them at all. From this
     * call on every change through the manager (menu, presets, adaptive mode, calibration, benchmark) is lowered
     * to $max, and so are the settings in effect now; an existing settings file is rewritten, none is created.
     * The cap is not persisted: call it from onInit in every run, after {@see applyFirstRunShaderQuality()} and
     * before anything draws a lit mesh.
     *
     * @param array{name: string, type: string, vendorId: int}|null $adapter default: the adapter of the engine's window
     * @return bool whether the cap is in effect on this adapter
     */
    public function capShaderQuality(ShaderQuality $max, GpuClass $class, ?array $adapter = null): bool
    {
        $adapter ??= $this->activeAdapter();
        if ($adapter === null || !$class->matches($adapter)) {
            return false;
        }
        $this->maxShaderQuality = $max;
        $previous = $this->settings;
        $next = $this->capped($previous);
        if ($next !== $previous) {
            $this->settings = $next;
            $this->applyToRenderer();
            if (file_exists($this->path)) {
                $this->save();
            }
            $this->events?->dispatch(new GraphicsSettingsChanged(previous: $previous, current: $next));
            if (Log::$hooks) {
                Log::settings("shader quality capped at {$max->value} on {$adapter['name']}");
            }
        }

        return true;
    }

    /** The most expensive shader tier that can be selected here; Full without a cap. Settings screens offer no more. */
    public function maxShaderQuality(): ShaderQuality
    {
        return $this->maxShaderQuality;
    }

    private function capped(GraphicsSettings $settings): GraphicsSettings
    {
        $tier = $settings->shaderQuality->atMost($this->maxShaderQuality);

        return $tier === $settings->shaderQuality ? $settings : $settings->with(shaderQuality: $tier);
    }

    /** @return array{name: string, type: string, vendorId: int}|null the GPU of the engine's open window */
    private function activeAdapter(): ?array
    {
        $window = $this->engine?->window;
        if (!$window instanceof VioMainWindow || !function_exists('vio_gpu_info') || !function_exists('vio_backend_name')) {
            return null;
        }
        $info = vio_gpu_info();

        return $info !== false ? GpuAdapters::named($info['name'], vio_backend_name($window->getContext())) : null;
    }

    public function mode(): QualityMode
    {
        return $this->settings->mode;
    }

    public function setMode(QualityMode $mode): void
    {
        $this->update(fn(GraphicsSettings $s): GraphicsSettings => $s->with(mode: $mode));
    }

    public function targetFps(): float
    {
        return $this->settings->targetFps;
    }

    public function setTargetFps(float $fps): void
    {
        $this->update(fn(GraphicsSettings $s): GraphicsSettings => $s->with(targetFps: max(15.0, $fps)));
    }

    /**
     * Non-persisting targetFps change for runtime-driven adjustments such
     * as the ThermalMonitor's pressure reactions. Applies the value to the
     * active renderer and emits both GraphicsSettingsChanged and
     * TargetFpsChanged, but never touches graphics.json - we don't want a
     * temporary throttle reaction to become the player's permanent setting.
     *
     * No-op when the new value matches the current targetFps. Source/reason
     * are forwarded to the TargetFpsChanged event for telemetry.
     */
    public function setRuntimeTargetFps(float $fps, string $source, string $reason): void
    {
        $fps = max(15.0, $fps);
        $previous = $this->settings;
        if (abs($previous->targetFps - $fps) < 0.5) {
            return;
        }
        $next = $previous->with(targetFps: $fps);
        $this->settings = $next;
        $this->applyToRenderer();
        $this->events?->dispatch(new GraphicsSettingsChanged(previous: $previous, current: $next));
        if (Log::$hooks) {
            Log::settings(TourBenchmark::describe($previous, $next));
        }
        $this->events?->dispatch(new TargetFpsChanged(
            previous: $previous->targetFps,
            current: $next->targetFps,
            source: $source,
            reason: $reason,
        ));
    }

    /**
     * One-shot ceiling applied at first launch on known throttle-prone
     * hardware (e.g. 2018/2019 15" MBP i9). Lowers targetFps to $maxFps if
     * the current value exceeds it and persists a thermalHint marker so
     * subsequent boots leave the player's setting alone.
     *
     * No-op when:
     *   - $maxFps is null (hardware has no recommended ceiling)
     *   - thermalHint is already set in graphics.json
     *   - current targetFps is already at or below $maxFps
     */
    public function applyInitialCeiling(?float $maxFps, ThermalProfile $profile): void
    {
        if ($maxFps === null) {
            return;
        }
        if ($this->thermalHint !== null) {
            return;
        }
        $hint = $profile->value;
        if ($this->settings->targetFps <= $maxFps + 0.5) {
            // No change needed, but still record the hint so we don't keep
            // re-evaluating on every boot.
            $this->thermalHint = $hint;
            $this->save();
            return;
        }
        $this->update(fn(GraphicsSettings $s): GraphicsSettings => $s->with(targetFps: $maxFps));
        $this->thermalHint = $hint;
        $this->save();
    }

    public function thermalHint(): ?string
    {
        return $this->thermalHint;
    }

    /**
     * Apply an immutable update via a callable that receives the current
     * settings and must return a new GraphicsSettings instance. Persists,
     * applies to the active renderer, and emits the change event.
     *
     * @param callable(GraphicsSettings): GraphicsSettings $mutator
     */
    public function update(callable $mutator): void
    {
        $previous = $this->settings;
        $next = $this->capped($mutator($previous));
        if (self::settingsEqual($previous, $next)) {
            return;
        }
        $this->settings = $next;
        $this->applyToRenderer();
        $this->save();
        $this->events?->dispatch(new GraphicsSettingsChanged(previous: $previous, current: $next));
        if (Log::$hooks) {
            Log::settings(TourBenchmark::describe($previous, $next));
        }
    }

    /**
     * Apply the current settings to the engine's active 3D renderer.
     * Safe to call on a 2D-only engine - it is a no-op when renderer3D is null.
     */
    public function applyToRenderer(): void
    {
        $accessibility = $this->settings->accessibility;
        EffectRegistry::setReducedMotion($accessibility->reducedMotion, $accessibility->motionScale);
        EffectRegistry::setFlashLimit($accessibility->flashLimit);
        $r3d = $this->engine?->renderer3D;
        if ($r3d !== null) {
            $r3d->applySettings($this->settings);
        }
        // The engine applies settings once before it creates the 2D renderer, and hands them over then.
        if ($this->engine !== null && isset($this->engine->renderer2D) && $this->engine->renderer2D instanceof EffectRenderer2DInterface) {
            $this->engine->renderer2D->applyEffectSettings($this->settings);
        }
        $this->engine?->shaders->reset();
        $shaderId = $this->settings->shaderQuality->shaderId();
        if ($shaderId !== null) {
            $this->engine?->shaders->use($shaderId);
        }
    }

    /**
     * What the active 3D renderer can apply, for settings screens that disable
     * options that would change nothing here. Everything counts as available while
     * no renderer reports capabilities (headless, 2D-only, before the window).
     * Never blocks: an upscaler that takes seconds to query is reported as pending
     * until the answer is in ({@see Quality\GraphicsCapabilities::isUpscalerPending()}).
     * Call it from a settings screen, not at start-up: on a renderer with such a
     * provider the call is what starts the query.
     */
    public function capabilities(): Quality\GraphicsCapabilities
    {
        $r3d = $this->engine?->renderer3D;
        if ($r3d instanceof VioRenderer3D) {
            return $r3d->requestGraphicsCapabilities();
        }
        if ($r3d !== null && method_exists($r3d, 'graphicsCapabilities')) {
            $capabilities = $r3d->graphicsCapabilities();
            if ($capabilities instanceof Quality\GraphicsCapabilities) {
                return $capabilities;
            }
        }
        return Quality\GraphicsCapabilities::unknown();
    }

    /**
     * The picture may jump now: a loading screen, a pause. A stored upscaler that
     * got ready behind its stand-in takes over at the next frame. The engine reports
     * scene changes itself; call this for the cuts it cannot see.
     */
    public function upscalerCutPoint(): void
    {
        $r3d = $this->engine?->renderer3D;
        if ($r3d instanceof VioRenderer3D) {
            $r3d->upscalerCutPoint();
        }
    }

    public function isRecalibrationRecommended(): bool
    {
        return $this->recommendRecalibration;
    }

    public function clearRecalibrationRecommendation(): void
    {
        $this->recommendRecalibration = false;
    }

    public function hardwareFingerprint(): string
    {
        return $this->hardwareFingerprint;
    }

    /**
     * Run the auto-tuner against the engine's bound benchmark scene (or a
     * caller-supplied custom one). Persists the resulting settings.
     */
    public function recalibrate(?Scene $custom = null): BenchmarkResult
    {
        if ($this->engine === null) {
            throw new \RuntimeException('GraphicsSettingsManager::recalibrate requires bindEngine() first');
        }
        $config = $this->engine->getConfig();
        $tuner = new GraphicsAutoTuner(
            $this->engine,
            $this,
            $config->calibrationFloor,
            // A headless engine measures a synthetic estimate: no load check unless a probe was given on purpose.
            $config->calibrationMaxLoad > 0.0 ? ($config->calibrationLoadProbe ?? ($config->headless ? null : new HostLoadProbe())) : null,
            $config->calibrationMaxLoad,
        );
        $before = $this->settings;
        $result = $tuner->calibrate($this->settings->targetFps, $custom);

        // The tuner only previewed its tiers. Settle on the outcome and write the file ONCE, also when nothing
        // differs from the defaults (the first tier met the target): update() would skip that and no file appeared.
        if ($result->finalSettings !== $this->settings) {
            $this->previewSettings($result->finalSettings);
        }
        if ($result->discardedForLoad) {
            $this->calibrationStatus = 'discarded';
            $this->discardedCalibrations++;
        } else {
            $this->calibrationStatus = 'ok';
            $this->discardedCalibrations = 0;
        }
        $this->save();
        if (!self::settingsEqual($before, $this->settings)) {
            $this->events?->dispatch(new GraphicsSettingsChanged(previous: $before, current: $this->settings));
        }

        return $result;
    }

    /**
     * Apply $next to the settings and the renderer without writing graphics.json: for trial settings (the calibration's
     * tiers) and anything else that must not become the player's saved choice. Emits no event; the one that decides
     * the outcome persists with {@see save()}.
     */
    public function previewSettings(GraphicsSettings $next): void
    {
        $next = $this->capped($next);
        if (self::settingsEqual($this->settings, $next)) {
            return;
        }
        $this->settings = $next;
        $this->applyToRenderer();
    }

    /**
     * Whether the engine should run the first-launch calibration now: no graphics.json yet, or the last calibration was
     * discarded because the machine was busy (up to {@see MAX_DISCARDED_CALIBRATIONS} times, then the settings stand).
     */
    public function needsCalibration(): bool
    {
        // QualityMode::Off: "no automatic adjustments, no first-launch calibration".
        if ($this->settings->mode === QualityMode::Off) {
            return false;
        }
        if (!file_exists($this->path)) {
            return true;
        }

        return $this->calibrationStatus === 'discarded' && $this->discardedCalibrations < self::MAX_DISCARDED_CALIBRATIONS;
    }

    /** 'ok', 'discarded' or null (never calibrated through the engine, or an older save). */
    public function calibrationStatus(): ?string
    {
        return $this->calibrationStatus;
    }

    private static function absolute(string $path): string
    {
        if ($path === '' || preg_match('~^([A-Za-z]:)?[\\\\/]~', $path) === 1) {
            return $path;
        }
        $cwd = getcwd();

        return $cwd === false ? $path : $cwd . DIRECTORY_SEPARATOR . $path;
    }

    /**
     * Load persisted settings from disk if the file exists. If the saved
     * hardware fingerprint differs from the current one, the recalibration
     * recommendation flag is set so the UI can prompt the player.
     */
    private function load(): void
    {
        if (!file_exists($this->path)) {
            return;
        }
        $contents = @file_get_contents($this->path);
        if ($contents === false || $contents === '') {
            return;
        }
        $decoded = json_decode($contents, true);
        if (!is_array($decoded)) {
            return;
        }
        $settingsData = is_array($decoded['settings'] ?? null) ? $decoded['settings'] : $decoded;
        /** @var array<string, mixed> $settingsData */
        $this->settings = GraphicsSettings::fromJson($settingsData);

        $savedFingerprint = is_string($decoded['hardwareFingerprint'] ?? null) ? $decoded['hardwareFingerprint'] : '';
        if ($savedFingerprint !== '' && $savedFingerprint !== $this->hardwareFingerprint) {
            $this->recommendRecalibration = true;
        }

        $hint = $decoded['thermalHint'] ?? null;
        if (is_string($hint) && $hint !== '') {
            $this->thermalHint = $hint;
        }

        $migrations = $decoded['migrations'] ?? null;
        if (is_array($migrations)) {
            $this->migrations = array_values(array_filter($migrations, is_string(...)));
        }

        $calibration = $decoded['calibration'] ?? null;
        if (is_array($calibration)) {
            $status = $calibration['status'] ?? null;
            $this->calibrationStatus = $status === 'ok' || $status === 'discarded' ? $status : null;
            $discarded = $calibration['discarded'] ?? 0;
            $this->discardedCalibrations = is_int($discarded) ? max(0, $discarded) : 0;
        }
    }

    public function save(): void
    {
        $payload = [
            'version' => 1,
            'hardwareFingerprint' => $this->hardwareFingerprint,
            'settings' => $this->settings->toJson(),
        ];
        if ($this->thermalHint !== null) {
            $payload['thermalHint'] = $this->thermalHint;
        }
        if ($this->calibrationStatus !== null) {
            $payload['calibration'] = ['status' => $this->calibrationStatus, 'discarded' => $this->discardedCalibrations];
        }
        if ($this->migrations !== []) {
            $payload['migrations'] = $this->migrations;
        }
        $dir = dirname($this->path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        @file_put_contents($this->path, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    public function path(): string
    {
        return $this->path;
    }

    /**
     * Build a stable identifier for the host machine so that swapping GPU
     * drivers, OS or hardware can flag the saved settings as stale.
     *
     * Notes:
     *   - We do NOT call glGetString() here. Calling GL functions before a
     *     context is current is a segfault on some drivers, and
     *     GraphicsSettingsManager is constructed before any window has been
     *     initialised. The renderer can call updateHardwareFingerprintFromGl()
     *     later to incorporate the GPU vendor/renderer string.
     *   - We do NOT call vio_backend_name() either; same lifetime concern.
     *
     * Sources used unconditionally:
     *   - vio extension presence (function_exists, no calls)
     *   - PHP_INT_SIZE
     *   - php_uname() s / m
     */
    private static function computeHardwareFingerprint(): string
    {
        $parts = [];

        if (function_exists('vio_create')) {
            $parts[] = 'vio=loaded';
        }

        $parts[] = 'php_int_size=' . PHP_INT_SIZE;
        $parts[] = 'os=' . php_uname('s');
        $parts[] = 'arch=' . php_uname('m');

        return hash('sha256', implode('|', $parts));
    }

    /**
     * Refine the fingerprint with the GPU vendor/renderer strings that are
     * only available after a GL context has been made current. Callers
     * (typically the engine, after Renderer3D is built) can invoke this to
     * upgrade the fingerprint - it never weakens it.
     */
    public function updateHardwareFingerprintFromGl(string $vendor, string $renderer): void
    {
        if ($vendor === '' && $renderer === '') {
            return;
        }
        $base = $this->hardwareFingerprint;
        $this->hardwareFingerprint = hash('sha256', $base . '|gl=' . $vendor . '|' . $renderer);
    }

    private static function settingsEqual(GraphicsSettings $a, GraphicsSettings $b): bool
    {
        return $a->toJson() === $b->toJson();
    }
}
