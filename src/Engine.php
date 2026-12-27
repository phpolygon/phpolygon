<?php

declare(strict_types=1);

namespace PHPolygon;

use PHPolygon\Activity\ActivityService;
use PHPolygon\Audio\AudioManager;
use PHPolygon\Audio\VioAudioBackend;
use PHPolygon\Branding\StudioSplashInterface;
use PHPolygon\Runtime\Warmup\WarmupRunner;
use PHPolygon\Runtime\Warmup\WarmupTask;
use PHPolygon\ECS\World;
use PHPolygon\Event\EventDispatcher;
use PHPolygon\Geometry\MeshCache;
use PHPolygon\Locale\LocaleManager;
use PHPolygon\Log\Log;
use PHPolygon\Rendering\Accessibility\AccessibilityEffects;
use PHPolygon\Rendering\AnimationClockInterface;
use PHPolygon\Rendering\Camera2D;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\GraphicsSettings;
use PHPolygon\Rendering\GraphicsSettingsManager;
use PHPolygon\Rendering\MaterialWarmStep;
use PHPolygon\Rendering\NullRenderer2D;
use PHPolygon\Rendering\TextAlign;
use PHPolygon\Rendering\NullRenderer3D;
use PHPolygon\Rendering\VioRenderer2D;
use PHPolygon\Rendering\VioRenderer3D;
use PHPolygon\Rendering\VioTextureManager;
use PHPolygon\Rendering\Quality\AdaptiveQualityController;
use PHPolygon\Rendering\Quality\QualityMode;
use PHPolygon\Rendering\Quality\ThermalMonitor;
use PHPolygon\Rendering\Quality\ThermalSourceFrametime;
use PHPolygon\Rendering\Quality\ThermalSourceOs;
use PHPolygon\Rendering\Renderer2DInterface;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\Renderer3DInterface;
use PHPolygon\Rendering\ShaderManager;
use PHPolygon\Rendering\ShaderWarmProgress;
use PHPolygon\Rendering\TextureManager;
use PHPolygon\Testing\NullTextureManager;
use PHPolygon\Runtime\Clock;
use PHPolygon\Runtime\CrashGuard;
use PHPolygon\Runtime\DevLogger;
use PHPolygon\Runtime\FrameSpikeRecorder;
use PHPolygon\Runtime\GameLoop;
use PHPolygon\Runtime\HardwareProfile;
use PHPolygon\Runtime\HardwareProfiler;
use PHPolygon\Runtime\Input;
use PHPolygon\Runtime\InputInterface;
use PHPolygon\Runtime\NullWindow;
use PHPolygon\Runtime\PerfProfiler;
use PHPolygon\Runtime\PerfTimeline;
use PHPolygon\Runtime\VioInput;
use PHPolygon\Runtime\VioMainWindow;
use PHPolygon\Runtime\Window;
use PHPolygon\Runtime\WindowIcon;
use PHPolygon\SaveGame\SaveManager;
use PHPolygon\Scene\SceneManager;
use PHPolygon\Scene\SceneManagerInterface;
use PHPolygon\Scene\Transpiler\WorldExporter;
use PHPolygon\Scene\Transpiler\WorldImporter;
use PHPolygon\Support\Facades\Facade;
use PHPolygon\Thread\NullThreadScheduler;
use PHPolygon\Thread\RuntimePool;
use PHPolygon\Thread\ThreadScheduler;
use PHPolygon\Thread\ThreadSchedulerFactory;
use PHPolygon\UI\PerfOverlay;
use PHPolygon\Visibility\VisibilityService;

class Engine
{
    public readonly World $world;

    /**
     * The engine's own answer to "what is in the view this frame" for
     * $world - see the class docblock on {@see VisibilityService}. The same
     * instance Renderer3DSystem resolves via VisibilityService::forWorld()
     * for this World, so a game can query it directly (sees(), testSphere(),
     * tierAt()) without going through the renderer.
     */
    public readonly VisibilityService $visibility;

    /**
     * `$engine->activity` - Phase 4's activity-tier facade (tier-change
     * observers, forced-awake regions; see {@see ActivityService}). Always
     * present but entirely inert on its own: nothing happens unless a game
     * also constructs an {@see \PHPolygon\Activity\ActivitySystem} with this
     * instance and registers it - the engine never does that automatically.
     */
    public readonly ActivityService $activity;

    // Game-authoritative editor sync (opt-in via enableEditorSync()).
    private ?string $editorSyncPath = null;
    private float $editorSyncInterval = 0.5;
    private float $editorSyncAccum = 0.0;
    private int $editorSyncWorldVersion = 0;
    private int $editorSyncMtime = 0;
    private EditorSyncMode $editorSyncMode = EditorSyncMode::Reconcile;

    /** Simulation is halted; rendering and editor sync continue. */
    private bool $paused = false;

    /** Update ticks still owed to a step() request while paused. */
    private int $pendingSteps = 0;

    public readonly Window $window;
    public readonly InputInterface $input;
    public readonly Camera2D $camera2D;
    public TextureManager $textures;
    public readonly EventDispatcher $events;
    public readonly GameLoop $gameLoop;
    public readonly Clock $clock;
    public readonly SceneManagerInterface $scenes;
    public readonly AudioManager $audio;
    public readonly LocaleManager $locale;
    public readonly SaveManager $saves;

    public Renderer2DInterface $renderer2D;
    public ?Renderer3DInterface $renderer3D;
    public readonly ?RenderCommandList $commandList3D;
    public readonly ShaderManager $shaders;
    public readonly GraphicsSettingsManager $graphics;
    public ?AdaptiveQualityController $adaptiveQuality = null;
    public readonly ?ThermalMonitor $thermalMonitor;
    public readonly HardwareProfile $hardware;
    public readonly ?DevLogger $devLogger;
    public readonly ThreadScheduler|NullThreadScheduler $scheduler;

    public readonly ?PerfOverlay $perfOverlay;

    /** Hitch recorder, see {@see EngineConfig::$frameSpikes}. */
    public readonly ?FrameSpikeRecorder $frameSpikes;

    private bool $running = false;
    private bool $headless;
    private bool $fontsLoaded = false;

    /**
     * Per-frame stats consumed by the F3 dev overlay and benchmark runner.
     * Updated once per render frame; safe to read from PerfOverlay or game code.
     *
     * frameTimesMs is a ring buffer (newest at the end) of the last
     * self::FRAME_HISTORY render frames in milliseconds – RENDER WORK ONLY, the
     * time inside the render callback (it feeds the thermal and adaptive quality
     * controllers, so it keeps that meaning). It leaves out update ticks, the
     * FPS-cap wait and events: for the whole frame interval use
     * {@see frameIntervalsMs()} / {@see lastFrameIntervalMs()}, or
     * {@see renderTimesMs()} for the explicit name of this one. lastGcDelta is the
     * delta of `gc_status()` runs / collected since the previous frame.
     *
     * @var list<float>
     */
    public array $frameTimesMs = [];

    /** @var array{runs:int, collected:int} */
    public array $lastGcDelta = ['runs' => 0, 'collected' => 0];

    private const FRAME_HISTORY = 120;
    private int $lastFrameStartNs = 0;

    /**
     * Fixed-timestep render interpolation factor [0,1] for the current frame:
     * how far the render sits between the previous and latest update tick.
     * Set by the game loop's render callback before world->render() runs, so
     * systems (e.g. Camera3DSystem) can interpolate transforms and stay smooth
     * when the render rate exceeds the update rate (144 fps render / 60 Hz sim).
     */
    public float $renderInterpolation = 1.0;

    /**
     * Simulated seconds since the loop started (the sum of every update step).
     * Drives the 3D renderer's shader animation time ({@see AnimationClockInterface})
     * so water and vertex animation run at the same speed at any frame rate.
     */
    private float $animationTime = 0.0;

    /** @var callable|null */
    private $onUpdate = null;

    /** @var callable|null */
    private $onRender = null;

    /** @var callable|null */
    private $onPausedFrame = null;
    private int $pausedFrameLastNs = 0;

    /** @var callable|null */
    private $onInit = null;

    /** Splash screen loading progress (0.0-1.0) and status label. */
    private float $splashProgress = 0.0;
    private string $splashLabel = '';

    /** The part of the splash bar the 3D shader compile fills; the game init goes on from its end. */
    private const float SPLASH_SHADERS_FROM = 0.4;
    private const float SPLASH_SHADERS_TO = 0.5;

    /** Least time in seconds between two splash frames of the shader compile. */
    private const float SPLASH_SHADER_FRAME_INTERVAL = 0.1;

    /**
     * Splash task checklist — each entry is rendered as a status row during
     * the splash screen, so the player sees granular init progress instead of
     * a static "Init Game" label. Set via setSplashTasks(); advance via
     * advanceSplashTask().
     *
     * @var array<int, array{label: string, status: string}> status ∈ {'pending','active','done'}
     */
    private array $splashTasks = [];

    /** Start-up work the game registered; see {@see addWarmupTask()}. */
    private readonly WarmupRunner $warmup;

    /** Work the game runs from the first splash frame on; see {@see splashWork()}. */
    private readonly WarmupRunner $splashWork;

    public function __construct(
        private readonly EngineConfig $config = new EngineConfig(),
    ) {
        self::log('Engine init - PHP ' . PHP_VERSION . ', OS: ' . PHP_OS . ' (' . php_uname('r') . ')');
        self::log('Config: ' . $config->width . 'x' . $config->height . ', vsync=' . ($config->vsync ? 'on' : 'off') . ', 3D=' . ($config->is3D ? $config->renderBackend3D : 'off'));

        $this->warmup = new WarmupRunner(null, static function (string $line): void {
            self::log($line);
        });
        $this->splashWork = new WarmupRunner(null, static function (string $line): void {
            self::log($line);
        }, openEnded: true);
        $this->headless = $config->headless;

        self::log('Mode: ' . ($this->headless ? 'headless' : 'vio'));
        self::log('Extensions: vio=' . (extension_loaded('vio') ? 'yes' : 'no'));
        // Before anything that would fail on a missing php-vio function or class.
        self::assertWindowBackend($this->headless, extension_loaded('vio'));
        foreach (self::ignoredRendererSettings($config) as $line) {
            self::log($line);
        }

        $this->world = new World();
        $this->visibility = VisibilityService::forWorld($this->world);
        $this->activity = new ActivityService();
        $this->input = $config->input ?? ($this->headless ? new Input() : new VioInput());
        $this->events = new EventDispatcher();
        $this->clock = new Clock();
        $this->camera2D = new Camera2D($config->width, $config->height);

        // The vio TextureManager needs the VioContext: a windowed engine swaps it in in run().
        $this->textures = new NullTextureManager($config->assetsPath);

        self::log('TextureManager: ' . get_class($this->textures));

        $this->gameLoop = new GameLoop(
            $config->targetTickRate,
            variableTimestep: $config->variableTimestep,
        );
        $this->frameSpikes = $this->createFrameSpikeRecorder();
        $this->gameLoop->setSpikeRecorder($this->frameSpikes);
        $this->scenes = new SceneManager($this);
        $audioBackend = null;
        if (!$this->headless) {
            $audioBackend = new VioAudioBackend();
        }
        $this->audio = new AudioManager($audioBackend);
        self::log('Audio: ' . ($audioBackend !== null ? get_class($audioBackend) : 'none'));

        $this->locale = new LocaleManager($config->defaultLocale, $config->fallbackLocale);
        $this->saves = new SaveManager($config->savePath, $config->maxSaveSlots);
        $this->scheduler = ThreadSchedulerFactory::create($config);
        self::log('Threading: ' . get_class($this->scheduler));

        if ($config->meshCachePath !== '') {
            MeshCache::configure($config->meshCachePath);
        }

        if ($config->is3D) {
            $this->commandList3D = new RenderCommandList();
            if ($this->headless || $config->renderBackend3D === 'null') {
                $this->renderer3D = new NullRenderer3D($config->width, $config->height);
            } else {
                $this->renderer3D = null;
            }
            self::log('3D renderer: ' . $config->renderBackend3D);
        } else {
            $this->commandList3D = null;
            $this->renderer3D = null;
        }

        $this->shaders = new ShaderManager($this->commandList3D);

        // Graphics settings: load from disk if available, otherwise stay
        // on the engine defaults (which mirror pre-existing behaviour 1:1
        // so games without a graphics.json render unchanged).
        $this->graphics = new GraphicsSettingsManager(
            path: $config->graphicsSettingsPath,
        );
        $this->graphics->bindEngine($this);
        AccessibilityEffects::register();
        \PHPolygon\Rendering\PostProcess\ImageChainEffects::register();
        \PHPolygon\Rendering\LightCones::register();
        \PHPolygon\Rendering\SurfaceVariation::register();
        \PHPolygon\Rendering\EmissionFlicker::register();
        $this->adaptiveQuality = new AdaptiveQualityController($this);

        $this->hardware = (new HardwareProfiler())->detect($this->headless);
        self::log('Hardware: ' . $this->hardware->describe());

        // CLI flag pickup. Two sources are supported so the flag works
        // both in packaged PHAR builds (the stub pre-defines the
        // constants in PharBuilder::generateStub) and in direct
        // `php game.php --dev-monitor` runs during development.
        $cliFlags = self::detectCliDevFlags();
        $effectiveDevMode = $config->devMode
            || defined('PHPOLYGON_CLI_DEV')
            || $cliFlags['dev'];
        $effectiveDevMonitor = $config->devMonitor
            || defined('PHPOLYGON_CLI_DEV_MONITOR')
            || $cliFlags['monitor'];
        $this->devLogger = $effectiveDevMode
            ? new DevLogger($config->devLogPath, alsoStdout: !$this->headless)
            : null;
        $this->devLogger?->logHardwareProfile($this->hardware);

        if ($config->autoThermalManagement && !$this->headless) {
            // Real hardware thermal sensor wherever php-vio can read one:
            // macOS NSProcessInfo, Linux sysfs thermal zones (CPU+GPU), Windows
            // NVIDIA NVAPI GPU temp (with an ACPI-WMI fallback). Gate on a
            // PLAUSIBLE reading, not mere function existence: a present-but-
            // unsupported sensor (driver returns an unparseable/unknown value)
            // must NOT demote the frametime fallback to advisory — that would
            // leave no thermal safety net at all. A known, non-Unknown state
            // means a real sensor is actually reporting; otherwise keep the
            // frametime guard active as the fallback. (Honors PHPOLYGON_THERMAL_FORCE.)
            $hasRealThermalSensor = \PHPolygon\Runtime\ThermalState::fromVio()
                !== \PHPolygon\Runtime\ThermalState::Unknown;
            // The frametime guard is only a THERMAL FALLBACK. When a real sensor
            // exists it runs in ADVISORY mode — it still tracks p95 + logs in dev
            // mode, but does NOT drive thermal throttling, so a heavy-but-cool
            // scene can't raise a false thermal alarm (the real sensor decides).
            $sources = [new ThermalSourceFrametime(
                log: $this->devLogger,
                contributesPressure: !$hasRealThermalSensor,
            )];
            if ($hasRealThermalSensor) {
                $sources[] = new ThermalSourceOs();
            }
            $this->thermalMonitor = new ThermalMonitor(
                engine: $this,
                profile: $this->hardware,
                sources: $sources,
                log: $this->devLogger,
            );
        } else {
            $this->thermalMonitor = null;
        }

        if ($this->headless) {
            $this->window = new NullWindow($config->width, $config->height, $config->title);
            $this->renderer2D = new NullRenderer2D($config->width, $config->height);
        } else {
            // DLSS project id / upscaler runtime directory: before the context.
            \PHPolygon\Rendering\NativeUpscalerIni::apply($config);
            $this->window = new VioMainWindow(
                $config->width,
                $config->height,
                $config->title,
                $config->vsync,
                $config->resizable,
                $config->vioBackend,
                $effectiveDevMode,
                $config->shaderCachePath,
                // GraphicsSettings are loaded above, so the low-latency toggle
                // reaches the swapchain at creation (it cannot change at runtime).
                $this->graphics->settings()->lowLatency ? 1 : 0,
                $this->graphics->settings()->hdrOutput,
                $this->graphics->settings()->hdrPaperWhite,
                $config->vioShaderModel,
                $config->vioDxcDir,
                $config->offscreen,
                $config->offscreenHardware,
                // GPU choice of the graphics menu (GraphicsSettings::$gpu), like low latency at creation.
                $this->graphics->settings()->gpu,
            );
        }

        self::log('Window: ' . get_class($this->window));

        $this->perfOverlay = $effectiveDevMode ? new PerfOverlay($this, devMonitor: $effectiveDevMonitor) : null;
        if ($this->perfOverlay !== null) {
            self::log('PerfOverlay enabled (F3 to toggle' . ($effectiveDevMonitor ? ', V for monitor' : '') . ')');
        }

        Facade::setEngine($this);

        self::log('Engine init complete');
    }

