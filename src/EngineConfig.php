<?php

declare(strict_types=1);

namespace PHPolygon;

use PHPolygon\Runtime\InputInterface;
use PHPolygon\Thread\ThreadingMode;

class EngineConfig
{
    public function __construct(
        public readonly string $title = 'PHPolygon',
        public readonly int $width = 1280,
        public readonly int $height = 720,
        public readonly bool $vsync = true,
        public readonly bool $resizable = true,
        // Initial window display mode, applied during run() BEFORE the studio
        // splash draws so the first visible frame is already in the player's
        // saved mode. One of 'windowed' | 'borderless' | 'fullscreen'; anything
        // else is treated as 'windowed'.
        public readonly string $displayMode = 'windowed',
        public readonly float $targetTickRate = 60.0,
        // When true the simulation runs ONE update per rendered frame with the
        // real (clamped) frame time, instead of the fixed-timestep accumulator —
        // the sim rate then tracks the render rate exactly, so motion never steps
        // when the render runs faster than a fixed tick (the engine renders
        // transforms without interpolation). Trade-off: variable dt, so physics
        // is less deterministic; a max-dt clamp guards against frame-spike tunneling.
        public readonly bool $variableTimestep = false,
        public readonly string $assetsPath = '',
        public readonly string $defaultLocale = 'en',
        public readonly string $fallbackLocale = 'en',
        public readonly string $savePath = 'saves',
        public readonly int $maxSaveSlots = 10,
        public readonly bool $headless = false,
        /**
         * Draw into an invisible surface: the window is created and never
         * shown. For screenshot and shader tests, which have no business
         * taking the focus off whatever the person is doing meanwhile.
         */
        public readonly bool $offscreen = false,
        public readonly bool $is3D = false,
        /**
         * 'null' gives a headless engine the null renderer (as headless does anyway).
         * No other value selects anything: php-vio picks the graphics API, see
         * $vioBackend. Values other than 'opengl' and 'null' are accepted and logged
         * as ignored. One side effect remains: 'metal' and 'vulkan' make a windowed 3D
         * engine pump the window events once before it builds the renderer.
         */
        public readonly string $renderBackend3D = 'opengl',
        public readonly ?ThreadingMode $threadingMode = null,
        public readonly ?InputInterface $input = null,
        public readonly string $meshCachePath = '',
        /**
         * Directory for php-vio's on-disk shader / pipeline cache (php-vio >= 2.13:
         * DXBC per HLSL stage on D3D11/D3D12, OpenGL program binaries, the Vulkan
         * pipeline cache). The first start compiles and stores, every later start
         * loads — the multi-second shader warm-up behind the splash shrinks to the
         * file reads. '' disables the cache. Created on demand.
         */
        public readonly string $shaderCachePath = 'saves/shader-cache',
        /**
         * D3D12 shader model (php-vio >= 2.16 'shader_model'): 6 compiles the
         * shaders with DXC to DXIL (needs dxcompiler.dll + dxil.dll next to the
         * executable or in $vioDxcDir), the prerequisite for wave intrinsics,
         * 16-bit types and mesh shaders; 0 keeps the backend default (FXC 5.1).
         * php-vio falls back to FXC when DXC is unavailable, so 6 is safe to ask for.
         * Default 6: FXC numbers sampler registers 0..15 only, DXC lets a shader use
         * the device's texture units (php-vio SAMPLER-LIMITS-PLAN).
         */
        public readonly int $vioShaderModel = 6,
        public readonly string $vioDxcDir = '',
        public readonly bool $skipSplash = false,
        public readonly float $splashDuration = 2.5,
        public readonly string $vioBackend = 'auto',
        /**
         * Ignored, kept so existing configs still construct: there are no native
         * renderers next to php-vio any more. True only writes a log line.
         */
        public readonly bool $useNative3D = false,
        /**
         * Enables developer-only features such as the F3 performance overlay
         * and PerfProfiler hook points. Must be false for shipping builds.
         * Independent from the SPX/Excimer extensions, which are activated
         * via env vars and do not require this flag.
         */
        public readonly bool $devMode = false,
        /**
         * When true and no graphics.json is found at $graphicsSettingsPath
         * the engine runs the GraphicsAutoTuner against $benchmarkScene before
         * the first user frame and writes the chosen settings to disk.
         */
        public readonly bool $firstLaunchCalibration = true,
        /**
         * Filesystem path used by GraphicsSettingsManager to persist player
         * graphics preferences. Relative paths are resolved against the CWD
         * at engine startup; absolute paths are honoured verbatim.
         */
        public readonly string $graphicsSettingsPath = 'saves/graphics.json',
        /**
         * Fully-qualified class name of the Scene used by the auto-tuner for
         * first-launch calibration and the recalibrate-now button. When null
         * the engine falls back to its built-in BenchmarkScene.
         *
         * @var class-string<\PHPolygon\Scene\Scene>|null
         */
        public readonly ?string $benchmarkScene = null,
        /**
         * Upper bound on the in-memory vio_text_measure() memoization map kept
         * by VioRenderer2D. Hot-path UI text (date/money/counters) feeds new
         * keys every frame; without a cap the map grew unbounded and triggered
         * GC/hashtable-resize stalls (see v0.17.2 perf regression fix).
         *
         * A FIFO eviction policy drops the oldest entry once the cap is hit.
         * 4096 comfortably fits a panel-rich HUD's stable strings; tune lower
         * if you target very memory-constrained devices, higher only if you
         * have profiled and confirmed thrashing.
         */
        public readonly int $textMeasureCacheCap = 4096,
        /**
         * Optional studio-branding splash that plays before the engine's own
         * "Developed with PHPolygon" splash. When set and the engine is not
         * in headless mode and skipSplash is false, the engine renders this
         * splash first, then proceeds to the standard splash. Implementations
         * supply their own duration, animation, and skip-input eligibility -
         * see \PHPolygon\Branding\StudioSplashInterface.
         */
        public readonly ?\PHPolygon\Branding\StudioSplashInterface $studioSplash = null,
        /**
         * Enable the ThermalMonitor: per-frame pressure aggregation from
         * NSProcessInfo (macOS) and a universal frametime guard. Adjusts
         * targetFps at runtime to keep the CPU/GPU out of thermal throttling
         * on i9-class Intel Macs and any other system where sustained
         * frame-time overshoot indicates a thermal problem.
         *
         * Set to false to disable both the first-launch hardware ceiling and
         * the runtime monitor.
         */
        public readonly bool $autoThermalManagement = true,
        /**
         * When true and devMode is also active, the PerfOverlay swaps its
         * compact F3 readout for an expanded hardware-monitoring panel
         * (HardwareProfile, thermal source, p95 frametime, targetFps history)
         * toggled via the V key. Also activated by passing --dev-monitor or
         * --dev=monitor on the command line of a packaged game.
         */
        public readonly bool $devMonitor = false,
        /**
         * Filesystem path for the developer log written when devMode is
         * active. Relative paths resolve against the CWD at engine startup.
         * Append-only; rotation is left to the developer.
         */
        public readonly string $devLogPath = 'saves/dev.log',
        /**
         * The game's NVIDIA NGX project id for DLSS (php-vio ini
         * vio.dlss_project_id), a random GUID the game generates once and
         * keeps. '' leaves php-vio's own id - fine for development; a game
         * that ships DLSS sets its own. Set before the vio context exists
         * ({@see \PHPolygon\Rendering\NativeUpscalerIni}).
         */
        public readonly string $dlssProjectId = '',
        /**
         * Directory of the native upscaler runtimes the game ships
         * (amd_fidelityfx_dx12.dll / _vk.dll, php-vio's DLSS plugin
         * vio_dlss.dll + nvngx_dlss.dll / libnvidia-ngx-dlss.so): php-vio ini
         * vio.ffx_path, vio.dlss_path and vio.dlss_plugin_path.
         * '' = next to the executable, next to php_vio, then PATH - where a
         * build puts them (build.json `upscalers`), so a built game leaves it ''.
         */
        public readonly string $upscalerRuntimePath = '',
        /**
         * Where an $offscreen surface renders. True (default) asks php-vio for
         * the hardware GPU ('headless_hardware'): a headless D3D11 / D3D12
         * context otherwise opens on the WARP software adapter - seconds per
         * frame and no native upscalers. When no hardware context opens, the
         * window falls back to the software adapter. False keeps the software
         * adapter on purpose, for images that must match across machines.
         * Ignored unless $offscreen is set.
         */
        public readonly bool $offscreenHardware = true,
        /**
         * Hitch recorder of the game loop. null = on for a visible window,
         * writing to game.log with the default thresholds, off in headless and
         * offscreen runs. false = off. An instance = this one, with its own sink
         * and thresholds, in any mode.
         */
        public readonly \PHPolygon\Runtime\FrameSpikeRecorder|false|null $frameSpikes = null,
        /**
         * Window icon (title bar, taskbar, Alt-Tab; X11; the Dock outside a
         * .app), set right after the window opens through php-vio >= 2.41
         * `vio_set_window_icon` - an older php-vio keeps the default icon.
         * null = the icon a build made from build.json `icon` (none in an
         * unbuilt game, none inside a macOS .app whose bundle icon already
         * shows), '' = none, a path = a square PNG shrunk at start-up (for
         * development) or a prepared set ({@see \PHPolygon\Runtime\WindowIcon}).
         */
        public readonly ?string $windowIcon = null,
        /**
         * Write game.log on a thread of its own ({@see \PHPolygon\Log\ThreadedLogWriter}).
         * null = yes for a windowed or offscreen game, no in headless runs.
         * Without ext-parallel (a non-ZTS PHP) the log is written on the main
         * thread either way, once per frame.
         */
        public readonly ?bool $logThread = null,
        /**
         * Trace mode of the game log: one line per frame with the update and
         * render time of every system. null = on in dev mode, with `--trace`
         * on the command line or `PHPOLYGON_LOG_TRACE=1`.
         */
        public readonly ?bool $logTrace = null,
        /**
         * Log gamepad button edges by polling php-vio's gamepad state every
         * frame ({@see \PHPolygon\Log\GamepadEdgeLog}). Off by default: the
         * engine reads no gamepads itself, so this polling is extra work.
         */
        public readonly bool $logGamepads = false,
        /**
         * Overrides for Phase 4 activity-tier radii (the plan's decision 4):
         * null keeps {@see \PHPolygon\Activity\ActivitySystem}'s own defaults
         * ({@see \PHPolygon\Activity\ActivitySystem::DEFAULT_NEAR_RADIUS} = 64 m).
         * The engine never constructs an ActivitySystem itself (opt-in, like
         * every other render-phase system) - a game that wants the override
         * passes it through explicitly, e.g.
         * `new ActivitySystem($engine->activity, nearRadius: $config->activityNearRadius ?? ActivitySystem::DEFAULT_NEAR_RADIUS)`.
         */
        public readonly ?float $activityNearRadius = null,
        /**
         * Far radius = GraphicsSettings::$viewDistance x this multiplier
         * (the plan's decision 4); null keeps
         * {@see \PHPolygon\Activity\ActivitySystem::DEFAULT_FAR_RADIUS_MULTIPLIER} (2.0).
         */
        public readonly ?float $activityFarRadiusMultiplier = null,
        /**
         * Run the warm-up tasks the game registered with Engine::addWarmupTask()
         * after onInit and before the game starts. False = none runs (the
         * game must work without them). The env var PHPOLYGON_WARMUP=0 (or
         * off / false / no) turns it off for one run, whatever this says.
         */
        public readonly bool $warmupEnabled = true,
        /**
         * Compile the renderer's programs behind the engine splash. False = the game
         * does it itself on its loading screen with Engine::warmMaterialPrograms(),
         * after its materials are registered, so nothing is compiled twice. It must
         * then call Engine::deferProgramRefresh(true) before the first frame and
         * false after the warm, or the first 3D frame compiles everything at once.
         */
        public readonly bool $compileShadersOnSplash = true,
        /**
         * Seconds of warm-up work per splash frame, on top of the frame itself.
         * A chosen value, not measured: 8 ms leaves room for the splash draw
         * in a 16.7 ms frame. A single unit of work longer than this overruns it.
         */
        public readonly float $warmupFrameBudget = 0.008,
        /**
         * Seconds of {@see Engine::splashWork()} per frame of the studio and engine splash, on top of the frame.
         * The default is one slice of a SlicedWarmupTask. The env var PHPOLYGON_SPLASH_WORK=0 turns the stepping off.
         * A chosen value, not measured.
         */
        public readonly float $splashWorkBudget = 0.008,
        /**
         * Turns a warm-up task's label key into the text the engine splash
         * draws, e.g. through the game's translation catalogue. null (or a
         * task without a key) shows "Warming up". The engine splash loads no CJK
         * font: a game that needs one draws the label on a screen of its own
         * (Engine::warmup()->labelKey()).
         *
         * @var (\Closure(string): string)|null
         */
        public readonly ?\Closure $warmupLabelResolver = null,
        /**
         * Lowest profile the graphics calibration (first launch and the recalibrate button) may choose: a render
         * scale minimum and whether unlit shading is allowed ({@see \PHPolygon\Rendering\Quality\CalibrationFloor}).
         * null = the whole tier stack, as before. Only the automatic choice is limited; the player's own picks are not.
         */
        public readonly ?\PHPolygon\Rendering\Quality\CalibrationFloor $calibrationFloor = null,
        /**
         * Load (0..1, highest of CPU and GPU) above which a calibration measurement is discarded: frame times taken
         * while another program keeps the machine busy would pick a profile far below its capability. The discarded
         * run leaves the settings as they were, is recorded in graphics.json and tried again at the next start (at
         * most GraphicsSettingsManager::MAX_DISCARDED_CALIBRATIONS times). 0 = no load check. The default is a chosen
         * value, not a measured one. Never applied to a headless engine (its frame times are synthetic).
         */
        public readonly float $calibrationMaxLoad = 0.6,
        /** Reads the machine load for $calibrationMaxLoad; null = {@see \PHPolygon\Rendering\Quality\HostLoadProbe}. */
        public readonly ?\PHPolygon\Rendering\Quality\SystemLoadProbe $calibrationLoadProbe = null,
        /**
         * True = the first-launch calibration does not run during start-up (after onInit) but waits for the game to
         * call {@see \PHPolygon\Engine::runPendingCalibration()} at a moment of its choosing (a menu, after the world
         * has loaded). Needs $firstLaunchCalibration. {@see \PHPolygon\Engine::isCalibrationPending()} tells whether it is due.
         */
        public readonly bool $deferCalibration = false,
        /**
         * Rasterise 2D text per em (php-vio vio_font 'em_size', {@see \PHPolygon\Rendering\VioRenderer2D}),
         * so glyphs fill the advances they are laid out with: without it a font such as Inter is drawn at 83 % of the
         * size asked for and looks letter-spaced. Widths and wrapping stay; glyphs grow, and wrapped text takes its
         * first baseline and line pitch from the fonts' metrics. Layouts tuned to the old look have to be checked, so
         * it is off by default. Needs a php-vio with VIO_HAS_FONT_EM_SIZE; without it nothing changes.
         */
        public readonly bool $fontEmSize = false,
    ) {}
}