    /**
     * A windowed engine runs on php-vio only.
     *
     * @internal public so both outcomes are testable on any PHP
     * @throws \RuntimeException when a window is wanted and php-vio is not loaded
     */
    public static function assertWindowBackend(bool $headless, bool $vioLoaded): void
    {
        if ($headless || $vioLoaded) {
            return;
        }
        $message = 'PHPolygon needs the php-vio extension ("vio") to open a window, and it is not loaded. '
            . 'Install it (pie install phpolygon/php-vio, or a release binary) or, for a built game, '
            . 'add "vio" to php.extensions in build.json. Tests and tools without a window use '
            . 'new EngineConfig(headless: true).';
        self::logError($message);
        throw new \RuntimeException($message);
    }

    /**
     * The log lines for renderer options that no longer select anything. Both stay accepted so
     * existing games keep constructing their config.
     *
     * @internal
     * @return list<string>
     */
    public static function ignoredRendererSettings(EngineConfig $config): array
    {
        $lines = [];
        if ($config->useNative3D) {
            $lines[] = 'EngineConfig::$useNative3D is ignored: there are no native renderers, 3D runs through php-vio';
        }
        if ($config->is3D && !in_array($config->renderBackend3D, ['opengl', 'null'], true)) {
            $lines[] = "EngineConfig::\$renderBackend3D '{$config->renderBackend3D}' is ignored: "
                . 'php-vio selects the graphics API (EngineConfig::$vioBackend)';
        }
        return $lines;
    }

    /**
     * Create a fully initialized Engine for visual regression testing.
     * Initializes window, renderer and fonts. A headless config keeps the null renderer.
     */
    public static function initVrt(EngineConfig $config): self
    {
        $engine = new self($config);

        if ($engine->window instanceof VioMainWindow) {
            $engine->window->initialize($engine->input);
            $engine->renderer2D = new VioRenderer2D(
                $engine->window->getContext(),
                $config->textMeasureCacheCap,
                $config->fontEmSize,
            );
        }

        // Load engine fonts
        $fontDir = $engine->resolveEngineFontDir();
        if ($fontDir !== null && is_dir($fontDir)) {
            $engine->renderer2D->loadFont('regular', $fontDir . DIRECTORY_SEPARATOR . 'Inter-Regular.ttf');
            $engine->renderer2D->loadFont('semibold', $fontDir . DIRECTORY_SEPARATOR . 'Inter-SemiBold.ttf');
            $engine->renderer2D->setFont('regular');

            $cjkDir = $fontDir . DIRECTORY_SEPARATOR . 'noto-sans-cjk';
            if (is_dir($cjkDir)) {
                // The CJK fallback fonts are ~13 MB / ~32k glyphs each; packing
                // their atlas synchronously froze the render thread for 20-25 s
                // the first time a CJK glyph hit the fallback chain. Register
                // them for background loading instead — on the vio backend the
                // atlas is rasterized on a worker thread and the glyphs pop in a
                // few frames after first use, with no stall. On non-vio backends
                // preloadFontAsync() is a synchronous alias for loadFont().
                // Region subsets: SC/TC/JP carry overlapping Han codepoints with
                // different glyph forms. The chain below is a coverage default —
                // a consumer with a known active locale should rebuild the chain
                // (clearFallbackFonts + addFallbackFont) with that locale's face
                // first so Han-unified codepoints pick the right regional form.
                $cjkFaces = [
                    'noto-sans-sc' => 'NotoSansSC-Regular.otf',
                    'noto-sans-tc' => 'NotoSansTC-Regular.otf',
                    'noto-sans-jp' => 'NotoSansJP-Regular.otf',
                    'noto-sans-kr' => 'NotoSansKR-Regular.otf',
                ];
                foreach ($cjkFaces as $faceId => $file) {
                    $path = $cjkDir . DIRECTORY_SEPARATOR . $file;
                    if (!is_file($path)) {
                        continue;
                    }
                    // VRT is headless + single-frame with no splash thread to
                    // protect, so load CJK faces synchronously. The async path
                    // (preloadFontAsync) has resolveFontByName() return null until
                    // a worker finishes, so a one-shot capture would drop the face
                    // from the fallback chain and render tofu. loadFont() builds
                    // the atlas on demand at draw time instead.
                    $engine->renderer2D->loadFont($faceId, $path);
                    $engine->renderer2D->addFallbackFont('regular', $faceId);
                    $engine->renderer2D->addFallbackFont('semibold', $faceId);
                }
            }

            // Arabic + Thai fallbacks (vio shapes/BiDis via HarfBuzz+SheenBidi;
            // it needs a font that actually carries the glyphs in the chain).
            // Each is a small static Regular (~140 KB / ~20 KB) so, unlike the
            // multi-MB CJK faces, loading them synchronously is cheap.
            $arabicFont = $fontDir . DIRECTORY_SEPARATOR . 'noto-sans-arabic'
                . DIRECTORY_SEPARATOR . 'NotoSansArabic-Regular.ttf';
            if (is_file($arabicFont)) {
                $engine->renderer2D->loadFont('noto-sans-arabic', $arabicFont);
                $engine->renderer2D->addFallbackFont('regular', 'noto-sans-arabic');
                $engine->renderer2D->addFallbackFont('semibold', 'noto-sans-arabic');
            }
            $thaiFont = $fontDir . DIRECTORY_SEPARATOR . 'noto-sans-thai'
                . DIRECTORY_SEPARATOR . 'NotoSansThai-Regular.ttf';
            if (is_file($thaiFont)) {
                $engine->renderer2D->loadFont('noto-sans-thai', $thaiFont);
                $engine->renderer2D->addFallbackFont('regular', 'noto-sans-thai');
                $engine->renderer2D->addFallbackFont('semibold', 'noto-sans-thai');
            }
        }

        return $engine;
    }

    /**
     * Capture the current framebuffer as a GdImage.
     *
     * @throws \RuntimeException on a headless engine, which has no framebuffer
     */
    public function captureFramebuffer(): \GdImage
    {
        if (!$this->window instanceof VioMainWindow) {
            throw new \RuntimeException('captureFramebuffer() needs a php-vio window; a headless engine has no framebuffer');
        }

        $fbW = $this->window->getFramebufferWidth();
        $fbH = $this->window->getFramebufferHeight();

        /** @var positive-int $safeFbW */
        $safeFbW = max(1, $fbW);
        /** @var positive-int $safeFbH */
        $safeFbH = max(1, $fbH);

        $fullImg = self::captureVio($this->window, $safeFbW, $safeFbH);

        $logicalW = max(1, $this->config->width);
        $logicalH = max(1, $this->config->height);
        if ($fbW !== $logicalW || $fbH !== $logicalH) {
            $img = imagecreatetruecolor($logicalW, $logicalH);
            imagecopyresampled($img, $fullImg, 0, 0, 0, 0, $logicalW, $logicalH, $fbW, $fbH);
            return $img;
        }

        return $fullImg;
    }

    /**
     * Snapshot the live ECS world to an editor-loadable `*.scene.json`. Call
     * from a dev command/hotkey to hand the running game state to the editor.
     *
     * @param  list<class-string>|null  $systems  Override declared systems.
     */
    public function exportWorldSnapshot(string $path, string $name = 'game_world', ?array $systems = null): void
    {
        (new WorldExporter)->toJsonFile($this->world, $path, $name, $systems);
    }

    /**
     * Apply an editor-saved `*.scene.json` snapshot to the live world — the
     * "editor → game" direction. With $replace the world is cleared first
     * (full swap to the edited version); otherwise entities are added.
     *
     * @return array<string, int>  Created entities keyed by name.
     */
    public function importWorldSnapshot(string $path, bool $replace = false): array
    {
        $raw = is_file($path) ? file_get_contents($path) : false;
        $data = $raw !== false ? json_decode($raw, true) : null;
        if (! is_array($data)) {
            throw new \RuntimeException("Invalid world snapshot: {$path}");
        }
        if ($replace) {
            $this->world->clear();
        }

        /** @var array<string, mixed> $data */
        return (new WorldImporter)->apply($this->world, $data);
    }

    /**
     * Enable live sync with the editor via a snapshot file.
     *
     * On enable, the current world is exported (the editor sees it). What each
     * throttled tick does afterwards depends on the mode — see
     * {@see EditorSyncMode}: `Reconcile` keeps code authoritative and accepts
     * editor saves only while the world stands still, `Stream` publishes the
     * world continuously so an editor can WATCH it move.
     */
    public function enableEditorSync(
        string $path,
        float $intervalSeconds = 0.5,
        EditorSyncMode $mode = EditorSyncMode::Reconcile,
    ): void {
        $this->editorSyncPath = $path;
        $this->editorSyncMode = $mode;
        $this->editorSyncInterval = max(0.05, $intervalSeconds);
        $this->exportWorldSnapshot($path);
        $this->editorSyncWorldVersion = $this->world->version();
        $this->editorSyncMtime = $this->snapshotMtime($path);
        $this->editorSyncAccum = 0.0;
    }

    public function disableEditorSync(): void
    {
        $this->editorSyncPath = null;
    }

    /** The mode live sync is running in, if it is running at all. */
    public function editorSyncMode(): ?EditorSyncMode
    {
        return $this->editorSyncPath === null ? null : $this->editorSyncMode;
    }

    private function tickEditorSync(float $dt): void
    {
        if ($this->editorSyncPath === null) {
            return;
        }
        $this->editorSyncAccum += $dt;
        if ($this->editorSyncAccum < $this->editorSyncInterval) {
            return;
        }
        $this->editorSyncAccum = 0.0;
        $path = $this->editorSyncPath;

        $this->readEditorControl($path);

        if ($this->editorSyncMode === EditorSyncMode::Stream) {
            // A moving world changes component VALUES without changing its
            // structure, so a version check would publish nothing and the
            // editor would show a world frozen at the first frame. Importing is
            // off here: the game is being watched, not edited.
            $this->exportWorldSnapshot($path);
            $this->editorSyncWorldVersion = $this->world->version();
            $this->editorSyncMtime = $this->snapshotMtime($path);

            return;
        }

        if ($this->world->version() !== $this->editorSyncWorldVersion) {
            // Game moved on since the last export → authoritative; overwrite the
            // (now outdated) editor snapshot.
            $this->exportWorldSnapshot($path);
            $this->editorSyncWorldVersion = $this->world->version();
            $this->editorSyncMtime = $this->snapshotMtime($path);

            return;
        }

        $mtime = $this->snapshotMtime($path);
        if ($mtime !== $this->editorSyncMtime) {
            // World unchanged and the editor saved → the editor was current; apply.
            $this->importWorldSnapshot($path, replace: true);
            $this->editorSyncWorldVersion = $this->world->version();
            $this->editorSyncMtime = $this->snapshotMtime($path);
        }
    }

    /**
     * Pick up pause/step requests an editor left beside the snapshot.
     *
     * The control file sits next to the snapshot rather than inside it: the
     * snapshot is rewritten by the game every tick, so a request written into
     * it would be overwritten before it was ever read. A game that no editor is
     * driving never sees one.
     */
    private function readEditorControl(string $path): void
    {
        $controlPath = $path . '.control';
        clearstatcache(true, $controlPath);
        if (!is_file($controlPath)) {
            return;
        }

        $raw = file_get_contents($controlPath);
        $data = $raw === false ? null : json_decode($raw, true);
        if (!is_array($data)) {
            // Half-written: the editor rewrites it in place. Try again next tick.
            return;
        }

        if (isset($data['paused'])) {
            $this->paused = (bool) $data['paused'];
        }
        if (isset($data['step']) && is_int($data['step']) && $data['step'] > 0) {
            $this->pendingSteps += $data['step'];
            // Consume the request, or every tick would step again.
            @file_put_contents(
                $controlPath,
                (string) json_encode(['paused' => $this->paused, 'step' => 0]),
            );
        }
    }

    /**
     * Halt the simulation while rendering and editor sync keep running.
     *
     * Pausing is not stopping: the frame loop continues so the window stays
     * responsive and an editor can still read the world and un-pause it.
     */
    public function pause(): void
    {
        $this->paused = true;
    }

    public function resume(): void
    {
        $this->paused = false;
        $this->pendingSteps = 0;
    }

    public function isPaused(): bool
    {
        return $this->paused;
    }

    /**
     * Advance the simulation by $frames update ticks while paused.
     *
     * The point of stepping is watching one frame's worth of change at a time,
     * which is why it only means anything while paused; on a running game the
     * next frame arrives on its own.
     */
    public function step(int $frames = 1): void
    {
        if ($frames > 0) {
            $this->pendingSteps += $frames;
        }
    }

    /**
     * Whether this frame should advance the simulation, consuming a pending
     * step if one is owed.
     */
    private function shouldSimulate(): bool
    {
        if (!$this->paused) {
            return true;
        }
        if ($this->pendingSteps > 0) {
            $this->pendingSteps--;

            return true;
        }

        return false;
    }

    private function snapshotMtime(string $path): int
    {
        clearstatcache(true, $path);

        return is_file($path) ? (int) filemtime($path) : 0;
    }

    public function onUpdate(callable $callback): self
    {
        $this->onUpdate = $callback;
        return $this;
    }

    public function onRender(callable $callback): self
    {
        $this->onRender = $callback;
        return $this;
    }

    /**
     * Register the game's materials BEFORE the engine warms the 3D shaders. Runs once, after the window and the 3D
     * renderer exist and before the first `warmShaders()` (behind the splash, or at the start of `run()` without one),
     * and therefore before {@see onInit()}. Materials registered here are in the automatic omission set from the first
     * compile, so each mesh program is built once; registered later (in onInit) the engine compiles the mesh programs
     * with every path first and throws them away on the rebuild (the "double warm": about 3 s on D3D12/DXC, about 35 s of
     * 562 s cold on D3D11/FXC, measured 2026-11-14, see "Material programs, stepped").
     *
     * Only register: MaterialRegistry::register(), ShaderProfiles, ProcModeShaderRegistry snippets. No frames are
     * open and the splash shows "Compiling shaders" afterwards. Games without it behave as before.
     *
     * @param callable(Engine): void $callback
     */
    public function onRegisterMaterials(callable $callback): self
    {
        $this->onRegisterMaterials = $callback;
        return $this;
    }

    /** @var (callable(Engine): void)|null */
    private $onRegisterMaterials = null;
    private bool $materialHookRan = false;

    private function runMaterialHook(): void
    {
        $hook = $this->onRegisterMaterials;
        if ($this->materialHookRan || $hook === null) {
            return;
        }
        $this->materialHookRan = true;
        self::log('Running onRegisterMaterials callback...');
        $hook($this);
        self::log('onRegisterMaterials callback done');
    }

    /**
     * Register a callback that runs once per RENDERED frame while the simulation is paused ({@see pause()}), and only
     * then. {@see onUpdate()} is not called while paused, so a game's pause key (to resume, to open a menu) cannot be
     * read there; this hook is the place. It runs at the start of the frame, before the frame opens and before the input
     * edges are cleared, so `isKeyPressed()` and friends still see this frame's presses; it also runs while the window
     * is minimised. Call {@see resume()} from it to leave the pause.
     *
     * Once per rendered frame on purpose, not per update tick: with the fixed timestep a frame can carry zero or several
     * ticks, which would lose or double a key edge. A pending {@see step()} still advances the simulation as before.
     *
     * @param callable(Engine, float): void $callback receives the engine and the real seconds since the previous call
     *                                                 (0.0 for the first frame of a pause)
     */
    public function onPausedFrame(callable $callback): self
    {
        $this->onPausedFrame = $callback;
        return $this;
    }

    private function dispatchPausedFrame(): void
    {
        $now = (int) hrtime(true);
        if (!$this->paused || $this->onPausedFrame === null) {
            $this->pausedFrameLastNs = 0;
            return;
        }
        $dt = $this->pausedFrameLastNs > 0 ? ($now - $this->pausedFrameLastNs) / 1e9 : 0.0;
        $this->pausedFrameLastNs = $now;
        ($this->onPausedFrame)($this, $dt);
    }

    /**
     * Register a late render-command hook: runs inside Renderer3DSystem::render() after the engine has appended its
     * own commands, so what it adds wins for sky, fog, image look, ambient, wetness and the other last-wins commands.
     * Ordered by $order, then by registration. See {@see RenderCommandList::addLateHook()} for the contract and limits.
     * Returns the id for {@see RenderCommandList::removeLateHook()}, or -1 on an engine without 3D (nothing to hook).
     *
     * @param callable(RenderCommandList, \PHPolygon\ECS\World): void $hook
     */
    public function onLateRenderCommands(callable $hook, int $order = 0): int
    {
        return $this->commandList3D?->addLateHook($hook, $order) ?? -1;
    }

    /**
     * Run a listener when the game crashes - an uncaught throwable or a fatal
     * error - to save what can be saved or leave a report behind.
     *
     * Installs the process-wide {@see CrashGuard} right away, so a crash in the
     * game's own setup before run() is caught too. See the guard for what a
     * listener may rely on.
     *
     * @param callable(\PHPolygon\Runtime\CrashInfo): void $listener
     */
    public function onCrash(callable $listener): self
    {
        CrashGuard::install()->onCrash($listener);
        return $this;
    }

    /**
     * Capture framebuffer via VIO's vio_read_pixels.
     * @param positive-int $fbW Framebuffer width
     * @param positive-int $fbH Framebuffer height
     */
    private static function captureVio(VioMainWindow $window, int $fbW, int $fbH): \GdImage
    {
        $pixels = vio_read_pixels($window->getContext());
        $pixelCount = (int)(strlen($pixels) / 4);
        $winW = $window->getWidth();
        $winH = $window->getHeight();
        // vio_read_pixels may return window-size rather than framebuffer-size
        $readW = max(1, ($pixelCount === $winW * $winH) ? $winW : $fbW);
        $readH = max(1, ($pixelCount === $winW * $winH) ? $winH : $fbH);
        $img = imagecreatetruecolor($readW, $readH);
        $len = strlen($pixels);
        for ($y = 0; $y < $readH; $y++) {
            for ($x = 0; $x < $readW; $x++) {
                $idx = ($y * $readW + $x) * 4;
                if ($idx + 2 >= $len) break 2;
                $color = imagecolorallocate($img, ord($pixels[$idx]), ord($pixels[$idx + 1]), ord($pixels[$idx + 2]));
                if ($color !== false) {
                    imagesetpixel($img, $x, $y, $color);
                }
            }
        }
        return $img;
    }

    /**
     * Register the game-init callback. The callback runs during the splash so
     * the player sees real progress (advanceSplashTask()) instead of a frozen
     * window.
     *
     * Cooperative mode: if the callback is a generator function (uses `yield`),
     * the engine drives it across multiple splash frames — each `yield` is a
     * chunk boundary where the engine renders one splash frame and pumps
     * window events. This keeps the WM ping (_NET_WM_PING) answered even when
     * a single init chunk would otherwise block the main thread for >5 s, so
     * Linux compositors (Mutter/KWin) don't flag the window as "not responding"
     * during heavy startup work like font atlas pre-warming on slow GPUs.
     *
     * Legacy void-returning callbacks still run synchronously as before.
     */
    public function onInit(callable $callback): self
    {
        $this->onInit = $callback;
        return $this;
    }

    /**
     * Register start-up work that only speeds the game up later (bake a cache, open
     * audio, warm a pipeline). The engine runs it after onInit and before the game
     * starts, in slices of EngineConfig::$warmupFrameBudget behind the splash, and
     * never fails the start because of it. Call from onInit or before run().
     * See {@see WarmupTask}.
     */
    public function addWarmupTask(WarmupTask $task): self
    {
        $this->warmup->add($task);
        return $this;
    }

    /**
     * The warm-up runner: progress, current label key, results. A game with a
     * screen of its own that shows the progress can drive it ({@see WarmupRunner::step()},
     * one step per `yield`) from an `onInit` generator; the engine runs whatever is
     * still pending after `onInit` and never runs a finished task again.
     */
    public function splashWork(): WarmupRunner
    {
        return $this->splashWork;
    }

    /**
     * One frame's share of {@see splashWork()}. The engine calls it in every frame of both splash screens; a game
     * calls it from further light screens of its own (a notice, a menu). Nothing drains what is left: whoever
     * needs a result asks for it with `splashWork()->finish($id)`.
     */
    public function stepSplashWork(): void
    {
        $env = getenv('PHPOLYGON_SPLASH_WORK');
        if (is_string($env) && in_array(strtolower(trim($env)), ['0', 'off', 'false', 'no'], true)) {
            return;
        }
        $this->splashWork->step(max(0.0, $this->config->splashWorkBudget));
    }

    public function warmup(): WarmupRunner
    {
        return $this->warmup;
    }

    /**
     * Update the splash screen progress bar during init.
     * Call from the onInit callback to show loading progress.
     *
     * @param float  $progress  0.0 to 1.0
     * @param string $label     Status text (e.g. "Loading fonts...")
     */
    public function setSplashProgress(float $progress, string $label = ''): void
    {
        $this->splashProgress = max(0.0, min(1.0, $progress));
        $this->splashLabel = $label;
        $this->renderSplashFrame();
    }

    /**
     * Declare a checklist of init tasks shown on the splash screen. Each entry
     * renders as a row with a status icon; advanceSplashTask() walks through
     * the list, marking the current one done and the next one active.
     *
     * Existing setSplashProgress() / splashLabel API keeps working alongside.
     *
     * @param list<string> $taskLabels in display order
     */
    public function setSplashTasks(array $taskLabels): void
    {
        $this->splashTasks = [];
        foreach ($taskLabels as $label) {
            $this->splashTasks[] = ['label' => $label, 'status' => 'pending'];
        }
        $this->splashProgress = 0.0;
        $this->splashLabel = $taskLabels[0] ?? '';
        $this->renderSplashFrame();
    }

    /**
     * Mark the currently-active task as `done` and promote the next pending
     * task to `active`. If `$newLabel` is given, overrides the next task's
     * label (handy when init runs dynamic content like "Loading <lang>").
     *
     * Safe to call past the end of the list — extra calls just no-op.
     */
    public function advanceSplashTask(?string $newLabel = null): void
    {
        if (empty($this->splashTasks)) return;

        $nextActive = -1;
        foreach ($this->splashTasks as $i => $t) {
            if ($t['status'] === 'active') {
                $this->splashTasks[$i] = ['label' => $t['label'], 'status' => 'done'];
            }
            if ($t['status'] === 'pending' && $nextActive < 0) {
                $nextActive = $i;
            }
        }
        if ($nextActive >= 0) {
            $label = $newLabel ?? $this->splashTasks[$nextActive]['label'];
            $this->splashTasks[$nextActive] = ['label' => $label, 'status' => 'active'];
            $this->splashLabel = $label;
        } else {
            $this->splashLabel = '';
        }

        $done = 0;
        foreach ($this->splashTasks as $t) {
            if ($t['status'] === 'done') $done++;
        }
        $this->splashProgress = $done / max(1, count($this->splashTasks));
        $this->renderSplashFrame();
    }

    /**
     * Mark every remaining splash task as done. Use at the end of init so the
     * checklist shows all-green for the final hold-and-fade phase.
     */
    public function completeSplashTasks(): void
    {
        if (empty($this->splashTasks)) return;
        foreach ($this->splashTasks as $i => $t) {
            $this->splashTasks[$i] = ['label' => $t['label'], 'status' => 'done'];
        }
        $this->splashProgress = 1.0;
        $this->splashLabel = '';
        $this->renderSplashFrame();
    }

    public function run(): void
    {
        // Every windowed game gets its crashes into the log, listener or not.
        // Headless runs are tests and tools that keep their own handlers.
        if (!$this->headless) {
            CrashGuard::install();
        }
        $this->startLog();

        self::log('Window initializing...');
        $this->window->initialize($this->input);
        if (!$this->headless) {
            Runtime\Heartbeat::install($this->window->pollEvents(...));
        }
        self::log('Window initialized, framebuffer: ' . $this->window->getFramebufferWidth() . 'x' . $this->window->getFramebufferHeight());
        // Window icon before the first frame, so the taskbar never shows the default.
        if (!$this->headless && !$this->config->offscreen) {
            WindowIcon::apply($this->window, $this->config->windowIcon);
        }
        // Apply the saved display mode NOW — the window exists but no frame has
        // drawn yet, so the studio splash (and everything after) renders in the
        // player's chosen mode instead of briefly flashing windowed.
        self::applyDisplayMode($this->window, $this->config->displayMode);
        if ($this->window instanceof VioMainWindow) {
            self::log('VIO backend active: ' . vio_backend_name($this->window->getContext()));
        }

        // Games that ask for 'metal' / 'vulkan' get one event pump before the 3D renderer is
        // built, so AppKit has completed the window layout.
        if (!$this->headless && $this->config->is3D && in_array($this->config->renderBackend3D, ['vulkan', 'metal'], true)) {
            $this->window->pollEvents();
        }

        // Create GPU-backed renderers after window is initialized (need graphics context)
        if ($this->config->is3D && $this->window instanceof VioMainWindow) {
            $this->renderer3D = new VioRenderer3D(
                $this->window->getContext(),
                $this->window->getFramebufferWidth(),
                $this->window->getFramebufferHeight(),
                upscalerProbeCachePath: $this->config->shaderCachePath !== ''
                    ? $this->config->shaderCachePath . '/upscaler-probe.json'
                    : '',
            );
            // The loop opens the frame after renderer3D->beginFrame(): bind in frameOpened().
            $this->renderer3D->deferSceneTargetBind();
            // The adaptive stack only lowers the shading rate where the backend can apply it.
            \PHPolygon\Rendering\Quality\AdaptiveTierStack::setShadingRateAvailable($this->renderer3D->shadingRateAvailable());
        }

        if (!$this->headless && $this->config->is3D && $this->renderer3D !== null) {
            self::log('Renderer3D: ' . get_class($this->renderer3D));
        }

        // Apply persisted graphics settings to the live renderer + window
        // before the splash screen draws its first frame, so the first
        // visible frame already reflects the player's stored preferences.
        $this->graphics->applyToRenderer();
        if ($this->graphics->settings()->vsync !== $this->config->vsync) {
            // The swapchain was created with the config value; sync to
            // the persisted preference.
            $this->window->setVsync($this->graphics->settings()->vsync);
        }
        $this->applyRenderFpsCap($this->graphics->settings());
        $this->events->listen(\PHPolygon\Event\GraphicsSettingsChanged::class, function (\PHPolygon\Event\GraphicsSettingsChanged $event): void {
            $this->window->setVsync($event->current->vsync);
            $this->applyRenderFpsCap($event->current);
            $this->textures->applySettings($event->current);
            $this->syncSettingsToSystems($event->current);
        });
        $this->textures->applySettings($this->graphics->settings());

        // Reset adaptive controller's warm-up window when a scene loads -
        // the new scene's frame times should not be compared against the
        // old scene's history.
        $this->events->listen(\PHPolygon\Event\SceneLoaded::class, function () {
            $this->adaptiveQuality?->resetWarmup();
            $this->graphics->upscalerCutPoint();
        });

        // Create Renderer2D after window is initialized (needs the vio context)
        if ($this->window instanceof VioMainWindow) {
            $vioCtx = $this->window->getContext();

            $vioRenderer = new VioRenderer2D($vioCtx, $this->config->textMeasureCacheCap, $this->config->fontEmSize);
            $vioRenderer->applyEffectSettings($this->graphics->settings());
            $this->renderer2D = $vioRenderer;

            $vioTextures = new VioTextureManager($vioCtx, $this->config->assetsPath);
            $vioTextures->setRenderer($vioRenderer);
            $this->textures = $vioTextures;

            if ($this->renderer3D instanceof VioRenderer3D) {
                $this->renderer3D->setTextureManager($vioTextures);
            }

            $this->paintBootFrame();
        }

        self::log('Renderer2D: ' . get_class($this->renderer2D));

        $fontDir = $this->resolveEngineFontDir();
        self::log('Font dir: ' . ($fontDir ?? 'not found'));

        // When the splash is skipped, nothing else loads the engine fonts, so
        // renderer2D->drawText() would have no font and every HUD / text draw
        // would silently render nothing. Load them here. (The splash path loads
        // them itself, covering the TTF-parse stall behind the splash frame;
        // loadEngineFonts() is idempotent so the two paths never double-load.)
        if (!$this->headless && $this->config->skipSplash) {
            self::log('skipSplash: loading engine fonts up front');
            $this->loadEngineFonts();
        }

        $initFn = $this->onInit;
        if (!$this->headless && !$this->config->skipSplash) {
            // Engine fonts are needed by every renderer-driven splash phase:
            // the optional studio splash (StudioSplashInterface implementations
            // call $renderer2D->setFont(...) on Inter), the engine splash
            // ("Developed with PHPolygon" caption, task checklist, progress
            // label), the first-launch calibration overlay, and the F3 perf
            // HUD. Loading them once here keeps the splash phases unaware of
            // who else might paint text, and means a second renderer-driven
            // overlay added later doesn't need to remember to load its own.
            //
            // Each loadFont call pumps events between, so the WM ping stays
            // answered on slow GPUs even though no frame is rendered until
            // the first splash's fade-in loop below.
            $this->loadEngineFonts();

            if ($this->config->studioSplash !== null) {
                self::log('Showing studio splash...');
                $this->showStudioSplash($this->config->studioSplash);
                self::log('Studio splash done');
            }
            self::log('Showing splash screen...');
            $this->showSplashScreen($initFn);
            self::log('Splash screen done');
        } else {
            // No splash: the material hook still comes first, before anything warms the shaders.
            $this->runMaterialHook();
            if ($initFn !== null) {
                self::log('Running onInit callback...');
                $result = $initFn($this);
                if ($result instanceof \Generator) {
                    // Headless / skipSplash path: drain the generator without a
                    // splash. Each chunk still runs to completion; we just don't
                    // render between yields. Without this, generator-style onInits
                    // would be silently constructed-and-discarded.
                    while ($result->valid()) {
                        $result->next();
                    }
                }
                self::log('onInit callback done');
            }
        }

        // The splash path ran the warm-up inside showSplashScreen(); this is then a no-op.
        $this->runWarmup(false);

        // Now that game systems are registered, push the persisted Fieldtracing tier and
        // light budget into any Renderer3DSystem (runtime changes are handled by the listener).
        $this->syncSettingsToSystems($this->graphics->settings());
        // A render system the game adds later (in a boot sequence, with a scene) takes them too.
        $this->world->onSystemAdded(function (\PHPolygon\ECS\SystemInterface $system): void {
            if ($system instanceof \PHPolygon\System\Renderer3DSystem) {
                $system->applyGraphicsSettings($this->graphics->settings());
            }
        });

        // Hardware-aware targetFps ceiling: on known throttle-prone Macs
        // (e.g. 2018/2019 15" MBP i9) lower the calibration target so the
        // auto-tuner picks quality tiers that hold up under sustained load.
        // No-op when the hardware has no recommended ceiling, when a
        // thermalHint is already persisted, or when autoThermalManagement
        // is disabled.
        if ($this->config->autoThermalManagement && !$this->headless) {
            $ceiling = $this->hardware->targetFpsCeiling();
            if ($ceiling !== null) {
                $this->graphics->applyInitialCeiling($ceiling, $this->hardware->thermalProfile);
                if ($this->devLogger !== null) {
                    $this->devLogger->logMessage(sprintf(
                        'Hardware ceiling: targetFps capped at %.0f for profile %s',
                        $ceiling,
                        $this->hardware->thermalProfile->value,
                    ));
                }
            }
        }

        // First-launch graphics calibration: runs after onInit so games have
        // already registered their meshes, materials, and shaders. We only
        // run when no graphics.json exists (or the last run was discarded for
        // system load) - on subsequent launches the saved settings are simply
        // applied. With EngineConfig::$deferCalibration the game starts it
        // itself through runPendingCalibration().
        if (!$this->config->deferCalibration) {
            $this->runPendingCalibration();
        }

        if (!$this->scheduler->isBooted()) {
            $this->scheduler->boot();
            self::log('Scheduler booted');
        }
        $timelineFile = getenv('PHPOLYGON_TIMELINE_FILE');
        if (is_string($timelineFile) && $timelineFile !== '') {
            // Frame timeline for the measuring tools: PHPOLYGON_TIMELINE_FILE=<path> (analysis; raw events next to it),
            // PHPOLYGON_TIMELINE_FRAMES (default 120) and PHPOLYGON_TIMELINE_SKIP (warm-up frames, default 120).
            PerfProfiler::startTimeline((int) (getenv('PHPOLYGON_TIMELINE_FRAMES') ?: 120), (int) (getenv('PHPOLYGON_TIMELINE_SKIP') ?: 120));
            register_shutdown_function(static function () use ($timelineFile): void {
                PerfTimeline::write(PerfProfiler::stopTimeline(), $timelineFile);
            });
        }
        self::log('Entering game loop');
        $this->running = true;

        if ($this->frameSpikes !== null) {
            FrameSpikeRecorder::activate($this->frameSpikes);
            // A game that leaves through exit() or dies never reaches shutdown().
            register_shutdown_function($this->frameSpikes->finish(...));
        }

        $isPipelined = $this->scheduler instanceof ThreadScheduler
            && count($this->scheduler->getSubsystems()) > 0;

        if ($isPipelined) {
            $fixedDt = $this->gameLoop->getFixedDeltaTime();
            $this->gameLoop->runPipelined(
                prepareAndSend: function () use ($fixedDt) {
                    $this->frameSpikes?->beginUpdate();
                    $this->scheduler->sendAll($this->world, $fixedDt);
                },
                update: function (float $dt) {
                    PerfProfiler::begin('engine.update');
                    // Editor sync runs whether or not the simulation does, so a
                    // paused game can still be inspected and un-paused.
                    if ($this->shouldSimulate()) {
                        $this->animationTime += $dt;
                        $this->world->updateMainThread($dt);

                        if ($this->onUpdate !== null) {
                            ($this->onUpdate)($this, $dt);
                        }
                    }
                    $this->audio->update($dt);
                    $this->tickEditorSync($dt);
                    PerfProfiler::end();
                },
                render: function (float $interpolation) {
                    $this->frameSpikes?->enter(FrameSpikeRecorder::RENDER);
                    PerfProfiler::frameMark();
                    PerfProfiler::begin('engine.render');
                    $this->renderInterpolation = $interpolation;
                    $this->beginFrameStats();
                    $this->dispatchPausedFrame();

                    // Window has no drawable area (minimised / 0x0). Skip all
                    // render work — including the onRender user callback — but
                    // keep input + events pumping so the game resumes cleanly
                    // when the window is restored. See skipRenderFrame().
                    if ($this->isWindowMinimised()) {
                        $this->skipRenderFrame();
                        return;
                    }

                    // Sync viewport to framebuffer every frame — handles Retina HiDPI and window resize
                    if ($this->renderer3D !== null) {
                        $fbW = $this->window->getFramebufferWidth();
                        $fbH = $this->window->getFramebufferHeight();
                        if ($fbW > 0 && $fbH > 0) {
                            $this->renderer3D->setViewport(0, 0, $fbW, $fbH);
                        }
                    }

                    if ($this->renderer3D instanceof AnimationClockInterface) {
                        $this->renderer3D->setAnimationTime($this->animationTime);
                    }
                    if ($this->renderer2D instanceof AnimationClockInterface) {
                        $this->renderer2D->setAnimationTime($this->animationTime);
                    }
                    if ($this->renderer3D !== null) {
                        $this->renderer3D->beginFrame();
                    }
                    if ($this->input instanceof \PHPolygon\Runtime\VioInput) {
                        $this->input->snapshotScroll();
                    }
                    PerfProfiler::begin('render2d.frame');
                    PerfProfiler::begin('render2d.begin');
                    $this->renderer2D->beginFrame();
                    PerfProfiler::end();
                    if ($this->renderer3D instanceof VioRenderer3D) {
                        $this->renderer3D->frameOpened(); // the scene target, now that vio_begin() ran
                    }

                    $this->world->render();

                    if ($this->onRender !== null) {
                        PerfProfiler::begin('render2d.onRender');
                        ($this->onRender)($this, $interpolation);
                        PerfProfiler::end();
                    }

                    if ($this->renderer3D !== null) {
                        PerfProfiler::begin('render3d.flush');
                        $this->renderer3D->endFrame();
                        PerfProfiler::end();
                    }

                    if ($this->perfOverlay !== null) {
                        $this->perfOverlay->tickInput($this->input);
                        $this->perfOverlay->render($this->renderer2D);
                    }

                    // vio_end() lives in renderer2D->endFrame(): submit, GPU and vsync wait.
                    $this->frameSpikes?->enter(FrameSpikeRecorder::PRESENT);
                    $this->renderer2D->endFrame();
                    PerfProfiler::end();
                    $this->window->swapBuffers();
                    $this->frameSpikes?->enter(FrameSpikeRecorder::OTHER);

                    $this->input->endFrame();
                    $this->window->pollEvents();
                    $this->endFrameStats();
                    PerfProfiler::end();
                },
                recvAndApply: function () {
                    $this->scheduler->recvAll($this->world);
                    $this->world->updatePostThread($this->gameLoop->getFixedDeltaTime());
                    $this->frameSpikes?->enter(FrameSpikeRecorder::OTHER);
                },
                shouldStop: function (): bool {
                    return !$this->running || $this->window->shouldClose();
                },
            );
        } else {
            $this->gameLoop->run(
                update: function (float $dt) {
                    $this->frameSpikes?->beginUpdate();
                    PerfProfiler::begin('engine.update');
                    if ($this->shouldSimulate()) {
                        $this->animationTime += $dt;
                        $this->world->update($dt);

                        if ($this->onUpdate !== null) {
                            ($this->onUpdate)($this, $dt);
                        }
                    }
                    $this->audio->update($dt);
                    $this->tickEditorSync($dt);
                    PerfProfiler::end();
                    $this->frameSpikes?->enter(FrameSpikeRecorder::OTHER);
                },
                render: function (float $interpolation) {
                    $this->frameSpikes?->enter(FrameSpikeRecorder::RENDER);
                    PerfProfiler::frameMark();
                    PerfProfiler::begin('engine.render');
                    $this->renderInterpolation = $interpolation;
                    $this->beginFrameStats();
                    $this->dispatchPausedFrame();

                    // Window has no drawable area (minimised / 0x0). Skip all
                    // render work — including the onRender user callback — but
                    // keep input + events pumping so the game resumes cleanly
                    // when the window is restored. See skipRenderFrame().
                    if ($this->isWindowMinimised()) {
                        $this->skipRenderFrame();
                        return;
                    }

                    // Sync viewport to framebuffer every frame — handles Retina HiDPI and window resize
                    if ($this->renderer3D !== null) {
                        $fbW = $this->window->getFramebufferWidth();
                        $fbH = $this->window->getFramebufferHeight();
                        if ($fbW > 0 && $fbH > 0) {
                            $this->renderer3D->setViewport(0, 0, $fbW, $fbH);
                        }
                    }

                    if ($this->renderer3D instanceof AnimationClockInterface) {
                        $this->renderer3D->setAnimationTime($this->animationTime);
                    }
                    if ($this->renderer2D instanceof AnimationClockInterface) {
                        $this->renderer2D->setAnimationTime($this->animationTime);
                    }
                    if ($this->renderer3D !== null) {
                        $this->renderer3D->beginFrame();
                    }
                    if ($this->input instanceof \PHPolygon\Runtime\VioInput) {
                        $this->input->snapshotScroll();
                    }
                    PerfProfiler::begin('render2d.frame');
                    PerfProfiler::begin('render2d.begin');
                    $this->renderer2D->beginFrame();
                    PerfProfiler::end();
                    if ($this->renderer3D instanceof VioRenderer3D) {
                        $this->renderer3D->frameOpened(); // the scene target, now that vio_begin() ran
                    }

                    $this->world->render();

                    if ($this->onRender !== null) {
                        PerfProfiler::begin('render2d.onRender');
                        ($this->onRender)($this, $interpolation);
                        PerfProfiler::end();
                    }

                    if ($this->renderer3D !== null) {
                        PerfProfiler::begin('render3d.flush');
                        $this->renderer3D->endFrame();
                        PerfProfiler::end();
                    }

                    if ($this->perfOverlay !== null) {
                        $this->perfOverlay->tickInput($this->input);
                        $this->perfOverlay->render($this->renderer2D);
                    }

                    // vio_end() lives in renderer2D->endFrame(): submit, GPU and vsync wait.
                    $this->frameSpikes?->enter(FrameSpikeRecorder::PRESENT);
                    $this->renderer2D->endFrame();
                    PerfProfiler::end();
                    $this->window->swapBuffers();
                    $this->frameSpikes?->enter(FrameSpikeRecorder::OTHER);

                    $this->input->endFrame();
                    $this->window->pollEvents();
                    $this->endFrameStats();
                    PerfProfiler::end();
                },
                shouldStop: function (): bool {
                    return !$this->running || $this->window->shouldClose();
                },
            );
        }

        $this->shutdown();
    }

    public function stop(): void
    {
        $this->running = false;
    }

    /** Simulated seconds that drive the shader animation time (`u_time`). */
    public function animationTime(): float
    {
        return $this->animationTime;
    }

    /**
     * Rewind or pin the shader animation clock – screenshot tests call this
     * every frame to render identical water and vertex animation regardless
     * of how much wall time passed. The clock keeps counting from there.
     */
    public function setAnimationTime(float $seconds): void
    {
        $this->animationTime = $seconds;
    }

    /**
     * True when the window has no drawable area — i.e. it is minimised or
     * otherwise reports a 0×0 size (common when a fullscreen window loses
     * focus on a multi-monitor setup). Rendering against a 0×0 surface is
     * pointless and causes games to divide by a zero width/height in their
     * own layout/hit-test math, so the render frame is skipped entirely
     * while this holds.
     */
    private function isWindowMinimised(): bool
    {
        return $this->window->getWidth() <= 0 || $this->window->getHeight() <= 0;
    }

    /**
     * Frame body for a minimised / 0×0 window: skip every render call
     * (the onRender user callback, the 2D/3D begin/end-frame pair and the
     * buffer swap) but keep input edges and OS events flowing so the game
     * keeps ticking and resumes cleanly the moment the window is restored.
     */
    private function skipRenderFrame(): void
    {
        $this->frameSpikes?->skipFrame();
        $this->input->endFrame();
        $this->window->pollEvents();
        $this->endFrameStats();
        PerfProfiler::end(); // closes the 'engine.render' section
    }

    /**
     * The game log for this run: writer (its own thread for a windowed game
     * on a PHP with ext-parallel), the automatic hooks, trace mode. A
     * windowed game also gets its PHP warnings into the log.
     */
    private function startLog(): void
    {
        Log::start(
            thread: $this->config->logThread ?? !$this->headless,
            trace: $this->config->logTrace ?? ($this->devLogger !== null || Log::traceRequested()),
        );
        if (!$this->headless) {
            Log::installErrorHandler();
            if ($this->config->logGamepads) {
                Log::watchGamepads(\PHPolygon\Log\GamepadEdgeLog::vio());
            }
        }
    }

    private function createFrameSpikeRecorder(): ?FrameSpikeRecorder
    {
        $configured = $this->config->frameSpikes;
        if ($configured === false || ($configured === null && ($this->headless || $this->config->offscreen))) {
            return null;
        }
        $recorder = $configured ?? new FrameSpikeRecorder();
        if (!$recorder->hasSink()) {
            $recorder->setSink(self::log(...));
        }
        // Trails the CPU by a frame or two, but tells a GPU stall from a vsync wait.
        $recorder->addContext(function (): array {
            $gpu = $this->renderer3D instanceof VioRenderer3D ? $this->renderer3D->gpuFrameTimeMs() : -1.0;
            return $gpu >= 0.0 ? ['gpu_ms' => round($gpu, 2)] : [];
        });
        return $recorder;
    }

    /**
     * Render work per frame in milliseconds, newest last – the same data as
     * {@see $frameTimesMs}, under the name that says what it measures.
     *
     * @return list<float>
     */
    public function renderTimesMs(): array
    {
        return $this->frameTimesMs;
    }

    /**
     * The last whole frame intervals in milliseconds, oldest first (at most 60),
     * loop top to loop top: update ticks, render, present, events and the FPS-cap
     * wait of each frame. The first sample is the loop's own start-up (nearly
     * zero), a blocking load inside a frame is one long interval (raw, not
     * clamped), work before run() is in none. See {@see GameLoop::frameIntervalsMs()}.
     *
     * @return list<float>
     */
    public function frameIntervalsMs(): array
    {
        return $this->gameLoop->frameIntervalsMs();
    }

    /**
     * The frame that ended at the latest loop top, in milliseconds (0.0 before
     * the first iteration). Inside onUpdate/onRender that is the previous frame,
     * not the running one.
     */
    public function lastFrameIntervalMs(): float
    {
        return $this->gameLoop->lastFrameIntervalMs();
    }

    private function beginFrameStats(): void
    {
        $this->lastFrameStartNs = (int) hrtime(true);
    }

    private function endFrameStats(): void
    {
        if ($this->lastFrameStartNs === 0) {
            return;
        }

        $elapsedMs = ((int) hrtime(true) - $this->lastFrameStartNs) / 1_000_000.0;
        $this->frameTimesMs[] = $elapsedMs;
        if (count($this->frameTimesMs) > self::FRAME_HISTORY) {
            \array_shift($this->frameTimesMs);
        }

        $this->lastGcDelta = PerfProfiler::gcDelta();

        // Run thermal monitoring first so any targetFps adjustment is in
        // place before the adaptive quality controller evaluates against
        // the new budget. No-op when autoThermalManagement is disabled.
        $this->thermalMonitor?->tick($elapsedMs);

        // Drive the adaptive quality controller. It is a no-op unless the
        // player has switched to QualityMode::Adaptive.
        $this->adaptiveQuality?->tick($elapsedMs);

        // Re-apply the render cap each frame so a real thermal throttle — or its
        // recovery — takes effect even when targetFps itself didn't move (e.g.
        // the frametime guard had already lowered it). Cheap: a few comparisons
        // + a setFpsCap. Only runs when thermal management is active.
        if ($this->thermalMonitor !== null) {
            $this->applyRenderFpsCap($this->graphics->settings());
        }

        if ($this->devLogger !== null && $this->thermalMonitor !== null) {
            $frametimeSource = self::findFrametimeSource($this->thermalMonitor->sources());
            if ($frametimeSource !== null && $frametimeSource->sampleCount() >= 60) {
                $p95 = $frametimeSource->lastP95Ms();
                $target = $this->graphics->settings()->targetFps;
                $budget = 1000.0 / max(1.0, $target);
                $this->devLogger->logFrameTime($p95, $budget, $target);
            }
        }
    }

    /**
     * Inspect $_SERVER['argv'] for the engine's dev CLI flags. Mirrors the
     * detection in PharBuilder::generateStub so direct `php game.php` runs
     * get the same behaviour as packaged builds.
     *
     * @return array{dev: bool, monitor: bool}
     */
    private static function detectCliDevFlags(): array
    {
        $argv = $_SERVER['argv'] ?? [];
        if (!is_array($argv)) {
            return ['dev' => false, 'monitor' => false];
        }
        $dev = false;
        $monitor = false;
        foreach ($argv as $arg) {
            if (!is_string($arg)) {
                continue;
            }
            if ($arg === '--dev') {
                $dev = true;
            } elseif ($arg === '--dev-monitor' || $arg === '--dev=monitor') {
                $dev = true;
                $monitor = true;
            }
        }
        return ['dev' => $dev, 'monitor' => $monitor];
    }

    /**
     * @param list<\PHPolygon\Rendering\Quality\ThermalSourceInterface> $sources
     */
    private static function findFrametimeSource(array $sources): ?\PHPolygon\Rendering\Quality\ThermalSourceFrametime
    {
        foreach ($sources as $src) {
            if ($src instanceof \PHPolygon\Rendering\Quality\ThermalSourceFrametime) {
                return $src;
            }
        }
        return null;
    }

    public function getConfig(): EngineConfig
    {
        return $this->config;
    }

    /**
     * Resolve the engine font directory. When running inside a PHAR,
     * fonts are extracted to the filesystem because php-vio (C library)
     * cannot read phar:// stream paths.
     */
    private function resolveEngineFontDir(): ?string
    {
        $pharDir = __DIR__ . '/../resources/fonts';

        // Development mode: fonts are directly on the filesystem
        if (!str_starts_with($pharDir, 'phar://')) {
            return is_dir($pharDir) ? $pharDir : null;
        }

        // PHAR mode: extract fonts to the resource directory on disk
        if (!defined('PHPOLYGON_PATH_RESOURCES')) {
            return null;
        }

        /** @var string $resourcesDir */
        $resourcesDir = PHPOLYGON_PATH_RESOURCES;

        $targetDir = $resourcesDir . DIRECTORY_SEPARATOR . 'fonts';

        // Extract engine fonts if not already present
        if (!is_dir($targetDir . DIRECTORY_SEPARATOR . 'noto-sans-cjk') && is_dir($pharDir)) {
            if (!is_dir($targetDir)) {
                @mkdir($targetDir, 0755, true);
            }
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($pharDir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST
            );
            $pharDirLen = strlen($pharDir);
            /** @var \SplFileInfo $item */
            foreach ($iterator as $item) {
                $relPath = substr($item->getPathname(), $pharDirLen + 1);
                $targetPath = $targetDir . DIRECTORY_SEPARATOR . $relPath;
                if ($item->isDir()) {
                    if (!is_dir($targetPath)) {
                        @mkdir($targetPath, 0755, true);
                    }
                } elseif (!file_exists($targetPath)) {
                    if (!is_dir(dirname($targetPath))) {
                        @mkdir(dirname($targetPath), 0755, true);
                    }
                    copy($item->getPathname(), $targetPath);
                }
            }
        }

        return is_dir($targetDir) ? $targetDir : null;
    }

    /**
     * Build the programs of the registered materials one step at a time, so a game's own boot
     * can show progress and keep the window answering. Call it after the materials are
     * registered and drive the generator once per frame:
     * `foreach ($engine->warmMaterialPrograms() as $step) { paint($step->label(), $step->fraction()); }`.
     * Window events are pumped after each step. Afterwards the first real frame has no
     * program to compile for these materials. Yields nothing on a headless engine or without
     * the Vio 3D renderer; see {@see VioRenderer3D::warmMaterialPrograms()}.
     *
     * With $surfaceCut the programs of a running surface cut are built too.
     *
     * @return \Generator<int, MaterialWarmStep, mixed, int>
     */
    public function warmMaterialPrograms(bool $surfaceCut = false): \Generator
    {
        $renderer = $this->renderer3D;
        if ($this->headless || !$renderer instanceof VioRenderer3D) {
            return 0;
        }
        $steps = $renderer->warmMaterialPrograms($surfaceCut);
        foreach ($steps as $step) {
            $this->window->pollEvents();
            yield $step;
        }
        return $steps->getReturn();
    }

    /**
     * Run the first frame of the scene that is loaded now once, unseen, behind a loading screen: the visibility
     * structure of the scene (index of every entity, first classification) and the Vio 3D renderer's shadow pass
     * (shadow map targets, caster uploads, pipelines) are built here instead of inside the first visible frame.
     * Call it after the scene is built and after {@see warmMaterialPrograms()}, from the update step or a
     * loading step, never from inside a render callback (no frame may be open). A no-op that returns false
     * headless, without the Vio 3D renderer, without a {@see \PHPolygon\System\Renderer3DSystem}, while
     * {@see deferProgramRefresh()} is set, or when the renderer had nothing to draw; true when the frame ran.
     *
     * What it does: every system's `render()` runs once (so the camera and the scene's own render systems produce
     * their commands), with the 2D renderer redirected into a private target ({@see warmRender()}) and the 3D system
     * handing its list to {@see VioRenderer3D::warmScene()} instead of presenting it. Nothing reaches the screen
     * (the dry-run frame is opened without a present), the animation clock is put back, and a {@see \PHPolygon\System\Camera3DSystem}
     * keeps its cut detector, so the first real frame still reports the camera cut. Systems whose `render()` has effects
     * beyond drawing (spawning, counters) see one extra call, so a game that has such systems calls it before they matter
     * or skips it. Only the dry run's own frame is warmed: the colour path of the real window (offscreen scene target,
     * post chain, temporal passes) is built by the first real frame as before.
     */
    public function warmFirstFrame(): bool
    {
        $renderer = $this->renderer3D;
        if ($this->headless || !$renderer instanceof VioRenderer3D || $renderer->programRefreshDeferred()) {
            return false;
        }
        $systems = [];
        $cameras = [];
        foreach ($this->world->getSystems() as $system) {
            if ($system instanceof \PHPolygon\System\Renderer3DSystem) {
                $systems[] = $system;
            } elseif ($system instanceof \PHPolygon\System\Camera3DSystem) {
                $cameras[] = $system;
            }
        }
        if ($systems === []) {
            return false;
        }
        foreach ($cameras as $camera) {
            $camera->beginDryRun();
        }
        foreach ($systems as $system) {
            $system->beginDryRun();
        }
        $ran = false;
        try {
            $this->warmRender(function (): void {
                $this->renderer2D->beginFrame();
                try {
                    $this->world->render();
                } finally {
                    $this->renderer2D->endFrame();
                }
            });
        } finally {
            foreach ($systems as $system) {
                $ran = $system->finishDryRun() || $ran;
            }
            foreach ($cameras as $camera) {
                $camera->endDryRun();
            }
        }

        return $ran;
    }

    /**
     * Frame option "no program refresh": while true, the 3D renderer's frames do not finish the pending material
     * program rebuild in beginFrame(), so a game can render boot-screen frames between the steps of
     * {@see warmMaterialPrograms()} without the first of them blocking for the whole rebuild. Set it back to false
     * (or finish the warm) to see 3D meshes again: until then the 3D renderer draws nothing. No-op without the Vio 3D renderer. See
     * {@see VioRenderer3D::deferProgramRefresh()}.
     */
    public function deferProgramRefresh(bool $defer): void
    {
        if ($this->renderer3D instanceof VioRenderer3D) {
            $this->renderer3D->deferProgramRefresh($defer);
        }
    }

    /**
     * Run a render-style callback into a private off-screen target that is
     * never presented to the screen. Intended for splash-phase warm-up work
     * (font atlas pre-rasterisation, sprite texture uploads) where the game
     * wants real `Renderer2D::beginFrame()`/`endFrame()` semantics — including
     * glyph rasterisation and texture upload — without the warm pixels ever
     * appearing on the swapchain.
     *
     * Contract:
     *  - The active `Renderer2D` is switched into off-screen mode for the
     *    duration of the callback. Calls to `beginFrame()`/`endFrame()` inside
     *    `$renderFn` route into a private target sized to the current
     *    framebuffer.
     *  - The off-screen target is released (GC drops the underlying
     *    `VioRenderTarget`) before this method returns, so the next real
     *    frame is unaffected.
     *  - Safe to call repeatedly — every call allocates and releases its own
     *    target.
     *  - Safe to call from inside a generator-based `onInit` (the
     *    cooperative init pattern). The callback runs synchronously within
     *    the current chunk; no `yield` is required.
     *  - On renderers without offscreen support (`NullRenderer2D`, GD test
     *    renderer) the callback still runs so glyph paths are exercised, but
     *    the offscreen redirect is a no-op.
     *
     * @param callable $renderFn fn(): void — draws one or more frames using
     *                            `$engine->renderer2D->beginFrame()/endFrame()`.
     *                            Return value is ignored.
     */
    public function warmRender(callable $renderFn): void
    {
        // Size the offscreen target to match the current framebuffer so glyph
        // atlases warmed here are the same resolution the swapchain will use.
        // Window may not be initialised yet in some test paths; fall back to
        // the renderer's logical size in that case.
        $fbW = $this->window->getFramebufferWidth();
        $fbH = $this->window->getFramebufferHeight();
        if ($fbW <= 0 || $fbH <= 0) {
            $fbW = max(1, $this->renderer2D->getWidth());
            $fbH = max(1, $this->renderer2D->getHeight());
        }

        // Flip the renderer into offscreen-redirect mode. On vio, subsequent
        // beginFrame()/endFrame() calls inside $renderFn route into a private
        // VioRenderTarget that is released in endOffscreenFrame(). On other
        // backends this is a no-op and the callback renders against the
        // default surface (no effect headless).
        $renderer = $this->renderer2D;
        $renderer->beginOffscreenFrame($fbW, $fbH);

        try {
            $renderFn();
        } finally {
            $renderer->endOffscreenFrame();
        }
    }

    /**
     * Render a single test frame with an optional input modifier callback.
     * Designed for VRT and interaction tests — handles beginFrame/endFrame/input lifecycle.
     *
     * @param callable      $draw          fn(Engine): void — draw the frame
     * @param callable|null $inputModifier fn(InputInterface): void — inject input events before rendering
     */
    public function renderTestFrame(callable $draw, ?callable $inputModifier = null): void
    {
        if ($inputModifier !== null) {
            $inputModifier($this->input);
        }

        $this->renderer2D->beginFrame();
        $draw($this);
        $this->renderer2D->endFrame();

        $this->input->endFrame();
    }

    /**
     * Render multiple test frames in sequence with per-frame input control.
     * Each frame: apply input → render → advance input state.
     *
     * @param int      $count         Number of frames to render
     * @param callable $draw          fn(Engine, int $frameIndex): void
     * @param callable $inputModifier fn(InputInterface, int $frameIndex): void
     */
    public function renderTestFrames(int $count, callable $draw, callable $inputModifier): void
    {
        for ($i = 0; $i < $count; $i++) {
            $inputModifier($this->input, $i);

            $this->renderer2D->beginFrame();
            $draw($this, $i);
            $this->renderer2D->endFrame();

            $this->input->endFrame();
        }
    }

    /**
     * Paint a single black frame immediately after the renderer exists, before
     * the engine spends seconds loading fonts. Without this, the freshly
     * mapped window sits unanswered while font I/O blocks the main thread —
     * and Linux compositors (Mutter/KWin) pop "not responding" before the
     * splash screen has had a chance to draw its first frame.
     *
     * One swapBuffers + pollEvents is enough: the WM ping is answered, the
     * window has a defined initial pixel state, and any cost on slow GPUs is
     * negligible compared to the loadFont cascade that follows.
     */
    private function paintBootFrame(): void
    {
        $this->renderer2D->beginFrame();
        $this->renderer2D->clear(new Color(0.0, 0.0, 0.0));
        $this->renderer2D->endFrame();
        $this->window->swapBuffers();
        $this->window->pollEvents();
    }

    /**
     * Load the engine's bundled fonts (Inter + Noto Sans CJK fallbacks) into
     * the freshly-created renderer. Calls pollEvents() between fonts so the
     * window stays responsive on slow GPUs (Intel HD 3000 + Mesa): each
     * loadFont can stall for hundreds of ms while the TTF is parsed and the
     * first glyph atlas is allocated; the CJK fonts in particular are 5-10 MB
     * each. Without inter-font pumping a cold cache can push the cumulative
     * stall over the WM's _NET_WM_PING budget.
     */
    /**
     * Apply the render FPS cap. The effective cap is the most restrictive of:
     *
     *   1. The player's explicit `fpsCap` (30 / 60 / 120 / 144), when > 0.
     *   2. The engine's `targetFps` - the soft target the AdaptiveQualityController
     *      and ThermalMonitor steer towards. When the monitor lowers targetFps in
     *      response to thermal pressure, the render rate drops with it; we don't
     *      want to keep burning frames the user can't see.
     *   3. The fixed `targetTickRate`. Rendering faster than the world updates
     *      only re-presents stale (D3D12 flip-model) backbuffers, which flickers
     *      during movement. Games that add render interpolation can opt into
     *      higher rates by setting an explicit `fpsCap`.
     */
    /**
     * Push the graphics settings a Renderer3DSystem acts on into every registered one: the
     * Fieldtracing tier (it emits a matching SetFieldtracing command each frame; the 3D
     * backends are the authority and read GraphicsSettings::$fieldtracing directly too) and the
     * per-kind local-light budget (GraphicsSettings::$pointLightBudget and its siblings, which only
     * the system can apply). A no-op for 2D-only games (no Renderer3DSystem present). A system
     * added after startup takes the settings when it is added, see run().
     */
    private function syncSettingsToSystems(\PHPolygon\Rendering\GraphicsSettings $settings): void
    {
        foreach ($this->world->getSystems() as $system) {
            if ($system instanceof \PHPolygon\System\Renderer3DSystem) {
                $system->applyGraphicsSettings($settings);
            }
        }
    }

    /**
     * Apply the configured initial display mode to the window. Called during
     * run() right after the window is initialized and before the studio splash
     * draws, so the very first visible frame (the studio splash) is already in
     * the player's chosen mode instead of flashing windowed first.
     *
     * The window is created windowed, so only fullscreen/borderless need an
     * action; an unknown value is treated as windowed and never throws — a
     * corrupted setting must not break engine startup.
     */
    private static function applyDisplayMode(Window $window, string $mode): void
    {
        if ($mode === 'fullscreen') {
            $window->setFullscreen();
        } elseif ($mode === 'borderless') {
            $window->setBorderless();
        }
    }

    private function applyRenderFpsCap(\PHPolygon\Rendering\GraphicsSettings $settings): void
    {
        if ($settings->fpsCap > 0) {
            $cap = (float) $settings->fpsCap;
        } else {
            // fpsCap == 0 means UNCAPPED. Do NOT clamp the render rate to the sim
            // tick rate: with fixed-timestep + interpolation the render SHOULD run
            // faster than the sim ticks (interpolation smooths between them), so a
            // 30 Hz sim must still allow 60+ fps rendering. (targetFps drives
            // adaptive quality, not a hard render ceiling.)
            $cap = 0.0;
        }
        // Real hardware thermal throttle: under genuine heat (a real OS/GPU
        // sensor, NOT the frametime guard) drop the render rate below the
        // player's cap so the device can cool down — restored on recovery.
        $thermalCeiling = $this->realThermalFpsCeiling();
        if ($thermalCeiling > 0.0 && ($cap <= 0.0 || $thermalCeiling < $cap)) {
            $cap = $thermalCeiling;
        }
        $this->gameLoop->setFpsCap($cap > 0.0 ? (int) round(max(1.0, $cap)) : 0);
    }

    /**
     * Render-rate ceiling imposed by a REAL hardware thermal sensor under
     * genuine heat (Serious / Critical). The frametime guard is deliberately
     * excluded: it fires on any slow frame — not actual heat — so it must never
     * pin the player's chosen FPS (it adapts quality instead). 0.0 = no cap.
     */
    private function realThermalFpsCeiling(): float
    {
        if ($this->thermalMonitor === null) {
            return 0.0;
        }
        foreach ($this->thermalMonitor->sources() as $source) {
            if (!$source instanceof ThermalSourceOs) {
                continue;
            }
            return match ($source->lastState()) {
                \PHPolygon\Runtime\ThermalState::Critical => 30.0,
                \PHPolygon\Runtime\ThermalState::Serious  => 45.0,
                default                                   => 0.0,
            };
        }
        return 0.0;
    }

    private function loadEngineFonts(): void
    {
        // Idempotent: the splash path and the run()-boot path both ask for the
        // fonts, but the TTF parse + atlas warm-up must only happen once.
        if ($this->fontsLoaded) return;

        $fontDir = $this->resolveEngineFontDir();
        if ($fontDir === null || !is_dir($fontDir)) return;

        $this->renderer2D->loadFont('regular',  $fontDir . DIRECTORY_SEPARATOR . 'Inter-Regular.ttf');
        $this->window->pollEvents();
        $this->renderer2D->setFont('regular');
        // Mark as loaded the moment 'regular' is registered and selected: that
        // is the minimum a HUD needs to render. If 'semibold' or the CJK fonts
        // throw further down (bad TTF, vio OOM during atlas build), a later
        // retry must not re-register 'regular' a second time.
        $this->fontsLoaded = true;

        $this->renderer2D->loadFont('semibold', $fontDir . DIRECTORY_SEPARATOR . 'Inter-SemiBold.ttf');
        $this->window->pollEvents();

        // CJK fonts: registered here (cheap - vio just stores the path) but
        // the *chain* (addFallbackFont) is set up later by
        // addEngineFontFallbacks() so the very first splash drawText only
        // parses Inter (~300 KB) instead of also parsing NotoSansSC (8 MB)
        // + NotoSansKR (5 MB) - that lazy parse on the first chain-using
        // drawText cost 2.6 s on the splash's first visible frame.
        $cjkDir = $fontDir . DIRECTORY_SEPARATOR . 'noto-sans-cjk';
        if (!is_dir($cjkDir)) return;

        $cjkFaces = [
            'noto-sans-sc' => 'NotoSansSC-Regular.otf',
            'noto-sans-tc' => 'NotoSansTC-Regular.otf',
            'noto-sans-jp' => 'NotoSansJP-Regular.otf',
            'noto-sans-kr' => 'NotoSansKR-Regular.otf',
        ];
        foreach ($cjkFaces as $faceId => $file) {
            $path = $cjkDir . DIRECTORY_SEPARATOR . $file;
            if (!is_file($path)) {
                continue;
            }
            $this->renderer2D->loadFont($faceId, $path);
            $this->window->pollEvents();
        }

        // Arabic + Thai (small static Regulars) — register the names so a game
        // can chain them as fallbacks. Cheap enough to load inline; unlike CJK
        // there is no multi-MB parse to defer.
        $arabicFont = $fontDir . DIRECTORY_SEPARATOR . 'noto-sans-arabic'
            . DIRECTORY_SEPARATOR . 'NotoSansArabic-Regular.ttf';
        if (is_file($arabicFont)) {
            $this->renderer2D->loadFont('noto-sans-arabic', $arabicFont);
            $this->window->pollEvents();
        }
        $thaiFont = $fontDir . DIRECTORY_SEPARATOR . 'noto-sans-thai'
            . DIRECTORY_SEPARATOR . 'NotoSansThai-Regular.ttf';
        if (is_file($thaiFont)) {
            $this->renderer2D->loadFont('noto-sans-thai', $thaiFont);
            $this->window->pollEvents();
        }
    }

    /**
     * The stretch of the splash bar the material warm-up fills, from where the bar stands. With
     * warm-up tasks still to run it ends at 0.90, so their progress has the rest up to 0.98.
     *
     * @return array{float, float} from, to
     */
    private static function materialWarmRange(float $progress, bool $tasksRemain): array
    {
        $from = min(0.97, max(0.5, $progress));

        return [$from, max($from, $tasksRemain ? 0.90 : 0.98)];
    }

    /**
     * Run the registered warm-up tasks, once, after onInit. With nothing registered
     * (or all of it done already, e.g. by the game's own screen) this does not
     * touch the splash, the log or the clock.
     *
     * @param bool $onSplash draw splash frames between slices; false = no splash
     *     (skipSplash, or no onInit to run behind it): events are pumped, no frame
     *     is drawn, and headless runs the work to its end at once
     */
    private function runWarmup(bool $onSplash): void
    {
        $runner = $this->warmup;
        if ($runner->finished()) {
            return;
        }
        if (!$this->config->warmupEnabled || self::warmupDisabledByEnv()) {
            self::log('warmup: disabled, ' . count($runner->results()) . ' task(s) not run');
            $runner->cancel('warm-up disabled');
            return;
        }
        if ($this->headless) {
            $runner->drain();
            return;
        }

        $budget = max(0.0, $this->config->warmupFrameBudget);
        $from = $this->splashProgress;
        $to = max($from, 0.98);
        while ($runner->step($budget)) {
            if ($this->window->shouldClose()) {
                $runner->cancel('window closed');
                return;
            }
            if ($onSplash) {
                $this->splashProgress = $from + ($to - $from) * $runner->fraction();
                $this->splashLabel = $this->warmupLabel($runner->labelKey());
                $this->renderSplashFrame();
            } else {
                $this->window->pollEvents();
            }
        }
        if ($onSplash) {
            $this->splashProgress = $to;
        }
    }

    private function warmupLabel(?string $key): string
    {
        $resolver = $this->config->warmupLabelResolver;
        if ($key === null || $resolver === null) {
            return 'Warming up';
        }
        try {
            $text = $resolver($key);
        } catch (\Throwable) {
            return 'Warming up';
        }
        return $text !== '' ? $text : 'Warming up';
    }

    private static function warmupDisabledByEnv(): bool
    {
        $env = getenv('PHPOLYGON_WARMUP');
        return is_string($env) && in_array(strtolower(trim($env)), ['0', 'off', 'false', 'no'], true);
    }

    /**
     * @param callable|null $initFn  Game init callback to run during the splash screen.
     *                               Executed after the first frame is visible, so the
     *                               splash stays on screen while the game loads.
     */
    private function showSplashScreen(?callable $initFn = null): void
    {
        $duration = $this->config->splashDuration;

        // Try to load the engine logo
        $logoPath = __DIR__ . '/../resources/branding/logo.png';
        if (!str_starts_with($logoPath, 'phar://') && file_exists($logoPath)) {
            $this->splashLogo = $this->textures->load('_engine_splash_logo', $logoPath);
        } elseif (defined('PHPOLYGON_PATH_RESOURCES')) {
            /** @var string $resDir */
            $resDir = PHPOLYGON_PATH_RESOURCES;
            $pharLogo = $resDir . DIRECTORY_SEPARATOR . 'branding' . DIRECTORY_SEPARATOR . 'logo.png';
            if (file_exists($pharLogo)) {
                $this->splashLogo = $this->textures->load('_engine_splash_logo', $pharLogo);
            }
        }

        $this->splashRendererInfo = $this->buildRendererInfo();

        // Engine init phase: show "Init Engine" progress. Where the shader
        // phase begins, so the bar never runs backwards into it.
        $this->splashProgress = self::SPLASH_SHADERS_FROM;
        $this->splashLabel = 'Init Engine';

        $this->splashFadeAlpha = 1.0;

        // Engine fonts are loaded once in Engine::run() before any splash
        // phase begins (studio + engine), so we don't reload here.

        // Phase 1: Fade in. Engine fonts intentionally have no CJK fallback
        // chain - vio's drawTextWithChain iterates every fallback on every
        // draw to compute max width, which lazy-parses NotoSansSC (8 MB) +
        // NotoSansKR (5 MB) on first chain traversal. Adding the chain even
        // after the first visible frame just deferred that 3 s cost onto
        // frame #2, breaking the fade-in animation.
        //
        // Engine-rendered splash text is always Latin (logo caption, renderer
        // info string). Game-supplied setSplashTasks() labels render glyphs
        // the primary font has; missing chars render as .notdef. Games whose
        // splash needs CJK can call $engine->renderer2D->addFallbackFont()
        // themselves after the splash exits, or pass ASCII task labels.
        $fadeIn = 0.4;
        $fadeInStart = microtime(true);
        while (!$this->window->shouldClose()) {
            $elapsed = microtime(true) - $fadeInStart;
            $this->splashFadeAlpha = min(1.0, (float) ($elapsed / $fadeIn));
            $this->renderSplashFrame();
            $this->stepSplashWork();
            if ($elapsed >= $fadeIn) {
                break;
            }
        }

        // Warm the 3D shaders behind the splash. Their compilation is a
        // multi-second synchronous cost that used to run in the VioRenderer3D
        // constructor — i.e. before the very first splash frame, so the window
        // sat blank for several seconds on launch. Deferring it here means the
        // studio + engine splash are already on screen while the driver
        // compiles. renderSplashFrame() paints the current (compiling) label so
        // the last presented frame is the branded splash, not a blank buffer.
        $this->runMaterialHook();
        if (!$this->headless && $this->config->compileShadersOnSplash && $this->renderer3D instanceof VioRenderer3D) {
            // Hold the narrowed type in a local: renderSplashFrame() below is a
            // method call, after which PHPStan can no longer assume the
            // $this->renderer3D property is still a VioRenderer3D.
            $renderer3D = $this->renderer3D;
            $this->splashFadeAlpha = 1.0;
            $this->splashProgress = self::SPLASH_SHADERS_FROM;
            $this->splashLabel = 'Compiling shaders';
            $this->renderSplashFrame();
            // One splash frame per compiled program, but never more often than
            // SPLASH_SHADER_FRAME_INTERVAL: from a warm shader cache the programs
            // arrive within milliseconds, and a presented frame each would cost
            // more than the compile. The last step is always shown.
            $lastFrame = microtime(true);
            $renderer3D->warmShaders(function (int $done, int $total) use (&$lastFrame): void {
                $this->splashProgress = ShaderWarmProgress::fraction($done, $total, self::SPLASH_SHADERS_FROM, self::SPLASH_SHADERS_TO);
                $this->splashLabel = ShaderWarmProgress::label('Compiling shaders', $done, $total);
                $now = microtime(true);
                if ($this->window->shouldClose() || ($done < $total && $now - $lastFrame < self::SPLASH_SHADER_FRAME_INTERVAL)) {
                    return;
                }
                $lastFrame = $now;
                $this->renderSplashFrame();
            });
            // A selected upscaler that initialises for seconds does it here too,
            // not in the first game frame. Nothing runs for any other selection.
            if ($renderer3D->upscalerProbeDue()) {
                $this->splashLabel = 'Preparing upscaler';
                $this->renderSplashFrame();
                $renderer3D->settleUpscalerProbes();
            }
        }

        // Phase 2: Run game init with splash fully visible
        if (!$this->window->shouldClose() && $initFn !== null) {
            $this->splashFadeAlpha = 1.0;
            $this->splashProgress = 0.5;
            $this->splashLabel = 'Init Game';
            $this->renderSplashFrame();

            self::log('Running onInit during splash...');
            $result = $initFn($this);
            if ($result instanceof \Generator) {
                while ($result->valid()) {
                    if ($this->window->shouldClose()) break;
                    $this->renderSplashFrame();
                    $result->next();
                }
            }
            self::log('onInit done');

            // Materials the game registered in onInit: build their programs here, one per
            // splash frame, instead of in one blocking frame after the splash.
            if (!$this->window->shouldClose() && !$this->headless && $this->config->compileShadersOnSplash && $this->renderer3D instanceof VioRenderer3D) {
                $this->splashLabel = 'Compiling materials';
                $this->renderSplashFrame();
                $lastFrame = microtime(true);
                [$from, $to] = self::materialWarmRange($this->splashProgress, !$this->warmup->finished());
                foreach ($this->warmMaterialPrograms() as $step) {
                    $this->splashProgress = $step->fraction($from, $to);
                    $this->splashLabel = $step->label();
                    $now = microtime(true);
                    if ($this->window->shouldClose()) {
                        break;
                    }
                    if ($step->done >= $step->total || $now - $lastFrame >= self::SPLASH_SHADER_FRAME_INTERVAL) {
                        $lastFrame = $now;
                        $this->renderSplashFrame();
                    }
                }
            }

            $this->runWarmup(true);

            $this->splashProgress = 0.98;
            $this->splashLabel = 'Starting...';
            $this->renderSplashFrame();

            $this->scheduler->boot();
            self::log('Scheduler booted during splash');

            $this->splashProgress = 1.0;
            $this->splashLabel = '';
        }

        // Phase 2: Hold + fade out
        $fadeOut = 0.5;
        $holdStart = microtime(true);
        while (!$this->window->shouldClose()) {
            $elapsed = microtime(true) - $holdStart;
            if ($elapsed >= $duration) {
                break;
            }

            if ($elapsed > $duration - $fadeOut) {
                $this->splashFadeAlpha = max(0.0, (float) (($duration - $elapsed) / $fadeOut));
            } else {
                $this->splashFadeAlpha = 1.0;
            }

            $this->renderSplashFrame();
            $this->stepSplashWork();
        }

        // Clean up
        $this->textures->unload('_engine_splash_logo');
        $this->splashLogo = null;
        $this->splashRendererInfo = '';
    }

    /**
     * Render an optional studio-branding splash before the engine splash.
     *
     * The engine drives the frame lifecycle (begin/clear/swap/poll) and
     * the skip-input handling; the StudioSplashInterface implementation
     * only paints into the active frame. Ends when the splash reports
     * `getDuration()` has elapsed, when the window is requested to close,
     * or when the user hits ESC / Enter / Space / left-click while the
     * splash reports `isSkippable()` as true.
     *
     * Mirrors the lifecycle of `showSplashScreen()` so the two splashes
     * feel identical to the player - same poll/swap cadence, same input
     * handling, same window-close response. We do NOT call onInit during
     * this phase: it stays on `showSplashScreen()` so games keep using
     * the engine's task-checklist progress UI for actual init work.
     */
    private function showStudioSplash(StudioSplashInterface $splash): void
    {
        $duration = max(0.0, $splash->getDuration());
        if ($duration <= 0.0) {
            return;
        }

        $black = new Color(0.0, 0.0, 0.0);
        $start = microtime(true);

        // Drop any input edges that fired during loadEngineFonts() (each
        // loadFont pumps events). Without this a player who hits ESC while
        // the window opens would skip the splash before isSkippable() ever
        // gets a chance to gate it.
        $this->input->clearKeyEdges();

        while (!$this->window->shouldClose()) {
            $elapsed = (float)(microtime(true) - $start);
            if ($elapsed >= $duration) {
                break;
            }

            // Skip-input: only honoured once the splash reports it's in a
            // skippable phase. Lets implementations protect a short "sting"
            // at the start of the animation from being killed by a stray
            // keystroke.
            if ($splash->isSkippable($elapsed)) {
                if ($this->input->isKeyPressed(256)   // ESC
                    || $this->input->isKeyPressed(257) // Enter
                    || $this->input->isKeyPressed(32)  // Space
                    || $this->input->isMouseButtonPressed(0)
                ) {
                    break;
                }
            }

            // Mirror the game-loop pattern: snapshot vio scroll before
            // beginFrame so scroll deltas survive the frame swap.
            if ($this->input instanceof \PHPolygon\Runtime\VioInput) {
                $this->input->snapshotScroll();
            }

            $this->renderer2D->beginFrame();
            $this->renderer2D->clear($black);
            $splash->render($this->renderer2D, $elapsed);
            $this->renderer2D->endFrame();
            $this->stepSplashWork();

            $this->window->swapBuffers();
            $this->input->endFrame();
            $this->window->pollEvents();
        }
    }

    /** @var \PHPolygon\Rendering\Texture|null */
    private $splashLogo = null;
    private string $splashRendererInfo = '';
    private float $splashFadeAlpha = 1.0;

    /**
     * Render a single splash screen frame. Called from the splash loop
     * and from setSplashProgress() during init.
     */
    private function renderSplashFrame(): void
    {
        $w = $this->renderer2D->getWidth();
        $h = $this->renderer2D->getHeight();
        $black = new Color(0.0, 0.0, 0.0);
        $white = new Color(1.0, 1.0, 1.0);
        $gray = new Color(0.5, 0.5, 0.5);

        $this->renderer2D->beginFrame();
        $this->renderer2D->clear($black);
        $this->renderer2D->setGlobalAlpha($this->splashFadeAlpha);

        $barY = (float) ($h - 60);

        // Reserve vertical room for the task checklist (when present) so the
        // logo/title block lifts up and stays clear of the rows.
        $hasTasks = !empty($this->splashTasks);
        $listRowH = 18.0;
        $listMarginTop = 24.0;   // gap between logo/info and first row
        $listMarginBottom = 32.0;// gap between last row and the progress bar
        $listH = $hasTasks ? (count($this->splashTasks) * $listRowH) : 0.0;
        $listTop = $hasTasks ? ($barY - $listMarginBottom - $listH) : (float) $h;
        $infoBottom = $listTop - $listMarginTop; // logo/info block must fit above this

        if ($this->splashLogo !== null) {
            // Logo is constrained to fit *above* the task list. Use whichever
            // of "60% width / 30% height" is smaller so the layout never spills.
            $maxByWidth = $w * 0.6;
            $maxByHeight = ($hasTasks ? max(40.0, $infoBottom * 0.55) : $h * 0.6);
            $scale = min(
                $maxByWidth / $this->splashLogo->width,
                $maxByHeight / $this->splashLogo->height,
            );
            $logoW = $this->splashLogo->width * $scale;
            $logoH = $this->splashLogo->height * $scale;
            $logoX = ($w - $logoW) / 2;
            // "Developed with" caption + renderer info both attach to the logo,
            // so the whole block has to fit inside infoBottom when tasks are set.
            $captionGap = 12.0;
            $infoGap = 16.0;
            $blockH = 18.0 + $captionGap + $logoH + $infoGap + 14.0;
            $blockTop = $hasTasks
                ? max(20.0, ($infoBottom - $blockH) / 2.0)
                : ($h - $blockH) / 2.0 - 8.0;
            $logoY = $blockTop + 18.0 + $captionGap;

            $this->renderer2D->drawSprite($this->splashLogo, null, (float) $logoX, (float) $logoY, (float) $logoW, (float) $logoH);

            $this->renderer2D->setFont('regular');
            $this->renderer2D->setTextAlign(TextAlign::CENTER | TextAlign::BOTTOM);
            $this->renderer2D->drawText('Developed with', (float) ($w / 2), (float) ($logoY - $captionGap), 18.0, $white);

            if ($this->splashRendererInfo !== '') {
                $this->renderer2D->setTextAlign(TextAlign::CENTER | TextAlign::TOP);
                $this->renderer2D->drawText($this->splashRendererInfo, (float) ($w / 2), (float) ($logoY + $logoH + $infoGap), 14.0, $gray);
            }
        } else {
            // No logo — fall back to a stacked title in the same block.
            $blockTop = $hasTasks
                ? max(20.0, ($infoBottom - 110.0) / 2.0)
                : ($h / 2 - 50);

            $this->renderer2D->setFont('regular');
            $this->renderer2D->setTextAlign(TextAlign::CENTER | TextAlign::TOP);
            $this->renderer2D->drawText('Developed with', (float) ($w / 2), (float) $blockTop, 18.0, $white);
            $this->renderer2D->drawText('PHPolygon', (float) ($w / 2), (float) ($blockTop + 30.0), 42.0, $white);

            if ($this->splashRendererInfo !== '') {
                $this->renderer2D->drawText($this->splashRendererInfo, (float) ($w / 2), (float) ($blockTop + 86.0), 14.0, $gray);
            }
        }

        // Task checklist — sits in the lower middle, anchored above the bar.
        if ($hasTasks) {
            $this->renderSplashTaskList($w, $listTop, $listRowH);
        }

        // Progress bar and label
        if ($this->splashProgress > 0.0 || $this->splashLabel !== '') {
            $barW = 300.0;
            $barH = 4.0;
            $barX = (float) (($w - $barW) / 2);

            // Bar background
            $this->renderer2D->drawRect($barX, $barY, $barW, $barH, new Color(0.2, 0.2, 0.2));
            // Bar fill
            if ($this->splashProgress > 0.0) {
                $this->renderer2D->drawRect($barX, $barY, (float) ($barW * $this->splashProgress), $barH, $white);
            }

            // Label below bar — only when no task list (the list already shows the active label).
            if ($this->splashLabel !== '' && empty($this->splashTasks)) {
                $this->renderer2D->setFont('regular');
                $this->renderer2D->setTextAlign(TextAlign::CENTER | TextAlign::TOP);
                $this->renderer2D->drawText($this->splashLabel, (float) ($w / 2), $barY + $barH + 8, 13.0, $gray);
            }
        }

        $this->renderer2D->setGlobalAlpha(1.0);
        $this->renderer2D->setTextAlign(TextAlign::LEFT | TextAlign::TOP);
        $this->renderer2D->endFrame();
        $this->window->swapBuffers();
        $this->window->pollEvents();
    }

    /**
     * Render the splash task checklist. Centred horizontally in a column wide
     * enough for the longest label; each row shows a coloured dot (done=green,
     * active=pulsing white, pending=dim grey) plus the label text. The caller
     * decides the vertical anchor so the list never overlaps the logo block.
     */
    private function renderSplashTaskList(int $w, float $startY, float $rowH): void
    {
        $r2d = $this->renderer2D;
        $iconW = 14.0;
        $iconGap = 8.0;

        $maxLabelW = 0.0;
        $r2d->setFont('regular');
        foreach ($this->splashTasks as $t) {
            $m = $r2d->measureText($t['label'], 13.0);
            if ($m->width > $maxLabelW) $maxLabelW = $m->width;
        }
        $colW = $iconW + $iconGap + $maxLabelW;
        $colX = (float) (($w - $colW) / 2.0);

        $done    = new Color(0.30, 0.85, 0.50);
        $active  = new Color(1.00, 1.00, 1.00);
        $pending = new Color(0.40, 0.40, 0.40);
        $labelDone    = new Color(0.70, 0.82, 0.75);
        $labelActive  = new Color(1.00, 1.00, 1.00);
        $labelPending = new Color(0.45, 0.45, 0.45);

        // Subtle pulse for the active row so the user sees the renderer is alive.
        $pulse = 0.55 + 0.45 * (float) sin(microtime(true) * 5.5);

        foreach ($this->splashTasks as $i => $task) {
            $rowY = $startY + $i * $rowH;
            $iconCx = $colX + $iconW / 2.0;
            $iconCy = $rowY + $rowH / 2.0;

            switch ($task['status']) {
                case 'done':
                    $r2d->drawRect($iconCx - 4.0, $iconCy - 4.0, 8.0, 8.0, $done);
                    $labelColor = $labelDone;
                    break;
                case 'active':
                    $r2d->setGlobalAlpha($this->splashFadeAlpha * $pulse);
                    $r2d->drawRect($iconCx - 4.0, $iconCy - 4.0, 8.0, 8.0, $active);
                    $r2d->setGlobalAlpha($this->splashFadeAlpha);
                    $labelColor = $labelActive;
                    break;
                default:
                    $r2d->drawRect($iconCx - 3.0, $iconCy - 3.0, 6.0, 6.0, $pending);
                    $labelColor = $labelPending;
            }

            $r2d->setFont('regular');
            $r2d->setTextAlign(TextAlign::LEFT | TextAlign::MIDDLE);
            $r2d->drawText($task['label'], $colX + $iconW + $iconGap, $iconCy, 13.0, $labelColor);
        }
    }

    /**
     * Whether the first-launch graphics calibration is due: enabled in the config, a windowed engine, the quality mode
     * is not Off, and there is no graphics.json yet or the last calibration was discarded for system load
     * ({@see GraphicsSettingsManager::needsCalibration()}).
     */
    public function isCalibrationPending(): bool
    {
        return !$this->headless
            && $this->config->firstLaunchCalibration
            && $this->graphics->needsCalibration();
    }

    /**
     * Run the first-launch calibration now if it is due ({@see isCalibrationPending()}); returns whether it ran. The
     * engine calls this itself after onInit; with EngineConfig::$deferCalibration a game calls it when it chooses, e.g.
     * from onUpdate once its menu is up (no frame is open there; the calibration draws its own frames and a benchmark
     * scene, and puts the game's scene back afterwards). The result and the load check follow the config
     * ($calibrationFloor, $calibrationMaxLoad). graphics.json is written at the end, also when the run is discarded.
     */
    public function runPendingCalibration(): bool
    {
        if (!$this->isCalibrationPending()) {
            return false;
        }
        self::log('First-launch calibration starting...');
        $this->runFirstLaunchCalibration();
        self::log('First-launch calibration done');

        return true;
    }

    /**
     * Run first-launch graphics calibration. Renders an overlay with progress
     * text driven by GraphicsCalibrationProgress events while the auto-tuner
     * sweeps tiers, then persists the chosen settings.
     *
     * Skipped silently if the engine is in 3D-disabled mode (no renderer3D
     * to measure against) or if the player closes the window mid-flow.
     */
    private function runFirstLaunchCalibration(): void
    {
        if ($this->renderer3D === null) {
            // Nothing to calibrate without a 3D renderer; just persist defaults.
            $this->graphics->save();
            return;
        }

        $progressLabel = 'Optimizing for your hardware...';
        $progressRatio = 0.0;

        $progressListener = function (\PHPolygon\Event\GraphicsCalibrationProgress $e) use (&$progressLabel, &$progressRatio): void {
            $progressLabel = 'Optimizing for your hardware...';
            $progressRatio = max($progressRatio, $e->ratio);
            $this->renderCalibrationOverlay($progressRatio, $progressLabel, $e->stage);
        };
        $this->events->listen(\PHPolygon\Event\GraphicsCalibrationProgress::class, $progressListener);

        // Show an initial frame before the tuner begins so the player sees
        // a stable overlay rather than a flash of the empty back buffer.
        $this->renderCalibrationOverlay(0.0, $progressLabel, 'Preparing...');

        $before = $this->graphics->settings();
        $restoreDeferral = null;
        try {
            // A deferred renderer draws nothing: timing that would pick the highest tier everywhere.
            if ($this->renderer3D instanceof VioRenderer3D) {
                $restoreDeferral = $this->renderer3D->drawDespiteDeferral(function (MaterialWarmStep $step) use (&$progressLabel): void {
                    $this->renderCalibrationOverlay(0.0, $progressLabel, "Compiling shaders {$step->done} / {$step->total}");
                });
            }
            $result = $this->graphics->recalibrate();
            if ($result->discardedForLoad) {
                self::log(sprintf(
                    'Graphics calibration discarded: machine busy (load before %s, after %s, limit %.2f); settings unchanged, retried at a later start',
                    $result->loadBefore === null ? 'n/a' : sprintf('%.2f', $result->loadBefore),
                    $result->loadAfter === null ? 'n/a' : sprintf('%.2f', $result->loadAfter),
                    $this->config->calibrationMaxLoad,
                ));
            }
        } catch (\Throwable $e) {
            self::logError('Graphics calibration failed: ' . $e->getMessage());
            // Back to what was there, and written: a failed run must not repeat at every start.
            $this->graphics->previewSettings($before);
            $this->graphics->save();
        } finally {
            if ($restoreDeferral !== null) {
                $restoreDeferral();
            }
        }

        $this->renderCalibrationOverlay(1.0, 'Done', '');
        usleep(250_000); // 250ms pause so the "Done" frame is visible
    }

    private function renderCalibrationOverlay(float $progress, string $label, string $stage): void
    {
        if ($this->window->shouldClose()) {
            return;
        }
        $w = $this->renderer2D->getWidth();
        $h = $this->renderer2D->getHeight();
        $black = new Color(0.0, 0.0, 0.0);
        $white = new Color(1.0, 1.0, 1.0);
        $gray = new Color(0.6, 0.6, 0.6);

        $this->renderer2D->beginFrame();
        $this->renderer2D->clear($black);

        $this->renderer2D->setFont('regular');
        $this->renderer2D->setTextAlign(TextAlign::CENTER | TextAlign::MIDDLE);
        $this->renderer2D->drawText($label, (float)($w / 2), (float)($h / 2 - 30), 22.0, $white);

        if ($stage !== '') {
            $this->renderer2D->drawText($stage, (float)($w / 2), (float)($h / 2 + 8), 12.0, $gray);
        }

        $barW = 320.0;
        $barH = 4.0;
        $barX = (float)(($w - $barW) / 2);
        $barY = (float)($h / 2 + 32);
        $this->renderer2D->drawRect($barX, $barY, $barW, $barH, new Color(0.2, 0.2, 0.2));
        if ($progress > 0.0) {
            $this->renderer2D->drawRect($barX, $barY, $barW * max(0.0, min(1.0, $progress)), $barH, $white);
        }

        $this->renderer2D->setTextAlign(TextAlign::LEFT | TextAlign::TOP);
        $this->renderer2D->endFrame();
        $this->window->swapBuffers();
        $this->window->pollEvents();
    }

    public function buildRendererInfo(): string
    {
        $parts = [];
        $parts[] = match (true) {
            $this->renderer2D instanceof VioRenderer2D => 'Vio 2D (' . ucfirst($this->getVioBackendName()) . ')',
            default => null,
        };
        if ($this->renderer3D !== null) {
            $parts[] = match (true) {
                $this->renderer3D instanceof VioRenderer3D => 'Vio 3D (' . ucfirst($this->getVioBackendName()) . ')',
                default => null,
            };
        }
        return implode(' · ', array_filter($parts));
    }

    private function getVioBackendName(): string
    {
        if ($this->window instanceof VioMainWindow && function_exists('vio_backend_name')) {
            return vio_backend_name($this->window->getContext());
        }
        return 'unknown';
    }

    /**
     * Per-backend rendering conventions (depth range, render-target Y origin,
     * shader source format) for the active GPU backend. Use this instead of
     * hand-rolling `vio_backend_name(...) === 'opengl'` checks so a single place
     * owns each convention. See {@see \PHPolygon\Rendering\BackendConventions}.
     */
    public function backendConventions(): \PHPolygon\Rendering\BackendConventions
    {
        return \PHPolygon\Rendering\BackendConventions::forBackend($this->getVioBackendName());
    }

    private function shutdown(): void
    {
        self::log('Shutting down...');
        $this->frameSpikes?->finish();
        $this->scheduler->shutdown();
        // Load-time fork/join workers (bakes, asset rasterisation) are pooled and
        // outlive the job that spawned them, so they need joining here too.
        RuntimePool::closeShared();
        $this->audio->dispose();
        $this->textures->clear();
        $this->world->clear();
        Runtime\Heartbeat::install(null);
        $this->window->destroy();
        Facade::clearEngine();
        self::log('Shutdown complete');
        Log::shutdown();
    }

    /**
     * Write a line to game.log, as an `[engine]` line of {@see Log}. The log
     * file is placed next to the binary (PHAR/micro-SAPI) or in the project
     * root (development).
     */
    public static function log(string $message): void
    {
        Log::engine($message);
    }

    /**
     * Write an error to game.log, as an `[error]` line of {@see Log}.
     */
    public static function logError(string $message): void
    {
        Log::error($message);
    }

    /** Where {@see log()} writes game.log - for bug reports and crash dialogs. */
    public static function logFilePath(): string
    {
        return Log::resolvePath();
    }
}
