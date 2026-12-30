<?php

declare(strict_types=1);

namespace PHPolygon\Rendering;

use PHPolygon\Geometry\MeshData;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Geometry\SkinnedMeshData;
use PHPolygon\Geometry\SkinnedMeshRegistry;
use PHPolygon\Runtime\FrameSpikeRecorder;
use PHPolygon\Runtime\PerfProfiler;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\NormalMatrix;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Command\AddPointLight;
use PHPolygon\Rendering\Command\AddRectLight;
use PHPolygon\Rendering\Command\AddSpotLight;
use PHPolygon\Rendering\Command\DrawMesh;
use PHPolygon\Rendering\Command\DrawOutline;
use PHPolygon\Rendering\Command\DrawMeshInstanced;
use PHPolygon\Rendering\Command\DrawSkinnedMesh;
use PHPolygon\Rendering\Command\SetAmbientLight;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\Command\SetDirectionalLight;
use PHPolygon\Rendering\Command\SetFog;
use PHPolygon\Rendering\Command\SetShader;
use PHPolygon\Rendering\Command\SetSky;
use PHPolygon\Rendering\Command\SetSkybox;
use PHPolygon\Rendering\Command\SetWaveAnimation;
use PHPolygon\Rendering\Command\SetWind;
use PHPolygon\Rendering\Accessibility\ComfortMotion;
use PHPolygon\Rendering\Effects\EffectRegistry;
use PHPolygon\Rendering\Effects\EffectSwitches;
use PHPolygon\Rendering\PostProcess\FullscreenPass;
use PHPolygon\Rendering\PostProcess\FullscreenPassRegistry;
use PHPolygon\Rendering\Reflection\PlanarReflection;
use PHPolygon\Rendering\PostProcess\PostStage;
use PHPolygon\Rendering\PostProcess\VioAccessibilityPass;
use PHPolygon\Rendering\PostProcess\VioFxaaPass;
use PHPolygon\Rendering\PostProcess\VioMotionDebugPass;
use PHPolygon\Rendering\PostProcess\VioNativeUpscalerPass;
use PHPolygon\Rendering\PostProcess\VioShadowDebugPass;
use PHPolygon\Rendering\PostProcess\VioTaaPass;
use PHPolygon\Rendering\Quality\AntiAliasing;
use PHPolygon\Rendering\Quality\ShadowCascades;
use PHPolygon\Rendering\Quality\ShaderQuality;
use PHPolygon\Rendering\Quality\UpscalerDispatch;
use PHPolygon\Rendering\Shadow\PointShadowPlanner;
use PHPolygon\Rendering\Shadow\PointShadowReach;
use PHPolygon\Rendering\Shadow\PointShadowSlot;
use PHPolygon\Rendering\Shadow\ShadowCasterGrid;
use VioContext;
use VioCubemap;
use VioMesh;
use VioPipeline;
use VioRenderTarget;
use VioShader;
use VioTexture;

/**
 * 3D renderer backend using the vio extension.
 *
 * Processes RenderCommandList using vio_mesh, vio_shader, vio_pipeline,
 * vio_set_uniform, and vio_draw. Supports Blinn-Phong lighting, fog,
 * shadow mapping, texture sampling, GPU instancing, and transparency.
 */
class VioRenderer3D implements Renderer3DInterface, AnimationClockInterface
{
    use VioContactShadowPass;
    use VioSkinnedDraws;

    private int $width;
    private int $height;

    /** @var array<string, VioMesh> */
    private array $meshCache = [];

    /** @var array<string, int> Last seen MeshRegistry::version per cached mesh id — used to detect re-registered (dynamic / skinned) meshes and re-upload them. */
    private array $meshCacheVersions = [];

    /** @var array<string, VioShader> */
    private array $shaderCache = [];

    /**
     * Whether the built-in shaders have been compiled yet. Compilation is
     * deferred out of the constructor ({@see warmShaders()}) because it is a
     * multi-second synchronous cost (~25 shaders transpiled + compiled by the
     * graphics driver). Compiling it in the constructor blocked the very first
     * visible frame — the studio/engine splash could not appear until it
     * finished. The engine now warms shaders behind the splash instead, and
     * {@see render()} lazily warms as a safety net if that never happened.
     */
    private bool $shadersWarmed = false;

    /** @var array<string, VioPipeline> */
    private array $pipelineCache = [];

    /** @var array<string, VioTexture> Texture ID -> VioTexture */
    private array $textureCache = [];

    /** @var array<string, string> Cache key -> packed binary instance matrices */
    private array $staticMatrixCache = [];

    /** @var array<string, int> Cache key -> instance count */
    private array $staticInstanceCountCache = [];

    /** @var array<string, string> Cache key -> fingerprint (count + first/last matrix) of the cached batch */
    private array $staticFingerprintCache = [];

    /**
     * Cache key -> instance count and the first/last Mat4 OBJECTS of the cached
     * batch. Mat4 is immutable, so the same objects mean the same fingerprint:
     * a batch re-sent with the matrices it was cached with skips building the
     * fingerprint string (32 floats stringified, more than packing a small batch).
     *
     * @var array<string, array{0: int, 1: Mat4, 2: Mat4}>
     */
    private array $staticIdentityCache = [];

    /**
     * Cache key -> the flat float array a flat static batch was cached with,
     * compared whole on the next draw (same array: O(1)).
     *
     * @var array<string, array<float>>
     */
    private array $staticFlatCache = [];

    /**
     * Instance data resolved during the current render(): one command is read
     * by up to three passes (shadow, G-buffer, colour) and is packed once.
     *
     * @var \WeakMap<DrawMeshInstanced, array{0: string|\VioInstanceBuffer, 1: int, 2: int}>|null
     */
    private ?\WeakMap $frameInstanceData = null;

    private ?string $shaderOverride = null;

    /**
     * Per-draw state-dedup trackers: the materialId / meshId whose uniforms are
     * currently resident in the bound shader's cbuffer. Because vio uniforms are
     * sticky, the draw path skips re-uploading material uniforms / mesh AABB when
     * these match the next draw. Reset (null) at every pass boundary and whenever
     * the bound shader object changes (bindPipeline) — see resetDrawStateCache().
     */
    private ?string $lastMaterialId = null;

    /**
     * Mesh whose local AABB is resident. The AABB only feeds the cloth sway in
     * mesh3d.vert (read under u_cloth == 1), so it is uploaded for cloth
     * materials only - the mesh-change upload cost every other draw two native
     * calls for a value the shader never reads.
     */
    private ?string $lastMeshId = null;

    /** Resident u_use_instancing (0 / 1), null = unknown. */
    private ?int $lastUseInstancing = null;

    /** Resident u_has_albedo_texture (u_albedo_texture is always slot 0), null = unknown. */
    private ?int $lastHasAlbedoTexture = null;
    /** @var array<string, string> resident material-map uniform value per MaterialMap value */
    private array $lastMapState = [];
    /** @var array<string, true> MaterialMap values some registered material names (only grows) */
    private array $mapsNeeded = [];
    /** @var array<string, int> texture unit per MaterialMap value the mesh programs are built with */
    private array $mapSlots = [];
    /** A mesh program with material maps did not compile: they stay off. */
    private bool $mapsOff = false;
    /** Resident u_has_normal_texture, null = unknown. */
    private ?int $lastHasNormalTexture = null;

    /**
     * The shader id whose per-frame uniforms (lights/fog/shadow/ssao/sdfao +
     * their texture binds) are currently resident in the cbuffer this frame.
     * Set by the opaque pass; the transparent pass skips re-uploading the
     * identical frame state when the shader object is unchanged (sticky cbuffer,
     * same shader). The opaque pass always refreshes this before the transparent
     * pass reads it, so it never goes stale across frames.
     */
    private ?string $frameUniformsShaderId = null;

    /** Scene pass whose regular pipeline is bound ('opaque', 'transparent', 'transparent_water'). */
    private string $currentScenePass = 'opaque';

    /** Cull mode of the bound scene pipeline (VIO_CULL_*); the transparent pass switches it per draw. */
    private int $currentSceneCull = 0;

    /**
     * Per mesh: whether every triangle faces the same way (a flat, one-sided
     * pane, quad or particle), keyed by mesh id with the registry version it
     * was computed for. Such a mesh needs no far-faces-first ordering.
     *
     * @var array<string, array{0: int, 1: bool}>
     */
    private array $oneSidedFlatCache = [];

    /**
     * Frame uniform inputs of the current frame ([frameState, hasShadowMap,
     * dirLights]), re-uploaded when a storage-instance draw switches programs.
     *
     * @var array{0: array{ambientColor: Color, ambientIntensity: float, dirLights: list<SetDirectionalLight>, pointLights: list<AddPointLight>, spotLights: list<AddSpotLight>, rectLights: list<AddRectLight>, fogColor: Color, fogNear: float, fogFar: float, waveEnabled: bool, waveAmplitude: float, waveFrequency: float, wavePhase: float, ftMode: \PHPolygon\Rendering\Quality\FieldtracingMode, ftIntensity: float, ftAoRadius: float}, 1: bool, 2: list<SetDirectionalLight>}|null
     */
    private ?array $sceneUniformInputs = null;

    /** Storage-instance programs compiled (true), unavailable (false) or not tried yet (null). */
    private ?bool $storageInstancingReady = null;

    /** Whether the php-vio build exposes the batch vio_set_uniforms helper. */
    private bool $batchUniforms = false;

    /**
     * The static part of each material's uniforms, built once per (Material, material
     * id) instead of on every material change: Material is readonly, so the values only
     * change with the settings or the proc-mode parameter registry, which reset it.
     *
     * @var \WeakMap<Material, array<string, array<string, mixed>>>|null
     */
    private ?\WeakMap $materialUniformCache = null;

    private ?GraphicsSettings $materialUniformSettings = null;

    private int $materialUniformParams = -1;

    /**
     * Static material uniforms resident in the bound program's constants (null right
     * after a pipeline bind) and the per-frame ones sent with them: a material change
     * sends only what differs from the previous material.
     *
     * @var array<string, mixed>|null
     */
    private ?array $residentStatic = null;

    /** @var array<string, mixed>|null */
    private ?array $residentDynamic = null;

    private string $residentKey = '';

    /**
     * Uniforms that differ between two materials, by "previous>next" key. The draw
     * order repeats from frame to frame, so the pairs repeat too. Each entry keeps the
     * two arrays it was taken from; a reused object id with other values misses.
     *
     * @var array<string, array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>}>
     */
    private array $materialDeltaCache = [];

    /**
     * OMIT defines of the {@see ShaderPath::automatic()} paths no registered material
     * needs; compiled into every mesh program. Only ever shrinks while programs exist
     * (a removed material never costs a rebuild).
     *
     * @var list<string>
     */
    private array $autoOmit = [];

    private int $autoOmitMaterials = -1;

    private int $autoOmitProfiles = -1;

    /** @var array<string, true> automatic paths some registered material has needed */
    private array $autoNeeded = [];

    /**
     * A program failed to compile without some path (a game snippet uses it), or
     * PHPOLYGON_SHADER_OMIT=0 (diagnosis): no automatic omissions.
     */
    private bool $autoOmitOff = false;

    private ?Mat4 $currentViewMatrix = null;
    private ?Mat4 $currentProjectionMatrix = null;
    private ?Vec3 $cameraPosition = null;

    /** Shader animation time (u_time), seconds. */
    private float $globalTime = 0.0;

    /**
     * True once a caller drives u_time ({@see setAnimationTime()}); until then
     * beginFrame() advances it by a fixed 1/60 s per frame.
     */
    private bool $animationClockDriven = false;

    // ── Flash-hunt diagnostics (PHPOLYGON_FLASH_DEBUG=1) ──────────────
    private ?bool $flashDbg = null;
    /** @var array<string, float|int> previous frame's uniform signature */
    private array $flashDbgPrev = [];
    private bool $flashDbgHadShadow = false;
    private int $flashDbgCasters = -1;

    private function flashDbgEnabled(): bool
    {
        return $this->flashDbg ??= (getenv('PHPOLYGON_FLASH_DEBUG') === '1');
    }
    private float $snowCover = 0.0;

    // Post-processing
    private ?VioRenderTarget $hdrTarget = null;
    private ?VioRenderTarget $bloomExtractTarget = null;
    private ?VioRenderTarget $bloomPingTarget = null;
    private ?VioRenderTarget $bloomPongTarget = null;
    private ?VioMesh $screenQuad = null;

    /**
     * GPU-rendered sky environment cubemap (reflection probe fallback). Used
     * for u_environment_map when no baked `reflection_probe` is registered.
     * Null until the first SetSky on a backend with cube render targets.
     */
    private ?VioEnvironmentCubemap $envCubemap = null;

    /** True while renderToImage() runs: forces the direct-to-target path. */
    private bool $renderingToImage = false;
    /** The caller's render target during renderToImage(): re-bound as the scene
     *  target after the shadow / SSAO passes unbind theirs. */
    private ?\VioRenderTarget $externalSceneTarget = null;
    private bool $enableHdr = false;
    private float $bloomIntensity = 0.40;
    // Real-HDR threshold in LINEAR scene-luma. The scene renders into a LINEAR
    // FP16 target and the resolve tonemaps it, so "bright" = linear luma. Bright
    // sunlit DIFFUSE surfaces are not as dim as first assumed: measured peak sand
    // sits at linear luma ~0.87 (its red channel alone is ~1.4!), so the original
    // 0.9 threshold sat right ON the bright-sand edge and let large diffuse areas
    // creep into bloom — the "too bright / washed-out" look. Genuine highlights
    // are far higher (the white plaza lantern measures linear luma ~3.6). 1.3
    // (+0.5 soft knee in bloom_extract) cleanly separates the two: diffuse sand /
    // walls / sky stay crisp, only true overbrights (lantern, sun disc, glints,
    // sun-glittered water, neon) glow. See renderBloom() / bloom_extract.frag.glsl.
    private float $bloomThreshold = 1.3;
    // Resolve exposure. Kept at 1.0 so the HDR resolve's ACES+gamma reproduces
    // the old inline-tonemap LDR baseline EXACTLY for geometry (old path:
    // ACES(raw); new path: ACES(raw * exposure)). Bloom is added on top, so the
    // base image brightness/contrast is unchanged — "same scene, but highlights
    // now actually bloom". Raise above 1.0 only to deliberately brighten.
    private float $exposure = 1.0;
    /** Current half-res bloom-target dimensions (rebuilt on backbuffer resize). */
    private int $bloomWidth = 0;
    private int $bloomHeight = 0;
    /** Whether the bloom targets are currently FP16 (HDR scene path). */
    private bool $bloomTargetsHdr = false;

    // SSAO (real depth+normal screen-space AO; VIO/D3D12 only — see
    // renderSsaoPass()). The G-buffer is full-res RGBA16F (view normal + linear
    // depth); the SSAO and blur targets are HALF-res (cheaper, the result is
    // blurred anyway). All three are rebuilt on backbuffer resize alongside the
    // bloom targets. ssaoActiveThisFrame caches the per-frame gate so the opaque
    // pass binds the right AO texture without re-evaluating it.
    private ?VioRenderTarget $gbufferTarget = null;
    private ?VioRenderTarget $ssaoTarget = null;
    private ?VioRenderTarget $ssaoBlurTarget = null;
    private int $gbufferWidth = 0;
    private int $gbufferHeight = 0;
    private bool $ssaoActiveThisFrame = false;
    /** 1x1 white texture bound to u_ssao_map when SSAO is off (never leave the AO sampler unbound on D3D12). */
    private ?VioTexture $whiteTexture = null;
    /** GL texture unit wired to u_ssao_map. Distinct from albedo (0) and shadows (6,7,8,9). */
    private const SSAO_SAMPLER_SLOT = 1;

    // Fieldtracing SDF trace pass (SdfOcclusion / SdfBounce tiers; D3D only, like
    // SSAO). renderSdfAoPass() reconstructs world pos+normal from the G-buffer,
    // samples the baked SDF volume for AO + soft sun-shadow, and writes them to
    // sdfAoTarget (R = AO, G = shadow). The mesh shader samples it at slot 2.
    private ?VioRenderTarget $sdfAoTarget = null;
    // Bilateral-blurred copy of sdfAoTarget. The baked SDF volume is COARSE
    // (metres per voxel), so the raw AO + soft-shadow it produces carries
    // quantised, voxel-grid-aligned mottle on flat surfaces standing near baked
    // geometry. A depth-aware box blur (sdf_ao_blur.frag) averages that mottle
    // out while keeping contact AO/shadow crisp at real geometry silhouettes.
    // The MESH pass samples THIS blurred target (R=AO, G=shadow preserved).
    private ?VioRenderTarget $sdfAoBlurTarget = null;
    private int $sdfAoWidth = 0;
    private int $sdfAoHeight = 0;
    private bool $sdfAoActiveThisFrame = false;
    private bool $bakedLightActiveThisFrame = false;
    /** GL texture unit wired to u_sdf_ao_map. Distinct from albedo(0), ssao(1), shadows(6-9). */
    private const SDF_AO_SAMPLER_SLOT = 2;

    // MRT scene path (docs/rfcs/mrt-gbuffer.md). When the frame needs the
    // G-buffer (SSAO / SDF-AO / SSR) and the backend has multiple render targets,
    // the opaque + transparent passes draw into mrtTarget — four RGBA16F
    // attachments: sun light, local light, AO-modulated ambient, G-buffer — and
    // the separate G-buffer geometry pass (renderSsaoPass' first half) is skipped.
    // The AO passes then read attachment 3, and compositeMrt() folds everything
    // into the real scene target: sun·sdfShadow + local + ambient·ssao·sdfAo.
    // mrtThisFrame is decided once per frame in render(); every pipeline that
    // draws into the scene target (opaque, transparent, sky, skybox) keys on it.
    private ?VioRenderTarget $mrtTarget = null;
    private int $mrtWidth = 0;
    private int $mrtHeight = 0;
    private bool $mrtThisFrame = false;
    /** Lazily probed: backend feature + php-vio version (or PHPOLYGON_VIO_MRT override). */
    private ?bool $mrtSupported = null;
    /** Sticky value of u_gbuffer_write in the bound cbuffer (null = unknown / re-upload). */
    private ?int $lastGbufferWrite = null;

    // Temporal techniques (TAA / temporal upscaling). While one runs, the MRT
    // scene target gains a motion (RG16F) and a reactive (R8) attachment, written
    // by mesh3d with PHPOLYGON_MOTION, and the scene rasterises with a jittered
    // projection. temporalCamera remembers last frame's unjittered camera.
    /** MRT attachment holding prevUv - uv per pixel (RG16F). */
    public const MOTION_ATTACHMENT = 4;
    /** MRT attachment holding what the resolve trusts less (R8): transparent coverage, Material::$reactive. */
    public const REACTIVE_ATTACHMENT = 5;
    private Quality\TemporalCamera $temporalCamera;
    /** This frame's temporal camera; null when no temporal technique ran this frame. */
    private ?Quality\TemporalFrame $temporalFrame = null;
    /** Motion attachments are written this frame (the MRT pipelines use their ':mv' variants). */
    private bool $motionThisFrame = false;
    /** With motion, an opaque material of this frame has Material::$reactive (the opaque pipelines use ':rx'). */
    private bool $reactiveOpaqueThisFrame = false;
    /** The MRT target was allocated with the motion attachments. */
    private bool $mrtTargetHasMotion = false;
    /** Lazily probed: MRT + depth sampling + RG16F/R8 formats (or PHPOLYGON_VIO_TEMPORAL=0). */
    private ?bool $temporalSupported = null;
    /** Sticky value of u_has_prev in the bound cbuffer (null = unknown / re-upload). */
    private ?int $lastHasPrev = null;
    /** The camera's own projection of the frame (currentProjectionMatrix is the jittered copy while temporal runs). */
    private ?Mat4 $cameraProjectionMatrix = null;
    /** The camera of the frame was flagged as a cut (SetCamera::$cut). */
    private bool $cameraCutThisFrame = false;

    // The baked SDF volume (vio_texture_3d), uploaded from SetFieldtracingVolume.
    private ?VioTexture $sdfVolumeTex = null;
    private int $sdfVolumeVersion = -1;
    private ?Vec3 $sdfVolOrigin = null;
    private ?Vec3 $sdfVolSize = null;
    private float $sdfVolRange = 4.0;
    // The baked light volume (shader plan 3.3, SetBakedLight): R = sky, G = sun visibility.
    private ?VioTexture $bakedLightTex = null;
    private int $bakedLightVersion = -1;
    private ?Command\SetBakedLight $bakedLight = null;
    /** Effective Fieldtracing tier for the current frame (set in render() pass 1). */
    private Quality\FieldtracingMode $frameFtMode = Quality\FieldtracingMode::Off;

    /** Mesh-pass texture units (logical; vio name-maps them to HLSL registers).
     *  Distinct from albedo(0), ssao(1), sdf_ao(2), shadows(6,8,9). The coloured
     *  probe field uses three 3D textures (R/G/B SH-L1 coeffs). */
    /**
     * The probe field: ONE 3D texture holding the R, G and B SH-L1 volumes stacked
     * along z (depth x 3). Units 4 and 5, which the three separate volumes took,
     * are free for other samplers.
     */
    private const PROBE_SLOT = 3;

    /** Logical unit + registry id for the reflection-probe cubemap (mesh pass). */
    // Unit 7 is taken by the legacy u_shadow_map alias (uploadShadowUniforms):
    // sharing one GL unit between a samplerCube and a sampler2DShadow is a
    // draw-time INVALID_OPERATION on OpenGL and a last-bind-wins collision on
    // Metal's per-unit binding table — the environment map must own its unit.
    private const ENV_CUBEMAP_SLOT = 10;
    private const ENV_CUBEMAP_ID = 'reflection_probe';

    /** The depth copy of ProcModeShaderRegistry::requireSceneDepth(). */
    private const SCENE_DEPTH_SLOT = 11;
    /** Unit of the scene-colour copy for refracting glass: only with more than 16 units. */
    private const SCENE_COLOR_SLOT = 16;
    /** Unit of a material's vertex animation texture (vertex stage): more than 17 units only. */
    private const VAT_SLOT = 17;
    /** Unit of a material's ocean spectrum volume (vertex stage): more than 18 units only. */
    private const OCEAN_SLOT = 18;

    /** @var array<string, VioTexture> GPU images registered under a texture id (registerGpuTexture). */
    private array $gpuTextures = [];

    /**
     * Use a GPU image the game or the engine made (a baked vertex animation, an
     * impostor atlas, a render target's texture) as a material texture: materials
     * name it by $id like any loaded texture. Null removes it.
     */
    public function registerGpuTexture(string $id, ?VioTexture $texture): void
    {
        if ($texture === null) {
            unset($this->gpuTextures[$id]);
            return;
        }
        $this->gpuTextures[$id] = $texture;
    }

    // The baked coloured irradiance probe field (3× vio_texture_3d), from
    // SetFieldtracingProbes — one 3D texture per colour channel.
    private ?VioTexture $probeTex = null;
    private int $probeFieldVersion = -1;
    private ?Vec3 $probeOrigin = null;
    private ?Vec3 $probeSize = null;
    private float $probeRange = 3.0;

    // SSR (real screen-space reflections; VIO/D3D12 only — see renderSsrPass()).
    // The pass reuses the FP16 G-buffer (view normal in rg, reflectivity in b,
    // linear depth in a) that the SSAO pass already produces, ray-marches it
    // against the HDR scene colour, and composites the reflection back into the
    // scene offscreen target BEFORE bloom/tonemap. Full-res FP16 (HDR reflected
    // colour). Rebuilt on backbuffer resize. The composite blends into the scene
    // target while sampling this separate target (no read+write hazard).
    private ?VioRenderTarget $ssrTarget = null;
    private int $ssrWidth = 0;
    private int $ssrHeight = 0;

    // Shadow map
    private ?VioRenderTarget $shadowTarget = null;
    /** @var array<int, VioRenderTarget> Per-cascade shadow render targets. */
    private array $cascadeShadowTargets = [];
    /** @var array<int, Mat4> Per-cascade light-space matrices. */
    private array $cascadeLightSpaceMatrices = [];
    /**
     * A 1x1 depth render target wired to every sampler2DShadow slot in the
     * mesh3d fragment shader when no real shadow map is active. Without this
     * macOS OpenGL silently aborts the fragment stage and the frame stays
     * at the headless-fbo clear colour (~0.098 grey). See
     * uploadShadowUniforms() for the binding logic.
     */
    private ?VioRenderTarget $dummyShadowTarget = null;
    /** Per-cascade ortho-box half-extents. */
    private const CASCADE_ORTHO_SIZES = [15.0, 50.0, 150.0];
    private const SHADOW_MAP_RESOLUTION = 2048;

    /**
     * Half extents of the cascades in use: {@see CASCADE_ORTHO_SIZES} unless
     * GraphicsSettings::$shadowCascades says otherwise. Follows the settings at
     * the next frame boundary (with the targets), never mid-frame.
     *
     * @var list<float>
     */
    private array $cascadeSizes = self::CASCADE_ORTHO_SIZES;

    /**
     * Texel grid each cascade's centre snaps to (see cascadeSnapResolution()).
     *
     * @var list<int>
     */
    private array $cascadeSnapRes = [self::SHADOW_MAP_RESOLUTION, self::SHADOW_MAP_RESOLUTION, self::SHADOW_MAP_RESOLUTION];

    /**
     * Spot shadow: ONE depth map, from the first shadow-casting spot among the
     * four lit ones, read through the fourth comparison sampler (the cascades take
     * the other three) on unit 4.
     */
    private const SPOT_SHADOW_UNIT = 4;

    /**
     * Point shadow: ONE depth cube around the first shadow-casting point light, read
     * as a plain samplerCube on unit 5 with the compare in the shader (all four
     * comparison samplers are taken: three cascades and the spot map).
     */
    private const POINT_SHADOW_UNIT = 5;
    private const POINT_SHADOW_NEAR = 0.05;
    private ?VioRenderTarget $pointShadowTarget = null;
    private ?VioCubemap $pointShadowCube = null;
    private int $pointShadowRes = 0;
    private bool $pointShadowUnsupported = false;
    private ?Vec3 $pointShadowPos = null;
    private float $pointShadowFar = 1.0;
    private ?VioRenderTarget $spotShadowTarget = null;
    private int $spotShadowRes = 0;
    /** Index into u_spot_lights of the beam with the map, -1 for none. */
    private int $spotShadowIndex = -1;
    /** @var list<float> */
    private array $spotShadowMatrix = [];
    /** @var list<array{0: \VioMesh, 1: string|\VioInstanceBuffer, 2: int, 3?: bool, 4?: float, 5?: int}>|null Local-light shadow draws of this frame. */
    private ?array $frameLocalShadowDraws = null;
    private const SHADOW_ORTHO_SIZE = 60.0;

    /**
     * Several shadowed point lights (GraphicsSettings::$pointShadowLights > 1): one depth
     * 2D-array target, six layers per light, on the same unit 5 as the single cube (the
     * program is built for one or the other, see pointShadowArrayMode()). Largest face size
     * of the array; a light's own hint may lower it.
     */
    private const POINT_SHADOW_ARRAY_MAX_FACE = 512;
    private ?PointShadowPlanner $pointShadowPlanner = null;
    private ?VioRenderTarget $pointShadowArray = null;
    private int $pointShadowArrayFace = 0;
    private int $pointShadowArrayLayers = 0;
    private bool $pointShadowArrayFailed = false;
    private ?bool $pointShadowArrayFeature = null;
    /** Whether the built scene programs read the depth array (null until they are built). */
    private ?bool $pointShadowProgramArray = null;
    /** The array target is released at the next frame boundary (budget or tier changed). */
    private bool $pointShadowArrayDirty = false;
    /** @var list<PointShadowSlot> The lights holding a cube this frame (array mode). */
    private array $pointShadowSlots = [];
    /** Cubes rendered / reused in the last frame, for tests and the profiler. */
    private int $pointShadowRendered = 0;
    private int $pointShadowReused = 0;
    /** What the single cube shows (PHPOLYGON_PERF_POINT_REACH); null = redraw. */
    private ?string $pointShadowSignature = null;
    /** Per-instance reach of the batch casters (PHPOLYGON_PERF_POINT_REACH). */
    private ?PointShadowReach $pointShadowReach = null;
    /**
     * The frame's individual local-light casters, kept while the same matrices come again:
     * [mesh id, matrix, sway, dapple, token, material id] per caster and the grid over their spheres.
     *
     * @var list<array{0: string, 1: Mat4, 2: bool, 3: float, 4: string, 5: string}>
     */
    private array $pointCasterRecords = [];
    private ?ShadowCasterGrid $pointCasterGrid = null;
    /** @var \WeakMap<Mat4, string>|null */
    private ?\WeakMap $matrixTokens = null;

    /**
     * Visibility of whole instanced batches: out-of-view batches leave the
     * colour passes, batches that cannot reach a shadow map leave the shadow
     * passes - one sphere test per batch and pass, before anything is resolved.
     */
    private InstancedBatchCuller $batchCuller;

    /**
     * Slack of the sun-shadow caster test in world units: every cascade snaps
     * its centre to its own texel grid, so the smaller cascades do not sit
     * exactly inside the largest one.
     */
    private const float SHADOW_CASTER_MARGIN = 1.0;

    /**
     * Side planes of the largest sun cascade's light volume this frame (a prism
     * along the light direction; no near or far plane), null = casters are not
     * tested. An instanced batch outside it rasterises into no cascade.
     *
     * @var list<array{0: float, 1: float, 2: float, 3: float}>|null
     */
    private ?array $sunCasterPlanes = null;

    /**
     * Side planes of every cascade's own light volume this frame (null = per-cascade
     * tests off), and the world size of one texel in each cascade.
     *
     * @var list<list<array{0: float, 1: float, 2: float, 3: float}>>|null
     */
    private ?array $cascadePlaneSets = null;

    /** @var list<float> */
    private array $cascadeTexelSizes = [];

    /**
     * Cascades each draw of the sun's caster list goes into (bit c = cascade c,
     * -1 = all), parallel to the list collectShadowDraws() returned for the sun.
     *
     * @var list<int>
     */
    private array $shadowDrawMasks = [];

    /** The shadow camera (the viewer) of the sun pass: where "cast only within X m" measures from. */
    private ?Vec3 $shadowCasterOrigin = null;

    /**
     * Baked (VAT) casters of this frame's sun pass: mesh, packed matrices, count,
     * material, cascade mask (-1 = all); empty unless animated shadows are on.
     *
     * @var list<array{0: \VioMesh, 1: string|\VioInstanceBuffer, 2: int, 3: Material, 4: int, 5: int}>
     */
    private array $shadowVatDraws = [];
    private bool $vatShadowsActive = false;
    private bool $shadowVatFailed = false;

    /** The layered depth target of the multiview shadow pass (key: resolution x layers) and whether this frame used it. */
    private ?\VioRenderTarget $shadowArrayTarget = null;
    private string $shadowArrayKey = '';
    private bool $multiviewFrame = false;
    private bool $multiviewFailed = false;

    /** Whether the sun pass of this frame keeps shadowStatic casters in cached maps. */
    private bool $staticCacheFrame = false;
    private bool $staticCacheFailed = false;

    /** Set by groupedCasterDraws(): the packed matrices of the caster set were reused. */
    private bool $packReused = false;

    /**
     * Cached static shadow map per cascade: its depth target and resolution, the sun
     * direction and snapped centre it was rendered for, whether it holds a render
     * (`filled`) and whether the static casters changed since (`dirty`).
     *
     * @var array<int, array{target: \VioRenderTarget, res: int, dir: Vec3, centre: ?Vec3, dirty: bool, filled: bool}>
     */
    private array $staticShadow = [];

    /**
     * Static casters of last frame's sun pass, to see whether they changed.
     *
     * @var list<DrawMeshInstanced>
     */
    private array $staticInstancedPrev = [];

    /**
     * This frame's static casters: grouped DrawMesh draws, instanced batches (resolved on
     * first use into 'resolved' = [draws, masks]) and whether there are none.
     *
     * @var array{groups: list<array{0: \VioMesh, 1: string|\VioInstanceBuffer, 2: int, 3?: bool, 4?: float, 5?: int}>, instanced: list<array{0: DrawMeshInstanced, 1: Material, 2: int}>, empty: bool, resolved: array{0: list<array{0: \VioMesh, 1: string|\VioInstanceBuffer, 2: int, 3?: bool, 4?: float, 5?: int}>, 1: list<int>}|null}|null
     */
    private ?array $staticFrame = null;

    /** Cascades that may still be rendered again this frame (staticCacheStagger). */
    private int $staticBudget = PHP_INT_MAX;

    /** @var array{active: bool, rendered: array<int, bool>} */
    private array $staticShadowStats = ['active' => false, 'rendered' => []];

    /** @var array{draws: list<int>, instances: list<int>} */
    private array $cascadeDrawStats = ['draws' => [], 'instances' => []];

    /**
     * Range spheres (x, y, z, radius) of the local lights that may render a
     * shadow map this frame; a caster outside all of them shadows nothing.
     *
     * @var list<array{0: float, 1: float, 2: float, 3: float}>
     */
    private array $localCasterSpheres = [];

    private int $batchCullDebugFrame = 0;

    /**
     * Deferred GPU-resource reallocation flags, set by applySettings() and
     * consumed at the next beginFrame() boundary.
     *
     * RATIONALE (D3D12 resource lifetime): applySettings() is called from the
     * game's onRender() callback, which runs AFTER the 3D scene pass has already
     * recorded draws (OMSetRenderTargets + barriers) referencing the offscreen /
     * shadow render targets into the frame's still-open, not-yet-executed command
     * list. Releasing + reallocating those targets synchronously there frees an
     * ID3D12Resource the in-flight command list still points at — the GPU then
     * executes commands against freed memory (DXGI_ERROR_DEVICE_REMOVED / 0xC0000005).
     *
     * Instead we only record intent here and perform the actual release/realloc at
     * the START of beginFrame(), BEFORE vio_begin() opens the next command list and
     * before anything is bound. That is a safe boundary: the previous frame has been
     * submitted (and presented), and php-vio's d3d12_destroy_render_target performs a
     * full vio_d3d12_wait_for_gpu() before ID3D12Resource_Release(), so the prior
     * frame's GPU work that referenced the target is guaranteed complete before the
     * resource is freed. Harmless on OpenGL/Vulkan/Metal (no command-list-lifetime
     * hazard there) — the deferral just moves the realloc one boundary earlier.
     */
    private bool $offscreenDirty = false;
    private bool $shadowDirty = false;

    /** Source directory for Vio shader programs. Loaded at init time via loadShader(). */
    private const SHADER_DIR = __DIR__ . '/../../resources/shaders/source/vio/';

    /** php-vio takes at most this many vio_gpu_timestamp marks per frame. */
    private const MAX_GPU_MARKS = 32;

    // Skybox / cubemaps
    private ?VioMesh $skyboxMesh = null;
    /**
     * Cached GPU cubemaps, paired with the registry source object they were
     * uploaded from. When DayNightSystem regenerates the procedural sky,
     * CubemapRegistry hands out a new CubemapData instance and loadCubemap()
     * re-uploads instead of returning the stale GPU texture.
     *
     * @var array<string, array{cubemap: VioCubemap, source: object|null}>
     */
    private array $cubemapCache = [];
    private ?string $pendingSkyboxId = null;
    private ?SetSky $pendingSky = null;
    private float $rainWetness = 0.0;
    /** SetGroundWetness::$wallWetness */
    private float $rainWalls = 0.0;
    private float $raining = 0.0;
    private float $rainDryBelow = -1.0e6;
    /** @var list<list<float>> nearest point lights for the sky's halos: (position, radius), (radiance, 0) */
    private array $skyHaloLights = [];
    /** @var list<float> sandstorm colour rgb + intensity (SetSandstorm) */
    private array $sandstorm = [0.0, 0.0, 0.0, 0.0];
    /** @var list<float> wind direction xz of the sandstorm */
    private array $sandstormWind = [1.0, 0.0];
    /** @var array{0: float, 1: float, 2: float, 3: float} Season tint rgb + desaturation (SetSeasonGrade). */
    private array $seasonGrade = [1.0, 1.0, 1.0, 0.0];

    /** Current wind state, overwritten by SetWind dispatch. */
    /** @var array{0:float,1:float,2:float} */
    private array $windDirection = [0.0, 0.0, 1.0];
    private float $windIntensity = 0.5;
    /** Foliage-wind scale (SetWind::$foliageMotion): 1 normal, 0 still. */
    private float $foliageMotion = 1.0;
    /** @var array{0: float, 1: float} Foliage sway fade distances (SetWind). */
    private array $foliageFade = [100.0, 130.0];
    /** @var array{0: float, 1: float, 2: float, 3: float} Grass bands + push strength (SetGrass::rangeUniform()). */
    private array $grassRange = [25.0, 60.0, 0.55, 0.8];
    /** @var list<array{0: float, 1: float, 2: float, 3: float}> Grass benders (SetGrass::benderSlots()). */
    private array $grassPush = [[0.0, -10000.0, 0.0, 0.0], [0.0, -10000.0, 0.0, 0.0], [0.0, -10000.0, 0.0, 0.0], [0.0, -10000.0, 0.0, 0.0]];

    /** Footprint memory (shader plan 6.1): newest last, [x, z, radius, born at]. */
    /** @var list<array{0: float, 1: float, 2: float, 3: float}> */
    private array $grassTrail = [];
    /** Seconds a footprint takes to rise again. */
    private const GRASS_TRAIL_SECONDS = 6.0;
    private const GRASS_TRAIL_POINTS = 16;

    /**
     * @var array<string, array{min: array{0:float,1:float,2:float}, max: array{0:float,1:float,2:float}}>
     *      Per-mesh local AABB cache. Computed on first upload via
     *      meshAabb(); drives the cloth-sway anchor weighting.
     */
    private array $meshAabbCache = [];

    /**
     * Per-material "does this cast a shadow?" cache (hoists the sky_/sun_/…
     * prefix test out of the 3×-per-frame shadow cascade loop).
     *
     * @var array<string, bool>
     */
    private array $castsShadowCache = [];

    private ?VioTextureManager $textureManager = null;

    /** {@see VioTextureManager::removals()} the texture cache is current with. */
    private int $textureCacheRemovals = 0;

    /** @var array<string, VioTexture> sRGB uploads this renderer bound, by texture id (see resolveTexture()) */
    private array $srgbTextureCache = [];

    /**
     * Live graphics settings. applySettings() may be called at any time to
     * hot-swap shadow tier, view-distance clamp, fog, cloud-shadows, anisotropy
     * and the global shader override (the latter is propagated through
     * ShaderManager + SetShader rather than directly here).
     */
    private GraphicsSettings $settings;

    /**
     * Phase 1.5 off-screen pipeline: render the 3D pass into a scaled vio
     * render target and present via FXAA or a passthrough blit. Stays null
     * for the fast path (renderScale == 1.0 AND antiAliasing == Off).
     */
    private ?VioOffscreenTarget $offscreenTarget = null;

    /** Lazy FXAA post-process pass. Allocated when AntiAliasing == Fxaa. */
    private ?VioFxaaPass $fxaaPass = null;

    /** FSR 1 present targets: the resolved scene at render size, and its EASU upscale. */
    private ?\VioRenderTarget $fsrLowTarget = null;
    private ?\VioRenderTarget $fsrUpscaledTarget = null;
    private string $fsrTargetKey = '';

    private ?Quality\GraphicsCapabilities $capabilities = null;

    /** Lazy temporal resolve (TAA / TAAU). Allocated on the first temporal frame. */
    private ?VioTaaPass $taaPass = null;
    private ?VioAccessibilityPass $accessibilityPass = null;
    /** Engine time of the last frame the accessibility pass ran; null = it did not run. */
    private ?float $accessibilityTime = null;
    private ?ComfortMotion $comfortMotion = null;
    /** Floor of the comfort vignette from SetComfortVignette, sticky. */
    private float $comfortMinimum = 0.0;
    /** Focus region for the focus dim (SetFocusRegion), sticky; null = none. */
    private ?Command\SetFocusRegion $focusRegion = null;
    /** Look of the image chain (SetImageLook), sticky; null = the default look, nothing of the chain runs. */
    private ?PostProcess\ImageLook $imageLook = null;
    private ?PostProcess\VioImageChain $imageChain = null;
    /** RGBA8 target the present draws into before the look's sharpening (RCAS); keyed by size. */
    private ?\VioRenderTarget $lookSharpenTarget = null;
    private string $lookSharpenKey = '';
    /** The MRT target whose motion / depth / reactive textures temporalInputs holds. */
    private ?VioRenderTarget $temporalInputsOf = null;
    /** @var array{0: VioTexture, 1: VioTexture, 2: VioTexture}|null */
    private ?array $temporalInputs = null;
    /** RGBA8 display-size target the temporal present sharpens from (RCAS). */
    private ?\VioRenderTarget $temporalSharpenTarget = null;
    private string $temporalSharpenKey = '';

    /** Native temporal upscaler (FSR 3 / DLSS through php-vio), synced at the frame boundary. */
    private ?VioNativeUpscalerPass $nativeUpscaler = null;
    /** @var array<string, string> runtime failures by Upscaler value; those providers are no longer offered */
    private array $nativeUpscalerFailures = [];
    /** @var array<string, array{0: int, 1: int}|null> provider render sizes by provider:mode:display */
    private array $nativeRenderSizes = [];
    /** The DLSS query, built on first use: its first call blocks for seconds. */
    private ?Quality\LazyUpscalerProbe $dlssProbe = null;
    /** A settings screen asked for the full list: {@see settleUpscalerProbes()} at the next frame. */
    private bool $upscalerProbeRequested = false;
    /** DLSS on php-vio's worker thread, where php-vio offers that. */
    private ?Quality\UpscalerPreparation $dlssPreparation = null;
    /** The plugin cannot prepare in the background: the blocking way. */
    private bool $dlssPrepareUnavailable = false;
    /** The selected DLSS took over from its stand-in. */
    private bool $dlssSwitched = false;
    /** The player chose it just now: the switch waits for nothing but the provider. */
    private bool $dlssSwitchNow = false;
    /** A cut since the last frame ({@see upscalerCutPoint()}). */
    private bool $upscalerCutSeen = false;
    /** The temporal technique that resolved the frame (Taau = the engine's own resolve). */
    private ?Quality\Upscaler $temporalUpscalerThisFrame = null;
    /** Wall-clock frame time handed to the native upscaler. */
    private float $frameTimeMs = 1000.0 / 60.0;
    private float $lastFrameStart = 0.0;

    /** Lazy temporal-input debug view. Allocated when PHPOLYGON_VIO_DEBUG_VIEW is set. */
    private ?VioMotionDebugPass $motionDebugPass = null;

    /** Lazy shadow-map raw-depth debug blit. Allocated when PHPOLYGON_DEBUG_SHADOWMAP=1. */
    private ?VioShadowDebugPass $shadowDebugPass = null;

    /**
     * True when the current frame is being rendered into the offscreen target
     * rather than directly into the backbuffer. Set by beginFrame(), read by
     * endFrame() to know whether to run the present pass.
     */
    private bool $offscreenActive = false;

    /** Backbuffer resolution captured at frame start (for blit destination). */
    private int $backbufferWidth = 0;
    private int $backbufferHeight = 0;

    private ?BackendConventions $conventions = null;

    public function __construct(
        private readonly VioContext $ctx,
        int $width = 1280,
        int $height = 720,
        ?GraphicsSettings $settings = null,
        /** File for provider answers ({@see Quality\UpscalerProbeCache}), '' = none. */
        private readonly string $upscalerProbeCachePath = '',
    ) {
        $this->width = $width;
        $this->height = $height;
        $this->settings = $settings ?? new GraphicsSettings();
        $this->temporalCamera = new Quality\TemporalCamera();
        $this->batchCuller = new InstancedBatchCuller();
        // Batch uniform uploads through one native call when the extension
        // provides vio_set_uniforms (new php-vio); otherwise fall back to
        // per-uniform vio_set_uniform so an older DLL still works.
        $this->batchUniforms = function_exists('vio_set_uniforms');
        // Shader compilation is DEFERRED to warmShaders() (called behind the
        // splash) so construction is cheap and the first splash frame appears
        // immediately. The other inits below allocate GPU resources but do not
        // read the shader cache, so they are safe to run before compilation.
        $this->adoptCascadeLayout();
        $this->initShadowMap();
        $this->initSkyboxMesh();
        $this->initPostProcess();
    }

    /**
     * The cascade half extents a settings object asks for.
     *
     * @return list<float>
     */
    private function configuredCascadeSizes(GraphicsSettings $settings): array
    {
        return $settings->shadowCascades->extents($settings->shadowDistance);
    }

    /** Take count, extents and snap grids of the cascades from the current settings. */
    private function adoptCascadeLayout(): void
    {
        $this->cascadeSizes = $this->configuredCascadeSizes($this->settings);
        $snap = [];
        $cascades = $this->settings->shadowCascades;
        foreach ($this->cascadeSizes as $i => $_size) {
            $snap[] = $cascades->hasOwnResolution($i)
                ? $cascades->resolutionOf($i, self::SHADOW_MAP_RESOLUTION)
                : self::SHADOW_MAP_RESOLUTION;
        }
        $this->cascadeSnapRes = $snap;
    }

    /**
     * The active vio rendering context. Exposed so load-time GPU compute work
     * (e.g. the fieldtracing SDF bake via {@see \PHPolygon\Fieldtracing\GpuSdfBaker})
     * can dispatch on the same device the renderer draws with.
     */
    public function vioContext(): VioContext
    {
        return $this->ctx;
    }

    /**
     * Rendering conventions for the active vio backend. Cached — the backend
     * cannot change for the lifetime of a context.
     */
    private function conventions(): BackendConventions
    {
        return $this->conventions ??= BackendConventions::forContext($this->ctx);
    }

    public function applySettings(GraphicsSettings $settings): void
    {
        $previous = $this->settings;
        $this->settings = $settings;
        if ($previous->upscaler !== $settings->upscaler) {
            $this->capabilities = null;
            // Before the first frame this is the stored setting, not a choice.
            $this->dlssSwitchNow = $this->lastFrameStart > 0.0;
        }

        // Settings compiled into the scene programs: rebuild them at the next frame.
        if ($this->shadersWarmed && ($previous->bindlessMaterials !== $settings->bindlessMaterials
                || $previous->occlusionCulling !== $settings->occlusionCulling
                || $previous->rayTracedShadows !== $settings->rayTracedShadows
                || $previous->rayTracedReflections !== $settings->rayTracedReflections
                || $previous->rayTracedGi !== $settings->rayTracedGi
                || ($previous->pointShadowLights > 1) !== ($settings->pointShadowLights > 1))) {
            $this->shaderRebuild = true;
        }
        if ($previous->shadowQuality !== $settings->shadowQuality || $previous->pointShadowLights !== $settings->pointShadowLights) {
            // The slots live in a target sized for the tier and the budget: released at the
            // next frame boundary (applyDeferredSettings), the slots forgotten with it.
            $this->pointShadowArrayDirty = true;
            $this->pointShadowPlanner?->invalidate();
        }

        // Effects switched off are compiled out of the mesh programs (EffectSwitches).
        $effectOff = EffectSwitches::offDefines($settings);
        if ($effectOff !== $this->effectOff) {
            $this->effectOff = $effectOff;
            $this->effectRebuild = $this->shadersWarmed;
        }

        // Bloom toggle is read live from $this->settings during render.
        $this->enableHdr = $this->enableHdr && $settings->bloom;

        // Resource (re)allocation is DEFERRED to the next beginFrame() boundary,
        // never performed synchronously here. applySettings() can be called from
        // the game's onRender() callback mid-frame, while the frame's command list
        // is still open and references the offscreen / shadow render targets. On
        // D3D12 releasing those resources here is a use-after-free that removes the
        // device (see the $offscreenDirty / $shadowDirty field docs). We only flag
        // intent; beginFrame() does the release/realloc at a safe point.

        // Shadow-map tier change → rebuild the shadow targets next beginFrame().
        if ($previous->shadowQuality !== $settings->shadowQuality) {
            $this->shadowDirty = true;
        }
        // Cascade count, extents or resolution: same deferred rebuild.
        if ($previous->shadowCascades->resolutions !== $settings->shadowCascades->resolutions
            || $this->cascadeSizes !== $this->configuredCascadeSizes($settings)) {
            $this->shadowDirty = true;
        }

        // The relief tier gates two material uniforms: upload them again on the
        // next draw, also when that draw repeats the previous material id.
        if ($previous->surfaceRelief !== $settings->surfaceRelief) {
            $this->lastMaterialId = null;
        }

        // Render-scale / AA / bloom / HDR all change the offscreen scene target's
        // size, sample count, or pixel format (see resizeOffscreenIfNeeded /
        // offscreenIsActive / offscreenIsHdr), or flip the offscreen pipeline on
        // or off entirely. HDR flips the offscreen target FORMAT (FP16 ↔ RGBA8);
        // the realloc is deferred to applyDeferredSettings() at beginFrame so the
        // format change never frees mid-frame. Any of these means the offscreen
        // target must be rebuilt (or released) at the next safe boundary.
        if ($previous->effectiveRenderScale($this->knownCapabilities())
                !== $settings->effectiveRenderScale($this->knownCapabilities())
            || $previous->antiAliasing !== $settings->antiAliasing
            || $previous->bloom !== $settings->bloom
            || $previous->hdr !== $settings->hdr
            || $previous->upscaler !== $settings->upscaler
            || $previous->upscaleQuality !== $settings->upscaleQuality) {
            $this->offscreenDirty = true;
            // The accumulated history was rendered at another size, format or
            // technique: start over instead of blending it in.
            $this->temporalCamera->reset('settings');
        }
    }

    /**
     * Drop the temporal history (TAA / temporal upscaling) at the next frame,
     * e.g. after the world was cleared or the scene swapped without a camera
     * cut. Camera cuts ({@see SetCamera::$cut}) do this on their own.
     */
    public function resetTemporalHistory(string $reason = 'reset'): void
    {
        $this->temporalCamera->reset($reason);
    }

    /**
     * This frame's temporal camera (jitter, last frame's unjittered
     * view-projection, whether the history is valid); null when no temporal
     * technique ran this frame. Test / diagnostic hook.
     */
    /**
     * Whether the frame about to be built needs the previous model matrices: TAA or a
     * temporal upscaler is selected and this backend can run it (runtime state, so a
     * tier the machine cannot run answers false). May answer true for a frame that ends
     * up without the temporal path (an override shader, a failed compile); never false
     * for one that has it. Cheap and without side effects on the frame: callable while
     * the command list is built.
     */
    public function writesMotionVectors(): bool
    {
        return $this->temporalRequested() && $this->temporalSupported();
    }

    public function temporalFrame(): ?Quality\TemporalFrame
    {
        return $this->temporalFrame;
    }

    /**
     * The MRT scene target while it carries the motion ({@see MOTION_ATTACHMENT})
     * and reactive ({@see REACTIVE_ATTACHMENT}) attachments, null otherwise.
     * Test / diagnostic hook (raw readback of the vectors).
     */
    public function motionVectorTarget(): ?VioRenderTarget
    {
        return $this->motionThisFrame ? $this->mrtTarget : null;
    }

    /**
     * The temporal resolve's output of this frame (display size, RGBA16F),
     * null when no temporal technique ran. Test / diagnostic hook.
     */
    public function temporalOutputTarget(): ?VioRenderTarget
    {
        if ($this->temporalFrame === null) {
            return null;
        }
        $upscaler = $this->temporalUpscalerThisFrame;
        if ($upscaler !== null && UpscalerDispatch::providerId($upscaler) !== null) {
            return $this->nativeUpscaler?->outputTarget();
        }
        return $this->taaPass?->historyTarget();
    }

    /**
     * The temporal technique that resolved this frame: Fsr3 / Dlss (the native
     * upscaler), Taau (the engine's own resolve, also for plain TAA), null when
     * none ran. Test / diagnostic hook.
     */
    public function temporalUpscalerThisFrame(): ?Quality\Upscaler
    {
        return $this->temporalFrame !== null ? $this->temporalUpscalerThisFrame : null;
    }

    /**
     * Native upscalers that failed at runtime (create or dispatch returned
     * false), keyed by {@see Quality\Upscaler} value with php-vio's message.
     * They are not offered again for the lifetime of the renderer; the
     * selection walks on along the fallback chain, the stored setting stays.
     *
     * @return array<string, string>
     */
    public function nativeUpscalerFailures(): array
    {
        return $this->nativeUpscalerFailures;
    }

    /**
     * The native upscaler (FSR 3 / DLSS) the settings resolve to on this
     * renderer, null when the engine's own path (or none) runs.
     */
    private function nativeUpscalerSelected(): ?Quality\Upscaler
    {
        $upscaler = $this->settings->effectiveUpscaler($this->knownCapabilities());
        return UpscalerDispatch::providerId($upscaler) !== null ? $upscaler : null;
    }

    /**
     * The size the scene renders at: display x effective render scale, or -
     * for a native upscaler with a quality preset - the size its provider
     * asks for (DLSS: NGX's optimal settings).
     *
     * @return array{0: int, 1: int}
     */
    private function sceneRenderSize(): array
    {
        $scale = $this->settings->effectiveRenderScale($this->knownCapabilities());
        $size = [
            max(1, (int) round($this->backbufferWidth * $scale)),
            max(1, (int) round($this->backbufferHeight * $scale)),
        ];
        $native = $this->nativeUpscalerSelected();
        if ($native === null || $this->settings->upscaleQuality === Quality\UpscaleQuality::Custom) {
            return $size;
        }
        $provider = (int) UpscalerDispatch::providerId($native);
        $mode = UpscalerDispatch::qualityMode($this->settings->upscaleQuality, $scale);
        $key = "{$provider}:{$mode}:{$this->backbufferWidth}x{$this->backbufferHeight}";
        if (!array_key_exists($key, $this->nativeRenderSizes)) {
            $wanted = vio_upscaler_render_size($this->ctx, $provider, $mode, max(1, $this->backbufferWidth), max(1, $this->backbufferHeight));
            $this->nativeRenderSizes[$key] = is_array($wanted) && $wanted['width'] > 0 && $wanted['height'] > 0
                ? [(int) $wanted['width'], (int) $wanted['height']]
                : null;
        }
        return $this->nativeRenderSizes[$key] ?? $size;
    }

    /**
     * Frame boundary: keep, recreate or drop the native upscaler so it matches
     * the selection, the scene target's size and format and the display size.
     * Recreation (and destruction) only ever happens here, never mid-frame.
     */
    private function syncNativeUpscaler(): void
    {
        // renderToImage() draws without the temporal path; the live upscaler
        // (and its history) is for the next real frame.
        if ($this->renderingToImage) {
            return;
        }
        $native = $this->nativeUpscalerSelected();
        $target = $this->offscreenTarget;
        if ($native === null || !$this->offscreenActive || $target === null || $target->samples() > 1
            || !$this->temporalSupported() || !$this->ensureMotionShaders()) {
            if ($this->nativeUpscaler?->active()) {
                $this->nativeUpscaler->release();
            }
            return;
        }
        $this->nativeUpscaler ??= new VioNativeUpscalerPass($this->ctx);
        $ok = $this->nativeUpscaler->sync(
            (int) UpscalerDispatch::providerId($native),
            UpscalerDispatch::qualityMode(
                $this->settings->upscaleQuality,
                $this->settings->effectiveRenderScale($this->knownCapabilities()),
            ),
            $target->width(),
            $target->height(),
            max(1, $this->backbufferWidth),
            max(1, $this->backbufferHeight),
            $target->isHdr(),
        );
        if (!$ok) {
            $this->nativeUpscalerFailed($native, $this->nativeUpscaler->lastError());
        }
    }

    /**
     * A native upscaler failed at runtime: say so once, stop offering it (the
     * capabilities are probed again, so the selection resolves to the next
     * entry of the fallback chain), and start the next technique from scratch.
     * The player's setting is left alone.
     */
    private function nativeUpscalerFailed(Quality\Upscaler $upscaler, string $message): void
    {
        if (!isset($this->nativeUpscalerFailures[$upscaler->value])) {
            $message = $message !== '' ? $message : 'unknown error';
            $this->nativeUpscalerFailures[$upscaler->value] = $message;
            $this->capabilities = null;
            $next = $this->settings->effectiveUpscaler($this->knownCapabilities());
            fwrite(STDERR, "[VioRenderer3D] {$upscaler->label()} failed, falling back to {$next->label()}: {$message}\n");
        }
        $this->capabilities = null;
        $this->nativeUpscaler?->release();
        // The render size may change with the technique; history is useless.
        $this->offscreenDirty = true;
        $this->temporalCamera->reset('upscaler-fallback');
    }

    /**
     * A temporal technique is selected: TAA, or an upscaler that resolves to a
     * temporal one on this renderer.
     */
    private function temporalRequested(): bool
    {
        return $this->settings->antiAliasing === AntiAliasing::Taa
            || $this->settings->effectiveUpscaler($this->knownCapabilities())->isTemporal();
    }

    /**
     * Whether this backend can run the temporal path (probed once): the MRT
     * scene path, sampling the depth of a colour target (the resolve reads the
     * MRT depth) and the RG16F / R8 attachment formats. PHPOLYGON_VIO_TEMPORAL=0
     * switches it off.
     */
    private function temporalSupported(): bool
    {
        if ($this->temporalSupported !== null) {
            return $this->temporalSupported;
        }
        return $this->temporalSupported = getenv('PHPOLYGON_VIO_TEMPORAL') !== '0'
            && $this->mrtSupported()
            && defined('VIO_RT_DEPTH')
            && defined('VIO_FORMAT_RG16F')
            && defined('VIO_FORMAT_R8')
            && defined('VIO_FEATURE_RENDER_TARGET_DEPTH_SAMPLE')
            && vio_supports_feature($this->ctx, (int) constant('VIO_FEATURE_RENDER_TARGET_DEPTH_SAMPLE'));
    }

    /**
     * The temporal path runs this frame: requested, supported, the motion
     * shaders compiled and the scene goes through the offscreen target the
     * present stage resolves (never for renderToImage()).
     */
    private function temporalWantedThisFrame(): bool
    {
        return $this->offscreenActive
            && $this->temporalRequested()
            && $this->temporalSupported()
            && $this->ensureMotionShaders();
    }

    /** Compile the PHPOLYGON_MOTION variant of the MRT mesh program once; false when it fails. */
    private function ensureMotionShaders(): bool
    {
        if (isset($this->shaderCache['default_mrt_mv'])) {
            return true;
        }
        if (!$this->mrtSupported() || !isset($this->shaderCache['default_mrt'])) {
            return false;
        }
        try {
            $this->compileShaderFromFiles('default_mrt_mv', 'mesh3d.vert.glsl', 'mesh3d.frag.glsl', true, true);
        } catch (\RuntimeException $e) {
            $this->temporalSupported = false;
            fwrite(STDERR, "[VioRenderer3D] motion-vector shaders unavailable, temporal AA is off: {$e->getMessage()}\n");
            return false;
        }
        // Variants compiled before the first temporal frame (the grid-less base twin among them)
        // lack their motion twin: a pipeline built on the missing program is a native crash.
        foreach (array_keys($this->shaderCache) as $id) {
            if (str_starts_with((string) $id, 'default_mrt@')) {
                $this->ensureVariantCompiled(substr((string) $id, strlen('default_mrt@')));
            }
        }
        return true;
    }

    /**
     * Jitter the frame's camera and upload nothing yet: currentProjectionMatrix
     * becomes the jittered copy every scene pass rasterises with (sky, opaque,
     * transparent, outlines); shadow and environment passes use their own
     * matrices and stay unjittered.
     */
    private function beginTemporalFrame(int $renderW, int $renderH): void
    {
        $view = $this->currentViewMatrix;
        $projection = $this->cameraProjectionMatrix;
        if ($view === null || $projection === null) {
            return;
        }
        $this->temporalFrame = $this->temporalCamera->begin(
            $view,
            $projection,
            $this->cameraCutThisFrame,
            $renderW,
            $renderH,
            max(1, $this->backbufferWidth),
            max(1, $this->backbufferHeight),
            true,
            $this->globalTime,
            // A native upscaler names its own jitter cycle.
            $this->nativeUpscaler?->jitterPhases(),
        );
        $this->currentProjectionMatrix = $this->temporalFrame->jitter->projection;
    }

    /**
     * Per-frame motion uniforms on the bound MRT mesh program (uploadFrameUniforms).
     * u_has_prev starts at 0; drawMeshCommand raises it for moved entities.
     */
    private function uploadMotionUniforms(): void
    {
        $frame = $this->temporalFrame;
        if (!$this->motionThisFrame || $frame === null) {
            return;
        }
        if ($this->perfProgramCache && $this->programHolds('motion')) {
            // Only the flag a moved draw raised is put back.
            vio_set_uniform($this->ctx, 'u_has_prev', 0);
            $this->lastHasPrev = 0;
            return;
        }
        $this->markProgram('motion');
        $renderW = max(1, $this->mrtWidth);
        $displayW = max(1, $this->backbufferWidth);
        $this->setUniforms([
            'u_curr_view_proj' => $frame->jitter->unjitteredViewProjection->toArray(),
            'u_prev_view_proj' => $frame->prevViewProjection->toArray(),
            'u_time_prev'      => $this->programTime($frame->prevTime),
            'u_has_prev'       => 0,
            'u_motion_flip_y'  => $this->conventions()->flipRenderTargetClipY() ? -1.0 : 1.0,
            // FSR / DLSS guidance: log2(render / display) - 1.
            'u_mip_bias'       => log($renderW / $displayW, 2) - 1.0,
        ]);
        $this->lastHasPrev = 0;
    }

    /**
     * Capability-gate a requested Fieldtracing tier. ProbesOnly needs no GPU
     * feature (analytic hemisphere ambient in the mesh shader). SdfOcclusion /
     * SdfBounce sample a baked SDF volume (3D texture) via the separate trace
     * pass; on a backend without 3D-texture support they degrade to the highest
     * runnable tier. Gating is against capabilities, never backend names.
     */
    private function gateFieldtracing(Quality\FieldtracingMode $mode): Quality\FieldtracingMode
    {
        while (($mode === Quality\FieldtracingMode::SdfOcclusion
                || $mode === Quality\FieldtracingMode::SdfBounce)
               && !$this->supportsTexture3D()) {
            $mode = $mode->degraded();
        }
        return $mode;
    }

    private function supportsTexture3D(): bool
    {
        return defined('VIO_FEATURE_TEXTURE_3D')
            && vio_supports_feature($this->ctx, VIO_FEATURE_TEXTURE_3D);
    }

    private function fieldtracingModeCode(Quality\FieldtracingMode $mode): int
    {
        return match ($mode) {
            Quality\FieldtracingMode::Off          => 0,
            Quality\FieldtracingMode::ProbesOnly   => 1,
            Quality\FieldtracingMode::SdfOcclusion => 2,
            Quality\FieldtracingMode::SdfBounce    => 3,
        };
    }

    /**
     * Upload a baked SDF volume (SetFieldtracingVolume) to a 3D texture, caching
     * by version so re-emitting the command every frame is cheap. Stores the
     * world transform for the trace pass.
     */
    private function ingestSdfVolume(Command\SetFieldtracingVolume $cmd): void
    {
        $this->sdfVolOrigin = $cmd->origin;
        $this->sdfVolSize   = $cmd->size;
        $this->sdfVolRange  = $cmd->range;

        if ($this->sdfVolumeTex !== null && $this->sdfVolumeVersion === $cmd->version) {
            return; // unchanged — keep the cached upload
        }
        if (!function_exists('vio_texture_3d') || !$this->supportsTexture3D()) {
            return; // backend can't store a 3D volume; tier degrades to ProbesOnly
        }

        $tex = vio_texture_3d($this->ctx, [
            'data'   => $cmd->data,
            'width'  => $cmd->width,
            'height' => $cmd->height,
            'depth'  => $cmd->depth,
            'filter' => VIO_FILTER_LINEAR,
            'wrap'   => VIO_WRAP_CLAMP,
        ]);
        if ($tex !== false) {
            $this->sdfVolumeTex = $tex;
            $this->sdfVolumeVersion = $cmd->version;
        }
    }

    /**
     * Upload a baked coloured irradiance probe field (SetFieldtracingProbes) to
     * three 3D textures (R/G/B SH-L1 coeffs), cached by version. Sampled in the
     * mesh shader (ProbesOnly+ tiers), so it works on any backend with 3D-texture
     * support, not just D3D.
     */
    private function ingestProbeField(Command\SetFieldtracingProbes $cmd): void
    {
        $this->probeOrigin = $cmd->origin;
        $this->probeSize   = $cmd->size;
        $this->probeRange  = $cmd->range;

        if ($this->probeTex !== null && $this->probeFieldVersion === $cmd->version) {
            return;
        }
        if (!function_exists('vio_texture_3d') || !$this->supportsTexture3D()) {
            return;
        }

        // The three volumes one after the other along z: slices are stored z-major,
        // so concatenating the data stacks them. The shader keeps each lookup inside
        // its own block (linear filtering never mixes two channels).
        $tex = vio_texture_3d($this->ctx, [
            'data'   => $cmd->dataR . $cmd->dataG . $cmd->dataB,
            'width'  => $cmd->width,
            'height' => $cmd->height,
            'depth'  => $cmd->depth * 3,
            'filter' => VIO_FILTER_LINEAR,
            'wrap'   => VIO_WRAP_CLAMP,
        ]);
        if ($tex !== false) {
            $this->probeTex = $tex;
            $this->probeFieldVersion = $cmd->version;
            $this->probeDims = [$cmd->width, $cmd->height, $cmd->depth];
            $this->rtProbeKey = '';
        }
    }

    /**
     * The G-buffer effects (SSAO, SDF-AO, SSR) and the FP16 scene target they read:
     * every backend vio transpiles for - D3D11/D3D12, Vulkan, Metal. Their depth range
     * and render-target origin are the same once php-vio remapped clip z and flipped
     * clip y ({@see BackendConventions}); the passes take their flips from there. The
     * OpenGL backend keeps the forward surrogates (curvature AO, wetness, LDR target).
     * PHPOLYGON_VIO_PARITY=0 restores the former Direct3D-only gate, for A/B images.
     */
    private function screenSpaceEffectsSupported(): bool
    {
        if (getenv('PHPOLYGON_VIO_PARITY') === '0') {
            return $this->conventions()->isDirect3D();
        }
        return !$this->conventions()->isOpenGL();
    }

    /**
     * Backends the real SSAO chain runs on: every backend vio transpiles for. Vulkan and
     * Metal joined once the SSAO pass filtered the G-buffer itself
     * ({@see self::SSAO_SHADER_FILTER_BACKENDS}). PHPOLYGON_SSAO=1 runs it on every
     * transpiling backend anyway, =0 nowhere.
     */
    private const SSAO_BACKENDS = ['d3d11', 'd3d12', 'vulkan', 'metal'];

    /**
     * Backends whose SSAO pass filters the G-buffer in the shader (texelFetch, float
     * weights) instead of through the sampler. Every tap of the pass lands between
     * texels; Metal samples render-target textures NEAREST (streaks along the rows of a
     * far, flat surface), the coarse weights of hardware bilinear filtering leave speckle
     * there on Vulkan and D3D12 alike (measured on an RTX 2080). WARP filters precisely and
     * never shows it. PHPOLYGON_SSAO_FILTER=0 restores the sampler (frames of v0.96.1 on
     * Direct3D), =1 forces the shader filter on every backend.
     */
    private const SSAO_SHADER_FILTER_BACKENDS = ['d3d11', 'd3d12', 'vulkan', 'metal'];

    /** Whether the SSAO pass filters the G-buffer in the shader on $backend. */
    public static function ssaoFiltersInShader(string $backend): bool
    {
        $forced = getenv('PHPOLYGON_SSAO_FILTER');
        if ($forced === '0' || $forced === '1') {
            return $forced === '1';
        }
        return in_array($backend, self::SSAO_SHADER_FILTER_BACKENDS, true);
    }

    /** Whether the real SSAO chain runs on $backend (a vio backend name). */
    public static function ssaoRunsOn(string $backend): bool
    {
        if ($backend === 'opengl') {
            return false;
        }
        return getenv('PHPOLYGON_SSAO') === '1' || in_array($backend, self::SSAO_BACKENDS, true);
    }

    /**
     * Backends whose mesh shader evaluates its sine hash with a pinned operation order
     * (`PHPOLYGON_PRECISE_HASH`, see `hash21` in vio/mesh3d.frag). On Vulkan the driver
     * rounds the same lattice point differently depending on how it was reached, so value
     * noise breaks at every cell edge and the bump / noise normal patterns read as
     * per-pixel grain. D3D12 too, less often - and there the rounding also follows the
     * program: a material drawn by a variant or a slimmer base program shaded the noise
     * of the default surface detail differently (NVIDIA). D3D11 gives the plain and the
     * pinned hash byte for byte and stays plain; Metal is unmeasured.
     * PHPOLYGON_PRECISE_HASH=0 switches it off, =1 on for every backend.
     */
    private const PRECISE_HASH_BACKENDS = ['vulkan', 'd3d12'];

    /** Whether the mesh shader is compiled with the order-pinned hash on $backend (a vio backend name). */
    public static function preciseHashOn(string $backend): bool
    {
        $env = getenv('PHPOLYGON_PRECISE_HASH');
        if ($env === '0' || $env === '1') {
            return $env === '1';
        }
        return in_array($backend, self::PRECISE_HASH_BACKENDS, true);
    }

    /** SdfOcclusion / SdfBounce trace pass: with a volume present, where the G-buffer effects run. */
    private function sdfAoEnabledThisFrame(): bool
    {
        if (getenv('PHPOLYGON_SDF_AO') === '0') {
            return false;
        }
        return ($this->frameFtMode === Quality\FieldtracingMode::SdfOcclusion
                || $this->frameFtMode === Quality\FieldtracingMode::SdfBounce)
            && $this->sdfVolumeTex !== null
            && $this->sdfVolOrigin !== null
            && $this->sdfVolSize !== null
            && $this->screenSpaceEffectsSupported();
    }

    private function ensureSdfAoTarget(): void
    {
        $w = max(1, $this->backbufferWidth);
        $h = max(1, $this->backbufferHeight);
        if ($this->sdfAoTarget !== null && $this->sdfAoWidth === $w && $this->sdfAoHeight === $h) {
            return;
        }
        // Full-res (matches the G-buffer it reconstructs from). RGBA8 default —
        // R=AO, G=shadow are all the channels the pass and its blur need.
        $this->sdfAoTarget     = vio_render_target($this->ctx, ['width' => $w, 'height' => $h]) ?: null;
        $this->sdfAoBlurTarget = vio_render_target($this->ctx, ['width' => $w, 'height' => $h]) ?: null;
        $this->sdfAoWidth = $w;
        $this->sdfAoHeight = $h;
    }

    /**
     * Screen-space SDF AO + soft sun-shadow. Reconstructs world position/normal
     * from the G-buffer, samples the baked SDF volume, writes R=AO, G=shadow to
     * sdfAoTarget. The mesh shader samples it during the opaque/transparent pass.
     *
     * @param array{dirLights: list<SetDirectionalLight>, ftAoRadius: float, ...} $frameState
     */
    private function renderSdfAoPass(array $frameState, ?VioTexture $gbufferTex = null): void
    {
        $this->sdfAoActiveThisFrame = false;

        if (!$this->sdfAoEnabledThisFrame()) {
            $this->renderBakedLightPass($frameState, $gbufferTex);
            return;
        }

        // Legacy path: the G-buffer built by renderSsaoPass; MRT path: attachment 3
        // of the scene MRT target, handed in by renderAoFromMrt().
        if ($gbufferTex === null && $this->gbufferTarget !== null) {
            $gbufferTex = vio_render_target_texture($this->gbufferTarget);
        }
        if ($gbufferTex === null || $this->screenQuad === null
            || $this->currentProjectionMatrix === null || $this->currentViewMatrix === null
            || $this->sdfVolumeTex === null || $this->sdfVolOrigin === null || $this->sdfVolSize === null) {
            return;
        }

        // Capture into locals before any method call (which would void the
        // null-narrowing PHPStan derived from the guard above).
        $quad    = $this->screenQuad;
        $volTex  = $this->sdfVolumeTex;
        $origin  = $this->sdfVolOrigin;
        $size    = $this->sdfVolSize;
        $proj    = $this->currentProjectionMatrix->toArray();
        $invView = $this->currentViewMatrix->inverse()->toArray();

        $this->ensureSdfAoTarget();
        $target = $this->sdfAoTarget;
        $blur   = $this->sdfAoBlurTarget;
        if ($target === null || $blur === null) {
            return;
        }

        $w = max(1, $this->sdfAoWidth);
        $h = max(1, $this->sdfAoHeight);
        $uvFlipY = $this->conventions()->flipRenderTargetClipY() ? -1.0 : 1.0;

        // Sun direction (toward the sun) from the primary directional light.
        $sun = [0.0, 1.0, 0.0];
        if (isset($frameState['dirLights'][0])) {
            $d = $frameState['dirLights'][0]->direction;
            $len = sqrt($d->x * $d->x + $d->y * $d->y + $d->z * $d->z) ?: 1.0;
            $sun = [-$d->x / $len, -$d->y / $len, -$d->z / $len];
        }

        vio_bind_render_target($this->ctx, $target);
        vio_viewport($this->ctx, 0, 0, $w, $h);
        vio_clear($this->ctx, 1, 1, 0, 1);
        $this->bindPostProcessPipeline('sdf_ao');

        // The 3D volume goes to slot 0 and the 2D G-buffer to slot 1: binding the
        // sampler3D as the FIRST sampler matches the working standalone volume
        // pipeline; mixing it after a sampler2D mis-binds on the D3D sampler table.
        vio_bind_texture($this->ctx, $volTex, 0);
        vio_set_uniform($this->ctx, 'u_sdf_volume', 0);
        vio_bind_texture($this->ctx, $gbufferTex, 1);
        vio_set_uniform($this->ctx, 'u_gbuffer', 1);

        vio_set_uniform($this->ctx, 'u_proj00', $proj[0]);
        vio_set_uniform($this->ctx, 'u_proj11', $proj[5]);
        vio_set_uniform($this->ctx, 'u_uv_flip_y', $uvFlipY);
        vio_set_uniform($this->ctx, 'u_inv_view', $invView);
        vio_set_uniform($this->ctx, 'u_sun_dir', $sun);
        vio_set_uniform($this->ctx, 'u_vol_origin', [$origin->x, $origin->y, $origin->z]);
        vio_set_uniform($this->ctx, 'u_vol_size', [$size->x, $size->y, $size->z]);
        vio_set_uniform($this->ctx, 'u_vol_range', $this->sdfVolRange);
        vio_set_uniform($this->ctx, 'u_ao_radius', (float) $frameState['ftAoRadius']);
        vio_draw($this->ctx, $quad);
        vio_unbind_render_target($this->ctx);

        // --- Bilateral blur: smooth the coarse-voxel mottle, keep edges crisp ---
        // The raw SDF-AO target carries quantised, voxel-grid-aligned noise on
        // flat surfaces standing near baked geometry (the field is metres per
        // voxel). A depth-aware box blur (guarded on the G-buffer's linear view
        // depth) averages that mottle while NOT bleeding contact AO/shadow across
        // geometry silhouettes. R=AO and G=shadow are blurred INDEPENDENTLY, so
        // the mesh pass still reads (AO, shadow) in (R, G). The 2D G-buffer is
        // bound first (slot 0) here — this pass has no sampler3D, so the D3D
        // sampler-table ordering caveat above does not apply.
        vio_bind_render_target($this->ctx, $blur);
        vio_viewport($this->ctx, 0, 0, $w, $h);
        vio_clear($this->ctx, 1, 1, 0, 1);
        $this->bindPostProcessPipeline('sdf_ao_blur');
        vio_bind_texture($this->ctx, $gbufferTex, 0);
        vio_set_uniform($this->ctx, 'u_gbuffer', 0);
        vio_bind_texture($this->ctx, vio_render_target_texture($target), 1);
        vio_set_uniform($this->ctx, 'u_source', 1);
        vio_set_uniform($this->ctx, 'u_texel', [1.0 / $w, 1.0 / $h]);
        vio_draw($this->ctx, $quad);
        vio_unbind_render_target($this->ctx);

        $this->sdfAoActiveThisFrame = true;
        $this->gpuMark('sdfao');
    }

    /**
     * Upload the baked light volume (SetBakedLight) to a 3D texture, once per version.
     */
    private function ingestBakedLight(Command\SetBakedLight $cmd): void
    {
        $this->bakedLight = $cmd;
        if ($this->bakedLightTex !== null && $this->bakedLightVersion === $cmd->version) {
            return;
        }
        if (!function_exists('vio_texture_3d') || !$this->supportsTexture3D()) {
            return;
        }
        $tex = vio_texture_3d($this->ctx, [
            'data'   => $cmd->data,
            'width'  => $cmd->width,
            'height' => $cmd->height,
            'depth'  => $cmd->depth,
            'filter' => VIO_FILTER_LINEAR,
            'wrap'   => VIO_WRAP_CLAMP,
        ]);
        if ($tex !== false) {
            $this->bakedLightTex = $tex;
            $this->bakedLightVersion = $cmd->version;
        }
    }

    /** Baked light lookup: setting on, a volume uploaded, the live SDF trace not running, G-buffer effects available. */
    private function bakedLightEnabledThisFrame(): bool
    {
        if (getenv('PHPOLYGON_BAKED_LIGHT') === '0') {
            return false;
        }
        return $this->settings->bakedLight
            && $this->bakedLightTex !== null
            && $this->bakedLight !== null
            && isset($this->shaderCache['baked_light'])
            && !$this->sdfAoEnabledThisFrame()
            && $this->screenSpaceEffectsSupported();
    }

    /** Whether the baked light lookup ran this frame (tests, debug overlays). */
    public function bakedLightActive(): bool
    {
        return $this->bakedLightActiveThisFrame;
    }

    /**
     * Baked light (shader plan 3.3): look the light volume up per pixel from the
     * G-buffer and write AO / sun shadow straight into the target the mesh pass and
     * the composite read for the SDF trace (already smooth - no blur pass).
     *
     * @param array{dirLights: list<SetDirectionalLight>, ...} $frameState
     */
    private function renderBakedLightPass(array $frameState, ?VioTexture $gbufferTex): void
    {
        $this->bakedLightActiveThisFrame = false;
        if (!$this->bakedLightEnabledThisFrame()) {
            return;
        }
        if ($gbufferTex === null && $this->gbufferTarget !== null) {
            $gbufferTex = vio_render_target_texture($this->gbufferTarget);
        }
        $cmd = $this->bakedLight;
        $volTex = $this->bakedLightTex;
        if ($gbufferTex === null || $cmd === null || $volTex === null || $this->screenQuad === null
            || $this->currentProjectionMatrix === null || $this->currentViewMatrix === null) {
            return;
        }
        $quad = $this->screenQuad;
        $proj = $this->currentProjectionMatrix->toArray();
        $invView = $this->currentViewMatrix->inverse()->toArray();
        $this->ensureSdfAoTarget();
        $target = $this->sdfAoBlurTarget;
        if ($target === null) {
            return;
        }

        // The baked sun term fits the baked direction only: full within 5 degrees of
        // the live sun, gone at 25.
        $sunFit = 0.0;
        if (isset($frameState['dirLights'][0])) {
            $d = $frameState['dirLights'][0]->direction;
            $b = $cmd->towardSun;
            $ld = sqrt($d->x ** 2 + $d->y ** 2 + $d->z ** 2) ?: 1.0;
            $lb = sqrt($b->x ** 2 + $b->y ** 2 + $b->z ** 2) ?: 1.0;
            $cos = -($d->x * $b->x + $d->y * $b->y + $d->z * $b->z) / ($ld * $lb);
            $lo = cos(deg2rad(25.0));
            $hi = cos(deg2rad(5.0));
            $t = max(0.0, min(1.0, ($cos - $lo) / ($hi - $lo)));
            $sunFit = $t * $t * (3.0 - 2.0 * $t);
        }

        $w = max(1, $this->sdfAoWidth);
        $h = max(1, $this->sdfAoHeight);
        vio_bind_render_target($this->ctx, $target);
        vio_viewport($this->ctx, 0, 0, $w, $h);
        vio_clear($this->ctx, 1, 1, 0, 1);
        $this->bindPostProcessPipeline('baked_light');
        vio_bind_texture($this->ctx, $volTex, 0);
        vio_set_uniform($this->ctx, 'u_light_volume', 0);
        vio_bind_texture($this->ctx, $gbufferTex, 1);
        vio_set_uniform($this->ctx, 'u_gbuffer', 1);
        vio_set_uniform($this->ctx, 'u_proj00', $proj[0]);
        vio_set_uniform($this->ctx, 'u_proj11', $proj[5]);
        vio_set_uniform($this->ctx, 'u_uv_flip_y', $this->conventions()->flipRenderTargetClipY() ? -1.0 : 1.0);
        vio_set_uniform($this->ctx, 'u_inv_view', $invView);
        vio_set_uniform($this->ctx, 'u_vol_origin', [$cmd->origin->x, $cmd->origin->y, $cmd->origin->z]);
        vio_set_uniform($this->ctx, 'u_vol_size', [$cmd->size->x, $cmd->size->y, $cmd->size->z]);
        vio_set_uniform($this->ctx, 'u_bl_params', [
            max(0.0, min(1.0, $cmd->skyStrength)),
            max(0.0, min(1.0, $cmd->sunStrength)) * $sunFit,
            $cmd->sunFadeStart,
            $cmd->sunFadeEnd,
        ]);
        vio_draw($this->ctx, $quad);
        vio_unbind_render_target($this->ctx);

        $this->sdfAoActiveThisFrame = true;
        $this->bakedLightActiveThisFrame = true;
        $this->gpuMark('baked_light');
    }

    /** Bind the SDF-AO screen map (or white fallback) for the mesh pass. */
    private function uploadSdfAoUniforms(): void
    {
        // Sample the BLURRED target (raw sdfAoTarget carries coarse-voxel mottle).
        $enabled = $this->sdfAoActiveThisFrame && $this->sdfAoBlurTarget !== null;
        if ($enabled) {
            $tex = vio_render_target_texture($this->sdfAoBlurTarget);
        } else {
            $this->ensureWhiteTexture();
            $tex = $this->whiteTexture;
        }
        $uniforms = !($this->perfProgramCache && $this->programHolds('sdfao'));
        $this->markProgram('sdfao');
        if ($tex !== null) {
            vio_bind_texture($this->ctx, $tex, self::SDF_AO_SAMPLER_SLOT);
            if ($uniforms) {
                vio_set_uniform($this->ctx, 'u_sdf_ao_map', self::SDF_AO_SAMPLER_SLOT);
            }
        }
        if ($uniforms) {
            vio_set_uniform($this->ctx, 'u_sdf_ao_enabled', $enabled ? 1.0 : 0.0);
        }
    }

    /**
     * Drop every program and pipeline so the next warm compiles them anew. Everything
     * that remembers "this program is built" goes with them.
     */
    private function dropAllPrograms(): void
    {
        $this->dropMeshPrograms();
        $this->pendingRebuild = null;
        $this->shaderCache = [];
        $this->pipelineCache = [];
        $this->programSources = [];
        $this->fullscreenPassState = [];
        $this->ssgiShadersReady = null;
        $this->shadersWarmed = false;
        $this->postProgramsPending = true;
        $this->resetDrawStateCache();
    }

    /** The programs were dropped and the post programs (constructor-built) are not back yet. */
    private bool $postProgramsPending = false;

    /**
     * Perform any deferred render-target release/realloc requested by
     * applySettings(). Runs at the START of beginFrame(), BEFORE vio_begin()
     * opens the next frame's command list and before anything is bound — the
     * only point where the previous frame's GPU work (which referenced these
     * targets) is guaranteed submitted and php-vio's destroy path can safely
     * wait_for_gpu() before freeing the underlying ID3D12Resource.
     *
     * See the $offscreenDirty / $shadowDirty field documentation for the full
     * D3D12 resource-lifetime rationale.
     */
    private function applyDeferredSettings(): void
    {
        if ($this->pointShadowArrayDirty) {
            $this->pointShadowArrayDirty = false;
            $this->pointShadowArray = null;
            $this->pointShadowArrayFace = 0;
            $this->pointShadowArrayLayers = 0;
            $this->pointShadowPlanner?->invalidate();
        }
        // While the game defers program refreshes it drives the rebuild itself, one program
        // per step (warmMaterialPrograms()): the window must keep answering, and a cold
        // shader cache makes this one frame last minutes.
        if ($this->shaderRebuild && !$this->programRefreshDeferred) {
            // A setting compiled into the programs changed (bindless materials, ray
            // query): drop every program and pipeline and compile anew. The lazily
            // built ones (variants, twins, MRT) follow on first use.
            $this->shaderRebuild = false;
            $this->dropAllPrograms();
            $this->warmShaders();
            // The post programs come from the constructor, no warm brings them back.
            $this->compilePostProcessPrograms();
            $this->postProgramsPending = false;
            $this->effectRebuild = false;
        }
        if ($this->postProgramsPending && $this->shadersWarmed && !$this->programRefreshDeferred) {
            // A stepped rebuild that was abandoned after its mesh programs.
            $this->postProgramsPending = false;
            $this->compilePostProcessPrograms();
        }
        if ($this->effectRebuild && !$this->programRefreshDeferred) {
            // An effect switch changed: only the mesh programs carry effect guards.
            $this->effectRebuild = false;
            if (isset($this->shaderCache['default'])) {
                $this->rebuildMeshPrograms();
            }
        }
        if ($this->shadowDirty) {
            $this->shadowDirty = false;
            // initShadowMap() releases the old cascade targets (cascadeShadowTargets
            // = []) and allocates new ones at the current tier — or clears them when
            // the tier is Off. Doing it here (not lazily inside renderShadowPass)
            // keeps the free off the open command list.
            $this->adoptCascadeLayout();
            $this->initShadowMap();
        }

        if ($this->offscreenDirty) {
            $this->offscreenDirty = false;
            // resizeOffscreenIfNeeded() rebuilds the offscreen target to the new
            // size/samples/HDR format, or releases it when the offscreen pipeline
            // is no longer active. No-op until the backbuffer size is known.
            $this->resizeOffscreenIfNeeded();
        }
    }

    public function getSettings(): GraphicsSettings
    {
        return $this->settings;
    }

    public function setTextureManager(VioTextureManager $textureManager): void
    {
        $this->textureManager = $textureManager;
    }

    /**
     * Decide whether the offscreen pipeline is needed and bind the target.
     * Called from beginFrame() so the 3D pass renders into the offscreen
     * render target. Returns silently when the fast path applies
     * (renderScale == 1.0 AND AntiAliasing == Off), keeping behaviour
     * identical to pre-Phase-1.5 frames at default settings.
     */
    /**
     * Bind the scene target in frameOpened() instead of beginFrame(). The engine loop
     * calls beginFrame() before vio_begin(), so settings can reallocate targets while
     * no command list is open; but on Vulkan php-vio takes a target bound before
     * vio_begin() for a frame that is never presented, and the whole frame stays
     * black. Callers that open the frame themselves first keep the old behaviour.
     */
    public function deferSceneTargetBind(): void
    {
        $this->deferSceneTargetBind = true;
    }

    /**
     * The frame is open (vio_begin() ran): bind the scene target beginFrame() prepared,
     * and clear it to opaque black - what the 2D renderer's clear after vio_begin()
     * used to do to it while it was already bound.
     */
    public function frameOpened(): void
    {
        if (!$this->sceneTargetBindPending) {
            return;
        }
        $this->sceneTargetBindPending = false;
        if ($this->offscreenTarget === null) {
            return;
        }
        $this->offscreenTarget->bindForDraw();
        vio_viewport($this->ctx, 0, 0, $this->offscreenTarget->width(), $this->offscreenTarget->height());
        vio_clear($this->ctx, 0.0, 0.0, 0.0, 1.0);
    }

    private bool $deferSceneTargetBind = false;

    private bool $sceneTargetBindPending = false;

    private function beginOffscreenIfRequired(): void
    {
        $this->sceneTargetBindPending = false;
        if (!$this->offscreenIsActive()) {
            $this->offscreenActive = false;
            return;
        }

        $this->ensureOffscreenTarget();
        if ($this->offscreenTarget === null || !$this->offscreenTarget->isAllocated()) {
            $this->offscreenActive = false;
            return;
        }

        if ($this->fxaaSelected() && $this->fxaaPass === null) {
            $this->fxaaPass = new VioFxaaPass($this->ctx);
        }

        $this->offscreenActive = true;
        if ($this->deferSceneTargetBind) {
            $this->sceneTargetBindPending = true;
            return;
        }
        $this->offscreenTarget->bindForDraw();
        vio_viewport($this->ctx, 0, 0, $this->offscreenTarget->width(), $this->offscreenTarget->height());
    }

    /**
     * Recompute target size when applySettings() flips render scale or AA mode.
     * No-op until the backbuffer dimensions are known (typically after the
     * first beginFrame()).
     */
    private function resizeOffscreenIfNeeded(): void
    {
        if ($this->backbufferWidth <= 0 || $this->backbufferHeight <= 0) {
            return;
        }

        if (!$this->offscreenIsActive()) {
            $this->offscreenTarget?->release();
            return;
        }

        $this->ensureOffscreenTarget();
    }

    private function ensureOffscreenTarget(): void
    {
        if ($this->backbufferWidth <= 0 || $this->backbufferHeight <= 0) {
            return;
        }

        if ($this->offscreenTarget === null) {
            $this->offscreenTarget = new VioOffscreenTarget($this->ctx);
        }

        [$targetW, $targetH] = $this->sceneRenderSize();
        $samples = max(1, $this->settings->antiAliasing->sampleCount());

        $this->offscreenTarget->resize($targetW, $targetH, $samples, $this->offscreenIsHdr());
    }

    /**
     * Whether the current settings give this backend an FP16 (linear-HDR) scene target.
     * False with GraphicsSettings::$hdr off and on OpenGL, where bloom has only the
     * tonemapped RGBA8 image to read and a bright light grows no wide halo.
     */
    public function hdrSceneActive(): bool
    {
        return $this->offscreenIsHdr();
    }

    /**
     * Whether the offscreen scene target should be FP16 (linear-HDR) this frame.
     *
     * True on every backend vio transpiles for (screenSpaceEffectsSupported()), where
     * the php-vio pipeline 'hdr' flag matches the pipeline's output format to the
     * target (see bindPipeline()). OpenGL keeps the RGBA8 offscreen target and
     * inline-tonemapped geometry.
     *
     * Player-controlled: HDR is now an explicit graphics setting
     * ($settings->hdr), no longer derived from bloom. HDR on → FP16 scene +
     * tonemap-on-resolve, so bloom (if enabled) is real HDR bloom extracted from
     * the unclamped highlights. HDR off → legacy RGBA8 offscreen with inline
     * tonemapping (u_linear_output=0), so bloom (if enabled) is the cheaper LDR
     * bloom. Render-scale / FXAA still drive the offscreen pipeline independently.
     */
    private function offscreenIsHdr(): bool
    {
        if (getenv('PHPOLYGON_VIO_HDR') === '0') {
            return false; // escape hatch: force the legacy LDR offscreen target
        }
        return $this->settings->hdr && $this->screenSpaceEffectsSupported();
    }

    private function offscreenIsActive(): bool
    {
        // renderToImage() draws straight into the caller's render target; the
        // render-scale / AA offscreen pipeline would present into the swapchain
        // instead and the read-back would miss the scene.
        if ($this->renderingToImage) {
            return false;
        }
        // The render-scale + AA offscreen pipeline. It was hard-disabled for a
        // long time because the present blit rendered black — the real cause was
        // a php-vio bug: vio_pipeline built the vertex input layout from shader
        // reflection WITHOUT sorting by location, so postprocess.vert's
        // (a_uv@loc1, a_position@loc0) got swapped offsets and the fullscreen
        // quad collapsed to a point. Fixed in php-vio (sort by location) plus the
        // screenQuad UV V-flip, so the pipeline is correct now and runs whenever
        // AA or render-scale actually need an intermediate target. Escape hatch:
        // PHPOLYGON_VIO_OFFSCREEN=0 forces the legacy direct-to-swapchain path.
        if (getenv('PHPOLYGON_VIO_OFFSCREEN') === '0') {
            return false;
        }
        // Any effect that needs an intermediate scene texture forces the
        // offscreen path: FXAA/TAA, render-scale, or bloom (which extracts from
        // the rendered scene). Each is individually toggleable via GraphicsSettings.
        return $this->settings->antiAliasing !== AntiAliasing::Off
            || $this->settings->effectiveRenderScale($this->knownCapabilities()) !== 1.0
            || $this->settings->bloom
            || $this->temporalRequested()
            || $this->fullscreenPassWanted()
            || $this->settings->accessibility->changesImage($this->focusRegion !== null)
            || $this->imageLook !== null
            || ProcModeShaderRegistry::sceneDepthRequired();
    }

    /**
     * Present the offscreen target to the swapchain at backbuffer resolution.
     *
     * For AntiAliasing::Fxaa we run a fullscreen FXAA pass that samples the
     * offscreen colour. For other AA modes (or AA::Off with renderScale != 1)
     * we use a passthrough blit shader; the bilinear sampler handles the
     * up/downscale implicitly when source and destination dimensions differ.
     *
     * Caller (endFrame()) only invokes this when offscreenActive is true.
     */
    private function presentOffscreenIfActive(): void
    {
        if (!$this->offscreenActive) {
            return;
        }

        // Final-stage passes read the finished image: everything below draws into
        // an RGBA8 target instead of the swapchain, without the HDR10 encoding.
        $final = $this->enabledFullscreenPasses(PostStage::Final);
        $accessibility = $this->accessibilityThisFrame();
        $w = max(1, $this->backbufferWidth);
        $h = max(1, $this->backbufferHeight);
        if (($final !== [] || $accessibility !== null) && $this->screenQuad !== null) {
            $this->presentRedirect = $this->fullscreenPassTargets($w, $h, false)[2];
        }
        $pq = $this->postFinishParams();

        $this->presentScene();

        $redirect = $this->presentRedirect;
        $quad = $this->screenQuad;
        if ($redirect === null || $quad === null) {
            return;
        }
        $this->presentRedirect = null;
        vio_unbind_render_target($this->ctx);
        $image = $this->runFullscreenPasses(PostStage::Final, vio_render_target_texture($redirect), $w, $h, false, $quad);
        if ($accessibility !== null) {
            PerfProfiler::begin('render3d.post.a11y');
            $a11y = $this->settings->accessibility;
            // Seconds since the last frame the pass ran; a frame without it breaks the history.
            $dt = $this->accessibilityTime !== null ? $this->globalTime - $this->accessibilityTime : 0.0;
            $this->accessibilityTime = $this->globalTime;
            $uniforms = VioAccessibilityPass::uniforms($a11y);
            $uniforms['u_aspect'] = (float) $w / $h;
            $uniforms['u_vignette'] = 0.0;
            if ($a11y->comfortVignette > 0.0 && $this->currentViewMatrix !== null) {
                $this->comfortMotion ??= new ComfortMotion();
                $uniforms['u_vignette'] = $a11y->comfortVignette * $this->comfortMotion->update($this->currentViewMatrix, $dt, $this->comfortMinimum, $this->cameraCutThisFrame);
            }
            $focus = $this->focusRegion;
            $uniforms['u_focus_dim'] = $focus !== null ? $a11y->focusDim : 0.0;
            $uniforms['u_focus_min'] = $focus !== null ? [$focus->left, $focus->top] : [0.0, 0.0];
            $uniforms['u_focus_max'] = $focus !== null ? [$focus->right, $focus->bottom] : [1.0, 1.0];
            $uniforms['u_focus_feather'] = $focus->feather ?? 0.04;
            // The screen quad's v follows the target's row order (see the quad in
            // initPostProcess()): top-down where row 0 is the top, bottom-up on OpenGL.
            $uniforms['u_uv_top_down'] = $this->conventions()->flipRenderTargetClipY() ? 1.0 : 0.0;
            $image = $accessibility->apply($image, $w, $h, $quad, $uniforms, $a11y->needsLuminance(), $a11y->flashLimit, $dt) ?? $image;
            PerfProfiler::end();
            $this->gpuMark('post.a11y');
        }
        vio_viewport($this->ctx, 0, 0, $w, $h);
        $this->bindPostProcessPipeline('fullscreen_blit');
        vio_bind_texture($this->ctx, $image, 0);
        vio_set_uniform($this->ctx, 'u_source', 0);
        vio_set_uniform($this->ctx, 'u_output_pq', $pq['pq']);
        vio_set_uniform($this->ctx, 'u_paper_white', $pq['paperWhite']);
        vio_draw($this->ctx, $quad);
    }

    /** Bind where the last present pass of the frame draws: the swapchain, or the Final stage's input. */
    private function bindPresentOutput(int $w, int $h): void
    {
        if ($this->presentRedirect !== null) {
            vio_bind_render_target($this->ctx, $this->presentRedirect);
        }
        vio_viewport($this->ctx, 0, 0, $w, $h);
    }

    private function presentScene(): void
    {
        $target = $this->offscreenTarget;
        $quad   = $this->screenQuad;
        if ($target === null || $quad === null) {
            $this->offscreenActive = false;
            return;
        }

        $sceneTex = $target->texture();
        if ($sceneTex === null) {
            $this->offscreenActive = false;
            return;
        }

        // Unbind the offscreen target so subsequent draws hit the swapchain.
        $target->unbind();

        // Scene stage: what it produces goes back into the scene target, so every
        // reader after it - a native upscaler reads the target itself - gets it.
        if ($this->enabledFullscreenPasses(PostStage::Scene) !== []) {
            $image = $this->runFullscreenPasses(PostStage::Scene, $sceneTex, $target->width(), $target->height(), $target->isHdr(), $quad);
            $target->bindForDraw();
            vio_viewport($this->ctx, 0, 0, $target->width(), $target->height());
            $this->bindPostProcessPipeline('fullscreen_blit', $target->isHdr());
            vio_bind_texture($this->ctx, $image, 0);
            vio_set_uniform($this->ctx, 'u_source', 0);
            vio_set_uniform($this->ctx, 'u_output_pq', 0);
            vio_draw($this->ctx, $quad);
            $target->unbind();
        }

        // Temporal resolve (TAA / TAAU): after composite, SSR and outlines -
        // the finished scene colour - and before bloom, at display resolution.
        // From here on the resolve's output stands in for the scene colour.
        $temporal = false;
        if ($this->motionThisFrame) {
            PerfProfiler::begin($this->nativeUpscaler?->active() ? 'render3d.post.upscale' : 'render3d.post.taa');
            $resolved = $this->resolveTemporal($sceneTex, $target, $quad);
            PerfProfiler::end();
            if ($resolved !== null) {
                $sceneTex = $resolved;
                $temporal = true;
                $this->gpuMark($this->temporalUpscalerThisFrame === Quality\Upscaler::Taau ? 'taa' : 'upscale');
            }
        }

        $sceneW = $temporal ? max(1, $this->backbufferWidth) : $target->width();
        $sceneH = $temporal ? max(1, $this->backbufferHeight) : $target->height();
        $sceneTex = $this->runFullscreenPasses(
            PostStage::Display,
            $sceneTex,
            $sceneW,
            $sceneH,
            $temporal || $target->isHdr(),
            $quad,
        );

        $post = $this->postFinishParams();
        if ($this->presentRedirect !== null) {
            $post['pq'] = 0; // the blit behind the Final stage encodes
        }

        // Image look (SetImageLook): bloom, exposure, tonemap, LUT, ... in one finishing
        // draw; the present then takes its display-referred image like an LDR scene.
        $finished = $this->finishImageLook($sceneTex, $sceneW, $sceneH, $post['hdr'] === 1, $quad);
        if ($finished !== null) {
            $sceneTex = $finished;
            $bloomTex = null;
            $post['hdr'] = 0;
        } else {
            // Bloom (GraphicsSettings::$bloom): extract + blur the bright pixels of
            // the rendered scene; the present shader adds the glow back. Runs while
            // the offscreen colour is in shader-resource state (just unbound), and
            // leaves the swapchain bound for the present pass below.
            $bloomTex = $this->settings->bloom ? $this->renderBloom($sceneTex, $quad) : null;
            if ($bloomTex !== null) {
                $this->gpuMark('bloom');
            }
        }

        if ($temporal) {
            $this->presentTemporal($sceneTex, $quad, $bloomTex, $post);
            $this->offscreenActive = false;
            return;
        }

        if ($this->fsrApplies($target) && $this->presentWithFsr($sceneTex, $target, $quad, $bloomTex, $post)) {
            $this->offscreenActive = false;
            return;
        }

        // The look's sharpening (no upscaler sharpens on this path): the present draws into
        // an RGBA8 target, RCAS into the output.
        $sharpen = $this->lookSharpenTarget();
        $present = $post;
        if ($sharpen !== null) {
            $present['pq'] = 0;
            vio_bind_render_target($this->ctx, $sharpen);
            vio_viewport($this->ctx, 0, 0, max(1, $this->backbufferWidth), max(1, $this->backbufferHeight));
        } else {
            $this->bindPresentOutput($this->backbufferWidth, $this->backbufferHeight);
        }

        if ($this->fxaaSelected() && $this->fxaaPass !== null) {
            $this->fxaaPass->apply(
                $sceneTex, $target->width(), $target->height(), $quad,
                $bloomTex, $this->bloomIntensity, $present,
            );
        } else {
            $this->drawPassthrough($sceneTex, $quad, $bloomTex, $present);
        }

        if ($sharpen !== null && $this->imageLook !== null) {
            vio_unbind_render_target($this->ctx);
            $this->drawRcas(vio_render_target_texture($sharpen), $this->imageLook->sharpen, $post);
            $this->gpuMark('image.sharpen');
        }

        $this->offscreenActive = false;
    }

    /**
     * Run the image look's finishing draw over the scene colour ({@see PostProcess\ImageLook}):
     * bloom (mip chain or the single blur), auto exposure, then image_finish. Null while the
     * look is the default or the chain cannot run here; the present then works as in v0.97.
     */
    private function finishImageLook(VioTexture $scene, int $w, int $h, bool $linear, VioMesh $quad): ?VioTexture
    {
        $look = $this->imageLook;
        if ($look === null) {
            return null;
        }
        $this->imageChain ??= new PostProcess\VioImageChain($this->ctx, $this->conventions());
        $chain = $this->imageChain;
        if (!$chain->ready()) {
            return null;
        }
        PerfProfiler::begin('render3d.post.image');
        $bloom = null;
        $gain = 0.0;
        if ($this->settings->bloom) {
            if ($look->bloomLevels > 1) {
                $levels = $chain->bloom($scene, $w, $h, $linear, $look, $quad);
                if ($levels !== null) {
                    [$bloom, $normalise] = $levels;
                    $gain = $look->bloomIntensity * $normalise;
                }
            } else {
                $bloom = $this->renderBloom($scene, $quad, $look->bloomThreshold);
                $gain = $look->bloomIntensity;
            }
            if ($bloom !== null) {
                $this->gpuMark('bloom');
            }
        }
        $state = null;
        if ($look->autoExposure !== null && $linear) {
            $state = $chain->exposure($scene, $w, $h, $look->autoExposure, $this->globalTime, $this->cameraCutThisFrame, $quad);
            if ($state !== null) {
                $this->gpuMark('image.exposure');
            }
        } else {
            $chain->resetExposure();
        }
        $uniforms = PostProcess\VioImageChain::finishUniforms(
            $look,
            $this->settings->accessibility,
            $linear,
            $gain,
            $state !== null,
            EffectRegistry::effectTime(EffectRegistry::get(PostProcess\VioImageChain::GRAIN_EFFECT), $this->globalTime),
        );
        $finished = $chain->finish($scene, $w, $h, $bloom, $state, $look, $uniforms, $quad);
        PerfProfiler::end();
        if ($finished !== null) {
            $this->gpuMark('image.finish');
        }
        return $finished;
    }

    /** RGBA8 display-size target for the look's sharpening; null when it does not sharpen this frame. */
    private function lookSharpenTarget(): ?\VioRenderTarget
    {
        if ($this->imageLook === null || $this->imageLook->sharpen <= 0.0
            || !(($this->shaderCache['fsr_rcas'] ?? null) instanceof \VioShader)) {
            return null;
        }
        $w = max(1, $this->backbufferWidth);
        $h = max(1, $this->backbufferHeight);
        $key = "{$w}x{$h}";
        if ($this->lookSharpenKey !== $key || $this->lookSharpenTarget === null) {
            $this->lookSharpenTarget = vio_render_target($this->ctx, ['width' => $w, 'height' => $h]) ?: null;
            $this->lookSharpenKey = $key;
        }
        return $this->lookSharpenTarget;
    }

    /**
     * FSR 1's RCAS from $source into the present output at display size.
     *
     * @param float $amount 0..1, 1 = sharpest
     * @param array{pq: int, paperWhite: float} $post
     */
    private function drawRcas(VioTexture $source, float $amount, array $post): void
    {
        $w = max(1, $this->backbufferWidth);
        $h = max(1, $this->backbufferHeight);
        $quad = $this->screenQuad;
        if ($quad === null) {
            return;
        }
        $this->bindPresentOutput($w, $h);
        $this->bindPostProcessPipeline('fsr_rcas');
        vio_bind_texture($this->ctx, $source, 0);
        vio_set_uniform($this->ctx, 'u_source', 0);
        vio_set_uniform($this->ctx, 'u_size', [(float) $w, (float) $h]);
        vio_set_uniform($this->ctx, 'u_sharpness', 2.0 * (1.0 - max(0.0, min(1.0, $amount))));
        vio_set_uniform($this->ctx, 'u_output_pq', $post['pq']);
        vio_set_uniform($this->ctx, 'u_paper_white', $post['paperWhite']);
        vio_draw($this->ctx, $quad);
    }

    /**
     * The accessibility pass when an option changes this frame's image and the pass can
     * run here; null otherwise, and then nothing of it exists (no target, no compile).
     */
    private function accessibilityThisFrame(): ?VioAccessibilityPass
    {
        if (!$this->settings->accessibility->changesImage($this->focusRegion !== null) || $this->screenQuad === null) {
            $this->accessibilityTime = null;
            return null;
        }
        return $this->accessibilityAvailable() ? $this->accessibilityPass : null;
    }

    /** Whether the accessibility options can change the image on this context; a settings screen greys them out otherwise. */
    public function accessibilityAvailable(): bool
    {
        if ($this->screenQuad === null) {
            return false;
        }
        $this->accessibilityPass ??= new VioAccessibilityPass($this->ctx, $this->conventions());
        if (!$this->accessibilityPass->ready()) {
            return false;
        }
        // The Final stage's image goes to the swapchain through this blit, also when no registered pass compiled it.
        if (!isset($this->shaderCache['fullscreen_blit'])) {
            try {
                $this->compileShaderFromFiles('fullscreen_blit', 'postprocess.vert.glsl', 'fullscreen_blit.frag.glsl');
            } catch (\RuntimeException $e) {
                fwrite(STDERR, "[VioRenderer3D] accessibility pass unavailable: {$e->getMessage()}\n");
                return false;
            }
        }
        return true;
    }

    /**
     * Whether a registered pass will run; such a frame needs the offscreen scene
     * target. One that is off or cannot run leaves the frame as if it did not exist.
     */
    private function fullscreenPassWanted(): bool
    {
        foreach (FullscreenPassRegistry::all() as $pass) {
            if ($pass->enabledBy($this->settings) && $this->fullscreenPassReady($pass)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The passes of a stage that run this frame. Empty, and free, without a
     * registered pass.
     *
     * @return list<FullscreenPass>
     */
    private function enabledFullscreenPasses(PostStage $stage): array
    {
        if (FullscreenPassRegistry::isEmpty()) {
            return [];
        }
        $enabled = [];
        foreach (FullscreenPassRegistry::forStage($stage) as $pass) {
            if ($pass->enabledBy($this->settings) && $this->fullscreenPassReady($pass) && (!$pass->depth || $this->sceneDepthTexture() !== null)) {
                $enabled[] = $pass;
            }
        }
        return $enabled;
    }

    /** Whether a registered pass can run on this context; a settings screen greys out the rest. */
    public function fullscreenPassAvailable(string $name): bool
    {
        $pass = FullscreenPassRegistry::get($name);
        return $pass !== null && $this->fullscreenPassReady($pass);
    }

    /** Capability gate and compile of a pass, once. A shader that fails is logged and the chain goes on without it. */
    private function fullscreenPassReady(FullscreenPass $pass): bool
    {
        if (isset($this->fullscreenPassState[$pass->name])) {
            return $this->fullscreenPassState[$pass->name];
        }
        if ($this->screenQuad === null) {
            return false; // before initPostProcess(), or a backend without its targets
        }
        $ready = true;
        foreach ($pass->features as $feature) {
            $id = defined($feature) ? constant($feature) : null;
            $ready = $ready && is_int($id) && vio_supports_feature($this->ctx, $id);
        }
        if ($ready) {
            try {
                $fragment = @file_get_contents($pass->fragmentPath);
                if ($fragment === false) {
                    throw new \RuntimeException("cannot read {$pass->fragmentPath}");
                }
                $this->compileShader('pass_' . $pass->name, $this->loadShader('postprocess.vert.glsl'), $fragment);
                if (!isset($this->shaderCache['fullscreen_blit'])) {
                    $this->compileShaderFromFiles('fullscreen_blit', 'postprocess.vert.glsl', 'fullscreen_blit.frag.glsl');
                }
            } catch (\RuntimeException $e) {
                fwrite(STDERR, "[VioRenderer3D] fullscreen pass '{$pass->name}' unavailable: {$e->getMessage()}\n");
                $ready = false;
            }
        }
        return $this->fullscreenPassState[$pass->name] = $ready;
    }

    private static function textureOrNull(mixed $texture): ?\VioTexture
    {
        return $texture instanceof \VioTexture ? $texture : null;
    }

    /**
     * The chain's work targets of a size and format: two to ping-pong, a third that
     * holds the finished image in front of the Final stage.
     *
     * @return array{0: VioRenderTarget, 1: VioRenderTarget, 2: VioRenderTarget}
     */
    private function fullscreenPassTargets(int $w, int $h, bool $hdr): array
    {
        $key = "{$w}x{$h}" . ($hdr ? ':hdr' : '');
        if (!isset($this->fullscreenPassTargets[$key])) {
            // A resize leaves nothing to reuse: a chain runs at one or two sizes.
            $config = ['width' => $w, 'height' => $h, 'hdr' => $hdr];
            $this->fullscreenPassTargets[$key] = [
                vio_render_target($this->ctx, $config) ?: throw new \RuntimeException('fullscreen pass target refused'),
                vio_render_target($this->ctx, $config) ?: throw new \RuntimeException('fullscreen pass target refused'),
                vio_render_target($this->ctx, $config) ?: throw new \RuntimeException('fullscreen pass target refused'),
            ];
        }
        return $this->fullscreenPassTargets[$key];
    }

    /**
     * Run a stage's passes over $source, each reading what the one before wrote.
     * Returns $source itself when none runs. Leaves no target bound.
     */
    private function runFullscreenPasses(PostStage $stage, VioTexture $source, int $w, int $h, bool $hdr, VioMesh $quad): VioTexture
    {
        $passes = $this->enabledFullscreenPasses($stage);
        if ($passes === []) {
            return $source;
        }
        [$write, $spare] = $this->fullscreenPassTargets($w, $h, $hdr);
        $image = $source;
        foreach ($passes as $pass) {
            PerfProfiler::begin('render3d.post.' . $pass->name);
            vio_bind_render_target($this->ctx, $write);
            vio_viewport($this->ctx, 0, 0, $w, $h);
            $this->bindPostProcessPipeline('pass_' . $pass->name, $hdr);
            vio_bind_texture($this->ctx, $image, 0);
            vio_set_uniform($this->ctx, 'u_source', 0);
            vio_set_uniform($this->ctx, 'u_resolution', [(float) $w, (float) $h]);
            vio_set_uniform($this->ctx, 'u_time', EffectRegistry::effectTime(EffectRegistry::get($pass->name), $this->globalTime));
            if ($pass->depth) {
                vio_bind_texture($this->ctx, $this->sceneDepthTexture() ?? $image, 1);
                vio_set_uniform($this->ctx, 'u_scene_depth_raw', 1);
            }
            foreach ($pass->samplers as $i => $name) {
                $slot = FullscreenPass::FIRST_SAMPLER_SLOT + $i;
                $id = $this->snippetTextures[$name] ?? null;
                $texture = $id !== null ? $this->resolveTexture($id) : null;
                if ($texture === null) {
                    $this->ensureWhiteTexture();
                    $texture = $this->whiteTexture;
                }
                if ($texture !== null) {
                    vio_set_uniform($this->ctx, $name, $slot);
                    vio_bind_texture($this->ctx, $texture, $slot);
                }
            }
            if ($this->snippetParameters !== []) {
                $this->setUniforms($this->snippetParameters);
            }
            vio_draw($this->ctx, $quad);
            vio_unbind_render_target($this->ctx);
            PerfProfiler::end();
            $this->gpuMark('post.' . $pass->name);
            $image = vio_render_target_texture($write);
            [$write, $spare] = [$spare, $write];
        }
        return $image;
    }

    /**
     * Depth of the frame's scene as a sampled texture, null where the frame has none
     * that can be read: the swapchain, a multisampled target, a backend without
     * VIO_FEATURE_RENDER_TARGET_DEPTH_SAMPLE. It is the depth buffer itself: not
     * while the target it belongs to is bound.
     */
    private function sceneDepthTexture(): ?VioTexture
    {
        $feature = defined('VIO_FEATURE_RENDER_TARGET_DEPTH_SAMPLE') && defined('VIO_RT_DEPTH')
            && vio_supports_feature($this->ctx, (int) constant('VIO_FEATURE_RENDER_TARGET_DEPTH_SAMPLE'));
        if (!$feature) {
            return null;
        }
        $source = null;
        if ($this->mrtThisFrame) {
            $source = $this->mrtTarget;
        } elseif ($this->externalSceneTarget !== null) {
            $source = $this->externalSceneTarget;
        } elseif ($this->offscreenActive && $this->offscreenTarget !== null && $this->offscreenTarget->samples() === 1) {
            $source = $this->offscreenTarget->renderTarget();
        }
        if ($source === null) {
            return null;
        }
        if ($this->sceneDepthOf !== $source) {
            $this->sceneDepthOf = $source;
            // php-vio answers false where the target has no sampleable depth.
            $this->sceneDepthView = self::textureOrNull(vio_render_target_texture($source, (int) constant('VIO_RT_DEPTH')));
        }
        return $this->sceneDepthView;
    }

    /**
     * Copy the opaque depth for the transparent pass, as linear view depth. The depth
     * buffer stays attached while transparent surfaces test against it, so they read
     * this copy. The scene target is left and bound again, keeping colour and depth.
     * Nothing happens without ProcModeShaderRegistry::requireSceneDepth().
     */
    /**
     * Whether refracting glass is possible: the scene-colour copy reads unit 16, so
     * the context needs more than 16 texture units (php-vio vio_texture_units).
     */
    /** Whether the depth prepass may draw a material: nothing that can discard. */
    private static function prepassEligible(Material $m): bool
    {
        return $m->albedoTexture === null && $m->fadeDistance[1] == 0.0 && !$m->grass && $m->alpha >= 1.0 && $m->furLength <= 0.0 && $m->tessellation <= 0.0;
    }

    /**
     * Whether $m is a distance-faded material the depth prepass can draw with its fade twin
     * ({@see setFadePrepass()}): it discards only through the dithered fade, nothing else.
     */
    private static function prepassFadeEligible(Material $m): bool
    {
        return $m->albedoTexture === null && $m->fadeDistance[1] != 0.0 && $m->alphaCutoff <= 0.0 && !$m->grass && $m->alpha >= 1.0 && $m->furLength <= 0.0 && $m->tessellation <= 0.0;
    }

    /**
     * Draw distance-faded opaque materials into the depth prepass too, with a depth-only twin that
     * runs the same dither as their shading pass. Without it a faded draw writes no prepass depth,
     * so the base geometry behind it is shaded in full and the fade pass shades over it. Off by
     * default (frames are those of earlier versions); effective only while the depth prepass runs.
     */
    public function setFadePrepass(bool $on): void
    {
        $this->fadePrepass = $on;
    }

    private bool $fadePrepass = false;

    /** The prepass currently draws faded materials with the fade twin of the depth-only program. */
    private bool $fadePrepassMode = false;

    private int $ssaoFrame = 0;
    /** @var array{0: \VioRenderTarget, 1: \VioRenderTarget}|null */
    private ?array $ssaoHistory = null;
    private string $ssaoHistoryKey = '';
    private ?string $ssaoHistoryView = null;

    /**
     * Temporal SSAO (shader plan 9.1): blend this frame's blurred AO into a history
     * while the camera holds still, then copy the result back into the blur target
     * the scene samples. A moved camera starts the history over.
     */
    private function accumulateSsao(\VioRenderTarget $blur, int $w, int $h, VioMesh $quad): void
    {
        $key = "{$w}x{$h}";
        if ($this->ssaoHistory === null || $this->ssaoHistoryKey !== $key) {
            $a = vio_render_target($this->ctx, ['width' => $w, 'height' => $h, 'hdr' => true]);
            $b = vio_render_target($this->ctx, ['width' => $w, 'height' => $h, 'hdr' => true]);
            if ($a === false || $b === false) {
                return;
            }
            $this->ssaoHistory = [$a, $b];
            $this->ssaoHistoryKey = $key;
            $this->ssaoHistoryView = null;
        }
        $view = $this->currentViewMatrix !== null ? implode(',', array_map(static fn (float $v): string => sprintf('%.4f', $v), $this->currentViewMatrix->toArray())) : '';
        $still = $this->ssaoHistoryView === $view;
        $this->ssaoHistoryView = $view;
        [$prev, $next] = $this->ssaoHistory;
        if (!isset($this->shaderCache['ssao_temporal'])) {
            return;
        }
        vio_bind_render_target($this->ctx, $next);
        vio_viewport($this->ctx, 0, 0, $w, $h);
        $this->bindPostProcessPipeline('ssao_temporal', true);
        vio_bind_texture($this->ctx, vio_render_target_texture($blur), 0);
        vio_set_uniform($this->ctx, 'u_current', 0);
        vio_bind_texture($this->ctx, vio_render_target_texture($prev), 1);
        vio_set_uniform($this->ctx, 'u_history', 1);
        vio_set_uniform($this->ctx, 'u_blend', $still ? 0.2 : 1.0);
        vio_draw($this->ctx, $quad);
        vio_unbind_render_target($this->ctx);
        // The scene samples the blur target: put the accumulated AO there.
        vio_bind_render_target($this->ctx, $blur);
        vio_viewport($this->ctx, 0, 0, $w, $h);
        $this->bindPostProcessPipeline('ssao_temporal');
        vio_bind_texture($this->ctx, vio_render_target_texture($next), 0);
        vio_set_uniform($this->ctx, 'u_current', 0);
        vio_bind_texture($this->ctx, vio_render_target_texture($next), 1);
        vio_set_uniform($this->ctx, 'u_history', 1);
        vio_set_uniform($this->ctx, 'u_blend', 1.0);
        vio_draw($this->ctx, $quad);
        vio_unbind_render_target($this->ctx);
        $this->ssaoHistory = [$next, $prev];
    }

    private static function sceneColorAvailable(): bool
    {
        return (ProcModeShaderRegistry::textureUnits() ?? 0) > self::SCENE_COLOR_SLOT || self::sceneColorFetch();
    }

    /**
     * The scene copy as a sampler-less texture read by texelFetch on SCENE_COLOR_SLOT: a context
     * with at most 16 sampler units but more fetch units (php-vio fetch_units: D3D11, D3D12 with FXC)
     * keeps real frost blur and refraction. Without fetch_units the old behaviour stays: no copy, the
     * pane clouds what lies behind it.
     */
    private static function sceneColorFetch(): bool
    {
        return (ProcModeShaderRegistry::textureUnits() ?? 0) <= self::SCENE_COLOR_SLOT
            && (ProcModeShaderRegistry::fetchUnits() ?? 0) > self::SCENE_COLOR_SLOT
            && getenv('PHPOLYGON_SCENE_COLOR_FETCH') !== '0';
    }

    /** @param list<object> $commands */
    private static function refractionIn(array $commands): bool
    {
        foreach ($commands as $cmd) {
            if (!($cmd instanceof DrawMesh) && !($cmd instanceof DrawMeshInstanced)) {
                continue;
            }
            $material = MaterialRegistry::get($cmd->materialId);
            if ($material !== null && $material->alpha < 1.0 && $material->refraction > 0.0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Copy the opaque scene colour for the transparent pass (refracting glass): the
     * MRT light parts summed, or the single scene colour. Like the depth copy the
     * scene target is left and bound again.
     */
    private function captureSceneColor(?VioRenderTarget $hdrTarget, int $w, int $h): void
    {
        $this->sceneColorCopied = false;
        $quad = $this->screenQuad;
        if ($hdrTarget !== null || $quad === null) {
            return;
        }
        $parts = [];
        if ($this->mrtThisFrame && $this->mrtTarget !== null) {
            for ($i = 0; $i < 3; $i++) {
                $t = self::textureOrNull(vio_render_target_texture($this->mrtTarget, $i));
                if ($t === null) {
                    return;
                }
                $parts[] = $t;
            }
        } else {
            $source = $this->externalSceneTarget
                ?? ($this->offscreenActive && $this->offscreenTarget !== null && $this->offscreenTarget->samples() === 1 ? $this->offscreenTarget->renderTarget() : null);
            $t = $source !== null ? self::textureOrNull(vio_render_target_texture($source)) : null;
            if ($t === null) {
                return;
            }
            $parts = [$t, $t, $t];
        }
        if (!isset($this->shaderCache['scene_color_copy'])) {
            $this->compileShaderFromFiles('scene_color_copy', 'postprocess.vert.glsl', 'scene_color_copy.frag.glsl');
        }
        $key = "{$w}x{$h}";
        if ($this->sceneColorCopyKey !== $key || $this->sceneColorCopy === null) {
            $this->sceneColorCopy = vio_render_target($this->ctx, ['width' => $w, 'height' => $h, 'hdr' => true]) ?: null;
            $this->sceneColorCopyKey = $key;
        }
        if ($this->sceneColorCopy === null) {
            return;
        }
        vio_unbind_render_target($this->ctx);
        vio_bind_render_target($this->ctx, $this->sceneColorCopy);
        vio_viewport($this->ctx, 0, 0, $w, $h);
        $this->bindPostProcessPipeline('scene_color_copy', true);
        foreach ($parts as $i => $t) {
            vio_set_uniform($this->ctx, "u_part{$i}", $i);
            vio_bind_texture($this->ctx, $t, $i);
        }
        vio_set_uniform($this->ctx, 'u_parts', $this->mrtThisFrame ? 3.0 : 1.0);
        vio_draw($this->ctx, $quad);
        vio_unbind_render_target($this->ctx);
        if ($this->mrtThisFrame && $this->mrtTarget !== null) {
            vio_bind_render_target($this->ctx, $this->mrtTarget);
        } else {
            $this->bindSceneTarget(null);
        }
        vio_viewport($this->ctx, 0, 0, $w, $h);
        $this->sceneColorCopied = true;
        $this->gpuMark('scene_color');
    }

    /** The scene-colour copy on the bound mesh program (white before it exists). */
    private function uploadSceneColorInputs(): void
    {
        $texture = $this->sceneColorCopied && $this->sceneColorCopy !== null
            ? vio_render_target_texture($this->sceneColorCopy)
            : null;
        if ($texture === null) {
            $this->ensureWhiteTexture();
            $texture = $this->whiteTexture;
        }
        if ($texture !== null) {
            vio_set_uniform($this->ctx, 'u_scene_color', self::SCENE_COLOR_SLOT);
            vio_bind_texture($this->ctx, $texture, self::SCENE_COLOR_SLOT);
        }
        vio_set_uniform($this->ctx, 'u_scene_color_ready', $this->sceneColorCopied ? 1.0 : 0.0);
    }

    private bool $froxelThisFrame = false;
    private ?VioRenderTarget $froxelInjectTarget = null;
    private ?VioRenderTarget $froxelVolumeTarget = null;
    /** @var list<float> the grid's inverse(projection * rotation-only view) */
    private array $froxelInvVp = [];
    /** @var list<float> */
    private array $froxelForward = [0.0, 0.0, -1.0];
    private float $froxelFar = 120.0;
    private const FROXEL_ATLAS_W = 1280; // 8 tiles of 160 froxels
    private const FROXEL_ATLAS_H = 720;  // 8 tiles of 90 froxels

    /**
     * Froxel fog (shader plan 4.2, GraphicsSettings::$froxelFog): inject the fog light
     * of this frame into a 160 x 90 x 64 grid over the view frustum (an 8 x 8 atlas of
     * depth slices) and integrate it along the view rays. False when it does not run -
     * then mesh3d's per-pixel march stays on.
     *
     * @param list<SetDirectionalLight> $dirLights
     * @param list<AddPointLight> $pointLights
     */
    private function renderFroxelVolume(array $dirLights, array $pointLights, float $fogFar): bool
    {
        $quad = $this->screenQuad;
        $view = $this->currentViewMatrix;
        $proj = $this->currentProjectionMatrix;
        if (!$this->settings->volumetricFog || !$this->settings->froxelFog || $dirLights === [] || $quad === null
            || $view === null || $proj === null || !isset($this->shaderCache['froxel_inject'], $this->shaderCache['froxel_integrate'])
            || !isset($this->shaderCache['froxel_apply']) || !($this->mrtThisFrame || $this->sceneTargetIsHdr()) || $this->sceneDepthTexture() === null) {
            return false;
        }
        $this->froxelInjectTarget ??= vio_render_target($this->ctx, ['width' => self::FROXEL_ATLAS_W, 'height' => self::FROXEL_ATLAS_H, 'hdr' => true]) ?: null;
        $this->froxelVolumeTarget ??= vio_render_target($this->ctx, ['width' => self::FROXEL_ATLAS_W, 'height' => self::FROXEL_ATLAS_H, 'hdr' => true]) ?: null;
        $inject = $this->froxelInjectTarget;
        $volume = $this->froxelVolumeTarget;
        if ($inject === null || $volume === null) {
            return false;
        }
        $vm = $view->toArray();
        $rotView = new Mat4([
            $vm[0], $vm[1], $vm[2], 0.0,
            $vm[4], $vm[5], $vm[6], 0.0,
            $vm[8], $vm[9], $vm[10], 0.0,
            0.0, 0.0, 0.0, 1.0,
        ]);
        $this->froxelInvVp = array_values($proj->multiply($rotView)->inverse()->toArray());
        $this->froxelForward = [-$vm[2], -$vm[6], -$vm[10]];
        $this->froxelFar = max(30.0, min(300.0, $fogFar));
        $cam = $this->cameraPosition ?? new Vec3(0.0, 0.0, 0.0);
        $sun = $dirLights[0];
        $len = max(1.0e-6, $sun->direction->length());
        // A quarter of the light: the forward lobe is strong, and the sun is far brighter than a lamp.
        $scale = max(0.0, min(1.0, $sun->volumetricScale)) * $sun->intensity * M_PI * 0.25;

        // 1. Inject.
        vio_bind_render_target($this->ctx, $this->froxelInjectTarget);
        vio_viewport($this->ctx, 0, 0, self::FROXEL_ATLAS_W, self::FROXEL_ATLAS_H);
        $this->bindPostProcessPipeline('froxel_inject', true);
        vio_set_uniform($this->ctx, 'u_froxel_inv_vp', $this->froxelInvVp);
        vio_set_uniform($this->ctx, 'u_camera_pos', [$cam->x, $cam->y, $cam->z]);
        vio_set_uniform($this->ctx, 'u_froxel_far', $this->froxelFar);
        // Light haze: 0.012 / m at sea level (some 250 m of visibility), falling 0.08 / m.
        vio_set_uniform($this->ctx, 'u_fog_density', 0.012);
        vio_set_uniform($this->ctx, 'u_fog_falloff', 0.08);
        vio_set_uniform($this->ctx, 'u_sun_dir', [-$sun->direction->x / $len, -$sun->direction->y / $len, -$sun->direction->z / $len]);
        vio_set_uniform($this->ctx, 'u_sun_radiance', [$sun->color->r * $scale, $sun->color->g * $scale, $sun->color->b * $scale]);
        $this->bindFroxelShadows();
        $cx = $cam->x;
        $cy = $cam->y;
        $cz = $cam->z;
        usort($pointLights, static function (AddPointLight $a, AddPointLight $b) use ($cx, $cy, $cz): int {
            $da = ($a->position->x - $cx) ** 2 + ($a->position->y - $cy) ** 2 + ($a->position->z - $cz) ** 2;
            $db = ($b->position->x - $cx) ** 2 + ($b->position->y - $cy) ** 2 + ($b->position->z - $cz) ** 2;
            return $da <=> $db;
        });
        $lamps = array_slice($pointLights, 0, 8);
        vio_set_uniform($this->ctx, 'u_lamp_count', count($lamps));
        foreach ($lamps as $i => $l) {
            $k = $l->intensity * M_PI;
            vio_set_uniform($this->ctx, 'u_lamps[' . (2 * $i) . ']', [$l->position->x, $l->position->y, $l->position->z, $l->radius]);
            vio_set_uniform($this->ctx, 'u_lamps[' . (2 * $i + 1) . ']', [$l->color->r * $k, $l->color->g * $k, $l->color->b * $k, 0.0]);
        }
        vio_draw($this->ctx, $quad);
        vio_unbind_render_target($this->ctx);

        // 2. Integrate along the view rays.
        vio_bind_render_target($this->ctx, $volume);
        vio_viewport($this->ctx, 0, 0, self::FROXEL_ATLAS_W, self::FROXEL_ATLAS_H);
        $this->bindPostProcessPipeline('froxel_integrate', true);
        vio_bind_texture($this->ctx, vio_render_target_texture($inject), 0);
        vio_set_uniform($this->ctx, 'u_froxel_inject', 0);
        vio_set_uniform($this->ctx, 'u_froxel_far', $this->froxelFar);
        vio_draw($this->ctx, $quad);
        vio_unbind_render_target($this->ctx);
        $this->gpuMark('froxel');
        return true;
    }

    /** Whether the last frame drew its fog through the froxel volume (test/diagnostic hook). */
    public function froxelFogActive(): bool
    {
        return $this->froxelThisFrame;
    }

    /** The sun's shadow cascades on units 0-2 of the inject pass (a 1x1 depth target without shadows). */
    private function bindFroxelShadows(): void
    {
        $has = $this->cascadeShadowTargets !== [] && $this->cascadeLightSpaceMatrices !== [];
        vio_set_uniform($this->ctx, 'u_has_shadow_map', $has ? 1 : 0);
        vio_set_uniform($this->ctx, 'u_csm_count', count($this->cascadeSizes));
        $flipY = $this->conventions()->flipRenderTargetClipY();
        // All three samplers are bound; cascades beyond the configured count get the dummy depth map.
        for ($cIdx = 0; $cIdx < ShadowCascades::MAX_CASCADES; $cIdx++) {
            $orthoSize = $this->cascadeSizes[$cIdx] ?? 0.0;
            $target = $this->cascadeShadowTargets[$cIdx] ?? null;
            $matrix = $this->cascadeLightSpaceMatrices[$cIdx] ?? null;
            if ($target === null || $matrix === null) {
                $this->ensureDummyShadowTarget();
                if ($this->dummyShadowTarget !== null) {
                    vio_bind_texture($this->ctx, vio_render_target_texture($this->dummyShadowTarget), $cIdx);
                }
                vio_set_uniform($this->ctx, "u_csm_map_{$cIdx}", $cIdx);
                continue;
            }
            $lsm = $matrix->toArray();
            if ($flipY) {
                $lsm[1] = -$lsm[1];
                $lsm[5] = -$lsm[5];
                $lsm[9] = -$lsm[9];
                $lsm[13] = -$lsm[13];
            }
            vio_bind_texture($this->ctx, vio_render_target_texture($target), $cIdx);
            vio_set_uniform($this->ctx, "u_csm_map_{$cIdx}", $cIdx);
            vio_set_uniform($this->ctx, "u_csm_matrix_{$cIdx}", $lsm);
            vio_set_uniform($this->ctx, "u_csm_far_{$cIdx}", $orthoSize);
        }
    }

    /** Add the froxel fog light over the opaque scene and the sky (additive, into the scene target). */
    private function applyFroxelFog(?VioRenderTarget $hdrTarget, int $w, int $h): void
    {
        $volume = $this->froxelVolumeTarget;
        $quad = $this->screenQuad;
        if ($volume === null || $quad === null) {
            return;
        }
        $this->captureSceneDepth($hdrTarget, $w, $h);
        $depthCopy = $this->sceneDepthCopy;
        if (!$this->sceneDepthCopied || $depthCopy === null) {
            return;
        }
        $mrt = $this->mrtThisFrame;
        $this->bindSkyPipeline('froxel_apply', VIO_BLEND_ADDITIVE, true, $mrt);
        vio_set_uniform($this->ctx, 'u_sky_inv_vp', $this->froxelInvVp);
        vio_set_uniform($this->ctx, 'u_camera_forward', $this->froxelForward);
        vio_set_uniform($this->ctx, 'u_froxel_far', $this->froxelFar);
        vio_set_uniform($this->ctx, 'u_viewport_size', [(float) $w, (float) $h]);
        vio_bind_texture($this->ctx, vio_render_target_texture($volume), 0);
        vio_set_uniform($this->ctx, 'u_froxel_volume', 0);
        vio_bind_texture($this->ctx, vio_render_target_texture($depthCopy), 1);
        vio_set_uniform($this->ctx, 'u_scene_depth', 1);
        vio_draw($this->ctx, $quad);
        // The mesh programs bound textures on these units: the transparent pass re-binds its own.
        $this->variantUniformsUploaded = [];
        $this->frameUniformsShaderId = null;
        $this->gpuMark('froxel_apply');
    }

    private function captureSceneDepth(?VioRenderTarget $hdrTarget, int $w, int $h): void
    {
        $this->sceneDepthCopied = false;
        $quad = $this->screenQuad;
        $projection = $this->currentProjectionMatrix;
        $depth = $this->sceneDepthTexture();
        if ($hdrTarget !== null || $quad === null || $projection === null || $depth === null) {
            return;
        }
        if (!isset($this->shaderCache['scene_depth_copy'])) {
            $this->compileShaderFromFiles('scene_depth_copy', 'postprocess.vert.glsl', 'scene_depth_copy.frag.glsl');
        }
        $key = "{$w}x{$h}";
        if ($this->sceneDepthCopyKey !== $key || $this->sceneDepthCopy === null) {
            $this->sceneDepthCopy = vio_render_target($this->ctx, ['width' => $w, 'height' => $h, 'hdr' => true]) ?: null;
            $this->sceneDepthCopyKey = $key;
        }
        if ($this->sceneDepthCopy === null) {
            return;
        }
        $p = $projection->toArray();
        vio_unbind_render_target($this->ctx);
        vio_bind_render_target($this->ctx, $this->sceneDepthCopy);
        vio_viewport($this->ctx, 0, 0, $w, $h);
        $this->bindPostProcessPipeline('scene_depth_copy', true);
        vio_bind_texture($this->ctx, $depth, 0);
        vio_set_uniform($this->ctx, 'u_depth', 0);
        vio_set_uniform($this->ctx, 'u_proj', [$p[10], $p[14]]);
        vio_set_uniform($this->ctx, 'u_depth_is_ndc', $this->conventions()->depthStoredRaw() ? 1.0 : 0.0);
        vio_draw($this->ctx, $quad);
        vio_unbind_render_target($this->ctx);
        if ($this->mrtThisFrame && $this->mrtTarget !== null) {
            vio_bind_render_target($this->ctx, $this->mrtTarget);
        } else {
            $this->bindSceneTarget(null);
        }
        vio_viewport($this->ctx, 0, 0, $w, $h);
        $this->sceneDepthCopied = true;
        $this->gpuMark('scene_depth');
    }

    private ?VioMesh $lightConeMesh = null;
    private bool $lightConeFailed = false;
    /** @var array{drawn: int, sceneDepth: bool} */
    private array $lightConeStats = ['drawn' => 0, 'sceneDepth' => false];

    /**
     * Beams the last frame drew and whether they were cut by the scene depth (soft fade
     * at walls) or by the depth test (hard cut, a frame without a readable depth).
     * Test and diagnostic hook.
     *
     * @return array{drawn: int, sceneDepth: bool}
     */
    public function lightConeStats(): array
    {
        return $this->lightConeStats;
    }

    /**
     * Visible spot-light beams (DrawLightCone), added into the scene target after the
     * opaque pass, before the transparent one. With a readable depth the far faces of
     * each cone are drawn without depth test and the shader ends the beam at the opaque
     * surface (the scene depth copy): it fades into walls and shows from inside the
     * cone. Without one (MSAA, no VIO_FEATURE_RENDER_TARGET_DEPTH_SAMPLE) the near faces
     * are drawn depth-tested - a hard cut at walls, the far faces when the camera stands
     * in the beam. Compiled at first use; GraphicsSettings effect `light_cone` off draws none.
     * Without another scene-depth consumer the copy costs one fullscreen draw, only in
     * frames with a beam.
     *
     * @param list<Command\DrawLightCone> $cones
     */
    private function renderLightCones(array $cones, ?VioRenderTarget $hdrTarget, int $w, int $h): void
    {
        $this->lightConeStats = ['drawn' => 0, 'sceneDepth' => false];
        if ($cones === []) {
            return;
        }
        $view = $this->currentViewMatrix;
        $projection = $this->currentProjectionMatrix;
        if ($this->lightConeFailed || $view === null || $projection === null || !$this->settings->effectEnabled(LightCones::EFFECT)) {
            return;
        }
        $mrt = $this->mrtThisFrame;
        $shaderId = $mrt ? 'light_cone_mrt' : 'light_cone';
        if (!isset($this->shaderCache[$shaderId])) {
            try {
                $this->compileShaderFromFiles($shaderId, 'light_cone.vert.glsl', 'light_cone.frag.glsl', $mrt);
            } catch (\Throwable $e) {
                $this->lightConeFailed = true;
                fwrite(STDERR, "[VioRenderer3D] light cones unavailable: {$e->getMessage()}\n");
                return;
            }
        }
        if ($this->lightConeMesh === null) {
            $data = LightCones::mesh();
            $this->lightConeMesh = vio_mesh($this->ctx, [
                'vertices' => $this->interleaveMeshData($data),
                'indices' => $data->indices,
                'layout' => [
                    ['location' => 0, 'components' => 3],
                    ['location' => 1, 'components' => 3],
                    ['location' => 2, 'components' => 2],
                ],
            ]) ?: null;
            if ($this->lightConeMesh === null) {
                $this->lightConeFailed = true;
                return;
            }
        }
        $mesh = $this->lightConeMesh;
        // PHPOLYGON_LIGHT_CONE_DEPTH=0 takes the depth-tested path with a readable depth too (A/B images).
        $useDepth = getenv('PHPOLYGON_LIGHT_CONE_DEPTH') !== '0';
        if ($useDepth && !$this->sceneDepthCopied) {
            $this->captureSceneDepth($hdrTarget, $w, $h);
        }
        $depth = $useDepth && $this->sceneDepthCopied && $this->sceneDepthCopy !== null
            ? self::textureOrNull(vio_render_target_texture($this->sceneDepthCopy))
            : null;
        if ($depth === null) {
            $this->ensureWhiteTexture();
        }
        $depthTexture = $depth ?? $this->whiteTexture;
        $eye = $this->cameraPosition ?? new Vec3(0.0, 0.0, 0.0);
        $vm = $view->toArray();
        $hdr = $this->sceneTargetIsHdr();
        $linear = ($hdr || $mrt) ? 1.0 : 0.0;
        $drawn = 0;
        PerfProfiler::begin('render3d.submit.light_cone');
        try {
            vio_viewport($this->ctx, 0, 0, $w, $h);
            $bound = null;
            foreach ($cones as $cone) {
                $inside = $depth === null
                    && LightCones::contains($cone->apex, $cone->direction, $cone->angle, $cone->length, $eye, 0.3);
                $cull = $depth !== null || $inside ? VIO_CULL_FRONT : VIO_CULL_BACK;
                $pipeline = $this->lightConePipeline($shaderId, $depth === null, $cull, $mrt, $hdr);
                if ($pipeline === null) {
                    continue;
                }
                if ($pipeline !== $bound) {
                    vio_bind_pipeline($this->ctx, $pipeline);
                    vio_set_uniform($this->ctx, 'u_view', $vm);
                    vio_set_uniform($this->ctx, 'u_projection', $projection->toArray());
                    vio_set_uniform($this->ctx, 'u_cone_eye', [$eye->x, $eye->y, $eye->z]);
                    vio_set_uniform($this->ctx, 'u_cone_forward', [-$vm[2], -$vm[6], -$vm[10]]);
                    vio_set_uniform($this->ctx, 'u_cone_viewport', [(float) $w, (float) $h]);
                    if ($depthTexture !== null) {
                        vio_set_uniform($this->ctx, 'u_cone_depth', 0);
                        vio_bind_texture($this->ctx, $depthTexture, 0);
                    }
                    $bound = $pipeline;
                }
                $d = $cone->direction;
                $len = max(1e-9, $d->length());
                $c = $cone->color;
                $k = max(0.0, $cone->intensity);
                vio_set_uniform($this->ctx, 'u_model', LightCones::modelMatrix($cone->apex, $d, $cone->angle, $cone->length)->toArray());
                vio_set_uniform($this->ctx, 'u_cone_apex', [$cone->apex->x, $cone->apex->y, $cone->apex->z]);
                vio_set_uniform($this->ctx, 'u_cone_axis', [$d->x / $len, $d->y / $len, $d->z / $len]);
                $angle = min(max($cone->angle, 0.0), LightCones::MAX_ANGLE);
                $inner = min(max($cone->innerAngle, 0.0), $angle);
                // smoothstep needs edge0 < edge1: a hard rim keeps a sliver of feather.
                $cosOuter = cos($angle);
                $cosInner = max(cos($inner), $cosOuter + 1e-4);
                vio_set_uniform($this->ctx, 'u_cone_shape', [$cosOuter, $cosInner, $cone->length, max($cone->range, 1e-3)]);
                vio_set_uniform($this->ctx, 'u_cone_radiance', [$c->r * $k, $c->g * $k, $c->b * $k]);
                vio_set_uniform($this->ctx, 'u_cone_view', [min(1.0, max(0.0, $cone->axisFade)), $depth !== null ? 1.0 : 0.0, $linear, 0.0]);
                vio_draw($this->ctx, $mesh);
                $drawn++;
            }
        } finally {
            PerfProfiler::end();
            // The mesh programs bound textures on unit 0 and keep sticky draw state:
            // the transparent pass binds and uploads its own again.
            $this->resetDrawStateCache();
            $this->variantUniformsUploaded = [];
            $this->frameUniformsShaderId = null;
        }
        $this->lightConeStats = ['drawn' => $drawn, 'sceneDepth' => $depth !== null];
        if ($drawn > 0) {
            $this->gpuMark('light_cone');
        }
    }

    /** Additive beam pipeline, cached per program, depth mode, culled side and target format. */
    private function lightConePipeline(string $shaderId, bool $depthTest, int $cull, bool $mrt, bool $hdr): ?VioPipeline
    {
        $key = 'light_cone:' . $shaderId . ($depthTest ? ':dt' : '') . ':c' . $cull
            . ($mrt ? ':mrt' . ($this->motionThisFrame ? ':mv' : '') : ($hdr ? ':hdr' : ''));
        if (!isset($this->pipelineCache[$key])) {
            $cfg = [
                'shader' => $this->shaderCache[$shaderId],
                'depth_test' => $depthTest,
                'depth_write' => false,
                'cull_mode' => $cull,
                'blend' => VIO_BLEND_ADDITIVE,
                'hdr' => $hdr,
            ];
            if ($mrt) {
                // Scattered light is local light: attachment 1 only, like the froxel fog.
                $cfg = $this->localOnlyMrtConfig(VIO_BLEND_ADDITIVE) + $cfg;
            }
            $pipeline = $this->createPipeline($cfg);
            if ($pipeline === false) {
                return null;
            }
            $this->pipelineCache[$key] = $pipeline;
        }
        return $this->pipelineCache[$key];
    }

    /**
     * FXAA runs in the present: selected, or TAA selected on a backend without
     * the temporal path ({@see AntiAliasing::fallback()}). A frame that went
     * through the temporal resolve never reaches it.
     */
    private function fxaaSelected(): bool
    {
        $aa = $this->settings->antiAliasing;
        return $aa === AntiAliasing::Fxaa || ($aa === AntiAliasing::Taa && !$this->temporalSupported());
    }

    /**
     * Bloom, tonemap, grade and vignette of $sceneTex into the bound target
     * (passthrough_blit at the current viewport).
     *
     * @param array{lift: list<float>, gamma: list<float>, gain: list<float>, saturation: float, vignette: float, viewport: list<float>, hdr: int, exposure: float, pq: int, paperWhite: float} $post
     */
    /**
     * The last 3D image for 2D effects that read what lies behind them (shader plan
     * 8.1, BuiltinEffects2D::BACKDROP_SAMPLER): the scene before its tonemap (hdr)
     * or after, and its exposure. Valid until the next 3D frame.
     *
     * @var array{texture: VioTexture, hdr: bool, exposure: float}|null
     */
    private static ?array $backdrop = null;

    /** @var array{cx: float, cz: float, extent: float, size: int, interval: float, low: float, high: float}|null */
    private ?array $minimapRequest = null;
    private ?\VioRenderTarget $minimapTarget = null;
    private int $minimapSize = 0;
    private float $minimapRenderedAt = -1.0e9;

    /**
     * Ask for a minimap (shader plan 8.1): the world from above around (cx, cz),
     * `extent` metres across, `size` pixels square, redrawn every `interval`
     * seconds in its own light pass (flat material colour shaded by slope and by
     * height between low and high). Null stops it. The image: minimapTexture().
     */
    public function requestMinimap(?float $cx, float $cz = 0.0, float $extent = 200.0, int $size = 256, float $interval = 0.5, float $low = 0.0, float $high = 40.0): void
    {
        $this->minimapRequest = $cx === null ? null : ['cx' => $cx, 'cz' => $cz, 'extent' => max(1.0, $extent), 'size' => max(16, min(2048, $size)), 'interval' => max(0.0, $interval), 'low' => $low, 'high' => $high];
    }

    /** The last minimap image (north = up, row 0 at the top), null before the first. */
    public function minimapTexture(): ?VioTexture
    {
        return $this->minimapTarget !== null ? self::textureOrNull(vio_render_target_texture($this->minimapTarget)) : null;
    }

    private function renderMinimapIfDue(RenderCommandList $commandList): void
    {
        $req = $this->minimapRequest;
        if ($req === null || $this->globalTime - $this->minimapRenderedAt < $req['interval']) {
            return;
        }
        $this->minimapRenderedAt = $this->globalTime;
        if ($this->minimapTarget === null || $this->minimapSize !== $req['size']) {
            $this->minimapTarget = vio_render_target($this->ctx, ['width' => $req['size'], 'height' => $req['size']]) ?: null;
            $this->minimapSize = $req['size'];
        }
        $minimapTarget = $this->minimapTarget;
        if ($minimapTarget === null) {
            return;
        }
        if (!isset($this->shaderCache['minimap'])) {
            $this->compileShaderFromFiles('minimap', 'minimap.vert.glsl', 'minimap.frag.glsl');
        }
        $key = 'minimap:pipeline';
        if (!isset($this->pipelineCache[$key])) {
            $p = $this->createPipeline(['shader' => $this->shaderCache['minimap'], 'depth_test' => true, 'cull_mode' => VIO_CULL_NONE, 'blend' => VIO_BLEND_NONE]);
            if ($p === false) {
                $this->minimapRequest = null;
                return;
            }
            $this->pipelineCache[$key] = $p;
        }
        $half = $req['extent'] * 0.5;
        $eye = new Vec3($req['cx'], $req['high'] + 500.0, $req['cz']);
        $view = Mat4::lookAt($eye, new Vec3($req['cx'], $req['low'], $req['cz']), new Vec3(0.0, 0.0, -1.0));
        $proj = Mat4::orthographic(-$half, $half, -$half, $half, 1.0, 1200.0);
        $s = $req['size'];
        vio_bind_render_target($this->ctx, $minimapTarget);
        vio_viewport($this->ctx, 0, 0, $s, $s);
        vio_clear($this->ctx, 0.05, 0.08, 0.12, 1.0);
        vio_bind_pipeline($this->ctx, $this->pipelineCache[$key]);
        vio_set_uniform($this->ctx, 'u_view', $view->toArray());
        vio_set_uniform($this->ctx, 'u_projection', $proj->toArray());
        vio_set_uniform($this->ctx, 'u_height_range', [$req['low'], $req['high']]);
        foreach ($commandList->getCommands() as $cmd) {
            if (!($cmd instanceof DrawMesh) && !($cmd instanceof DrawMeshInstanced)) {
                continue;
            }
            if ($cmd instanceof DrawMeshInstanced && $cmd->shadowOnly) {
                continue;
            }
            $material = MaterialRegistry::get($cmd->materialId);
            if ($material === null || $material->alpha < 0.9 || ($cmd instanceof DrawMeshInstanced && $cmd->storageBuffer !== null)) {
                continue;
            }
            $mesh = $this->uploadMesh($cmd->meshId);
            if ($mesh === null) {
                continue;
            }
            $a = $material->albedo;
            vio_set_uniform($this->ctx, 'u_albedo', [$a->r, $a->g, $a->b]);
            if ($cmd instanceof DrawMesh) {
                vio_set_uniform($this->ctx, 'u_use_instancing', 0);
                vio_set_uniform($this->ctx, 'u_model', $cmd->modelMatrix->toArray());
                vio_draw($this->ctx, $mesh);
            } else {
                [$packed, $count, $first] = $this->resolveInstanceData($cmd->meshId, $material, $cmd);
                if ($count > 0) {
                    vio_set_uniform($this->ctx, 'u_use_instancing', 1);
                    $this->drawInstanced($mesh, $packed, $count, $first);
                }
            }
        }
        vio_unbind_render_target($this->ctx);
        $this->gpuMark('minimap');
    }

    /** @return array{texture: VioTexture, hdr: bool, exposure: float}|null */
    public static function backdrop(): ?array
    {
        return self::$backdrop;
    }

    /**
     * @param array{lift: list<float>, gamma: list<float>, gain: list<float>, saturation: float, vignette: float, viewport: list<float>, hdr: int, exposure: float, pq: int, paperWhite: float} $post
     */
    private function drawPassthrough(VioTexture $sceneTex, VioMesh $quad, ?VioTexture $bloomTex, array $post): void
    {
        self::$backdrop = ['texture' => $sceneTex, 'hdr' => $post['hdr'] === 1, 'exposure' => $post['exposure']];
        $this->bindPostProcessPipeline('passthrough_blit');
        vio_bind_texture($this->ctx, $sceneTex, 0);
        vio_set_uniform($this->ctx, 'u_source', 0);
        if ($bloomTex !== null) {
            vio_bind_texture($this->ctx, $bloomTex, 1);
            vio_set_uniform($this->ctx, 'u_bloom', 1);
            vio_set_uniform($this->ctx, 'u_bloom_intensity', $this->bloomIntensity);
        } else {
            vio_set_uniform($this->ctx, 'u_bloom_intensity', 0.0);
        }
        $this->setPostFinishUniforms($post);
        vio_draw($this->ctx, $quad);
    }

    /**
     * Run the temporal resolve on the finished scene colour. Returns the
     * display-size result, or null when the pass cannot run (the frame is then
     * presented without it and the history starts over next time).
     */
    private function resolveTemporal(VioTexture $sceneTex, VioOffscreenTarget $target, VioMesh $quad): ?VioTexture
    {
        $frame = $this->temporalFrame;
        $mrt = $this->mrtTarget;
        if ($frame === null || $mrt === null) {
            return null;
        }

        // Native upscaler (FSR 3 / DLSS): colour, depth, motion and reactive
        // straight from the scene targets into its display-size storage output.
        $native = $this->nativeUpscalerSelected();
        $scene = $target->renderTarget();
        if ($native !== null && $this->nativeUpscaler?->active() && $scene !== null) {
            $dispatch = UpscalerDispatch::fromFrame(
                $frame,
                $this->conventions()->flipRenderTargetClipY(),
                // FSR sharpens itself (RCAS); DLSS has no pass, the present adds ours.
                $native === Quality\Upscaler::Fsr3 ? $this->settings->upscaleSharpness : 0.0,
                $this->frameTimeMs,
            );
            $output = $this->nativeUpscaler->dispatch($scene, $mrt, self::MOTION_ATTACHMENT, self::REACTIVE_ATTACHMENT, $dispatch);
            if ($output !== null) {
                $this->temporalUpscalerThisFrame = $native;
                return $output;
            }
            // This frame goes through the engine's own resolve instead.
            $this->nativeUpscalerFailed($native, $this->nativeUpscaler->lastError());
        }

        $this->taaPass ??= new VioTaaPass($this->ctx, $this->conventions());
        // The MRT target's textures, looked up once per (re)allocation.
        $inputs = $this->temporalInputs;
        if ($inputs === null || $this->temporalInputsOf !== $mrt) {
            $inputs = [
                vio_render_target_texture($mrt, self::MOTION_ATTACHMENT),
                vio_render_target_texture($mrt, (int) constant('VIO_RT_DEPTH')),
                vio_render_target_texture($mrt, self::REACTIVE_ATTACHMENT),
            ];
            $this->temporalInputsOf = $mrt;
            $this->temporalInputs = $inputs;
        }
        [$motion, $depth, $reactive] = $inputs;
        $resolved = $this->taaPass->apply(
            $sceneTex,
            $motion,
            $depth,
            $reactive,
            $target->width(),
            $target->height(),
            max(1, $this->backbufferWidth),
            max(1, $this->backbufferHeight),
            $frame,
            $quad,
        );
        if ($resolved === null) {
            $this->temporalCamera->reset('resolve-unavailable');
        } else {
            $this->temporalUpscalerThisFrame = Quality\Upscaler::Taau;
        }
        return $resolved;
    }

    /**
     * Present the temporal resolve. With sharpening on (upscaleSharpness > 0)
     * the finished colour goes through an RGBA8 display-size target into FSR 1's
     * RCAS - the temporal blend softens, RCAS restores the edges - otherwise
     * straight into the swapchain. FXAA never runs on top of a temporal resolve.
     *
     * @param array{lift: list<float>, gamma: list<float>, gain: list<float>, saturation: float, vignette: float, viewport: list<float>, hdr: int, exposure: float, pq: int, paperWhite: float} $post
     */
    private function presentTemporal(VioTexture $sceneTex, VioMesh $quad, ?VioTexture $bloomTex, array $post): void
    {
        $w = max(1, $this->backbufferWidth);
        $h = max(1, $this->backbufferHeight);
        $sharpenTarget = null;
        // FSR 3 ran its own RCAS inside the dispatch: sharpening twice would halo.
        $sharpened = $this->temporalUpscalerThisFrame === Quality\Upscaler::Fsr3;
        if (!$sharpened && $this->settings->upscaleSharpness > 0.0 && ($this->shaderCache['fsr_rcas'] ?? null) instanceof \VioShader) {
            $key = "{$w}x{$h}";
            if ($this->temporalSharpenKey !== $key || $this->temporalSharpenTarget === null) {
                $this->temporalSharpenTarget = vio_render_target($this->ctx, ['width' => $w, 'height' => $h]) ?: null;
                $this->temporalSharpenKey = $key;
            }
            $sharpenTarget = $this->temporalSharpenTarget;
        }
        if ($sharpenTarget === null) {
            $this->bindPresentOutput($w, $h);
            $this->drawPassthrough($sceneTex, $quad, $bloomTex, $post);
            return;
        }

        // 1. Finish (bloom, tonemap, grade, vignette) into the RGBA8 target; the
        //    HDR10 encoding waits for the last pass.
        $finish = $post;
        $finish['pq'] = 0;
        vio_bind_render_target($this->ctx, $sharpenTarget);
        vio_viewport($this->ctx, 0, 0, $w, $h);
        vio_clear($this->ctx, 0, 0, 0, 1);
        $this->drawPassthrough($sceneTex, $quad, $bloomTex, $finish);
        vio_unbind_render_target($this->ctx);

        // 2. RCAS into the swapchain.
        $this->bindPresentOutput($w, $h);
        $this->bindPostProcessPipeline('fsr_rcas');
        vio_bind_texture($this->ctx, vio_render_target_texture($sharpenTarget), 0);
        vio_set_uniform($this->ctx, 'u_source', 0);
        vio_set_uniform($this->ctx, 'u_size', [(float) $w, (float) $h]);
        vio_set_uniform($this->ctx, 'u_sharpness', 2.0 * (1.0 - $this->settings->upscaleSharpness));
        vio_set_uniform($this->ctx, 'u_output_pq', $post['pq']);
        vio_set_uniform($this->ctx, 'u_paper_white', $post['paperWhite']);
        vio_draw($this->ctx, $quad);
    }

    /**
     * AMD FidelityFX Super Resolution 1 applies when the player picked it - or a
     * temporal upscaler this renderer does not run yet, whose fallback chain ends
     * here - and the scene renders below the display resolution; at full
     * resolution it would only add two passes.
     */
    private function fsrApplies(VioOffscreenTarget $target): bool
    {
        return $this->settings->effectiveUpscaler($this->knownCapabilities()) === Quality\Upscaler::Fsr1
            && ($target->width() < $this->backbufferWidth || $target->height() < $this->backbufferHeight)
            && $this->fsrShadersReady();
    }

    private function fsrShadersReady(): bool
    {
        return ($this->shaderCache['fsr_easu'] ?? null) instanceof \VioShader
            && ($this->shaderCache['fsr_rcas'] ?? null) instanceof \VioShader;
    }

    /**
     * FSR 1 present. The scene is resolved at render resolution into an RGBA8
     * target (bloom, tonemap, grade, vignette and FXAA as in the direct present,
     * without the HDR10 encoding), upscaled with EASU to the display size and
     * sharpened with RCAS into the swapchain, which also applies the HDR10
     * encoding. Returns false when the intermediate targets are unavailable; the
     * caller then presents directly.
     *
     * @param array{lift: list<float>, gamma: list<float>, gain: list<float>, saturation: float, vignette: float, viewport: list<float>, hdr: int, exposure: float, pq: int, paperWhite: float} $post
     */
    private function presentWithFsr(
        VioTexture $sceneTex,
        VioOffscreenTarget $target,
        VioMesh $quad,
        ?VioTexture $bloomTex,
        array $post,
    ): bool {
        $lowW = $target->width();
        $lowH = $target->height();
        $this->ensureFsrTargets($lowW, $lowH);
        $low = $this->fsrLowTarget;
        $upscaled = $this->fsrUpscaledTarget;
        if ($low === null || $upscaled === null) {
            return false;
        }

        // 1. Resolve at render resolution; the vignette follows that viewport.
        $lowPost = $post;
        $lowPost['pq'] = 0;
        $lowPost['viewport'] = [(float) $lowW, (float) $lowH];
        vio_bind_render_target($this->ctx, $low);
        vio_viewport($this->ctx, 0, 0, $lowW, $lowH);
        vio_clear($this->ctx, 0, 0, 0, 1);
        if ($this->fxaaSelected() && $this->fxaaPass !== null) {
            $this->fxaaPass->apply($sceneTex, $lowW, $lowH, $quad, $bloomTex, $this->bloomIntensity, $lowPost);
        } else {
            $this->bindPostProcessPipeline('passthrough_blit');
            vio_bind_texture($this->ctx, $sceneTex, 0);
            vio_set_uniform($this->ctx, 'u_source', 0);
            if ($bloomTex !== null) {
                vio_bind_texture($this->ctx, $bloomTex, 1);
                vio_set_uniform($this->ctx, 'u_bloom', 1);
                vio_set_uniform($this->ctx, 'u_bloom_intensity', $this->bloomIntensity);
            } else {
                vio_set_uniform($this->ctx, 'u_bloom_intensity', 0.0);
            }
            $this->setPostFinishUniforms($lowPost);
            vio_draw($this->ctx, $quad);
        }
        vio_unbind_render_target($this->ctx);

        // 2. EASU: render resolution -> display resolution.
        vio_bind_render_target($this->ctx, $upscaled);
        vio_viewport($this->ctx, 0, 0, $this->backbufferWidth, $this->backbufferHeight);
        vio_clear($this->ctx, 0, 0, 0, 1);
        $this->bindPostProcessPipeline('fsr_easu');
        vio_bind_texture($this->ctx, vio_render_target_texture($low), 0);
        vio_set_uniform($this->ctx, 'u_source', 0);
        vio_set_uniform($this->ctx, 'u_input_size', [(float) $lowW, (float) $lowH]);
        vio_draw($this->ctx, $quad);
        vio_unbind_render_target($this->ctx);

        // 3. RCAS into the swapchain.
        $this->bindPresentOutput($this->backbufferWidth, $this->backbufferHeight);
        $this->bindPostProcessPipeline('fsr_rcas');
        vio_bind_texture($this->ctx, vio_render_target_texture($upscaled), 0);
        vio_set_uniform($this->ctx, 'u_source', 0);
        vio_set_uniform($this->ctx, 'u_size', [(float) $this->backbufferWidth, (float) $this->backbufferHeight]);
        // ffx_fsr1.h takes the sharpness in stops, 0 = strongest.
        vio_set_uniform($this->ctx, 'u_sharpness', 2.0 * (1.0 - $this->settings->upscaleSharpness));
        vio_set_uniform($this->ctx, 'u_output_pq', $post['pq']);
        vio_set_uniform($this->ctx, 'u_paper_white', $post['paperWhite']);
        vio_draw($this->ctx, $quad);

        return true;
    }

    /** The two RGBA8 FSR targets, rebuilt when the render or display size changes. */
    private function ensureFsrTargets(int $lowW, int $lowH): void
    {
        $key = "{$lowW}x{$lowH}:{$this->backbufferWidth}x{$this->backbufferHeight}";
        if ($this->fsrTargetKey === $key && $this->fsrLowTarget !== null && $this->fsrUpscaledTarget !== null) {
            return;
        }
        $this->fsrLowTarget = vio_render_target($this->ctx, ['width' => $lowW, 'height' => $lowH]) ?: null;
        $this->fsrUpscaledTarget = vio_render_target($this->ctx, [
            'width' => max(1, $this->backbufferWidth),
            'height' => max(1, $this->backbufferHeight),
        ]) ?: null;
        $this->fsrTargetKey = $key;
    }

    /**
     * What this backend can apply, complete. Blocks for the first DLSS query
     * unless the disk cache knows the answer; a settings screen uses
     * {@see requestGraphicsCapabilities()}.
     */
    public function graphicsCapabilities(): Quality\GraphicsCapabilities
    {
        $probe = $this->lazyUpscalerProbe();
        if ($this->dlssPreparation?->isRunning() === true) {
            // php-vio answers "no" until the worker is done: that is no answer.
            $this->dlssPreparation->wait();
            $this->settleUpscalerProbes();
        }
        if ($probe !== null && $probe->known() === null) {
            $probe->settle();
            $this->capabilities = null;
        }
        return $this->knownCapabilities();
    }

    /**
     * Tell the renderer the picture may jump now: a loading screen, a scene change,
     * a pause. A stored DLSS that got ready behind its stand-in takes over here,
     * at the next frame. The engine reports {@see \PHPolygon\Event\SceneLoaded}, and
     * a camera cut counts by itself.
     */
    public function upscalerCutPoint(): void
    {
        $this->upscalerCutSeen = true;
    }

    /**
     * What this backend can apply, for settings screens
     * ({@see GraphicsSettingsManager::capabilities()}). Never blocks: while DLSS
     * is unknown it is pending, and the query runs at the start of the next frame,
     * so the frame that says so reaches the screen first.
     */
    public function requestGraphicsCapabilities(): Quality\GraphicsCapabilities
    {
        $probe = $this->lazyUpscalerProbe();
        if ($probe !== null && $probe->known() === null) {
            if ($probe->fromCache() !== null) {
                $this->capabilities = null;
            } else {
                $this->upscalerProbeRequested = true;
            }
        }
        return $this->knownCapabilities();
    }

    /** {@see settleUpscalerProbes()} has something to do. */
    public function upscalerProbeDue(): bool
    {
        $selected = $this->settings->upscaler === Quality\Upscaler::Dlss;
        $running = $this->dlssPreparation?->isRunning() === true;
        if (!$selected && !$this->upscalerProbeRequested && !$running) {
            return false;
        }
        $probe = $this->lazyUpscalerProbe();
        if ($probe === null) {
            return false;
        }
        if ($running) {
            return true;
        }
        return $selected
            ? !$probe->isSettledForUse() || $this->dlssHeldBack()
            : $probe->known() === null;
    }

    /**
     * Move the DLSS question on. Only outside a frame: at the frame boundary, and
     * from the engine behind the splash.
     *
     * With vio_upscaler_prepare this never blocks: the provider initialises on a
     * worker thread, a selected DLSS renders through the next entry of
     * {@see Quality\Upscaler::fallbackChain()} meanwhile and takes over when it is
     * ready - at the next cut for a stored setting, at once for one the player
     * just chose. A provider that fails leaves the stand-in in place.
     *
     * Without it (older php-vio, older plugin) the query blocks here: frames start
     * after the answer, and only a "no" moves the selection along the chain.
     */
    public function settleUpscalerProbes(): void
    {
        $due = $this->upscalerProbeDue();
        $cut = $this->upscalerCutSeen;
        $this->upscalerCutSeen = false;
        $probe = $due ? $this->lazyUpscalerProbe() : null;
        if ($probe === null) {
            $this->upscalerProbeRequested = false;
            return;
        }
        $selected = $this->settings->upscaler === Quality\Upscaler::Dlss;
        if ($this->preparesDlssInBackground()) {
            $this->advanceDlssPreparation($probe, $selected, $cut);
            if ($this->preparesDlssInBackground()) {
                $this->upscalerProbeRequested = false;
                return;
            }
        }
        $this->upscalerProbeRequested = false;
        $start = hrtime(true);
        if ($selected) {
            $probe->settleForUse();
            // Settings may have been applied against the stand-in.
            $this->offscreenDirty = true;
            $this->temporalCamera->reset('upscaler-probe');
        } else {
            $probe->settle();
        }
        $this->capabilities = null;
        FrameSpikeRecorder::note('upscaler', 1, (int) (hrtime(true) - $start));
    }

    private function preparesDlssInBackground(): bool
    {
        return !$this->dlssPrepareUnavailable && function_exists('vio_upscaler_prepare');
    }

    /** A selected DLSS that runs here but has not taken over from its stand-in yet. */
    private function dlssHeldBack(): bool
    {
        return $this->settings->upscaler === Quality\Upscaler::Dlss
            && !$this->dlssSwitched
            && $this->preparesDlssInBackground()
            && $this->dlssProbe?->known()?->supported === true;
    }

    /** One step of the worker-thread path; see {@see settleUpscalerProbes()}. */
    private function advanceDlssPreparation(Quality\LazyUpscalerProbe $probe, bool $selected, bool $cut): void
    {
        $known = $probe->fromCache();
        if ($selected && $known !== null && !$known->supported) {
            $this->capabilities = null;
            return;
        }
        $provider = (int) UpscalerDispatch::providerId(Quality\Upscaler::Dlss);
        $preparation = $this->dlssPreparation ??= new Quality\UpscalerPreparation(
            fn(): bool => vio_upscaler_prepare($this->ctx, $provider),
            fn(): array => vio_upscaler_info($this->ctx, $provider, false),
        );
        $state = $preparation->started() ? $preparation->poll() : $preparation->start();
        if ($state === 'idle') {
            $this->dlssPrepareUnavailable = true;
            $this->capabilities = null;
            return;
        }
        if ($state === 'preparing') {
            return;
        }
        if (!$probe->isSettledForUse()) {
            // Without the probe: a 'failed' one would be asked again and lose its reason.
            $info = vio_upscaler_info($this->ctx, $provider, false);
            $result = Quality\UpscalerProbeResult::fromProviderInfo($state === 'ready' && $info['supported'] === true, $info);
            $probe->accept($result);
            $this->capabilities = null;
            if (!$result->supported) {
                \PHPolygon\Engine::log("VioRenderer3D: DLSS is not available here: {$result->reason}");
            }
        }
        if ($this->dlssHeldBack() && ($this->dlssSwitchNow || $cut || $this->temporalFrame === null)) {
            $this->dlssSwitched = true;
            $this->dlssSwitchNow = false;
            $this->capabilities = null;
            $this->offscreenDirty = true;
            $this->temporalCamera->reset('upscaler-switch');
        }
    }

    /**
     * The DLSS query while it can run at all, null when that is already decided
     * without asking the provider ({@see nativeUpscalerNote()}).
     */
    private function lazyUpscalerProbe(): ?Quality\LazyUpscalerProbe
    {
        if (!function_exists('vio_upscaler_supported') || !defined('VIO_FEATURE_UPSCALER_NATIVE')
            || isset($this->nativeUpscalerFailures[Quality\Upscaler::Dlss->value])
            || !$this->temporalSupported()) {
            return null;
        }
        // The probe lives in a property of this renderer: closures bound to $this would
        // make a cycle, and the renderer with every GPU object it owns would outlive its
        // last variable until the cycle collector runs - possibly after its context was
        // destroyed (php-vio's OpenGL program caches then serve a new context stale
        // entries). Held weakly, the renderer is freed as soon as nobody holds it.
        $self = \WeakReference::create($this);
        return $this->dlssProbe ??= new Quality\LazyUpscalerProbe(
            Quality\Upscaler::Dlss->value . '@' . vio_backend_name($this->ctx),
            static fn(): Quality\UpscalerProbeResult => $self->get()?->queryUpscalerProvider(Quality\Upscaler::Dlss)
                ?? new Quality\UpscalerProbeResult(false, 'renderer released', cacheable: false),
            static fn(): ?string => $self->get()?->upscalerDeviceKey(),
            $this->upscalerProbeCachePath !== '' ? new Quality\UpscalerProbeCache($this->upscalerProbeCachePath) : null,
        );
    }

    /** Device, driver, php-vio version and NGX project id of this context; null without vio_adapters(). */
    private function upscalerDeviceKey(): ?string
    {
        if (!function_exists('vio_adapters') || !function_exists('vio_gpu_info')) {
            return null;
        }
        $backend = vio_backend_name($this->ctx);
        $gpu = vio_gpu_info();
        return Quality\UpscalerProbeCache::deviceKey(
            $backend,
            is_array($gpu) ? (string) $gpu['name'] : '',
            vio_adapters($backend)[$backend] ?? [],
            (string) phpversion('vio'),
            (string) ini_get('vio.dlss_project_id'),
        );
    }

    /**
     * What is known right now: asks no slow provider, so the render path can
     * call it several times per frame. Only a request for DLSS depends on what
     * is pending here - no other fallback chain contains it.
     */
    private function knownCapabilities(): Quality\GraphicsCapabilities
    {
        // The render path resolves the upscaler through this too; a probe taken
        // before the FSR shaders compiled must not pin the fallback for good.
        if ($this->capabilities !== null
            && !$this->capabilities->supportsUpscaler(Quality\Upscaler::Fsr1)
            && $this->fsrShadersReady()) {
            $this->capabilities = null;
        }
        if ($this->capabilities !== null) {
            return $this->capabilities;
        }
        // TAA and TAAU run where the MRT scene path can carry motion vectors and
        // the resolve can sample the depth of a colour target (php-vio >= 2.32).
        $temporal = $this->temporalSupported();
        $upscalers = [Quality\Upscaler::Off];
        if ($this->fsrShadersReady()) {
            $upscalers[] = Quality\Upscaler::Fsr1;
        }
        $notes = [];
        if ($temporal) {
            $upscalers[] = Quality\Upscaler::Taau;
        } else {
            $notes[Quality\Upscaler::Taau->value] = 'Needs multiple render targets and depth sampling (php-vio 2.32+)';
        }
        // Native upscalers: only what the provider runs on this device. What is
        // not offered falls back along Upscaler::fallbackChain().
        $pending = [];
        foreach ([Quality\Upscaler::Fsr3, Quality\Upscaler::Dlss] as $native) {
            if ($native === Quality\Upscaler::Dlss
                && ($probe = $this->lazyUpscalerProbe()) !== null && $probe->known() === null) {
                $pending[] = $native;
                $notes[$native->value] = 'Checking this device ...';
                continue;
            }
            if ($native === Quality\Upscaler::Dlss && $this->dlssHeldBack()) {
                $pending[] = $native;
                $notes[$native->value] = $this->dlssPreparation?->state() === 'ready'
                    ? 'Ready, starts at the next scene change'
                    : 'Preparing ...';
                continue;
            }
            $note = $this->nativeUpscalerNote($native, $temporal);
            if ($note === null) {
                $upscalers[] = $native;
            } else {
                $notes[$native->value] = $note;
            }
        }
        return $this->capabilities ??= new Quality\GraphicsCapabilities(
            shadingRate: $this->shadingRateAvailable(),
            hdrOutput: defined('VIO_FEATURE_HDR_OUTPUT') && vio_supports_feature($this->ctx, VIO_FEATURE_HDR_OUTPUT),
            lowLatency: $this->conventions()->isDirect3D(),
            msaa: !defined('VIO_FEATURE_RENDER_TARGET_MSAA')
                || vio_supports_feature($this->ctx, VIO_FEATURE_RENDER_TARGET_MSAA),
            temporalAntiAliasing: $temporal,
            screenSpaceReflections: true,
            fieldtracingSdf: $this->supportsTexture3D(),
            surfaceRelief: true,
            upscalers: $upscalers,
            upscalerNotes: $notes,
            pendingUpscalers: $pending,
            rayTracing: $this->rayQueryAvailable(),
            meshShaders: $this->meshShadersAvailable(),
            occlusionCulling: $this->meshShadersAvailable() && $this->hizUnit() >= 0,
            bindless: $this->bindlessSupported(),
            screenSpaceEffects: $this->screenSpaceEffectsSupported(),
        );
    }

    /**
     * Why a native upscaler is not offered here, null when it is: it needs the
     * temporal path (motion vectors), php-vio's native upscaler module
     * (VIO_FEATURE_UPSCALER_NATIVE) and its provider running on this device -
     * otherwise php-vio's own reason (missing runtime library, not an RTX GPU,
     * driver too old, WARP ...). A provider that failed at runtime stays out.
     */
    private function nativeUpscalerNote(Quality\Upscaler $upscaler, bool $temporal): ?string
    {
        $provider = UpscalerDispatch::providerId($upscaler);
        if ($provider === null) {
            return 'Not a native upscaler';
        }
        if (isset($this->nativeUpscalerFailures[$upscaler->value])) {
            return 'Failed on this device: ' . $this->nativeUpscalerFailures[$upscaler->value];
        }
        if (!function_exists('vio_upscaler_supported') || !defined('VIO_FEATURE_UPSCALER_NATIVE')) {
            return 'Needs php-vio with native upscalers (2.32+)';
        }
        if (!$temporal) {
            return 'Needs motion vectors: multiple render targets and depth sampling';
        }
        $result = $upscaler === Quality\Upscaler::Dlss
            ? $this->lazyUpscalerProbe()?->known()
            : $this->queryUpscalerProvider($upscaler);
        if ($result?->supported === true) {
            return null;
        }
        return $result !== null && $result->reason !== '' ? $result->reason : 'Not supported on this device';
    }

    /**
     * Ask php-vio about a provider. DLSS blocks here on its first call per
     * context, whichever vio_upscaler_* function that is. The feature flag comes
     * second: it means "any provider", so it says nothing about this one, and
     * before vio_upscaler_prepare it queries DLSS too when FSR 3 is missing.
     */
    private function queryUpscalerProvider(Quality\Upscaler $upscaler): Quality\UpscalerProbeResult
    {
        $provider = (int) UpscalerDispatch::providerId($upscaler);
        $supported = vio_upscaler_supported($this->ctx, $provider)
            && vio_supports_feature($this->ctx, (int) constant('VIO_FEATURE_UPSCALER_NATIVE'));
        return Quality\UpscalerProbeResult::fromProviderInfo($supported, vio_upscaler_info($this->ctx, $provider));
    }

    /**
     * Colour-grade + vignette parameters for the final present pass, from
     * GraphicsSettings. Grade and vignette are applied full-screen on the
     * composited image (geometry + sky + bloom) so they cover everything
     * uniformly — the mesh shader no longer bakes them per-fragment.
     *
     * @return array{lift: list<float>, gamma: list<float>, gain: list<float>, saturation: float, vignette: float, viewport: list<float>, hdr: int, exposure: float, pq: int, paperWhite: float}
     */
    private function postFinishParams(): array
    {
        $g = $this->settings->colorGrading->params();
        return [
            // HDR10 backbuffer (vio_create 'hdr_output' active): the resolve
            // PQ-encodes its display-referred result, with paperWhite nits as
            // the luminance of display white. 0 on an sRGB backbuffer, and 0
            // when php-vio encodes the whole frame at vio_end (hdr_composite).
            'pq'         => $this->outputIsHdr10() && !$this->outputIsHdrComposite() ? 1 : 0,
            'paperWhite' => $this->settings->hdrPaperWhite,
            'lift'       => $g['lift'],
            'gamma'      => $g['gamma'],
            'gain'       => $g['gain'],
            'saturation' => $g['saturation'],
            'vignette'   => (float) $this->settings->vignetteIntensity,
            'viewport'   => [(float) $this->backbufferWidth, (float) $this->backbufferHeight],
            // HDR resolve: when the offscreen scene was FP16 linear, the resolve
            // pass (passthrough/fxaa) must add bloom in linear, then exposure +
            // ACES + gamma BEFORE grade/vignette. On the LDR path these are off
            // and the resolve behaves byte-for-byte as before.
            'hdr'        => $this->sceneTargetIsHdr() ? 1 : 0,
            'exposure'   => $this->exposure,
        ];
    }

    /** Cached vio_swapchain_info()['hdr_output'] (null = not probed yet). */
    private ?bool $hdr10Output = null;

    /** Cached vio_swapchain_info()['hdr_composite'] (null = not probed yet). */
    private ?bool $hdrComposite = null;

    /**
     * Whether the swapchain presents HDR10 (10-bit ST 2084) this session —
     * php-vio decided that at window creation from GraphicsSettings::$hdrOutput
     * and the display's HDR mode.
     */
    public function outputIsHdr10(): bool
    {
        if ($this->hdr10Output === null) {
            $this->hdr10Output = false;
            if (function_exists('vio_swapchain_info')) {
                $info = vio_swapchain_info($this->ctx);
                $this->hdr10Output = (bool) $info['hdr_output'];
            }
        }
        return $this->hdr10Output;
    }

    /**
     * Whether php-vio draws the frame into an SDR layer and PQ-encodes it at
     * vio_end (vio_create 'hdr_composite', php-vio >= 2.37, D3D12). The resolve
     * then writes display-referred values like on an SDR backbuffer, and 2D
     * blends like SDR. Older php-vio and other backends report no key / false.
     */
    public function outputIsHdrComposite(): bool
    {
        if ($this->hdrComposite === null) {
            $this->hdrComposite = false;
            if (function_exists('vio_swapchain_info')) {
                $info = vio_swapchain_info($this->ctx);
                $this->hdrComposite = (bool) ($info['hdr_composite'] ?? false);
            }
        }
        return $this->hdrComposite;
    }

    /**
     * Upload the {@see postFinishParams} onto the currently bound present shader.
     *
     * @param array{lift: list<float>, gamma: list<float>, gain: list<float>, saturation: float, vignette: float, viewport: list<float>, hdr: int, exposure: float, pq: int, paperWhite: float} $post
     */
    private function setPostFinishUniforms(array $post): void
    {
        vio_set_uniform($this->ctx, 'u_output_pq', $post['pq']);
        vio_set_uniform($this->ctx, 'u_paper_white', $post['paperWhite']);
        vio_set_uniform($this->ctx, 'u_grade_lift', $post['lift']);
        vio_set_uniform($this->ctx, 'u_grade_gamma', $post['gamma']);
        vio_set_uniform($this->ctx, 'u_grade_gain', $post['gain']);
        vio_set_uniform($this->ctx, 'u_grade_saturation', $post['saturation']);
        vio_set_uniform($this->ctx, 'u_vignette_intensity', $post['vignette']);
        vio_set_uniform($this->ctx, 'u_viewport_size', $post['viewport']);
        vio_set_uniform($this->ctx, 'u_hdr_resolve', $post['hdr']);
        vio_set_uniform($this->ctx, 'u_exposure', $post['exposure']);
    }

    /**
     * Extract + two-pass-blur the bright pixels of the (tonemapped LDR) scene
     * into a half-res bloom buffer, returning the blurred texture for the
     * present pass to add. Returns null when the bloom targets are unavailable.
     * Leaves the swapchain bound (the final vio_unbind_render_target restores it).
     */
    private function renderBloom(VioTexture $sceneTex, VioMesh $quad, ?float $threshold = null): ?VioTexture
    {
        $this->ensureBloomTargets();
        $extract = $this->bloomExtractTarget;
        $ping = $this->bloomPingTarget;
        $pong = $this->bloomPongTarget;
        if ($extract === null || $ping === null || $pong === null) {
            return null;
        }
        $bw = max(1, $this->bloomWidth);
        $bh = max(1, $this->bloomHeight);
        // FP16 PSO variant when the bloom targets are HDR (matches the target on
        // D3D12). The scene texture is linear HDR on this path, so the bright
        // pass extracts the >threshold linear energy unclamped.
        $hdr = $this->bloomTargetsHdr;

        // Bright-pass extract: scene → extract.
        vio_bind_render_target($this->ctx, $extract);
        vio_viewport($this->ctx, 0, 0, $bw, $bh);
        vio_clear($this->ctx, 0, 0, 0, 1);
        $this->bindPostProcessPipeline('bloom_extract', $hdr);
        vio_bind_texture($this->ctx, $sceneTex, 0);
        vio_set_uniform($this->ctx, 'u_scene', 0);
        vio_set_uniform($this->ctx, 'u_threshold', $threshold ?? $this->bloomThreshold);
        vio_draw($this->ctx, $quad);
        vio_unbind_render_target($this->ctx);

        // Horizontal blur: extract → ping.
        vio_bind_render_target($this->ctx, $ping);
        vio_viewport($this->ctx, 0, 0, $bw, $bh);
        vio_clear($this->ctx, 0, 0, 0, 1);
        $this->bindPostProcessPipeline('bloom_blur', $hdr);
        vio_bind_texture($this->ctx, vio_render_target_texture($extract), 0);
        vio_set_uniform($this->ctx, 'u_source', 0);
        vio_set_uniform($this->ctx, 'u_direction', [1.0 / $bw, 0.0]);
        vio_draw($this->ctx, $quad);
        vio_unbind_render_target($this->ctx);

        // Vertical blur: ping → pong.
        vio_bind_render_target($this->ctx, $pong);
        vio_viewport($this->ctx, 0, 0, $bw, $bh);
        vio_clear($this->ctx, 0, 0, 0, 1);
        $this->bindPostProcessPipeline('bloom_blur', $hdr);
        vio_bind_texture($this->ctx, vio_render_target_texture($ping), 0);
        vio_set_uniform($this->ctx, 'u_source', 0);
        vio_set_uniform($this->ctx, 'u_direction', [0.0, 1.0 / $bh]);
        vio_draw($this->ctx, $quad);
        vio_unbind_render_target($this->ctx);

        return vio_render_target_texture($pong);
    }

    /**
     * (Re)allocate the half-res bloom targets to match the current backbuffer.
     * initPostProcess() creates them at the splash resolution, so they must be
     * rebuilt once the real window size is known and whenever it changes.
     */
    private function ensureBloomTargets(): void
    {
        $bw = max(1, (int)($this->backbufferWidth / 2));
        $bh = max(1, (int)($this->backbufferHeight / 2));
        // FP16 bloom targets when the scene is HDR, so extracted highlights keep
        // their >1 energy through the blur for a soft, bright glow (RGBA8 would
        // clamp the bright pass back to 1.0 and flatten the bloom). Tracked so a
        // change in the HDR gate rebuilds them alongside a size change.
        $hdr = $this->sceneTargetIsHdr();
        if ($this->bloomExtractTarget !== null
            && $this->bloomWidth === $bw && $this->bloomHeight === $bh
            && $this->bloomTargetsHdr === $hdr) {
            return;
        }
        $cfg = ['width' => $bw, 'height' => $bh];
        if ($hdr) {
            $cfg['hdr'] = true;
        }
        $this->bloomExtractTarget = vio_render_target($this->ctx, $cfg) ?: null;
        $this->bloomPingTarget    = vio_render_target($this->ctx, $cfg) ?: null;
        $this->bloomPongTarget    = vio_render_target($this->ctx, $cfg) ?: null;
        $this->bloomWidth  = $bw;
        $this->bloomHeight = $bh;
        $this->bloomTargetsHdr = $hdr;
    }

    public function setAnimationTime(float $seconds): void
    {
        $this->globalTime = $seconds;
        $this->animationClockDriven = true;
    }

    /** Whether the context offers inline ray queries (VIO_FEATURE_RAY_QUERY). */
    private function rayQueryAvailable(): bool
    {
        return $this->rayQuery ??= function_exists('vio_acceleration_structure') && defined('VIO_FEATURE_RAY_QUERY')
            && vio_supports_feature($this->ctx, VIO_FEATURE_RAY_QUERY);
    }

    private ?bool $rayQuery = null;
    private ?\VioAccelerationStructure $rtScene = null;
    private bool $rtSceneReady = false;
    /** @var list<array{mesh: \VioMesh, transform: list<float>}> the static opaque instances of the last frame */
    private array $rtPending = [];
    private string $rtPendingKey = '';
    private string $rtBuiltKey = '';
    private string $rtPendingAlbedo = '';
    private ?\VioBuffer $rtAlbedoBuffer = null;
    private string $rtAlbedoBytes = '';
    /**
     * Last content of each static flat batch folded into $rtPendingKey, and the
     * generation number it was given - keyed like
     * {@see InstancedBatchCuller::staticSphere()}'s static identity (the caller's
     * staticKey, else mesh + material). A flat batch is compared whole, the same
     * convention as {@see resolveInstanceDataOnce()}: cheap when the caller
     * re-sends the cached merge, no stringifying its floats into the key
     * otherwise. Catches a batch that keeps its staticKey and instance count but
     * swaps its matrices, mesh or material underneath them (a construction-state
     * reveal replacing N "ruin" instances with N "finished" ones) - without it
     * {@see collectRayTracedScene()} kept the same signature and the
     * acceleration structure never rebuilt. The generation lives inside the entry
     * (not a parallel per-key map) so dropping an entry - invalidateStaticInstances(),
     * scene unload - never hands out a number that was already folded into
     * $rtBuiltKey: {@see $rtStaticGenerationCounter} only ever counts up.
     *
     * @var array<string, array{0: string, 1: string, 2: array<float>, 3: int}>
     */
    private array $rtStaticContent = [];
    /** Never reset - see {@see $rtStaticContent}. */
    private int $rtStaticGenerationCounter = 0;

    /**
     * Ray-traced shadows (shader plan 10.1): the acceleration structure over the
     * last frame's static opaque draws, built or updated before the frame opens
     * (php-vio builds outside vio_begin) - a refit when only transforms moved.
     *
     * A content-driven update (anything past the very first build) must run
     * outside an open vio_begin()/vio_end() frame - php-vio refuses it and
     * returns false otherwise (vio_acceleration_structure_update: "call it
     * outside vio_begin / vio_end"). $rtBuiltKey only advances on a REAL
     * success: recording a refused update as "built" would freeze $rtScene on
     * its old content forever - the early return above compares
     * $rtBuiltKey === $rtPendingKey and would never retry again, not just run
     * one frame behind. Found via {@see VioRenderer3D::renderToImage()}, whose
     * own now-fixed ordering bug used to feed this exact failure on every
     * second-or-later call.
     */
    private function updateRayTracedScene(): void
    {
        $this->rtSceneReady = false;
        if (!($this->settings->rayTracedShadows || $this->settings->rayTracedReflections || $this->settings->rayTracedProbes || $this->settings->rayTracedGi) || !$this->rayQueryAvailable() || $this->rtPending === []) {
            return;
        }
        if ($this->rtScene !== null && $this->rtBuiltKey === $this->rtPendingKey) {
            $this->rtSceneReady = true;
            return;
        }
        if ($this->rtScene === null) {
            $as = @vio_acceleration_structure($this->ctx, $this->rtPending);
            $this->rtScene = $as === false ? null : $as;
            $ok = $this->rtScene !== null;
        } else {
            $ok = @vio_acceleration_structure_update($this->ctx, $this->rtScene, $this->rtPending) !== false;
        }
        $this->rtSceneReady = $this->rtScene !== null;
        if (!$ok) {
            // Keep the old $rtBuiltKey (and the old albedo buffer, which still
            // matches the old content) so the next frame retries instead of
            // believing it is already current.
            return;
        }
        $this->rtBuiltKey = $this->rtPendingKey;
        if ($this->rtPendingAlbedo !== '') {
            $buf = vio_storage_buffer($this->ctx, ['data' => $this->rtPendingAlbedo, 'stride' => 4]);
            $this->rtAlbedoBuffer = $buf === false ? null : $buf;
            $this->rtAlbedoBytes = $this->rtPendingAlbedo;
        }
    }

    /**
     * Bake the SH-L1 probe field by ray tracing the scene (shader plan 10.1,
     * Fieldtracing\RtProbeBaker): the acceleration structure and instance colours of
     * ray-traced shadows / reflections. Outside a frame. Null without them.
     *
     * @param array{0: float, 1: float, 2: float} $origin
     * @param array{0: float, 1: float, 2: float} $sunDir
     * @return list<float>|null
     */
    public function bakeRayTracedProbes(array $origin, int $pnx, int $pny, int $pnz, float $pcell, int $nDir, array $sunDir): ?array
    {
        if ($this->rtScene === null || $this->rtAlbedoBytes === '') {
            return null;
        }
        return \PHPolygon\Fieldtracing\RtProbeBaker::tryFill($this->ctx, $this->rtScene, $this->rtAlbedoBytes, $origin, $pnx, $pny, $pnz, $pcell, $nDir, $sunDir);
    }

    /**
     * Collect this frame's static opaque draws for next frame's acceleration structure.
     *
     * @param list<object> $commands
     */
    private function collectRayTracedScene(array $commands): void
    {
        if (!($this->settings->rayTracedShadows || $this->settings->rayTracedReflections || $this->settings->rayTracedProbes || $this->settings->rayTracedGi) || !$this->rayQueryAvailable()) {
            return;
        }
        $inst = [];
        $albedo = [];
        $key = '';
        foreach ($commands as $cmd) {
            if ($cmd instanceof DrawMesh) {
                $mat = MaterialRegistry::get($cmd->materialId);
                if ($mat === null || $mat->alpha < 0.9 || !$cmd->castShadows) {
                    continue;
                }
                $mesh = $this->uploadMesh($cmd->meshId);
                if ($mesh === null) {
                    continue;
                }
                $t = $cmd->modelMatrix->toArray();
                $inst[] = ['mesh' => $mesh, 'transform' => array_values($t)];
                $em = max($mat->emission->r, $mat->emission->g, $mat->emission->b);
                array_push($albedo, $mat->albedo->r, $mat->albedo->g, $mat->albedo->b, $em);
                $key .= $cmd->meshId . spl_object_id($cmd->modelMatrix) . ';';
            } elseif ($cmd instanceof DrawMeshInstanced && $cmd->isStatic && $cmd->storageBuffer === null && $cmd->castShadows) {
                $mat = MaterialRegistry::get($cmd->materialId);
                $mesh = $mat !== null && $mat->alpha >= 0.9 ? $this->uploadMesh($cmd->meshId) : null;
                if ($mesh === null) {
                    continue;
                }
                $flat = $cmd->hasFlatMatrices() ? $cmd->flatMatrices : [];
                for ($i = 0; $i + 15 < count($flat); $i += 16) {
                    $t = array_slice($flat, $i, 16);
                    $t[3] = 0.0; $t[7] = 0.0; $t[11] = 0.0;
                    $inst[] = ['mesh' => $mesh, 'transform' => array_values($t)];
                    array_push($albedo, $mat->albedo->r, $mat->albedo->g, $mat->albedo->b, max($mat->emission->r, $mat->emission->g, $mat->emission->b));
                }
                // Same identity as the caller sees in staticSphere()/resolveInstanceDataOnce():
                // the caller's key, else mesh + material (two unkeyed batches that share both
                // need their own staticKey - same contract as the static instance cache).
                $identity = $cmd->staticKey !== null ? 'k:' . $cmd->staticKey : $cmd->meshId . ':' . $cmd->materialId;
                $prev = $this->rtStaticContent[$identity] ?? null;
                if ($prev !== null && $prev[0] === $cmd->meshId && $prev[1] === $cmd->materialId && $prev[2] === $flat) {
                    $generation = $prev[3];
                } else {
                    $generation = ++$this->rtStaticGenerationCounter;
                    $this->rtStaticContent[$identity] = [$cmd->meshId, $cmd->materialId, $flat, $generation];
                }
                $key .= $identity . ':' . $generation . ';';
            }
        }
        $this->rtPending = $inst;
        $this->rtPendingKey = md5($key);
        $this->rtPendingAlbedo = $albedo !== [] ? pack('f*', ...$albedo) : '';
    }

    /** @var array{0: int, 1: int, 2: int}|null grid of the ingested probe field */
    private ?array $probeDims = null;
    private string $rtProbeKey = '';

    /**
     * Ray-traced probe update (shader plan 10.1, GraphicsSettings::$rayTracedProbes):
     * re-bake the ingested probe field through the acceleration structure whenever
     * the traced scene or the sun moved, and swap its three channel volumes in place.
     * The grid, origin, size and range stay those of the baked field.
     */
    private function updateRayTracedProbes(): void
    {
        if (!$this->settings->rayTracedProbes || !$this->rtSceneReady || $this->probeDims === null
            || $this->probeOrigin === null || $this->probeSize === null || $this->probeTex === null) {
            return;
        }
        $sun = $this->frameSunDirection ?? new Vec3(0.0, 1.0, 0.0);
        $key = $this->rtBuiltKey . sprintf(':%.2f:%.2f:%.2f', $sun->x, $sun->y, $sun->z);
        if ($key === $this->rtProbeKey) {
            return;
        }
        $this->rtProbeKey = $key;
        [$w, $h, $d] = $this->probeDims;
        $pcell = max($this->probeSize->x / max(1, $w - 1), $this->probeSize->y / max(1, $h - 1), $this->probeSize->z / max(1, $d - 1));
        $c = $this->bakeRayTracedProbes([$this->probeOrigin->x, $this->probeOrigin->y, $this->probeOrigin->z], $w, $h, $d, $pcell, 64, [$sun->x, $sun->y, $sun->z]);
        if ($c === null) {
            return;
        }
        $data = '';
        foreach ([0, 4, 8] as $off) {
            $data .= \PHPolygon\Fieldtracing\RtProbeBaker::packChannel($c, $off, $this->probeRange);
        }
        $tex = vio_texture_3d($this->ctx, [
            'data' => $data, 'width' => $w, 'height' => $h, 'depth' => $d * 3,
            'filter' => VIO_FILTER_LINEAR, 'wrap' => VIO_WRAP_CLAMP,
        ]);
        if ($tex !== false) {
            $this->probeTex = $tex;
        }
    }

    /**
     * Keep beginFrame() from finishing a material-driven program rebuild: with true the frame opens without
     * touching the programs, so a game can paint frames (a boot screen) between the steps of
     * {@see warmMaterialPrograms()}. Nothing is lost: the registry changes stay pending and the stepped warm (or
     * the first frame after setting this back to false) does the rebuild. While it is set, render() draws nothing:
     * the mesh programs may be missing or dropped mid-rebuild. Default false = the previous behaviour.
     */
    public function deferProgramRefresh(bool $defer): void
    {
        $this->programRefreshDeferred = $defer;
    }

    private bool $programRefreshDeferred = false;

    /** Whether {@see deferProgramRefresh()} is set: frames draw no 3D meshes, so {@see warmScene()} refuses. */
    public function programRefreshDeferred(): bool
    {
        return $this->programRefreshDeferred;
    }

    /**
     * For frames that have to be real although the game deferred its programs (the
     * first-launch calibration times them): compiles what is missing, one program per
     * step with $onStep after each, and lifts the deferral. The returned closure puts
     * it back.
     *
     * @param (\Closure(MaterialWarmStep): void)|null $onStep
     * @return \Closure(): void
     */
    public function drawDespiteDeferral(?\Closure $onStep = null): \Closure
    {
        $wasDeferred = $this->programRefreshDeferred;
        if ($wasDeferred || !$this->shadersWarmed) {
            foreach ($this->warmMaterialPrograms() as $step) {
                if ($onStep !== null) {
                    $onStep($step);
                }
            }
        }
        $this->programRefreshDeferred = false;

        return function () use ($wasDeferred): void {
            $this->programRefreshDeferred = $wasDeferred;
        };
    }

    public function beginFrame(): void
    {
        // Program (re)builds before the frame opens, not between two draws.
        if (!$this->programRefreshDeferred) {
            $this->refreshAutoOmissions(true);
        }
        $this->bakedLightActiveThisFrame = false;
        $this->updateRayTracedScene();
        $this->updateRayTracedProbes();
        $size = vio_framebuffer_size($this->ctx);
        if ($size[0] > 0 && $size[1] > 0) {
            $this->width = $size[0];
            $this->height = $size[1];
        }

        $this->backbufferWidth  = $this->width;
        $this->backbufferHeight = $this->height;

        $this->shaderOverride = null;
        if (!$this->animationClockDriven) {
            $this->globalTime += 1.0 / 60.0;
        }
        $now = microtime(true);
        if ($this->lastFrameStart > 0.0) {
            $this->frameTimeMs = max(0.1, min(250.0, ($now - $this->lastFrameStart) * 1000.0));
        }
        $this->lastFrameStart = $now;
        $this->temporalUpscalerThisFrame = null;
        $this->gpuMarkCount = 0;
        $this->gpuMarksThisFrame = PerfProfiler::isActive() && $this->gpuMarksSupported();

        // Before the deferred settings: an answer can change the render size.
        $this->settleUpscalerProbes();

        // Apply any settings change queued by applySettings() since the last
        // frame. MUST run here — before beginOffscreenIfRequired() binds the
        // offscreen target and before renderer2D->beginFrame()/vio_begin() opens
        // the command list — so releasing/reallocating GPU render targets never
        // happens while a frame's command list is open and still references them.
        $this->applyDeferredSettings();

        $this->beginOffscreenIfRequired();
        $this->syncNativeUpscaler();
        $this->applyShadingRate($this->settings->shadingRate);
        $this->applyFoveatedShading($this->settings->foveatedShading);
    }

    public function endFrame(): void
    {
        $this->frameOpened();
        // UI and post-processing shade every pixel; only the scene pass ran coarse.
        $this->applyShadingRate(Quality\ShadingRate::Full);
        $this->applyFoveatedShading(false);
        if ($this->offscreenActive) {
            $this->presentOffscreenIfActive();
            $this->gpuMark('post');
        }
        $this->renderTemporalDebugView();
        $this->renderShadowMapDebug();
        vio_draw_3d($this->ctx);
        $this->sampleGpuFrameTime();
        $this->sampleGpuPassTimes();
    }

    /**
     * GPU time of the most recently completed frame in milliseconds, from
     * php-vio's timestamp queries (VIO_FEATURE_GPU_TIMESTAMP, php-vio >= 2.12).
     * Trails the CPU by one to two frames; -1 when the backend has no
     * timestamps or no frame has finished yet. Recorded per frame as the
     * profiler section `render3d.gpu`, so the overlay shows CPU and GPU cost
     * side by side — the quickest way to tell a CPU-bound frame from a
     * GPU-bound one.
     */
    public function gpuFrameTimeMs(): float
    {
        return $this->lastGpuFrameMs;
    }

    private float $lastGpuFrameMs = -1.0;

    private function sampleGpuFrameTime(): void
    {
        if (!function_exists('vio_gpu_frame_time')) {
            return;
        }
        $ms = vio_gpu_frame_time($this->ctx);
        $this->lastGpuFrameMs = $ms;
        if ($ms >= 0.0) {
            PerfProfiler::record('render3d.gpu', (int) round($ms * 1_000_000.0));
        }
    }

    /**
     * GPU milliseconds per pass of the most recently completed frame, in pass
     * order: frame_start (what ran before the first pass, such as compute
     * dispatches of particle systems), shadow, envcube, gbuffer, ssao, sdfao,
     * sky, opaque, transparent, composite, ssr, outline, taa or upscale, bloom,
     * post. Only passes that ran appear; each is also recorded per frame as the
     * profiler section `render3d.gpu.<pass>`. UI and present come after the
     * last mark: they are the rest of `render3d.gpu`. Empty without an active
     * profiler or without GPU timestamps. Like gpuFrameTimeMs() it trails the
     * CPU by one to two frames.
     *
     * @return array<string, float>
     */
    public function gpuPassTimesMs(): array
    {
        return $this->lastGpuPassMs;
    }

    /** @var array<string, float> */
    private array $lastGpuPassMs = [];

    /**
     * Marks run only for the profiler: on Metal each one ends the command
     * buffer of its section, a cost a running game must not carry.
     */
    private bool $gpuMarksThisFrame = false;

    private int $gpuMarkCount = 0;

    private ?bool $gpuMarksAvailable = null;

    private function gpuMarksSupported(): bool
    {
        return $this->gpuMarksAvailable ??= function_exists('vio_gpu_timestamp')
            && function_exists('vio_gpu_timings')
            && defined('VIO_FEATURE_GPU_TIMESTAMP')
            && vio_supports_feature($this->ctx, VIO_FEATURE_GPU_TIMESTAMP);
    }

    /** End the GPU section of $pass: it began at the previous mark of the frame. */
    private function gpuMark(string $pass): void
    {
        if (!$this->gpuMarksThisFrame || $this->gpuMarkCount >= self::MAX_GPU_MARKS) {
            return;
        }
        $this->gpuMarkCount++;
        vio_gpu_timestamp($this->ctx, $pass);
    }

    private function sampleGpuPassTimes(): void
    {
        if (!$this->gpuMarksThisFrame) {
            return;
        }
        $timings = vio_gpu_timings($this->ctx);
        if ($timings === false) {
            return;
        }
        $this->lastGpuPassMs = $timings;
        foreach ($timings as $pass => $ms) {
            PerfProfiler::record('render3d.gpu.' . $pass, (int) round($ms * 1_000_000.0));
        }
    }

    /**
     * Render a command list off-screen and return the framebuffer as raw RGBA
     * bytes (width * height * 4). The generic vio path for native-backend pixel
     * VRT — runs on whatever backend the context uses: D3D11/D3D12 (WARP-capable
     * headless on Windows), Vulkan (lavapipe headless on Linux), or OpenGL.
     *
     * Geometry renders on every backend with a 3D pipeline (Metal, D3D11/D3D12,
     * OpenGL). The context should be sized to width×height (headless
     * vio_create(..., ['headless' => true, 'vsync' => false])).
     *
     * Assumes default graphics settings (no render-scale / AA / bloom), so the
     * renderer draws straight into the bound target with no intermediate
     * post-process offscreen. The caller must NOT already have an open frame.
     *
     * beginFrame() runs BEFORE vio_begin() opens the command list - the same
     * order Engine.php uses (renderer3D->beginFrame() then
     * renderer2D->beginFrame(), which is what actually calls vio_begin()).
     * Getting this backwards used to run a SECOND (content-driven)
     * vio_acceleration_structure_update() call inside an already-open frame,
     * where php-vio refuses it and returns false - silently, behind the `@`
     * in {@see updateRayTracedScene()} - so a caller driving ray-traced
     * shadows/reflections/GI/probes purely through renderToImage() (as the
     * tests do) never saw a second real update succeed.
     */
    public function renderToImage(
        RenderCommandList $commandList,
        int $width,
        int $height,
        ?Color $clear = null,
    ): string {
        $width  = max(1, $width);
        $height = max(1, $height);

        $rt = vio_render_target($this->ctx, ['width' => $width, 'height' => $height]);
        if ($rt === false) {
            return '';
        }

        $this->drawListInto($rt, $commandList, $width, $height, $clear);

        // Read the OFFSCREEN target, not the swapchain: the scene was drawn into
        // $rt. vio_read_render_target returns top-down RGBA8 on every backend.
        $rgba = vio_read_render_target($rt);
        return $rgba === false ? '' : $rgba;
    }

    /**
     * Dry-run a scene's first frame into a private target nobody sees: its shadow pass (shadow map targets,
     * caster mesh uploads, shadow pipelines), mesh and texture uploads and first-use state are built here,
     * behind a loading screen, instead of in the first visible frame. Nothing is presented and no pixels are read back.
     *
     * Call it with no frame open (from the update step or a loading step, not from inside a render callback), after
     * {@see warmMaterialPrograms()} and with the scene's commands, e.g. through {@see \PHPolygon\System\Renderer3DSystem::finishDryRun()}
     * or {@see \PHPolygon\Engine::warmFirstFrame()}. The frame runs like {@see renderToImage()}'s: no temporal
     * path (no TAA history, no motion vectors), and the animation clock and the frame timer are put back, so the
     * next real frame is the one it would have been. Returns false when it did nothing: program refresh deferred
     * ({@see deferProgramRefresh()}), no render target, or no command list to draw.
     *
     * $width/$height default to the renderer's current size.
     */
    public function warmScene(RenderCommandList $commandList, ?int $width = null, ?int $height = null): bool
    {
        if ($this->programRefreshDeferred || $commandList->getCommands() === []) {
            return false;
        }
        $width = max(1, $width ?? $this->width);
        $height = max(1, $height ?? $this->height);
        $rt = vio_render_target($this->ctx, ['width' => $width, 'height' => $height]);
        if ($rt === false) {
            return false;
        }
        $time = $this->globalTime;
        $frameTime = $this->frameTimeMs;
        $frameStart = $this->lastFrameStart;
        try {
            $this->drawListInto($rt, $commandList, $width, $height, new Color(0.0, 0.0, 0.0), false);
        } finally {
            $this->globalTime = $time;
            $this->frameTimeMs = $frameTime;
            $this->lastFrameStart = $frameStart;
        }

        return true;
    }

    /**
     * One frame of $commandList into $rt, the way {@see renderToImage()} runs it (see there for the call order).
     * With $present false nothing reaches the swapchain: vio_end would present the (cleared) back buffer of a
     * window otherwise, a black frame over the loading screen.
     */
    private function drawListInto(\VioRenderTarget $rt, RenderCommandList $commandList, int $width, int $height, ?Color $clear, bool $present = true): void
    {
        // Clear colour must be set before vio_begin() opens the render pass.
        if ($clear !== null) {
            vio_clear($this->ctx, $clear->r, $clear->g, $clear->b, $clear->a);
        }

        $this->renderingToImage = true;
        $this->externalSceneTarget = $rt;
        try {
            $this->beginFrame();
            // Explicit no-present where php-vio has it; else the legacy rule: a target still bound at vio_end skips the present.
            $presentFeature = 'VIO_FEATURE_EXPLICIT_PRESENT';
            $presentId = defined($presentFeature) ? constant($presentFeature) : null;
            $explicit = !$present && is_int($presentId) && vio_supports_feature($this->ctx, $presentId);
            $explicit ? vio_begin($this->ctx, ['present' => false]) : vio_begin($this->ctx);
            vio_bind_render_target($this->ctx, $rt);
            // Clear the bound target itself: in-frame vio_clear is eager on every
            // backend (the pre-begin call above only covered the swapchain).
            if ($clear !== null) {
                vio_clear($this->ctx, $clear->r, $clear->g, $clear->b, $clear->a);
            }
            vio_viewport($this->ctx, 0, 0, $width, $height);
            $this->render($commandList);
            $this->endFrame();
            if ($present || $explicit) {
                vio_unbind_render_target($this->ctx);
            }
            vio_end($this->ctx);
        } finally {
            $this->renderingToImage = false;
            $this->externalSceneTarget = null;
        }
    }

    /**
     * Debug overlay (env PHPOLYGON_DEBUG_SHADOWMAP=1): blit each CSM cascade's
     * RAW stored depth into a tile across the top-left of the screen, using a
     * plain sampler2D (no PCF comparison). See {@see VioShadowDebugPass}. This
     * shows what the shadow map actually STORES, as opposed to the in-game disc
     * which is the comparison RESULT — the two answer different questions.
     */
    /**
     * Debug view of the temporal inputs (env PHPOLYGON_VIO_DEBUG_VIEW =
     * motion | reactive | depth | history), drawn fullscreen over the presented
     * frame while a temporal technique runs. See {@see VioMotionDebugPass}.
     */
    private function renderTemporalDebugView(): void
    {
        $view = VioMotionDebugPass::selectedView();
        $quad = $this->screenQuad;
        $mrt = $this->mrtTarget;
        $frame = $this->temporalFrame;
        if ($view === null || $quad === null || $mrt === null || $frame === null || !$this->motionThisFrame) {
            return;
        }
        $source = match ($view) {
            'motion' => vio_render_target_texture($mrt, self::MOTION_ATTACHMENT),
            'reactive' => vio_render_target_texture($mrt, self::REACTIVE_ATTACHMENT),
            'depth' => vio_render_target_texture($mrt, (int) constant('VIO_RT_DEPTH')),
            default => $this->taaPass?->historyTexture() ?? false,
        };
        if (!$source instanceof VioTexture) {
            return;
        }
        $this->motionDebugPass ??= new VioMotionDebugPass($this->ctx);
        $projection = $frame->jitter->unjitteredProjection;
        // Far plane of a GL-convention perspective projection: m22 = (f+n)/(n-f), m32 = 2fn/(n-f).
        $m = $projection->toArray();
        $far = abs($m[10] + 1.0) > 1e-6 ? $m[14] / ($m[10] + 1.0) : 1000.0;
        vio_viewport($this->ctx, 0, 0, $this->backbufferWidth, $this->backbufferHeight);
        $this->motionDebugPass->draw(
            $view,
            $source,
            $quad,
            [(float) $this->mrtWidth, (float) $this->mrtHeight],
            $projection->inverse()->toArray(),
            abs($far),
            $this->sceneTargetIsHdr(),
        );
    }

    private function renderShadowMapDebug(): void
    {
        if (getenv('PHPOLYGON_DEBUG_SHADOWMAP') !== '1') {
            return;
        }
        $quad = $this->screenQuad;
        if ($quad === null || empty($this->cascadeShadowTargets)) {
            return;
        }
        $this->shadowDebugPass ??= new VioShadowDebugPass($this->ctx);

        $w = max(1, $this->backbufferWidth);
        $h = max(1, $this->backbufferHeight);

        // Square tiles in a row along the top edge. Placement is done in the
        // vertex shader via an NDC scale/offset (the fullscreen quad spans 2
        // NDC units = the full backbuffer; scale = tilePx / dimPx).
        $tilePx = (int) max(160, min(280, (int) ($w / 5)));
        $padPx  = 8;
        $scaleX = $tilePx / $w;
        $scaleY = $tilePx / $h;

        $i = 0;
        foreach ($this->cascadeShadowTargets as $target) {
            $tex = vio_render_target_texture($target);
            // Tile centre in pixels (top-left origin), then to NDC.
            $cx = $padPx + $tilePx / 2 + $i * ($tilePx + $padPx);
            $cy = $padPx + $tilePx / 2;
            $offsetX = $cx / $w * 2.0 - 1.0;
            $offsetY = 1.0 - $cy / $h * 2.0;
            $this->shadowDebugPass->draw($tex, $quad, [$scaleX, $scaleY, $offsetX, $offsetY]);
            $i++;
        }
    }

    public function clear(Color $color): void
    {
        vio_clear($this->ctx, $color->r, $color->g, $color->b, $color->a);
    }

    public function setViewport(int $x, int $y, int $width, int $height): void
    {
        $this->width = $width;
        $this->height = $height;
    }

    public function getWidth(): int
    {
        return $this->width;
    }

    public function getHeight(): int
    {
        return $this->height;
    }

    public function render(RenderCommandList $commandList): void
    {
        $this->frameOpened();
        // Programs may be missing or dropped mid-rebuild: drawing would build them
        // here, in one blocking frame (see deferProgramRefresh()).
        if ($this->programRefreshDeferred) {
            return;
        }
        // Safety net: if the engine did not warm shaders behind the splash,
        // compile them now so the first 3D frame still renders (at the cost of
        // a one-time hitch on this frame). No-op once warmed.
        PerfProfiler::begin('render3d.submit.head');
        $this->warmShaders();
        $this->frameInstanceData = new \WeakMap();
        $this->sweepUnregisteredMeshes();
        PerfProfiler::end();
        PerfProfiler::begin('render3d.submit.frame_begin');
        $this->beginSubmitFrame();
        PerfProfiler::end();

        // Instanced shadow proxies (DrawMeshInstanced::$shadowOnly) exist for the
        // shadow passes alone: collectShadowDraws() reads $commandList itself, every
        // other pass below reads the list without them (filtered after the state walk,
        // which sees whether there are any).
        $commands = $commandList->getCommands();
        $shadowOnlyInstanced = false;
        $shadowOnlyMeshes = false;

        if (getenv('VIO_DEBUG') === '1') {
            $cmdTypes = [];
            foreach ($commands as $c) {
                $cls = (new \ReflectionClass($c))->getShortName();
                $cmdTypes[$cls] = ($cmdTypes[$cls] ?? 0) + 1;
            }
            fprintf(STDERR, "[VioRenderer3D] render() called with %d commands: %s\n", count($commands), json_encode($cmdTypes));
        }

        // --- Pass 1: Collect state ---
        $ambientColor = new Color(0.1, 0.1, 0.1);
        $ambientIntensity = M_PI; // fallback matches the pre-2026-06 premultiplied brightness
        $dirLights = [];
        $pointLights = [];
        $spotLights = [];
        $rectLights = [];
        $fogColor = new Color(0.0, 0.0, 0.0);
        $fogNear = 1000.0;
        $fogFar = 2000.0;
        $waveEnabled = false;
        /** @var list<DrawOutline> $outlines */
        $outlines = [];
        /** @var list<Command\DrawLightCone> $lightCones */
        $lightCones = [];
        $waveAmplitude = 0.3;
        $waveFrequency = 0.5;
        $wavePhase = 0.0;

        // Fieldtracing: default to the persisted GraphicsSettings tier (the
        // renderer is the authority since applySettings() always feeds it). A
        // SetFieldtracing command in the list overrides it for this frame.
        $ftMode = $this->gateFieldtracing($this->settings->fieldtracing);
        $ftIntensity = 1.0;
        $ftAoRadius = 1.5;

        PerfProfiler::begin('render3d.submit.state');
        $this->cameraCutThisFrame = false;
        $this->pendingMirror = null;
        $this->physicalLightFalloff = false;
        $this->grimeAmount = 0.0;
        foreach ($commands as $cmd) {
            // Draws are most of a frame's commands and none of the state below: a test or two instead of the whole
            // ladder. The shadow-only flags tell the later passes whether their filter has anything to drop.
            if ($cmd instanceof DrawMesh) {
                $shadowOnlyMeshes = $shadowOnlyMeshes || $cmd->shadowOnly;
                continue;
            }
            if ($cmd instanceof DrawMeshInstanced) {
                $shadowOnlyInstanced = $shadowOnlyInstanced || $cmd->shadowOnly;
                continue;
            }
            if ($cmd instanceof Command\SetGrime) {
                $this->grimeAmount = max(0.0, min(1.0, $cmd->amount));
            } elseif ($cmd instanceof Command\SetLightFalloff) {
                $this->physicalLightFalloff = $cmd->physical;
            } elseif ($cmd instanceof Command\SetSkyAmbient) {
                $this->skyAmbient = $cmd;
            } elseif ($cmd instanceof Command\SetPlanarMirror) {
                $this->pendingMirror = $cmd;
            } elseif ($cmd instanceof SetCamera) {
                $this->currentViewMatrix = $cmd->viewMatrix;
                $this->cameraProjectionMatrix = $cmd->projectionMatrix;
                $this->cameraCutThisFrame = $this->cameraCutThisFrame || $cmd->cut;
                $this->upscalerCutSeen = $this->upscalerCutSeen || $cmd->cut;
                $this->cameraPosition = $this->extractCameraPosition($cmd->viewMatrix);
            } elseif ($cmd instanceof SetAmbientLight) {
                $ambientColor = $cmd->color;
                $ambientIntensity = $cmd->intensity;
            } elseif ($cmd instanceof SetDirectionalLight) {
                $dirLights[] = $cmd;
            } elseif ($cmd instanceof AddPointLight) {
                $pointLights[] = $cmd;
            } elseif ($cmd instanceof AddSpotLight) {
                $spotLights[] = $cmd;
            } elseif ($cmd instanceof AddRectLight) {
                $rectLights[] = $cmd;
            } elseif ($cmd instanceof DrawOutline) {
                $outlines[] = $cmd;
            } elseif ($cmd instanceof Command\DrawLightCone) {
                $lightCones[] = $cmd;
            } elseif ($cmd instanceof SetFog) {
                if ($this->settings->fog) {
                    $fogColor = $cmd->color;
                    $fogFar = min($cmd->far, $this->settings->viewDistance);
                    $fogNear = min($cmd->near, max(0.0, $fogFar - 1.0));
                } else {
                    // Push fog out of range to neutralise it without altering the shader path.
                    $fogNear = 99998.0;
                    $fogFar = 99999.0;
                }
            } elseif ($cmd instanceof SetSkybox) {
                $this->pendingSkyboxId = $cmd->cubemapId;
            } elseif ($cmd instanceof SetSky) {
                $this->pendingSky = $cmd;
            } elseif ($cmd instanceof Command\SetSkyColors) {
                $this->skyColors = $cmd;
            } elseif ($cmd instanceof SetShader) {
                $this->shaderOverride = $cmd->shaderId;
            } elseif ($cmd instanceof Command\SetShaderParameter) {
                $this->snippetParameters[$cmd->name] = $cmd->value;
            } elseif ($cmd instanceof Command\SetFocusRegion) {
                $this->focusRegion = $cmd->active ? $cmd : null;
            } elseif ($cmd instanceof Command\SetComfortVignette) {
                $this->comfortMinimum = max(0.0, min(1.0, $cmd->minimum));
            } elseif ($cmd instanceof Command\SetImageLook) {
                $this->imageLook = $cmd->look === null || $cmd->look->isDefault() ? null : $cmd->look;
            } elseif ($cmd instanceof Command\SetShaderTexture) {
                $this->snippetTextures[$cmd->name] = $cmd->textureId;
            } elseif ($cmd instanceof Command\SetSnowCover) {
                $this->snowCover = $cmd->cover;
            } elseif ($cmd instanceof Command\SetGroundWetness) {
                $this->rainWetness = $cmd->rainWetness;
                $this->rainWalls = $cmd->wallWetness;
                $this->raining = $cmd->raining;
                $this->rainDryBelow = $cmd->dryBelowY ?? -1.0e6;
            } elseif ($cmd instanceof Command\SetSandstorm) {
                $this->sandstorm = [$cmd->color->r, $cmd->color->g, $cmd->color->b, max(0.0, min(1.0, $cmd->intensity))];
                $wl = sqrt($cmd->windDirection->x ** 2 + $cmd->windDirection->z ** 2);
                $this->sandstormWind = $wl > 1e-6 ? [$cmd->windDirection->x / $wl, $cmd->windDirection->z / $wl] : [1.0, 0.0];
            } elseif ($cmd instanceof Command\SetSeasonGrade) {
                $this->seasonGrade = [$cmd->tint->r, $cmd->tint->g, $cmd->tint->b, $cmd->desaturation];
            } elseif ($cmd instanceof SetWaveAnimation) {
                $waveEnabled = $cmd->enabled;
                $waveAmplitude = $cmd->amplitude;
                $waveFrequency = $cmd->frequency;
                $wavePhase = $cmd->phase;
            } elseif ($cmd instanceof SetWind) {
                $this->windDirection = [
                    $cmd->direction->x, $cmd->direction->y, $cmd->direction->z,
                ];
                $this->windIntensity = $cmd->intensity;
                $this->foliageMotion = max(0.0, $cmd->foliageMotion);
                $this->foliageFade = [$cmd->foliageFadeStart, max($cmd->foliageFadeStart + 0.01, $cmd->foliageFadeEnd)];
            } elseif ($cmd instanceof Command\SetGrass) {
                $this->grassRange = $cmd->rangeUniform();
                $this->grassPush = $cmd->benderSlots();
            $this->recordGrassTrail();
            } elseif ($cmd instanceof Command\SetFieldtracing) {
                // Per-frame override of the settings-derived tier, capability-gated.
                $ftMode = $this->gateFieldtracing($cmd->mode);
                $ftIntensity = $cmd->intensity;
                $ftAoRadius = $cmd->aoRadius;
            } elseif ($cmd instanceof Command\SetFieldtracingVolume) {
                $this->ingestSdfVolume($cmd);
            } elseif ($cmd instanceof Command\SetBakedLight) {
                $this->ingestBakedLight($cmd);
            } elseif ($cmd instanceof Command\SetFieldtracingProbes) {
                $this->ingestProbeField($cmd);
            }
        }
        if ($shadowOnlyInstanced) {
            $commands = self::withoutInstancedShadowOnly($commands);
        }
        PerfProfiler::end();

        // The camera's own projection; a temporal frame swaps in its jittered copy
        // below. Kept apart so a frame without SetCamera never jitters twice.
        $this->currentProjectionMatrix = $this->cameraProjectionMatrix;

        if ($this->currentViewMatrix === null || $this->currentProjectionMatrix === null) {
            if (getenv('VIO_DEBUG') === '1') {
                fprintf(STDERR, "[VioRenderer3D] EARLY RETURN — no camera! viewMatrix=%s projMatrix=%s\n",
                    $this->currentViewMatrix === null ? 'null' : 'set',
                    $this->currentProjectionMatrix === null ? 'null' : 'set');
            }
            return;
        }

        $frameState = [
            'ambientColor' => $ambientColor,
            'ambientIntensity' => $ambientIntensity,
            'dirLights' => $dirLights,
            'pointLights' => $pointLights,
            'spotLights' => $spotLights,
            'rectLights' => $rectLights,
            'fogColor' => $fogColor,
            'fogNear' => $fogNear,
            'fogFar' => $fogFar,
            'waveEnabled' => $waveEnabled,
            'waveAmplitude' => $waveAmplitude,
            'waveFrequency' => $waveFrequency,
            'wavePhase' => $wavePhase,
            'ftMode' => $ftMode,
            'ftIntensity' => $ftIntensity,
            'ftAoRadius' => $ftAoRadius,
        ];
        PerfProfiler::begin('render3d.submit.frame_setup');
        $this->frameFtMode = $ftMode;
        $this->sceneDepthCopied = false;
        $this->sceneColorCopied = false;
        $this->instanceParamsThisFrame = ProcModeShaderRegistry::instanceParamsEnabled();
        $this->variantUniformsUploaded = [];
        if ($this->profiling) {
            // A count, not a time: one point light shows as 1 ms in the section totals.
            PerfProfiler::record('render3d.count.point_lights', count($pointLights) * 1_000_000);
        }
        // New materials may need a left-out path: rebuild before anything is drawn.
        $this->refreshAutoOmissions(true);
        // A changed point light budget changes which way the mesh programs are built.
        $this->syncGridSkip();
        $this->profilesThisFrame = ShaderProfiles::names() !== [] && $this->activeShaderId() === 'default';
        // While a surface cut runs the base program is the one that may discard.
        $this->frameBaseVariant = $this->chooseFrameBaseVariant(count($pointLights));
        $this->sceneVariant = $this->frameBaseVariant;
        if ($this->frameBaseVariant !== ProcModeShaderRegistry::BASE_VARIANT) {
            $this->variantUniformsUploaded[$this->frameBaseVariant] = true;
        }
        $this->variantsThisFrame = ProcModeShaderRegistry::hasVariants() && $this->activeShaderId() === 'default';

        $this->gpuMark('frame_start');

        // Instanced batches are tested per pass from here on. A custom shader
        // override may move vertices in ways the engine cannot see: then only
        // batches with an explicit bound are culled.
        $this->batchCuller->beginFrame(in_array($this->shaderOverride ?? 'default', ['default', 'unlit', 'normals', 'depth'], true));
        $this->localCasterSpheres = self::localShadowLightSpheres($spotLights, $pointLights);

        $this->prepareSkinFrame($commands);
        PerfProfiler::end();

        // --- Shadow pass ---
        PerfProfiler::begin('render3d.submit.shadow');
        $hasShadowMap = $this->renderShadowPass($commandList, $dirLights);
        $this->renderSpotShadowPass($commandList, $spotLights);
        $this->renderMinimapIfDue($commandList);
        if ($this->settings->skyCloudCache && $this->pendingSky !== null) {
            $this->updateSkyCloudCache($this->pendingSky);
        }
        $this->renderPointShadowPass($commandList, $pointLights);
        PerfProfiler::end();
        if ($hasShadowMap) {
            $this->gpuMark('shadow');
        }
        if ($this->flashDbgEnabled() && $hasShadowMap !== $this->flashDbgHadShadow) {
            fprintf(STDERR, "[flashdbg] %s  shadow pass flipped: %s -> %s\n",
                date('H:i:s'),
                $this->flashDbgHadShadow ? 'ON' : 'OFF',
                $hasShadowMap ? 'ON' : 'OFF');
            $this->flashDbgHadShadow = $hasShadowMap;
        }

        // --- Environment cubemap (sky probe) — six face passes into a cube RT
        // + mip chain, only when the SetSky parameters changed. Runs before the
        // scene target is bound (binds/unbinds its own target like the passes
        // above). Skipped when a baked reflection probe is registered.
        if ($this->pendingSky !== null && !CubemapRegistry::has(self::ENV_CUBEMAP_ID)
            && !CubemapRegistry::isProcedural(self::ENV_CUBEMAP_ID)) {
            PerfProfiler::begin('render3d.submit.envcube');
            $this->updateEnvironmentCubemap($this->pendingSky);
            PerfProfiler::end();
        }

        // --- Cloud shadow map: the sun's transmittance through the clouds from above.
        PerfProfiler::begin('render3d.submit.cloud_shadow');
        $this->renderCloudShadowMap($dirLights);
        PerfProfiler::end();

        // --- Planar reflection: the opaque scene mirrored at the plane, into its
        // own target, before the scene target is bound (like the passes above).
        PerfProfiler::begin('render3d.submit.planar');
        $this->renderPlanarReflectionPass($commands, $frameState, $hasShadowMap, $dirLights);
        PerfProfiler::end();
        // --- Planar mirror (any plane): the scene mirrored at the chosen mirror rectangle.
        if ($this->pendingMirror !== null || $this->mirrorBound) {
            PerfProfiler::begin('render3d.submit.mirror');
            $this->renderPlanarMirrorPass($commands, $frameState, $hasShadowMap, $dirLights);
            PerfProfiler::end();
        }

        // HDR/Bloom disabled — D3D11 fullscreen quad draw produces no pixels (needs investigation)
        $hdrTarget = $this->enableHdr ? $this->hdrTarget : null;

        // Scene viewport = the target the composite / forward draws end up in.
        if ($hdrTarget === null && $this->offscreenActive && $this->offscreenTarget !== null) {
            $sceneViewportW = $this->offscreenTarget->width();
            $sceneViewportH = $this->offscreenTarget->height();
        } else {
            $sceneViewportW = $this->width;
            $sceneViewportH = $this->height;
        }

        // --- MRT decision (once per frame; every scene pipeline keys on it) ---
        // The MRT target matches the scene viewport exactly so compositeMrt() is a
        // 1:1 fullscreen pass and the G-buffer attachment has the same resolution
        // the forward G-buffer pass had.
        // A temporal technique needs the MRT path (motion + reactive attachments
        // next to the lighting split) whether or not the G-buffer is used.
        PerfProfiler::begin('render3d.submit.mrt_setup');
        $temporal = $hdrTarget === null && $this->temporalWantedThisFrame();
        $mrtTarget = null;
        if ($hdrTarget === null && $this->mrtEnabledThisFrame($temporal)) {
            $this->ensureMrtTarget($sceneViewportW, $sceneViewportH, $temporal);
            $mrtTarget = $this->mrtTarget; // null when the backend refused it: forward path
        }
        $this->mrtThisFrame = $mrtTarget !== null;
        $this->motionThisFrame = $this->mrtThisFrame && $temporal;
        $wasTemporal = $this->temporalFrame !== null;
        $this->temporalFrame = null;
        if ($this->motionThisFrame) {
            $this->beginTemporalFrame($sceneViewportW, $sceneViewportH);
        } elseif ($wasTemporal) {
            // Paused (shader override, MSAA, settings): the history is stale
            // by the time the technique resumes.
            $this->temporalCamera->reset('paused');
        }

        // --- Froxel fog volume (shader plan 4.2): after the MRT decision (it needs to
        // know the scene target), before that target is bound.
        PerfProfiler::end();
        PerfProfiler::begin('render3d.submit.froxel');
        $this->froxelThisFrame = $this->renderFroxelVolume($dirLights, $pointLights, $fogFar);
        PerfProfiler::end();

        // --- Instanced batches out of view leave the camera's passes (G-buffer,
        // prepass, opaque, meshlets, transparent). Tested against the projection
        // those passes draw with (jitter included), once per batch per frame. The
        // passes above keep the full list: shadow maps test their own volumes,
        // the mirrored view, the minimap and the ray-traced scene see elsewhere.
        PerfProfiler::begin('render3d.submit.batch_cull');
        $cullView = $this->currentViewMatrix;
        $cullProjection = $this->currentProjectionMatrix;
        $viewCommands = $cullView !== null && $cullProjection !== null
            ? $this->batchCuller->visible($commands, Frustum::planes($cullProjection, $cullView))
            : $commands;
        // DrawMesh::$shadowOnly (VisibilityService's shadow casters outside
        // the camera's view, see Renderer3DSystem) must never reach the
        // camera's own passes - only renderShadowPass()'s collectShadowDraws(),
        // which reads $commands (the full, unfiltered list) directly, not
        // $viewCommands. The passes that intentionally keep the full list
        // anyway (minimap, planar reflection, ray-traced scene) are
        // unaffected: they read $commands too.
        if ($shadowOnlyMeshes) {
            $viewCommands = self::withoutShadowOnlyDraws($viewCommands);
        }
        PerfProfiler::end();
        if (getenv('PHPOLYGON_DRAW_DEBUG') === '1' && $this->batchCullDebugFrame++ % 60 === 0) {
            $stats = $this->batchCuller->stats();
            fprintf(STDERR, "[DRAWS] instanced batches=%d drawn=%d culled=%d shadow-culled=%d bounds-derived=%d\n",
                $stats['batches'], $stats['batches'] - $stats['culledView'], $stats['culledView'], $stats['culledShadow'], $stats['derived']);
        }

        if ($mrtTarget !== null) {
            // The AO passes run AFTER the geometry (renderAoFromMrt); until then
            // the mesh pass must not believe an AO map is bound.
            $this->ssaoActiveThisFrame = false;
            $this->sdfAoActiveThisFrame = false;
            // Clear to 0: attachment 3's a = 0 marks "sky / no geometry" for the
            // AO passes, and the composite's alpha-blend leaves untouched pixels
            // at the scene target's own clear colour.
            vio_bind_render_target($this->ctx, $mrtTarget);
            vio_clear($this->ctx, 0, 0, 0, 0);
        } else {
            // --- SSAO G-buffer + occlusion + blur pass (forward path) ---
            // Runs only when the AO tier wants real SSAO and the backend supports
            // it (see ssaoEnabledThisFrame()). Binds/unbinds its OWN targets,
            // exactly like the shadow pass above, so it must run BEFORE the scene
            // target is bound below. Leaves ssaoActiveThisFrame set for the
            // opaque pass.
            PerfProfiler::begin('render3d.submit.ssao');
            $this->renderSsaoPass($viewCommands, $frameState);
            PerfProfiler::end();
            PerfProfiler::begin('render3d.submit.sdfao');
            $this->renderSdfAoPass($frameState);
            PerfProfiler::end();

            $this->bindSceneTarget($hdrTarget);
        }

        vio_viewport($this->ctx, 0, 0, $sceneViewportW, $sceneViewportH);

        static $vpDbg = false;
        if (!$vpDbg && getenv('VIO_DEBUG') === '1') {
            fprintf(STDERR, "[VioRenderer3D] viewport: %dx%d (offscreen=%s)\n",
                $sceneViewportW, $sceneViewportH, $this->offscreenActive ? 'yes' : 'no');
            $vpDbg = true;
        }

        // --- Atmospheric sky (fullscreen, depth test off, rendered first).
        // The fragment shader reconstructs a world-space view ray per pixel
        // from u_sky_inv_vp and evaluates the gradient + sun/moon analytically
        // — no skybox geometry. Opaque geometry overwrites wherever it draws.
        // Sky / skybox state is STICKY: the most recent SetSky / SetSkybox
        // persists across frames and is re-drawn every frame, even when no
        // command is issued this frame. This is required because the colour
        // buffer is cleared to depth-only and is filled by the sky — and a
        // game may emit SetSky from onUpdate(), which (under the fixed-timestep
        // loop) does NOT run on every rendered frame. Without persistence the
        // sky vanishes on sky-less frames, leaving an unfilled D3D12 flip
        // backbuffer → background flicker. Mirrors how camera / fog state is
        // retained between commands.
        PerfProfiler::begin('render3d.submit.sky');
        if ($this->pendingSky !== null) {
            $this->renderAtmosphericSky($this->pendingSky);
            $this->gpuMark('sky');
        } elseif ($this->pendingSkyboxId !== null) {
            // Legacy cubemap skybox — only when no SetSky has ever been issued.
            $this->renderSkybox($this->pendingSkyboxId);
            $this->gpuMark('sky');
        }
        PerfProfiler::end();

        // --- Pass 2: Opaque geometry ---
        PerfProfiler::begin('render3d.submit.opaque');
        $this->nativeNs = 0;
        // Parts of the pass, timed with the profiler on so that what the named sections miss shows as `unaccounted`.
        $tPass = $this->profiling ? (int) hrtime(true) : 0;
        $this->opaquePartNs = array_fill_keys(array_keys($this->opaquePartNs), 0);
        $this->meshletNs = [0, 0, 0, 0, 0, 0];
        $this->meshletCounts = array_fill_keys(array_keys($this->meshletCounts), 0);
        $this->meshletEligibleMemo = [];
        // Collect opaque-eligible draws (resolving each material ONCE) and sort by
        // (materialId, meshId) so identical draws cluster — that makes the per-draw
        // material-uniform / mesh-AABB dedup in drawMeshCommand effective (a sorted
        // run re-uploads the ~28 material uniforms once per material instead of per
        // draw). Opaque is depth-buffer order-independent (VIO_BLEND_NONE) up to
        // equal depth, see OpaqueDrawOrder. Sorted before the first pipeline bind:
        // a reactive opaque material opens the reactive attachment for the pass.
        PerfProfiler::begin('render3d.submit.opaque_sort');
        if ($this->perfOrderCache) {
            $opaque = $this->opaqueOrderCache->sort($viewCommands, $this->motionThisFrame, $this->reactiveOpaqueThisFrame);
        } else {
            $opaque = OpaqueDrawOrder::sort($viewCommands, $this->motionThisFrame, $this->reactiveOpaqueThisFrame);
        }
        PerfProfiler::end();
        $tSortEnd = $this->profiling ? (int) hrtime(true) : 0;
        PerfProfiler::begin('render3d.submit.opaque_setup');
        $this->prepassThisFrame = $this->settings->depthPrepass && !$this->variantsThisFrame;
        $this->collectRayTracedScene($commands);
        $this->bindPipeline('opaque');
        if ($this->rtSceneReady && $this->rtScene !== null) {
            vio_bind_acceleration_structure($this->ctx, $this->rtScene, 0);
            if ($this->rtAlbedoBuffer !== null) {
                vio_bind_fragment_storage_buffer($this->ctx, $this->rtAlbedoBuffer, 0);
            }
        }
        $this->uploadFrameUniforms($frameState);
        $this->uploadShadowUniforms($hasShadowMap, $dirLights);
        $this->uploadSsaoUniforms();
        $this->uploadSdfAoUniforms();
        $this->uploadSnippetInputs();
        $this->frameUniformsShaderId = $this->activeShaderId();
        $this->sceneUniformInputs = [$frameState, $hasShadowMap, $dirLights];

        $this->uploadMotionUniforms();
        $meshletsOn = $this->meshletsActive();
        $this->hizReady = false;
        $tSetupEnd = $this->profiling ? (int) hrtime(true) : 0;
        $this->opaquePartNs['setup'] = $tSetupEnd - $tSortEnd;
        PerfProfiler::end();

        PerfProfiler::begin('render3d.submit.opaque_prepass');
        if ($this->prepassThisFrame) {
            // Depth prepass (shader plan 9.1): the same vertex path in a depth-only
            // twin of the program, colour masked, so the
            // expensive shading below runs only for the visible surface (LEQUAL).
            // Materials that may discard stay out (they would punch holes).
            $this->bindPipeline('prepass');
            // The twin is a shader object of its own: its constants start empty.
            $this->uploadFrameUniforms($frameState);
            $this->uploadShadowUniforms($hasShadowMap, $dirLights);
            $this->uploadSnippetInputs();
            $this->uploadMotionUniforms();
            $meshletDraws = [];
            $fadeDraws = [];
            foreach ($opaque as [$materialId, , $cmd, $material]) {
                if (!self::prepassEligible($material)) {
                    if ($this->fadePrepass && self::prepassFadeEligible($material)) {
                        $fadeDraws[] = [$cmd, $material];
                    }
                    continue;
                }
                if ($meshletsOn && $cmd instanceof DrawMeshInstanced) {
                    $t = $this->profiling ? (int) hrtime(true) : 0;
                    $eligible = $this->meshletEligible($cmd, $material, $materialId);
                    if ($this->profiling) {
                        $this->meshletNs[self::MS_ELIGIBLE] += (int) hrtime(true) - $t;
                    }
                    if ($eligible) {
                        $meshletDraws[] = [$cmd, $material];
                        continue;
                    }
                }
                if ($cmd instanceof DrawMesh) {
                    $this->drawMeshCommand($cmd->meshId, $material, $cmd->modelMatrix, $cmd->materialId, true, $cmd->prevModelMatrix, $cmd->params);
                } else {
                    $this->drawMeshInstancedCommand($cmd, $material);
                }
            }
            $tMeshlet = $this->profiling ? (int) hrtime(true) : 0;
            $this->drawMeshletRun($meshletDraws, 'prepass');
            if ($this->profiling) {
                $this->opaquePartNs['meshlet_prepass'] = (int) hrtime(true) - $tMeshlet;
            }
            $this->drawSkinnedPrepass();
            if ($fadeDraws !== []) {
                $this->drawFadePrepass($fadeDraws);
            }
            $this->gpuMark('prepass');
            $this->hizReady = $meshletsOn && $this->hizUnitBuilt >= 0 && $this->buildHiZ($hdrTarget, $sceneViewportW, $sceneViewportH);
            $this->bindPipeline('opaque');
        }
        $tPrepassEnd = $this->profiling ? (int) hrtime(true) : 0;
        $this->opaquePartNs['prepass'] = $tPrepassEnd - $tSetupEnd;
        PerfProfiler::end();

        PerfProfiler::begin('render3d.submit.opaque_loop');
        $meshletDraws = [];
        // Runs (PHPOLYGON_PERF_RUN_HOIST): after the first draw of a run of one material and mesh went through
        // the full path, the draws that follow take the short bodies - but only while the sticky state the
        // full path left is still what it left (every pipeline bind and reset nulls it, which ends the run).
        $runKind = 0; // 1 = single meshes, 2 = instanced batches
        $runMaterialId = '';
        $runMeshId = '';
        $runMoved = 0;
        $runMesh = null;
        $this->beginOpaqueSteps();
        $this->variantMemo = [];
        $this->variantMemoOn = $this->perfVariantMemo;
        foreach ($opaque as $drawIndex => [$materialId, $meshId, $cmd, $material, $moved]) {
            if ($meshletsOn && $cmd instanceof DrawMeshInstanced) {
                $t = $this->stepsOn ? (int) hrtime(true) : 0;
                $eligible = $this->meshletEligible($cmd, $material, $materialId);
                if ($this->stepsOn) {
                    $this->meshletNs[self::MS_ELIGIBLE] += (int) hrtime(true) - $t;
                }
                if ($eligible) {
                    // Mesh-shader path (shader plan 10.1): drawn together after the
                    // vertex-path draws, with one pipeline switch.
                    $meshletDraws[] = [$cmd, $material];
                    if ($this->stepsOn) {
                        $this->drawCounts['meshlet']++;
                    }
                    continue;
                }
            }
            if ($runKind !== 0 && $runMesh !== null && $materialId === $runMaterialId && $meshId === $runMeshId) {
                if ($runKind === 1 && $cmd instanceof DrawMesh && $moved === $runMoved && $this->singleRunHolds($cmd, $material, $materialId)) {
                    $this->drawMeshLean($runMesh, $cmd);
                    continue;
                }
                if ($runKind === 2 && $cmd instanceof DrawMeshInstanced && $this->instancedRunHolds($cmd, $material, $materialId)) {
                    $this->drawInstancedLean($runMesh, $cmd, $material);
                    continue;
                }
                // The draw continues the run by key but a guard of the short body failed.
                if ($this->stepsOn) {
                    $this->drawCounts['run_guard_fail']++;
                }
            }
            $runKind = 0;
            $t = $this->stepsOn ? (int) hrtime(true) : 0;
            if ($this->wantsVariantSwitch($material)) {
                $this->selectVariant($material, $materialId);
            }
            if ($this->stepsOn) {
                $this->stepNs[self::STEP_VARIANT] += (int) hrtime(true) - $t;
            }
            if ($cmd instanceof DrawMesh) {
                $this->drawMeshCommand($cmd->meshId, $material, $cmd->modelMatrix, $cmd->materialId, $cmd->excludeFromGbuffer, $cmd->prevModelMatrix, $cmd->params);
                // A run starts only where the next sorted draw has the same material and mesh: a single draw would pay
                // the mesh lookup and the guards for nothing.
                if ($this->perfRunHoist && self::continuesRun($opaque[$drawIndex + 1] ?? null, $materialId, $meshId) && OpaqueRuns::singleMaySkip($material, $this->perfTextureSkip, $this->instanceParamsThisFrame) && !$this->tessMode) {
                    $runMesh = $this->uploadMesh($meshId);
                    if ($runMesh !== null) {
                        $runKind = 1;
                        [$runMaterialId, $runMeshId, $runMoved] = [$materialId, $meshId, $moved];
                        if ($this->stepsOn) {
                            $this->drawCounts['runs']++;
                        }
                    }
                }
            } else {
                $this->drawMeshInstancedCommand($cmd, $material);
                if ($this->perfRunHoist && self::continuesRun($opaque[$drawIndex + 1] ?? null, $materialId, $meshId) && OpaqueRuns::instancedMaySkip($material) && $cmd->storageBuffer === null && $cmd->albedoTextures === []) {
                    $runMesh = $this->uploadMesh($meshId);
                    if ($runMesh !== null) {
                        $runKind = 2;
                        [$runMaterialId, $runMeshId] = [$materialId, $meshId];
                        if ($this->stepsOn) {
                            $this->drawCounts['runs']++;
                        }
                    }
                }
            }
        }
        $this->variantMemoOn = false;
        $this->variantMemo = [];
        $tLoopEnd = $this->profiling ? (int) hrtime(true) : 0;
        $this->opaquePartNs['main_loop'] = $tLoopEnd - $tPrepassEnd;
        $this->endOpaqueSteps();
        PerfProfiler::end();
        PerfProfiler::begin('render3d.submit.opaque_extras');
        $this->drawMeshletRun($meshletDraws, 'opaque');
        $tMeshletEnd = $this->profiling ? (int) hrtime(true) : 0;
        $this->opaquePartNs['meshlet_opaque'] = $tMeshletEnd - $tLoopEnd;
        $this->drawSkinnedOpaque();
        $this->meshletEligibleMemo = [];
        PerfProfiler::end();
        if ($this->profiling) {
            $tEnd = (int) hrtime(true);
            $this->opaquePartNs['skinned'] = $tEnd - $tMeshletEnd;
            $this->recordOpaqueParts($tEnd - $tPass, $tSortEnd - $tPass);
            PerfProfiler::record('render3d.submit.opaque.native_draw', $this->nativeNs);
        }
        PerfProfiler::end();
        $this->gpuMark('opaque');
        if ($this->froxelThisFrame) {
            PerfProfiler::begin('render3d.submit.froxel_apply');
            $this->applyFroxelFog($hdrTarget, $sceneViewportW, $sceneViewportH);
            PerfProfiler::end();
        }

        // --- Pass 3: Transparent geometry ---
        PerfProfiler::begin('render3d.submit.transparent');
        $this->nativeNs = 0;
        $this->sceneVariant = ProcModeShaderRegistry::BASE_VARIANT;
        PerfProfiler::begin('render3d.submit.scene_copy');
        if (ProcModeShaderRegistry::sceneDepthRequired()) {
            $this->captureSceneDepth($hdrTarget, $sceneViewportW, $sceneViewportH);
            $this->variantUniformsUploaded = [];
        }
        if (self::sceneColorAvailable() && self::refractionIn($viewCommands)) {
            $this->captureSceneColor($hdrTarget, $sceneViewportW, $sceneViewportH);
            $this->variantUniformsUploaded = [];
        }
        PerfProfiler::end();
        // Visible spot-light beams: additive, over the opaque scene, under the glass.
        $this->renderLightCones($lightCones, $hdrTarget, $sceneViewportW, $sceneViewportH);
        $this->bindPipeline('transparent');
        if (ProcModeShaderRegistry::sceneDepthRequired()) {
            $this->uploadSceneDepthInputs();
        }
        if (self::sceneColorAvailable()) {
            $this->uploadSceneColorInputs();
        }
        // The opaque pass already uploaded the frame uniforms (+ probe/ssao/sdfao
        // texture binds) into this same shader object's sticky cbuffer; re-upload
        // only if the shader actually changed (it doesn't within a normal frame).
        $transparentShaderId = $this->activeShaderId();
        if ($transparentShaderId !== $this->frameUniformsShaderId) {
            $this->uploadFrameUniforms($frameState);
            $this->uploadShadowUniforms($hasShadowMap, $dirLights);
            $this->uploadSsaoUniforms();
            $this->uploadSdfAoUniforms();
            $this->uploadSnippetInputs();
            $this->uploadMotionUniforms();
            $this->frameUniformsShaderId = $transparentShaderId;
        }

        // MRT path: a reflective water surface (proc_mode 2 / 11) must also write
        // the G-buffer attachment when SSR runs — what the forward path's
        // appendReflectiveTransparentToGbuffer() did in a separate draw — so it
        // switches to the 'transparent_water' variant (same blend, attachment 3
        // unmasked). Every other transparent leaves the G-buffer untouched.
        $waterToGbuffer = $this->mrtThisFrame && $this->ssrEnabledThisFrame();
        $transparentPass = 'transparent';
        PerfProfiler::begin('render3d.submit.transparent_draws');
        foreach ($viewCommands as $cmd) {
            if (!($cmd instanceof DrawMesh) && !($cmd instanceof DrawMeshInstanced)) {
                continue;
            }
            $material = MaterialRegistry::get($cmd->materialId);
            if ($material === null || $material->alpha >= 1.0) {
                continue;
            }
            // The cull of this draw's first pipeline, known before a variant switch so the
            // switch can bind it right away (PHPOLYGON_PERF_PROGRAM_CACHE).
            $oneSided = $this->isOneSidedFlat($cmd->meshId);
            $firstCull = $oneSided ? VIO_CULL_NONE : VIO_CULL_FRONT;
            $boundFirstCull = false;
            if ($this->wantsVariantSwitch($material)) {
                $boundFirstCull = $this->selectVariant($material, $cmd->materialId, $this->perfProgramCache ? $firstCull : null);
            }
            if ($waterToGbuffer) {
                $pass = $this->isReflectiveTransparent($cmd->materialId) ? 'transparent_water' : 'transparent';
                if ($pass !== $transparentPass) {
                    $bound = $this->bindPipeline($pass, cull: $this->perfProgramCache ? $firstCull : VIO_CULL_NONE);
                    $boundFirstCull = $this->perfProgramCache && $bound;
                    $transparentPass = $pass;
                }
            }
            // Far faces first, near faces last. The transparent pass writes no
            // depth, so inside ONE mesh the triangle order decided which face
            // ended up on top: a closed mesh (box, sphere, a thin textured
            // panel) whose back faces come later in its index buffer painted
            // them over its front faces - the far face of a text panel showed
            // its texture mirrored over the near one. Two culled draws give
            // every closed mesh the back-to-front order the sorter gives whole
            // draws. A flat one-sided mesh (pane, quad, particle) has nothing
            // to order and keeps one unculled draw.
            if ($oneSided) {
                if ($this->currentSceneCull !== VIO_CULL_NONE) {
                    $this->bindPipeline($transparentPass, cull: VIO_CULL_NONE, keepDrawState: true);
                }
                $this->drawTransparentCommand($cmd, $material);
            } else {
                if (!$boundFirstCull) {
                    $this->bindPipeline($transparentPass, cull: VIO_CULL_FRONT, keepDrawState: true);
                }
                $this->drawTransparentCommand($cmd, $material);
                $this->bindPipeline($transparentPass, cull: VIO_CULL_BACK, keepDrawState: true);
                $this->drawTransparentCommand($cmd, $material);
            }
        }
        if ($this->currentSceneCull !== VIO_CULL_NONE) {
            $this->bindPipeline($transparentPass);
        }
        $this->drawSkinnedTransparent();
        PerfProfiler::end();
        if ($this->profiling) {
            PerfProfiler::record('render3d.submit.transparent.native_draw', $this->nativeNs);
        }
        PerfProfiler::end();
        $this->gpuMark('transparent');

        // --- MRT resolve: AO from the G-buffer attachment, then composite ------
        // The geometry is drawn; attachment 3 now holds exactly what the forward
        // G-buffer pass produced. Run SSAO + SDF-AO on it, then bind the real
        // scene target and fold sun / local / ambient + AO into it.
        if ($this->mrtThisFrame) {
            vio_unbind_render_target($this->ctx);
            PerfProfiler::begin('render3d.submit.ssao');
            $this->renderAoFromMrt($frameState);
            $this->renderSsgiPass();
            $this->renderContactShadowPass();
            PerfProfiler::end();
            $this->bindSceneTarget($hdrTarget);
            vio_viewport($this->ctx, 0, 0, $sceneViewportW, $sceneViewportH);
            if ($this->motionThisFrame) {
                // The composite blends over the scene target and keeps it where
                // nothing was drawn; the offscreen target is not cleared per
                // frame, so without a sky last frame's pixels would stay - and
                // the temporal resolve would take them for this frame's.
                vio_clear($this->ctx, 0.0, 0.0, 0.0, 1.0);
            }
            PerfProfiler::begin('render3d.submit.composite');
            $this->compositeMrt();
            PerfProfiler::end();
            $this->gpuMark('composite');
        }

        // --- Screen-space reflections (VIO/D3D12, HDR path) ---
        // Ray-march the G-buffer against the just-rendered HDR scene colour and
        // composite the reflection back into the offscreen scene target BEFORE
        // the present/bloom resolve, so reflected highlights bloom and tonemap
        // with the rest of the scene. No-op unless ssrEnabledThisFrame().
        PerfProfiler::begin('render3d.submit.post_scene');
        $this->renderSsrPass($this->mrtThisFrame ? $this->mrtGbufferTexture() : null);

        // --- Outlines (DrawOutline): stencil mask + ring over the finished
        // scene, before post-processing so they tonemap and bloom with it. ---
        $this->renderOutlinePass($outlines, $sceneViewportW, $sceneViewportH);
        PerfProfiler::end();

        // --- Post-processing: HDR → Bloom → Tonemap → Backbuffer ---
        $quad = $this->screenQuad;
        if ($hdrTarget !== null && $quad !== null) {
            vio_unbind_render_target($this->ctx);
            $sceneTex = vio_render_target_texture($hdrTarget);
            $bloomExtract = $this->bloomExtractTarget;
            $bloomPing = $this->bloomPingTarget;
            $bloomPong = $this->bloomPongTarget;
            $bloomTex = null;

            if ($bloomExtract !== null && $bloomPing !== null && $bloomPong !== null) {
                $bw = max(1, (int)($this->width / 2));
                $bh = max(1, (int)($this->height / 2));

                // Extract bright pixels
                vio_bind_render_target($this->ctx, $bloomExtract);
                vio_viewport($this->ctx, 0, 0, $bw, $bh);
                vio_clear($this->ctx, 0, 0, 0, 1);
                $this->bindPostProcessPipeline('bloom_extract');
                vio_bind_texture($this->ctx, $sceneTex, 0);
                vio_set_uniform($this->ctx, 'u_scene', 0);
                vio_set_uniform($this->ctx, 'u_threshold', $this->bloomThreshold);
                vio_draw($this->ctx, $quad);
                vio_unbind_render_target($this->ctx);

                // Horizontal blur: extract → ping
                $extractTex = vio_render_target_texture($bloomExtract);
                vio_bind_render_target($this->ctx, $bloomPing);
                vio_viewport($this->ctx, 0, 0, $bw, $bh);
                vio_clear($this->ctx, 0, 0, 0, 1);
                $this->bindPostProcessPipeline('bloom_blur');
                vio_bind_texture($this->ctx, $extractTex, 0);
                vio_set_uniform($this->ctx, 'u_source', 0);
                vio_set_uniform($this->ctx, 'u_direction', [1.0 / $bw, 0.0]);
                vio_draw($this->ctx, $quad);
                vio_unbind_render_target($this->ctx);

                // Vertical blur: ping → pong
                $pingTex = vio_render_target_texture($bloomPing);
                vio_bind_render_target($this->ctx, $bloomPong);
                vio_viewport($this->ctx, 0, 0, $bw, $bh);
                vio_clear($this->ctx, 0, 0, 0, 1);
                $this->bindPostProcessPipeline('bloom_blur');
                vio_bind_texture($this->ctx, $pingTex, 0);
                vio_set_uniform($this->ctx, 'u_source', 0);
                vio_set_uniform($this->ctx, 'u_direction', [0.0, 1.0 / $bh]);
                vio_draw($this->ctx, $quad);
                vio_unbind_render_target($this->ctx);

                $bloomTex = vio_render_target_texture($bloomPong);
                $this->gpuMark('bloom');
            }

            // Tonemap + composite
            vio_viewport($this->ctx, 0, 0, $this->width, $this->height);

            $this->bindPostProcessPipeline('tonemap');
            vio_set_uniform($this->ctx, 'u_scene', 0);
            vio_bind_texture($this->ctx, $sceneTex, 0);
            if ($bloomTex) {
                vio_set_uniform($this->ctx, 'u_bloom', 1);
                vio_bind_texture($this->ctx, $bloomTex, 1);
                vio_set_uniform($this->ctx, 'u_bloom_intensity', $this->bloomIntensity);
            } else {
                vio_set_uniform($this->ctx, 'u_bloom_intensity', 0.0);
            }
            vio_set_uniform($this->ctx, 'u_exposure', $this->exposure);
            vio_draw($this->ctx, $quad);
            $this->gpuMark('post');
        }
    }

    // ----------------------------------------------------------------
    // Shader management
    // ----------------------------------------------------------------

    /**
     * Compile the built-in shaders. Idempotent and safe to call repeatedly.
     *
     * Deferred out of the constructor so the multi-second synchronous compile
     * runs behind the splash rather than blocking the first visible frame. The
     * engine calls this during the splash; {@see render()} also calls it as a
     * lazy fallback so a game that drives the renderer directly still works.
     *
     * $onProgress is called once per program of the {@see ShaderWarmPlan}, with
     * $done running 1..$total and the total fixed before the first compile; a
     * planned program that is skipped or fails still counts as a finished step
     * ({@see ShaderWarmProgress}). Never called when the shaders are warm already.
     * An exception of the callback is rethrown after the last program.
     *
     * @param (callable(int $done, int $total, string $program): void)|null $onProgress
     */
    public function warmShaders(?callable $onProgress = null): void
    {
        if ($this->shadersWarmed) {
            return;
        }
        $this->shadersWarmed = true;
        $this->pointShadowProgramArray = $this->wantsPointShadowArray();
        try {
            $this->initShaders($onProgress === null ? null : $onProgress(...));
            $failure = $this->warmProgress?->failure();
        } finally {
            $this->warmProgress = null;
        }
        if ($failure !== null) {
            // The callback's own exception, kept out of the compile sequence.
            throw $failure;
        }
    }

    /** Set while warmShaders() runs with a progress callback: compileShader() reports to it. */
    private ?ShaderWarmProgress $warmProgress = null;

    /**
     * The programs initShaders() is about to compile, for the progress total.
     *
     * @return list<string>
     */
    private function warmPlan(): array
    {
        $variants = [];
        foreach (ProcModeShaderRegistry::variants() as $variant) {
            if (!ProcModeShaderRegistry::isLazyVariant($variant)) {
                $variants[] = (string) $variant;
            }
        }
        foreach (array_keys($this->usedVariants()) as $variant) {
            $variants[] = (string) $variant;
        }
        return ShaderWarmPlan::programs($this->outlineSupported(), $this->mrtSupported(), $variants);
    }

    /** @param (\Closure(int, int, string): void)|null $onProgress */
    private function initShaders(?\Closure $onProgress = null): void
    {
        // Fixed for the programs compiled from here on (a change rebuilds them).
        $this->bindlessBuilt = $this->settings->bindlessMaterials && $this->bindlessSupported();
        ProcModeShaderRegistry::assertUniqueUniforms($this->loadShader('mesh3d.vert.glsl'), $this->loadShader('mesh3d.frag.glsl'));
        // The backend's own texture units (php-vio vio_texture_units, its
        // SAMPLER-LIMITS-PLAN): the snippet sampler budget follows them.
        $units = function_exists('vio_texture_units') ? (vio_texture_units($this->ctx)['units'] ?? null) : null;
        ProcModeShaderRegistry::setTextureUnits(is_int($units) ? $units : null);
        $fetch = function_exists('vio_texture_units') ? (vio_texture_units($this->ctx)['fetch_units'] ?? null) : null;
        ProcModeShaderRegistry::setFetchUnits(is_int($fetch) ? $fetch : null);
        ProcModeShaderRegistry::assertSamplerBudget();
        // Maps named before the unit count was known get their units now.
        $this->mapSlots = $this->wantedMapSlots();
        // After the unit count is known: the pyramid takes the highest unit.
        $this->hizUnitBuilt = $this->settings->occlusionCulling ? $this->hizUnit() : -1;
        $this->refreshAutoOmissions(false);
        $this->builtGridSkip = $this->gridSkipMode();
        // The total of the progress display, fixed before the first compile.
        $this->warmProgress = $onProgress !== null ? new ShaderWarmProgress($this->warmPlan(), $onProgress) : null;
        try {
            $this->compileShaderFromFiles('default',    'mesh3d.vert.glsl',     'mesh3d.frag.glsl');
        } catch (\RuntimeException $e) {
            $this->retryBaseMeshProgram($e);
        }
        $this->compileShaderFromFiles('unlit',     'unlit.vert.glsl',      'unlit.frag.glsl');
        $this->compileShaderFromFiles('shadow',     'shadow.vert.glsl',     'shadow.frag.glsl');
        $this->compileShaderFromFiles('depth',      'depth.vert.glsl',      'depth.frag.glsl');
        $this->compileShaderFromFiles('normals',    'normals.vert.glsl',    'normals.frag.glsl');
        $this->compileShaderFromFiles('skybox',     'skybox.vert.glsl',     'skybox.frag.glsl');
        // SSAO G-buffer (its own geometry vertex stage) + the two fullscreen
        // post passes (reuse postprocess.vert, whose quad UV.v is pre-flipped).
        $this->compileShaderFromFiles('gbuffer',    'gbuffer.vert.glsl',    'gbuffer.frag.glsl');
        $this->compileShaderFromFiles('ssao',       'postprocess.vert.glsl', 'ssao.frag.glsl');
        $this->compileShaderFromFiles('sdf_ao',     'postprocess.vert.glsl', 'sdf_ao.frag.glsl');
        $this->compileShaderFromFiles('sdf_ao_blur','postprocess.vert.glsl', 'sdf_ao_blur.frag.glsl');
        // Baked light lookup (shader plan 3.3): a backend that cannot compile it goes without.
        try {
            $this->compileShaderFromFiles('baked_light', 'postprocess.vert.glsl', 'baked_light.frag.glsl');
        } catch (\Throwable $e) {
            unset($this->shaderCache['baked_light']);
            fwrite(STDERR, "[VioRenderer3D] baked light unavailable: {$e->getMessage()}\n");
        }
        $this->compileShaderFromFiles('ssao_blur',  'postprocess.vert.glsl', 'ssao_blur.frag.glsl');
        $this->compileShaderFromFiles('ssao_temporal', 'postprocess.vert.glsl', 'ssao_temporal.frag.glsl');
        // SSR: ray-march the G-buffer (depth+normal+reflectivity) against the HDR
        // scene colour, then composite the reflection back over the scene.
        $this->compileShaderFromFiles('ssr',           'postprocess.vert.glsl', 'ssr.frag.glsl');
        $this->compileShaderFromFiles('ssr_composite', 'postprocess.vert.glsl', 'ssr_composite.frag.glsl');
        // Atmosphere split into one layered pass per element (each toggleable +
        // independently editable). All share atmosphere.vert (emits v_ndc).
        $this->compileShaderFromFiles('sky_gradient', 'atmosphere.vert.glsl', 'sky_gradient.frag.glsl');
        $this->compileShaderFromFiles('sky_sun',      'atmosphere.vert.glsl', 'sky_sun.frag.glsl');
        $this->compileShaderFromFiles('sky_moon',     'atmosphere.vert.glsl', 'sky_moon.frag.glsl');
        $this->compileShaderFromFiles('sky_stars',    'atmosphere.vert.glsl', 'sky_stars.frag.glsl');
        $this->compileShaderFromFiles('sky_clouds',   'atmosphere.vert.glsl', 'sky_clouds.frag.glsl');
        $this->compileShaderFromFiles('sky_haze',     'atmosphere.vert.glsl', 'sky_haze.frag.glsl');
        $this->compileShaderFromFiles('sky_cloud_cache', 'atmosphere.vert.glsl', 'sky_cloud_cache.frag.glsl');
        // Froxel fog (shader plan 4.2): a backend that cannot compile it keeps the per-pixel march.
        try {
            $this->compileShaderFromFiles('froxel_inject', 'postprocess.vert.glsl', 'froxel_inject.frag.glsl');
            $this->compileShaderFromFiles('froxel_integrate', 'postprocess.vert.glsl', 'froxel_integrate.frag.glsl');
            $this->compileShaderFromFiles('froxel_apply', 'atmosphere.vert.glsl', 'froxel_apply.frag.glsl');
        } catch (\Throwable $e) {
            unset($this->shaderCache['froxel_inject'], $this->shaderCache['froxel_integrate'], $this->shaderCache['froxel_apply']);
            fwrite(STDERR, "[VioRenderer3D] froxel fog unavailable: {$e->getMessage()}\n");
        }

        // Outline pass (DrawOutline): only where the backend has a stencil
        // buffer. A compile failure just leaves outlines off.
        if ($this->outlineSupported()) {
            try {
                $this->compileShaderFromFiles('outline', 'outline.vert.glsl', 'outline.frag.glsl');
                // Build the stencil mask + ring pipelines (LDR and HDR scene
                // target) now as well. Created on first use they cost ~30 ms on
                // D3D12 – a hitch the moment the first object gets outlined.
                foreach ([false, true] as $hdr) {
                    $this->outlinePipeline(true, $hdr);
                    $this->outlinePipeline(false, $hdr);
                }
            } catch (\RuntimeException $e) {
                $this->outlineSupported = false;
                fwrite(STDERR, "[VioRenderer3D] outline shader unavailable, outlines are off: {$e->getMessage()}\n");
            }
        }

        // MRT scene path: the same sources with PHPOLYGON_MRT defined (four
        // colour outputs) + the composite. Only when the backend can do it; a
        // compile failure just keeps the forward path.
        if ($this->mrtSupported()) {
            try {
                $this->compileShaderFromFiles('default_mrt', 'mesh3d.vert.glsl', 'mesh3d.frag.glsl', true);
                $this->compileShaderFromFiles('composite',   'postprocess.vert.glsl', 'composite.frag.glsl');
                // A march that does not compile costs the contact shadows only, not the MRT path.
                try {
                    $this->compileShaderFromFiles('contact_shadow', 'postprocess.vert.glsl', 'contact_shadow.frag.glsl');
                } catch (\Throwable $e) {
                    unset($this->shaderCache['contact_shadow']);
                    fwrite(STDERR, "[VioRenderer3D] screen-space contact shadows unavailable: {$e->getMessage()}\n");
                }
                $this->compileShaderFromFiles('skybox_mrt',  'skybox.vert.glsl', 'skybox.frag.glsl', true);
                foreach (['sky_gradient', 'sky_sun', 'sky_moon', 'sky_stars', 'sky_clouds', 'sky_haze', 'sky_cloud_cache'] as $sky) {
                    $this->compileShaderFromFiles($sky . '_mrt', 'atmosphere.vert.glsl', $sky . '.frag.glsl', true);
                }
            } catch (\RuntimeException $e) {
                $this->mrtSupported = false;
                fwrite(STDERR, "[VioRenderer3D] MRT shaders unavailable, using the forward path: {$e->getMessage()}\n");
            }
        }
        if ($this->mrtSupported && isset($this->shaderCache['froxel_apply'])) {
            try {
                $this->compileShaderFromFiles('froxel_apply_mrt', 'atmosphere.vert.glsl', 'froxel_apply.frag.glsl', true);
            } catch (\Throwable $e) {
                unset($this->shaderCache['froxel_apply']);
                fwrite(STDERR, "[VioRenderer3D] froxel fog unavailable on the MRT path: {$e->getMessage()}\n");
            }
        }

        foreach (ProcModeShaderRegistry::variants() as $variant) {
            if (!ProcModeShaderRegistry::isLazyVariant($variant)) {
                $this->ensureVariantCompiled($variant);
            }
        }
        // The cut-out and profile programs the registered materials use, up front.
        $this->ensureUsedVariants();
        // Planned programs that were skipped or failed count as finished steps.
        $this->warmProgress?->finish();
    }

    /**
     * The first base mesh program did not compile. What the materials added to or took from it is
     * given up step by step - first the material maps, then the automatic omissions - until it does.
     */
    private function retryBaseMeshProgram(\RuntimeException $error): void
    {
        while ($this->giveUpMeshExtras($error)) {
            try {
                $this->compileShaderFromFiles('default', 'mesh3d.vert.glsl', 'mesh3d.frag.glsl');
                return;
            } catch (\RuntimeException $e) {
                $error = $e;
            }
        }
        throw $error;
    }

    /** A mesh program failed to compile: switch off what is optional in it. False when nothing is left to drop. */
    private function giveUpMeshExtras(\Throwable $e): bool
    {
        if ($this->mapSlots !== []) {
            fwrite(STDERR, "[VioRenderer3D] material maps unavailable, materials draw without them: {$e->getMessage()}\n");
            $this->mapsOff = true;
            $this->mapSlots = [];
            return true;
        }
        if ($this->autoOmit !== []) {
            $this->disableAutoOmissions($e);
            return true;
        }
        return false;
    }

    /**
     * Texture units of the material maps the registered materials name ({@see ProcModeShaderRegistry::materialMapSlots()}).
     *
     * @return array<string, int>
     */
    private function wantedMapSlots(): array
    {
        if ($this->mapsOff) {
            return [];
        }
        $needed = array_values(array_filter(MaterialMap::cases(), fn (MaterialMap $map): bool => isset($this->mapsNeeded[$map->value])));
        $slots = ProcModeShaderRegistry::materialMapSlots($needed);
        foreach ($needed as $map) {
            if (!isset($slots[$map->value]) && !isset($this->mapsReported[$map->value]) && ProcModeShaderRegistry::textureUnits() !== null) {
                $this->mapsReported[$map->value] = true;
                $message = "material map {$map->sampler()} has no free texture unit or sampler register, materials draw without it";
                fwrite(STDERR, "[VioRenderer3D] {$message}\n");
                \PHPolygon\Log\Log::engine($message);
            }
        }
        return $slots;
    }

    /**
     * The material maps the mesh programs of this renderer sample, as of the last frame or warm. A map
     * a registered material names that is missing here is not drawn.
     *
     * @return list<MaterialMap>
     */
    public function activeMaterialMaps(): array
    {
        return array_values(array_filter(MaterialMap::cases(), fn (MaterialMap $map): bool => isset($this->mapSlots[$map->value])));
    }

    /** @var array<string, true> MaterialMap values reported as unavailable */
    private array $mapsReported = [];

    private function initPostProcess(): void
    {
        $this->hdrTarget = vio_render_target($this->ctx, [
            'width' => $this->width,
            'height' => $this->height,
            'hdr' => true,
        ]) ?: null;
        if ($this->hdrTarget === null) {
            return;
        }

        $bw = max(1, (int)($this->width / 2));
        $bh = max(1, (int)($this->height / 2));
        $this->bloomExtractTarget = vio_render_target($this->ctx, ['width' => $bw, 'height' => $bh]) ?: null;
        $this->bloomPingTarget = vio_render_target($this->ctx, ['width' => $bw, 'height' => $bh]) ?: null;
        $this->bloomPongTarget = vio_render_target($this->ctx, ['width' => $bw, 'height' => $bh]) ?: null;

        // UV.v is FLIPPED relative to the NDC position: on the php-vio backends
        // (D3D12/D3D11/Vulkan/Metal) the render-target texel origin is top-left
        // while NDC +Y is up, so sampling an offscreen-rendered texture with the
        // naive mapping comes out vertically mirrored. Flipping v here once makes
        // every fullscreen pass that samples an RT (present blit, FXAA, bloom)
        // render upright. The atmospheric sky reconstructs its ray from NDC, not
        // v_uv, so it is unaffected. OpenGL render targets keep row 0 at the
        // bottom (NDC -1): there V maps straight - flipping it there presented
        // every offscreen frame upside down.
        [$vBottom, $vTop] = $this->conventions()->flipRenderTargetClipY() ? [1, 0] : [0, 1];
        $this->screenQuad = vio_mesh($this->ctx, [
            'vertices' => [
                -1, -1, 0,  0, $vBottom,
                 1, -1, 0,  1, $vBottom,
                 1,  1, 0,  1, $vTop,
                -1,  1, 0,  0, $vTop,
            ],
            'indices' => [0, 1, 2, 0, 2, 3],
            'layout' => [VIO_FLOAT3, VIO_FLOAT2],
        ]) ?: null;

        $this->compilePostProcessPrograms();
    }

    /** The post programs; without the targets of initPostProcess() there is nothing to run them on. */
    private function compilePostProcessPrograms(): void
    {
        if ($this->hdrTarget === null) {
            return;
        }
        $this->compileShaderFromFiles('bloom_extract',    'postprocess.vert.glsl', 'bloom_extract.frag.glsl');
        $this->compileShaderFromFiles('bloom_blur',       'postprocess.vert.glsl', 'bloom_blur.frag.glsl');
        $this->compileShaderFromFiles('tonemap',          'postprocess.vert.glsl', 'tonemap.frag.glsl');
        $this->compileShaderFromFiles('passthrough_blit', 'postprocess.vert.glsl', 'passthrough_blit.frag.glsl');
        // AMD FSR 1 (GraphicsSettings::$upscaler). A backend that cannot compile
        // them keeps the bilinear present: fsrApplies() checks the cache.
        try {
            $this->compileShaderFromFiles('cloud_shadow_map', 'postprocess.vert.glsl', 'cloud_shadow_map.frag.glsl');
        } catch (\Throwable $e) {
            fwrite(STDERR, "[VioRenderer3D] cloud shadow map unavailable: {$e->getMessage()}\n");
        }
        foreach (['fsr_easu', 'fsr_rcas'] as $fsrPass) {
            try {
                $this->compileShaderFromFiles($fsrPass, 'postprocess.vert.glsl', $fsrPass . '.frag.glsl');
            } catch (\Throwable $e) {
                fwrite(STDERR, "[VioRenderer3D] {$fsrPass} unavailable: {$e->getMessage()}\n");
            }
        }
    }

    /** @var array<string, true> Point star programs that did not compile. */
    private array $starPointsFailed = [];

    /**
     * sky_stars.frag with PHPOLYGON_STAR_POINTS (SetSky::$starSize / $starDensity / $starVariation), compiled when a
     * sky first asks for it. False when it does not compile: the default stars are drawn then.
     */
    private function ensureStarPointsProgram(bool $mrt): bool
    {
        $id = 'sky_star_points' . ($mrt ? '_mrt' : '');
        if (isset($this->shaderCache[$id])) {
            return true;
        }
        // Asked every frame: a program that failed once is neither compiled nor reported again.
        if (isset($this->starPointsFailed[$id])) {
            return false;
        }
        try {
            $frag = self::withDefine($this->loadShader('sky_stars.frag.glsl'), 'PHPOLYGON_STAR_POINTS');
            $this->compileShader($id, $this->loadShader('atmosphere.vert.glsl'), $mrt ? self::withMrtDefine($frag) : $frag);
        } catch (\RuntimeException $e) {
            fwrite(STDERR, "[VioRenderer3D] point stars unavailable: {$e->getMessage()}\n");
            $this->starPointsFailed[$id] = true;

            return false;
        }

        return isset($this->shaderCache[$id]);
    }

    private function compileShaderFromFiles(string $id, string $vertFile, string $fragFile, bool $mrt = false, bool $motion = false): void
    {
        $vertSrc = $this->loadShader($vertFile);
        $fragSrc = $this->loadShader($fragFile);

        // Only the übershader (mesh3d = 'default' program, and its MRT twins)
        // carries the per-material u_proc_mode ladder. Splice any game-registered
        // proc_mode snippets into its two sentinels before transpilation; with none
        // registered this is a no-op (sentinels resolve to empty). The other
        // programs have no sentinels.
        if ($id === 'default' || $id === 'default_mrt' || $id === 'default_mrt_mv') {
            $fragSrc = $this->meshFragmentSource();
        }
        if (ProcModeShaderRegistry::instanceParamsEnabled()
            && in_array($id, ['default', 'default_mrt', 'default_mrt_mv', 'shadow', 'gbuffer', 'depth', 'minimap', 'unlit'], true)) {
            $vertSrc = self::withDefine($vertSrc, 'PHPOLYGON_INSTANCE_PARAMS');
        }
        if (in_array($id, ['default', 'default_mrt', 'default_mrt_mv'], true)) {
            $vertSrc = self::withVat($vertSrc);
        }
        if (in_array($id, ['default', 'default_mrt', 'default_mrt_mv'], true)
            && (ProcModeShaderRegistry::textureUnits() ?? 0) > self::OCEAN_SLOT) {
            $vertSrc = self::withDefine($vertSrc, 'PHPOLYGON_OCEAN');
        }
        if (in_array($id, ['default', 'default_mrt', 'default_mrt_mv'], true)) {
            $vertSrc = $this->withBindless($vertSrc, false);
        }
        if ($motion) {
            // Motion vectors ride on the MRT outputs: both stages need the define.
            $vertSrc = self::withDefine($vertSrc, 'PHPOLYGON_MOTION');
            $fragSrc = self::withDefine($fragSrc, 'PHPOLYGON_MOTION');
        }
        if ($mrt) {
            $fragSrc = self::withMrtDefine($fragSrc);
        }

        $this->compileShader($id, $vertSrc, $fragSrc);
    }

    /** mesh3d.frag of one program: its snippets, without the paths it leaves out. */
    private function meshFragmentSource(string $variant = ProcModeShaderRegistry::BASE_VARIANT): string
    {
        // '+cutout': the same program with the cut-out discards compiled in.
        $cutout = str_ends_with($variant, self::CUTOUT_SUFFIX);
        if ($cutout) {
            $variant = substr($variant, 0, -strlen(self::CUTOUT_SUFFIX));
        }
        // '+nogrid': any program (a game's own variant too) without the light grid.
        $gridlessSuffix = str_ends_with($variant, self::NOGRID_SUFFIX);
        if ($gridlessSuffix) {
            $variant = substr($variant, 0, -strlen(self::NOGRID_SUFFIX));
        }
        // '+grid': the program WITH the light grid, where the programs are built without it by default.
        $gridSuffix = str_ends_with($variant, self::GRID_SUFFIX);
        if ($gridSuffix) {
            $variant = substr($variant, 0, -strlen(self::GRID_SUFFIX));
        }
        // 'profile:<name>': the base program without the paths the profile leaves out.
        $profileOmit = [];
        if (str_starts_with($variant, self::PROFILE_PREFIX)) {
            $profileOmit = ShaderProfiles::omissions(substr($variant, strlen(self::PROFILE_PREFIX)));
            $variant = ProcModeShaderRegistry::BASE_VARIANT;
        }
        // The surface-cut program is the base program with discards allowed.
        $cut = $variant === ProcModeShaderRegistry::SURFACE_CUT_VARIANT;
        // The Lite tier's program: the base program, reduced (and with discards allowed
        // while a surface cut runs).
        $lite = $variant === ProcModeShaderRegistry::LITE_VARIANT || $variant === ProcModeShaderRegistry::LITE_CUT_VARIANT;
        if ($variant === ProcModeShaderRegistry::LITE_CUT_VARIANT) {
            $cut = true;
        }
        // The grid-less twin of the base program (see LightGridGate).
        $gridTwin = $variant === ProcModeShaderRegistry::NOGRID_VARIANT || $variant === ProcModeShaderRegistry::NOGRID_CUT_VARIANT;
        $gridless = $gridTwin || $gridlessSuffix;
        if ($variant === ProcModeShaderRegistry::NOGRID_CUT_VARIANT) {
            $cut = true;
        }
        // The program with the grid in a renderer that builds without it (see gridSkipMode()).
        $gridProgram = $variant === ProcModeShaderRegistry::GRID_VARIANT || $variant === ProcModeShaderRegistry::GRID_CUT_VARIANT;
        if ($variant === ProcModeShaderRegistry::GRID_CUT_VARIANT) {
            $cut = true;
        }
        $withGrid = $this->builtGridSkip ? ($gridProgram || $gridSuffix) : !$gridless;
        if ($cut || $lite || $gridTwin || $gridProgram) {
            $variant = ProcModeShaderRegistry::BASE_VARIANT;
        }
        $source = ProcModeShaderRegistry::spliceGlsl(
            $this->loadShader('mesh3d.frag.glsl'),
            ProcModeShaderRegistry::FAMILY_VIO,
            $variant,
        );
        $variantDefines = ProcModeShaderRegistry::variantDefines($variant);
        foreach ($variantDefines as $define) {
            $source = self::withDefine($source, $define);
        }
        $liteOmit = $lite ? ShaderPath::liteOmissions() : [];
        foreach (array_unique([...$this->autoOmit, ...$profileOmit, ...$this->effectOff, ...$liteOmit]) as $define) {
            if (!in_array($define, $variantDefines, true)) {
                $source = self::withDefine($source, $define);
            }
        }
        if ($lite) {
            $source = self::withDefine($source, 'PHPOLYGON_LITE');
        }
        if ($cut) {
            $source = self::withDefine($source, 'PHPOLYGON_SURFACE_CUT');
        }
        if ($cutout) {
            $source = self::withDefine($source, 'PHPOLYGON_CUTOUT');
        }
        if (self::preciseHashOn($this->conventions()->name())) {
            $source = self::withDefine($source, 'PHPOLYGON_PRECISE_HASH');
        }
        if (ProcModeShaderRegistry::pointShadowAvailable()) {
            $source = self::withDefine($source, 'PHPOLYGON_POINT_SHADOW');
            if ($this->pointShadowArrayMode()) {
                $source = self::withDefine($source, 'PHPOLYGON_POINT_SHADOW_ARRAY');
            }
        }
        if (ProcModeShaderRegistry::cloudShadowMapAvailable()) {
            $source = self::withDefine($source, 'PHPOLYGON_CLOUD_SHADOW_MAP');
        }
        if (ProcModeShaderRegistry::normalMapAvailable()) {
            $source = self::withDefine($source, 'PHPOLYGON_NORMAL_MAP');
        }
        foreach (array_keys($this->mapSlots) as $map) {
            $source = self::withDefine($source, MaterialMap::from($map)->define());
        }
        if ($this->mapSlots !== []) {
            $source = self::withDefine($source, 'PHPOLYGON_MATERIAL_MAPS');
        }
        if (self::sceneColorAvailable()) {
            $source = self::withDefine($source, 'PHPOLYGON_SCENE_COLOR');
            if (self::sceneColorFetch()) {
                $source = (string) preg_replace('/^\s*#version 410 core\n/', "#version 450\n#extension GL_EXT_samplerless_texture_functions : require\n", str_replace("\r\n", "\n", $source), 1);
                $source = self::withDefine($source, 'PHPOLYGON_SCENE_COLOR_FETCH');
            }
        }
        if ($this->hemiSpecular > 0.0) {
            $source = self::withDefine($source, 'PHPOLYGON_HEMI_SPECULAR');
        }
        if (!$lite && ($this->settings->rayTracedShadows || $this->settings->rayTracedReflections || $this->settings->rayTracedGi) && $this->rayQueryAvailable()) {
            $source = self::withDefine($source, 'PHPOLYGON_RAY_QUERY');
            // GL_EXT_ray_query needs GLSL 460.
            $source = (string) preg_replace('/^\s*#version[^\n]*\n/', "#version 460 core\n#extension GL_EXT_ray_query : require\n", $source, 1);
        }
        // Not in the Lite program: a fragment shader that touches a storage buffer (a UAV on
        // Direct3D) loses the early depth test there, so every hidden fragment of an opaque pass
        // is shaded (measured: 5 ms -> 52 ms on an integrated GPU with nothing else in the shader).
        // Lite lights with the nearest of the uniform lights instead.
        // The grid-less twin leaves it out for the same reason: a frame of at most eight
        // point lights reads the uniform array only.
        if (!$lite && $withGrid && $this->lightGridSupported()) {
            $source = self::withDefine($source, 'PHPOLYGON_LIGHT_GRID');
            if ($this->fragmentStorageSharesTargets()) {
                $source = self::withDefine($source, 'PHPOLYGON_UAV_SHARE_TARGETS');
            }
            // std430 storage blocks under #version 410 need the extension; right after
            // #version, before any other token.
            $source = (string) preg_replace('/^(\s*#version[^\n]*\n)/', "$1#extension GL_ARB_shader_storage_buffer_object : require\n#extension GL_ARB_shading_language_420pack : require\n", $source, 1);
        }
        return $this->withBindless($source, true);
    }

    /** Bindless materials (shader plan 10.1): the define in both stages, the extension in the fragment stage. */
    private function withBindless(string $source, bool $fragment): string
    {
        if (!$this->bindlessBuilt) {
            return $source;
        }
        $source = self::withDefine($source, 'PHPOLYGON_BINDLESS_MATERIALS');
        if (!$fragment) {
            return $source;
        }
        // The table's `layout(set = 1, binding = N)` needs 420pack under #version 410. The light
        // grid block adds it too; a program without the grid (the grid-less twin, PHPOLYGON_LIGHT_GRID=0)
        // must bring it itself, and a program that has it already stays as it was.
        $extensions = "#extension GL_EXT_nonuniform_qualifier : require\n";
        if (!str_contains($source, 'GL_ARB_shading_language_420pack') && !str_contains($source, '#version 460')) {
            $extensions .= "#extension GL_ARB_shading_language_420pack : require\n";
        }
        return (string) preg_replace('/^(\s*#version[^\n]*\n)/', '$1' . $extensions, $source, 1);
    }

    private function meshVertexSource(bool $storage = false, bool $skin = false): string
    {
        $source = $this->loadShader('mesh3d.vert.glsl');
        if ($skin) {
            $source = self::skinVertexSource($source);
        } elseif ($storage) {
            $source = self::storageInstancingVertexSource($source);
        }
        $source = $this->withBindless($source, false);
        $source = self::withVat($source);
        if ((ProcModeShaderRegistry::textureUnits() ?? 0) > self::OCEAN_SLOT) {
            $source = self::withDefine($source, 'PHPOLYGON_OCEAN');
        }
        return ProcModeShaderRegistry::instanceParamsEnabled()
            ? self::withDefine($source, 'PHPOLYGON_INSTANCE_PARAMS')
            : $source;
    }

    /**
     * Compile the programs of a shader variant for the frame path in use. A variant
     * that does not compile is logged and dropped: its materials then draw with the
     * base program, as standard PBR, rather than not at all.
     */
    private function ensureVariantCompiled(string $variant): bool
    {
        if ($variant === ProcModeShaderRegistry::BASE_VARIANT) {
            return true;
        }
        if (isset($this->failedVariants[$variant])) {
            return false;
        }
        $programs = ['default' => [false, false]];
        if ($this->mrtSupported()) {
            $programs['default_mrt'] = [true, false];
            if (isset($this->shaderCache['default_mrt_mv'])) {
                $programs['default_mrt_mv'] = [true, true];
            }
        }
        foreach ($programs as $program => [$mrt, $motion]) {
            if (!$this->compileVariantProgram($variant, $program, $mrt, $motion)) {
                return false;
            }
        }
        return true;
    }

    /**
     * One program of a shader variant ($program: default, default_mrt, default_mrt_mv). False
     * when the variant does not compile: it is logged and dropped, as {@see ensureVariantCompiled()} says.
     */
    private function compileVariantProgram(string $variant, string $program, bool $mrt, bool $motion): bool
    {
        $id = $program . '@' . $variant;
        if (isset($this->shaderCache[$id])) {
            return true;
        }
        try {
            $vert = $this->meshVertexSource();
            $frag = $this->meshFragmentSource($variant);
            if ($motion) {
                $vert = self::withDefine($vert, 'PHPOLYGON_MOTION');
                $frag = self::withDefine($frag, 'PHPOLYGON_MOTION');
            }
            $this->compileShader($id, $vert, $mrt ? self::withMrtDefine($frag) : $frag);
        } catch (\RuntimeException $e) {
            $this->failedVariants[$variant] = true;
            fwrite(STDERR, "[VioRenderer3D] shader variant '{$variant}' unavailable, its materials draw as standard PBR: {$e->getMessage()}\n");
            return false;
        }
        return true;
    }

    /**
     * Switch the scene pass to the program $materialId draws with. A program has its
     * own sticky cbuffer, so it takes the frame uniforms the first time a frame uses
     * it. Its textures are bound at every switch: a program with other samplers has
     * other registers, and php-vio's Vulkan path binds by register.
     * Callers test $variantsThisFrame first: a frame without variants pays no call.
     */
    /**
     * Programs are compiled WITHOUT discard (`#ifdef PHPOLYGON_CUTOUT`): a discard
     * anywhere in a fragment shader turns early depth testing off for every draw of
     * that program, so the hidden surfaces of all opaque geometry got shaded too
     * (measured: 1.3 ms of 4.7 ms GPU in a 300-material scene). Materials that cut
     * pixels out draw with the '+cutout' twin of their program.
     */
    private const string CUTOUT_SUFFIX = '+cutout';

    /** Suffix of a program built without the light grid (before '+cutout'): `water+nogrid+cutout`. */
    private const string NOGRID_SUFFIX = '+nogrid';

    /** Strength of the hemisphere specular fallback (0 = off, the default), see {@see setHemisphereSpecular()}. */
    private float $hemiSpecular = 0.0;
    private bool $hemiProgramsStale = false;

    /**
     * Opt-in fallback for metals without an environment probe: where no cubemap is bound
     * (no SetSky, no baked probe) a material with `useEnvironmentMap` reflects the
     * ambient light as a sky/ground hemisphere instead of the flat sky/horizon tint, so
     * metallic materials do not render black in studio and preview scenes. $strength
     * scales it (1 = the ambient colour as radiance); 0 (default) leaves the output
     * unchanged and compiles none of it. Switching it on or off rebuilds the mesh
     * programs at the start of the next frame.
     */
    public function setHemisphereSpecular(float $strength): void
    {
        $strength = max(0.0, $strength);
        if (($strength > 0.0) !== ($this->hemiSpecular > 0.0)) {
            $this->hemiProgramsStale = true;
        }
        $this->hemiSpecular = $strength;
    }

    /** Variant name of a shader profile's program ({@see ShaderProfiles}). */
    private const string PROFILE_PREFIX = 'profile:';

    /** Shader profiles are registered: base-variant materials may switch to theirs. */
    private bool $profilesThisFrame = false;

    /** The Lite tier's cut-out twins are compiled (reset when the mesh programs are rebuilt). */
    private bool $liteWarm = false;

    /** The grid-less twins and their cut-out twins are compiled (reset when the mesh programs are rebuilt). */
    private bool $gridlessWarm = false;

    /** This frame draws every program without the light grid (the base twin and the suffix twins of variants). */
    private bool $gridlessFrame = false;

    private ?bool $gridGateOn = null;
    private ?Lighting\LightGridGate $gridGate = null;

    /**
     * Whether a frame may draw base materials with the grid-less program: the backend has the
     * light grid (else the base program has none either), the Full tier is on with the built-in
     * shader, and no shader profile is registered (profile programs are built from the grid
     * program). PHPOLYGON_LIGHT_GRID_GATE=0 keeps the grid program in every frame.
     */
    private function gridlessPossible(): bool
    {
        return $this->gridGateAllowed()
            && $this->settings->shaderQuality !== ShaderQuality::Lite
            && ShaderProfiles::names() === [];
    }

    /**
     * Whether frames may skip the light grid at all: the backend has it, the built-in shader
     * draws, PHPOLYGON_LIGHT_GRID_GATE is not 0. The Lite program has no grid of its own, but a
     * game's variants in a Lite frame do, so Lite takes the gate for those.
     */
    private function gridGateAllowed(): bool
    {
        return !$this->builtGridSkip && $this->gridGateEnabled();
    }

    /** The gate may run on this backend and the built-in shader draws. */
    private function gridGateEnabled(): bool
    {
        $this->gridGateOn ??= getenv('PHPOLYGON_LIGHT_GRID_GATE') !== '0' && $this->lightGridSupported();
        return $this->gridGateOn && $this->activeShaderId() === 'default';
    }

    /** Suffix of a program built WITH the light grid in a renderer that builds without it by default. */
    private const string GRID_SUFFIX = '+grid';

    /** The mesh programs are built without the light grid, the programs with it are the `+grid` twins (see gridSkipMode()). */
    private bool $builtGridSkip = false;

    /** The grid programs (`tier:grid`, `+grid`) and their cut-out twins are compiled (reset on rebuild). */
    private bool $gridWarm = false;

    /** This frame needs the programs with the grid (gridSkipMode() only). */
    private bool $gridSuffixFrame = false;

    /**
     * Whether the settings keep every frame under the uniform lights: a point light budget of 1..8
     * means the system emits at most eight, so the grid is not needed in practice. The mesh
     * programs are then built WITHOUT the grid (no grid program is compiled behind the splash)
     * and a frame that still carries more lights (a game's own AddPointLight) compiles the
     * `tier:grid` / `+grid` programs when it first needs them. Off with PHPOLYGON_LIGHT_GRID_GATE=0,
     * without a light grid on the backend and with shader profiles registered.
     */
    private function gridSkipMode(): bool
    {
        $this->gridGateOn ??= getenv('PHPOLYGON_LIGHT_GRID_GATE') !== '0' && $this->lightGridSupported();
        return $this->gridGateOn
            && $this->settings->pointLightBudget >= 1
            && $this->settings->pointLightBudget <= Lighting\LightGridGate::UNIFORM_LIGHTS
            && ShaderProfiles::names() === [];
    }

    /** Rebuild the mesh programs when the settings changed which way they are built. */
    private function syncGridSkip(): void
    {
        if ($this->gridSkipMode() !== $this->builtGridSkip && isset($this->shaderCache['default'])) {
            $this->rebuildMeshPrograms();
        }
    }

    /**
     * Re-read the material registry (only when it changed) and leave out every
     * automatic path no material needs. With $rebuild, programs built without a path
     * that is needed now are rebuilt.
     */
    private function refreshAutoOmissions(bool $rebuild): void
    {
        if ($this->autoOmitMaterials < 0 && getenv('PHPOLYGON_SHADER_OMIT') === '0') {
            $this->autoOmitOff = true;
        }
        if ($this->hemiProgramsStale) {
            $this->hemiProgramsStale = false;
            if ($rebuild && isset($this->shaderCache['default'])) {
                $this->rebuildMeshPrograms();
            }
        }
        $sync = $this->syncAutoOmissions();
        // A stepped warm that was abandoned midway is finished here, in one go.
        $abandoned = $this->pendingRebuild !== null;
        $nothingLeft = $sync === null && !$abandoned && $this->pendingWarmMaterials === null;
        if (!$rebuild || $nothingLeft || (!$abandoned && !isset($this->shaderCache['default']))) {
            return;
        }
        $start = hrtime(true);
        if ($abandoned || ($sync['rebuild'] ?? false)) {
            $this->rebuildMeshPrograms();
        } elseif ($sync !== null) {
            $this->ensureUsedVariants($sync['changed']);
        }
        // Without a rebuild (which drops it): the rest of the abandoned warm's programs.
        if ($this->pendingWarmMaterials !== null) {
            foreach ($this->materialWarmJobs(false, $this->pendingWarmMaterials) as [, $job]) {
                $job();
            }
            $this->pendingWarmMaterials = null;
        }
        $this->warnSlowProgramBuild($start);
    }

    /**
     * Re-read the material registry when it changed and recompute the automatic omissions.
     * Null when nothing changed; else the materials new since the last look and whether
     * the omission set changed, i.e. the mesh programs have to be rebuilt.
     *
     * @return array{rebuild: bool, changed: array<string, Material>}|null
     */
    private function syncAutoOmissions(): ?array
    {
        $materials = MaterialRegistry::version();
        $profiles = ShaderProfiles::version();
        if ($materials === $this->autoOmitMaterials && $profiles === $this->autoOmitProfiles) {
            return null;
        }
        // Only what changed since the last look: games re-register materials every frame.
        $changed = $profiles !== $this->autoOmitProfiles || $materials < $this->autoOmitMaterials
            ? MaterialRegistry::all()
            : MaterialRegistry::changedSince($this->autoOmitMaterials);
        $this->autoOmitMaterials = $materials;
        $this->autoOmitProfiles = $profiles;
        $before = $this->autoOmit;
        if (!$this->autoOmitOff) {
            $automatic = ShaderPath::automatic();
            foreach ($changed as $material) {
                foreach ($automatic as $path) {
                    if (!isset($this->autoNeeded[$path->value]) && $path->neededBy($material)) {
                        $this->autoNeeded[$path->value] = true;
                    }
                }
            }
            // The needed set only grows, so the omissions only shrink: a removed
            // material never costs a rebuild.
            $omit = [];
            foreach ($automatic as $path) {
                if (!isset($this->autoNeeded[$path->value])) {
                    $omit[] = $path->define();
                }
            }
            $this->autoOmit = $omit;
        }
        // Material maps work the other way round: compiled in once a material names one, never dropped again.
        foreach ($changed as $material) {
            foreach (MaterialMap::cases() as $map) {
                if ($map->textureOf($material) !== null) {
                    $this->mapsNeeded[$map->value] = true;
                }
            }
        }
        $slotsBefore = $this->mapSlots;
        $this->mapSlots = $this->wantedMapSlots();
        return ['rebuild' => $this->autoOmit !== $before || $this->mapSlots !== $slotsBefore, 'changed' => $changed];
    }

    /** The program with the grid that belongs to a plain program in gridSkipMode(); null where there is none (Lite, profiles). */
    private static function gridTwinOf(string $variant): ?string
    {
        $cutout = str_ends_with($variant, self::CUTOUT_SUFFIX) ? self::CUTOUT_SUFFIX : '';
        $name = $cutout !== '' ? substr($variant, 0, -strlen($cutout)) : $variant;
        if (str_starts_with($name, 'tier:') || str_starts_with($name, self::PROFILE_PREFIX) || $name === ProcModeShaderRegistry::SURFACE_CUT_VARIANT) {
            return null;
        }
        return ($name === ProcModeShaderRegistry::BASE_VARIANT ? ProcModeShaderRegistry::GRID_VARIANT : $name . self::GRID_SUFFIX) . $cutout;
    }

    /**
     * The first frame that needs the light grid in gridSkipMode(): compile the programs with it
     * (base, the surface-cut twin, the game's variants and the cut-out twins) at the start of the
     * frame, so no draw waits for a compile in the middle of it.
     */
    private function warmGridPrograms(): void
    {
        $names = [ProcModeShaderRegistry::GRID_VARIANT, ProcModeShaderRegistry::GRID_CUT_VARIANT];
        foreach ($this->usedVariants() as $variant => $_) {
            $twin = self::gridTwinOf((string) $variant);
            if ($twin !== null) {
                $names[] = $twin;
            }
        }
        foreach (ProcModeShaderRegistry::variants() as $name) {
            if (!ProcModeShaderRegistry::isLazyVariant($name)) {
                $names[] = $name . self::GRID_SUFFIX;
            }
        }
        foreach (array_unique($names) as $name) {
            $this->ensureVariantCompiled($name);
        }
    }

    /**
     * Compile, at the start of a frame, the cut-out and profile programs the registered
     * materials draw with: compiled lazily in the middle of a frame, the first draw
     * with a new program lost its albedo texture (D3D12, cold cache).
     */
    /** @param array<string, Material>|null $materials defaults to every registered material */
    private function ensureUsedVariants(?array $materials = null): void
    {
        foreach ($this->usedVariants($materials) as $variant => $tessellated) {
            $variant = (string) $variant;
            if (!$this->ensureVariantCompiled($variant) || !$tessellated || !$this->tessellationAvailable()) {
                continue;
            }
            // The tessellation twins too, so no draw waits for a compile.
            $suffix = $variant === ProcModeShaderRegistry::BASE_VARIANT ? '' : '@' . $variant;
            foreach (['default', 'default_mrt', 'default_mrt_mv'] as $program) {
                if (isset($this->shaderCache[$program . $suffix])) {
                    $this->tessShader($program . $suffix);
                }
            }
        }
    }

    /**
     * The variants the materials draw with, and whether a tessellated material uses each.
     *
     * @param array<string, Material>|null $materials defaults to every registered material
     * @return array<string, bool>
     */
    private function usedVariants(?array $materials = null): array
    {
        $liteBase = $this->settings->shaderQuality === ShaderQuality::Lite && $this->activeShaderId() === 'default'
            ? ProcModeShaderRegistry::LITE_VARIANT : null;
        $profiles = $liteBase === null && ShaderProfiles::names() !== [];
        $wanted = [];
        if ($liteBase !== null) {
            $wanted[$liteBase] = false; // the frame's base program, compiled behind the splash
        }
        // Frames that fit the uniform lights draw base materials with the grid-less twin; the
        // grid program stays (frames with more lights), so both sets are warm.
        $gridless = $liteBase !== null ? $this->gridGateAllowed() : $this->gridlessPossible();
        if ($gridless) {
            if ($liteBase === null) {
                $wanted[ProcModeShaderRegistry::NOGRID_VARIANT] = false;
            }
            // The game's non-lazy variants, up front like their grid programs.
            foreach (ProcModeShaderRegistry::variants() as $name) {
                if (!ProcModeShaderRegistry::isLazyVariant($name)) {
                    $wanted[$name . self::NOGRID_SUFFIX] = false;
                }
            }
        }
        foreach ($materials ?? MaterialRegistry::all() as $id => $material) {
            $variant = $material->grass
                ? ProcModeShaderRegistry::BASE_VARIANT
                : ProcModeShaderRegistry::variantOf(ProcModeRegistry::resolve((string) $id));
            if ($variant === ProcModeShaderRegistry::BASE_VARIANT && $liteBase !== null) {
                $variant = $liteBase;
            }
            if ($gridless && $variant !== $liteBase) {
                // A game's own variant gets the suffix twin, a base material the base twin.
                $twin = ($variant === ProcModeShaderRegistry::BASE_VARIANT ? ProcModeShaderRegistry::NOGRID_VARIANT : $variant . self::NOGRID_SUFFIX)
                    . (self::needsCutout($material) ? self::CUTOUT_SUFFIX : '');
                $wanted[$twin] ??= false;
                if ($material->tessellation > 0.0) {
                    $wanted[$twin] = true;
                }
            }
            if ($variant === ProcModeShaderRegistry::BASE_VARIANT && $profiles) {
                $profile = ShaderProfiles::profileOf((string) $id, $material);
                if ($profile !== null) {
                    $variant = self::PROFILE_PREFIX . $profile;
                }
            }
            if (self::needsCutout($material)) {
                $variant .= self::CUTOUT_SUFFIX;
            }
            $wanted[$variant] ??= false;
            if ($material->tessellation > 0.0) {
                $wanted[$variant] = true;
            }
        }
        if ($this->warmCutoutTwins) {
            foreach (array_keys($wanted) as $variant) {
                $variant = (string) $variant;
                if (!str_ends_with($variant, self::CUTOUT_SUFFIX)) {
                    $wanted[$variant . self::CUTOUT_SUFFIX] ??= false;
                }
            }
        }
        return $wanted;
    }

    /**
     * Build the cut-out twin (`+cutout`: the program with the discards compiled in) of every program the
     * registered materials draw with, whether or not a registered material needs it yet. A material that
     * fades by distance, or a swap to one, then finds its program compiled instead of building it inside a
     * frame (a mesh program takes seconds on a cold shader cache). Off by default: the twins double the
     * program count a warm builds. Takes effect with the next warm ({@see warmMaterialPrograms()}) or frame.
     */
    public function setWarmCutoutTwins(bool $on): void
    {
        $this->warmCutoutTwins = $on;
    }

    private bool $warmCutoutTwins = false;

    /** Whether a registered material would draw into the fade prepass ({@see setFadePrepass()}). */
    private function fadePrepassWanted(): bool
    {
        if (!$this->fadePrepass || !$this->settings->depthPrepass) {
            return false;
        }
        foreach (MaterialRegistry::all() as $material) {
            if (self::prepassFadeEligible($material)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The automatic omissions in force (OMIT defines) - tests and profiling.
     *
     * @return list<string>
     */
    public function automaticShaderOmissions(): array
    {
        return $this->autoOmit;
    }

    /**
     * The EFFECT_OFF defines the mesh programs are compiled with - tests and profiling.
     *
     * @return list<string>
     */
    public function effectShaderDefines(): array
    {
        return $this->effectOff;
    }

    private function disableAutoOmissions(\Throwable $e): void
    {
        fwrite(STDERR, "[VioRenderer3D] mesh program needs every path (automatic omissions off): {$e->getMessage()}\n");
        $this->autoOmit = [];
        $this->autoOmitOff = true;
    }

    /**
     * Drop every program built from mesh3d.frag (base, MRT and motion twins,
     * variants, storage, depth-only, meshlet and tessellation twins) and their
     * pipelines, and build the base programs again. Called at the start of a frame.
     */
    private function rebuildMeshPrograms(): void
    {
        [$mrt, $motion] = $this->dropMeshPrograms();
        $this->pendingRebuild = null;
        try {
            $this->compileShaderFromFiles('default', 'mesh3d.vert.glsl', 'mesh3d.frag.glsl');
            if ($mrt) {
                $this->compileShaderFromFiles('default_mrt', 'mesh3d.vert.glsl', 'mesh3d.frag.glsl', true);
            }
            if ($motion) {
                $this->compileShaderFromFiles('default_mrt_mv', 'mesh3d.vert.glsl', 'mesh3d.frag.glsl', true, true);
            }
        } catch (\RuntimeException $e) {
            if (!$this->giveUpMeshExtras($e)) {
                throw $e;
            }
            $this->pendingRebuild = [$mrt, $motion];
            $this->rebuildMeshPrograms();
            return;
        }
        foreach (ProcModeShaderRegistry::variants() as $variant) {
            if (!ProcModeShaderRegistry::isLazyVariant($variant)) {
                $this->ensureVariantCompiled($variant);
            }
        }
        $this->ensureUsedVariants();
    }

    /**
     * Forget every program built from mesh3d.frag and its pipelines.
     *
     * @return array{0: bool, 1: bool} whether the MRT and the motion twin were built, to build them again
     */
    private function dropMeshPrograms(): array
    {
        // Half-rebuilt by an abandoned stepped warm: what it was rebuilding stays what is rebuilt.
        $mrt = $this->pendingRebuild[0] ?? isset($this->shaderCache['default_mrt']);
        $motion = $this->pendingRebuild[1] ?? isset($this->shaderCache['default_mrt_mv']);
        foreach (array_keys($this->shaderCache) as $id) {
            if (str_starts_with((string) $id, 'default')) {
                unset($this->shaderCache[$id], $this->programSources[$id]);
            }
        }
        foreach (array_keys($this->pipelineCache) as $key) {
            if (str_contains((string) $key, ':default')) {
                unset($this->pipelineCache[$key]);
            }
        }
        $this->failedVariants = [];
        // Whether a material's emission is muted depends on the maps the programs have.
        $this->materialUniformCache = null;
        $this->residentStatic = null;
        $this->pendingWarmMaterials = null;
        $this->liteWarm = false;
        $this->gridlessWarm = false;
        $this->gridWarm = false;
        $this->builtGridSkip = $this->gridSkipMode();
        $this->meshletFailed = [];
        $this->tessFailed = [];
        $this->depthTwinFailed = [];
        $this->variantUniformsUploaded = [];
        $this->storageInstancingReady = null;
        $this->skinningReady = null;
        return [$mrt, $motion];
    }

    /** Whether the running stepped warm builds the surface cut programs too. */
    private bool $warmSurfaceCutPrograms = false;

    /**
     * Build the programs the registered materials need, one program per step, so a game can
     * keep its window alive and show progress while it happens. It does what the first
     * {@see beginFrame()} after a material change does, in the same order, and leaves
     * nothing for that frame: the mesh programs when the automatic omissions changed (the
     * usual case when materials are registered after {@see warmShaders()}), the non-lazy and
     * the used variants (base, `+cutout`, profiles) with their MRT and motion twins, the
     * tessellation twins, and with the depth prepass on the depth-only twins (`#pz`) of the
     * base programs. A call with nothing to do yields nothing.
     *
     * Drive it once per frame, pumping window events between steps:
     * `foreach ($renderer->warmMaterialPrograms() as $step) { $label = $step->label(); ... }`.
     * Each step blocks for its own compile: a single mesh uber-shader program takes seconds,
     * on a cold shader cache up to minutes (see {@see shaderCompileTimings()}).
     *
     * When {@see warmShaders()} has not happened yet, its programs are the first steps (compiled
     * with the registered materials known, so nothing is built twice). The generator returns the
     * number of steps. A step compiles what is missing, so abandoning the generator midway is
     * safe: the next call, or the first frame, picks up the rest.
     *
     * With $surfaceCut the programs a surface cut draws with (surface hooks may discard, see
     * {@see ProcModeShaderRegistry::setSurfaceCut()}) are built too; else the first frame of
     * a cut compiles them.
     *
     * @return \Generator<int, MaterialWarmStep, mixed, int>
     */
    public function warmMaterialPrograms(bool $surfaceCut = false): \Generator
    {
        $this->warmSurfaceCutPrograms = $surfaceCut;
        $base = 0;
        // A setting compiled into the programs changed (see applySettings()): the same
        // rebuild the first frame would do in one go, here one program per step.
        if ($this->shaderRebuild) {
            $this->shaderRebuild = false;
            $this->effectRebuild = false;
            $this->dropAllPrograms();
        }
        if (!$this->shadersWarmed) {
            foreach ($this->steppedShaderWarm() as $step) {
                $base = $step->done;
                yield $step;
            }
        }
        if ($this->postProgramsPending && $this->shadersWarmed) {
            $this->postProgramsPending = false;
            $this->compilePostProcessPrograms();
        }
        if (!isset($this->shaderCache['default']) && $this->pendingRebuild === null) {
            return $base;
        }
        // An effect switch compiled into the mesh programs changed.
        $effectRebuild = $this->effectRebuild;
        $this->effectRebuild = false;
        // An earlier stepped rebuild that was abandoned counts as a rebuild to do.
        $rebuild = $this->pendingRebuild !== null || $effectRebuild;
        if ($this->hemiProgramsStale) {
            $this->hemiProgramsStale = false;
            $rebuild = true;
        }
        $sync = $this->syncAutoOmissions();
        $rebuild = $rebuild || ($sync['rebuild'] ?? false) || $this->gridSkipMode() !== $this->builtGridSkip;
        // What an earlier abandoned warm left over counts as changed again.
        $changed = $rebuild ? null : ($sync['changed'] ?? []) + ($this->pendingWarmMaterials ?? []);
        if ($rebuild) {
            // The jobs depend on which programs carry the light grid: decide before planning.
            $this->builtGridSkip = $this->gridSkipMode();
        }

        $done = 0;
        $jobs = $this->materialWarmJobs($rebuild, $changed);
        $total = count($jobs);
        if ($rebuild) {
            $this->pendingRebuild = $this->dropMeshPrograms();
        }
        $this->pendingWarmMaterials = $changed;
        for ($i = 0; $i < count($jobs); $i++) {
            [$id, $job] = $jobs[$i];
            $start = hrtime(true);
            try {
                $job();
            } catch (\RuntimeException $e) {
                // The mesh program does not compile without a left-out path being needed (or with
                // its material maps): as the synchronous rebuild does, drop that and plan the rest again.
                if (!$this->giveUpMeshExtras($e)) {
                    throw $e;
                }
                $jobs = $this->materialWarmJobs(true, null);
                $this->pendingRebuild = $this->dropMeshPrograms();
                $total = $done + count($jobs);
                $i = -1;
                continue;
            }
            $done++;
            if ($i === count($jobs) - 1) {
                $this->pendingRebuild = null;
            }
            yield new MaterialWarmStep($base + $done, $base + max($total, $done), $id, (hrtime(true) - $start) / 1e6);
        }
        $this->pendingRebuild = null;
        $this->pendingWarmMaterials = null;
        return $base + $done;
    }

    /**
     * warmShaders() one program per step. It runs in a fiber that pauses after every
     * compile; a caller that stops early gets the rest compiled at once, so the renderer
     * is never left half warmed. The total counts the material programs still to come
     * as much again, so a progress bar does not fill up here.
     *
     * @return \Generator<int, MaterialWarmStep>
     */
    private function steppedShaderWarm(): \Generator
    {
        /** @var \Fiber<void, mixed, void, array{int, int}> $fiber */
        $fiber = new \Fiber(function (): void {
            $this->warmShaders(static function (int $done, int $total): void {
                \Fiber::suspend([$done, $total]);
            });
        });
        try {
            $start = hrtime(true);
            /** @var array{int, int}|null $at */
            $at = $fiber->start();
            while ($at !== null && !$fiber->isTerminated()) {
                [$done, $total] = $at;
                yield new MaterialWarmStep($done, 2 * max($total, $done), 'base', (hrtime(true) - $start) / 1e6);
                $start = hrtime(true);
                $at = $fiber->resume();
            }
        } finally {
            while ($fiber->isSuspended()) {
                $fiber->resume();
            }
        }
    }

    /**
     * The opaque base program of the frame: base, surface_cut while a cut runs, or the
     * Lite tier's program (ShaderQuality::Lite, built-in shader active only: a game's
     * shader override wins). A program that does not compile is skipped, the next one
     * in this order is used.
     */
    private function chooseFrameBaseVariant(int $pointLights = 0): string
    {
        $this->gridlessFrame = false;
        $this->gridSuffixFrame = false;
        if ($this->activeShaderId() !== 'default') {
            return ProcModeShaderRegistry::BASE_VARIANT;
        }
        $cut = ProcModeShaderRegistry::surfaceCutActive();
        // gridSkipMode(): the plain programs have no grid, a frame with more lights than the
        // uniforms hold takes the programs with it (compiled the first time one is needed).
        if ($this->builtGridSkip && $this->gridGateEnabled()
            && ($this->gridGate ??= new Lighting\LightGridGate())->needsGrid($pointLights)) {
            $this->gridSuffixFrame = true;
            if (!$this->gridWarm) {
                $this->gridWarm = true;
                $this->warmGridPrograms();
            }
            if ($this->settings->shaderQuality !== ShaderQuality::Lite) {
                $grid = $cut ? ProcModeShaderRegistry::GRID_CUT_VARIANT : ProcModeShaderRegistry::GRID_VARIANT;
                if ($this->ensureVariantCompiled($grid)) {
                    return $grid;
                }
                $this->gridSuffixFrame = false;
            }
        }
        // Grid-less programs while the frame's point lights fit the uniform array. The gate
        // is asked every frame it could apply, so its hold time counts frames.
        $noGrid = $this->gridGateAllowed() && !($this->gridGate ??= new Lighting\LightGridGate())->needsGrid($pointLights);
        if ($noGrid && $this->gridlessPossible()) {
            $twin = $cut ? ProcModeShaderRegistry::NOGRID_CUT_VARIANT : ProcModeShaderRegistry::NOGRID_VARIANT;
            if ($this->ensureVariantCompiled($twin)) {
                $this->gridlessFrame = true;
                if (!$this->gridlessWarm) {
                    // The cut-out twins too (a compile in the middle of a frame lost the
                    // first draw's albedo texture on D3D12, cold cache).
                    $this->gridlessWarm = true;
                    $this->ensureUsedVariants();
                }
                return $twin;
            }
        }
        if ($this->settings->shaderQuality === ShaderQuality::Lite) {
            $lite = $cut ? ProcModeShaderRegistry::LITE_CUT_VARIANT : ProcModeShaderRegistry::LITE_VARIANT;
            if ($this->ensureVariantCompiled($lite)) {
                // The Lite program has no grid; a game's variants in the frame get theirs without it too.
                $this->gridlessFrame = $noGrid;
                if (!$this->liteWarm) {
                    // The cut-out twins too: compiled in the middle of a frame, the first
                    // draw with a new program lost its albedo texture (D3D12, cold cache).
                    $this->liteWarm = true;
                    $this->ensureUsedVariants();
                }
                return $lite;
            }
        }
        if ($cut && $this->ensureVariantCompiled(ProcModeShaderRegistry::SURFACE_CUT_VARIANT)) {
            return ProcModeShaderRegistry::SURFACE_CUT_VARIANT;
        }
        return ProcModeShaderRegistry::BASE_VARIANT;
    }

    /** Whether the program of game variant $name was built without the grid and compiled - tests and tools. */
    public function gridlessVariantCompiled(string $name): bool
    {
        return isset($this->shaderCache['default@' . $name . self::NOGRID_SUFFIX]);
    }

    /**
     * Whether the mesh programs are built without the light grid because the settings keep
     * frames under the uniform lights (point light budget 1..8) - tests and tools.
     */
    public function meshProgramsBuiltWithoutGrid(): bool
    {
        return $this->builtGridSkip;
    }

    /** Whether the base program WITH the grid has been compiled (only ever in gridSkipMode()) - tests and tools. */
    public function gridProgramCompiled(): bool
    {
        return isset($this->shaderCache['default@' . ProcModeShaderRegistry::GRID_VARIANT]);
    }

    /** The base program the frame draws base-variant materials with - tests and tools. */
    public function frameBaseProgramVariant(): string
    {
        return $this->frameBaseVariant;
    }

    /**
     * Set while a stepped rebuild of the mesh programs is under way: [MRT twin, motion twin] to
     * build again. An abandoned generator leaves it set, and the next frame (or call) finishes the rebuild.
     *
     * @var array{0: bool, 1: bool}|null
     */
    private ?array $pendingRebuild = null;

    /**
     * Set while a stepped warm without a rebuild is under way: the materials it builds
     * programs for. Their registry changes are consumed already, so an abandoned generator
     * leaves this for the next frame (or call).
     *
     * @var array<string, Material>|null
     */
    private ?array $pendingWarmMaterials = null;

    /**
     * The compile jobs of {@see warmMaterialPrograms()}, in the order the synchronous path compiles
     * them. A job that finds its program missing, failed or compiled already does nothing.
     *
     * @param array<string, Material>|null $changed materials new since the last look (without $rebuild)
     * @return list<array{0: string, 1: \Closure(): void}> program id and the compile
     */
    private function materialWarmJobs(bool $rebuild, ?array $changed): array
    {
        $jobs = [];
        $planned = [];
        $mrt = $this->pendingRebuild[0] ?? isset($this->shaderCache['default_mrt']);
        $motion = $this->pendingRebuild[1] ?? isset($this->shaderCache['default_mrt_mv']);
        $add = function (string $id, \Closure $job) use (&$jobs, &$planned, $rebuild): void {
            if (isset($planned[$id]) || (!$rebuild && (isset($this->shaderCache[$id])))) {
                return;
            }
            $planned[$id] = true;
            $jobs[] = [$id, $job];
        };
        if ($rebuild) {
            $add('default', fn() => $this->compileShaderFromFiles('default', 'mesh3d.vert.glsl', 'mesh3d.frag.glsl'));
            if ($mrt) {
                $add('default_mrt', fn() => $this->compileShaderFromFiles('default_mrt', 'mesh3d.vert.glsl', 'mesh3d.frag.glsl', true));
            }
            if ($motion) {
                $add('default_mrt_mv', fn() => $this->compileShaderFromFiles('default_mrt_mv', 'mesh3d.vert.glsl', 'mesh3d.frag.glsl', true, true));
            }
        }
        $programs = ['default' => [false, false]];
        if ($this->mrtSupported()) {
            $programs['default_mrt'] = [true, false];
            if ($motion) {
                $programs['default_mrt_mv'] = [true, true];
            }
        }
        $variantJobs = function (string $variant) use ($programs, $add): void {
            if ($variant === ProcModeShaderRegistry::BASE_VARIANT) {
                return;
            }
            foreach ($programs as $program => [$isMrt, $isMotion]) {
                $add($program . '@' . $variant, function () use ($variant, $program, $isMrt, $isMotion): void {
                    if (!isset($this->failedVariants[$variant])) {
                        $this->compileVariantProgram($variant, $program, $isMrt, $isMotion);
                    }
                });
            }
        };
        if ($rebuild) {
            foreach (ProcModeShaderRegistry::variants() as $variant) {
                if (!ProcModeShaderRegistry::isLazyVariant($variant)) {
                    $variantJobs((string) $variant);
                }
            }
        }
        $tess = $this->tessellationAvailable();
        foreach ($this->usedVariants($rebuild ? null : $changed) as $variant => $tessellated) {
            $variant = (string) $variant;
            $variantJobs($variant);
            if (!$tessellated || !$tess) {
                continue;
            }
            $suffix = $variant === ProcModeShaderRegistry::BASE_VARIANT ? '' : '@' . $variant;
            foreach (array_keys($programs) as $program) {
                $twin = $program . $suffix;
                $add($twin . '#tess', function () use ($twin): void {
                    if (isset($this->shaderCache[$twin])) {
                        $this->tessShader($twin);
                    }
                });
            }
        }
        if ($this->warmSurfaceCutPrograms) {
            foreach ($this->surfaceCutVariants() as $variant) {
                $variantJobs($variant);
            }
        }
        // The depth prepass compiles its twins at the first opaque pass otherwise.
        // Frames draw base materials with the plain program (more lights than the uniforms
        // hold), the grid-less twin or the Lite program: each needs its own depth-only twin.
        $bases = [];
        foreach (array_keys($programs) as $program) {
            $bases[] = $program;
            if ($this->gridlessPossible()) {
                $bases[] = $program . '@' . ProcModeShaderRegistry::NOGRID_VARIANT;
            }
            if ($this->settings->shaderQuality === ShaderQuality::Lite && $this->activeShaderId() === 'default') {
                $bases[] = $program . '@' . ProcModeShaderRegistry::LITE_VARIANT;
            }
        }
        if ($this->settings->depthPrepass) {
            foreach ($bases as $program) {
                // $add leaves out one that is built already, except after a rebuild dropped it.
                $add($program . '#pz', function () use ($program): void {
                    if (isset($this->shaderCache[$program])) {
                        $this->depthOnlyShader($program);
                    }
                });
            }
        }
        if ($this->fadePrepassWanted()) {
            foreach ($bases as $program) {
                $add($program . '#pzf', function () use ($program): void {
                    if (isset($this->shaderCache[$program])) {
                        $this->depthOnlyShader($program, true);
                    }
                });
            }
        }
        if ($this->warmPointStarPrograms) {
            foreach ($this->mrtSupported() ? [false, true] : [false] as $starsMrt) {
                $id = 'sky_star_points' . ($starsMrt ? '_mrt' : '');
                if (!isset($this->shaderCache[$id]) && !isset($this->starPointsFailed[$id])) {
                    $add($id, function () use ($starsMrt): void {
                        $this->ensureStarPointsProgram($starsMrt);
                    });
                }
            }
        }
        if ($this->skinWarmWanted()) {
            // GPU skinning: the figure programs and the twins a frame base variant asks for.
            $add('default_skin', function (): void {
                $this->ensureSkinPrograms();
            });
            if ($this->mrtSupported() && $motion) {
                $add('default_skin_mrt_mv', function (): void {
                    if ($this->ensureSkinPrograms()) {
                        $this->ensureSkinMotionShader();
                    }
                });
            }
            // The cut-out shadow twin (hair cards): built from the shadow sources alone, so it has no grid-less or
            // Lite variant. Without it the first shadow pass with a cut-out caster compiled it inside the frame.
            $add('shadow_skin_cutout', function (): void {
                if ($this->ensureSkinPrograms()) {
                    $this->ensureSkinCutoutShadow();
                }
            });
            $skinBases = [];
            if ($this->gridlessPossible()) {
                $skinBases[] = ProcModeShaderRegistry::NOGRID_VARIANT;
            }
            if ($this->settings->shaderQuality === ShaderQuality::Lite && $this->activeShaderId() === 'default') {
                $skinBases[] = ProcModeShaderRegistry::LITE_VARIANT;
            }
            foreach ($skinBases as $variant) {
                $add('default_skin@' . $variant, function () use ($variant, $motion): void {
                    if ($this->ensureSkinPrograms()) {
                        $this->ensureSkinVariant($variant, $motion && $this->mrtSupported());
                    }
                });
            }
        }
        return $jobs;
    }

    /**
     * Whether the warm-up builds the GPU skinning programs: the backend can skin, and skinned meshes are
     * registered (or {@see setWarmSkinnedPrograms()} asked for them).
     */
    private function skinWarmWanted(): bool
    {
        return $this->skinningAvailable() && ($this->warmSkinnedPrograms ?? SkinnedMeshRegistry::any());
    }

    /**
     * Build the GPU skinning programs (`default_skin`, `default_skin_mrt`, `shadow_skin`, their grid-less and
     * motion twins) in {@see warmMaterialPrograms()} so the first frame that draws a figure compiles nothing.
     * null (default): only while skinned meshes are registered, which is the case when a game bakes its figures
     * before the loading screen; true for a game that registers them later, false to keep them out. Takes effect
     * with the next warm or frame.
     */
    public function setWarmSkinnedPrograms(?bool $on): void
    {
        $this->warmSkinnedPrograms = $on;
    }

    private ?bool $warmSkinnedPrograms = null;

    /**
     * Build the point star programs (see {@see SetSky::$starSize}) in {@see warmMaterialPrograms()}, so the
     * first sky with shaped stars compiles nothing. Off by default: the warm cannot know which sky a game
     * will set. Call it before the warm.
     */
    public function setWarmPointStarPrograms(bool $on): void
    {
        $this->warmPointStarPrograms = $on;
    }

    private bool $warmPointStarPrograms = false;

    /**
     * The programs a frame with a running surface cut can draw base materials with, in the
     * order chooseFrameBaseVariant() picks them, with the cut-out twins when a material needs them.
     *
     * @return list<string>
     */
    private function surfaceCutVariants(): array
    {
        if ($this->activeShaderId() !== 'default' || !ProcModeShaderRegistry::hasSurfaceHook()) {
            return [];
        }
        $lite = $this->settings->shaderQuality === ShaderQuality::Lite;
        $names = [];
        if ($this->builtGridSkip && $this->gridGateEnabled() && !$lite) {
            $names[] = ProcModeShaderRegistry::GRID_CUT_VARIANT;
        }
        if ($this->gridGateAllowed() && $this->gridlessPossible()) {
            $names[] = ProcModeShaderRegistry::NOGRID_CUT_VARIANT;
        } else {
            $names[] = $lite ? ProcModeShaderRegistry::LITE_CUT_VARIANT : ProcModeShaderRegistry::SURFACE_CUT_VARIANT;
        }
        foreach (MaterialRegistry::all() as $material) {
            if (self::needsCutout($material)) {
                foreach ($names as $name) {
                    $names[] = $name . self::CUTOUT_SUFFIX;
                }
                break;
            }
        }
        return $names;
    }

    /**
     * The faded opaque draws of the prepass, after the plain ones: the depth-only fade twin with the
     * frame's uniforms (its constants start empty), then back to the plain twin.
     *
     * @param list<array{0: DrawMesh|DrawMeshInstanced, 1: Material}> $draws
     */
    private function drawFadePrepass(array $draws): void
    {
        if ($this->sceneUniformInputs === null) {
            return;
        }
        [$frameState, $hasShadowMap, $dirLights] = $this->sceneUniformInputs;
        $this->fadePrepassMode = true;
        try {
            if (!$this->bindPipeline('prepass')) {
                return;
            }
            $this->uploadFrameUniforms($frameState);
            $this->uploadShadowUniforms($hasShadowMap, $dirLights);
            $this->uploadSnippetInputs();
            $this->uploadMotionUniforms();
            foreach ($draws as [$cmd, $material]) {
                if ($cmd instanceof DrawMesh) {
                    $this->drawMeshCommand($cmd->meshId, $material, $cmd->modelMatrix, $cmd->materialId, true, $cmd->prevModelMatrix, $cmd->params);
                } else {
                    $this->drawMeshInstancedCommand($cmd, $material);
                }
            }
        } finally {
            $this->fadePrepassMode = false;
        }
    }

    /** Longest synchronous program build in a frame that goes without a warning, in milliseconds. */
    private const float SLOW_PROGRAM_BUILD_MS = 500.0;

    /**
     * The first frame after a material change had to build programs itself: say how long it
     * took and how to move it behind a loading screen.
     */
    private function warnSlowProgramBuild(int $startNs): void
    {
        $ms = (hrtime(true) - $startNs) / 1e6;
        if ($ms < self::SLOW_PROGRAM_BUILD_MS) {
            return;
        }
        $message = sprintf(
            'material programs built inside a frame took %.1f s (%d programs compiled so far): '
            . 'drive warmMaterialPrograms() from the boot to keep the window responsive',
            $ms / 1000.0,
            count($this->compileTimings),
        );
        fwrite(STDERR, "[VioRenderer3D] {$message}\n");
        \PHPolygon\Log\Log::engine($message);
    }

    /** @var list<array{0: string, 1: float}> program id and compile time in milliseconds, in compile order */
    private array $compileTimings = [];

    /** Most compile timings kept: a long session that swaps settings does not grow the list without end. */
    private const int MAX_COMPILE_TIMINGS = 2000;

    private function noteCompile(string $id, int $ns): void
    {
        if (count($this->compileTimings) < self::MAX_COMPILE_TIMINGS) {
            $this->compileTimings[] = [$id, $ns / 1e6];
        }
    }

    /**
     * What each program took to compile (vio_shader, the transpile and the backend compile; a
     * cache hit shows as the short time it is), in compile order, for finding the programs that
     * dominate a boot. Tessellation twins are listed as `<program>#tess`.
     *
     * @return list<array{0: string, 1: float}> program id and milliseconds
     */
    public function shaderCompileTimings(): array
    {
        return $this->compileTimings;
    }

    /** Whether $material discards pixels: alpha cutoff, fur shells, dithered distance fade. */
    public static function needsCutout(Material $material): bool
    {
        return $material->alphaCutoff > 0.0 || $material->furLength > 0.0 || $material->fadeDistance[1] != 0.0;
    }

    /**
     * Whether the next draw of the sorted opaque list is of the same material and mesh as the one just drawn.
     *
     * @param array{0: string, 1: string, 2: DrawMesh|DrawMeshInstanced, 3: Material, 4: int}|null $next
     */
    private static function continuesRun(?array $next, string $materialId, string $meshId): bool
    {
        return $next !== null && $next[1] === $meshId && $next[0] === $materialId;
    }

    /** Whether a draw of $material may need another program than the one bound. */
    private function wantsVariantSwitch(Material $material): bool
    {
        return $this->variantsThisFrame || $this->profilesThisFrame || $this->sceneVariant !== $this->frameBaseVariant || self::needsCutout($material);
    }

    /**
     * Bind the program $material draws with, if it is not the bound one, and give it the
     * frame's inputs. $cull is the cull mode the caller draws with next (null: the bound one).
     *
     * @return bool true when a pipeline with the requested $cull was bound here; false without a request ($cull null
     *              binds the pipeline of the cull mode that was bound before, which is not what the caller draws with)
     */
    private function selectVariant(Material $material, string $materialId, ?int $cull = null): bool
    {
        // The program a material asks for does not change inside one pass of one frame: the loop that
        // opted in (PHPOLYGON_PERF_VARIANT_MEMO) decides it once per material, the compare with the bound
        // program, the compile fallback and the bind below stay as they were.
        if ($this->variantMemoOn) {
            $memoKey = $this->currentScenePass . "\0" . $materialId;
            $variant = $this->variantMemo[$memoKey] ??= $this->variantOf($material, $materialId);
        } else {
            $variant = $this->variantOf($material, $materialId);
        }
        if ($variant === $this->sceneVariant) {
            return false;
        }
        if (!$this->ensureVariantCompiled($variant)) {
            // A grid-less twin that does not compile falls back to the program with the grid
            // (not to plain PBR) before the last resort, the base program.
            $withGrid = self::withGrid($variant);
            if ($withGrid === $variant) {
                $withGrid = self::withoutGrid($variant);
            }
            $variant = $withGrid !== $variant && $this->ensureVariantCompiled($withGrid) ? $withGrid : ProcModeShaderRegistry::BASE_VARIANT;
            if ($variant === $this->sceneVariant) {
                return false;
            }
        }
        PerfProfiler::begin('render3d.submit.variant_switch');
        $this->sceneVariant = $variant;
        $bound = $this->bindPipeline($this->currentScenePass, cull: $cull ?? $this->currentSceneCull);
        $boundRequested = $bound && $cull !== null;
        if ($this->sceneUniformInputs === null) {
            PerfProfiler::end();
            return $boundRequested;
        }
        [$frameState, $hasShadowMap, $dirLights] = $this->sceneUniformInputs;
        if (!isset($this->variantUniformsUploaded[$variant])) {
            $this->variantUniformsUploaded[$variant] = true;
            $this->uploadFrameUniforms($frameState);
        }
        $this->uploadShadowUniforms($hasShadowMap, $dirLights);
        $this->uploadSsaoUniforms();
        $this->uploadSdfAoUniforms();
        $this->uploadSnippetInputs();
        $this->uploadMotionUniforms();
        PerfProfiler::end();

        return $boundRequested;
    }

    /** The program $material draws with in the running scene pass, before the compile fallback. */
    private function variantOf(Material $material, string $materialId): string
    {
        $variant = $material->grass
            ? ProcModeShaderRegistry::BASE_VARIANT
            : ProcModeShaderRegistry::variantOf(ProcModeRegistry::resolve($materialId));
        if ($variant === ProcModeShaderRegistry::BASE_VARIANT) {
            $variant = $this->frameBaseVariant;
            // Profiles in the opaque pass only: transparent draws go back to front and
            // would switch programs at almost every draw, for few pixels.
            if ($variant === ProcModeShaderRegistry::BASE_VARIANT && $this->profilesThisFrame && $this->currentScenePass === 'opaque') {
                $profile = ShaderProfiles::profileOf($materialId, $material);
                if ($profile !== null) {
                    $variant = self::PROFILE_PREFIX . $profile;
                }
            }
        } elseif ($this->gridlessFrame) {
            // A game's own program in a frame that fits the uniform lights: its twin without the grid.
            $variant .= self::NOGRID_SUFFIX;
        } elseif ($this->gridSuffixFrame) {
            // gridSkipMode(), more lights than the uniforms hold: a game's own program with the grid.
            $variant .= self::GRID_SUFFIX;
        }
        if (self::needsCutout($material)) {
            $variant .= self::CUTOUT_SUFFIX;
        }

        return $variant;
    }

    /** The program of $variant with the light grid: a `+nogrid` suffix dropped, a base twin turned back into the base program. */
    private static function withGrid(string $variant): string
    {
        $variant = str_replace(self::NOGRID_SUFFIX, '', $variant);
        foreach ([
            ProcModeShaderRegistry::NOGRID_CUT_VARIANT => ProcModeShaderRegistry::SURFACE_CUT_VARIANT,
            ProcModeShaderRegistry::NOGRID_VARIANT => ProcModeShaderRegistry::BASE_VARIANT,
        ] as $twin => $program) {
            if (str_starts_with($variant, $twin)) {
                return $program . substr($variant, strlen($twin));
            }
        }
        return $variant;
    }

    /** The plain program of a `+grid` program or a `tier:grid` base, for when the program with the grid does not compile (gridSkipMode()). */
    private static function withoutGrid(string $variant): string
    {
        $variant = str_replace(self::GRID_SUFFIX, '', $variant);
        foreach ([
            ProcModeShaderRegistry::GRID_CUT_VARIANT => ProcModeShaderRegistry::SURFACE_CUT_VARIANT,
            ProcModeShaderRegistry::GRID_VARIANT => ProcModeShaderRegistry::BASE_VARIANT,
        ] as $twin => $program) {
            if (str_starts_with($variant, $twin)) {
                return $program . substr($variant, strlen($twin));
            }
        }
        return $variant;
    }

    private function loadShader(string $relativeFile): string
    {
        $path = self::SHADER_DIR . $relativeFile;
        $source = @file_get_contents($path);
        if ($source === false) {
            throw new \RuntimeException("VioRenderer3D: Failed to read shader source '{$relativeFile}' (path={$path})");
        }
        return $source;
    }

    private function compileShader(string $id, string $vertSrc, string $fragSrc, int $viewCount = 0): void
    {
        // VIO_SHADER_GLSL_RAW = OpenGL passthrough only. On Metal/Vulkan, vio
        // must transpile GLSL → SPIR-V → MSL, which is what VIO_SHADER_GLSL
        // selects. Without this branch, pipeline creation silently fails on
        // Metal and the screen stays at the layer's default (white).
        $format = $this->conventions()->shaderSourceFormat();

        $compileStart = hrtime(true);
        $config = [
            'vertex' => $this->conventions()->shaderSource($vertSrc),
            'fragment' => $fragSrc,
            'format' => $format,
        ];
        if ($viewCount > 0) {
            // A multiview program: every draw runs once per view (VIO_FEATURE_MULTIVIEW).
            $config['view_count'] = $viewCount;
        }
        $shader = vio_shader($this->ctx, $config);
        FrameSpikeRecorder::note(FrameSpikeRecorder::NOTE_SHADER, 1, hrtime(true) - $compileStart);
        $this->noteCompile($id, hrtime(true) - $compileStart);

        if ($shader === false) {
            throw new \RuntimeException("VioRenderer3D: Failed to compile shader '{$id}' (format={$format})");
        }

        $this->shaderCache[$id] = $shader;
        $this->programSources[$id] = [$vertSrc, $fragSrc];
        $this->warmProgress?->compiled($id);
    }

    /** @var array<string, array{0: string, 1: string}> vertex and fragment source of each compiled program */
    private array $programSources = [];

    /** @var array<string, true> depth-only twins that did not compile */
    private array $depthTwinFailed = [];

    /**
     * The depth-only twin of a program for the depth prepass (shader plan 9.1): the
     * same vertex source, so the depth matches the shading pass under LEQUAL, and the
     * fragment stage compiled with PHPOLYGON_DEPTH_ONLY so it returns at once. Null
     * when the program's sources are unknown or the twin does not compile; a failure
     * is logged once and not tried again until the program is rebuilt.
     */
    private function depthOnlyShader(string $id, bool $fade = false): ?\VioShader
    {
        $twin = $id . ($fade ? '#pzf' : '#pz');
        if (!isset($this->shaderCache[$twin])) {
            $src = $this->programSources[$id] ?? null;
            if ($src === null || isset($this->depthTwinFailed[$twin])) {
                return null;
            }
            try {
                $fragment = $fade ? self::withDefine($src[1], 'PHPOLYGON_DEPTH_FADE') : $src[1];
                $this->compileShader($twin, $src[0], self::withDefine($fragment, 'PHPOLYGON_DEPTH_ONLY'));
            } catch (\RuntimeException $e) {
                $this->depthTwinFailed[$twin] = true;
                \PHPolygon\Log\Log::engine("depth prepass twin unavailable for '{$id}': {$e->getMessage()}");
                return null;
            }
        }
        return $this->shaderCache[$twin];
    }

    /**
     * Pipelines are created lazily during play, which on D3D12 and Vulkan
     * compiles the PSO: a hitch the frame recorder has to be able to name.
     *
     * @param array<string, mixed> $desc
     */
    private function createPipeline(array $desc): \VioPipeline|false
    {
        // A scene program without its twin: nothing is drawn in this pass with it.
        if (array_key_exists('shader', $desc) && $desc['shader'] === null) {
            return false;
        }
        $start = hrtime(true);
        $pipeline = vio_pipeline($this->ctx, $desc);
        FrameSpikeRecorder::note(FrameSpikeRecorder::NOTE_PIPELINE, 1, hrtime(true) - $start);
        return $pipeline;
    }

    /**
     * Resolve the shader id for the current frame. A game overrides the shader
     * globally via Shader::use('id'); if that id isn't a built-in, look it up in
     * the ShaderRegistry and compile it lazily (its GLSL is transpiled to the
     * backend at runtime, like the built-ins). Falls back to 'default' if the
     * shader is unknown or fails to compile, so an override never blanks the
     * screen.
     */
    private function activeShaderId(): string
    {
        $id = $this->shaderOverride ?? 'default';
        if ($id === 'default') {
            return 'default';
        }
        $this->ensureShaderCompiled($id);
        return isset($this->shaderCache[$id]) ? $id : 'default';
    }

    /** Lazily compile a registered custom shader into the shader cache. */
    private function ensureShaderCompiled(string $id): void
    {
        if (isset($this->shaderCache[$id])) {
            return;
        }
        $def = ShaderRegistry::get($id);
        if ($def === null) {
            return;
        }
        $vert = @file_get_contents($def->vertexPath);
        $frag = @file_get_contents($def->fragmentPath);
        if ($vert === false || $frag === false) {
            return;
        }
        try {
            $this->compileShader($id, $vert, $frag);
        } catch (\Throwable) {
            // Leave it uncompiled — activeShaderId() then falls back to 'default'.
        }
    }

    // ----------------------------------------------------------------
    // Pipeline management
    // ----------------------------------------------------------------

    /**
     * Bind the scene-geometry pipeline for $pass: 'opaque', 'transparent', or —
     * MRT path only — 'transparent_water' (transparent that also writes the
     * G-buffer attachment, for surfaces the SSR pass should reflect off).
     *
     * Only the opaque pass writes depth. Transparent passes test against the
     * opaque depth but never write it: a pane that wrote depth would hide every
     * transparent surface drawn after it (water behind glass, the far face of
     * a glass box, a submerged pane under water), so the image would depend on
     * draw order and on the triangle order inside one mesh.
     *
     * $cull selects a culled variant (VIO_CULL_FRONT / VIO_CULL_BACK) – the
     * transparent pass draws a closed mesh's far faces before its near faces.
     */
    private function bindPipeline(string $pass, bool $storageInstances = false, int $cull = VIO_CULL_NONE, bool $keepDrawState = false, bool $skinned = false): bool
    {
        // A skinned draw is a storage-instance draw of the 'default_skin' programs (VioSkinnedDraws).
        $storageInstances = $storageInstances || $skinned;
        $shaderId = $skinned ? 'default_skin' : ($storageInstances ? 'default_storage' : $this->activeShaderId());
        $variantSuffix = $this->sceneVariant === ProcModeShaderRegistry::BASE_VARIANT ? '' : '@' . $this->sceneVariant;
        $hdr = $this->sceneTargetIsHdr();
        $mrt = $this->mrtThisFrame;
        $mv = $mrt && $this->motionThisFrame;
        // Cache LDR, HDR and MRT pipeline variants under distinct keys: on D3D12
        // the PSO RTV formats (R8 vs FP16, 1 vs 4 vs 6 attachments) are baked in
        // and must match the bound target.
        $key = $pass . ':' . $shaderId . $variantSuffix . ($mrt ? ':mrt' . ($mv ? ':mv' : '') : ($hdr ? ':hdr' : ''));
        // A frame with a reactive opaque material: every opaque draw writes the
        // reactive attachment (0 for the others, as cleared), so a surface drawn
        // in front of a reactive one also takes its mask away - in any order.
        $reactiveOpaque = $mv && $pass === 'opaque' && $this->reactiveOpaqueThisFrame;
        if ($reactiveOpaque) {
            $key .= ':rx';
        }
        if ($cull !== VIO_CULL_NONE) {
            $key .= ':cull' . $cull;
        }
        if ($pass === 'opaque' && $this->prepassThisFrame) {
            $key .= ':pz';
        }
        if ($pass === 'prepass' && $this->fadePrepassMode) {
            $key .= ':pzf';
        }
        $meshlets = $this->meshletMode && !$storageInstances;
        if ($meshlets) {
            $key .= ':ms';
        }
        $tess = $this->tessMode && !$storageInstances && !$meshlets;
        if ($tess) {
            $key .= ':tess';
        }

        if (!isset($this->pipelineCache[$key])) {
            $shader = null;
            if ($mrt) {
                // mrtEnabledThisFrame() guarantees the 'default' shader is active
                // and its MRT twin compiled. Attachments 0-2 are colour (alpha
                // blend on the transparent pass), attachment 3 is DATA: never
                // blended, and written only by opaque geometry (+ water for SSR).
                // With motion, attachment 4 (vectors) is written by opaque
                // geometry only and attachment 5 (reactive) by transparent
                // geometry, additively, and by opaque geometry in ':rx' frames.
                $program = ($skinned ? 'default_skin_mrt' : ($storageInstances ? 'default_storage_mrt' : 'default_mrt')) . ($mv ? '_mv' : '') . $variantSuffix;
                $cfg = [
                    'shader' => $tess ? $this->tessShader($program) : $this->sceneShader($program, $pass, $meshlets),
                    'depth_test' => true,
                    'depth_write' => $pass === 'opaque' || $pass === 'prepass',
                    'cull_mode' => $cull,
                    'blend' => ($pass === 'opaque' || $pass === 'prepass') ? VIO_BLEND_NONE : VIO_BLEND_ALPHA,
                    'attachments' => self::mrtFormats($mv),
                ];
                if ($pass === 'prepass') {
                    // Depth prepass (shader plan 9.1): the program's depth-only twin, no colour.
                    $cfg['attachment_blend'] = array_fill(0, $mv ? 6 : 4, VIO_BLEND_NONE);
                    $cfg['attachment_color_mask'] = array_fill(0, $mv ? 6 : 4, 0);
                } elseif ($pass !== 'opaque') {
                    $cfg['attachment_blend'] = [VIO_BLEND_ALPHA, VIO_BLEND_ALPHA, VIO_BLEND_ALPHA, VIO_BLEND_NONE];
                    $cfg['attachment_color_mask'] = [
                        VIO_COLOR_RGBA, VIO_COLOR_RGBA, VIO_COLOR_RGBA,
                        $pass === 'transparent_water' ? VIO_COLOR_RGBA : 0,
                    ];
                    if ($mv) {
                        $cfg['attachment_blend'][] = VIO_BLEND_NONE;
                        $cfg['attachment_blend'][] = VIO_BLEND_ADDITIVE;
                        $cfg['attachment_color_mask'][] = 0;
                        $cfg['attachment_color_mask'][] = VIO_COLOR_RGBA;
                    }
                } elseif ($mv) {
                    $cfg['attachment_blend'] = array_fill(0, 6, VIO_BLEND_NONE);
                    $cfg['attachment_color_mask'] = [
                        VIO_COLOR_RGBA, VIO_COLOR_RGBA, VIO_COLOR_RGBA, VIO_COLOR_RGBA, VIO_COLOR_RGBA,
                        $reactiveOpaque ? VIO_COLOR_RGBA : 0,
                    ];
                }
                if ($pass === 'opaque' && $this->prepassThisFrame) {
                    $cfg['depth_func'] = VIO_DEPTH_LEQUAL;
                }
                if ($tess) {
                    $cfg['topology'] = VIO_PATCHES;
                    $cfg['patch_vertices'] = 3;
                }
                $shader = $cfg['shader'];
                $pipeline = $this->createPipeline($cfg);
            } else {
                $programId = isset($this->shaderCache[$shaderId . $variantSuffix]) ? $shaderId . $variantSuffix : 'default';
                $shader = $tess ? $this->tessShader($programId) : $this->sceneShader($programId, $pass, $meshlets);

                $pipeline = $this->createPipeline([
                    'shader' => $shader,
                    'depth_test' => true,
                    'depth_write' => $pass === 'opaque' || $pass === 'prepass',
                    'cull_mode' => $cull,
                    'blend' => ($pass === 'opaque' || $pass === 'prepass') ? VIO_BLEND_NONE : VIO_BLEND_ALPHA,
                    // FP16 scene target → PSO RTVFormats[0] = R16G16B16A16_FLOAT so
                    // the draw isn't dropped with "render target format does not
                    // match". No-op on backends that derive format from the target.
                    'hdr' => $hdr,
                ] + ($pass === 'prepass' ? ['color_mask' => 0] : [])
                  + ($pass === 'opaque' && $this->prepassThisFrame ? ['depth_func' => VIO_DEPTH_LEQUAL] : [])
                  + ($tess ? ['topology' => VIO_PATCHES, 'patch_vertices' => 3] : []));
            }

            if ($pipeline === false) {
                return false;
            }

            $this->pipelineCache[$key] = $pipeline;
            if ($shader !== null) {
                $this->pipelineShaders ??= new \WeakMap();
                $this->pipelineShaders[$pipeline] = $shader;
            }
        }

        vio_bind_pipeline($this->ctx, $this->pipelineCache[$key]);
        $this->boundSceneShader = $this->pipelineShaders[$this->pipelineCache[$key]] ?? null;
        if ($this->profiling) {
            PerfProfiler::record('render3d.count.bind.' . $pass, 0);
        }
        if (!$storageInstances) {
            $this->currentScenePass = $pass;
            $this->currentSceneCull = $cull;
        }

        // A pipeline bind may switch the bound shader object (its own cbuffer),
        // and the new pipeline starts a fresh draw run — invalidate the per-draw
        // material/mesh dedup trackers so the first draw after the bind always
        // re-uploads its material uniforms + AABB. $keepDrawState: the caller
        // only switches the cull variant of the same pass and shader, whose
        // cbuffer keeps what the previous draw uploaded.
        if (!$keepDrawState) {
            $this->resetDrawStateCache();
        }
        return true;
    }

    /**
     * The shader of a scene program for $pass: its depth-only twin in the prepass,
     * its meshlet twin (task + mesh stage) on the mesh-shader path. Null when the
     * meshlet twin does not compile (the meshlet path then stays off) or the fade
     * twin does not (faded draws then stay out of the prepass).
     */
    private function sceneShader(string $program, string $pass, bool $meshlets): ?\VioShader
    {
        if ($meshlets) {
            return $this->meshletShader($program, $pass === 'prepass');
        }
        if ($pass === 'prepass') {
            // The full program stands in for a missing twin, except for faded draws: it discards
            // nothing, so it would write depth where the shading pass leaves the pixel open.
            $twin = $this->depthOnlyShader($program, $this->fadePrepassMode);
            if ($twin !== null || $this->fadePrepassMode) {
                return $twin;
            }
        }
        return $this->shaderCache[$program];
    }

    /**
     * Forget which material/mesh uniforms are resident in the bound cbuffer, so
     * the next drawMeshCommand re-applies them unconditionally. Call at pass
     * boundaries / pipeline binds (done in bindPipeline).
     */
    private function resetDrawStateCache(): void
    {
        $this->residentStatic = null;
        $this->residentDynamic = null;
        $this->lastMaterialId = null;
        $this->lastMeshId = null;
        $this->lastUseInstancing = null;
        $this->lastHasAlbedoTexture = null;
        $this->lastHasNormalTexture = null;
        $this->lastMapState = [];
        $this->lastAlbedoSlot = null;
        $this->lastGbufferWrite = null;
        $this->lastHasPrev = null;
        $this->lastDrawParams = null;
        $this->boundTexturesFor = null;
    }

    // ----------------------------------------------------------------
    // CPU submit: kill switches, profiling and what each program already holds
    // ----------------------------------------------------------------

    /*
     * php-vio keeps uniforms (sampler units included) per shader object, and texture /
     * storage-buffer binds per context. So a program that got a frame's values for a view
     * keeps them across program switches, while the binds are issued again every time.
     * Each of the switches below is on unless its variable is 0.
     */

    /** PHPOLYGON_PERF_UNIFORM_CACHE: light preparation once per view, frame uniforms once per program and view. */
    private bool $perfUniformCache = true;
    /** PHPOLYGON_PERF_PROGRAM_CACHE: the same for storage / skinned draws and the shadow, AO, snippet and motion blocks. */
    private bool $perfProgramCache = true;
    /** PHPOLYGON_PERF_TEXTURE_SKIP: single meshes keep the textures of a run of one material, like instanced ones. */
    private bool $perfTextureSkip = true;
    /** PHPOLYGON_PERF_POINT_REACH: point shadow cubes are signed per instance in reach, the single cube is reused too. */
    private bool $perfPointReach = true;
    /** PHPOLYGON_PERF_RUN_HOIST: the draws after a run's first skip what the run already decided (variant, tessellation, rate, mesh, material, textures). */
    private bool $perfRunHoist = true;
    /** PHPOLYGON_PERF_LEAN_DRAW: the short body of a single mesh in a run reuses one uniform array instead of building one per draw. */
    private bool $perfLeanDraw = true;
    /** PHPOLYGON_PERF_VARIANT_MEMO: the program a material draws with is decided once per material and pass in a frame. */
    private bool $perfVariantMemo = true;
    /** PHPOLYGON_PERF_NORMAL_MATRIX: the normal matrix of a single draw without the whole inverse Mat4 (same bits). */
    private bool $perfNormalMatrix = true;
    /** The per-material answers of the opaque sort are kept between frames ({@see OpaqueDrawOrderCache}). */
    private bool $perfOrderCache = true;
    private OpaqueDrawOrderCache $opaqueOrderCache;
    /** PHPOLYGON_PERF_SHADOW_MEMO: the shadow collectors read each material once per frame. */
    private bool $perfShadowMemo = true;
    /** PHPOLYGON_PERF_POINT_FRAME: point shadow tokens kept across frames, moving-caster scan over movers only, batch reach keys by identity. */
    private bool $perfPointFrame = true;
    /** PHPOLYGON_PERF_BINDLESS_RUNS: with bindless materials a run of one material keeps its textures (the albedo slot is a uniform, deduped by key) like without the table. */
    private bool $perfBindlessRuns = true;
    /** PHPOLYGON_PERF_MESHLET_HOIST: the mesh-shader path decides eligibility once per command and frame, keeps the textures of a run, hashes a static batch's bytes once and binds a mesh's buffers once per run. */
    private bool $perfMeshletHoist = true;
    /** PerfProfiler::isActive(), read once per frame: no clock is read per draw while off. */
    private bool $profiling = false;
    /** The main opaque loop is running with the profiler on: its steps are timed and counted inline. */
    private bool $stepsOn = false;
    /**
     * Nanoseconds per step of the opaque draw loop, indexed by the STEP_* constants (profiling only).
     *
     * @var array<int, int>
     */
    private array $stepNs = [0, 0, 0, 0, 0, 0];
    /** @var array<int, string> section name suffix per STEP_* */
    private const array STEP_NAMES = ['variant', 'matrix', 'perdraw', 'material', 'texture', 'mesh'];
    private const int STEP_VARIANT = 0;
    private const int STEP_MATRIX = 1;
    private const int STEP_PERDRAW = 2;
    private const int STEP_MATERIAL = 3;
    private const int STEP_TEXTURE = 4;
    private const int STEP_MESH = 5;
    /**
     * Counters of the opaque draw loop (profiling only): matrix memo hits / misses, runs, and draws per kind.
     *
     * @var array<string, int>
     */
    private array $drawCounts = ['matrix_hit' => 0, 'matrix_miss' => 0, 'runs' => 0, 'mesh_full' => 0, 'mesh_lean' => 0, 'instanced_full' => 0, 'instanced_lean' => 0, 'meshlet' => 0, 'run_guard_fail' => 0];
    /** @var array{u_model: array<float>, u_normal_matrix: array<float>} the per-draw uniforms of the short body, rewritten in place */
    private array $leanPerDraw = ['u_model' => [], 'u_normal_matrix' => []];
    /** @var array<string, string> variant a material draws with, keyed "scene pass NUL material id", for the loop that opted in */
    private array $variantMemo = [];
    private bool $variantMemoOn = false;
    private ?Shadow\ShadowMaterialMemo $shadowMaterials = null;
    private ?Shadow\PointShadowTokenCache $pointTokenCache = null;
    /** Counts the rebuilds of the point casters' records: a different value means a caster was added, removed or moved. */
    private int $pointCasterGeneration = 0;
    /** Lights of the multi-cube pass whose tokens came from {@see Shadow\PointShadowTokenCache} in this frame. */
    private int $pointTokenHits = 0;
    /** @var list<string> the distinct mesh ids of the point casters' records */
    private array $pointRecordMeshIds = [];
    /** @var list<array{0: string, 1: Mat4, 2: bool, 3: float}> the records that can move their own shadow (sway, dapple): mesh id, matrix, sways, dapple */
    private array $pointMovingRecords = [];
    /** Time inside the native draw calls of the running scene pass (profiling only). */
    private int $nativeNs = 0;
    /** Bumped at every frame start and whenever the view of the scene passes changes (mirrors). */
    private int $uniformEpoch = 0;
    private ?\VioShader $boundSceneShader = null;
    /** @var \WeakMap<\VioPipeline, \VioShader>|null */
    private ?\WeakMap $pipelineShaders = null;
    /** @var \WeakMap<\VioShader, array<string, string>>|null program => block => stamp it was uploaded with */
    private ?\WeakMap $programUploads = null;
    /** @var array{0: int, 1: list<AddPointLight>}|null epoch, point lights nearest first */
    private ?array $sortedPointLights = null;
    /** The epoch whose lights the light grid buffers were last built or confirmed for. */
    private int $lightGridEpoch = -1;

    private function beginSubmitFrame(): void
    {
        $this->profiling = PerfProfiler::isActive();
        $this->perfUniformCache = getenv('PHPOLYGON_PERF_UNIFORM_CACHE') !== '0';
        $this->perfProgramCache = getenv('PHPOLYGON_PERF_PROGRAM_CACHE') !== '0';
        $this->perfTextureSkip = getenv('PHPOLYGON_PERF_TEXTURE_SKIP') !== '0';
        $this->perfPointReach = getenv('PHPOLYGON_PERF_POINT_REACH') !== '0';
        $this->perfRunHoist = getenv('PHPOLYGON_PERF_RUN_HOIST') !== '0';
        $this->perfLeanDraw = getenv('PHPOLYGON_PERF_LEAN_DRAW') !== '0';
        $this->perfVariantMemo = getenv('PHPOLYGON_PERF_VARIANT_MEMO') !== '0';
        $this->perfNormalMatrix = getenv('PHPOLYGON_PERF_NORMAL_MATRIX') !== '0';
        $this->perfOrderCache = getenv('PHPOLYGON_PERF_ORDER_CACHE') !== '0';
        $this->opaqueOrderCache ??= new OpaqueDrawOrderCache();
        $this->perfShadowMemo = getenv('PHPOLYGON_PERF_SHADOW_MEMO') !== '0';
        $this->perfPointFrame = getenv('PHPOLYGON_PERF_POINT_FRAME') !== '0';
        $this->perfBindlessRuns = getenv('PHPOLYGON_PERF_BINDLESS_RUNS') !== '0';
        $this->perfMeshletHoist = getenv('PHPOLYGON_PERF_MESHLET_HOIST') !== '0';
        $this->shadowMaterials ??= new Shadow\ShadowMaterialMemo();
        $this->shadowMaterials->beginFrame();
        $this->pointShadowReach?->beginFrame();
        $this->uniformEpoch++;
    }

    /*
     * The steps of the opaque loop are timed and counted inline, `if ($this->stepsOn)` around each clock read and
     * counter: a helper call per step would cost more than the step on the short bodies even with the profiler off.
     */

    /** Open the step accounting of the main opaque loop. */
    private function beginOpaqueSteps(): void
    {
        $this->stepsOn = $this->profiling;
        if ($this->stepsOn) {
            $this->stepNs = [0, 0, 0, 0, 0, 0];
            $this->drawCounts = array_fill_keys(array_keys($this->drawCounts), 0);
        }
    }

    /**
     * Close it: one section per step (`render3d.submit.opaque.step.<name>`, total time) and one count
     * per event (`render3d.count.opaque.<name>`, 1 ms per item like the other counts). The clock reads
     * themselves cost a little, so the steps do not add up to the loop's own time.
     */
    private function endOpaqueSteps(): void
    {
        if (!$this->stepsOn) {
            return;
        }
        $this->stepsOn = false;
        foreach (self::STEP_NAMES as $i => $name) {
            PerfProfiler::record('render3d.submit.opaque.step.' . $name, $this->stepNs[$i]);
        }
        foreach ($this->drawCounts as $name => $n) {
            PerfProfiler::record('render3d.count.opaque.' . $name, $n * 1_000_000);
        }
    }

    /**
     * Record what the opaque pass timed about itself (profiling only): the parts it is made of
     * (`render3d.submit.opaque.part.<name>`), the meshlet path's steps and counts, and two residuals. `unaccounted` is
     * what the older sections do not explain (total - sort - step accumulators - native draws): the time the prepass,
     * the pass setup and the meshlet runs took. `unaccounted_parts` is what the parts themselves miss (clock reads).
     */
    private function recordOpaqueParts(int $totalNs, int $headNs): void
    {
        $partsNs = $headNs;
        foreach ($this->opaquePartNs as $name => $ns) {
            PerfProfiler::record('render3d.submit.opaque.part.' . $name, $ns);
            if ($name !== 'meshlet_prepass') {
                $partsNs += $ns;
            }
        }
        foreach (self::MS_STEP_NAMES as $i => $name) {
            PerfProfiler::record('render3d.submit.opaque.step.meshlet.' . $name, $this->meshletNs[$i]);
        }
        foreach ($this->meshletCounts as $name => $n) {
            PerfProfiler::record('render3d.count.opaque.meshlet_' . $name, $n * 1_000_000);
        }
        PerfProfiler::record('render3d.submit.opaque.unaccounted', max(0, $totalNs - $headNs - array_sum($this->stepNs) - $this->nativeNs));
        PerfProfiler::record('render3d.submit.opaque.unaccounted_parts', max(0, $totalNs - $partsNs));
    }

    /** What an upload to the bound program depends on: the view of this frame and the variant's clock. */
    private function uniformStamp(): string
    {
        return $this->uniformEpoch . ':' . $this->sceneVariant;
    }

    private function programHolds(string $block): bool
    {
        $shader = $this->boundSceneShader;

        return $shader !== null && ($this->programUploads[$shader][$block] ?? null) === $this->uniformStamp();
    }

    private function markProgram(string $block): void
    {
        $shader = $this->boundSceneShader;
        if ($shader === null) {
            return;
        }
        $this->programUploads ??= new \WeakMap();
        $blocks = $this->programUploads[$shader] ?? [];
        $blocks[$block] = $this->uniformStamp();
        // The snippet parameters go on top of the frame uniforms: rewritten after those.
        if ($block === 'frame') {
            unset($blocks['snippet']);
        }
        $this->programUploads[$shader] = $blocks;
    }

    // ----------------------------------------------------------------
    // MRT scene path (docs/rfcs/mrt-gbuffer.md)
    // ----------------------------------------------------------------

    /**
     * The four colour attachments of the MRT scene target: sun light, local
     * light, AO-modulated ambient, G-buffer (mesh3d.frag with PHPOLYGON_MRT).
     * All FP16: the lighting is linear HDR and the G-buffer needs the depth
     * precision (same format the forward G-buffer target used).
     *
     * @return list<int>
     */
    private static function mrtFormats(bool $motion = false): array
    {
        $formats = [VIO_FORMAT_RGBA16F, VIO_FORMAT_RGBA16F, VIO_FORMAT_RGBA16F, VIO_FORMAT_RGBA16F];
        if ($motion) {
            // MOTION_ATTACHMENT (RG16F vectors) + REACTIVE_ATTACHMENT (R8).
            $formats[] = (int) constant('VIO_FORMAT_RG16F');
            $formats[] = (int) constant('VIO_FORMAT_R8');
        }
        return $formats;
    }

    /**
     * Blend / write mask arrays of a pipeline that only touches the MRT lighting
     * attachment 1 (sky, skybox), padded for the motion attachments, which such
     * a pass leaves at their cleared value (no motion of its own; the resolve
     * reconstructs the sky's from the depth).
     *
     * @return array{attachments: list<int>, attachment_blend: list<int>, attachment_color_mask: list<int>}
     */
    private function localOnlyMrtConfig(int $blend): array
    {
        $mv = $this->motionThisFrame;
        $count = $mv ? 6 : 4;
        $blends = array_fill(0, $count, VIO_BLEND_NONE);
        $blends[1] = $blend;
        $masks = array_fill(0, $count, 0);
        $masks[1] = VIO_COLOR_RGBA;
        return [
            'attachments' => self::mrtFormats($mv),
            'attachment_blend' => $blends,
            'attachment_color_mask' => $masks,
        ];
    }

    /**
     * Whether this backend / php-vio build can run the MRT scene path at all
     * (probed once): VIO_FEATURE_MRT plus the per-attachment blend / write mask
     * the transparent pass relies on (php-vio ≥ 2.11). PHPOLYGON_VIO_MRT=0
     * forces the forward path; =1 skips the version gate (a build that has the
     * feature under an older version string).
     */
    private function mrtSupported(): bool
    {
        if ($this->mrtSupported !== null) {
            return $this->mrtSupported;
        }
        $env = getenv('PHPOLYGON_VIO_MRT');
        if ($env === '0') {
            return $this->mrtSupported = false;
        }
        if (!defined('VIO_FEATURE_MRT') || !vio_supports_feature($this->ctx, VIO_FEATURE_MRT)) {
            return $this->mrtSupported = false;
        }
        if ($env !== '1' && version_compare((string) phpversion('vio'), '2.11.0', '<')) {
            return $this->mrtSupported = false;
        }
        return $this->mrtSupported = true;
    }

    /**
     * MRT this frame: the backend supports it, the frame actually needs the
     * G-buffer (otherwise one attachment is strictly cheaper than four), the
     * built-in shader is active (a game shader override has no MRT outputs), the
     * MRT shaders compiled, and the scene target is single-sampled (the MRT
     * target is not multisampled, so MSAA geometry edges would be lost).
     */
    private function mrtEnabledThisFrame(bool $temporal = false): bool
    {
        if (!$this->mrtSupported() || !($temporal || $this->gbufferNeededThisFrame())) {
            return false;
        }
        if ($this->activeShaderId() !== 'default'
            || !isset($this->shaderCache['default_mrt'], $this->shaderCache['composite'])
            || ($temporal && !isset($this->shaderCache['default_mrt_mv']))
            || $this->screenQuad === null) {
            return false;
        }
        if ($this->offscreenActive && $this->offscreenTarget !== null && $this->offscreenTarget->samples() > 1) {
            return false;
        }
        return true;
    }

    /** True when the MRT path was taken this frame (test / diagnostic hook). */
    public function mrtActive(): bool
    {
        return $this->mrtThisFrame;
    }

    /** (Re)allocate the MRT scene target at the scene viewport size. */
    private function ensureMrtTarget(int $w, int $h, bool $motion = false): void
    {
        $w = max(1, $w);
        $h = max(1, $h);
        if ($this->mrtTarget !== null && $this->mrtWidth === $w && $this->mrtHeight === $h
            && $this->mrtTargetHasMotion === $motion) {
            return;
        }
        $this->mrtTarget = vio_render_target($this->ctx, [
            'width' => $w,
            'height' => $h,
            'attachments' => self::mrtFormats($motion),
        ]) ?: null;
        $this->mrtWidth = $w;
        $this->mrtHeight = $h;
        $this->mrtTargetHasMotion = $motion;
    }

    /** Attachment 3 of the MRT target — the G-buffer the AO / SSR passes read. */
    private function mrtGbufferTexture(): ?VioTexture
    {
        if ($this->mrtTarget === null) {
            return null;
        }
        return vio_render_target_texture($this->mrtTarget, 3);
    }

    /**
     * Bind the target the finished scene belongs in: the legacy HDR target, the
     * render-scale / AA offscreen target, renderToImage()'s external target, or
     * (nothing to bind) the swapchain. The forward path binds it before the sky;
     * the MRT path binds it for the composite.
     */
    private function bindSceneTarget(?VioRenderTarget $hdrTarget): void
    {
        if ($hdrTarget !== null) {
            vio_bind_render_target($this->ctx, $hdrTarget);
            vio_clear($this->ctx, 0, 0, 0, 1);
        } elseif ($this->offscreenActive && $this->offscreenTarget !== null) {
            // The shadow pass unbinds its own target; restore the Phase 1.5
            // offscreen target for the main scene draws.
            $this->offscreenTarget->bindForDraw();
        } elseif ($this->externalSceneTarget !== null) {
            // renderToImage(): the shadow / SSAO / env-cube passes above left the
            // swapchain bound — the scene belongs in the caller's target.
            vio_bind_render_target($this->ctx, $this->externalSceneTarget);
        }
    }

    /**
     * SSAO (occlusion + blur) and SDF-AO from the G-buffer attachment of the MRT
     * target, after the geometry passes. Same passes as the forward path minus
     * the G-buffer geometry pass. Sets ssaoActiveThisFrame / sdfAoActiveThisFrame
     * for compositeMrt().
     *
     * @param array{dirLights: list<SetDirectionalLight>, ftAoRadius: float, ...} $frameState
     */
    private function renderAoFromMrt(array $frameState): void
    {
        $this->ssaoActiveThisFrame = false;
        $this->sdfAoActiveThisFrame = false;
        $gbufferTex = $this->mrtGbufferTexture();
        if ($gbufferTex === null) {
            return;
        }
        if ($this->ssaoEnabledThisFrame()) {
            $this->ensureSsaoTargets(false);
            $ssao = $this->ssaoTarget;
            $blur = $this->ssaoBlurTarget;
            if ($ssao !== null && $blur !== null) {
                $halfW = max(1, (int) (max(1, $this->gbufferWidth) / 2));
                $halfH = max(1, (int) (max(1, $this->gbufferHeight) / 2));
                $this->renderSsaoOcclusion($gbufferTex, $ssao, $blur, $halfW, $halfH);
            }
        }
        $this->renderSdfAoPass($frameState, $gbufferTex);
    }

    private bool $patternFiltering = false;
    /** SetGrime of this frame. */
    private float $grimeAmount = 0.0;

    /** The latest SetSkyColors (sticky); null = the renderer's fixed day colours. */
    private ?Command\SetSkyColors $skyColors = null;

    /** PHPOLYGON_SURFACE_VARIATION=0, read once. */
    private static ?bool $surfaceVariationEnvOff = null;

    /**
     * Fade procedural surface and normal patterns out where one of their cycles covers less than about a pixel
     * (derivative based), instead of letting them alias into stair steps and moire at a distance. Off by default
     * (frames stay as they were); a game that wants it turns it on once.
     */
    public function setPatternFiltering(bool $on): void
    {
        $this->patternFiltering = $on;
    }

    /** SetLightFalloff: inverse-square point and spot lights this frame. */
    private bool $physicalLightFalloff = false;
    /** SetSkyAmbient of this frame: the ambient follows the sky colours. */
    private ?Command\SetSkyAmbient $skyAmbient = null;
    /** Spherical harmonics of the sky cube, read back when the cube is drawn (SetSkyAmbient::$fromCubemap). */
    private ?SphericalHarmonics $skySh = null;

    private function readSkySh(\VioRenderTarget $rt): void
    {
        $faces = [];
        for ($f = 0; $f < 6; $f++) {
            $px = vio_read_render_target($rt, $f);
            if (!is_string($px)) {
                return;
            }
            $faces[] = $px;
        }
        $this->skySh = SphericalHarmonics::fromCubeFaces($faces, VioEnvironmentCubemap::FACE_SIZE, 8, $this->conventions()->flipRenderTargetClipY());
    }

    /** The denoised half-res GI gather of this frame is ready for the composite. */
    private bool $ssgiDenoisedThisFrame = false;
    private ?VioRenderTarget $ssgiTarget = null;
    private ?VioRenderTarget $ssgiBlurTarget = null;
    private int $ssgiWidth = 0;
    private int $ssgiHeight = 0;
    private ?bool $ssgiShadersReady = null;
    private int $ssgiFrame = 0;

    /** Per-sample radiance clamp of the GI gather (linear, scene units): a highlight cannot become a speckle. */
    private const SSGI_SAMPLE_CLAMP = 10.0;

    /**
     * Screen-space GI as a half-resolution gather plus two bilateral blur passes instead of the
     * per-pixel noisy gather inside the composite: the rotation noise of twelve taps was visible
     * as sparkle on smooth surfaces (measured: 20 % high-frequency pixels with GI against 2 % without)
     * and the full-resolution gather cost about 6 ms at 1080p. Skipped (the composite keeps its inline
     * gather) when the shaders do not compile, with PHPOLYGON_SSGI_DENOISE=0, or without GI.
     */
    private function renderSsgiPass(): void
    {
        $this->ssgiDenoisedThisFrame = false;
        $gbuffer = $this->mrtGbufferTexture();
        $mrt = $this->mrtTarget;
        $quad = $this->screenQuad;
        $projection = $this->currentProjectionMatrix;
        if (!$this->settings->screenSpaceGi || $gbuffer === null || $mrt === null || $quad === null || $projection === null
            || getenv('PHPOLYGON_SSGI_DENOISE') === '0') {
            return;
        }
        if ($this->ssgiShadersReady === null) {
            try {
                $this->compileShaderFromFiles('ssgi', 'postprocess.vert.glsl', 'ssgi.frag.glsl');
                $this->compileShaderFromFiles('ssgi_blur', 'postprocess.vert.glsl', 'ssgi_blur.frag.glsl');
                $this->ssgiShadersReady = true;
            } catch (\Throwable $e) {
                unset($this->shaderCache['ssgi'], $this->shaderCache['ssgi_blur']);
                $this->ssgiShadersReady = false;
                fwrite(STDERR, "[VioRenderer3D] denoised screen-space GI unavailable: {$e->getMessage()}\n");
            }
        }
        if ($this->ssgiShadersReady !== true) {
            return;
        }
        $hw = max(1, (int) (max(1, $this->gbufferWidth) / 2));
        $hh = max(1, (int) (max(1, $this->gbufferHeight) / 2));
        if ($this->ssgiTarget === null || $this->ssgiBlurTarget === null || $this->ssgiWidth !== $hw || $this->ssgiHeight !== $hh) {
            $this->ssgiTarget = vio_render_target($this->ctx, ['width' => $hw, 'height' => $hh, 'hdr' => true]) ?: null;
            $this->ssgiBlurTarget = vio_render_target($this->ctx, ['width' => $hw, 'height' => $hh, 'hdr' => true]) ?: null;
            $this->ssgiWidth = $hw;
            $this->ssgiHeight = $hh;
        }
        $gather = $this->ssgiTarget;
        $blur = $this->ssgiBlurTarget;
        if ($gather === null || $blur === null) {
            return;
        }
        $p = $projection->toArray();
        $flip = $this->conventions()->flipRenderTargetClipY() ? -1.0 : 1.0;

        vio_bind_render_target($this->ctx, $gather);
        vio_viewport($this->ctx, 0, 0, $hw, $hh);
        vio_clear($this->ctx, 0, 0, 0, 0);
        $this->bindPostProcessPipeline('ssgi', true);
        vio_bind_texture($this->ctx, $gbuffer, 0);
        vio_set_uniform($this->ctx, 'u_gbuffer', 0);
        vio_bind_texture($this->ctx, vio_render_target_texture($mrt, 0), 1);
        vio_set_uniform($this->ctx, 'u_sun', 1);
        vio_bind_texture($this->ctx, vio_render_target_texture($mrt, 1), 2);
        vio_set_uniform($this->ctx, 'u_local', 2);
        vio_set_uniform($this->ctx, 'u_ssgi', [0.0, 3.0, self::SSGI_SAMPLE_CLAMP, 0.0]);
        vio_set_uniform($this->ctx, 'u_proj00', $p[0]);
        vio_set_uniform($this->ctx, 'u_proj11', $p[5]);
        vio_set_uniform($this->ctx, 'u_uv_flip_y', $flip);
        vio_set_uniform($this->ctx, 'u_frame_angle', $this->settings->antiAliasing === \PHPolygon\Rendering\Quality\AntiAliasing::Taa ? fmod($this->ssgiFrame++ * 2.39996, 6.2831853) : 0.0);
        vio_draw($this->ctx, $quad);
        vio_unbind_render_target($this->ctx);

        foreach ([[$gather, $blur, [1.0 / $hw, 0.0]], [$blur, $gather, [0.0, 1.0 / $hh]]] as [$from, $to, $step]) {
            vio_bind_render_target($this->ctx, $to);
            vio_viewport($this->ctx, 0, 0, $hw, $hh);
            vio_clear($this->ctx, 0, 0, 0, 0);
            $this->bindPostProcessPipeline('ssgi_blur', true);
            vio_bind_texture($this->ctx, vio_render_target_texture($from), 0);
            vio_set_uniform($this->ctx, 'u_source', 0);
            vio_bind_texture($this->ctx, $gbuffer, 1);
            vio_set_uniform($this->ctx, 'u_gbuffer', 1);
            vio_set_uniform($this->ctx, 'u_step', $step);
            vio_draw($this->ctx, $quad);
            vio_unbind_render_target($this->ctx);
        }
        $this->ssgiDenoisedThisFrame = true;
        $this->gpuMark('ssgi');
    }

    /**
     * Fold the MRT attachments into the bound scene target:
     *   colour = sun · sdfShadow + local + ambient · ssao · sdfAo
     * (composite.frag), tonemapping when the scene target is LDR. Alpha-blended
     * so untouched pixels keep the target's clear colour, like the forward path.
     */
    private function compositeMrt(): void
    {
        $quad = $this->screenQuad;
        $mrt = $this->mrtTarget;
        if ($quad === null || $mrt === null) {
            return;
        }
        $hdr = $this->sceneTargetIsHdr();
        $this->bindCompositePipeline($hdr);

        foreach (['u_sun', 'u_local', 'u_ambient'] as $i => $name) {
            vio_bind_texture($this->ctx, vio_render_target_texture($mrt, $i), $i);
            vio_set_uniform($this->ctx, $name, $i);
        }

        $this->ensureWhiteTexture();
        $ssaoOn = $this->ssaoActiveThisFrame && $this->ssaoBlurTarget !== null;
        $ssaoTex = $ssaoOn ? vio_render_target_texture($this->ssaoBlurTarget) : $this->whiteTexture;
        if ($ssaoTex !== null) {
            vio_bind_texture($this->ctx, $ssaoTex, 3);
            vio_set_uniform($this->ctx, 'u_ssao_map', 3);
        }
        vio_set_uniform($this->ctx, 'u_ssao_enabled', $ssaoOn ? 1 : 0);

        $sdfOn = $this->sdfAoActiveThisFrame && $this->sdfAoBlurTarget !== null;
        $sdfTex = $sdfOn ? vio_render_target_texture($this->sdfAoBlurTarget) : $this->whiteTexture;
        if ($sdfTex !== null) {
            vio_bind_texture($this->ctx, $sdfTex, 4);
            vio_set_uniform($this->ctx, 'u_sdf_ao_map', 4);
        }
        vio_set_uniform($this->ctx, 'u_sdf_ao_enabled', $sdfOn ? 1.0 : 0.0);
        // The denoised GI gather, or white to keep the declared sampler bound.
        $giTex = $this->ssgiDenoisedThisFrame && $this->ssgiTarget !== null ? vio_render_target_texture($this->ssgiTarget) : $this->whiteTexture;
        if ($giTex !== null) {
            vio_bind_texture($this->ctx, $giTex, 6);
            vio_set_uniform($this->ctx, 'u_gi_map', 6);
        }
        vio_set_uniform($this->ctx, 'u_linear_output', $hdr ? 1 : 0);
        $this->uploadCompositeScreenSpaceUniforms();

        vio_draw($this->ctx, $quad);
    }

    /** Scatter width of the screen-space subsurface blur, metres (skin: a few millimetres). */
    public const float SSS_WIDTH = 0.02;

    /** @var list<float> ambient light (colour * intensity * pi) the scene's ambient term was lit with this frame */
    private array $frameAmbientLight = [1.0, 1.0, 1.0];

    /** Sun direction of this frame's primary light (toward the light, world space), null without one. */
    private ?Vec3 $frameSunDirection = null;

    /** The composite's inputs from the G-buffer: contact shadows, screen-space GI and subsurface scattering. */
    private function uploadCompositeScreenSpaceUniforms(): void
    {
        $gbuffer = $this->mrtGbufferTexture();
        $projection = $this->currentProjectionMatrix;
        $tex = $gbuffer ?? $this->whiteTexture;
        if ($tex !== null) {
            vio_bind_texture($this->ctx, $tex, 5);
            vio_set_uniform($this->ctx, 'u_gbuffer', 5);
        }
        $this->bindContactShadow();
        // Screen-space radiosity (shader plan 10.2) reads the same G-buffer.
        $gi = $gbuffer !== null && $projection !== null && $this->settings->screenSpaceGi;
        vio_set_uniform($this->ctx, 'u_ssgi', $gi ? [6.0, 3.0, $this->ssgiDenoisedThisFrame ? 1.0 : 0.0, 1.0] : [0.0, 0.0, 0.0, 0.0]);
        vio_set_uniform($this->ctx, 'u_ssgi_ambient', $this->frameAmbientLight);
        // Screen-space subsurface scattering (shader plan 6.2) as well.
        $sss = $gbuffer !== null && $projection !== null && $this->settings->screenSpaceSss;
        vio_set_uniform($this->ctx, 'u_sss', $sss ? [1.0, self::SSS_WIDTH, 0.0, 0.0] : [0.0, 0.0, 0.0, 0.0]);
        if (($gi || $sss || $this->contactShadowThisFrame) && $projection !== null) {
            $p = $projection->toArray();
            vio_set_uniform($this->ctx, 'u_proj00', $p[0]);
            vio_set_uniform($this->ctx, 'u_proj11', $p[5]);
            vio_set_uniform($this->ctx, 'u_uv_flip_y', $this->conventions()->flipRenderTargetClipY() ? -1.0 : 1.0);
        }
    }

    /** Composite pipeline: fullscreen, depth off, ALPHA blend, LDR or FP16 PSO. */
    private function bindCompositePipeline(bool $hdr): void
    {
        $key = 'postprocess:composite:alpha' . ($hdr ? ':hdr' : '');
        if (!isset($this->pipelineCache[$key])) {
            $pipeline = $this->createPipeline([
                'shader' => $this->shaderCache['composite'],
                'depth_test' => false,
                'cull_mode' => VIO_CULL_NONE,
                'blend' => VIO_BLEND_ALPHA,
                'hdr' => $hdr,
            ]);
            if ($pipeline === false) {
                return;
            }
            $this->pipelineCache[$key] = $pipeline;
        }
        vio_bind_pipeline($this->ctx, $this->pipelineCache[$key]);
    }

    /**
     * Inject `#define PHPOLYGON_MRT 1` right after the #version line so the same
     * GLSL source compiles as its four-output MRT variant.
     */
    private static function withMrtDefine(string $src): string
    {
        return self::withDefine($src, 'PHPOLYGON_MRT');
    }

    /** Inject `#define $name 1` right after the #version line. */
    /**
     * How the vertex animation texture is read on this context: 0 = not at all (a context whose
     * sampler units reach only VAT_SLOT and no sampler-less units), 1 = a combined sampler on
     * VAT_SLOT (more than VAT_SLOT units: D3D12 with SM 6, OpenGL, Vulkan), 2 = a separate texture
     * read by texelFetch on VAT_SLOT (php-vio fetch_units, D3D11 and D3D12 with FXC).
     */
    private static function vatMode(): int
    {
        if ((ProcModeShaderRegistry::textureUnits() ?? 0) > self::VAT_SLOT) {
            return 1;
        }

        // Needs a php-vio that honours layout(binding) for separate vertex-stage textures (fetch_units, local
        // commit 8d4286f); PHPOLYGON_VAT_FETCH=0 switches it off.
        return (ProcModeShaderRegistry::fetchUnits() ?? 0) > self::VAT_SLOT && getenv('PHPOLYGON_VAT_FETCH') !== '0' ? 2 : 0;
    }

    /** The VAT defines of a mesh vertex source (the version moves to 450 for the sampler-less texture type). */
    private static function withVat(string $src): string
    {
        $mode = self::vatMode();
        if ($mode === 0) {
            return $src;
        }
        if ($mode === 2) {
            $src = (string) preg_replace('/^\s*#version[^\n]*\n/', "#version 450\n#extension GL_EXT_samplerless_texture_functions : require\n", str_replace("\r\n", "\n", $src), 1);
            $src = self::withDefine($src, 'PHPOLYGON_VAT_FETCH');
        }

        return self::withDefine($src, 'PHPOLYGON_VAT');
    }

    private static function withDefine(string $src, string $name): string
    {
        $define = "#define {$name} 1\n";
        if (preg_match('/^\s*#version[^\n]*\n/', $src, $m) === 1) {
            return $m[0] . $define . substr($src, strlen($m[0]));
        }
        return $define . $src;
    }

    /**
     * Whether the scene-geometry / sky pipelines bound this frame draw into the
     * FP16 (linear-HDR) offscreen target. True only when the offscreen path is
     * active AND that target was allocated HDR (see offscreenIsHdr()). Every
     * pipeline that draws into the scene target — opaque, transparent, sky x6,
     * skybox — must agree with this so the D3D12 PSO RTV format matches.
     */
    private function sceneTargetIsHdr(): bool
    {
        return $this->forceLinearTarget
            || $this->offscreenActive
            && $this->offscreenTarget !== null
            && $this->offscreenTarget->isHdr();
    }

    /**
     * Bind a fullscreen post-process pipeline. $hdr selects the FP16-output PSO
     * variant for passes that draw into an FP16 target (the bloom extract/blur
     * targets on the HDR scene path). The SSAO and final-resolve passes always
     * write RGBA8 and pass $hdr=false (the default). On D3D12 the PSO RTV format
     * must match the bound target; off-D3D the flag is a no-op.
     */
    private function bindPostProcessPipeline(string $shaderId, bool $hdr = false): void
    {
        $key = 'postprocess:' . $shaderId . ($hdr ? ':hdr' : '');
        if (!isset($this->pipelineCache[$key])) {
            $pipeline = $this->createPipeline([
                'shader' => $this->shaderCache[$shaderId],
                'depth_test' => false,
                'cull_mode' => VIO_CULL_NONE,
                'blend' => VIO_BLEND_NONE,
                'hdr' => $hdr,
            ]);
            if ($pipeline === false) {
                return;
            }
            $this->pipelineCache[$key] = $pipeline;
        }
        vio_bind_pipeline($this->ctx, $this->pipelineCache[$key]);
    }

    // ----------------------------------------------------------------
    // Shadow map
    // ----------------------------------------------------------------

    private function initShadowMap(): void
    {
        // The cached static maps belong to the old layout and resolution.
        $this->staticShadow = [];
        $this->staticInstancedPrev = [];
        if ($this->settings->shadowQuality === \PHPolygon\Rendering\Quality\ShadowQuality::Off) {
            $this->shadowTarget = null;
            $this->cascadeShadowTargets = [];
            return;
        }
        $resolution = $this->settings->shadowQuality->resolution();
        if ($resolution <= 0) {
            $resolution = self::SHADOW_MAP_RESOLUTION;
        }

        $this->cascadeShadowTargets = [];
        foreach ($this->cascadeSizes as $cIdx => $_size) {
            $cascadeRes = $this->settings->shadowCascades->resolutionOf($cIdx, $resolution);
            $target = vio_render_target($this->ctx, [
                'width'  => $cascadeRes,
                'height' => $cascadeRes,
                'depth_only' => true,
            ]);
            if ($target === false) {
                // Backend rejected - fall back to single-map mode for this run.
                $this->cascadeShadowTargets = [];
                return;
            }
            $this->cascadeShadowTargets[$cIdx] = $target;
        }
        // Cascade 0 doubles as the legacy single-map handle.
        $this->shadowTarget = $this->cascadeShadowTargets[0] ?? null;
    }

    /**
     * Range spheres of the local lights that may render a shadow map this frame:
     * the spot light renderSpotShadowPass() picks and every point light
     * renderPointShadowPass() chooses from (it takes the nearest; all of them is
     * the safe superset). Light reaches nothing beyond its range, so a caster
     * outside every sphere shadows nothing.
     *
     * @param list<AddSpotLight> $spotLights
     * @param list<AddPointLight> $pointLights
     * @return list<array{0: float, 1: float, 2: float, 3: float}> x, y, z, radius
     */
    public static function localShadowLightSpheres(array $spotLights, array $pointLights): array
    {
        $spheres = [];
        foreach (array_slice($spotLights, 0, 4) as $sl) {
            if ($sl->castsShadow && $sl->range > 0.1) {
                $spheres[] = [$sl->position->x, $sl->position->y, $sl->position->z, $sl->range];
                break;
            }
        }
        foreach ($pointLights as $pl) {
            if ($pl->castsShadow && $pl->radius > 0.2 && $pl->intensity > 0.001) {
                $spheres[] = [$pl->position->x, $pl->position->y, $pl->position->z, $pl->radius];
            }
        }

        return $spheres;
    }

    /**
     * Drops every DrawMesh flagged {@see DrawMesh::$shadowOnly} from a list
     * - see where $viewCommands is built in render(). Two-pass only when
     * something is actually flagged (the common case: no directional light,
     * or VisibilityService found no off-screen caster this frame), so the
     * usual frame pays one extra scan, not one extra allocation.
     *
     * @param list<object> $commands
     * @return list<object>
     */
    private static function withoutShadowOnlyDraws(array $commands): array
    {
        foreach ($commands as $cmd) {
            if ($cmd instanceof DrawMesh && $cmd->shadowOnly) {
                $out = [];
                foreach ($commands as $c) {
                    if (!($c instanceof DrawMesh && $c->shadowOnly)) {
                        $out[] = $c;
                    }
                }
                return $out;
            }
        }
        return $commands;
    }

    /**
     * Drops every instanced batch flagged {@see DrawMeshInstanced::$shadowOnly}.
     * Returns the list itself when nothing is flagged (the usual frame pays one scan).
     *
     * @param list<object> $commands
     * @return list<object>
     */
    private static function withoutInstancedShadowOnly(array $commands): array
    {
        foreach ($commands as $cmd) {
            if ($cmd instanceof DrawMeshInstanced && $cmd->shadowOnly) {
                $out = [];
                foreach ($commands as $c) {
                    if (!($c instanceof DrawMeshInstanced && $c->shadowOnly)) {
                        $out[] = $c;
                    }
                }
                return $out;
            }
        }
        return $commands;
    }

    /**
     * Whether a model's bounding sphere (origin from its matrix, mesh radius x
     * its largest axis scale) lies beyond $limit metres of the shadow camera.
     */
    private function outsideShadowRange(Mat4 $model, string $meshId, float $limit): bool
    {
        $eye = $this->shadowCasterOrigin;
        $radius = BatchBounds::meshRadius($meshId);
        if ($eye === null || $radius === null) {
            return false;
        }
        $m = $model->toArray();
        $scale = sqrt(max(
            $m[0] * $m[0] + $m[1] * $m[1] + $m[2] * $m[2],
            $m[4] * $m[4] + $m[5] * $m[5] + $m[6] * $m[6],
            $m[8] * $m[8] + $m[9] * $m[9] + $m[10] * $m[10],
        ));
        $dx = $m[12] - $eye->x;
        $dy = $m[13] - $eye->y;
        $dz = $m[14] - $eye->z;
        $reach = $limit + $radius * $scale;

        // Written so that a NaN keeps the caster.
        return $dx * $dx + $dy * $dy + $dz * $dz > $reach * $reach;
    }

    /**
     * The volume an instanced batch must touch to cast a sun shadow: the four
     * side planes of the largest cascade's light volume, a prism along the
     * light direction. Every cascade is centred on the same point (up to the
     * texel snap, {@see SHADOW_CASTER_MARGIN}) and looks along the same axes, so
     * what lies outside this prism rasterises into no cascade. Near and far are
     * left out on purpose: a tall caster toward the sun stays in. Null when the
     * light has no direction (nothing is tested then).
     *
     * @return list<array{0: float, 1: float, 2: float, 3: float}>|null
     */
    private function sunCasterVolume(Vec3 $lightDir, ?Vec3 $shadowCenter): ?array
    {
        $last = count($this->cascadeSizes) - 1;

        return SunCasterVolume::planes($lightDir, $shadowCenter, $this->cascadeSizes[$last], $this->cascadeSnapResolution($last));
    }

    /**
     * Texel grid a cascade's centre snaps to: the historic 2048 unless the
     * cascade has a resolution of its own (then its real texels).
     */
    private function cascadeSnapResolution(int $cIdx): int
    {
        return $this->cascadeSnapRes[$cIdx] ?? self::SHADOW_MAP_RESOLUTION;
    }

    /**
     * What the instanced-batch visibility test did in the last render():
     * batches in the list, batches dropped from the camera's passes, casters
     * dropped from the shadow passes, bounding spheres derived from matrices
     * (0 once every static batch is answered from the cache).
     *
     * @return array{batches: int, culledView: int, culledShadow: int, derived: int}
     */
    public function instancedBatchCullStats(): array
    {
        return $this->batchCuller->stats();
    }

    /**
     * The shadow casters of a frame, resolved to depth-only instanced draws (mesh,
     * packed matrices, count). Shared by the sun cascades and the spot shadow.
     *
     * @return list<array{0: \VioMesh, 1: string|\VioInstanceBuffer, 2: int, 3?: bool, 4?: float, 5?: int}>
     */
    private function collectShadowDraws(RenderCommandList $commandList, bool $local = false): array
    {
        // Two caster sets with their own packed cache: the sun's, and the local lights'
        // (without light-emitting surfaces, which are the lamp or flame itself).
        $k = $local ? 1 : 0;
        $section = $local ? 'render3d.shadow.collect.local' : 'render3d.shadow.collect.sun';
        PerfProfiler::begin($section);
        $this->syncShadowMaterials();
        /** @var list<DrawMesh> $casters */
        $casters = [];
        /** @var list<array{0: DrawMesh|DrawMeshInstanced, 1: Material, 2: int}> $vatCasters baked-animation casters (sun only), mask as below */
        $vatCasters = [];
        /** @var list<array{0: DrawMeshInstanced, 1: Material, 2: int}> $instancedCasters mask: cascades it is drawn into (-1 = all) */
        $instancedCasters = [];
        // With the static shadow cache on, casters flagged shadowStatic are set apart (sun only):
        // they are drawn into the cached maps, not into the cascades every frame.
        $staticSplit = !$local && $this->staticCacheFrame;
        /** @var list<DrawMesh> $staticCasters */
        $staticCasters = [];
        /** @var list<array{0: DrawMeshInstanced, 1: Material, 2: int}> $staticInstanced */
        $staticInstanced = [];
        PerfProfiler::begin($section . '.classify');
        foreach ($commandList->getCommands() as $cmd) {
            if ($cmd instanceof DrawMesh) {
                if (!$cmd->castShadows) {
                    continue;
                }
                [$mat, $eligible, $emits] = $this->shadowMaterialOf($cmd->materialId);
                if ($mat === null || !$eligible || ($local && $emits)) {
                    continue;
                }
                // A baked (VAT) figure casts only through the animated shadow program, in the sun's cascades.
                if ($mat->vatTexture !== null && ($local || !$this->vatShadowsActive)) {
                    continue;
                }
                // "Cast only within X m" (the draw's own limit or its class's) is settled
                // here, before the casters are grouped, so the packed-matrix reuse below
                // compares the list that is really drawn.
                if (!$local && ($cmd->shadowMaxDistance > 0.0 || $cmd->shadowClass !== 0)) {
                    $limit = $this->settings->shadowCascades->maxDistanceOf($cmd->shadowMaxDistance, $cmd->shadowClass);
                    if ($limit > 0.0 && $this->outsideShadowRange($cmd->modelMatrix, $cmd->meshId, $limit)) {
                        continue;
                    }
                }
                if ($mat->vatTexture !== null) {
                    $vatCasters[] = [$cmd, $mat, -1];
                    continue;
                }
                if ($staticSplit && $cmd->shadowStatic) {
                    $staticCasters[] = $cmd;
                    continue;
                }
                $casters[] = $cmd;
            } elseif ($cmd instanceof DrawMeshInstanced) {
                // Storage-buffer draws (GPU-simulated instances) keep their
                // matrices in GPU memory; the depth-only draw below uploads CPU
                // instance data, so they cast no shadow.
                if ($cmd->storageBuffer !== null || !$cmd->castShadows) {
                    continue;
                }
                [$mat, $eligible, $emits] = $this->shadowMaterialOf($cmd->materialId);
                if ($mat === null || !$eligible || ($local && $emits)) {
                    continue;
                }
                if (!$local && ($cmd->shadowMaxDistance > 0.0 || $cmd->shadowClass !== 0)) {
                    $limit = $this->settings->shadowCascades->maxDistanceOf($cmd->shadowMaxDistance, $cmd->shadowClass);
                    $sphere = $limit > 0.0 ? $this->batchCuller->sphereOf($cmd) : null;
                    if ($sphere !== null && $this->shadowCasterOrigin !== null) {
                        $dx = $sphere[0] - $this->shadowCasterOrigin->x;
                        $dy = $sphere[1] - $this->shadowCasterOrigin->y;
                        $dz = $sphere[2] - $this->shadowCasterOrigin->z;
                        $reach = $limit + $sphere[3];
                        // Written so that a NaN keeps the batch.
                        if ($dx * $dx + $dy * $dy + $dz * $dz > $reach * $reach) {
                            continue;
                        }
                    }
                }
                // A batch that cannot reach a shadow map of this caster set is
                // dropped before its instance data is resolved. The test is the
                // light's volume, never the camera's: a batch out of view still
                // shadows what is in view.
                $mask = -1;
                if ($local) {
                    if (!$this->batchCuller->reachesSpheres($cmd, $this->localCasterSpheres)) {
                        continue;
                    }
                } elseif ($this->cascadePlaneSets !== null) {
                    // Each cascade's own light volume (and, when set, the size one instance
                    // has in its texels): the batch goes into the cascades it can reach.
                    $mask = $this->batchCuller->cascadeMask(
                        $cmd,
                        $this->cascadePlaneSets,
                        self::SHADOW_CASTER_MARGIN,
                        $this->cascadeTexelSizes,
                        $this->settings->shadowCascades->minCasterTexels,
                    );
                    if ($mask === 0) {
                        continue;
                    }
                } elseif ($this->sunCasterPlanes !== null && !$this->batchCuller->reachesPlanes($cmd, $this->sunCasterPlanes, self::SHADOW_CASTER_MARGIN)) {
                    continue;
                }
                if ($mat->vatTexture !== null && !$local && $this->vatShadowsActive) {
                    $vatCasters[] = [$cmd, $mat, $mask];
                    continue;
                }
                if ($staticSplit && $cmd->shadowStatic) {
                    $staticInstanced[] = [$cmd, $mat, $mask];
                    continue;
                }
                $instancedCasters[] = [$cmd, $mat, $mask];
            }
        }

        PerfProfiler::end();
        if ($staticSplit) {
            $this->collectStaticCasters($staticCasters, $staticInstanced);
        }

        if ($this->flashDbgEnabled()) {
            $n = count($casters) + count($instancedCasters);
            // Camera forward (world space) from the inverse view: where is the
            // player LOOKING? fwdY ≈ -1 straight down, +1 straight up.
            $fwdY = 0.0;
            if ($this->currentViewMatrix !== null) {
                $inv = $this->currentViewMatrix->inverse();
                $eye = $inv->transformPoint(new \PHPolygon\Math\Vec3(0.0, 0.0, 0.0));
                $ahead = $inv->transformPoint(new \PHPolygon\Math\Vec3(0.0, 0.0, -1.0));
                $fwdY = $ahead->y - $eye->y;
            }
            if ($this->flashDbgCasters >= 0 && abs($n - $this->flashDbgCasters) > max(10, (int) ($this->flashDbgCasters * 0.5))) {
                fprintf(STDERR, "[flashdbg] %s  shadow caster count jump: %d -> %d (fwdY %.2f)\n",
                    date('H:i:s'), $this->flashDbgCasters, $n, $fwdY);
            }
            // The smoking gun for a cull glitch: almost no casters while the
            // player is clearly looking DOWN at the world. Normal play never
            // produces this — looking down means terrain+buildings in view.
            if ($n < 60 && $fwdY < -0.35) {
                fprintf(STDERR, "[flashdbg] %s  !! LOW casters (%d) while looking DOWN (fwdY %.2f)\n",
                    date('H:i:s'), $n, $fwdY);
            }
            $this->flashDbgCasters = $n;
        }

        // Resolve every shadow draw once per frame, not once per cascade.
        /** @var list<int> $masks cascades each draw goes into, parallel to $shadowDraws (-1 = all) */
        $masks = [];
        PerfProfiler::begin($section . '.group');
        $shadowDraws = $this->groupedCasterDraws($casters, $k, $masks);
        PerfProfiler::end();
        PerfProfiler::begin($section . '.resolve');
        foreach ($instancedCasters as [$cmd, $mat, $mask]) {
            $mesh = $this->uploadMesh($cmd->meshId);
            if ($mesh === null) {
                continue;
            }
            [$flatMatrices, $instanceCount, $firstInstance] = $this->resolveInstanceData($cmd->meshId, $mat, $cmd);
            $shadowDraws[] = [$mesh, $flatMatrices, $instanceCount, $mat->foliageWind, max(0.0, min(1.0, $mat->shadowDapple)), $firstInstance];
            $masks[] = $mask;
        }
        PerfProfiler::end();
        if (!$local) {
            $this->shadowDrawMasks = $masks;
            $this->shadowVatDraws = $this->resolveVatShadowDraws($vatCasters);
        }

        PerfProfiler::end();

        return $shadowDraws;
    }

    /**
     * The individual (DrawMesh) casters grouped by mesh into one instanced draw per
     * group. Depth-only shadows ignore material, so e.g. 78 'box' casters collapse from
     * 78 draws to 1; the matrices are packed once and reused for every cascade. The same
     * casters with the same (immutable) matrix objects as last frame pack to the same
     * bytes: they are reused - a built world's casters are static. $k picks the caster
     * set (0 sun, 1 local lights, 2 the sun's static casters). Sets $packReused.
     *
     * @param list<DrawMesh> $casters
     * @param list<int> $masks one -1 (every cascade) is appended per returned draw
     * @return list<array{0: \VioMesh, 1: string|\VioInstanceBuffer, 2: int, 3?: bool, 4?: float, 5?: int}>
     */
    private function groupedCasterDraws(array $casters, int $k, array &$masks): array
    {
        $reusePacked = count($casters) === count($this->shadowCasterMatrices[$k]);
        if ($reusePacked) {
            foreach ($casters as $i => $cmd) {
                if ($cmd->modelMatrix !== $this->shadowCasterMatrices[$k][$i] || $cmd->meshId !== $this->shadowCasterMeshIds[$k][$i]) {
                    $reusePacked = false;
                    break;
                }
            }
        }
        $this->packReused = $reusePacked;
        if (!$reusePacked) {
            $shadowGroups = [];
            $groupMeta = [];
            $this->shadowCasterMatrices[$k] = [];
            $this->shadowCasterMeshIds[$k] = [];
            foreach ($casters as $cmd) {
                $sway = $this->swaysInShadow($cmd->materialId);
                $dapple = $this->shadowDappleOf($cmd->materialId);
                $groupKey = $cmd->meshId . ($sway ? '|sway' : '') . ($dapple > 0.0 ? '|d' . $dapple : '');
                $groupMeta[$groupKey] = [$cmd->meshId, $sway, $dapple];
                $shadowGroups[$groupKey][] = $cmd->modelMatrix;
                $this->shadowCasterMatrices[$k][] = $cmd->modelMatrix;
                $this->shadowCasterMeshIds[$k][] = $cmd->meshId;
            }
            $this->shadowPackedCache[$k] = [];
            foreach ($shadowGroups as $meshId => $mats) {
                $floats = [];
                foreach ($mats as $mm) {
                    foreach ($mm->toArray() as $f) {
                        $floats[] = $f;
                    }
                }
                $this->shadowPackedCache[$k][$meshId] = [pack('f*', ...$floats), count($mats), ...$groupMeta[$meshId]];
            }
        }

        $draws = [];
        foreach ($this->shadowPackedCache[$k] as [$buf, $cnt, $meshId, $sway, $dapple]) {
            $mesh = $this->uploadMesh($meshId);
            if ($mesh !== null) {
                $draws[] = [$mesh, $buf, $cnt, $sway, $dapple];
                $masks[] = -1;
            }
        }

        return $draws;
    }

    /**
     * Take in this frame's static casters (the shadow cache is on): the DrawMesh ones are
     * grouped like any other, the instanced ones are kept as commands - their instance
     * data is only resolved when a cascade's cache is rendered. Compares the set with last
     * frame's: a change marks every cascade's cache dirty.
     *
     * @param list<DrawMesh> $meshes
     * @param list<array{0: DrawMeshInstanced, 1: Material, 2: int}> $instanced
     */
    private function collectStaticCasters(array $meshes, array $instanced): void
    {
        $masks = [];
        $groups = $this->groupedCasterDraws($meshes, 2, $masks);
        $changed = !$this->packReused;
        $cmds = [];
        foreach ($instanced as [$cmd]) {
            $cmds[] = $cmd;
        }
        $prev = $this->staticInstancedPrev;
        if (count($prev) !== count($cmds)) {
            $changed = true;
        } else {
            foreach ($cmds as $i => $cmd) {
                if ($cmd !== $prev[$i] && !self::sameStaticBatch($cmd, $prev[$i])) {
                    $changed = true;
                    break;
                }
            }
        }
        $this->staticInstancedPrev = $cmds;
        if ($changed) {
            foreach ($this->staticShadow as $c => $_) {
                $this->staticShadow[$c]['dirty'] = true;
            }
        }
        $this->staticFrame = [
            'groups' => $groups,
            'instanced' => $instanced,
            'empty' => $groups === [] && $instanced === [],
            'resolved' => null,
        ];
    }

    /** Whether a static batch is the same one as last frame's: its data is identical (the same arrays, the same Mat4 objects). */
    private static function sameStaticBatch(DrawMeshInstanced $a, DrawMeshInstanced $b): bool
    {
        return $a->meshId === $b->meshId
            && $a->materialId === $b->materialId
            && $a->instanceCount === $b->instanceCount
            && $a->staticKey === $b->staticKey
            && $a->flatMatrices === $b->flatMatrices
            && $a->packedMatrices === $b->packedMatrices
            && $a->matrices === $b->matrices;
    }

    /**
     * Drop every cached static shadow map: the next frame renders them again. For a
     * static caster that changed without its matrices being replaced (the same Mat4
     * objects edited, a Mat4 batch edited in place).
     */
    public function invalidateStaticShadows(): void
    {
        foreach ($this->staticShadow as $c => $_) {
            $this->staticShadow[$c]['dirty'] = true;
        }
        $this->staticInstancedPrev = [];
        $this->shadowCasterMatrices[2] = [];
        $this->shadowCasterMeshIds[2] = [];
    }

    /**
     * What the static shadow cache did in the last sun pass.
     *
     * @return array{active: bool, rendered: array<int, bool>}
     */
    public function staticShadowCacheStats(): array
    {
        return $this->staticShadowStats;
    }

    /** Whether the static shadow cache can run here: a depth copy program and a sampleable depth target. */
    private function shadowCacheReady(): bool
    {
        if ($this->staticCacheFailed || $this->screenQuad === null) {
            return false;
        }
        if (!defined('VIO_FEATURE_RENDER_TARGET_DEPTH_SAMPLE') || !vio_supports_feature($this->ctx, (int) constant('VIO_FEATURE_RENDER_TARGET_DEPTH_SAMPLE'))) {
            return false;
        }
        if (isset($this->shaderCache['shadow_copy'])) {
            return true;
        }
        try {
            $this->compileShader('shadow_copy', $this->loadShader('shadow_copy.vert.glsl'), $this->loadShader('shadow_copy.frag.glsl'));
        } catch (\RuntimeException $e) {
            $this->staticCacheFailed = true;
            fwrite(STDERR, "[VioRenderer3D] static shadow cache unavailable: {$e->getMessage()}\n");
            return false;
        }

        return isset($this->shaderCache['shadow_copy']);
    }

    /**
     * Whether the sun cascades are drawn in one multiview pass this frame: the setting is
     * on, there are two or three cascades of one resolution, the backend has multiview and
     * layered depth targets, and the programs and the layered target could be made. Any
     * failure leaves the per-cascade loop in charge (and is not retried).
     */
    private function multiviewShadowsReady(int $tierResolution): bool
    {
        $cascades = $this->settings->shadowCascades;
        $count = count($this->cascadeSizes);
        if (!$cascades->multiview || $count < 2 || $this->multiviewFailed || $this->screenQuad === null) {
            return false;
        }
        foreach ([
            'VIO_FEATURE_MULTIVIEW', 'VIO_FEATURE_RENDER_TARGET_LAYERED', 'VIO_FEATURE_LAYERED_RENDER', 'VIO_FEATURE_RENDER_TARGET_DEPTH_SAMPLE',
        ] as $feature) {
            $id = defined($feature) ? constant($feature) : null;
            if (!is_int($id) || !vio_supports_feature($this->ctx, $id)) {
                return false;
            }
        }
        $res = $cascades->resolutionOf(0, $tierResolution);
        for ($c = 1; $c < $count; $c++) {
            if ($cascades->resolutionOf($c, $tierResolution) !== $res) {
                return false;
            }
        }
        try {
            if (!isset($this->shaderCache['shadow_mv'])) {
                $vert = self::withDefine($this->loadShader('shadow.vert.glsl'), 'PHPOLYGON_SHADOW_MULTIVIEW');
                // multiview needs GL_EXT_multiview, which wants version 450.
                $vert = (string) preg_replace('/^\s*#version[^\n]*\n/', "#version 450\n#extension GL_EXT_multiview : require\n", str_replace("\r\n", "\n", $vert), 1);
                $this->compileShader('shadow_mv', $vert, $this->loadShader('shadow.frag.glsl'), $count);
            }
            if (!isset($this->shaderCache['shadow_copy_layer'])) {
                $this->compileShader('shadow_copy_layer', $this->loadShader('shadow_copy.vert.glsl'), $this->loadShader('shadow_copy_layer.frag.glsl'));
            }
        } catch (\RuntimeException $e) {
            $this->multiviewFailed = true;
            fwrite(STDERR, "[VioRenderer3D] multiview shadows unavailable: {$e->getMessage()}\n");
            return false;
        }
        $key = $res . 'x' . $count;
        if ($this->shadowArrayTarget === null || $this->shadowArrayKey !== $key) {
            $target = vio_render_target($this->ctx, ['width' => $res, 'height' => $res, 'depth_only' => true, 'layers' => $count]);
            if ($target === false) {
                $this->multiviewFailed = true;
                return false;
            }
            $this->shadowArrayTarget = $target;
            $this->shadowArrayKey = $key;
        }

        return true;
    }

    /**
     * The multiview pass: every caster once, into every layer of the layered depth target,
     * each layer with its cascade's light matrix. The cascades copy their layer afterwards.
     *
     * @param list<array{dir: Vec3, centre: ?Vec3, stale: bool}> $plans
     * @param list<array{0: \VioMesh, 1: string|\VioInstanceBuffer, 2: int, 3?: bool, 4?: float, 5?: int}> $draws
     */
    private function renderMultiviewCascades(array $plans, array $draws, int $res): void
    {
        $target = $this->shadowArrayTarget;
        if ($target === null) {
            return;
        }
        vio_bind_render_target($this->ctx, $target, VIO_RT_ALL_LAYERS);
        vio_viewport($this->ctx, 0, 0, $res, $res);
        vio_clear($this->ctx, 1.0, 1.0, 1.0, 1.0);
        $this->bindShadowPipeline('shadow_mv');
        foreach ($this->cascadeSizes as $c => $size) {
            [$proj, $view] = $this->computeLightProjView($plans[$c]['dir'], $plans[$c]['centre'], $size, $this->cascadeSnapResolution($c));
            vio_set_uniform($this->ctx, "u_view_proj_{$c}", $proj->multiply($view)->toArray());
        }
        vio_set_uniform($this->ctx, 'u_use_instancing', 1);
        $this->drawShadowList($draws);
    }

    /** Copy layer $layer of the multiview target into the bound cascade target (cleared to 1.0). */
    private function copyShadowLayer(int $layer): void
    {
        $target = $this->shadowArrayTarget;
        if ($target === null || $this->screenQuad === null) {
            return;
        }
        $key = 'shadow_copy_layer';
        if (!isset($this->pipelineCache[$key])) {
            $pipeline = $this->createPipeline([
                'shader' => $this->shaderCache['shadow_copy_layer'],
                'depth_test' => true,
                'depth_func' => VIO_DEPTH_LEQUAL,
                'depth_write' => true,
                'cull_mode' => VIO_CULL_NONE,
                'blend' => VIO_BLEND_NONE,
            ]);
            if ($pipeline === false) {
                $this->multiviewFailed = true;
                return;
            }
            $this->pipelineCache[$key] = $pipeline;
        }
        vio_bind_pipeline($this->ctx, $this->pipelineCache[$key]);
        vio_bind_texture($this->ctx, vio_render_target_texture($target), 0);
        vio_set_uniform($this->ctx, 'u_src', 0);
        vio_set_uniform($this->ctx, 'u_layer', $layer);
        vio_draw($this->ctx, $this->screenQuad);
    }

    /** Whether the last sun shadow pass drew all its cascades in one multiview pass. */
    public function multiviewShadowActive(): bool
    {
        return $this->multiviewFrame;
    }

    /**
     * Where each cascade's light sits this frame. Without the cache: the sun's direction
     * and the camera, as always. With it a cascade keeps the direction and centre its
     * cache was rendered for until the camera leaves the snap cell or the sun has turned
     * more than the configured angle; then it takes the current ones (at most
     * `staticCacheStagger` cascades per frame).
     *
     * @return list<array{dir: Vec3, centre: ?Vec3, stale: bool}>
     */
    private function planCascades(Vec3 $lightDir, ?Vec3 $camera, bool $cacheOn, int $tierResolution): array
    {
        $cascades = $this->settings->shadowCascades;
        $this->staticBudget = $cascades->staticCacheStagger > 0 ? $cascades->staticCacheStagger : PHP_INT_MAX;
        $plans = [];
        foreach ($this->cascadeSizes as $c => $size) {
            if (!$cacheOn || $camera === null) {
                $plans[] = ['dir' => $lightDir, 'centre' => $camera, 'stale' => false];
                continue;
            }
            $cell = $cascades->cellOf($c, $size);
            $want = new Vec3(
                round($camera->x / $cell) * $cell,
                round($camera->y / $cell) * $cell,
                round($camera->z / $cell) * $cell,
            );
            $st = $this->staticShadow[$c] ?? null;
            $res = $cascades->resolutionOf($c, $tierResolution);
            $stale = $st === null || $st['res'] !== $res || !$st['filled'] || $st['centre'] === null
                || $want->x !== $st['centre']->x || $want->y !== $st['centre']->y || $want->z !== $st['centre']->z
                || self::angleBetween($lightDir, $st['dir']) > $cascades->staticCacheAngle;
            if ($stale && $st !== null && $st['filled'] && $this->staticBudget <= 0) {
                $stale = false;
            }
            if ($stale) {
                $this->staticBudget--;
                $plans[] = ['dir' => $lightDir, 'centre' => $want, 'stale' => true];
            } else {
                $plans[] = ['dir' => $st['dir'] ?? $lightDir, 'centre' => $st['centre'] ?? $want, 'stale' => false];
            }
        }

        return $plans;
    }

    /** Angle between two directions in degrees (0 for a zero vector). */
    private static function angleBetween(Vec3 $a, Vec3 $b): float
    {
        $la = sqrt($a->x * $a->x + $a->y * $a->y + $a->z * $a->z);
        $lb = sqrt($b->x * $b->x + $b->y * $b->y + $b->z * $b->z);
        if ($la < 1e-6 || $lb < 1e-6) {
            return 0.0;
        }
        $cos = ($a->x * $b->x + $a->y * $b->y + $a->z * $b->z) / ($la * $lb);

        return rad2deg(acos(max(-1.0, min(1.0, $cos))));
    }

    /**
     * Make cascade $c's cached static map current (render it when it is stale, dirty or
     * empty) and say whether it can be copied into the cascade this frame.
     *
     * @param array{dir: Vec3, centre: ?Vec3, stale: bool} $plan
     */
    private function refreshStaticCascade(int $c, array $plan, Mat4 $proj, Mat4 $view, int $res): bool
    {
        $frame = $this->staticFrame;
        if ($frame === null || $frame['empty']) {
            return false;
        }
        $st = $this->staticShadow[$c] ?? null;
        if ($st !== null && $st['res'] !== $res) {
            $st = null;
        }
        $needs = $st === null || !$st['filled'] || $plan['stale'];
        if (!$needs && $st['dirty']) {
            $needs = $this->staticBudget > 0;
            if ($needs) {
                $this->staticBudget--;
            }
        }
        if (!$needs) {
            return true;
        }
        if ($st === null) {
            $target = vio_render_target($this->ctx, ['width' => $res, 'height' => $res, 'depth_only' => true]);
            if ($target === false) {
                $this->staticCacheFailed = true;
                return false;
            }
            $st = ['target' => $target, 'res' => $res, 'dir' => $plan['dir'], 'centre' => $plan['centre'], 'dirty' => true, 'filled' => false];
        }

        $draws = $this->staticDrawsFor($c);
        vio_bind_render_target($this->ctx, $st['target']);
        vio_viewport($this->ctx, 0, 0, $res, $res);
        vio_clear($this->ctx, 1.0, 1.0, 1.0, 1.0);
        $this->bindShadowPipeline();
        vio_set_uniform($this->ctx, 'u_view', $view->toArray());
        vio_set_uniform($this->ctx, 'u_projection', $proj->toArray());
        vio_set_uniform($this->ctx, 'u_use_instancing', 1);
        $this->drawShadowList($draws);

        $st['dir'] = $plan['dir'];
        $st['centre'] = $plan['centre'];
        $st['dirty'] = false;
        $st['filled'] = true;
        $this->staticShadow[$c] = $st;
        $this->staticShadowStats['rendered'][$c] = true;

        return true;
    }

    /**
     * The static draws of one cascade: the grouped DrawMesh casters and the instanced
     * batches that reach it, resolved on first use in a frame.
     *
     * @return list<array{0: \VioMesh, 1: string|\VioInstanceBuffer, 2: int, 3?: bool, 4?: float, 5?: int}>
     */
    private function staticDrawsFor(int $c): array
    {
        $frame = $this->staticFrame;
        if ($frame === null) {
            return [];
        }
        if ($frame['resolved'] === null) {
            $draws = [];
            $masks = [];
            foreach ($frame['groups'] as $g) {
                $draws[] = $g;
                $masks[] = -1;
            }
            foreach ($frame['instanced'] as [$cmd, $mat, $mask]) {
                $mesh = $this->uploadMesh($cmd->meshId);
                if ($mesh === null) {
                    continue;
                }
                [$flat, $count, $first] = $this->resolveInstanceData($cmd->meshId, $mat, $cmd);
                $draws[] = [$mesh, $flat, $count, $mat->foliageWind, max(0.0, min(1.0, $mat->shadowDapple)), $first];
                $masks[] = $mask;
            }
            $frame['resolved'] = [$draws, $masks];
            $this->staticFrame = $frame;
        }
        [$draws, $masks] = $frame['resolved'];
        $out = [];
        foreach ($draws as $i => $draw) {
            if ((($masks[$i] ?? -1) >> $c) & 1) {
                $out[] = $draw;
            }
        }

        return $out;
    }

    /** Copy cascade $c's cached static depth into the bound cascade target (cleared to 1.0). */
    private function copyStaticShadow(int $c): void
    {
        $st = $this->staticShadow[$c] ?? null;
        if ($st === null || $this->screenQuad === null) {
            return;
        }
        $key = 'shadow_copy';
        if (!isset($this->pipelineCache[$key])) {
            $pipeline = $this->createPipeline([
                'shader' => $this->shaderCache['shadow_copy'],
                'depth_test' => true,
                'depth_func' => VIO_DEPTH_LEQUAL,
                'depth_write' => true,
                'cull_mode' => VIO_CULL_NONE,
                'blend' => VIO_BLEND_NONE,
            ]);
            if ($pipeline === false) {
                $this->staticCacheFailed = true;
                return;
            }
            $this->pipelineCache[$key] = $pipeline;
        }
        vio_bind_pipeline($this->ctx, $this->pipelineCache[$key]);
        vio_bind_texture($this->ctx, vio_render_target_texture($st['target']), 0);
        vio_set_uniform($this->ctx, 'u_src', 0);
        vio_draw($this->ctx, $this->screenQuad);
    }

    /**
     * Per-cascade light volumes and texel sizes for this frame's instanced-batch
     * tests (null planes = every batch is tested once against the largest cascade,
     * the way it was before cascades had their own test). $plans say where each
     * cascade's light sits (see planCascades()).
     *
     * @param list<array{dir: Vec3, centre: ?Vec3, stale: bool}> $plans
     */
    private function prepareCascadeCulling(array $plans, int $tierResolution): void
    {
        $this->cascadePlaneSets = null;
        $this->cascadeTexelSizes = [];
        if (!$this->settings->shadowCascades->perCascadeCulling) {
            return;
        }
        $sets = [];
        $texels = [];
        foreach ($this->cascadeSizes as $c => $size) {
            $planes = SunCasterVolume::planes($plans[$c]['dir'], $plans[$c]['centre'], $size, $this->cascadeSnapResolution($c));
            if ($planes === null) {
                return;
            }
            $sets[] = $planes;
            $texels[] = 2.0 * $size / $this->settings->shadowCascades->resolutionOf($c, $tierResolution);
        }
        $this->cascadePlaneSets = $sets;
        $this->cascadeTexelSizes = $texels;
    }

    /**
     * The sun draws each cascade renders: every draw whose mask has the cascade's
     * bit. A frame where every draw goes everywhere hands the one list to all
     * cascades (no copy). Also fills {@see shadowCascadeDrawStats()}.
     *
     * @param list<array{0: \VioMesh, 1: string|\VioInstanceBuffer, 2: int, 3?: bool, 4?: float, 5?: int}> $draws
     * @param list<int> $masks parallel to $draws, -1 = every cascade
     * @return list<list<array{0: \VioMesh, 1: string|\VioInstanceBuffer, 2: int, 3?: bool, 4?: float, 5?: int}>>
     */
    private function splitShadowDrawsByCascade(array $draws, array $masks): array
    {
        $count = count($this->cascadeSizes);
        $everywhere = true;
        foreach ($masks as $m) {
            if ($m !== -1 && $m !== (1 << $count) - 1) {
                $everywhere = false;
                break;
            }
        }
        $out = [];
        for ($c = 0; $c < $count; $c++) {
            if ($everywhere) {
                $out[] = $draws;
                continue;
            }
            $list = [];
            foreach ($draws as $i => $draw) {
                if ((($masks[$i] ?? -1) >> $c) & 1) {
                    $list[] = $draw;
                }
            }
            $out[] = $list;
        }
        $drawCounts = [];
        $instanceCounts = [];
        foreach ($out as $list) {
            $drawCounts[] = count($list);
            $n = 0;
            foreach ($list as $draw) {
                $n += $draw[2];
            }
            $instanceCounts[] = $n;
        }
        $this->cascadeDrawStats = ['draws' => $drawCounts, 'instances' => $instanceCounts];

        return $out;
    }

    /**
     * The shadow program that plays a baked vertex animation (shadow.vert with
     * PHPOLYGON_VAT): compiled on first use. False when this backend cannot read the
     * VAT or the program does not compile - baked casters then keep their old behaviour.
     */
    private function ensureShadowVatProgram(): bool
    {
        if (isset($this->shaderCache['shadow_vat'])) {
            return true;
        }
        if ($this->shadowVatFailed || !isset($this->shaderCache['shadow'])) {
            return false;
        }
        try {
            $vert = $this->loadShader('shadow.vert.glsl');
            if (ProcModeShaderRegistry::instanceParamsEnabled()) {
                $vert = self::withDefine($vert, 'PHPOLYGON_INSTANCE_PARAMS');
            }
            $this->compileShader('shadow_vat', self::withVat($vert), $this->loadShader('shadow.frag.glsl'));
        } catch (\RuntimeException $e) {
            $this->shadowVatFailed = true;
            fwrite(STDERR, "[VioRenderer3D] animated shadows unavailable: {$e->getMessage()}\n");
            return false;
        }

        return isset($this->shaderCache['shadow_vat']);
    }

    /**
     * Baked casters as depth draws: mesh, packed matrices, instance count, material
     * and the cascades they go into. A single DrawMesh is one instance whose
     * params ride in the matrix, as InstanceParams::matrix() puts them.
     *
     * @param list<array{0: DrawMesh|DrawMeshInstanced, 1: Material, 2: int}> $casters
     * @return list<array{0: \VioMesh, 1: string|\VioInstanceBuffer, 2: int, 3: Material, 4: int, 5: int}>
     */
    private function resolveVatShadowDraws(array $casters): array
    {
        $out = [];
        foreach ($casters as [$cmd, $mat, $mask]) {
            $mesh = $this->uploadMesh($cmd->meshId);
            if ($mesh === null) {
                continue;
            }
            if ($cmd instanceof DrawMeshInstanced) {
                [$data, $count, $first] = $this->resolveInstanceData($cmd->meshId, $mat, $cmd);
                $out[] = [$mesh, $data, $count, $mat, $mask, $first];
                continue;
            }
            $m = $cmd->modelMatrix->toArray();
            if ($cmd->params !== null) {
                $m[3] = $cmd->params[0] ?? 0.0;
                $m[7] = $cmd->params[1] ?? 0.0;
                $m[11] = $cmd->params[2] ?? 0.0;
            }
            $out[] = [$mesh, pack('f*', ...$m), 1, $mat, $mask, 0];
        }

        return $out;
    }

    /**
     * Draw the baked casters into the bound cascade with the animated shadow program.
     * Material uniforms and the VAT texture are set when the material changes.
     */
    private function drawVatShadowList(Mat4 $lightView, Mat4 $lightProj, int $cascade): void
    {
        $this->bindShadowPipeline('shadow_vat');
        vio_set_uniform($this->ctx, 'u_view', $lightView->toArray());
        vio_set_uniform($this->ctx, 'u_projection', $lightProj->toArray());
        vio_set_uniform($this->ctx, 'u_use_instancing', 1);
        vio_set_uniform($this->ctx, 'u_time', $this->globalTime);
        vio_set_uniform($this->ctx, 'u_foliage_wind', 0);
        vio_set_uniform($this->ctx, 'u_shadow_dapple', 0.0);
        $last = null;
        $ready = false;
        foreach ($this->shadowVatDraws as [$mesh, $data, $count, $mat, $mask, $first]) {
            if ((($mask >> $cascade) & 1) === 0) {
                continue;
            }
            if ($mat !== $last) {
                $last = $mat;
                $ready = false;
                $info = $mat->vatInfo;
                $vat = $mat->vatTexture !== null && count($info) >= 8 ? $this->resolveTexture($mat->vatTexture) : null;
                if ($vat !== null) {
                    vio_set_uniform($this->ctx, 'u_vat', [$info[0], $info[1], 1.0 + (($info[9] ?? 0.0) > 0.5 ? 1.0 : 0.0), (float) ($info[8] ?? 0.0)]);
                    vio_set_uniform($this->ctx, 'u_vat_min', [$info[2], $info[3], $info[4]]);
                    vio_set_uniform($this->ctx, 'u_vat_extent', [$info[5], $info[6], $info[7]]);
                    vio_set_uniform($this->ctx, 'u_vat_tex', self::VAT_SLOT);
                    vio_bind_texture($this->ctx, $vat, self::VAT_SLOT);
                    $ready = true;
                }
            }
            if ($ready) {
                $this->drawInstanced($mesh, $data, $count, $first);
            }
        }
    }

    /**
     * What the last sun shadow pass drew per cascade (index = cascade): instanced
     * draw calls and instances. Skinned characters and the local-light passes are
     * not counted. Empty before the first shadow pass.
     *
     * @return array{draws: list<int>, instances: list<int>}
     */
    public function shadowCascadeDrawStats(): array
    {
        return $this->cascadeDrawStats;
    }

    /**
     * Render depth-only shadow pass from the brightest directional light.
     *
     * @param list<SetDirectionalLight> $dirLights
     * @return bool Whether shadow map was rendered
     */
    private function renderShadowPass(RenderCommandList $commandList, array $dirLights): bool
    {
        $this->frameLocalShadowDraws = null;
        $this->sunCasterPlanes = null;
        if ($this->settings->shadowQuality === \PHPolygon\Rendering\Quality\ShadowQuality::Off) {
            return false;
        }
        if ($this->shadowTarget === null) {
            $this->initShadowMap();
        }
        if ($this->shadowTarget === null || empty($dirLights)) {
            return false;
        }

        // Find brightest directional light
        $lightDir = null;
        $lightIntensity = 0.0;
        foreach ($dirLights as $dl) {
            if ($dl->intensity > $lightIntensity) {
                $lightDir = $dl->direction;
                $lightIntensity = $dl->intensity;
            }
        }

        if ($lightDir === null || $lightIntensity < 0.05) {
            return false;
        }

        $shadowCenter = $this->currentViewMatrix?->inverse()->getTranslation();
        $shadowRes = $this->settings->shadowQuality->resolution();
        if ($shadowRes <= 0) {
            $shadowRes = self::SHADOW_MAP_RESOLUTION;
        }

        // CSM: render the scene once per cascade into its own target.
        //
        // Pre-pass (once): collect shadow casters. The individual (non-instanced)
        // casters are grouped by mesh and drawn instanced per cascade below, so no
        // per-caster bounding sphere or lateral cull is computed — instancing keeps
        // the draw count tiny, and drawing every caster into every cascade is free
        // on this CPU-bound path (off-box casters clip to the cascade ortho box;
        // the shadow result is identical to the old per-cascade-culled version).
        //
        // Instanced batches are tested once against the sun's caster volume: a
        // batch outside it clips away in all cascades, so it is neither resolved
        // nor drawn.
        $this->sunCasterPlanes = $this->sunCasterVolume($lightDir, $shadowCenter);
        $this->shadowCasterOrigin = $shadowCenter;
        $this->shadowVatDraws = [];
        $this->vatShadowsActive = $this->settings->shadowCascades->vatCasters && self::vatMode() > 0 && $this->ensureShadowVatProgram();
        $this->staticFrame = null;
        $this->staticCacheFrame = $this->settings->shadowCascades->staticCache && $this->shadowCacheReady();
        $notRendered = [];
        foreach ($this->cascadeSizes as $_size) {
            $notRendered[] = false;
        }
        $this->staticShadowStats = ['active' => $this->staticCacheFrame, 'rendered' => $notRendered];
        $plans = $this->planCascades($lightDir, $shadowCenter, $this->staticCacheFrame, $shadowRes);
        $this->prepareCascadeCulling($plans, $shadowRes);
        $shadowDraws = $this->collectShadowDraws($commandList);
        $cascadeDraws = $this->splitShadowDrawsByCascade($shadowDraws, $this->shadowDrawMasks);

        PerfProfiler::begin('render3d.shadow.draw');
        // One layered pass for every cascade (the draws it holds are the union of the cascades').
        $this->multiviewFrame = !$this->staticCacheFrame && $this->multiviewShadowsReady($shadowRes);
        if ($this->multiviewFrame) {
            $this->renderMultiviewCascades($plans, $shadowDraws, $this->settings->shadowCascades->resolutionOf(0, $shadowRes));
            $this->cascadeDrawStats = ['draws' => [count($shadowDraws), 0, 0], 'instances' => [array_sum(array_column($shadowDraws, 2)), 0, 0]];
        }
        $this->cascadeLightSpaceMatrices = [];
        // The batch records are built once for the union list and reused by every cascade that
        // draws all of it (the common case); a cascade with a culled subset goes out unbatched.
        $shadowRecords = $this->shadowBatchRecords($shadowDraws);
        foreach ($this->cascadeSizes as $cIdx => $orthoSize) {
            $target = $this->cascadeShadowTargets[$cIdx] ?? null;
            if ($target === null) continue;

            [$lightProj, $lightView] = $this->computeLightProjView($plans[$cIdx]['dir'], $plans[$cIdx]['centre'], $orthoSize, $this->cascadeSnapResolution($cIdx));
            // Sampling reconstructs depth from the combined matrix in mesh3d.frag.
            $this->cascadeLightSpaceMatrices[$cIdx] = $lightProj->multiply($lightView);

            $cascadeRes = $this->settings->shadowCascades->resolutionOf($cIdx, $shadowRes);
            // The cached static casters of this cascade, brought up to date and copied in below.
            $cached = $this->staticCacheFrame && $this->refreshStaticCascade($cIdx, $plans[$cIdx], $lightProj, $lightView, $cascadeRes);
            vio_bind_render_target($this->ctx, $target);
            vio_viewport($this->ctx, 0, 0, $cascadeRes, $cascadeRes);
            vio_clear($this->ctx, 1.0, 1.0, 1.0, 1.0);
            if ($cached) {
                $this->copyStaticShadow($cIdx);
            }
            if ($this->multiviewFrame) {
                $this->copyShadowLayer($cIdx);
            }

            $this->bindShadowPipeline();
            // Submit projection + view separately (not the combined matrix with
            // an identity projection) so vio's D3D12 clip/depth handling — which
            // keys off the projection matrix — applies just like the colour pass.
            vio_set_uniform($this->ctx, 'u_view', $lightView->toArray());
            vio_set_uniform($this->ctx, 'u_projection', $lightProj->toArray());

            // Individual casters grouped by mesh, then the instanced casters.
            // Every shadow draw is instanced: the flag is set once per cascade
            // (uniforms are sticky until the next pipeline bind).
            vio_set_uniform($this->ctx, 'u_use_instancing', 1);
            if (!$this->multiviewFrame) {
                $this->drawShadowList($cascadeDraws[$cIdx], count($cascadeDraws[$cIdx]) === count($shadowDraws) ? $shadowRecords : null);
            }
            $this->drawSkinnedShadows($lightView, $lightProj);
            if ($this->shadowVatDraws !== []) {
                $this->drawVatShadowList($lightView, $lightProj, $cIdx);
            }
        }

        PerfProfiler::end();

        vio_unbind_render_target($this->ctx);

        // Cascade 0 also fills the legacy single-map slot for cloud-shadow paths.
        return true;
    }

    // ----------------------------------------------------------------
    // SSAO — real depth+normal screen-space ambient occlusion
    // ----------------------------------------------------------------

    /**
     * True when real (G-buffer) SSAO should run this frame: the AO tier is
     * Medium/High (curvature-only at Off/Low) AND the backend is D3D — this is
     * the VIO/D3D12 ship path; OpenGL keeps its own mesh3d.frag (curvature AO)
     * and is intentionally untouched here. The AdaptiveTierStack downgrades
     * $settings->ambientOcclusion in place, so reading the live setting is all
     * the "downgraded below Medium" gate we need.
     */
    private function ssaoEnabledThisFrame(): bool
    {
        if (getenv('PHPOLYGON_SSAO') === '0') {
            return false; // escape hatch for A/B testing
        }
        return $this->settings->ambientOcclusion->usesGbuffer()
            && $this->screenSpaceEffectsSupported()
            && self::ssaoRunsOn($this->conventions()->name());
    }

    /**
     * True when real (ray-marched) SSR should run this frame: the SSR tier is
     * Low/High AND the backend is D3D AND the scene renders into the FP16 HDR
     * offscreen target (the ray-march samples that linear HDR colour). Like
     * SSAO, the AdaptiveTierStack downgrades $settings->ssr in place, so reading
     * the live tier IS the "downgraded to Off" gate. SSR additionally needs the
     * HDR scene target — without it there is no linear scene colour to reflect
     * (and bloom would be operating on tonemapped LDR), so SSR rides the same
     * HDR gate as bloom; off the HDR path the forward wetness surrogate is used.
     */
    private function ssrEnabledThisFrame(): bool
    {
        if (getenv('PHPOLYGON_SSR') === '0') {
            return false; // escape hatch for A/B testing
        }
        return $this->settings->ssr->usesRaymarch()
            && $this->screenSpaceEffectsSupported()
            && $this->sceneTargetIsHdr();
    }

    /**
     * The FP16 G-buffer (view normal + reflectivity + linear depth) is shared by
     * SSAO and SSR — build it when EITHER effect is active this frame.
     */
    private function gbufferNeededThisFrame(): bool
    {
        return $this->ssaoEnabledThisFrame() || $this->ssrEnabledThisFrame()
            || $this->sdfAoEnabledThisFrame() || $this->settings->screenSpaceGi || $this->settings->screenSpaceSss
            || $this->bakedLightEnabledThisFrame();
    }

    /**
     * Render the SSAO chain into the half-res blur target:
     *   1. G-buffer  : opaque geometry -> view normal (rgb) + linear depth (a)
     *   2. SSAO      : hemisphere kernel occlusion -> half-res AO (R)
     *   3. Blur      : 4x4 box blur -> half-res blurred AO (R)
     *
     * Mirrors the shadow pass's "bind my own target, draw, unbind" structure so
     * the caller can run it between the shadow pass and the scene-target bind.
     * Sets $this->ssaoActiveThisFrame for uploadSsaoUniforms() to consume.
     *
     * @param list<object>                                                      $commands   same command list as the forward pass
     * @param array{waveAmplitude: float, waveFrequency: float, wavePhase: float} $frameState frame-global lighting/fog/wave state (only the wave keys are read here)
     */
    private function renderSsaoPass(array $commands, array $frameState): void
    {
        $this->ssaoActiveThisFrame = false;

        // Build the G-buffer when EITHER SSAO or SSR needs it. The SSAO occlusion
        // + blur sub-passes below run only when SSAO itself is enabled; SSR reads
        // the same G-buffer in renderSsrPass() after the scene draws.
        if (!$this->gbufferNeededThisFrame()
            || $this->currentViewMatrix === null
            || $this->currentProjectionMatrix === null
            || $this->screenQuad === null) {
            return;
        }

        // Capture nullable matrices locally so the intervening method calls
        // (ensureSsaoTargets / bindGbufferPipeline) don't re-widen them to null.
        $viewMatrix = $this->currentViewMatrix;
        $projMatrix = $this->currentProjectionMatrix;

        $this->ensureSsaoTargets(true);
        $gbuffer = $this->gbufferTarget;
        $ssao    = $this->ssaoTarget;
        $blur    = $this->ssaoBlurTarget;
        if ($gbuffer === null || $ssao === null || $blur === null) {
            return; // backend refused an RT; forward pass falls back to white AO
        }

        $fullW = max(1, $this->gbufferWidth);
        $fullH = max(1, $this->gbufferHeight);
        $halfW = max(1, (int) ($fullW / 2));
        $halfH = max(1, (int) ($fullH / 2));

        // --- 1. G-buffer (full-res): view normal + linear view depth ---------
        // Clear to (0,0,0,0): alpha 0 marks "sky / no geometry" so the SSAO pass
        // masks it out. Depth test on; same opaque geometry as the forward pass.
        vio_bind_render_target($this->ctx, $gbuffer);
        vio_viewport($this->ctx, 0, 0, $fullW, $fullH);
        vio_clear($this->ctx, 0, 0, 0, 0);
        $this->bindGbufferPipeline();
        vio_set_uniform($this->ctx, 'u_view', $viewMatrix->toArray());
        vio_set_uniform($this->ctx, 'u_projection', $projMatrix->toArray());
        vio_set_uniform($this->ctx, 'u_time', $this->globalTime);
        $this->uploadInstanceMotion();
        // Frame-global vertex-animation state (water swell + wind). These come
        // from the SetWaveAnimation / SetWind commands, not per-material — set
        // them ONCE so the G-buffer water surface deforms exactly like the
        // forward pass's water draw (uploadFrameUniforms feeds the same values
        // there). Per-material toggles (u_vertex_anim, cloth) are set per draw.
        vio_set_uniform($this->ctx, 'u_wave_amplitude', $frameState['waveAmplitude']);
        vio_set_uniform($this->ctx, 'u_wave_frequency', $frameState['waveFrequency']);
        vio_set_uniform($this->ctx, 'u_wave_phase', $frameState['wavePhase']);
        vio_set_uniform($this->ctx, 'u_wind_direction', $this->windDirection);
        vio_set_uniform($this->ctx, 'u_wind_intensity', $this->windIntensity);
        vio_set_uniform($this->ctx, 'u_foliage_motion', $this->foliageMotion);
        vio_set_uniform($this->ctx, 'u_foliage_fade', $this->foliageFade);
        $this->uploadGrassFrameUniforms();
        // Global rain wetness feeds the G-buffer reflectivity (channel b) so wet
        // ground after rain catches the SSR reflection. Per-material wetness /
        // metallic / roughness are pushed per draw in applyGbufferVertexAnim.
        vio_set_uniform($this->ctx, 'u_rain_wetness', $this->rainWetness);
        vio_set_uniform($this->ctx, 'u_rain_dry_below', $this->rainDryBelow);
        vio_set_uniform($this->ctx, 'u_rain_walls', $this->rainWalls);
        // The G-buffer now stores raw LINEAR view depth in the FP16 alpha channel
        // (world units), so there is no normalisation range to share with the SSAO
        // pass any more — both sides read depth directly.

        foreach ($commands as $cmd) {
            if ($cmd instanceof DrawMesh) {
                if ($cmd->excludeFromGbuffer) {
                    continue; // dynamic object opted out of SSAO/SDF-AO/SSR
                }
                $material = MaterialRegistry::get($cmd->materialId);
                if ($material === null || $material->alpha < 1.0) {
                    continue;
                }
                $this->drawGbufferMesh($cmd->meshId, $material, $cmd->modelMatrix, $cmd->materialId);
            } elseif ($cmd instanceof DrawMeshInstanced) {
                $material = MaterialRegistry::get($cmd->materialId);
                if ($material === null || $material->alpha < 1.0) {
                    continue;
                }
                $this->drawGbufferMeshInstanced($cmd, $material);
            }
        }
        vio_unbind_render_target($this->ctx);
        $this->gpuMark('gbuffer');

        // SSAO occlusion + blur run only when SSAO is enabled; an SSR-only frame
        // skips them (the G-buffer is enough for the SSR pass). The water-append
        // below runs regardless, so do it after this block via a goto-free split.
        if ($this->ssaoEnabledThisFrame()) {
            $this->renderSsaoOcclusion(vio_render_target_texture($gbuffer), $ssao, $blur, $halfW, $halfH);
        }

        // Reflective TRANSPARENT surfaces (water) into the G-buffer — AFTER SSAO
        // has consumed the opaque-only G-buffer, so SSAO is byte-for-byte
        // unaffected, but the SSR pass (which runs later) sees water depth /
        // normal / reflectivity and can reflect off it. Gated on SSR being on.
        if ($this->ssrEnabledThisFrame()) {
            $this->appendReflectiveTransparentToGbuffer($commands, $gbuffer, $fullW, $fullH);
        }
    }

    /**
     * SSAO occlusion + blur sub-passes (extracted so an SSR-only frame can skip
     * them while still building/using the shared G-buffer). Sets
     * ssaoActiveThisFrame on success.
     */
    private function renderSsaoOcclusion(
        VioTexture $gbufferTex,
        VioRenderTarget $ssao,
        VioRenderTarget $blur,
        int $halfW,
        int $halfH,
    ): void {
        // Re-assert the invariants the caller (renderSsaoPass) already checked so
        // the matrix/quad uses below are statically non-null.
        if ($this->currentProjectionMatrix === null || $this->screenQuad === null) {
            return;
        }
        // Capture locally so the bindPostProcessPipeline() calls below don't
        // re-widen the nullable property/matrix in PHPStan's view.
        $screenQuad = $this->screenQuad;

        // --- 2. SSAO (half-res) -----------------------------------------------
        $proj = $this->currentProjectionMatrix->toArray(); // column-major
        $proj00 = $proj[0];  // projection[0][0]
        $proj11 = $proj[5];  // projection[1][1]
        // UV.v vs view +Y: the G-buffer is sampled with the quad's pre-flipped
        // v (postprocess.vert), so on the y-down D3D render targets the view +Y
        // axis runs opposite the sampled UV.v. Flip ndc.y accordingly.
        $uvFlipY = $this->conventions()->flipRenderTargetClipY() ? -1.0 : 1.0;
        $tier = $this->settings->ambientOcclusion;

        vio_bind_render_target($this->ctx, $ssao);
        vio_viewport($this->ctx, 0, 0, $halfW, $halfH);
        vio_clear($this->ctx, 1, 1, 1, 1);
        $this->bindPostProcessPipeline('ssao');
        vio_bind_texture($this->ctx, $gbufferTex, 0);
        vio_set_uniform($this->ctx, 'u_gbuffer', 0);
        vio_set_uniform($this->ctx, 'u_noise_scale', [$halfW / 4.0, $halfH / 4.0]);
        vio_set_uniform($this->ctx, 'u_proj00', $proj00);
        vio_set_uniform($this->ctx, 'u_proj11', $proj11);
        vio_set_uniform($this->ctx, 'u_uv_flip_y', $uvFlipY);
        vio_set_uniform($this->ctx, 'u_radius', $tier->ssaoRadius());
        vio_set_uniform($this->ctx, 'u_bias', 0.025);
        vio_set_uniform($this->ctx, 'u_intensity', $tier->ssaoIntensity());
        vio_set_uniform($this->ctx, 'u_power', $tier->ssaoPower());
        vio_set_uniform($this->ctx, 'u_filter_in_shader', self::ssaoFiltersInShader($this->conventions()->name()) ? 1 : 0);
        // Temporal SSAO: the golden angle per frame walks the noise through every rotation.
        vio_set_uniform($this->ctx, 'u_noise_angle', $this->settings->temporalSsao ? fmod($this->ssaoFrame++ * 2.39996, 6.2831853) : 0.0);
        vio_draw($this->ctx, $screenQuad);
        vio_unbind_render_target($this->ctx);

        // --- 3. Blur (half-res): 4x4 box to remove the rotation noise ----------
        vio_bind_render_target($this->ctx, $blur);
        vio_viewport($this->ctx, 0, 0, $halfW, $halfH);
        vio_clear($this->ctx, 1, 1, 1, 1);
        $this->bindPostProcessPipeline('ssao_blur');
        vio_bind_texture($this->ctx, vio_render_target_texture($ssao), 0);
        vio_set_uniform($this->ctx, 'u_source', 0);
        vio_set_uniform($this->ctx, 'u_texel', [1.0 / $halfW, 1.0 / $halfH]);
        vio_draw($this->ctx, $screenQuad);
        vio_unbind_render_target($this->ctx);
        if ($this->settings->temporalSsao) {
            $this->accumulateSsao($blur, $halfW, $halfH, $screenQuad);
        }

        $this->ssaoActiveThisFrame = true;
        $this->gpuMark('ssao');
    }

    /**
     * Append reflective TRANSPARENT surfaces (water) into the existing G-buffer
     * for the SSR pass. The opaque G-buffer is already populated (and SSAO has
     * read it), so we re-bind WITHOUT clearing — preserving the opaque depth so
     * water depth-tests correctly against it — and draw only water (proc_mode 2
     * = ocean, 11 = pool). Water's depth/normal/reflectivity then exist in the
     * G-buffer where it's the front surface, which is exactly where SSR needs to
     * reflect. SSAO already finished, so it is byte-for-byte unaffected.
     *
     * Depth write must be ON so a later water fragment doesn't lose to nothing,
     * but the opaque depth is preserved (no clear). bindGbufferPipeline already
     * uses depth_test=true; that pipeline writes depth, which is what we want.
     *
     * @param list<object> $commands same command list as the forward pass
     */
    private function appendReflectiveTransparentToGbuffer(
        array $commands,
        VioRenderTarget $gbuffer,
        int $fullW,
        int $fullH,
    ): void {
        if ($this->currentViewMatrix === null || $this->currentProjectionMatrix === null) {
            return;
        }
        // Capture locally: the bindGbufferPipeline() call below would otherwise
        // re-widen the nullable matrix properties in PHPStan's view.
        $viewMatrix = $this->currentViewMatrix;
        $projMatrix = $this->currentProjectionMatrix;

        // Collect water draws first so we can skip the whole pass (and its
        // bind/unbind) when the scene has no reflective transparent surface.
        $waterDraws = [];
        foreach ($commands as $cmd) {
            if ($cmd instanceof DrawMesh) {
                $material = MaterialRegistry::get($cmd->materialId);
                if ($material === null || $material->alpha >= 1.0) {
                    continue;
                }
                if (!$this->isReflectiveTransparent($cmd->materialId)) {
                    continue;
                }
                $waterDraws[] = [$cmd, $material];
            } elseif ($cmd instanceof DrawMeshInstanced) {
                $material = MaterialRegistry::get($cmd->materialId);
                if ($material === null || $material->alpha >= 1.0) {
                    continue;
                }
                if (!$this->isReflectiveTransparent($cmd->materialId)) {
                    continue;
                }
                $waterDraws[] = [$cmd, $material];
            }
        }
        if ($waterDraws === []) {
            return;
        }

        // Re-bind the G-buffer WITHOUT clearing — preserve opaque colour+depth.
        vio_bind_render_target($this->ctx, $gbuffer);
        vio_viewport($this->ctx, 0, 0, $fullW, $fullH);
        $this->bindGbufferPipeline();
        vio_set_uniform($this->ctx, 'u_view', $viewMatrix->toArray());
        vio_set_uniform($this->ctx, 'u_projection', $projMatrix->toArray());
        vio_set_uniform($this->ctx, 'u_rain_wetness', $this->rainWetness);
        vio_set_uniform($this->ctx, 'u_rain_dry_below', $this->rainDryBelow);
        vio_set_uniform($this->ctx, 'u_rain_walls', $this->rainWalls);

        foreach ($waterDraws as [$cmd, $material]) {
            if ($cmd instanceof DrawMesh) {
                $this->drawGbufferMesh($cmd->meshId, $material, $cmd->modelMatrix, $cmd->materialId);
            } else {
                $this->drawGbufferMeshInstanced($cmd, $material);
            }
        }
        vio_unbind_render_target($this->ctx);
        $this->gpuMark('gbuffer');
    }

    /**
     * Whether a (transparent) material is a reflective water surface that SSR
     * should reflect off — proc_mode 2 (ocean) or 11 (pool). Other transparent
     * materials (glass, foliage cards, particles) are deliberately excluded to
     * keep the SSR water case clean and conservative.
     */
    private function isReflectiveTransparent(string $materialId): bool
    {
        return ProcModeRegistry::isReflectiveWater($materialId);
    }

    /**
     * Real screen-space reflections: ray-march the FP16 G-buffer (built by
     * renderSsaoPass) against the HDR scene colour, then composite the reflection
     * back over the scene offscreen target BEFORE bloom/tonemap.
     *
     * Must run AFTER the opaque + transparent scene passes (so $sceneTex holds
     * the rendered HDR colour) and AFTER the G-buffer is built, but BEFORE the
     * offscreen target is presented (bloom extracts from the SSR-composited
     * scene, so reflected highlights bloom). The scene offscreen target is
     * currently BOUND on entry; we unbind it to read its colour, do two passes,
     * and re-bind it as the composite RT (alpha-blending the separate ssr target
     * over it — no read+write of the same resource).
     */
    private function renderSsrPass(?VioTexture $gbufferTex = null): void
    {
        if (!$this->ssrEnabledThisFrame()
            || $this->currentProjectionMatrix === null
            || $this->screenQuad === null
            || $this->offscreenTarget === null) {
            return;
        }

        // Capture nullable properties locally: the intervening method calls below
        // (ensureSsrTarget / bindPostProcessPipeline / …) would otherwise re-widen
        // the properties back to nullable in PHPStan's view.
        $offscreen   = $this->offscreenTarget;
        $screenQuad  = $this->screenQuad;
        $projMatrix  = $this->currentProjectionMatrix;

        if ($gbufferTex === null && $this->gbufferTarget !== null) {
            $gbufferTex = vio_render_target_texture($this->gbufferTarget);
        }
        if ($gbufferTex === null) {
            return; // G-buffer wasn't built (backend refused an RT)
        }
        $this->ensureSsrTarget();
        $ssr = $this->ssrTarget;
        if ($ssr === null) {
            return;
        }

        $sceneTex = $offscreen->texture();
        if ($sceneTex === null) {
            return;
        }

        $w = max(1, $this->ssrWidth);
        $h = max(1, $this->ssrHeight);

        $proj   = $projMatrix->toArray();
        $proj00 = $proj[0];
        $proj11 = $proj[5];
        // Same UV.v <-> view +Y reconciliation the SSAO pass uses.
        $uvFlipY = $this->conventions()->flipRenderTargetClipY() ? -1.0 : 1.0;
        $tier = $this->settings->ssr;

        // --- 1. Ray-march into the SSR target ---------------------------------
        // The scene offscreen target is bound on entry; unbind so its colour can
        // be sampled as an SRV (reading + writing the same target is illegal on
        // D3D12). The composite below re-binds it.
        $offscreen->unbind();

        vio_bind_render_target($this->ctx, $ssr);
        vio_viewport($this->ctx, 0, 0, $w, $h);
        // Clear to 0 (rgb=0, a=0): a miss leaves weight 0 → composite no-ops.
        vio_clear($this->ctx, 0, 0, 0, 0);
        $this->bindPostProcessPipeline('ssr', true); // FP16 target → hdr PSO
        vio_bind_texture($this->ctx, $gbufferTex, 0);
        vio_set_uniform($this->ctx, 'u_gbuffer', 0);
        vio_bind_texture($this->ctx, $sceneTex, 1);
        vio_set_uniform($this->ctx, 'u_scene', 1);
        vio_set_uniform($this->ctx, 'u_proj00', $proj00);
        vio_set_uniform($this->ctx, 'u_proj11', $proj11);
        vio_set_uniform($this->ctx, 'u_uv_flip_y', $uvFlipY);
        vio_set_uniform($this->ctx, 'u_steps', $tier->rayMarchSteps());
        vio_set_uniform($this->ctx, 'u_refine', $tier->refineSteps());
        vio_set_uniform($this->ctx, 'u_thickness', $tier->rayThickness());
        vio_set_uniform($this->ctx, 'u_max_dist', $tier->maxDistance());
        vio_set_uniform($this->ctx, 'u_strength', $tier->intensity());
        vio_draw($this->ctx, $screenQuad);
        vio_unbind_render_target($this->ctx);

        // --- 2. Composite: alpha-blend the reflection over the scene ----------
        // Re-bind the scene offscreen target and draw the ssr target over it with
        // VIO_BLEND_ALPHA: scene' = ssr.rgb*ssr.a + scene*(1-ssr.a). Reads the
        // SEPARATE ssr target (SRV) while writing the scene target (RTV) — no
        // hazard. Stays in linear HDR space so reflected highlights bloom.
        $offscreen->bindForDraw();
        vio_viewport($this->ctx, 0, 0,
            $offscreen->width(), $offscreen->height());
        $this->bindSsrCompositePipeline();
        vio_bind_texture($this->ctx, vio_render_target_texture($ssr), 0);
        vio_set_uniform($this->ctx, 'u_ssr', 0);
        vio_draw($this->ctx, $screenQuad);
        $this->gpuMark('ssr');
        // Leave the offscreen target bound — render() already finished its draws
        // and presentOffscreenIfActive() will unbind + resolve it.
    }

    /**
     * SSR composite pipeline: fullscreen, depth-test off, ALPHA blend, FP16 PSO
     * (the scene target it draws into is FP16). On D3D12 the PSO RTV format must
     * match the bound HDR target. Cached once.
     */
    private function bindSsrCompositePipeline(): void
    {
        $key = 'postprocess:ssr_composite:hdr:alpha';
        if (!isset($this->pipelineCache[$key])) {
            $pipeline = $this->createPipeline([
                'shader' => $this->shaderCache['ssr_composite'],
                'depth_test' => false,
                'cull_mode' => VIO_CULL_NONE,
                'blend' => VIO_BLEND_ALPHA,
                'hdr' => true,
            ]);
            if ($pipeline === false) {
                return;
            }
            $this->pipelineCache[$key] = $pipeline;
        }
        vio_bind_pipeline($this->ctx, $this->pipelineCache[$key]);
    }

    /**
     * (Re)allocate the full-res FP16 SSR target. FP16 so reflected HDR highlights
     * (>1) survive into the composite + bloom. Rebuilt when the backbuffer size
     * changes — same trigger as the G-buffer / bloom targets.
     */
    private function ensureSsrTarget(): void
    {
        $w = max(1, $this->backbufferWidth);
        $h = max(1, $this->backbufferHeight);
        if ($this->ssrTarget !== null && $this->ssrWidth === $w && $this->ssrHeight === $h) {
            return;
        }
        $this->ssrTarget = vio_render_target($this->ctx, ['width' => $w, 'height' => $h, 'hdr' => true]) ?: null;
        $this->ssrWidth  = $w;
        $this->ssrHeight = $h;
    }

    /**
     * Bind the blurred AO texture (or a 1x1 white fallback) and the SSAO gate
     * uniforms onto the currently bound forward shader. ALWAYS binds the AO
     * sampler — leaving the declared u_ssao_map sampler unbound reads as an empty
     * SRV on D3D12 (the dark-disc failure mode). The GL slot is SSAO_SAMPLER_SLOT
     * (1), which php-vio remaps to the cross-compiler's t-register for u_ssao_map
     * (t1: the 2nd regular sampler after albedo t0; clear of shadows at t4-t7).
     */
    private function uploadSsaoUniforms(): void
    {
        $uniforms = !($this->perfProgramCache && $this->programHolds('ssao'));
        $this->markProgram('ssao');
        // MRT path: the AO map does not exist yet (SSAO runs after the geometry
        // and compositeMrt() applies it). u_ssao_enabled then means "real SSAO
        // will be applied" so mesh3d.frag skips its curvature-AO fallback; the
        // sampler gets the white placeholder (the shader never reads it).
        if ($this->mrtThisFrame) {
            $this->ensureWhiteTexture();
            if ($this->whiteTexture !== null) {
                vio_bind_texture($this->ctx, $this->whiteTexture, self::SSAO_SAMPLER_SLOT);
                if ($uniforms) {
                    vio_set_uniform($this->ctx, 'u_ssao_map', self::SSAO_SAMPLER_SLOT);
                }
            }
            if ($uniforms) {
                vio_set_uniform($this->ctx, 'u_ssao_enabled', $this->ssaoEnabledThisFrame() ? 1 : 0);
                vio_set_uniform($this->ctx, 'u_ssao_uv_flip_y', 1.0);
            }
            return;
        }

        $enabled = $this->ssaoActiveThisFrame && $this->ssaoBlurTarget !== null;

        if ($enabled) {
            $aoTex = vio_render_target_texture($this->ssaoBlurTarget);
        } else {
            $this->ensureWhiteTexture();
            $aoTex = $this->whiteTexture;
        }

        if ($aoTex !== null) {
            vio_bind_texture($this->ctx, $aoTex, self::SSAO_SAMPLER_SLOT);
            if ($uniforms) {
                vio_set_uniform($this->ctx, 'u_ssao_map', self::SSAO_SAMPLER_SLOT);
            }
        }
        if (!$uniforms) {
            return;
        }
        vio_set_uniform($this->ctx, 'u_ssao_enabled', $enabled ? 1 : 0);
        // u_ssao_uv_flip_y is no longer read by mesh3d.frag — the AO map is now
        // sampled directly by normalised gl_FragCoord with NO v flip, because the
        // fullscreen SSAO/blur passes already store it in the same orientation as
        // every other RT (postprocess.vert's pre-flip reconciles NDC vs the
        // top-left texel origin at write time). Flipping again in the forward
        // consume double-counted that and applied AO vertically mirrored (the
        // outline-seam artifact). The upload is kept so the declared uniform still
        // resolves; the value is inert.
        vio_set_uniform(
            $this->ctx,
            'u_ssao_uv_flip_y',
            $this->conventions()->flipRenderTargetClipY() ? -1.0 : 1.0,
        );
    }

    /** Graphics pipeline for the G-buffer pass: gbuffer shader, depth test on. */
    private function bindGbufferPipeline(): void
    {
        $key = 'gbuffer';
        if (!isset($this->pipelineCache[$key])) {
            $pipeline = $this->createPipeline([
                'shader' => $this->shaderCache['gbuffer'],
                'depth_test' => true,
                'cull_mode' => VIO_CULL_NONE,
                'blend' => VIO_BLEND_NONE,
                // The G-buffer target is FP16 (hdr below). On D3D12 the PSO's RTV
                // format must match the bound target, so request hdr output here —
                // otherwise the draw is dropped with "render target format does not
                // match". No-op on backends that derive the format from the target.
                'hdr' => true,
            ]);
            if ($pipeline === false) {
                return;
            }
            $this->pipelineCache[$key] = $pipeline;
        }
        vio_bind_pipeline($this->ctx, $this->pipelineCache[$key]);
    }

    /** Draw one mesh into the G-buffer (mirrors drawMeshCommand's transforms). */
    private function drawGbufferMesh(string $meshId, Material $material, Mat4 $modelMatrix, string $materialId): void
    {
        $mesh = $this->uploadMesh($meshId);
        if ($mesh === null) {
            return;
        }
        vio_set_uniform($this->ctx, 'u_model', $modelMatrix->toArray());
        vio_set_uniform($this->ctx, 'u_use_instancing', 0);
        vio_set_uniform($this->ctx, 'u_normal_matrix', $this->computeNormalMatrix($modelMatrix));

        // Replay just the vertex-animation material state the G-buffer vert reads
        // so animated water/cloth write the SAME deformed position as the forward
        // pass (otherwise AO haloes at those surfaces).
        $this->applyGbufferVertexAnim($material, $materialId);
        $this->bindMeshAabb($meshId);
        vio_draw($this->ctx, $mesh);
    }

    /** Draw one instanced mesh into the G-buffer (mirrors drawMeshInstancedCommand). */
    private function drawGbufferMeshInstanced(DrawMeshInstanced $cmd, Material $material): void
    {
        // Storage-buffer instances (GPU-simulated) stay out of the forward
        // G-buffer: gbuffer.vert reads instance matrices from vertex attributes
        // only, and small self-lit instances such as particles gain nothing from
        // SSAO / SSR. The MRT scene pass writes them through the storage program.
        if ($cmd->storageBuffer !== null) {
            return;
        }
        $instanceCount = $cmd->instanceCount >= 0 ? $cmd->instanceCount : count($cmd->matrices);
        if ($instanceCount <= 0) {
            return;
        }
        $mesh = $this->uploadMesh($cmd->meshId);
        if ($mesh === null) {
            return;
        }
        $this->applyGbufferVertexAnim($material, $cmd->materialId);
        $this->bindMeshAabb($cmd->meshId);
        vio_set_uniform($this->ctx, 'u_use_instancing', 1);
        [$packed, $count, $first] = $this->resolveInstanceData($cmd->meshId, $material, $cmd);
        $this->drawInstanced($mesh, $packed, $count, $first);
        vio_set_uniform($this->ctx, 'u_use_instancing', 0);
    }

    /**
     * Per-draw vertex-animation toggles that gbuffer.vert.glsl consumes (the
     * water-animation switch and cloth-sway params) PLUS the per-material
     * reflectivity inputs that gbuffer.frag.glsl folds into the G-buffer's blue
     * channel (metallic / roughness / wetness). Mirrors the corresponding writes
     * in applyMaterial() so the G-buffer geometry deforms identically to the
     * forward pass and the SSR reflectivity matches the surface. The frame-global
     * wave / wind / rain values are set once in renderSsaoPass(), not here.
     */
    private function applyGbufferVertexAnim(Material $material, string $materialId): void
    {
        $procMode = $material->grass ? 0 : ProcModeRegistry::resolve($materialId);
        vio_set_uniform($this->ctx, 'u_vertex_anim', $procMode === 2 ? 1 : 0);
        // gbuffer.frag uses u_proc_mode to apply the ocean's shoreline fade to
        // reflectivity (so the invisible inner ocean plane doesn't make the dry
        // beach reflect under SSR). Mirrors the forward path's u_proc_mode.
        vio_set_uniform($this->ctx, 'u_proc_mode', $procMode);
        vio_set_uniform($this->ctx, 'u_cloth', $material->cloth ? 1 : 0);
        vio_set_uniform($this->ctx, 'u_cloth_strength', $material->clothStrength);
        vio_set_uniform($this->ctx, 'u_cloth_frequency', $material->clothFrequency);
        vio_set_uniform($this->ctx, 'u_cloth_phase', $material->clothPhase);
        vio_set_uniform($this->ctx, 'u_cloth_anchor_top', $material->clothAnchorTop ? 1 : 0);
        vio_set_uniform($this->ctx, 'u_foliage_wind', $material->foliageWind ? 1 : 0);
        foreach (BodyWave::uniforms($material->bodyWave) as $name => $value) {
            vio_set_uniform($this->ctx, $name, $value);
        }
        vio_set_uniform($this->ctx, 'u_wind_flutter', $material->windFlutter);
        vio_set_uniform($this->ctx, 'u_foliage_tufts', $material->windTufts ? 1 : 0);
        vio_set_uniform($this->ctx, 'u_two_sided', $material->twoSided && $material->alpha >= 1.0 ? 1 : 0);
        vio_set_uniform($this->ctx, 'u_grass', $material->grass ? 1 : 0);
        vio_set_uniform($this->ctx, 'u_grass_bend', $material->grassBend);

        // SSR reflectivity inputs (gbuffer.frag combines these into channel b).
        // Water (procMode 2 / 11) is the headline reflective surface; give it a
        // strong wetness floor so calm water mirrors even with a high authored
        // roughness, while still letting metals/wet props reflect via material.
        $wetness = $material->wetness;
        if ($procMode === 2 || $procMode === 11) {
            $wetness = max($wetness, 0.85);
        }
        vio_set_uniform($this->ctx, 'u_metallic', $material->metallic);
        vio_set_uniform($this->ctx, 'u_roughness', $material->roughness);
        vio_set_uniform($this->ctx, 'u_wetness', $wetness);
    }

    /**
     * (Re)allocate the SSAO targets to match the current backbuffer. G-buffer is
     * full-res RGBA16F (hdr); SSAO + blur are half-res (the AO is blurred, so
     * half-res is invisible and ~4x cheaper). Rebuilt whenever the backbuffer
     * size changes — same trigger as ensureBloomTargets().
     */
    private function ensureSsaoTargets(bool $withGbuffer = true): void
    {
        $fw = max(1, $this->backbufferWidth);
        $fh = max(1, $this->backbufferHeight);
        if ($this->ssaoTarget !== null && $this->ssaoBlurTarget !== null
            && (!$withGbuffer || $this->gbufferTarget !== null)
            && $this->gbufferWidth === $fw && $this->gbufferHeight === $fh) {
            return;
        }
        $hw = max(1, (int) ($fw / 2));
        $hh = max(1, (int) ($fh / 2));
        // G-buffer is full-res RGBA16F (hdr => true): RGB = normalized VIEW-space
        // normal, A = linear VIEW depth at full FP16 precision (see
        // gbuffer.frag.glsl / ssao.frag.glsl). FP16 needs php-vio's hdr render
        // target AND an hdr-output G-buffer pipeline (bindGbufferPipeline) so the
        // D3D12 PSO RTV format matches the bound target. SSAO + blur stay default
        // RGBA8 (LDR) — the AO is a single 0..1 value in R, no FP16 needed.
        // MRT path: the G-buffer lives in the scene MRT target (attachment 3);
        // only the forward path needs the separate full-res target.
        $this->gbufferTarget   = $withGbuffer
            ? (vio_render_target($this->ctx, ['width' => $fw, 'height' => $fh, 'hdr' => true]) ?: null)
            : null;
        $this->ssaoTarget      = vio_render_target($this->ctx, ['width' => $hw, 'height' => $hh]) ?: null;
        $this->ssaoBlurTarget  = vio_render_target($this->ctx, ['width' => $hw, 'height' => $hh]) ?: null;
        $this->gbufferWidth  = $fw;
        $this->gbufferHeight = $fh;
    }

    /**
     * Lazy-create the 1x1 white texture bound to u_ssao_map when SSAO is off.
     * A solid-white AO map means "fully unoccluded" — so even if a fragment
     * sampled it, ao would be unchanged. Its real job is to keep the declared
     * sampler BOUND on D3D12 (an unbound SRV reads garbage / triggers the
     * dark-disc failure mode).
     */
    private function ensureWhiteTexture(): void
    {
        if ($this->whiteTexture !== null) {
            return;
        }
        // Raw 1x1 RGBA texture: vio_texture's raw form takes binary 'data'
        // (w*h*4 bytes), not a pixel array. White = (255,255,255,255).
        $tex = vio_texture($this->ctx, [
            'data' => pack('C*', 255, 255, 255, 255),
            'width' => 1,
            'height' => 1,
        ]);
        if ($tex !== false) {
            $this->whiteTexture = $tex;
        }
    }

    /**
     * Build the shadow light's projection and view matrices separately so the
     * shadow pass can submit them as u_projection / u_view (mirroring the
     * colour pass) rather than folding the combined matrix into u_view with an
     * identity projection. This keeps vio's D3D12 clip-space / depth-range
     * handling — which keys off the projection matrix — on the same code path
     * for both passes. (Math-identical to the combined form on GL.)
     *
     * NOTE: this split was once suspected of causing the cascade-0 "dark disc"
     * on D3D12. It was not — the disc was u_shadow_map sharing cascade 0's
     * texture unit (see uploadShadowUniforms). The split is retained because it
     * is the cleaner form.
     *
     * @return array{0: Mat4, 1: Mat4} [projection, view]
     */
    private function computeLightProjView(Vec3 $sunDirection, ?Vec3 $cameraTarget = null, ?float $orthoSize = null, ?int $snapResolution = null): array
    {
        $len = sqrt($sunDirection->x ** 2 + $sunDirection->y ** 2 + $sunDirection->z ** 2);
        if ($len < 0.001) {
            return [Mat4::identity(), Mat4::identity()];
        }
        $dx = $sunDirection->x / $len;
        $dy = $sunDirection->y / $len;
        $dz = $sunDirection->z / $len;

        $center = $cameraTarget ?? Vec3::zero();
        $s = $orthoSize ?? self::SHADOW_ORTHO_SIZE;

        if ($cameraTarget !== null) {
            $resolution = $snapResolution ?? self::SHADOW_MAP_RESOLUTION;
            $worldUnitsPerTexel = (2.0 * $s) / $resolution;
            $center = new Vec3(
                round($center->x / $worldUnitsPerTexel) * $worldUnitsPerTexel,
                round($center->y / $worldUnitsPerTexel) * $worldUnitsPerTexel,
                round($center->z / $worldUnitsPerTexel) * $worldUnitsPerTexel,
            );
        }

        // Size the light frustum to THIS cascade. The old code put the light
        // a fixed 80 units back and used the same [0.5, 200] depth slab for
        // every cascade — so the small near cascade (s=15, a 30 m box) packed
        // its depth comparison into a 200 m range, collapsing bias-to-world
        // resolution. Backing the light off by the cascade extent + caster
        // headroom and bracketing near/far to the cascade restores a sane
        // bias-to-world ratio without changing the (fixed) per-cascade ortho
        // footprint. (This is a quality improvement, not the dark-disc fix —
        // that was a texture-unit binding bug; see uploadShadowUniforms.)
        $casterHeadroom = max(30.0, $s); // room for tall casters above the box
        $backoff = $s + $casterHeadroom;
        $lightPos = new Vec3(
            $center->x - $dx * $backoff,
            $center->y - $dy * $backoff,
            $center->z - $dz * $backoff,
        );

        $up = abs($dy) > 0.999
            ? new Vec3(0.0, 0.0, 1.0)
            : new Vec3(0.0, 1.0, 0.0);

        $lightView = self::lookAt($lightPos, $center, $up);
        $nearPlane = 0.5;
        $farPlane = $backoff + $s + 5.0; // reach the far/low side of the box
        $lightProj = Mat4::orthographic(-$s, $s, -$s, $s, $nearPlane, $farPlane);

        return [$lightProj, $lightView];
    }

    /**
     * @param list<SetDirectionalLight> $dirLights
     */
    private function uploadShadowUniforms(bool $hasShadowMap, array $dirLights): void
    {
        // The maps are bound on every call; the values only for a program that lacks them.
        $uniforms = !($this->perfProgramCache && $this->programHolds('shadow'));
        $this->markProgram('shadow');
        if ($uniforms) {
            vio_set_uniform($this->ctx, 'u_has_shadow_map', $hasShadowMap ? 1 : 0);
            vio_set_uniform($this->ctx, 'u_csm_count', count($this->cascadeSizes));
        }
        $this->uploadSpotShadowUniforms($uniforms);
        $this->uploadPointShadowUniforms($uniforms);

        if (!$hasShadowMap || empty($this->cascadeShadowTargets)) {
            // No real shadow map this frame, but mesh3d.frag.glsl still
            // declares sampler2DShadow uniforms (u_csm_map_0..2, u_shadow_map).
            // macOS OpenGL collapses the fragment stage to a constant grey
            // when those samplers reference a default texture unit that
            // doesn't hold a depth texture - even though the runtime control
            // flow gated by u_has_shadow_map never samples them. Binding a
            // pre-allocated 1x1 depth target keeps the driver happy without
            // affecting the lighting result.
            $this->ensureDummyShadowTarget();
            if ($this->dummyShadowTarget !== null) {
                $dummyTex = vio_render_target_texture($this->dummyShadowTarget);
                foreach ([6, 8, 9] as $unit) {
                    vio_bind_texture($this->ctx, $dummyTex, $unit);
                }
                if ($uniforms) {
                    vio_set_uniform($this->ctx, 'u_csm_map_0',  6);
                    vio_set_uniform($this->ctx, 'u_csm_map_1',  8);
                    vio_set_uniform($this->ctx, 'u_csm_map_2',  9);
                    vio_set_uniform($this->ctx, 'u_shadow_map', 6);
                }
            }
            return;
        }

        // Render-target Y convention for the CSM SAMPLE matrix, owned centrally
        // by BackendConventions (true for D3D11/D3D12, false for OpenGL where a
        // flip would mirror the V lookup and break GL shadows). The matching
        // RENDER matrix in renderShadowPass is left un-flipped; both must agree.
        // This flag is correct as-is: with the cascade SRV binding fixed below,
        // cascades 1/2 (and now 0) sample correctly on D3D12 with flipY=true.
        // (The former "dark disc" was NOT a Y/clip convention bug — it was
        // u_shadow_map sharing cascade 0's texture unit; see the cIdx===0 block.)
        $flipY = $this->conventions()->flipRenderTargetClipY();

        // Texture units chosen to match the OpenGL CSM budget: one per
        // cascade the shaders can sample (ShadowCascades::MAX_CASCADES).
        $cascadeUnits = [6, 8, 9];
        foreach ($cascadeUnits as $cIdx => $unusedUnit) {
            $orthoSize = $this->cascadeSizes[$cIdx] ?? 0.0;
            $target = $this->cascadeShadowTargets[$cIdx] ?? null;
            $matrix = $this->cascadeLightSpaceMatrices[$cIdx] ?? null;
            if ($target === null || $matrix === null) {
                // Fewer cascades than samplers: the spare ones read the dummy depth map
                // (the shader never selects them, but every sampler needs a texture).
                $this->ensureDummyShadowTarget();
                if ($this->dummyShadowTarget !== null) {
                    vio_bind_texture($this->ctx, vio_render_target_texture($this->dummyShadowTarget), $unusedUnit);
                    if ($uniforms) {
                        vio_set_uniform($this->ctx, "u_csm_map_{$cIdx}", $unusedUnit);
                    }
                }
                continue;
            }
            $tex = vio_render_target_texture($target);
            $unit = $cascadeUnits[$cIdx];
            vio_bind_texture($this->ctx, $tex, $unit);
            if (!$uniforms) {
                continue;
            }

            $lsm = $matrix->toArray();
            if ($flipY) {
                $lsm[1]  = -$lsm[1];
                $lsm[5]  = -$lsm[5];
                $lsm[9]  = -$lsm[9];
                $lsm[13] = -$lsm[13];
            }

            vio_set_uniform($this->ctx, "u_csm_map_{$cIdx}",    $unit);
            vio_set_uniform($this->ctx, "u_csm_matrix_{$cIdx}", $lsm);
            vio_set_uniform($this->ctx, "u_csm_far_{$cIdx}",    $orthoSize);

            // Cascade 0 also drives the legacy single-map uniforms (u_shadow_map)
            // used by cloud-shadow paths. CSM "dark disc" ROOT CAUSE + FIX:
            // u_shadow_map must NOT share cascade 0's texture unit. mesh3d.frag
            // declares u_shadow_map and u_csm_map_0 as separate samplers, which
            // map to distinct fixed registers on the typed-register backends
            // (D3D11/D3D12/Metal/Vulkan). OpenGL happily lets two samplers alias
            // one texture unit, but on D3D12 binding unit 6 resolves to only ONE
            // register, leaving u_csm_map_0's register unbound -> cascade 0
            // sampled an empty SRV (reads 0) -> every fragment within the
            // cascade-0 radius compared "occluded" -> the camera-following dark
            // disc. (It was never a Y-flip / reverse-Z / clip-convention issue;
            // those only mirrored or shifted the artefact.) Bind the same depth
            // texture to its own distinct unit so both samplers get a register.
            // Unit 7 held a legacy u_shadow_map alias of cascade 0 that mesh3d.frag
            // never read; it now carries the cloud shadow map.
            if ($cIdx === 0) {
                vio_set_uniform($this->ctx, 'u_light_space_matrix', $lsm);
            }
        }
    }

    /**
     * Depth map of the first shadow-casting spot light among the four the shader
     * lights: a perspective view down the beam (the cone plus a margin, out to
     * the range), drawn with the sun cascades' casters and depth pipeline.
     *
     * @param list<AddSpotLight> $spotLights
     */
    private function renderSpotShadowPass(RenderCommandList $commandList, array $spotLights): void
    {
        $this->spotShadowIndex = -1;
        if ($this->settings->shadowQuality === \PHPolygon\Rendering\Quality\ShadowQuality::Off) {
            return;
        }
        $pick = -1;
        foreach (array_slice($spotLights, 0, 4) as $i => $sl) {
            if ($sl->castsShadow && $sl->range > 0.1) {
                $pick = $i;
                break;
            }
        }
        if ($pick < 0) {
            return;
        }
        $sl = $spotLights[$pick];
        $full = $this->settings->shadowQuality->resolution();
        $res = max(256, intdiv($full > 0 ? $full : self::SHADOW_MAP_RESOLUTION, 2));
        if ($this->spotShadowTarget === null || $this->spotShadowRes !== $res) {
            $this->spotShadowTarget = vio_render_target($this->ctx, ['width' => $res, 'height' => $res, 'depth_only' => true]) ?: null;
            $this->spotShadowRes = $res;
        }
        if ($this->spotShadowTarget === null) {
            return;
        }
        $draws = $this->frameLocalShadowDraws ??= $this->collectShadowDraws($commandList, true);

        $dir = $sl->direction->normalize();
        $up = abs($dir->y) > 0.95 ? new Vec3(0.0, 0.0, 1.0) : new Vec3(0.0, 1.0, 0.0);
        $view = Mat4::lookAt($sl->position, $sl->position->add($dir), $up);
        $fov = min(2.0 * $sl->angle + 0.15, 3.0);
        $proj = Mat4::perspective($fov, 1.0, max(0.05, $sl->range * 0.005), $sl->range);

        PerfProfiler::begin('render3d.shadow.spot');
        vio_bind_render_target($this->ctx, $this->spotShadowTarget);
        vio_viewport($this->ctx, 0, 0, $res, $res);
        vio_clear($this->ctx, 1.0, 1.0, 1.0, 1.0);
        $this->bindShadowPipeline();
        vio_set_uniform($this->ctx, 'u_view', $view->toArray());
        vio_set_uniform($this->ctx, 'u_projection', $proj->toArray());
        vio_set_uniform($this->ctx, 'u_use_instancing', 1);
        $this->drawShadowList($draws);
        $this->drawSkinnedShadows($view, $proj);
        vio_unbind_render_target($this->ctx);
        PerfProfiler::end();

        // Sampled like the cascades: the render-target Y convention flips the matrix.
        $m = $proj->multiply($view)->toArray();
        if ($this->conventions()->flipRenderTargetClipY()) {
            foreach ([1, 5, 9, 13] as $k) {
                $m[$k] = -$m[$k];
            }
        }
        $this->spotShadowMatrix = array_values($m);
        $this->spotShadowIndex = $pick;
    }

    /**
     * Depth cube of the first shadow-casting point light: six 90-degree views with
     * the standard cubemap up-vectors (clip-Y flipped where render targets are
     * top-left, like the environment cube), so a world direction samples the right
     * texel on every backend. Same casters and depth pipeline as the cascades.
     *
     * @param list<AddPointLight> $pointLights
     */
    private function renderPointShadowPass(RenderCommandList $commandList, array $pointLights): void
    {
        $this->pointShadowPos = null;
        $this->pointShadowSlots = [];
        if ($this->pointShadowArrayMode()) {
            $this->renderPointShadowPassMulti($commandList, $pointLights);

            return;
        }
        $this->pointShadowRendered = 0;
        $this->pointShadowReused = 0;
        if ($this->settings->pointShadowLights < 1) {
            return;
        }
        if ($this->pointShadowUnsupported || !ProcModeShaderRegistry::pointShadowAvailable()
            || $this->settings->shadowQuality === \PHPolygon\Rendering\Quality\ShadowQuality::Off) {
            return;
        }
        // The best-ranked shadow-casting light gets the cube (priority, then the nearest
        // sphere): the same ranking as the budgeted path, so a fallback keeps its choice.
        $eye = $this->currentViewMatrix?->inverse()->getTranslation() ?? new Vec3(0.0, 0.0, 0.0);
        $light = PointShadowPlanner::rank($pointLights, $eye)[0] ?? null;
        if ($light === null) {
            return;
        }
        $full = $this->settings->shadowQuality->resolution();
        $res = max(128, intdiv($full > 0 ? $full : self::SHADOW_MAP_RESOLUTION, 4));
        if ($this->pointShadowTarget === null || $this->pointShadowRes !== $res) {
            if (!function_exists('vio_render_target_cubemap')
                || !vio_supports_feature($this->ctx, \VIO_FEATURE_RENDER_TARGET_CUBE)
                || !vio_supports_feature($this->ctx, \VIO_FEATURE_RENDER_TARGET_LAYERED)) {
                $this->pointShadowUnsupported = true;
                return;
            }
            $rt = vio_render_target($this->ctx, ['cube' => true, 'size' => $res, 'depth_only' => true]);
            $cube = $rt !== false ? vio_render_target_cubemap($rt) : false;
            if ($rt === false || $cube === false) {
                $this->pointShadowUnsupported = true;
                return;
            }
            $this->pointShadowTarget = $rt;
            $this->pointShadowCube = $cube;
            $this->pointShadowRes = $res;
            $this->pointShadowSignature = null;
        }
        $pointTarget = $this->pointShadowTarget;
        // Kept while the light and what is in its reach stay the same; never with
        // something in reach whose shadow moves on its own (sway, dapple, instance motion).
        $signature = null;
        if ($this->perfPointReach) {
            $batches = $this->collectPointCasters($commandList);
            $batchMemo = [];
            $skinMemo = [];
            $casters = $this->pointShadowCasters($batches, $light->position, $light->radius, $batchMemo, $skinMemo, (string) hrtime(true));
            if (!$casters['animated']) {
                $signature = md5(sprintf('%.4F,%.4F,%.4F|%.4F|%d|', $light->position->x, $light->position->y, $light->position->z, $light->radius, $res) . $casters['tokens']);
                if ($signature === $this->pointShadowSignature) {
                    $this->pointShadowReused = 1;
                    $this->countPointShadows();
                    $this->pointShadowPos = $light->position;
                    $this->pointShadowFar = $light->radius;
                    return;
                }
            }
        }
        $this->pointShadowSignature = $signature;
        $this->pointShadowRendered = 1;
        $this->countPointShadows();
        $draws = $this->frameLocalShadowDraws ??= $this->collectShadowDraws($commandList, true);

        $proj = Mat4::perspective(M_PI / 2.0, 1.0, self::POINT_SHADOW_NEAR, $light->radius);
        if ($this->conventions()->flipRenderTargetClipY()) {
            $p = $proj->toArray();
            $p[5] = -$p[5];
            $proj = new Mat4($p);
        }
        $faces = [
            [new Vec3(1.0, 0.0, 0.0), new Vec3(0.0, -1.0, 0.0)],
            [new Vec3(-1.0, 0.0, 0.0), new Vec3(0.0, -1.0, 0.0)],
            [new Vec3(0.0, 1.0, 0.0), new Vec3(0.0, 0.0, 1.0)],
            [new Vec3(0.0, -1.0, 0.0), new Vec3(0.0, 0.0, -1.0)],
            [new Vec3(0.0, 0.0, 1.0), new Vec3(0.0, -1.0, 0.0)],
            [new Vec3(0.0, 0.0, -1.0), new Vec3(0.0, -1.0, 0.0)],
        ];
        $pos = $light->position;
        PerfProfiler::begin('render3d.shadow.point');
        foreach ($faces as $face => [$forward, $up]) {
            vio_bind_render_target($this->ctx, $pointTarget, $face);
            vio_viewport($this->ctx, 0, 0, $res, $res);
            vio_clear($this->ctx, 1.0, 1.0, 1.0, 1.0);
            $this->bindShadowPipeline();
            $faceView = Mat4::lookAt($pos, $pos->add($forward), $up);
            vio_set_uniform($this->ctx, 'u_view', $faceView->toArray());
            vio_set_uniform($this->ctx, 'u_projection', $proj->toArray());
            vio_set_uniform($this->ctx, 'u_use_instancing', 1);
            $this->drawShadowList($draws);
            $this->drawSkinnedShadows($faceView, $proj);
        }
        vio_unbind_render_target($this->ctx);
        PerfProfiler::end();
        $this->pointShadowPos = $pos;
        $this->pointShadowFar = $light->radius;
    }

    /**
     * Whether the scene programs read the shadowed point lights from one depth 2D array
     * (several lights) instead of the single cube: more than one light asked for, the
     * sampler exists and the backend has layered depth targets. Decided when the programs
     * are built; a failed allocation clears it and rebuilds them.
     */
    private function pointShadowArrayMode(): bool
    {
        // Latched when the programs are built (warmShaders(), meshFragmentSource()): the
        // pass and the uniform upload follow the programs, never a setting applied mid-frame
        // that only reaches them at the next frame boundary.
        return $this->pointShadowProgramArray ??= $this->wantsPointShadowArray();
    }

    private function wantsPointShadowArray(): bool
    {
        if ($this->settings->pointShadowLights <= 1 || $this->pointShadowArrayFailed
            || !ProcModeShaderRegistry::pointShadowAvailable()) {
            return false;
        }

        return $this->pointShadowArrayFeature ??= function_exists('vio_render_target')
            && defined('VIO_FEATURE_RENDER_TARGET_LAYERED')
            && vio_supports_feature($this->ctx, \VIO_FEATURE_RENDER_TARGET_LAYERED);
    }

    /** The depth array of the shadowed point lights: `$budget` cubes of `$face` texels. */
    private function ensurePointShadowArray(int $budget, int $face): bool
    {
        $layers = $budget * 6;
        if ($this->pointShadowArray !== null && $this->pointShadowArrayFace === $face && $this->pointShadowArrayLayers === $layers) {
            return true;
        }
        if ($this->pointShadowArrayFailed) {
            return false;
        }
        $rt = vio_render_target($this->ctx, ['width' => $face, 'height' => $face, 'layers' => $layers, 'depth_only' => true]);
        if ($rt === false) {
            $this->pointShadowArray = null;
            $this->pointShadowArrayFailed = true;
            $this->shaderRebuild = true;

            return false;
        }
        $this->pointShadowArray = $rt;
        $this->pointShadowArrayFace = $face;
        $this->pointShadowArrayLayers = $layers;
        $this->pointShadowPlanner?->invalidate();

        return true;
    }

    /** @return list<array{0: Vec3, 1: Vec3}> forward and up of the six cube faces, +X -X +Y -Y +Z -Z */
    private static function pointShadowFaces(): array
    {
        /** @var list<array{0: Vec3, 1: Vec3}>|null $faces */
        static $faces = null;

        return $faces ??= [
            [new Vec3(1.0, 0.0, 0.0), new Vec3(0.0, -1.0, 0.0)],
            [new Vec3(-1.0, 0.0, 0.0), new Vec3(0.0, -1.0, 0.0)],
            [new Vec3(0.0, 1.0, 0.0), new Vec3(0.0, 0.0, 1.0)],
            [new Vec3(0.0, -1.0, 0.0), new Vec3(0.0, 0.0, -1.0)],
            [new Vec3(0.0, 0.0, 1.0), new Vec3(0.0, -1.0, 0.0)],
            [new Vec3(0.0, 0.0, -1.0), new Vec3(0.0, -1.0, 0.0)],
        ];
    }

    /**
     * Several shadowed point lights: the best-ranked ones (PointShadowPlanner) get a cube
     * in the layers of the depth array, each rendered from the casters inside its sphere
     * only and only when the light, its size or one of those casters changed since the
     * cube was drawn. Everything else about a cube is as in the single-cube pass.
     *
     * @param list<AddPointLight> $pointLights
     */
    private function renderPointShadowPassMulti(RenderCommandList $commandList, array $pointLights): void
    {
        $this->pointShadowRendered = 0;
        $this->pointShadowReused = 0;
        $this->pointTokenHits = 0;
        $off = $this->settings->shadowQuality === \PHPolygon\Rendering\Quality\ShadowQuality::Off;
        $budget = max(2, min(GraphicsSettings::POINT_SHADOW_LIGHTS_MAX, $this->settings->pointShadowLights));
        $planner = $this->pointShadowPlanner ??= new PointShadowPlanner($budget);
        $planner->setBudget($budget);
        $full = $this->settings->shadowQuality->resolution();
        $face = $off ? 128 : min(self::POINT_SHADOW_ARRAY_MAX_FACE, max(128, intdiv($full > 0 ? $full : self::SHADOW_MAP_RESOLUTION, 4)));
        // Allocated even with shadows off: the program samples a valid array either way.
        if (!$this->ensurePointShadowArray($budget, $face) || $off) {
            return;
        }
        $target = $this->pointShadowArray;
        if ($target === null) {
            return;
        }
        $eye = $this->currentViewMatrix?->inverse()->getTranslation() ?? new Vec3(0.0, 0.0, 0.0);
        $slots = $planner->plan($pointLights, $eye, $face);
        if ($slots === []) {
            return;
        }
        $this->pointShadowSlots = $slots;

        $batches = $this->collectPointCasters($commandList);
        $batchMemo = [];
        $skinMemo = [];
        $frameToken = (string) hrtime(true);
        // PHPOLYGON_PERF_POINT_FRAME: with the casters, the batches in reach and everything else the
        // tokens read unchanged since the last frame, a light that was seen takes its tokens from
        // there instead of walking the casters again. A frame that cannot be keyed caches nothing.
        $tokenCache = $this->pointTokenCache ??= new Shadow\PointShadowTokenCache();
        $tokenCache->begin($this->perfPointFrame ? $this->pointFrameKey($slots, $batches) : null);
        PerfProfiler::begin('render3d.shadow.point');
        foreach ($slots as $slot) {
            $pos = $slot->light->position;
            $radius = $slot->light->radius;
            $lightKey = Shadow\PointShadowTokenCache::lightKey($pos->x, $pos->y, $pos->z, $radius);
            $tokens = $tokenCache->get($lightKey);
            $caster = null;
            if ($tokens !== null) {
                $this->pointTokenHits++;
            } else {
                // The multi-cube path never reads 'animated': the sway / dapple scan is skipped.
                $caster = $this->pointShadowCasters($batches, $pos, $radius, $batchMemo, $skinMemo, $frameToken, !$this->perfPointFrame);
                $tokens = $caster['tokens'];
                $tokenCache->put($lightKey, $tokens);
            }
            $signature = md5(sprintf('%s|%.3f|%d|%d|', $slot->key, $radius, $slot->size, $face) . $tokens);
            if ($planner->isCurrent($slot->slot, $signature)) {
                $this->pointShadowReused++;
                continue;
            }
            // The cube is drawn: what it draws comes from a walk of the casters of its own.
            $caster ??= $this->pointShadowCasters($batches, $pos, $radius, $batchMemo, $skinMemo, $frameToken, !$this->perfPointFrame);
            ['indices' => $indices, 'batches' => $inSphere, 'skinned' => $skinned] = $caster;

            $draws = $this->pointShadowDraws($indices, $inSphere);
            $p = Mat4::perspective(M_PI / 2.0, 1.0, self::POINT_SHADOW_NEAR, $radius)->toArray();
            if ($this->conventions()->flipRenderTargetClipY()) {
                $p[5] = -$p[5];
            }
            $proj = new Mat4($p);
            foreach (self::pointShadowFaces() as $faceIndex => [$forward, $up]) {
                vio_bind_render_target($this->ctx, $target, $slot->slot * 6 + $faceIndex);
                vio_viewport($this->ctx, 0, 0, $slot->size, $slot->size);
                vio_clear($this->ctx, 1.0, 1.0, 1.0, 1.0);
                $this->bindShadowPipeline();
                $faceView = Mat4::lookAt($pos, $pos->add($forward), $up);
                vio_set_uniform($this->ctx, 'u_view', $faceView->toArray());
                vio_set_uniform($this->ctx, 'u_projection', $proj->toArray());
                vio_set_uniform($this->ctx, 'u_use_instancing', 1);
                $this->drawShadowList($draws);
                if ($skinned !== []) {
                    $this->drawSkinnedShadows($faceView, $proj, $skinned);
                }
            }
            $planner->markRendered($slot->slot, $signature);
            $this->pointShadowRendered++;
        }
        vio_unbind_render_target($this->ctx);
        PerfProfiler::end();
        $this->countPointShadows();
    }

    private function countPointShadows(): void
    {
        if ($this->profiling) {
            // Counts, not times: one cube shows as 1 ms in the section totals.
            PerfProfiler::record('render3d.count.point_cubes_drawn', $this->pointShadowRendered * 1_000_000);
            PerfProfiler::record('render3d.count.point_cubes_reused', $this->pointShadowReused * 1_000_000);
            PerfProfiler::record('render3d.count.point_tokens_cached', $this->pointTokenHits * 1_000_000);
        }
    }

    /**
     * What one shadowed point light has in reach and the signature of it. With
     * PHPOLYGON_PERF_POINT_REACH a batch and a skinned command are signed by their
     * instances in reach only (the draw lists stay whole), and every caster by its
     * mesh version; 'animated' then says whether a shadow in reach moves although
     * the signature does not change.
     *
     * @param list<array{0: DrawMeshInstanced, 1: Material}> $batches from collectPointCasters()
     * @param array<int, array{data: string|\VioInstanceBuffer, count: int, first: int, reach: ?string, token: ?string}> $batchMemo per frame, filled here
     * @param array<int, string> $skinMemo per frame, filled here
     * @return array{tokens: string, indices: list<int>, batches: list<array{0: DrawMeshInstanced, 1: Material, 2: string|\VioInstanceBuffer, 3: int, 4: int}>, skinned: list<int>, animated: bool}
     */
    private function pointShadowCasters(array $batches, Vec3 $pos, float $radius, array &$batchMemo, array &$skinMemo, string $frameToken, bool $scanMoving = true): array
    {
        $byInstance = $this->perfPointReach && getenv('PHPOLYGON_NO_CULL') !== '1';
        $wind = $this->windIntensity * $this->foliageMotion;
        $motion = $this->instanceMotionSeconds > 0.0 && ProcModeShaderRegistry::instanceParamsEnabled();
        $reach = $this->pointShadowReach ??= new PointShadowReach();
        $animated = false;
        $indices = $this->pointCasterGrid?->query($pos->x, $pos->y, $pos->z, $radius) ?? [];
        $tokens = '';
        foreach ($indices as $i) {
            $tokens .= $this->pointCasterRecords[$i][4]
                . ($this->perfPointReach ? '#' . MeshRegistry::version($this->pointCasterRecords[$i][0]) : '') . ';';
        }
        if ($this->perfPointReach && $scanMoving) {
            // Sway and dapple move a shadow on their own; a swaying caster may also lean into reach.
            // PHPOLYGON_PERF_POINT_FRAME: only the records that can move their shadow are walked.
            if ($this->perfPointFrame) {
                foreach ($this->pointMovingRecords as [$meshId, $matrix, $sway, $dapple]) {
                    $sways = $sway && $wind != 0.0;
                    if (!$sways && $dapple <= 0.0) {
                        continue;
                    }
                    $meshRadius = BatchBounds::meshRadius($meshId);
                    $m = $matrix->toArray();
                    $r = ($meshRadius ?? INF) * MeshBounds::maxAxisScale($matrix);
                    if (PointShadowReach::reaches($m[12], $m[13], $m[14], $r, $pos->x, $pos->y, $pos->z, $radius, $sways ? $wind : 0.0)) {
                        $animated = true;
                        break;
                    }
                }
            } else {
                foreach ($this->pointCasterRecords as [$meshId, $matrix, $sway, $dapple]) {
                    $sways = $sway && $wind != 0.0;
                    if (!$sways && $dapple <= 0.0) {
                        continue;
                    }
                    $meshRadius = BatchBounds::meshRadius($meshId);
                    $m = $matrix->toArray();
                    $r = ($meshRadius ?? INF) * MeshBounds::maxAxisScale($matrix);
                    if (PointShadowReach::reaches($m[12], $m[13], $m[14], $r, $pos->x, $pos->y, $pos->z, $radius, $sways ? $wind : 0.0)) {
                        $animated = true;
                        break;
                    }
                }
            }
        }

        $sphere = [[$pos->x, $pos->y, $pos->z, $radius]];
        $inSphere = [];
        foreach ($batches as $bi => [$cmd, $mat]) {
            if (!$this->batchCuller->reachesSpheres($cmd, $sphere)) {
                continue;
            }
            if (!isset($batchMemo[$bi])) {
                [$data, $count, $first] = $this->resolveInstanceData($cmd->meshId, $mat, $cmd);
                $key = null;
                if ($byInstance) {
                    $bytes = is_string($data) ? $data : $cmd->packedMatrices;
                    $meshRadius = BatchBounds::meshRadius($cmd->meshId);
                    $key = $this->perfPointFrame && $cmd->staticKey !== null
                        ? $reach->batchKeyed($cmd->staticKey, $bytes, $count, $meshRadius)
                        : $reach->batch($bytes, $count, $meshRadius);
                    if ($key !== null && $motion && $reach->movesBetweenTicks($key)) {
                        $key = null;
                    }
                }
                $batchMemo[$bi] = ['data' => $data, 'count' => $count, 'first' => $first, 'reach' => $key, 'token' => null];
            }
            ['data' => $data, 'count' => $count, 'first' => $first, 'reach' => $key] = $batchMemo[$bi];
            $inSphere[] = [$cmd, $mat, $data, $count, $first];
            $dapple = max(0.0, min(1.0, $mat->shadowDapple));
            $look = $this->perfPointReach
                ? '#' . MeshRegistry::version($cmd->meshId) . ($mat->foliageWind ? '|s' : '') . '|' . $dapple . ';'
                : '';
            if ($key !== null) {
                $part = $reach->token($key, $pos->x, $pos->y, $pos->z, $radius, $mat->foliageWind ? $wind : 0.0);
                if ($part === '') {
                    continue;
                }
                $tokens .= $cmd->meshId . ':' . $part . $look;
            } else {
                $batchMemo[$bi]['token'] ??= self::pointShadowBatchToken($cmd, $data, $count, $frameToken);
                $tokens .= $batchMemo[$bi]['token'] . $look;
                $animated = $animated || $motion;
            }
            $animated = $animated || ($mat->foliageWind && $wind != 0.0) || $dapple > 0.0;
        }

        // Skinned casters: their pose is part of what the cube shows.
        $skinned = [];
        foreach ($this->skinDraws as $si => $skin) {
            if (!$skin['cmd']->castShadows) {
                continue;
            }
            $instances = $this->skinInstancesReaching($skin['cmd'], $pos, $radius);
            if ($instances === []) {
                continue;
            }
            if ($byInstance) {
                $tokens .= self::pointShadowSkinToken($skin['cmd'], $skin['material'], $instances);
            } else {
                $skinMemo[$si] ??= self::pointShadowSkinToken($skin['cmd'], $skin['material']);
                $tokens .= $skinMemo[$si];
            }
            $skinned[] = $si;
        }

        return ['tokens' => $tokens, 'indices' => $indices, 'batches' => $inSphere, 'skinned' => $skinned, 'animated' => $animated];
    }

    /**
     * Everything the tokens of {@see pointShadowCasters()} read besides the light itself, as one
     * comparable value ({@see Shadow\PointShadowTokenCache}): the rebuild counter of the individual
     * casters' records, the versions of their meshes, the instance-motion flag and the switches, and for
     * every batch that reaches any of the lights its mesh and version, count, instance bytes and sway /
     * dapple look, plus the wind when one of them sways. Null when a token of this frame cannot be told from the last frame's: a skinned caster
     * (its pose is part of the token) or a batch whose bytes the renderer cannot read.
     *
     * @param list<PointShadowSlot> $slots
     * @param list<array{0: DrawMeshInstanced, 1: Material}> $batches from collectPointCasters()
     * @return array<string, mixed>|null
     */
    private function pointFrameKey(array $slots, array $batches): ?array
    {
        foreach ($this->skinDraws as $skin) {
            if ($skin['cmd']->castShadows) {
                return null;
            }
        }
        $spheres = [];
        foreach ($slots as $slot) {
            $p = $slot->light->position;
            $spheres[] = [$p->x, $p->y, $p->z, $slot->light->radius];
        }
        $looks = [];
        $sways = false;
        foreach ($batches as [$cmd, $mat]) {
            if (!$this->batchCuller->reachesSpheres($cmd, $spheres)) {
                continue;
            }
            [$data, $count] = $this->resolveInstanceData($cmd->meshId, $mat, $cmd);
            if (is_string($data)) {
                $bytes = $data;
            } elseif ($cmd->packedMatrices !== '' && strlen($cmd->packedMatrices) >= $count * 64) {
                $bytes = $cmd->packedMatrices;
            } else {
                return null;
            }
            $looks[] = [$cmd->meshId, MeshRegistry::version($cmd->meshId), $count, $bytes, $mat->foliageWind, $mat->shadowDapple];
            $sways = $sways || $mat->foliageWind;
        }
        // Mesh versions: the records' meshes (listed when the records were rebuilt) and each batch's own; an
        // unregister or clear moves the removal generation, which a version reset to 0 would not show.
        $versions = [];
        foreach ($this->pointRecordMeshIds as $meshId) {
            $versions[$meshId] = MeshRegistry::version($meshId);
        }

        return [
            'records' => $this->pointCasterGeneration,
            'meshes' => [MeshRegistry::removalGeneration(), $versions],
            // Only a swaying batch's token reads the wind (the multi path never reads the records' sway).
            'wind' => $sways ? $this->windIntensity * $this->foliageMotion : 0.0,
            'motion' => $this->instanceMotionSeconds > 0.0 && ProcModeShaderRegistry::instanceParamsEnabled(),
            'switches' => [$this->perfPointReach, getenv('PHPOLYGON_NO_CULL') === '1'],
            'batches' => $looks,
        ];
    }

    /**
     * The local-light casters of this frame for the point cubes: the individual draws as
     * records with a grid over their bounding spheres (kept while the very same matrices
     * come again), and the instanced batches, returned as [command, material] pairs.
     *
     * @return list<array{0: DrawMeshInstanced, 1: Material}>
     */
    private function collectPointCasters(RenderCommandList $commandList): array
    {
        PerfProfiler::begin('render3d.shadow.collect.point');
        $this->syncShadowMaterials();
        $this->matrixTokens ??= new \WeakMap();
        $records = [];
        $batches = [];
        $same = $this->pointCasterGrid !== null;
        $n = 0;
        foreach ($commandList->getCommands() as $cmd) {
            if ($cmd instanceof DrawMesh) {
                if (!$cmd->castShadows) {
                    continue;
                }
                [$mat, $eligible, $emits] = $this->shadowMaterialOf($cmd->materialId);
                if ($mat === null || !$eligible || $mat->vatTexture !== null || $emits) {
                    continue;
                }
                if ($same) {
                    $old = $this->pointCasterRecords[$n] ?? null;
                    if ($old === null || $old[1] !== $cmd->modelMatrix || $old[0] !== $cmd->meshId || $old[5] !== $cmd->materialId) {
                        $same = false;
                    }
                }
                $n++;
                $records[] = $cmd;
            } elseif ($cmd instanceof DrawMeshInstanced) {
                if ($cmd->storageBuffer !== null || !$cmd->castShadows) {
                    continue;
                }
                [$mat, $eligible, $emits] = $this->shadowMaterialOf($cmd->materialId);
                if ($mat === null || !$eligible || $emits) {
                    continue;
                }
                if (!$this->batchCuller->reachesSpheres($cmd, $this->localCasterSpheres)) {
                    continue;
                }
                $batches[] = [$cmd, $mat];
            }
        }
        if (!$same || count($records) !== count($this->pointCasterRecords)) {
            $grid = new ShadowCasterGrid();
            $built = [];
            foreach ($records as $i => $cmd) {
                $sway = $this->swaysInShadow($cmd->materialId);
                $dapple = $this->shadowDappleOf($cmd->materialId);
                $token = $this->matrixTokens[$cmd->modelMatrix] ??= dechex(crc32(pack('f*', ...$cmd->modelMatrix->toArray())));
                $built[] = [$cmd->meshId, $cmd->modelMatrix, $sway, $dapple, $cmd->meshId . ($sway ? '|s' : '') . ($dapple > 0.0 ? '|d' . $dapple : '') . '@' . $token, $cmd->materialId];
                $sphere = MeshBounds::worldSphere($cmd->meshId, $cmd->modelMatrix);
                if ($sphere === null) {
                    $grid->add($i, INF, 0.0, 0.0, INF);
                } else {
                    $grid->add($i, $sphere['cx'], $sphere['cy'], $sphere['cz'], $sphere['radius']);
                }
            }
            $this->pointCasterRecords = $built;
            $this->pointCasterGrid = $grid;
            $this->pointCasterGeneration++;
            // The ones that move their own shadow: scanned for a light's reach instead of every record.
            $moving = [];
            $meshIds = [];
            foreach ($built as [$meshId, $matrix, $sway, $dapple]) {
                $meshIds[$meshId] = true;
                if ($sway || $dapple > 0.0) {
                    $moving[] = [$meshId, $matrix, $sway, $dapple];
                }
            }
            $this->pointMovingRecords = $moving;
            $this->pointRecordMeshIds = array_keys($meshIds);
        }
        PerfProfiler::end();

        return $batches;
    }

    /**
     * What a batch contributes to a cube's signature: its mesh, its count and the bytes of its
     * instances. A persistent-buffer batch carries the same bytes in its command; one that does not
     * cannot be compared, so $frameToken (new every frame) makes its cube redraw.
     *
     * @param string|object $data the packed matrices, or the persistent instance buffer
     */
    private static function pointShadowBatchToken(DrawMeshInstanced $cmd, string|object $data, int $count, string $frameToken): string
    {
        if (is_string($data)) {
            $content = (string) crc32($data);
        } elseif ($cmd->packedMatrices !== '' && strlen($cmd->packedMatrices) >= $count * 64) {
            $content = (string) crc32(substr($cmd->packedMatrices, 0, $count * 64));
        } else {
            $content = 'frame' . $frameToken;
        }

        return $cmd->meshId . ':' . $count . ':' . $content . ';';
    }

    /**
     * What a skinned caster contributes to a cube's signature: mesh, cut-out look, instances and poses.
     *
     * @param list<int>|null $instances only these instances and their poses; null = the whole command
     */
    private static function pointShadowSkinToken(DrawSkinnedMesh $cmd, Material $material, ?array $instances = null): string
    {
        $bytes = '';
        if ($instances === null) {
            foreach ($cmd->palettes as $palette) {
                $bytes .= is_string($palette) ? $palette : SkinnedMeshData::packPalette($palette);
            }
            foreach ($cmd->models as $i => $model) {
                $bytes .= pack('g16', ...$model->toArray()) . pack('V', $cmd->paletteOf($i));
            }
        } else {
            foreach ($instances as $i) {
                $palette = $cmd->palettes[$cmd->paletteOf($i)] ?? [];
                $bytes .= pack('g16', ...$cmd->models[$i]->toArray())
                    . (is_string($palette) ? $palette : SkinnedMeshData::packPalette($palette));
            }
        }

        return $cmd->meshId . '#' . SkinnedMeshRegistry::version($cmd->meshId) . ':' . $material->alphaCutoff . ':' . $material->albedoTexture
            . ':' . crc32($bytes) . ';';
    }

    /**
     * Depth-only draws of one light's casters: the individual ones grouped per mesh into
     * one instanced draw each, then the batches that reach it.
     *
     * @param list<int> $indices into $pointCasterRecords
     * @param list<array{0: DrawMeshInstanced, 1: Material, 2: string|\VioInstanceBuffer, 3: int, 4: int}> $batches
     * @return list<array{0: \VioMesh, 1: string|\VioInstanceBuffer, 2: int, 3?: bool, 4?: float, 5?: int}>
     */
    private function pointShadowDraws(array $indices, array $batches): array
    {
        $groups = [];
        foreach ($indices as $i) {
            [$meshId, $matrix, $sway, $dapple] = $this->pointCasterRecords[$i];
            $key = $meshId . ($sway ? '|s' : '') . ($dapple > 0.0 ? '|d' . $dapple : '');
            $groups[$key] ??= [$meshId, $sway, $dapple, []];
            foreach ($matrix->toArray() as $f) {
                $groups[$key][3][] = $f;
            }
        }
        $draws = [];
        foreach ($groups as [$meshId, $sway, $dapple, $floats]) {
            $mesh = $this->uploadMesh($meshId);
            if ($mesh !== null) {
                $draws[] = [$mesh, pack('f*', ...$floats), intdiv(count($floats), 16), $sway, $dapple];
            }
        }
        foreach ($batches as [$cmd, $mat, $data, $count, $first]) {
            $mesh = $this->uploadMesh($cmd->meshId);
            if ($mesh !== null) {
                $draws[] = [$mesh, $data, $count, $mat->foliageWind, max(0.0, min(1.0, $mat->shadowDapple)), $first];
            }
        }

        return $draws;
    }

    /**
     * What the point shadow pass did in the last frame: lights holding a cube (array mode;
     * 0 with the single cube), cubes drawn, cubes kept from earlier frames. For tests and
     * diagnostics.
     *
     * @return array{lights: int, rendered: int, reused: int}
     */
    public function pointShadowStats(): array
    {
        return ['lights' => count($this->pointShadowSlots), 'rendered' => $this->pointShadowRendered, 'reused' => $this->pointShadowReused];
    }

    /** The shadowed point lights' cubes on their unit and the slot data (count 0 = none this frame). */
    private function uploadPointShadowArrayUniforms(bool $uniforms = true): void
    {
        $slots = $this->pointShadowArray !== null ? $this->pointShadowSlots : [];
        if ($this->pointShadowArray !== null) {
            vio_bind_texture($this->ctx, vio_render_target_texture($this->pointShadowArray), self::POINT_SHADOW_UNIT);
        }
        if (!$uniforms) {
            return;
        }
        vio_set_uniform($this->ctx, 'u_point_shadow_array', self::POINT_SHADOW_UNIT);
        vio_set_uniform($this->ctx, 'u_point_shadow_count', count($slots));
        foreach ($slots as $k => $slot) {
            $p = $slot->light->position;
            vio_set_uniform($this->ctx, "u_point_shadow_pos[{$k}]", [$p->x, $p->y, $p->z, $slot->light->radius]);
            vio_set_uniform($this->ctx, "u_point_shadow_info[{$k}]", [
                $slot->size / max(1, $this->pointShadowArrayFace),
                1.0 / max(1, $slot->size),
                (float) ($slot->slot * 6),
                self::POINT_SHADOW_NEAR,
            ]);
        }
    }

    /** The point shadow cube on its unit (u_point_shadow_on 0 with a 1x1 white cube otherwise). */
    private function uploadPointShadowUniforms(bool $uniforms = true): void
    {
        if (!ProcModeShaderRegistry::pointShadowAvailable()) {
            return;
        }
        if ($this->pointShadowArrayMode()) {
            $this->uploadPointShadowArrayUniforms($uniforms);

            return;
        }
        $on = $this->pointShadowPos !== null && $this->pointShadowCube !== null;
        $cube = $on ? $this->pointShadowCube : ($this->whiteCubemap ??= vio_cubemap($this->ctx, [
            'pixels' => array_fill(0, 6, [255, 255, 255, 255]),
            'width' => 1,
            'height' => 1,
        ]) ?: null);
        if ($cube !== null) {
            vio_bind_cubemap($this->ctx, $cube, self::POINT_SHADOW_UNIT);
        }
        if (!$uniforms) {
            return;
        }
        vio_set_uniform($this->ctx, 'u_point_shadow_map', self::POINT_SHADOW_UNIT);
        vio_set_uniform($this->ctx, 'u_point_shadow_on', $on ? 1.0 : 0.0);
        if ($on) {
            $p = $this->pointShadowPos;
            vio_set_uniform($this->ctx, 'u_point_shadow_pos', [$p->x, $p->y, $p->z]);
            vio_set_uniform($this->ctx, 'u_point_shadow_range', [self::POINT_SHADOW_NEAR, $this->pointShadowFar, 1.0 / max(1, $this->pointShadowRes)]);
        }
    }

    /**
     * Strength of the rainbow: wet ground where it no longer rains, a sun above the
     * horizon but below the bow (sin 42 degrees ~ 0.67) and shining.
     */
    public static function rainbowStrength(float $wetness, float $raining, float $sunY, float $sunIntensity): float
    {
        $after = max(0.0, min(1.0, $wetness * 1.5 - $raining * 4.0));
        $low = max(0.0, min(1.0, $sunY / 0.08)) * max(0.0, min(1.0, (0.62 - $sunY) / 0.1));

        return $after * $low * max(0.0, min(1.0, $sunIntensity));
    }

    /** The spot shadow map on its unit, or the 1x1 dummy depth target with index -1. */
    private function uploadSpotShadowUniforms(bool $uniforms = true): void
    {
        if ($this->spotShadowIndex >= 0 && $this->spotShadowTarget !== null) {
            vio_bind_texture($this->ctx, vio_render_target_texture($this->spotShadowTarget), self::SPOT_SHADOW_UNIT);
            if ($uniforms) {
                vio_set_uniform($this->ctx, 'u_spot_shadow_matrix', $this->spotShadowMatrix);
            }
        } else {
            $this->ensureDummyShadowTarget();
            if ($this->dummyShadowTarget !== null) {
                vio_bind_texture($this->ctx, vio_render_target_texture($this->dummyShadowTarget), self::SPOT_SHADOW_UNIT);
            }
        }
        if (!$uniforms) {
            return;
        }
        vio_set_uniform($this->ctx, 'u_spot_shadow_map', self::SPOT_SHADOW_UNIT);
        vio_set_uniform($this->ctx, 'u_spot_shadow_index', $this->spotShadowIndex);
    }

    /**
     * Lazy-create the 1x1 depth target used as a placeholder for the
     * shadow samplers when no scene shadow map is active. Allocation
     * happens on first frame so contexts that never enter the lit 3D
     * path don't pay for it. Returns silently if vio refuses the
     * depth-only RT - in that case mesh3d's shadow path still works
     * because the engine just won't render unlit objects through it.
     */
    private function ensureDummyShadowTarget(): void
    {
        if ($this->dummyShadowTarget !== null) {
            return;
        }
        $rt = vio_render_target($this->ctx, [
            'width'      => 1,
            'height'     => 1,
            'depth_only' => true,
        ]);
        if ($rt !== false) {
            $this->dummyShadowTarget = $rt;
        }
    }

    /**
     * Wind for fragment stages: normalised xz direction and intensity.
     *
     * @return array{0: float, 1: float, 2: float}
     */
    private function fragWind(): array
    {
        $fw = $this->windDirection;
        $fwl = sqrt($fw[0] * $fw[0] + $fw[2] * $fw[2]);
        return $fwl > 1e-4
            ? [$fw[0] / $fwl, $fw[2] / $fwl, $this->windIntensity]
            : [0.0, 1.0, $this->windIntensity];
    }

    /**
     * Draw a resolved shadow list into the bound depth target. Swaying foliage
     * (Material::$foliageWind) bends in the depth pass too, so a tree's shadow
     * moves with the tree (shader plan 6.1).
     *
     * Dappled casters (Material::$shadowDapple) punch drifting gaps into their shadow.
     *
     * Element 1 is the packed matrix string or a persistent `VioInstanceBuffer`
     * (then element 5 is the first instance of the batch in it).
     *
     * With $records ({@see shadowBatchRecords()}) the draws go out in ONE `vio_submit_batch` crossing.
     *
     * @param list<array{0: \VioMesh, 1: string|\VioInstanceBuffer, 2: int, 3?: bool, 4?: float, 5?: int}> $draws
     * @param list<array<string, mixed>>|null $records
     */
    private function drawShadowList(array $draws, ?array $records = null): void
    {
        $camera = $this->currentViewMatrix?->inverse()->getTranslation();
        vio_set_uniform($this->ctx, 'u_time', $this->globalTime);
        $this->uploadInstanceMotion();
        vio_set_uniform($this->ctx, 'u_wind_direction', $this->windDirection);
        vio_set_uniform($this->ctx, 'u_wind_intensity', $this->windIntensity);
        // shadow.frag (dapple) reads time and wind under its own names.
        vio_set_uniform($this->ctx, 'u_frag_time', $this->globalTime);
        vio_set_uniform($this->ctx, 'u_frag_wind', $this->fragWind());
        vio_set_uniform($this->ctx, 'u_foliage_motion', $this->foliageMotion);
        vio_set_uniform($this->ctx, 'u_foliage_fade', $this->foliageFade);
        vio_set_uniform($this->ctx, 'u_shadow_camera_pos', $camera !== null ? [$camera->x, $camera->y, $camera->z] : [0.0, 0.0, 0.0]);
        $sway = false;
        $dapple = 0.0;
        vio_set_uniform($this->ctx, 'u_foliage_wind', 0);
        vio_set_uniform($this->ctx, 'u_shadow_dapple', 0.0);
        if ($records !== null) {
            vio_submit_batch($this->ctx, $records);
            return;
        }
        foreach ($draws as $draw) {
            $wants = ($draw[3] ?? false) === true;
            if ($wants !== $sway) {
                $sway = $wants;
                vio_set_uniform($this->ctx, 'u_foliage_wind', $sway ? 1 : 0);
            }
            $d = $draw[4] ?? 0.0;
            if ($d !== $dapple) {
                $dapple = $d;
                vio_set_uniform($this->ctx, 'u_shadow_dapple', $dapple);
            }
            if (is_string($draw[1])) {
                vio_draw_instanced($this->ctx, $draw[0], $draw[1], $draw[2]);
            } else {
                vio_draw_instanced_buffer($this->ctx, $draw[0], $draw[1], $draw[2], $draw[5] ?? 0);
            }
        }
    }

    private float $instanceMotionSeconds = 0.0;

    private float $instanceMotionRange = 8.0;

    /**
     * Let the vertex stages finish the motion of instances whose simulation ticks slower than the
     * display: every instanced draw whose matrix carries a packed velocity in its 4th float
     * ({@see InstanceParams::packVelocity()}) is moved by `velocity * $secondsSinceTick` in x and z, in the
     * colour, G-buffer and shadow passes alike. Call it every frame (0 = off). $velocityRange is the
     * `$range` the velocities were packed with. Needs {@see ProcModeShaderRegistry::enableInstanceParams()};
     * without it nothing happens.
     */
    public function setInstanceMotion(float $secondsSinceTick, float $velocityRange = 8.0): void
    {
        $this->instanceMotionSeconds = max(0.0, $secondsSinceTick);
        $this->instanceMotionRange = max(1e-3, $velocityRange);
    }

    private function uploadInstanceMotion(): void
    {
        if (ProcModeShaderRegistry::instanceParamsEnabled()) {
            vio_set_uniform($this->ctx, 'u_instance_motion', [$this->instanceMotionSeconds, $this->instanceMotionRange]);
        }
    }

    /** Whether static draw runs go out through `vio_submit_batch` ({@see setBatchedSubmit()}). */
    private bool $batchedSubmit = false;

    /**
     * Send the shadow cascades' draws as one `vio_submit_batch` call with records built
     * once per frame and reused by every cascade that draws the whole list (with per-cascade culling a cascade
     * that draws only a subset goes out unbatched, as direct calls),
     * instead of one `vio_draw_instanced*` call per draw. Needs a php-vio whose batch takes
     * instanced records; without it this stays off. Off by default: php-vio measured records
     * rebuilt for every single use as slower than direct calls, see the CLAUDE.md note.
     */
    public function setBatchedSubmit(bool $on): void
    {
        $this->batchedSubmit = $on && function_exists('vio_instance_buffer') && function_exists('vio_submit_batch')
            && (getenv('PHPOLYGON_PERF_BATCH_GATE') === '0' || $this->batchRecordsHonourInstances());
    }

    /**
     * Whether `vio_submit_batch` of the loaded php-vio draws a record as an instanced draw
     * ('instances', 'instance_count', 'first_instance'). A release that does not read those keys
     * draws every record once, uninstanced - a batch of cascades would lose all but one instance - so
     * batching stays off unless the build says it can: `vio_backend_info()['caps']['submit_batch_instances']`
     * (php-vio 2.49.0 reports nothing of the kind and ignores the keys, so this is false there).
     * PHPOLYGON_PERF_BATCH_GATE=0 trusts the two functions' existence alone, as before.
     */
    private function batchRecordsHonourInstances(): bool
    {
        $info = function_exists('vio_backend_info') ? vio_backend_info($this->ctx) : false;
        if (!is_array($info)) {
            return false;
        }
        $caps = $info['caps'] ?? null;

        return is_array($caps) && ($caps['submit_batch_instances'] ?? false) === true;
    }

    /**
     * The `vio_submit_batch` records of a resolved shadow list, or null while batching is off.
     * A record carries only what changes between draws (the foliage-wind and dapple uniforms,
     * sticky like everywhere else); the preamble of {@see drawShadowList()} sets their start state.
     *
     * @param list<array{0: \VioMesh, 1: string|\VioInstanceBuffer, 2: int, 3?: bool, 4?: float, 5?: int}> $draws
     * @return list<array<string, mixed>>|null
     */
    private function shadowBatchRecords(array $draws): ?array
    {
        if (!$this->batchedSubmit || $draws === []) {
            return null;
        }
        $records = [];
        $sway = false;
        $dapple = 0.0;
        foreach ($draws as $draw) {
            $record = ['mesh' => $draw[0], 'instances' => $draw[1], 'instance_count' => $draw[2], 'first_instance' => $draw[5] ?? 0];
            $uniforms = [];
            $wants = ($draw[3] ?? false) === true;
            if ($wants !== $sway) {
                $sway = $wants;
                $uniforms['u_foliage_wind'] = $sway ? 1 : 0;
            }
            $d = $draw[4] ?? 0.0;
            if ($d !== $dapple) {
                $dapple = $d;
                $uniforms['u_shadow_dapple'] = $dapple;
            }
            if ($uniforms !== []) {
                $record['uniforms'] = $uniforms;
            }
            $records[] = $record;
        }

        return $records;
    }

    /**
     * One instanced draw: from a packed matrix string (copied to the GPU by this
     * call) or from a persistent `VioInstanceBuffer` at instance $first (nothing
     * is copied, see {@see VioInstanceBufferSink}).
     */
    private function drawInstanced(\VioMesh $mesh, string|\VioInstanceBuffer $data, int $count, int $first = 0): void
    {
        $t = $this->profiling ? hrtime(true) : 0;
        if (is_string($data)) {
            vio_draw_instanced($this->ctx, $mesh, $data, $count);
        } else {
            vio_draw_instanced_buffer($this->ctx, $mesh, $data, $count, $first);
        }
        if ($this->profiling) {
            $this->nativeNs += hrtime(true) - $t;
        }
    }

    /**
     * A persistent-instance-buffer sink for {@see CellInstanceBuffers}, or null
     * when the loaded php-vio has none (the commands then stay packed strings,
     * as before). Pass the result as `new CellInstanceBuffers(sink: ...)`.
     *
     * @param int $minChunkBytes size of a cell's first GPU buffer, see {@see VioInstanceBufferSink}
     */
    public function createInstanceBufferSink(int $minChunkBytes = 262144): ?InstanceBufferSink
    {
        return VioInstanceBufferSink::available() ? new VioInstanceBufferSink($this->ctx, $minChunkBytes) : null;
    }

    /** A material's dappled-shadow amount (0..1, rounded so groups stay few). */
    private function shadowDappleOf(string $materialId): float
    {
        $d = MaterialRegistry::get($materialId)->shadowDapple ?? 0.0;
        return round(max(0.0, min(1.0, $d)), 2);
    }

    /** Whether a material's foliage sway also bends its shadow. */
    private function swaysInShadow(string $materialId): bool
    {
        return MaterialRegistry::get($materialId)?->foliageWind === true;
    }

    private function bindShadowPipeline(string $program = 'shadow'): void
    {
        $key = 'shadow:' . $program;

        if (!isset($this->pipelineCache[$key])) {
            $shader = $this->shaderCache[$program];

            // Use VIO_CULL_NONE, not VIO_CULL_FRONT. Front-face culling is the
            // classic "render back faces into the shadow map" peter-panning
            // trick, but it only works for CLOSED, double-sided geometry. Our
            // procedural GROUND / terrain is a single-sided up-facing surface —
            // front-face culling would discard it entirely so it never writes
            // depth into the shadow map. CULL_NONE makes the ground write its
            // true depth, so its own fragments compare lit; acne is held off by
            // the depth_bias / slope_scaled_depth_bias below plus the shader's
            // NdotL bias.
            //
            // (This was once mis-attributed as the D3D12 "dark disc" fix. It is
            // not — the disc was u_shadow_map sharing cascade 0's texture unit,
            // fixed in uploadShadowUniforms. CULL_NONE remains the correct cull
            // mode for single-sided casters regardless.)
            //
            // REVERT: restore 'cull_mode' => VIO_CULL_FRONT to go back to the
            // back-face-only shadow pass (the prior baseline).
            $pipeline = $this->createPipeline([
                'shader' => $shader,
                'depth_test' => true,
                'cull_mode' => VIO_CULL_NONE,
                'blend' => VIO_BLEND_NONE,
                'depth_bias' => 1.0,
                'slope_scaled_depth_bias' => 1.0,
            ]);

            if ($pipeline === false) {
                return;
            }

            $this->pipelineCache[$key] = $pipeline;
        }

        vio_bind_pipeline($this->ctx, $this->pipelineCache[$key]);
    }

    // ----------------------------------------------------------------
    // Skybox / Cubemap
    // ----------------------------------------------------------------

    private function initSkyboxMesh(): void
    {
        // Huge cube (±500 units). The vertex shader strips the view matrix's
        // translation so the cube stays centred on the camera; the large
        // size ensures the cube is always beyond the near plane regardless
        // of camera position within the scene, and the projected depth is
        // close to the far plane so LEQUAL lets opaque geometry win at
        // every already-rendered pixel.
        // Size chosen so the farthest cube vertex (diagonal corner) is
        // just inside a 500-unit camera far plane: 250 * sqrt(3) ≈ 433.
        $s = 250.0;
        $v = [
            -$s, -$s, -$s,
             $s, -$s, -$s,
             $s,  $s, -$s,
            -$s,  $s, -$s,
            -$s, -$s,  $s,
             $s, -$s,  $s,
             $s,  $s,  $s,
            -$s,  $s,  $s,
        ];

        $indices = [
            3,0,1, 1,2,3, // back  (-Z)
            4,0,3, 3,7,4, // left  (-X)
            1,5,6, 6,2,1, // right (+X)
            4,7,6, 6,5,4, // front (+Z)
            3,2,6, 6,7,3, // top   (+Y)
            0,4,5, 5,1,0, // bottom(-Y)
        ];

        $mesh = vio_mesh($this->ctx, [
            'vertices' => $v,
            'indices' => $indices,
            'layout' => [
                ['location' => 0, 'components' => 3],
            ],
        ]);

        if ($mesh !== false) {
            $this->skyboxMesh = $mesh;
        }
    }

    private function loadCubemap(string $cubemapId): ?VioCubemap
    {
        // Resolve the current source first so cache freshness can be checked
        // by object identity — CubemapRegistry hands out the same instance
        // until someone calls registerProcedural again with new data.
        $source = CubemapRegistry::isProcedural($cubemapId)
            ? CubemapRegistry::getProcedural($cubemapId)
            : CubemapRegistry::get($cubemapId);

        if (isset($this->cubemapCache[$cubemapId])) {
            $cached = $this->cubemapCache[$cubemapId];
            if ($cached['source'] === $source) {
                return $cached['cubemap'];
            }
            // Source was replaced (e.g. DayNightSystem regenerated the sky).
            // Drop the cache entry so we re-upload below; the old VioCubemap
            // is released by PHP's GC once the last reference goes out of scope.
            unset($this->cubemapCache[$cubemapId]);
        }

        if ($source === null) {
            return null;
        }

        $cubemap = false;
        if ($source instanceof CubemapData) {
            $cubemap = vio_cubemap($this->ctx, [
                'pixels' => $source->faces,
                'width' => $source->resolution,
                'height' => $source->resolution,
            ]);
        } elseif ($source instanceof CubemapFaces) {
            $cubemap = vio_cubemap($this->ctx, [
                'faces' => $source->toArray(),
            ]);
        }

        if ($cubemap === false) {
            return null;
        }

        $this->cubemapCache[$cubemapId] = ['cubemap' => $cubemap, 'source' => $source];
        return $cubemap;
    }

    private function renderAtmosphericSky(SetSky $sky): void
    {
        $quad = $this->screenQuad;
        $viewMatrix = $this->currentViewMatrix;
        $projMatrix = $this->currentProjectionMatrix;
        if ($quad === null || $viewMatrix === null || $projMatrix === null) {
            return;
        }

        // Build inverse(projection * view_without_translation). The fragment
        // shader uses this to unproject NDC back into a world-space view
        // direction. Translation is stripped so direction is independent of
        // camera position — the sky only depends on where the camera LOOKS.
        $vm = $viewMatrix->toArray();
        $rotView = new Mat4([
            $vm[0], $vm[1], $vm[2], 0.0,
            $vm[4], $vm[5], $vm[6], 0.0,
            $vm[8], $vm[9], $vm[10], 0.0,
            0.0,    0.0,    0.0,     1.0,
        ]);
        // GL convention: gl_Position = projection * view * worldPos, so
        // the clip→world mapping we need is inverse(projection * rotView).
        $invVP = $projMatrix->multiply($rotView)->inverse()->toArray();

        // A lightning flash lasts a frame or two: the cache would miss it, so those frames draw the clouds live.
        $cached = $this->settings->skyCloudCache && $this->skyCloudCube !== null && $this->skyCloudCubeNext !== null && $sky->lightning <= 0.0;
        $this->drawSkyLayers($sky, $invVP, $this->sceneTargetIsHdr(), $this->mrtThisFrame, $cached ? 2 : 0);
    }

    /** @var array<int, \VioRenderTarget> three cube targets, rotating */
    private array $skyCloudTargets = [];
    /** @var array<int, \VioCubemap> */
    private array $skyCloudCubes = [];
    /** Shown snapshots: the older and the newer one (slots into the arrays above). */
    private int $skyCloudOld = -1;
    private int $skyCloudNew = -1;
    /** The snapshot being built, one face per frame, with the sky of its start. */
    private ?SetSky $skyCloudBuildSky = null;
    private int $skyCloudBuildFace = 0;
    private float $skyCloudBuildStartedAt = -1.0e9;
    private float $skyCloudBlendStart = 0.0;
    private int $skyCloudFacesLastFrame = 0;
    /** What drawSkyLayers() blends: older cube, newer cube, weight of the newer. */
    private ?\VioCubemap $skyCloudCube = null;
    private ?\VioCubemap $skyCloudCubeNext = null;
    private float $skyCloudBlend = 0.0;
    private const SKY_CLOUD_FACE = 512;
    private const SKY_CLOUD_INTERVAL = 0.5;

    /**
     * Sky cloud cache (shader plan 9.1, temporal in 4.3): the raymarched clouds go
     * into 512-pixel HDR cubes (straight alpha), the screen then only looks them up.
     * The first snapshot is filled at once; after that a new one starts every
     * SKY_CLOUD_INTERVAL seconds and is built one face per frame - with the sky as
     * of its start, so the faces meet without seams - into the third cube, never
     * more than one face per frame. The screen blends the two newest snapshots
     * over the interval, so the clouds drift smoothly instead of jumping.
     * False where cube targets are missing.
     */
    private function updateSkyCloudCache(SetSky $sky): bool
    {
        $this->skyCloudFacesLastFrame = 0;
        if ($this->skyCloudNew < 0) {
            if ($this->skyCloudTarget(0) === null) {
                return false;
            }
            for ($face = 0; $face < 6; $face++) {
                $this->renderSkyCloudFace(0, $face, $sky);
            }
            $this->skyCloudOld = $this->skyCloudNew = 0;
            $this->skyCloudBuildStartedAt = $this->skyCloudBlendStart = $this->globalTime;
        } else {
            if ($this->skyCloudBuildSky === null && $this->globalTime - $this->skyCloudBuildStartedAt >= self::SKY_CLOUD_INTERVAL) {
                $this->skyCloudBuildSky = $sky;
                $this->skyCloudBuildFace = 0;
                $this->skyCloudBuildStartedAt = $this->globalTime;
            }
            if ($this->skyCloudBuildSky !== null) {
                $slot = 0;
                while ($slot === $this->skyCloudOld || $slot === $this->skyCloudNew) {
                    $slot++;
                }
                if ($this->skyCloudTarget($slot) === null) {
                    $this->skyCloudBuildSky = null;
                } else {
                    $this->renderSkyCloudFace($slot, $this->skyCloudBuildFace, $this->skyCloudBuildSky);
                    if (++$this->skyCloudBuildFace === 6) {
                        $this->skyCloudOld = $this->skyCloudNew;
                        $this->skyCloudNew = $slot;
                        $this->skyCloudBuildSky = null;
                        $this->skyCloudBlendStart = $this->globalTime;
                    }
                }
            }
        }
        if ($this->skyCloudFacesLastFrame > 0) {
            vio_unbind_render_target($this->ctx);
            $this->gpuMark('sky_cloud_cache');
        }
        $this->skyCloudCube = $this->skyCloudCubes[$this->skyCloudOld] ?? null;
        $this->skyCloudCubeNext = $this->skyCloudCubes[$this->skyCloudNew] ?? null;
        $this->skyCloudBlend = $this->skyCloudOld === $this->skyCloudNew ? 1.0
            : max(0.0, min(1.0, ($this->globalTime - $this->skyCloudBlendStart) / self::SKY_CLOUD_INTERVAL));
        return $this->skyCloudCube !== null && $this->skyCloudCubeNext !== null;
    }

    /** The cube target of a cache slot, allocated on first use; null where cube targets are missing. */
    private function skyCloudTarget(int $slot): ?\VioRenderTarget
    {
        if (!isset($this->skyCloudTargets[$slot])) {
            if (!VioEnvironmentCubemap::isSupported($this->ctx)) {
                return null;
            }
            $rt = vio_render_target($this->ctx, ['cube' => true, 'size' => self::SKY_CLOUD_FACE, 'hdr' => true]);
            if ($rt === false) {
                return null;
            }
            $this->skyCloudTargets[$slot] = $rt;
        }
        return $this->skyCloudTargets[$slot];
    }

    private function renderSkyCloudFace(int $slot, int $face, SetSky $sky): void
    {
        $rt = $this->skyCloudTargets[$slot];
        $faceVP = VioEnvironmentCubemap::faceInverseViewProjections($this->conventions()->flipRenderTargetClipY())[$face];
        vio_bind_render_target($this->ctx, $rt, $face);
        vio_clear($this->ctx, 0.0, 0.0, 0.0, 0.0);
        vio_viewport($this->ctx, 0, 0, self::SKY_CLOUD_FACE, self::SKY_CLOUD_FACE);
        $this->drawSkyLayers($sky, $faceVP, true, false, 1);
        $this->skyCloudFacesLastFrame++;
        if (!isset($this->skyCloudCubes[$slot])) {
            $cm = vio_render_target_cubemap($rt);
            if ($cm !== false) {
                $this->skyCloudCubes[$slot] = $cm;
            }
        }
    }

    /** Cube faces the sky cloud cache rendered in the last frame (test/diagnostic hook). */
    public function skyCloudFacesRenderedLastFrame(): int
    {
        return $this->skyCloudFacesLastFrame;
    }


    /**
     * The GPU-rendered sky environment cubemap, once a SetSky has been rendered
     * on a backend with cube render targets (null otherwise). Test/diagnostic hook.
     */
    public function environmentCubemap(): ?\VioCubemap
    {
        return $this->envCubemap?->cubemap();
    }

    /**
     * Render the sky into the six faces of the environment cube target when the
     * SetSky inputs changed, then rebuild its mip chain. Binds/unbinds its own
     * target; leaves the swapchain bound. No-op on backends without cube RTs.
     */
    private function updateEnvironmentCubemap(SetSky $sky): void
    {
        if ($this->screenQuad === null) {
            return;
        }
        $env = $this->envCubemap ??= new VioEnvironmentCubemap($this->ctx);
        if (!$env->ensureAllocated()) {
            return;
        }
        if (!$env->needsUpdate($sky)) {
            // A cube that exists but was drawn before the ambient asked for it: read its harmonics now.
            $existing = $env->target();
            if ($existing !== null && $this->skyAmbient?->fromCubemap === true && $this->skySh === null && $env->cubemap() !== null) {
                $this->readSkySh($existing);
            }
            return;
        }
        $rt = $env->target();
        if ($rt === null) {
            return;
        }
        $faceSize = VioEnvironmentCubemap::FACE_SIZE;
        $flipClipY = $this->conventions()->flipRenderTargetClipY();
        foreach (VioEnvironmentCubemap::faceInverseViewProjections($flipClipY) as $face => $invVP) {
            vio_bind_render_target($this->ctx, $rt, $face);
            vio_clear($this->ctx, 0.0, 0.0, 0.0, 1.0);
            vio_viewport($this->ctx, 0, 0, $faceSize, $faceSize);
            // LDR cube (BGRA8): never linearise for the HDR resolve here.
            $this->drawSkyLayers($sky, $invVP, false);
        }
        vio_unbind_render_target($this->ctx);
        vio_generate_mipmaps($this->ctx, $rt);
        $env->markRendered($sky);
        if ($this->skyAmbient?->fromCubemap === true) {
            $this->readSkySh($rt);
        }
        $this->gpuMark('envcube');
    }

    /**
     * The layered fullscreen sky passes (gradient, sun, moon, stars, clouds,
     * haze) for one view: $invVP is inverse(projection * rotation-only view).
     * Shared by the on-screen sky and the environment-cubemap face passes.
     *
     * @param array<float> $invVP column-major float[16]
     * @param int $mode 0 every layer, 1 only the clouds (into the cache), 2 every layer with the clouds from the cache
     */
    private function drawSkyLayers(SetSky $sky, array $invVP, bool $hdr, bool $mrt = false, int $mode = 0): void
    {
        $quad = $this->screenQuad;
        if ($quad === null) {
            return;
        }
        $camPos = $this->cameraPosition ?? new Vec3(0.0, 0.0, 0.0);
        $sunDir = $sky->sunDirection;

        // The sky is composited as one layered fullscreen pass per element: the
        // gradient writes opaque, then sun/moon/stars ADD light and clouds/haze
        // alpha-blend on top. Each element is skipped entirely when its driving
        // value is zero, so an "off" element costs nothing — and each lives in
        // its own shader (sky_*.frag.glsl), editable/toggleable on its own.

        // 1. Base gradient (opaque) — always (not into the cloud cache).
        if ($mode !== 1) {
        $this->bindSkyPipeline('sky_gradient', VIO_BLEND_NONE, $hdr, $mrt);
        vio_set_uniform($this->ctx, 'u_sky_inv_vp', $invVP);
        vio_set_uniform($this->ctx, 'u_zenith_color', [$sky->zenithColor->r, $sky->zenithColor->g, $sky->zenithColor->b]);
        vio_set_uniform($this->ctx, 'u_horizon_color', [$sky->horizonColor->r, $sky->horizonColor->g, $sky->horizonColor->b]);
        vio_set_uniform($this->ctx, 'u_ground_color', [$sky->groundColor->r, $sky->groundColor->g, $sky->groundColor->b]);
        $sunDirLen = max(1e-6, $sunDir->length());
        vio_set_uniform($this->ctx, 'u_sun_direction', [$sunDir->x / $sunDirLen, $sunDir->y / $sunDirLen, $sunDir->z / $sunDirLen]);
        vio_set_uniform($this->ctx, 'u_sun_color', [$sky->sunColor->r, $sky->sunColor->g, $sky->sunColor->b]);
        vio_set_uniform($this->ctx, 'u_high_fog', $sky->highFog);
        vio_set_uniform($this->ctx, 'u_physical_sky', $sky->physicalSky);
        $glow = max(0.0, $sky->cityGlowIntensity);
        vio_set_uniform($this->ctx, 'u_city_glow', [$sky->cityGlowColor->r * $glow, $sky->cityGlowColor->g * $glow, $sky->cityGlowColor->b * $glow]);
        vio_set_uniform($this->ctx, 'u_city_glow_height', max(0.01, $sky->cityGlowHeight));
        vio_draw($this->ctx, $quad);
        }

        // 2. Sun (additive).
        if ($mode !== 1 && $sky->sunIntensity > 0.0) {
            $this->bindSkyPipeline('sky_sun', VIO_BLEND_ADDITIVE, $hdr, $mrt);
            vio_set_uniform($this->ctx, 'u_sky_inv_vp', $invVP);
            vio_set_uniform($this->ctx, 'u_sun_direction', [$sunDir->x, $sunDir->y, $sunDir->z]);
            vio_set_uniform($this->ctx, 'u_sun_color', [$sky->sunColor->r, $sky->sunColor->g, $sky->sunColor->b]);
            vio_set_uniform($this->ctx, 'u_sun_intensity', $sky->sunIntensity);
            vio_set_uniform($this->ctx, 'u_sun_size', $sky->sunSize);
            vio_set_uniform($this->ctx, 'u_sun_glow_size', $sky->sunGlowSize);
            vio_set_uniform($this->ctx, 'u_sun_glow_intensity', $sky->sunGlowIntensity);
            vio_draw($this->ctx, $quad);
        }

        // 3. Moon (additive).
        if ($mode !== 1 && $sky->moonIntensity > 0.0) {
            $moonDir = $sky->moonDirection ?? new Vec3(0.0, -1.0, 0.0);
            $this->bindSkyPipeline('sky_moon', VIO_BLEND_ADDITIVE, $hdr, $mrt);
            vio_set_uniform($this->ctx, 'u_sky_inv_vp', $invVP);
            vio_set_uniform($this->ctx, 'u_moon_direction', [$moonDir->x, $moonDir->y, $moonDir->z]);
            vio_set_uniform($this->ctx, 'u_moon_color', [$sky->moonColor->r, $sky->moonColor->g, $sky->moonColor->b]);
            vio_set_uniform($this->ctx, 'u_moon_intensity', $sky->moonIntensity);
            vio_set_uniform($this->ctx, 'u_moon_phase', $sky->moonPhase);
            vio_set_uniform($this->ctx, 'u_sun_size', $sky->sunSize);
            vio_set_uniform($this->ctx, 'u_sun_glow_size', $sky->sunGlowSize);
            vio_draw($this->ctx, $quad);
        }

        // 4. Stars (additive).
        if ($mode !== 1 && ($sky->starBrightness > 0.0 || $sky->aurora > 0.0)) {
            // A shaped starfield is a program of its own, so the default one stays exactly as it was.
            $shaped = [$sky->starSize, $sky->starDensity, $sky->starVariation] !== [1.0, 1.0, 0.0]
                && $this->ensureStarPointsProgram($mrt);
            $this->bindSkyPipeline($shaped ? 'sky_star_points' : 'sky_stars', VIO_BLEND_ADDITIVE, $hdr, $mrt);
            vio_set_uniform($this->ctx, 'u_sky_inv_vp', $invVP);
            vio_set_uniform($this->ctx, 'u_star_brightness', $sky->starBrightness);
            if ($shaped) {
                vio_set_uniform($this->ctx, 'u_star_shape', [
                    max(0.1, min(1.0, $sky->starSize)),
                    max(0.0, min(4.0, $sky->starDensity)),
                    max(0.0, min(1.0, $sky->starVariation)),
                ]);
            }
            vio_set_uniform($this->ctx, 'u_aurora', $sky->aurora);
            vio_set_uniform($this->ctx, 'u_sky_time', $sky->time);
            vio_set_uniform($this->ctx, 'u_high_fog', $sky->highFog);
            vio_draw($this->ctx, $quad);
        }

        // A rainbow (shader plan 4.1) on wet ground once the rain stops, with the
        // sun up but lower than the bow's 42 degrees; drawn by the cloud pass.
        $sunLen = max(1e-6, $sky->sunDirection->length());
        $sunY = $sky->sunDirection->y / $sunLen;
        $rainbow = $this->rainbowStrength($this->rainWetness, $this->raining, $sunY, $sky->sunIntensity);

        $haloSigma = (float) ($this->snippetParameters['u_light_halo'] ?? 0.0) + 0.03 * min(1.0, $this->rainWetness);
        $skyHalos = $haloSigma > 0.0 && $this->skyHaloLights !== [];

        // 5. Clouds (alpha).
        if ($sky->cloudCover > 0.0 || $rainbow > 0.0 || $skyHalos) {
            // Normalise wind direction in the XZ plane so clouds drift in world space.
            $wd = $sky->cloudWindDirection;
            $wl = sqrt($wd->x * $wd->x + $wd->z * $wd->z);
            $wx = $wl > 1e-6 ? $wd->x / $wl : 1.0;
            $wz = $wl > 1e-6 ? $wd->z / $wl : 0.0;

            $cloudCube = $this->skyCloudCube;
            $cloudNext = $this->skyCloudCubeNext;
            if ($mode === 2 && $cloudCube !== null && $cloudNext !== null) {
                $this->bindSkyPipeline('sky_cloud_cache', VIO_BLEND_ALPHA, $hdr, $mrt);
                vio_set_uniform($this->ctx, 'u_sky_inv_vp', $invVP);
                vio_set_uniform($this->ctx, 'u_cloud_cache', 0);
                vio_set_uniform($this->ctx, 'u_cloud_cache_next', 1);
                vio_set_uniform($this->ctx, 'u_cloud_blend', $this->skyCloudBlend);
                vio_bind_cubemap($this->ctx, $cloudCube, 0);
                vio_bind_cubemap($this->ctx, $cloudNext, 1);
                vio_draw($this->ctx, $quad);
            } else {
            $this->bindSkyPipeline('sky_clouds', $mode === 1 ? VIO_BLEND_NONE : VIO_BLEND_ALPHA, $hdr, $mrt);
            vio_set_uniform($this->ctx, 'u_sky_inv_vp', $invVP);
            vio_set_uniform($this->ctx, 'u_camera_pos', [$camPos->x, $camPos->y, $camPos->z]);
            vio_set_uniform($this->ctx, 'u_sun_direction', [$sunDir->x, $sunDir->y, $sunDir->z]);
            vio_set_uniform($this->ctx, 'u_sun_color', [$sky->sunColor->r, $sky->sunColor->g, $sky->sunColor->b]);
            vio_set_uniform($this->ctx, 'u_sun_intensity', $sky->sunIntensity);
            vio_set_uniform($this->ctx, 'u_cloud_cover', $sky->cloudCover);
            vio_set_uniform($this->ctx, 'u_cloud_altitude', $sky->cloudAltitude);
            vio_set_uniform($this->ctx, 'u_cloud_density', $sky->cloudDensity);
            vio_set_uniform($this->ctx, 'u_cloud_offset', $sky->cloudDrift());
            vio_set_uniform($this->ctx, 'u_cloud_wind_dir', [$wx, $wz]);
            vio_set_uniform($this->ctx, 'u_cloud_darkness', $sky->cloudDarkness);
            vio_set_uniform($this->ctx, 'u_lightning', $sky->lightning);
            vio_set_uniform($this->ctx, 'u_rainbow', $rainbow);
            $haloCount = $skyHalos ? intdiv(count($this->skyHaloLights), 2) : 0;
            vio_set_uniform($this->ctx, 'u_halo_count', $haloCount);
            vio_set_uniform($this->ctx, 'u_halo_sigma', $haloSigma);
            for ($i = 0; $i < $haloCount * 2; $i++) {
                vio_set_uniform($this->ctx, "u_halo_lights[{$i}]", $this->skyHaloLights[$i]);
            }
            vio_set_uniform($this->ctx, 'u_lightning_dir', [sin($sky->lightningAzimuth), cos($sky->lightningAzimuth)]);
            vio_set_uniform($this->ctx, 'u_lightning_volume', [$sky->lightningDistance, $sky->lightningInCloud ? 1.0 : 0.0]);
            vio_draw($this->ctx, $quad);
            }
        }

        // 6. Horizon haze (alpha).
        if ($mode !== 1 && $sky->fogDensity > 0.0) {
            $this->bindSkyPipeline('sky_haze', VIO_BLEND_ALPHA, $hdr, $mrt);
            vio_set_uniform($this->ctx, 'u_sky_inv_vp', $invVP);
            vio_set_uniform($this->ctx, 'u_horizon_color', [$sky->horizonColor->r, $sky->horizonColor->g, $sky->horizonColor->b]);
            vio_set_uniform($this->ctx, 'u_fog_density', $sky->fogDensity);
            vio_draw($this->ctx, $quad);
        }
    }

    /**
     * Bind a sky-element pipeline (cached per shader id + blend). Every sky pass
     * is a fullscreen quad with depth-test off; only the blend mode differs —
     * NONE for the opaque gradient, ADDITIVE for emissive elements (sun/moon/
     * stars), ALPHA for clouds/haze.
     */
    private function bindSkyPipeline(string $shaderId, int $blend, ?bool $hdrOverride = null, bool $mrt = false): void
    {
        $hdr = $hdrOverride ?? $this->sceneTargetIsHdr();
        $key = 'sky:' . $shaderId . ($mrt ? ':mrt' . ($this->motionThisFrame ? ':mv' : '') : ($hdr ? ':hdr' : ''));
        if (!isset($this->pipelineCache[$key])) {
            $shader = $this->shaderCache[$mrt ? $shaderId . '_mrt' : $shaderId] ?? null;
            if ($shader === null) {
                return;
            }
            $cfg = [
                'shader' => $shader,
                'depth_test' => false,
                'cull_mode' => VIO_CULL_NONE,
                'blend' => $blend,
                // Sky draws into the FP16 scene target on the HDR path — match
                // the PSO RTV format. No-op off D3D12.
                'hdr' => $hdr,
            ];
            if ($mrt) {
                // Into the MRT scene target the sky is unlit local light: write
                // attachment 1 only (with this layer's blend), leave sun / ambient
                // at 0 and the G-buffer at its cleared "sky" value.
                $cfg = $this->localOnlyMrtConfig($blend) + $cfg;
            }
            $pipeline = $this->createPipeline($cfg);
            if ($pipeline === false) {
                return;
            }
            $this->pipelineCache[$key] = $pipeline;
        }
        vio_bind_pipeline($this->ctx, $this->pipelineCache[$key]);
        // ALL sky shaders linearise their (display-referred) colour under HDR so
        // the resolve tonemap reproduces the authored look. The additive
        // sun/moon/stars passes inverse-tonemap their additive contribution too,
        // so an isolated disc/glow round-trips to its LDR appearance (no
        // over-bright/over-spread under HDR).
        vio_set_uniform($this->ctx, 'u_linear_output', ($hdr || $mrt) ? 1 : 0);
    }

    private function renderSkybox(string $cubemapId): void
    {
        $viewMatrix = $this->currentViewMatrix;
        $projMatrix = $this->currentProjectionMatrix;
        $skyMesh = $this->skyboxMesh;

        if ($skyMesh === null || $viewMatrix === null || $projMatrix === null) {
            return;
        }

        $cubemap = $this->loadCubemap($cubemapId);
        if ($cubemap === null) {
            return;
        }

        // Skybox pipeline: depth test LEQUAL, no cull (inside of cube)
        $this->bindSkyboxPipeline();
        // Display-referred cubemap into a linear target (FP16 scene or MRT composite).
        vio_set_uniform($this->ctx, 'u_linear_output', ($this->sceneTargetIsHdr() || $this->mrtThisFrame) ? 1 : 0);

        // View matrix without translation (skybox follows camera)
        $vm = $viewMatrix->toArray();
        $rotView = new Mat4([
            $vm[0], $vm[1], $vm[2], $vm[3],
            $vm[4], $vm[5], $vm[6], $vm[7],
            $vm[8], $vm[9], $vm[10], $vm[11],
            0.0,    0.0,    0.0,     1.0,
        ]);

        vio_set_uniform($this->ctx, 'u_view', $rotView->toArray());
        vio_set_uniform($this->ctx, 'u_projection', $projMatrix->toArray());

        vio_bind_cubemap($this->ctx, $cubemap, 0);
        vio_set_uniform($this->ctx, 'u_skybox', 0);

        vio_draw($this->ctx, $skyMesh);
    }

    private function bindSkyboxPipeline(): void
    {
        $hdr = $this->sceneTargetIsHdr();
        $mrt = $this->mrtThisFrame;
        $key = 'skybox:skybox' . ($mrt ? ':mrt' . ($this->motionThisFrame ? ':mv' : '') : ($hdr ? ':hdr' : ''));

        if (!isset($this->pipelineCache[$key])) {
            $shader = $this->shaderCache[$mrt ? 'skybox_mrt' : 'skybox'] ?? $this->shaderCache['skybox'];

            // Skybox is rendered FIRST (before opaque geometry) with depth
            // test disabled. The cube fills every pixel with cubemap color;
            // opaque geometry then overwrites with its own depth writes.
            // This avoids the classic .xyww far-plane trick which doesn't
            // survive SPIRV-Cross's HLSL depth-convention fixup, and it
            // also avoids far-plane clipping at the cube's diagonal corners.
            $cfg = [
                'shader' => $shader,
                'depth_test' => false,
                'cull_mode' => VIO_CULL_NONE,
                'blend' => VIO_BLEND_NONE,
                // Skybox draws into the FP16 scene target on the HDR path.
                'hdr' => $hdr,
            ];
            if ($mrt) {
                // Local (unlit) light only — see bindSkyPipeline().
                $cfg = $this->localOnlyMrtConfig(VIO_BLEND_NONE) + $cfg;
            }
            $pipeline = $this->createPipeline($cfg);

            if ($pipeline === false) {
                return;
            }

            $this->pipelineCache[$key] = $pipeline;
        }

        vio_bind_pipeline($this->ctx, $this->pipelineCache[$key]);
    }

    // ----------------------------------------------------------------
    // Mesh management
    // ----------------------------------------------------------------

    /** The vertex layout of every registry mesh: position, normal, uv (float32, interleaved). */
    private const array MESH_LAYOUT = [
        ['location' => 0, 'components' => 3],
        ['location' => 1, 'components' => 3],
        ['location' => 2, 'components' => 2],
    ];

    private ?bool $rawMeshes = null;

    private int $meshRemovalsSeen = 0;

    /**
     * Whether `vio_mesh` takes raw float32 / index strings. Probed once per renderer with a
     * one-triangle mesh (php-vio has no feature flag for it): an older extension answers that
     * call with a warning or an error and the renderer keeps the array path.
     */
    private function rawMeshesSupported(): bool
    {
        if ($this->rawMeshes !== null) {
            return $this->rawMeshes;
        }
        if (!defined('VIO_INDEX_UINT16')) {
            return $this->rawMeshes = false;
        }
        try {
            $probe = @vio_mesh($this->ctx, [
                'vertices' => pack('g*', 0, 0, 0, 0, 0, 1, 0, 0, 1, 0, 0, 0, 0, 1, 1, 0, 0, 1, 0, 0, 0, 1, 0, 1),
                'indices' => pack('v*', 0, 1, 2),
                'index_type' => VIO_INDEX_UINT16,
                'layout' => self::MESH_LAYOUT,
            ]);
        } catch (\Throwable) {
            $probe = false;
        }

        return $this->rawMeshes = $probe instanceof VioMesh;
    }

    /**
     * Release what the renderer built for mesh ids that were unregistered from
     * {@see MeshRegistry} since the last frame: the GPU mesh (php-vio frees its
     * buffers when the last reference goes), the box, the meshlet buffers.
     */
    private function sweepUnregisteredMeshes(): void
    {
        $generation = MeshRegistry::removalGeneration();
        if ($generation === $this->meshRemovalsSeen) {
            return;
        }
        $this->meshRemovalsSeen = $generation;
        foreach ([$this->meshCache, $this->meshAabbCache, $this->oneSidedFlatCache, $this->meshletMeshes] as $cache) {
            foreach (array_keys($cache) as $key) {
                $meshId = (string) $key;
                if (!MeshRegistry::has($meshId)) {
                    unset($this->meshCache[$meshId], $this->meshCacheVersions[$meshId], $this->meshAabbCache[$meshId], $this->oneSidedFlatCache[$meshId], $this->meshletMeshes[$meshId]);
                    BatchBounds::forgetMesh($meshId);
                    MeshBounds::forget($meshId);
                }
            }
        }
    }

    private function uploadMesh(string $meshId): ?VioMesh
    {
        $version = MeshRegistry::version($meshId);
        if (isset($this->meshCache[$meshId]) && ($this->meshCacheVersions[$meshId] ?? -1) === $version) {
            return $this->meshCache[$meshId];
        }

        // A first use inside a frame: the frame recorder has to be able to name this hitch.
        $uploadStart = hrtime(true);
        $vioMesh = false;
        $packed = MeshRegistry::packed($meshId);
        if ($packed !== null && $this->rawMeshesSupported()) {
            // Raw strings straight into vio_mesh: no float arrays, no PHP-side interleave of the whole mesh.
            $vioMesh = vio_mesh($this->ctx, [
                'vertices' => MeshRegistry::gpuVertices($meshId) ?? $packed->gpuVertexBytes(),
                'indices' => $packed->gpuIndexBytes(),
                'index_type' => $packed->index32 ? VIO_INDEX_UINT32 : VIO_INDEX_UINT16,
                'layout' => self::MESH_LAYOUT,
            ]);
            if ($vioMesh !== false) {
                MeshRegistry::releaseGpuVertices($meshId);
            }
        } else {
            $meshData = MeshRegistry::get($meshId);
            if ($meshData === null) {
                return null;
            }
            $vioMesh = vio_mesh($this->ctx, [
                'vertices' => $this->interleaveMeshData($meshData),
                'indices' => $meshData->indices,
                'layout' => self::MESH_LAYOUT,
            ]);
        }

        if ($vioMesh === false) {
            return null;
        }

        $this->meshCache[$meshId] = $vioMesh;
        $this->meshCacheVersions[$meshId] = $version;
        FrameSpikeRecorder::note(FrameSpikeRecorder::NOTE_UPLOAD, 1, hrtime(true) - $uploadStart);
        return $vioMesh;
    }

    /** @return float[] */
    private function interleaveMeshData(MeshData $meshData): array
    {
        $vertexCount = $meshData->vertexCount();
        $interleaved = [];

        for ($i = 0; $i < $vertexCount; $i++) {
            $vi = $i * 3;
            $ui = $i * 2;

            $interleaved[] = $meshData->vertices[$vi] ?? 0.0;
            $interleaved[] = $meshData->vertices[$vi + 1] ?? 0.0;
            $interleaved[] = $meshData->vertices[$vi + 2] ?? 0.0;

            $interleaved[] = $meshData->normals[$vi] ?? 0.0;
            $interleaved[] = $meshData->normals[$vi + 1] ?? 0.0;
            $interleaved[] = $meshData->normals[$vi + 2] ?? 0.0;

            $interleaved[] = $meshData->uvs[$ui] ?? 0.0;
            $interleaved[] = $meshData->uvs[$ui + 1] ?? 0.0;
        }

        return $interleaved;
    }

    // ----------------------------------------------------------------
    // Drawing
    // ----------------------------------------------------------------

    private function drawTransparentCommand(DrawMesh|DrawMeshInstanced $cmd, Material $material): void
    {
        if ($this->profiling) {
            PerfProfiler::record('render3d.count.transparent_draw.' . ($cmd instanceof DrawMesh ? 'mesh'
                : ($cmd->storageBuffer !== null ? 'storage' : 'instanced')), 0);
        }
        if ($cmd instanceof DrawMesh) {
            $this->drawMeshCommand($cmd->meshId, $material, $cmd->modelMatrix, $cmd->materialId, $cmd->excludeFromGbuffer, $cmd->prevModelMatrix, $cmd->params);
        } else {
            $this->drawMeshInstancedCommand($cmd, $material);
        }
    }

    /**
     * Whether every triangle of $meshId faces the same way: a flat, one-sided
     * pane, quad or particle. Its faces cannot overlap one another on screen,
     * so the transparent pass draws it once without culling. Anything else (a
     * box, a sphere, a double-sided plane) gets its far faces drawn first.
     * Decided by the triangle winding, the same thing the cull mode uses, and
     * cached per mesh registry version.
     */
    private function isOneSidedFlat(string $meshId): bool
    {
        $version = MeshRegistry::version($meshId);
        $cached = $this->oneSidedFlatCache[$meshId] ?? null;
        if ($cached !== null && $cached[0] === $version) {
            return $cached[1];
        }
        $mesh = MeshRegistry::get($meshId);
        $flat = $mesh !== null && $mesh->facesOneWay();
        $this->oneSidedFlatCache[$meshId] = [$version, $flat];
        return $flat;
    }

    /** @param list<float>|null $params DrawMesh::$params */
    private function drawMeshCommand(string $meshId, Material $material, Mat4 $modelMatrix, string $materialId = '', bool $excludeFromGbuffer = false, ?Mat4 $prevModelMatrix = null, ?array $params = null): void
    {
        if ($material->tessellation > 0.0 && !$this->tessMode && $this->tessellationAvailable()) {
            $this->drawTessellated(fn () => $this->drawMeshCommand($meshId, $material, $modelMatrix, $materialId, $excludeFromGbuffer, $prevModelMatrix, $params));
            return;
        }
        $this->applyMaterialShadingRate($material);
        $t = $this->stepsOn ? (int) hrtime(true) : 0;
        $mesh = $this->uploadMesh($meshId);
        if ($this->stepsOn) {
            $this->stepNs[self::STEP_MESH] += (int) hrtime(true) - $t;
        }
        if ($mesh === null) {
            return;
        }
        if ($this->stepsOn) {
            $this->drawCounts['mesh_full']++;
        }

        // Per-draw uniforms (vary per transform — always set), batched.
        $t = $this->stepsOn ? (int) hrtime(true) : 0;
        $matrices = $this->matricesOf($modelMatrix);
        if ($this->stepsOn) {
            $now = (int) hrtime(true);
            $this->stepNs[self::STEP_MATRIX] += $now - $t;
            $t = $now;
        }
        $perDraw = [
            'u_model'          => $matrices[0],
            'u_normal_matrix'  => $matrices[1],
        ];
        if ($this->tessMode) {
            // The control stage reads its own copy (TessellationShaderSource).
            $perDraw['u_tess_model'] = $matrices[0];
            $perDraw['u_tess_instanced'] = 0;
        }
        if ($this->lastUseInstancing !== 0) {
            $perDraw['u_use_instancing'] = 0;
            $this->lastUseInstancing = 0;
        }
        // Motion vectors: only a moved entity uploads last frame's matrix; the
        // flag itself is sticky, so runs of static draws add nothing.
        if ($this->motionThisFrame) {
            if ($prevModelMatrix !== null) {
                $perDraw['u_prev_model'] = $prevModelMatrix->toArray();
                if ($this->lastHasPrev !== 1) {
                    $perDraw['u_has_prev'] = 1;
                    $this->lastHasPrev = 1;
                }
            } elseif ($this->lastHasPrev !== 0) {
                $perDraw['u_has_prev'] = 0;
                $this->lastHasPrev = 0;
            }
        }
        if ($this->instanceParamsThisFrame) {
            $params ??= [0.0, 0.0, 0.0];
            if ($params !== $this->lastDrawParams) {
                $perDraw['u_draw_params'] = $params;
                $this->lastDrawParams = $params;
            }
        }
        $this->setUniforms($perDraw);
        $this->applyGbufferWrite($excludeFromGbuffer ? 0 : 1);
        if ($this->stepsOn) {
            $this->stepNs[self::STEP_PERDRAW] += (int) hrtime(true) - $t;
        }

        // Sticky-uniform dedup: skip the ~28 material uniforms / mesh AABB when
        // unchanged from the previous draw (the opaque pass sorts by material+mesh
        // so identical draws cluster). The textures too, as in the instanced path:
        // the slots still hold what the run's first draw bound.
        $continuesRun = $materialId === $this->lastMaterialId;
        if (!$continuesRun) {
            $t = $this->stepsOn ? (int) hrtime(true) : 0;
            $this->applyMaterialUniforms($material, $materialId);
            if ($this->stepsOn) {
                $this->stepNs[self::STEP_MATERIAL] += (int) hrtime(true) - $t;
            }
            $this->lastMaterialId = $materialId;
        }
        if (!$this->perfTextureSkip || !$continuesRun || $this->boundTexturesFor !== $material) {
            $t = $this->stepsOn ? (int) hrtime(true) : 0;
            $this->bindMaterialTextures($material);
            if ($this->stepsOn) {
                $this->stepNs[self::STEP_TEXTURE] += (int) hrtime(true) - $t;
            }
        }
        if (($material->cloth || $material->foliageWind) && $meshId !== $this->lastMeshId) {
            $this->bindMeshAabb($meshId);
            $this->lastMeshId = $meshId;
        }

        $this->profiling ? $this->drawTimed($mesh) : vio_draw($this->ctx, $mesh);
        if ($material->furLength > 0.0) {
            $this->drawFurShells($material, fn () => $this->profiling ? $this->drawTimed($mesh) : vio_draw($this->ctx, $mesh));
        }
    }

    /**
     * u_model and u_normal_matrix of a model matrix, memoised per matrix object: Mat4 is
     * immutable and a static entity hands the renderer the same object every frame.
     *
     * @return array{0: float[], 1: float[]}
     */
    private function matricesOf(Mat4 $modelMatrix): array
    {
        $memo = $this->drawMatrixMemo ??= new \WeakMap();
        $matrices = $memo[$modelMatrix] ?? null;
        if ($matrices === null) {
            if ($this->stepsOn) {
                $this->drawCounts['matrix_miss']++;
            }
            $m = $modelMatrix->toArray();
            $matrices = [$m, $this->perfNormalMatrix ? NormalMatrix::fromFloats($m) : $this->computeNormalMatrix($modelMatrix)];
            $memo[$modelMatrix] = $matrices;
        } elseif ($this->stepsOn) {
            $this->drawCounts['matrix_hit']++;
        }

        return $matrices;
    }

    /**
     * Whether a single mesh that continues the run whose first draw just went through
     * {@see drawMeshCommand()} may take {@see drawMeshLean()}: the sticky state that draw left
     * (material and its textures resident, instancing off, previous-matrix flag, cloth / foliage
     * AABB, shading rate) must still be there. A pipeline bind or any reset nulls it, so a run
     * can never outlive the state it relied on; with anything else the full path runs as before.
     */
    private function singleRunHolds(DrawMesh $cmd, Material $material, string $materialId): bool
    {
        return $this->lastMaterialId === $materialId
            && $this->boundTexturesFor === $material
            && $this->lastUseInstancing === 0
            && !$this->tessMode
            && ($this->settings->shadingRate === $this->armedShadingRate || !$this->shadingRateAvailable())
            && (!$this->motionThisFrame || ($cmd->prevModelMatrix === null && $this->lastHasPrev === 0))
            && (!($material->cloth || $material->foliageWind) || $this->lastMeshId === $cmd->meshId);
    }

    /**
     * What {@see drawMeshCommand()} does for a draw of a run after the first, once the checks of
     * {@see singleRunHolds()} passed: the matrices, the G-buffer flag and the draw. Same uniforms in
     * the same order; the material, textures and mesh were settled by the run's first draw.
     */
    private function drawMeshLean(VioMesh $mesh, DrawMesh $cmd): void
    {
        $t = $this->stepsOn ? (int) hrtime(true) : 0;
        $matrices = $this->matricesOf($cmd->modelMatrix);
        if ($this->stepsOn) {
            $now = (int) hrtime(true);
            $this->stepNs[self::STEP_MATRIX] += $now - $t;
            $t = $now;
        }
        if ($this->perfLeanDraw) {
            $this->leanPerDraw['u_model'] = $matrices[0];
            $this->leanPerDraw['u_normal_matrix'] = $matrices[1];
            $this->setUniforms($this->leanPerDraw);
        } else {
            $this->setUniforms(['u_model' => $matrices[0], 'u_normal_matrix' => $matrices[1]]);
        }
        $this->applyGbufferWrite($cmd->excludeFromGbuffer ? 0 : 1);
        if ($this->stepsOn) {
            $this->stepNs[self::STEP_PERDRAW] += (int) hrtime(true) - $t;
            $this->drawCounts['mesh_lean']++;
        }
        $this->profiling ? $this->drawTimed($mesh) : vio_draw($this->ctx, $mesh);
    }

    /** {@see singleRunHolds()} for an instanced batch that continues a run of batches. */
    private function instancedRunHolds(DrawMeshInstanced $cmd, Material $material, string $materialId): bool
    {
        return $cmd->storageBuffer === null
            && $cmd->albedoTextures === []
            && $this->lastMaterialId === $materialId
            && $this->boundTexturesFor === $material
            && $this->lastUseInstancing === 1
            && !$this->tessMode
            && ($this->settings->shadingRate === $this->armedShadingRate || !$this->shadingRateAvailable())
            && (!($material->cloth || $material->foliageWind) || $this->lastMeshId === $cmd->meshId);
    }

    /**
     * What {@see drawMeshInstancedCommand()} does for a batch of a run after the first once
     * {@see instancedRunHolds()} passed: the G-buffer flag, the instance data and the draw.
     */
    private function drawInstancedLean(VioMesh $mesh, DrawMeshInstanced $cmd, Material $material): void
    {
        if (($cmd->instanceCount >= 0 ? $cmd->instanceCount : count($cmd->matrices)) <= 0) {
            return;
        }
        if ($this->stepsOn) {
            $this->drawCounts['instanced_lean']++;
        }
        $this->applyGbufferWrite(1);
        [$packed, $count, $first] = $this->resolveInstanceData($cmd->meshId, $material, $cmd);
        $this->drawInstanced($mesh, $packed, $count, $first);
    }

    private function drawTimed(VioMesh $mesh): void
    {
        $t = hrtime(true);
        vio_draw($this->ctx, $mesh);
        $this->nativeNs += hrtime(true) - $t;
    }

    /**
     * Fur shells (shader plan 10.2, Material::$furLength): the draw again once per
     * shell, pushed out along the normals and cut to strand dots, in the opaque pass.
     */
    private function drawFurShells(Material $material, callable $draw): void
    {
        if ($this->currentScenePass !== 'opaque') {
            return;
        }
        $shells = max(1, min(64, $material->furShells));
        for ($i = 1; $i <= $shells; $i++) {
            $t = $i / $shells;
            $this->setUniforms([
                'u_fur' => [$t, $material->furLength, 0.0, 1.0],
                'u_fur_shell' => [$t, $material->furDensity, 0.35, 1.0],
            ]);
            $draw();
        }
        $this->setUniforms([
            'u_fur' => [0.0, $material->furLength, 0.0, 0.0],
            'u_fur_shell' => [0.0, $material->furDensity, 0.35, 1.0],
        ]);
    }

    /**
     * MRT path: u_gbuffer_write tells mesh3d.frag whether this draw writes the
     * G-buffer attachment (0 = excludeFromGbuffer, the dynamic-object opt-out the
     * forward G-buffer pass honoured by skipping the draw). Sticky: uploaded only
     * when it changes; reset at pipeline binds.
     */
    private function applyGbufferWrite(int $write): void
    {
        if (!$this->mrtThisFrame || $write === $this->lastGbufferWrite) {
            return;
        }
        vio_set_uniform($this->ctx, 'u_gbuffer_write', $write);
        $this->lastGbufferWrite = $write;
    }

    /**
     * vio_draw_indirect() usable on this context (php-vio >= 2.17 with
     * VIO_FEATURE_INDIRECT_DRAW); probed once. False makes indirect commands
     * fall back to the plain storage-buffer draw with their instance count.
     */
    public function indirectDrawAvailable(): bool
    {
        return $this->indirectDrawAvailable ??= function_exists('vio_draw_indirect')
            && defined('VIO_FEATURE_INDIRECT_DRAW')
            && vio_supports_feature($this->ctx, VIO_FEATURE_INDIRECT_DRAW);
    }

    private ?bool $indirectDrawAvailable = null;

    private ?VioRenderTarget $sceneDepthCopy = null;

    private string $sceneDepthCopyKey = '';

    /** ProcModeShaderRegistry::enableInstanceParams(), read once per frame. */
    private bool $instanceParamsThisFrame = false;

    /** @var list<float>|null u_draw_params resident in the bound program */
    private ?array $lastDrawParams = null;

    /** Whether this frame's opaque depth is in $sceneDepthCopy yet. */
    private bool $sceneDepthCopied = false;

    /** Copy of the opaque scene colour for refracting glass (Material::$refraction). */
    private ?VioRenderTarget $sceneColorCopy = null;
    private string $sceneColorCopyKey = '';
    private bool $sceneColorCopied = false;
    /** Depth prepass this frame (GraphicsSettings::$depthPrepass, shader plan 9.1). */
    private bool $prepassThisFrame = false;

    /** The Final stage's input while the present draws into it instead of the swapchain. */
    private ?VioRenderTarget $presentRedirect = null;

    /** @var array<string, bool> fullscreen pass name → runs on this context */
    private array $fullscreenPassState = [];

    /** @var array<string, array{0: VioRenderTarget, 1: VioRenderTarget, 2: VioRenderTarget}> */
    private array $fullscreenPassTargets = [];

    private ?VioRenderTarget $sceneDepthOf = null;

    private ?VioTexture $sceneDepthView = null;

    /**
     * SetShaderParameter values, sticky. Seeded with the neutral values of the
     * engine uniforms only an optional system sets (fog, halos, decals, heat,
     * shafts): without a writer they would keep whatever the constant buffer held.
     *
     * @var array<string, int|float|array<float>>
     */
    private array $snippetParameters = [
        'u_light_halo' => 0.0,
        'u_height_fog' => [0.0, 0.1, 0.0, 0.0],
        'u_height_fog_color' => [0.0, 0.0, 0.0, 0.0],
        'u_fog_volume_count' => 0,
        'u_decal_count' => 0,
        'u_heat_count' => 0,
        'u_sun_shafts' => [0.0, 0.0, 0.0, 0.0],
        'u_age_zone_count' => 0,
        'u_age_params' => [0.0, -1.0, -1.0e6, 0.15],
    ];

    private ?VioRenderTarget $planarTarget = null;
    private int $planarWidth = 0;
    private int $planarHeight = 0;
    private bool $planarHdr = false;
    /** Whether this frame's planar reflection was drawn (else the sampler holds white, info.y = 0). */
    private bool $planarDrawn = false;

    /**
     * The opaque scene mirrored at {@see PlanarReflection::plane()} into the planar
     * target: mirrored view, oblique near plane on the mirror, forward shading
     * (no G-buffer, no AO, no motion), cleared to alpha 0 so the snippet falls back
     * to its own sky where nothing was drawn.
     *
     * @param list<object> $commands
     * @param array{ambientColor: Color, ambientIntensity: float, dirLights: list<SetDirectionalLight>, pointLights: list<AddPointLight>, spotLights: list<AddSpotLight>, rectLights: list<AddRectLight>, fogColor: Color, fogNear: float, fogFar: float, waveEnabled: bool, waveAmplitude: float, waveFrequency: float, wavePhase: float, ftMode: \PHPolygon\Rendering\Quality\FieldtracingMode, ftIntensity: float, ftAoRadius: float} $frameState
     * @param list<SetDirectionalLight> $dirLights
     */
    private function renderPlanarReflectionPass(array $commands, array $frameState, bool $hasShadowMap, array $dirLights): void
    {
        $this->planarDrawn = false;
        $plane = PlanarReflection::plane();
        $view = $this->currentViewMatrix;
        $projection = $this->currentProjectionMatrix;
        if (!PlanarReflection::active() || $plane === null || $view === null || $projection === null
            || $this->activeShaderId() !== 'default') {
            return;
        }
        $eye = $this->cameraPosition ?? $this->extractCameraPosition($view);
        if ($eye->y <= $plane) {
            return; // below the mirror: nothing to reflect from above
        }
        $hdr = $this->sceneTargetIsHdr();
        $w = max(1, (int) round($this->width * PlanarReflection::scale()));
        $h = max(1, (int) round($this->height * PlanarReflection::scale()));
        if ($this->planarTarget === null || $this->planarWidth !== $w || $this->planarHeight !== $h || $this->planarHdr !== $hdr) {
            $this->planarTarget = vio_render_target($this->ctx, ['width' => $w, 'height' => $h, 'hdr' => $hdr]) ?: null;
            $this->planarWidth = $w;
            $this->planarHeight = $h;
            $this->planarHdr = $hdr;
        }
        if ($this->planarTarget === null) {
            return;
        }

        $saved = [$this->mrtThisFrame, $this->motionThisFrame, $this->ssaoActiveThisFrame, $this->sdfAoActiveThisFrame, $this->cameraPosition, $this->sceneVariant];
        $mirrored = PlanarReflection::mirroredView($view, $plane);
        $this->currentViewMatrix = $mirrored;
        $this->currentProjectionMatrix = PlanarReflection::obliqueProjection($projection, $mirrored, $plane);
        $this->cameraPosition = PlanarReflection::mirroredEye($eye, $plane);
        $this->mrtThisFrame = false;
        $this->motionThisFrame = false;
        $this->ssaoActiveThisFrame = false;
        $this->sdfAoActiveThisFrame = false;
        $this->sceneVariant = $this->frameBaseVariant;
        $this->uniformEpoch++;

        vio_bind_render_target($this->ctx, $this->planarTarget);
        vio_clear($this->ctx, 0.0, 0.0, 0.0, 0.0);
        vio_viewport($this->ctx, 0, 0, $w, $h);
        $this->bindPipeline('opaque');
        $this->uploadFrameUniforms($frameState);
        $this->uploadShadowUniforms($hasShadowMap, $dirLights);
        $this->uploadSsaoUniforms();
        $this->uploadSdfAoUniforms();
        $this->uploadSnippetInputs();
        $this->lastMaterialId = null;
        $reactive = false; // by reference: the mirrored pass writes no reactive mask
        foreach (OpaqueDrawOrder::sort($commands, false, $reactive) as [$materialId, , $cmd, $material]) {
            // The water is the mirror itself: a wave crest above the plane would show up in its own reflection, and
            // its shader would sample the target being drawn.
            if (ProcModeRegistry::isReflectiveWater($materialId)) {
                continue;
            }
            if ($this->wantsVariantSwitch($material)) {
                $this->selectVariant($material, $materialId);
            }
            if ($cmd instanceof DrawMesh) {
                $this->drawMeshCommand($cmd->meshId, $material, $cmd->modelMatrix, $cmd->materialId, true, null, $cmd->params);
            } else {
                $this->drawMeshInstancedCommand($cmd, $material);
            }
        }
        vio_unbind_render_target($this->ctx);
        $this->gpuMark('planar');

        [$this->mrtThisFrame, $this->motionThisFrame, $this->ssaoActiveThisFrame, $this->sdfAoActiveThisFrame, $this->cameraPosition, $this->sceneVariant] = $saved;
        $this->currentViewMatrix = $view;
        $this->currentProjectionMatrix = $projection;
        // The main pass binds its pipelines afresh; drop the sticky per-draw state
        // the mirrored draws left so the first main draw uploads its own.
        $this->lastMaterialId = null;
        $this->variantUniformsUploaded = $this->frameBaseVariant !== ProcModeShaderRegistry::BASE_VARIANT
            ? [$this->frameBaseVariant => true] : [];
        $this->planarDrawn = true;
        // The programs hold the mirrored view now.
        $this->uniformEpoch++;
    }

    /** The mirror command of this frame (null = none), set by the command scan of render(). */
    /** True while the mirror image is drawn: its target is FP16 and linear whatever the scene target is. */
    private bool $forceLinearTarget = false;
    private ?Command\SetPlanarMirror $pendingMirror = null;
    private ?VioRenderTarget $mirrorTarget = null;
    private int $mirrorWidth = 0;
    private int $mirrorHeight = 0;
    private bool $mirrorHdr = false;
    /** Whether an image is bound for this frame's mirror lookups (drawn now, or kept from an earlier frame). */
    private bool $mirrorBound = false;
    private ?Mat4 $mirrorViewProjection = null;
    private string $mirrorDrawnId = '';
    private int $mirrorFrame = 0;
    private int $mirrorLastDrawFrame = -1;
    /** Mirror images drawn so far (tests, profiles). */
    private int $mirrorDraws = 0;
    /** Draw commands of the last mirror image. */
    private int $mirrorLastDrawCount = 0;

    /** Mirror images drawn by this renderer so far; a kept image (updateEvery) does not count. */
    public function planarMirrorDraws(): int
    {
        return $this->mirrorDraws;
    }

    /** Draw commands the last mirror image held. */
    public function planarMirrorLastDrawCount(): int
    {
        return $this->mirrorLastDrawCount;
    }

    /** Whether the frame just rendered bound a mirror image. */
    public function planarMirrorBound(): bool
    {
        return $this->mirrorBound;
    }

    /**
     * The scene mirrored at the rectangle of {@see Command\SetPlanarMirror}, into the
     * mirror target: general plane, oblique near plane on it, only the draws of the
     * command's layers that touch the mirrored frustum. Opaque forward shading like the
     * water pass, cleared to alpha 0. Skipped without registered mirrors, without a
     * command, from behind the mirror, beyond its distance, with a shader override;
     * a kept image (updateEvery) is rebound with its own view-projection.
     *
     * @param list<object> $commands
     * @param array{ambientColor: Color, ambientIntensity: float, dirLights: list<SetDirectionalLight>, pointLights: list<AddPointLight>, spotLights: list<AddSpotLight>, rectLights: list<AddRectLight>, fogColor: Color, fogNear: float, fogFar: float, waveEnabled: bool, waveAmplitude: float, waveFrequency: float, wavePhase: float, ftMode: \PHPolygon\Rendering\Quality\FieldtracingMode, ftIntensity: float, ftAoRadius: float} $frameState
     * @param list<SetDirectionalLight> $dirLights
     */
    private function renderPlanarMirrorPass(array $commands, array $frameState, bool $hasShadowMap, array $dirLights): void
    {
        $this->mirrorBound = false;
        $mirror = $this->pendingMirror;
        $view = $this->currentViewMatrix;
        $projection = $this->currentProjectionMatrix;
        if ($mirror === null || !Reflection\PlanarMirrors::registered() || $view === null || $projection === null
            || $this->activeShaderId() !== 'default') {
            return;
        }
        $eye = $this->cameraPosition ?? $this->extractCameraPosition($view);
        $offset = $eye->sub($mirror->center);
        if ($offset->dot($mirror->normal) <= 1e-4
            || ($mirror->maxDistance > 0.0 && $offset->length() - $mirror->boundingRadius() > $mirror->maxDistance)) {
            return;
        }
        // Always an FP16 linear image: the mirror panel passes it through outputColor(),
        // which tonemaps on a display-referred target and does not on a linear one.
        $hdr = true;
        $scale = max(0.1, min(1.0, $mirror->resolutionScale));
        $w = max(1, (int) round($this->width * $scale));
        $h = max(1, (int) round($this->height * $scale));
        $this->mirrorFrame++;
        $reuse = $this->mirrorTarget !== null && $this->mirrorViewProjection !== null
            && $this->mirrorDrawnId === $mirror->id
            && $this->mirrorWidth === $w && $this->mirrorHeight === $h && $this->mirrorHdr === $hdr
            && $this->mirrorFrame - $this->mirrorLastDrawFrame < max(1, $mirror->updateEvery);
        if ($reuse) {
            $this->mirrorBound = true;
            return;
        }
        if ($this->mirrorTarget === null || $this->mirrorWidth !== $w || $this->mirrorHeight !== $h || $this->mirrorHdr !== $hdr) {
            $this->mirrorTarget = vio_render_target($this->ctx, ['width' => $w, 'height' => $h, 'hdr' => $hdr]) ?: null;
            $this->mirrorWidth = $w;
            $this->mirrorHeight = $h;
            $this->mirrorHdr = $hdr;
        }
        if ($this->mirrorTarget === null) {
            return;
        }

        $mirroredView = Reflection\MirrorPlane::mirroredView($view, $mirror->center, $mirror->normal);
        $mirroredProjection = Reflection\MirrorPlane::obliqueProjection($projection, $mirroredView, $mirror->center, $mirror->normal, $mirror->clipBias);
        $planes = Frustum::planes($mirroredProjection, $mirroredView);
        $draws = [];
        foreach ($commands as $cmd) {
            if ($cmd instanceof DrawMesh) {
                if (($cmd->layers & $mirror->layerMask) === 0) {
                    continue;
                }
                $sphere = MeshBounds::worldSphere($cmd->meshId, $cmd->modelMatrix);
                if ($sphere !== null && Frustum::sphereOutside($planes, $sphere['cx'], $sphere['cy'], $sphere['cz'], $sphere['radius'])) {
                    continue;
                }
            } elseif ($cmd instanceof DrawMeshInstanced) {
                if (!$this->batchCuller->reachesPlanes($cmd, $planes)) {
                    continue;
                }
            } else {
                continue;
            }
            $draws[] = $cmd;
        }

        $saved = [$this->mrtThisFrame, $this->motionThisFrame, $this->ssaoActiveThisFrame, $this->sdfAoActiveThisFrame, $this->cameraPosition, $this->sceneVariant];
        $this->currentViewMatrix = $mirroredView;
        $this->currentProjectionMatrix = $mirroredProjection;
        $this->cameraPosition = Reflection\MirrorPlane::mirroredEye($eye, $mirror->center, $mirror->normal);
        $this->mrtThisFrame = false;
        $this->motionThisFrame = false;
        $this->ssaoActiveThisFrame = false;
        $this->sdfAoActiveThisFrame = false;
        $this->sceneVariant = $this->frameBaseVariant;
        $this->forceLinearTarget = true;
        $this->uniformEpoch++;

        vio_bind_render_target($this->ctx, $this->mirrorTarget);
        vio_clear($this->ctx, 0.0, 0.0, 0.0, 0.0);
        vio_viewport($this->ctx, 0, 0, $w, $h);
        $this->bindPipeline('opaque');
        $this->uploadFrameUniforms($frameState);
        $this->uploadShadowUniforms($hasShadowMap, $dirLights);
        $this->uploadSsaoUniforms();
        $this->uploadSdfAoUniforms();
        $this->uploadSnippetInputs();
        $this->lastMaterialId = null;
        $reactive = false;
        $count = 0;
        foreach (OpaqueDrawOrder::sort($draws, false, $reactive) as [$materialId, , $cmd, $material]) {
            if ($this->wantsVariantSwitch($material)) {
                $this->selectVariant($material, $materialId);
            }
            if ($cmd instanceof DrawMesh) {
                $this->drawMeshCommand($cmd->meshId, $material, $cmd->modelMatrix, $cmd->materialId, true, null, $cmd->params);
            } else {
                $this->drawMeshInstancedCommand($cmd, $material);
            }
            $count++;
        }
        $this->drawSkinnedInMirror($planes, $mirror->layerMask, [$frameState, $hasShadowMap, $dirLights]);
        vio_unbind_render_target($this->ctx);
        $this->forceLinearTarget = false;
        $this->gpuMark('mirror');

        [$this->mrtThisFrame, $this->motionThisFrame, $this->ssaoActiveThisFrame, $this->sdfAoActiveThisFrame, $this->cameraPosition, $this->sceneVariant] = $saved;
        $this->currentViewMatrix = $view;
        $this->currentProjectionMatrix = $projection;
        $this->lastMaterialId = null;
        $this->variantUniformsUploaded = $this->frameBaseVariant !== ProcModeShaderRegistry::BASE_VARIANT
            ? [$this->frameBaseVariant => true] : [];
        $this->mirrorViewProjection = $mirroredProjection->multiply($mirroredView);
        $this->mirrorDrawnId = $mirror->id;
        $this->mirrorLastDrawFrame = $this->mirrorFrame;
        $this->mirrorDraws++;
        $this->mirrorLastDrawCount = $count;
        $this->mirrorBound = true;
        // The programs hold the mirrored view now.
        $this->uniformEpoch++;
    }

    /** The mirror sampler: this frame's image, or white with info.x = 0. */
    private function bindPlanarMirror(int $slot, bool $uniforms = true): void
    {
        $texture = $this->mirrorBound && $this->mirrorTarget !== null ? vio_render_target_texture($this->mirrorTarget) : null;
        if ($texture === null) {
            $this->ensureWhiteTexture();
            $texture = $this->whiteTexture;
        }
        if ($texture !== null) {
            if ($uniforms) {
                vio_set_uniform($this->ctx, Reflection\PlanarMirrors::SAMPLER, $slot);
            }
            vio_bind_texture($this->ctx, $texture, $slot);
        }
        if (!$uniforms) {
            return;
        }
        $ready = $texture !== null && $this->mirrorBound && $this->mirrorViewProjection !== null && $this->pendingMirror !== null;
        $pending = $this->pendingMirror;
        $blur = $pending === null ? 0.0 : $pending->blur;
        vio_set_uniform($this->ctx, Reflection\PlanarMirrors::VIEWPROJ, ($this->mirrorViewProjection ?? Mat4::identity())->toArray());
        vio_set_uniform($this->ctx, Reflection\PlanarMirrors::INFO, [
            $ready ? 1.0 : 0.0,
            $this->conventions()->flipRenderTargetClipY() ? 1.0 : 0.0,
            $this->mirrorWidth > 0 ? $blur / $this->mirrorWidth : 0.0,
            $this->mirrorHeight > 0 ? $blur / $this->mirrorHeight : 0.0,
        ]);
    }

    /** The planar sampler: this frame's reflection, or white with info.y = 0. */
    private function bindPlanarReflection(int $slot, bool $uniforms = true): void
    {
        $texture = $this->planarDrawn && $this->planarTarget !== null ? vio_render_target_texture($this->planarTarget) : null;
        if ($texture === null) {
            $this->ensureWhiteTexture();
            $texture = $this->whiteTexture;
        }
        if ($texture !== null) {
            if ($uniforms) {
                vio_set_uniform($this->ctx, PlanarReflection::SAMPLER, $slot);
            }
            vio_bind_texture($this->ctx, $texture, $slot);
        }
        if ($uniforms) {
            vio_set_uniform($this->ctx, PlanarReflection::INFO, [PlanarReflection::plane() ?? 0.0, $texture !== null && $this->planarDrawn ? 1.0 : 0.0, 0.0, 0.0]);
        }
    }

    private const int CLOUD_MAP_SIZE = 256;
    private const int CLOUD_MAP_UNIT = 7;
    /** Half the side of the square the cloud map covers, metres. */
    private const float CLOUD_MAP_HALF = 384.0;
    private ?VioRenderTarget $cloudMapTarget = null;
    /** @var array{0: float, 1: float}|null centre of this frame's map, null = not baked */
    private ?array $cloudMapCentre = null;

    /**
     * Bake the cloud shadow map for this frame: 256 x 256 texels over 768 m around
     * the camera, centre snapped to the texel grid so the patches do not swim.
     *
     * @param list<SetDirectionalLight> $dirLights
     */
    private function renderCloudShadowMap(array $dirLights): void
    {
        $this->cloudMapCentre = null;
        $sky = $this->pendingSky;
        $quad = $this->screenQuad;
        if (!ProcModeShaderRegistry::cloudShadowMapAvailable() || $sky === null || $quad === null
            || !$this->settings->cloudShadows || $sky->cloudCover <= 0.0 || $dirLights === []
            || !isset($this->shaderCache['cloud_shadow_map']) || $this->currentViewMatrix === null) {
            return;
        }
        $d = $dirLights[0]->direction;
        $len = sqrt($d->x * $d->x + $d->y * $d->y + $d->z * $d->z);
        if ($len < 1e-6 || -$d->y / $len <= 0.05) {
            return;
        }
        $this->cloudMapTarget ??= vio_render_target($this->ctx, ['width' => self::CLOUD_MAP_SIZE, 'height' => self::CLOUD_MAP_SIZE]) ?: null;
        if ($this->cloudMapTarget === null) {
            return;
        }
        $eye = $this->cameraPosition ?? $this->extractCameraPosition($this->currentViewMatrix);
        $texel = 2.0 * self::CLOUD_MAP_HALF / self::CLOUD_MAP_SIZE;
        $cx = round($eye->x / $texel) * $texel;
        $cz = round($eye->z / $texel) * $texel;
        $wd = $sky->cloudWindDirection;
        $wl = sqrt($wd->x * $wd->x + $wd->z * $wd->z);

        vio_bind_render_target($this->ctx, $this->cloudMapTarget);
        vio_viewport($this->ctx, 0, 0, self::CLOUD_MAP_SIZE, self::CLOUD_MAP_SIZE);
        $this->bindPostProcessPipeline('cloud_shadow_map');
        vio_set_uniform($this->ctx, 'u_cloud_cover', $sky->cloudCover);
        vio_set_uniform($this->ctx, 'u_cloud_altitude', $sky->cloudAltitude);
        vio_set_uniform($this->ctx, 'u_cloud_density', $sky->cloudDensity);
        vio_set_uniform($this->ctx, 'u_cloud_wind_dir', [$wl > 1e-6 ? $wd->x / $wl : 1.0, $wl > 1e-6 ? $wd->z / $wl : 0.0]);
        vio_set_uniform($this->ctx, 'u_cloud_offset', $sky->cloudDrift());
        vio_set_uniform($this->ctx, 'u_sun_to', [-$d->x / $len, -$d->y / $len, -$d->z / $len]);
        vio_set_uniform($this->ctx, 'u_cloud_map', [$cx, $cz, self::CLOUD_MAP_HALF, 0.0]);
        vio_draw($this->ctx, $quad);
        vio_unbind_render_target($this->ctx);
        $this->gpuMark('cloudmap');
        $this->cloudMapCentre = [$cx, $cz];
    }

    /** The cloud map on the mesh program: this frame's, or white with info.w = 0. */
    private function bindCloudShadowMap(bool $uniforms = true): void
    {
        if (!ProcModeShaderRegistry::cloudShadowMapAvailable()) {
            return;
        }
        $centre = $this->cloudMapCentre;
        $texture = $centre !== null && $this->cloudMapTarget !== null ? vio_render_target_texture($this->cloudMapTarget) : null;
        if ($texture === null) {
            $this->ensureWhiteTexture();
            $texture = $this->whiteTexture;
        }
        if ($texture !== null) {
            if ($uniforms) {
                vio_set_uniform($this->ctx, 'u_cloud_shadow_map', self::CLOUD_MAP_UNIT);
            }
            vio_bind_texture($this->ctx, $texture, self::CLOUD_MAP_UNIT);
        }
        if ($uniforms) {
            vio_set_uniform($this->ctx, 'u_cloud_shadow_info', $centre !== null
                ? [$centre[0], $centre[1], self::CLOUD_MAP_HALF, 1.0] : [0.0, 0.0, 1.0, 0.0]);
        }
    }

    private ?bool $lightGridSupported = null;
    private ?string $lightGridKey = null;
    private ?Lighting\LightGrid $lightGrid = null;
    /** @var array{0: \VioBuffer|false, 1: \VioBuffer|false, 2: \VioBuffer|false}|null lights, cells, indices */
    private ?array $lightGridBuffers = null;
    /** @var array{0: \VioBuffer|false, 1: \VioBuffer|false, 2: \VioBuffer|false}|null placeholders while the grid is off */
    private ?array $lightGridEmpty = null;
    /** @var list<array{0: \VioBuffer|false, 1: \VioBuffer|false, 2: \VioBuffer|false}> superseded grid buffers, kept for frames in flight */
    private array $lightGridRetired = [];

    /**
     * The world light grid (Lighting\LightGrid) runs where the fragment stage can
     * read storage buffers; PHPOLYGON_LIGHT_GRID=0 turns it off. Without it the
     * eight point lights nearest to the camera light the scene, as before.
     */
    /** Point lights this renderer reads per frame: all of them up to 512 with the light grid, else 8. */
    public function maxPointLights(): int
    {
        return $this->lightGridSupported() ? self::LIGHT_GRID_MAX_LIGHTS : 8;
    }

    /** Point lights the light grid takes per frame (the rest are the farthest). */
    public const int LIGHT_GRID_MAX_LIGHTS = 512;

    private function lightGridSupported(): bool
    {
        return $this->lightGridSupported ??= getenv('PHPOLYGON_LIGHT_GRID') !== '0'
            && defined('VIO_FEATURE_FRAGMENT_STORAGE')
            && function_exists('vio_bind_fragment_storage_buffer')
            && vio_supports_feature($this->ctx, VIO_FEATURE_FRAGMENT_STORAGE);
    }

    /**
     * More than eight point lights: every one goes into the grid the shader reads
     * per cell, rebuilt only when a light changes. Eight or fewer keep the uniform
     * path (u_light_grid.w = 0), so small scenes render exactly as before.
     *
     * @param list<AddPointLight> $pointLights
     */
    private function uploadLightGrid(array $pointLights, float $piScale): void
    {
        // Where fragment UAVs share the output-merger slots with the render targets
        // (D3D11: u4..u7 behind the targets), a bound grid buffer takes the slot of
        // the motion (4) and reactive (5) attachment and the vectors are never
        // written. The motion programs leave the grid out anyway, so a temporal
        // frame unbinds it for every pass (the planar mirror included) and lights
        // with the eight nearest point lights.
        // Unbinding touches the same slots, so it happens only while buffers are bound.
        if ($this->temporalFrame !== null && $this->fragmentStorageSharesTargets()) {
            if ($this->lightGridBound) {
                for ($binding = 1; $binding <= 3; $binding++) {
                    vio_bind_fragment_storage_buffer($this->ctx, null, $binding);
                }
                $this->lightGridBound = false;
            }
            vio_set_uniform($this->ctx, 'u_light_grid', [0.0, 0.0, 1.0, 0.0]);
            vio_set_uniform($this->ctx, 'u_light_grid_dims', [1.0, 1.0, 0.0, 0.0]);
            return;
        }
        if (count($pointLights) <= 8) {
            $this->lightGridEmpty ??= [
                vio_storage_buffer($this->ctx, ['data' => pack('g*', 0, 0, 0, 0, 0, 0, 0, 0)]),
                vio_storage_buffer($this->ctx, ['data' => Lighting\LightGrid::emptyCellBytes()]),
                vio_storage_buffer($this->ctx, ['data' => pack('V*', 0)]),
            ];
            $this->bindLightGridBuffers($this->lightGridEmpty);
            vio_set_uniform($this->ctx, 'u_light_grid', [0.0, 0.0, 1.0, 0.0]);
            vio_set_uniform($this->ctx, 'u_light_grid_dims', [1.0, 1.0, 0.0, 0.0]);
            return;
        }
        // The light list and its key once per view: another program of the same view
        // binds the grid that is already there.
        if (!$this->perfUniformCache || $this->lightGridEpoch !== $this->uniformEpoch || $this->lightGridBuffers === null) {
            $lights = [];
            foreach ($pointLights as $pl) {
                $k = $pl->intensity * $piScale;
                $lights[] = [$pl->position->x, $pl->position->y, $pl->position->z, max($pl->radius, 0.001),
                    $pl->color->r * $k, $pl->color->g * $k, $pl->color->b * $k];
            }
            $key = md5(serialize($lights));
            if ($key !== $this->lightGridKey || $this->lightGridBuffers === null) {
                $grid = new Lighting\LightGrid($lights);
                $this->lightGrid = $grid;
                $this->lightGridKey = $key;
                // The GPU may still read the previous buffers for frames in flight: keep the
                // last sets alive instead of letting PHP free them now (device hung otherwise).
                if ($this->lightGridBuffers !== null) {
                    $this->lightGridRetired[] = $this->lightGridBuffers;
                    if (count($this->lightGridRetired) > 3) {
                        array_shift($this->lightGridRetired);
                    }
                }
                $this->lightGridBuffers = [
                    vio_storage_buffer($this->ctx, ['data' => $grid->lightBytes()]),
                    vio_storage_buffer($this->ctx, ['data' => $grid->cellBytes()]),
                    vio_storage_buffer($this->ctx, ['data' => $grid->indexBytes()]),
                ];
            }
            $this->lightGridEpoch = $this->uniformEpoch;
        }
        $this->bindLightGridBuffers($this->lightGridBuffers);
        vio_set_uniform($this->ctx, 'u_light_grid', $this->lightGrid?->gridUniform() ?? [0.0, 0.0, 1.0, 0.0]);
        vio_set_uniform($this->ctx, 'u_light_grid_dims', $this->lightGrid?->dimsUniform() ?? [1.0, 1.0, 0.0, 0.0]);
    }

    /** The binds {@see uploadLightGrid()} made for this view, without its uniforms. */
    private function rebindLightGrid(int $lightCount): void
    {
        if ($this->temporalFrame !== null && $this->fragmentStorageSharesTargets()) {
            if ($this->lightGridBound) {
                for ($binding = 1; $binding <= 3; $binding++) {
                    vio_bind_fragment_storage_buffer($this->ctx, null, $binding);
                }
                $this->lightGridBound = false;
            }
            return;
        }
        $buffers = $lightCount <= 8 ? $this->lightGridEmpty : $this->lightGridBuffers;
        if ($buffers !== null) {
            $this->bindLightGridBuffers($buffers);
        }
    }

    /** Fragment storage buffers sit in the output-merger slots behind the render targets (D3D11). */
    private function fragmentStorageSharesTargets(): bool
    {
        return $this->conventions()->name() === 'd3d11';
    }

    /** @param array<int, \VioBuffer|false|null> $buffers */
    private function bindLightGridBuffers(array $buffers): void
    {
        foreach ($buffers as $i => $buffer) {
            if ($buffer !== false && $buffer !== null) {
                vio_bind_fragment_storage_buffer($this->ctx, $buffer, $i + 1);
                $this->lightGridBound = true;
            }
        }
    }

    /**
     * Light grid buffers may be bound to the fragment stage (see uploadLightGrid). The
     * binding belongs to the context, not to this renderer: another renderer on the same
     * context may have left its grid bound (D3D11: a forward renderer before a temporal
     * one, whose reactive attachment then stayed empty). So a new renderer starts as if
     * bound, and its first temporal frame clears the slots.
     */
    private bool $lightGridBound = true;

    /** 1x1 white cube for a snippet samplerCube with nothing to show (never an empty SRV). */
    private ?VioCubemap $whiteCubemap = null;

    /**
     * A snippet samplerCube: the CubemapRegistry entry its SetShaderTexture names, else
     * the sky environment (baked reflection_probe or the GPU sky cube), else white.
     */
    private function bindSnippetCubemap(string $name, int $slot, ?string $cubemapId, bool $uniforms = true): void
    {
        $cube = $cubemapId !== null ? $this->loadCubemap($cubemapId) : null;
        $cube ??= $this->loadCubemap(self::ENV_CUBEMAP_ID) ?? $this->envCubemap?->cubemap();
        if ($cube === null) {
            $this->whiteCubemap ??= vio_cubemap($this->ctx, [
                'pixels' => array_fill(0, 6, [255, 255, 255, 255]),
                'width' => 1,
                'height' => 1,
            ]) ?: null;
            $cube = $this->whiteCubemap;
        }
        if ($cube !== null) {
            if ($uniforms) {
                vio_set_uniform($this->ctx, $name, $slot);
            }
            vio_bind_cubemap($this->ctx, $cube, $slot);
        }
    }

    /** @var array<string, string|null> SetShaderTexture ids, sticky */
    private array $snippetTextures = [];

    /** Program the scene pass draws with right now (ProcModeShaderRegistry::defineVariant). */
    private string $sceneVariant = ProcModeShaderRegistry::BASE_VARIANT;

    /** The opaque base program of this frame: base, or surface_cut while a cut runs. */
    private string $frameBaseVariant = ProcModeShaderRegistry::BASE_VARIANT;

    private bool $variantsThisFrame = false;

    /** @var array<string, true> variants whose program holds this frame's uniforms */
    private array $variantUniformsUploaded = [];

    /** @var array<string, true> */
    private array $failedVariants = [];

    /**
     * u_model / u_normal_matrix per model matrix object. Mat4 is immutable and a
     * static entity hands the renderer the same world matrix object every frame,
     * so its 4x4 inverse is computed once instead of once per draw per frame.
     * Weak: entries vanish with their matrix.
     *
     * @var \WeakMap<Mat4, array{0: float[], 1: float[]}>|null
     */
    private ?\WeakMap $drawMatrixMemo = null;

    /** @var array<int, list<Mat4>> individual shadow casters of the last frame, in draw order (0 sun, 1 local lights, 2 the sun's static casters of the shadow cache) */
    private array $shadowCasterMatrices = [[], [], []];

    /** @var array<int, list<string>> */
    private array $shadowCasterMeshIds = [[], [], []];

    /** @var array<int, array<string, array{0: string, 1: int, 2: string, 3: bool, 4: float}>> packed matrices per caster group (mesh, sway, dapple) */
    private array $shadowPackedCache = [[], [], []];

    /** A surface that glows is a light source itself: it casts no shadow for local lights. */
    private static function emitsLight(Material $mat): bool
    {
        return max($mat->emission->r, $mat->emission->g, $mat->emission->b) > 0.05;
    }

    /**
     * vio_set_shading_rate() usable on this context (php-vio >= 2.19 with
     * VIO_FEATURE_SHADING_RATE, D3D12 VRS Tier 1+); probed once. False means
     * GraphicsSettings::$shadingRate is ignored - the setting is harmless there,
     * and AdaptiveTierStack is told to skip its shading-rate steps.
     */
    public function shadingRateAvailable(): bool
    {
        return $this->shadingRateAvailable ??= function_exists('vio_set_shading_rate')
            && defined('VIO_FEATURE_SHADING_RATE')
            && vio_supports_feature($this->ctx, VIO_FEATURE_SHADING_RATE);
    }

    private ?bool $shadingRateAvailable = null;

    /** Rate currently armed on the context, to skip redundant native calls. */
    private Quality\ShadingRate $armedShadingRate = Quality\ShadingRate::Full;

    /** The coarser of the frame's rate and the material's (shader plan 9.1). */
    private function applyMaterialShadingRate(Material $material): void
    {
        $frame = $this->settings->shadingRate;
        $own = $material->shadingRate;
        if ($own === null && $frame === $this->armedShadingRate) {
            return;
        }
        $this->applyShadingRate($own !== null && $own->pixelWorkFraction() < $frame->pixelWorkFraction() ? $own : $frame);
    }

    /** Rates of the foveated image armed now (cache key: tiles), null = none. */
    private ?string $foveatedKey = null;

    /**
     * Foveated shading (shader plan 9.1, VIO_FEATURE_SHADING_RATE_IMAGE): full
     * rate in the centre, 2x2 in a ring and 4x4 at the edges and corners of the
     * screen, where the eye rests least. Off clears the image.
     */
    private function applyFoveatedShading(bool $on): void
    {
        if (!function_exists('vio_set_shading_rate_image') || !defined('VIO_FEATURE_SHADING_RATE_IMAGE')
            || !vio_supports_feature($this->ctx, VIO_FEATURE_SHADING_RATE_IMAGE)) {
            return;
        }
        if (!$on) {
            if ($this->foveatedKey !== null) {
                vio_set_shading_rate_image($this->ctx, null);
                $this->foveatedKey = null;
            }
            return;
        }
        $tile = vio_shading_rate_tile_size($this->ctx);
        if ($tile <= 0) {
            return;
        }
        $tx = (int) ceil($this->width / $tile);
        $ty = (int) ceil($this->height / $tile);
        $key = "{$tx}x{$ty}";
        if ($this->foveatedKey === $key) {
            return;
        }
        $bytes = '';
        for ($y = 0; $y < $ty; $y++) {
            for ($x = 0; $x < $tx; $x++) {
                $dx = (($x + 0.5) / $tx - 0.5) * 2.0;
                $dy = (($y + 0.5) / $ty - 0.5) * 2.0;
                $r = sqrt($dx * $dx * 0.8 + $dy * $dy);
                $bytes .= chr($r < 0.6 ? 0 : ($r < 0.95 ? 3 : 4));
            }
        }
        if (vio_set_shading_rate_image($this->ctx, $bytes, $tx, $ty)) {
            $this->foveatedKey = $key;
        }
    }

    private function applyShadingRate(Quality\ShadingRate $rate): void
    {
        if ($rate === $this->armedShadingRate || !$this->shadingRateAvailable()) {
            return;
        }
        if (vio_set_shading_rate($this->ctx, $rate->vioConstant())) {
            $this->armedShadingRate = $rate;
        } elseif ($rate !== Quality\ShadingRate::Full && vio_set_shading_rate($this->ctx, Quality\ShadingRate::Half->vioConstant())) {
            // 4x4 needs the device's additional rates; 2x2 is the honest fallback.
            $this->armedShadingRate = Quality\ShadingRate::Half;
        }
    }

    private function drawMeshInstancedCommand(DrawMeshInstanced $cmd, Material $material): void
    {
        if ($material->tessellation > 0.0 && !$this->tessMode && $cmd->storageBuffer === null && $this->tessellationAvailable()) {
            $this->drawTessellated(fn () => $this->drawMeshInstancedCommand($cmd, $material));
            return;
        }
        $this->applyMaterialShadingRate($material);
        // Hot-path: read public properties directly instead of via the
        // accessors. The extra method-call dispatch broke the
        // boxes-1000-instanced perf budget on first CI run.
        $instanceCount = $cmd->instanceCount >= 0 ? $cmd->instanceCount : count($cmd->matrices);
        if ($instanceCount <= 0) {
            return;
        }

        $t = $this->stepsOn ? (int) hrtime(true) : 0;
        $mesh = $this->uploadMesh($cmd->meshId);
        if ($this->stepsOn) {
            $this->stepNs[self::STEP_MESH] += (int) hrtime(true) - $t;
        }
        if ($mesh === null) {
            return;
        }

        if ($cmd->storageBuffer !== null) {
            $this->drawStorageInstances($cmd, $material, $mesh, $instanceCount);
            return;
        }
        if ($this->stepsOn) {
            $this->drawCounts['instanced_full']++;
        }

        // Sticky-uniform dedup (shared trackers with drawMeshCommand — same
        // shader cbuffer). Textures are bound again unless this draw continues a
        // run of one material (below). u_use_instancing is
        // sticky too: a run of instanced draws sets it once, and the next
        // non-instanced draw (drawMeshCommand) sets it back to 0.
        // Textures too, for the second and later draw of a run of one material: the
        // slots still hold what bindMaterialTextures() bound for it (every reset of
        // the sticky state nulls lastMaterialId, which ends the run).
        $continuesRun = $cmd->materialId === $this->lastMaterialId;
        if (!$continuesRun) {
            $t = $this->stepsOn ? (int) hrtime(true) : 0;
            $this->applyMaterialUniforms($material, $cmd->materialId);
            if ($this->stepsOn) {
                $this->stepNs[self::STEP_MATERIAL] += (int) hrtime(true) - $t;
            }
            $this->lastMaterialId = $cmd->materialId;
        }
        if (!$continuesRun || $this->boundTexturesFor !== $material || $cmd->albedoTextures !== []) {
            $t = $this->stepsOn ? (int) hrtime(true) : 0;
            $this->bindMaterialTextures($material);
            if ($this->stepsOn) {
                $this->stepNs[self::STEP_TEXTURE] += (int) hrtime(true) - $t;
            }
        }
        if (($material->cloth || $material->foliageWind) && $cmd->meshId !== $this->lastMeshId) {
            $this->bindMeshAabb($cmd->meshId);
            $this->lastMeshId = $cmd->meshId;
        }
        if ($this->lastUseInstancing !== 1) {
            vio_set_uniform($this->ctx, 'u_use_instancing', 1);
            $this->lastUseInstancing = 1;
        }
        if ($this->tessMode) {
            vio_set_uniform($this->ctx, 'u_tess_instanced', 1);
        }
        $this->applyGbufferWrite(1);

        [$packed, $count, $first] = $this->resolveInstanceData($cmd->meshId, $material, $cmd);
        if ($cmd->albedoTextures !== []) {
            // Per-instance slots are rewritten into the bytes: this path needs the string.
            $this->drawTexturedInstances($cmd, $material, $mesh, is_string($packed) ? $packed : $cmd->packedMatrices, $count);
            return;
        }
        $this->drawInstanced($mesh, $packed, $count, $first);
        if ($material->furLength > 0.0) {
            $this->drawFurShells($material, fn () => $this->drawInstanced($mesh, $packed, $count, $first));
        }
    }

    /**
     * Resolve instance matrix data as a packed binary string (fast path).
     * Honours both DrawMeshInstanced storage modes: when the command
     * carries a flat float[] buffer the per-Mat4 toArray() loop is
     * skipped and pack('f*', ...) consumes the floats directly.
     *
     * A command is resolved once per render(): the shadow, G-buffer and colour
     * passes that draw it again reuse the result.
     *
     * Slot 0 is a persistent `VioInstanceBuffer` for a buffer-mode command (slot
     * 2 is then the batch's first instance in it), the packed string otherwise.
     *
     * @return array{0: string|\VioInstanceBuffer, 1: int, 2: int}
     */
    private function resolveInstanceData(string $meshId, Material $material, DrawMeshInstanced $cmd): array
    {
        // A persistent buffer needs no resolving or memo: the answer is in the command.
        if ($cmd->instanceBuffer instanceof \VioInstanceBuffer) {
            return [$cmd->instanceBuffer, $cmd->instanceCount >= 0 ? $cmd->instanceCount : 0, $cmd->firstInstance];
        }

        // Keyed static flat batch re-sent with the very same float array: the
        // packed buffer cached under its key is the answer. Checked before the
        // per-frame WeakMap - a room of ~250 such batches otherwise paid the
        // full cache walk plus a weak-reference registration per batch per frame.
        $key = $cmd->staticKey;
        if ($key !== null && $cmd->isStatic) {
            $hit = $this->staticFlatHits[$key] ?? null;
            if ($hit !== null && $hit[0] === $cmd->flatMatrices && $hit[2] === $cmd->instanceCount) {
                return [$hit[1][0], $hit[1][1], 0];
            }
        }

        $this->frameInstanceData ??= new \WeakMap();
        if (isset($this->frameInstanceData[$cmd])) {
            return $this->frameInstanceData[$cmd];
        }

        $resolved = $this->frameInstanceData[$cmd] = $this->resolveInstanceDataOnce($meshId, $material, $cmd);
        if ($key !== null && $cmd->isStatic) {
            if ($cmd->flatMatrices !== [] && $cmd->packedMatrices === '' && is_string($resolved[0])) {
                $this->staticFlatHits[$key] = [$cmd->flatMatrices, [$resolved[0], $resolved[1]], $cmd->instanceCount];
            } else {
                unset($this->staticFlatHits[$key]);
            }
        }
        return $resolved;
    }

    /**
     * Fast path of {@see resolveInstanceData()} for keyed static flat batches:
     * staticKey => [the float array it was resolved from, the result, the
     * command's instanceCount]. Holds the same arrays as $staticFlatCache.
     *
     * @var array<string, array{0: array<float>, 1: array{0: string, 1: int}, 2: int}>
     */
    private array $staticFlatHits = [];

    /** @return array{0: string|\VioInstanceBuffer, 1: int, 2: int} */
    private function resolveInstanceDataOnce(string $meshId, Material $material, DrawMeshInstanced $cmd): array
    {
        // Persistent buffer: nothing to pack, the GPU already holds the bytes.
        if ($cmd->instanceBuffer instanceof \VioInstanceBuffer) {
            return [$cmd->instanceBuffer, max(0, $cmd->instanceCount), $cmd->firstInstance];
        }
        $isStatic = $cmd->isStatic && $cmd->packedMatrices === '';
        $cacheKey = '';
        $fingerprint = '';
        $matrices = $cmd->matrices;
        $flatMode = $cmd->flatMatrices !== [];
        $identityMode = $isStatic && !$flatMode && $matrices !== [];
        if ($isStatic) {
            // The caller's key when given (two static batches may share mesh and
            // material), else mesh + shader + material. A different batch
            // arriving under the same key is re-uploaded instead of drawing the
            // cached one's instances.
            $cacheKey = $cmd->staticKey !== null
                ? 'k:' . $cmd->staticKey
                : $meshId . ':' . $material->shader . ':' . spl_object_id($material);
            $cached = isset($this->staticMatrixCache[$cacheKey]);
            if ($flatMode) {
                // A flat batch is compared whole: O(1) when the caller re-sends
                // the same array, a C-level element compare otherwise - exact,
                // and cheaper than stringifying a fingerprint.
                $count = $cmd->instanceCount >= 0 ? $cmd->instanceCount : count($cmd->matrices);
                if ($cached
                    && isset($this->staticFlatCache[$cacheKey])
                    && $this->staticInstanceCountCache[$cacheKey] === $count
                    && $this->staticFlatCache[$cacheKey] === $cmd->flatMatrices
                ) {
                    return [$this->staticMatrixCache[$cacheKey], $count, 0];
                }
            } else {
                // Same count and the same first/last Mat4 objects as the cached
                // batch: the fingerprint would match, skip building it.
                if ($cached && $identityMode && isset($this->staticIdentityCache[$cacheKey])) {
                    [$count, $first, $last] = $this->staticIdentityCache[$cacheKey];
                    if ($count === count($matrices)
                        && $matrices[array_key_first($matrices)] === $first
                        && $matrices[array_key_last($matrices)] === $last
                    ) {
                        return [$this->staticMatrixCache[$cacheKey], $this->staticInstanceCountCache[$cacheKey], 0];
                    }
                }
                $fingerprint = self::instanceFingerprint($cmd);
                if ($cached && ($this->staticFingerprintCache[$cacheKey] ?? null) === $fingerprint) {
                    $this->rememberStaticIdentity($cacheKey, $identityMode ? $matrices : []);
                    return [$this->staticMatrixCache[$cacheKey], $this->staticInstanceCountCache[$cacheKey], 0];
                }
            }
        }

        // Packed mode: the matrices already are a raw f32 byte buffer (a GPU
        // compute readback). Forward verbatim - no unpack, no repack. This is
        // the whole point of the packed path: the readback bytes reach
        // vio_draw_instanced() untouched. Packed draws are never static, so
        // they never hit the cache above.
        if ($cmd->packedMatrices !== '') {
            $count = $cmd->instanceCount >= 0 ? $cmd->instanceCount : 0;
            return [$cmd->packedMatrices, $count, 0];
        }

        if ($cmd->flatMatrices !== []) {
            $packed = pack('f*', ...$cmd->flatMatrices);
            $count = $cmd->instanceCount >= 0 ? $cmd->instanceCount : count($cmd->matrices);
        } else {
            $floats = [];
            foreach ($cmd->matrices as $matrix) {
                foreach ($matrix->toArray() as $v) {
                    $floats[] = $v;
                }
            }
            $packed = pack('f*', ...$floats);
            $count = count($cmd->matrices);
        }

        if ($isStatic) {
            $this->staticMatrixCache[$cacheKey] = $packed;
            $this->staticInstanceCountCache[$cacheKey] = $count;
            if ($flatMode) {
                $this->staticFlatCache[$cacheKey] = $cmd->flatMatrices;
                unset($this->staticFingerprintCache[$cacheKey]);
            } else {
                $this->staticFingerprintCache[$cacheKey] = $fingerprint;
                unset($this->staticFlatCache[$cacheKey]);
            }
            $this->rememberStaticIdentity($cacheKey, $identityMode ? $matrices : []);
        }

        return [$packed, $count, 0];
    }

    /**
     * Remember the count and the first/last Mat4 objects a static batch was
     * cached (or last confirmed) with; [] forgets them (flat batches).
     *
     * @param array<int|string, Mat4> $matrices
     */
    private function rememberStaticIdentity(string $cacheKey, array $matrices): void
    {
        if ($matrices === []) {
            unset($this->staticIdentityCache[$cacheKey]);
            return;
        }
        $this->staticIdentityCache[$cacheKey] = [
            count($matrices),
            $matrices[array_key_first($matrices)],
            $matrices[array_key_last($matrices)],
        ];
    }

    /**
     * Drop cached static instance buffers: the one stored under $staticKey
     * (DrawMeshInstanced::$staticKey), or all of them. Call it when a static
     * Mat4 batch changed in a way its fingerprint (instance count, first and
     * last matrix) does not show, or when a scene is unloaded. Flat batches are
     * compared whole and need no invalidation.
     */
    public function invalidateStaticInstances(?string $staticKey = null): void
    {
        // The derived bounding spheres live and die with the cached buffers.
        $this->batchCuller->forget($staticKey);
        if ($staticKey === null) {
            $this->staticMatrixCache = [];
            $this->staticInstanceCountCache = [];
            $this->staticFingerprintCache = [];
            $this->staticIdentityCache = [];
            $this->staticFlatCache = [];
            $this->staticFlatHits = [];
            // Not $rtStaticGenerationCounter: it never resets, so the next content
            // seen for a dropped identity always gets a fresh number - never one
            // already folded into $rtBuiltKey.
            $this->rtStaticContent = [];
            return;
        }
        unset($this->staticFlatHits[$staticKey]);
        $key = 'k:' . $staticKey;
        unset(
            $this->staticMatrixCache[$key],
            $this->staticInstanceCountCache[$key],
            $this->staticFingerprintCache[$key],
            $this->staticIdentityCache[$key],
            $this->staticFlatCache[$key],
            $this->rtStaticContent[$key],
        );
    }

    /** Number of cached static instance buffers (for tests and diagnostics). */
    public function staticInstanceCacheSize(): int
    {
        return count($this->staticMatrixCache);
    }

    /**
     * Cheap identity of an instanced batch: instance count plus the first and
     * last instance matrix, without packing the whole batch.
     */
    private static function instanceFingerprint(DrawMeshInstanced $cmd): string
    {
        if ($cmd->flatMatrices !== []) {
            $flat = $cmd->flatMatrices;
            $n = count($flat);
            $count = $cmd->instanceCount >= 0 ? $cmd->instanceCount : intdiv($n, 16);
            $head = array_slice($flat, 0, 16);
            $tail = $n >= 16 ? array_slice($flat, $n - 16, 16) : [];
            return 'f' . $count . ':' . implode(',', $head) . '|' . implode(',', $tail);
        }
        $matrices = $cmd->matrices;
        $count = count($matrices);
        if ($count === 0) {
            return 'm0';
        }
        $first = reset($matrices);
        $last = end($matrices);
        return 'm' . $count . ':' . implode(',', $first->toArray()) . '|' . implode(',', $last->toArray());
    }

    /**
     * Push the AABB of the mesh that the next draw will use. Drives
     * the cloth-sway anchor weighting in mesh3d.vert.glsl. Cached
     * once per mesh id; called by every drawMeshCommand /
     * drawMeshInstancedCommand entry.
     */
    private function bindMeshAabb(string $meshId): void
    {
        $aabb = $this->meshAabb($meshId);
        vio_set_uniform($this->ctx, 'u_mesh_local_aabb_min', $aabb['min']);
        vio_set_uniform($this->ctx, 'u_mesh_local_aabb_max', $aabb['max']);
    }

    /**
     * @return array{min: array{0:float,1:float,2:float}, max: array{0:float,1:float,2:float}}
     */
    private function meshAabb(string $meshId): array
    {
        if (isset($this->meshAabbCache[$meshId])) {
            return $this->meshAabbCache[$meshId];
        }
        $packed = MeshRegistry::packed($meshId);
        if ($packed !== null) {
            // The header holds the exact box: no unpacking for a cloth / foliage anchor.
            return $this->meshAabbCache[$meshId] = [
                'min' => [$packed->bounds[0], $packed->bounds[1], $packed->bounds[2]],
                'max' => [$packed->bounds[3], $packed->bounds[4], $packed->bounds[5]],
            ];
        }
        $mesh = MeshRegistry::get($meshId);
        if ($mesh === null) {
            $aabb = ['min' => [0.0, 0.0, 0.0], 'max' => [0.0, 0.0, 0.0]];
            $this->meshAabbCache[$meshId] = $aabb;
            return $aabb;
        }
        $minX = INF; $minY = INF; $minZ = INF;
        $maxX = -INF; $maxY = -INF; $maxZ = -INF;
        $verts = $mesh->vertices;
        $count = count($verts);
        for ($i = 0; $i < $count; $i += 3) {
            $x = $verts[$i];     $y = $verts[$i + 1]; $z = $verts[$i + 2];
            if ($x < $minX) $minX = $x;
            if ($y < $minY) $minY = $y;
            if ($z < $minZ) $minZ = $z;
            if ($x > $maxX) $maxX = $x;
            if ($y > $maxY) $maxY = $y;
            if ($z > $maxZ) $maxZ = $z;
        }
        $aabb = [
            'min' => [$minX === INF ? 0.0 : $minX, $minY === INF ? 0.0 : $minY, $minZ === INF ? 0.0 : $minZ],
            'max' => [$maxX === -INF ? 0.0 : $maxX, $maxY === -INF ? 0.0 : $maxY, $maxZ === -INF ? 0.0 : $maxZ],
        ];
        $this->meshAabbCache[$meshId] = $aabb;
        return $aabb;
    }

    /**
     * Whether a material casts shadows (everything except sky / sun / moon /
     * cloud / precipitation). Cached per material id.
     */
    private function castsShadow(string $materialId): bool
    {
        return $this->castsShadowCache[$materialId] ??= !(
            str_starts_with($materialId, 'sky_')
            || str_starts_with($materialId, 'sun_')
            || str_starts_with($materialId, 'moon_')
            || str_starts_with($materialId, 'cloud_')
            || $materialId === 'precipitation'
        );
    }

    /**
     * Upload the per-material scalar/vector uniforms (NOT the texture bind).
     * This is a pure function of ($material, $materialId) — every value derives
     * from the Material or the per-id procMode cache, with no per-draw or
     * frame-varying input (snow/rain/etc. live in uploadFrameUniforms). Because
     * vio cbuffer uniforms are sticky (a uniform keeps its last value until
     * overwritten, and vio_draw snapshots the current cbuffer without clearing
     * it), the draw path skips this call when the materialId is unchanged from
     * the previous draw — see drawMeshCommand. Texture binding is split out into
     * bindMaterialTextures() and always issued (not deduped) for safety.
     */
    private function applyMaterialUniforms(Material $material, string $materialId = ''): void
    {
        $params = ProcModeShaderRegistry::materialParameters();
        if ($this->materialUniformSettings !== $this->settings || count($params) !== $this->materialUniformParams) {
            $this->materialUniformCache = null;
            $this->materialUniformSettings = $this->settings;
            $this->materialUniformParams = count($params);
        }
        $this->materialUniformCache ??= new \WeakMap();
        $byId = $this->materialUniformCache[$material] ?? [];
        // An emission texture the bound program cannot sample (no unit for the map, a shader
        // override) leaves the material dark: unmasked, its whole surface would glow.
        $mute = $material->emissionTexture !== null
            && (!isset($this->mapSlots[MaterialMap::Emission->value]) || $this->activeShaderId() !== 'default');
        $cacheId = $mute ? $materialId . "\0muted" : $materialId;
        if (!isset($byId[$cacheId])) {
            $built = $this->staticMaterialUniforms($material, $materialId, $params);
            if ($mute) {
                $built['u_emission'] = [0.0, 0.0, 0.0];
            }
            $byId[$cacheId] = $built;
            $this->materialUniformCache[$material] = $byId;
        }
        $static = $byId[$cacheId];
        $key = spl_object_id($material) . ':' . $cacheId;
        $prev = $this->residentStatic;
        if ($prev === null) {
            /** @var array<string, int|float|array<float>> $static */
            $this->setUniforms($static);
        } elseif ($prev !== $static) {
            $pair = $this->residentKey . '>' . $key;
            $hit = $this->materialDeltaCache[$pair] ?? null;
            if ($hit === null || $hit[0] !== $prev || $hit[1] !== $static) {
                $delta = [];
                foreach ($static as $name => $value) {
                    if (!array_key_exists($name, $prev) || $prev[$name] !== $value) {
                        $delta[$name] = $value;
                    }
                }
                if (count($this->materialDeltaCache) > 20000) {
                    $this->materialDeltaCache = [];
                }
                $hit = $this->materialDeltaCache[$pair] = [$prev, $static, $delta];
            }
            if ($hit[2] !== []) {
                /** @var array<string, int|float|array<float>> $delta */
                $delta = $hit[2];
                $this->setUniforms($delta);
            }
        }
        $this->residentStatic = $static;
        $this->residentKey = $key;

        // Per-frame state: ray-traced scene, bindless sampler, ocean unit, motion.
        $u = [
            'u_rt_shadows'          => $this->rtSceneReady && $this->settings->rayTracedShadows ? 1.0 : 0.0,
            'u_rt_gi'               => $this->rtSceneReady && $this->settings->rayTracedGi && $this->rtAlbedoBuffer !== null ? 1.0 : 0.0,
            'u_rt_reflections'      => $this->rtSceneReady && $this->settings->rayTracedReflections && $this->rtAlbedoBuffer !== null ? 1.0 : 0.0,
            'u_ocean'               => [$material->oceanPatch, $material->oceanAmplitude, max(0.1, $material->oceanLoop), $material->oceanTexture !== null && (ProcModeShaderRegistry::textureUnits() ?? 0) > self::OCEAN_SLOT ? 1.0 : 0.0],
        ];
        if ($this->motionThisFrame) {
            $u['u_material_reactive'] = $material->reactive;
        }
        // Albedo texture filter of the material: extra taps only above the
        // anisotropy the texture was created with (the player's setting).
        // Bindless materials read through the table's 16x sampler.
        $hwAniso = $this->bindlessBuilt ? 16 : max(1, min(16, $this->settings->anisotropy));
        $u['u_material_aniso'] = [
            $material->anisotropy > $hwAniso ? (float) min(16, (int) ceil($material->anisotropy / $hwAniso)) : 1.0,
            (float) $hwAniso,
        ];
        if ($u !== $this->residentDynamic) {
            $this->setUniforms($u);
            $this->residentDynamic = $u;
        }
    }

    /** Clip-space z (per w) of one 24-bit depth step. */
    private const float DEPTH_STEP_CLIP = 1.1920928955078125E-7;

    /**
     * The uniforms of a material that only depend on it, its id, the settings and the
     * proc-mode parameters ({@see applyMaterialUniforms()} caches them).
     *
     * @param array<string, float|array<float>> $procParams
     * @return array<string, mixed>
     */
    private function staticMaterialUniforms(Material $material, string $materialId, array $procParams): array
    {
        // Grass blades shade through their own branch, never a game's proc mode.
        $procMode = $material->grass ? 0 : ProcModeRegistry::resolve($materialId);

        // Surface variation: all zero (the shader's off state) without one, or while the effect is switched off.
        $sv = $material->surfaceVariation !== null && $this->settings->effectEnabled(SurfaceVariation::EFFECT) && !(self::$surfaceVariationEnvOff ??= getenv('PHPOLYGON_SURFACE_VARIATION') === '0')
            ? $material->surfaceVariation->uniforms()
            : [[0.0, 0.0, 0.0, 0.0], [0.0, 0.0, 0.0, 0.0], [0.0, 0.0, 0.0, 0.0]];

        // Emission flicker: depth 0 (steady) without one, while switched off, under reduced motion; limited under the flash limit.
        $flicker = $material->emissionFlicker !== null && $this->settings->effectEnabled(EmissionFlicker::EFFECT)
            ? $material->emissionFlicker->uniforms($this->settings->accessibility->reducedMotion, $this->settings->accessibility->flashLimit)
            : [[0.0, 0.0, 0.0, 0.0], 0.0];

        // One batched upload of the ~28 material uniforms (was ~28 individual
        // native calls). Insertion order is irrelevant — each uniform writes its
        // own reflected cbuffer offset, so the result is byte-identical.
        $u = [
            'u_albedo'              => [$material->albedo->r, $material->albedo->g, $material->albedo->b],
            'u_emission'            => [$material->emission->r, $material->emission->g, $material->emission->b],
            'u_emission_mask'       => $material->emissionByTextureAlpha ? 1.0 : 0.0,
            'u_roughness'           => $material->roughness,
            'u_metallic'            => $material->metallic,
            'u_alpha'               => $material->alpha,
            'u_clearcoat'           => $material->clearcoat,
            'u_clearcoat_roughness' => $material->clearcoatRoughness,
            'u_flakes'              => $material->flakes,
            'u_normal_intensity'    => $material->normalIntensity,
            'u_use_environment_map' => $material->useEnvironmentMap ? 1 : 0,
            'u_normal_pattern'      => NormalPattern::codeFor($material->normalPattern),
            'u_splat_count'         => (float) min(4, count($material->splatLayers)),
            'u_breath'              => [(float) $material->breathing[0], (float) $material->breathing[1], (float) $material->breathing[2], (float) $material->breathing[3]],
            'u_instance_tint'       => $material->instanceTint,
            'u_splat_area'          => [$material->splatArea[0], $material->splatArea[1], max(1.0e-3, $material->splatArea[2]), max(1.0e-3, $material->splatArea[3])],
            'u_splat_sharpness'     => $material->splatSharpness,
            'u_normal_scale'        => $material->normalScale,
            'u_surface_pattern'     => SurfacePattern::codeFor($material->surfacePattern),
            'u_surface_scale'       => $material->surfaceScale,
            'u_surface_intensity'   => $material->surfaceIntensity,
            'u_cavity'              => $this->settings->surfaceRelief->cavityEnabled() ? $material->cavity : 0.0,
            'u_parallax_depth'      => $this->settings->surfaceRelief->parallaxEnabled() ? $material->parallaxDepth : 0.0,
            'u_wetness'             => $material->wetness,
            'u_soft_particle'       => $material->softParticle,
            'u_triplanar'           => $material->triplanar,
            'u_pattern_world'       => $material->patternWorldScale,
            'u_weathering'          => $material->weathering,
            'u_glass'               => [$material->glass, $material->glassDirt],
            'u_emissive_look'       => [$material->windowLights, $material->neonTube ? 1.0 : 0.0, $material->windowUv ? 1.0 : 0.0],
            // 0 off, 1 seed by world position, 2 / 3 / 4 seed by the instance id in component x / y / z of v_instance_params.
            'u_window_vary'         => $material->windowVaryId >= 0 ? 2.0 + $material->windowVaryId : ($material->windowVary ? 1.0 : 0.0),
            'u_window_grid'         => [
                max(1.0e-3, $material->windowCell[0]), max(1.0e-3, $material->windowCell[1]),
                $material->windowOffset[0], $material->windowOffset[1],
            ],
            'u_material_look'       => [$material->sheen, $material->brushed, $material->glitter],
            'u_fade_range'          => [$material->fadeDistance[0], $material->fadeDistance[1]],
            'u_fade_far'            => [$material->fadeFarDistance[0], $material->fadeFarDistance[1]],
            // Decal depth offset: depth steps -> clip-space z per w (one 24-bit step is 2^-23 of the -1..1 range, the same on every backend).
            'u_depth_bias'          => $material->depthBias * self::DEPTH_STEP_CLIP,
            'u_figure_look'         => [$material->rimLight, $material->hairShine],
            'u_refract'             => [$material->refraction, $material->frost],
            'u_particle_tint'       => $material->particleTint ? 1.0 : 0.0,
            'u_flipbook'            => [(float) $material->flipbook[0], (float) $material->flipbook[1], $material->flipbookFps, $material->streakFade ? 1.0 : 0.0],
            'u_alpha_cutoff'        => $material->alphaCutoff,
            'u_alpha_hash'          => $material->alphaHash ? 1.0 : 0.0,
            'u_window_room'         => $material->windowRoom ? 1.0 : 0.0,
            'u_glass_reflect'       => $material->glassReflection,
            'u_grime'               => $material->grime,
            'u_sv_a'                => $sv[0],
            'u_sv_b'                => $sv[1],
            'u_sv_c'                => $sv[2],
            'u_sv_mode'             => (float) ($material->surfaceVariation?->cells->value ?? 0),
            'u_flicker'             => $flicker[0],
            'u_flicker_source'      => $flicker[1],
            'u_ocean_chop'          => $material->oceanChop,
            'u_tess'                => [max(1.0, min(64.0, $material->tessellation)), $material->tessNear, $material->tessFar, $material->tessellation > 0.0 ? 1.0 : 0.0],
            'u_hair'                => $material->hair ? 1.0 : 0.0,
            'u_fur'                 => [0.0, $material->furLength, 0.0, 0.0],
            'u_fur_shell'           => [0.0, $material->furDensity, 0.35, $material->furLength > 0.0 ? 1.0 : 0.0],
            'u_vat'                 => $material->vatTexture !== null && count($material->vatInfo) >= 8
                ? [$material->vatInfo[0], $material->vatInfo[1], 1.0 + (($material->vatInfo[9] ?? 0.0) > 0.5 ? 1.0 : 0.0), (float) ($material->vatInfo[8] ?? 0.0)]
                : [0.0, 0.0, 0.0, 0.0],
            'u_vat_min'             => count($material->vatInfo) >= 8 ? [$material->vatInfo[2], $material->vatInfo[3], $material->vatInfo[4]] : [0.0, 0.0, 0.0],
            'u_vat_extent'          => count($material->vatInfo) >= 8 ? [$material->vatInfo[5], $material->vatInfo[6], $material->vatInfo[7]] : [1.0, 1.0, 1.0],
            // Subsurface scattering (skin path). Gated by strength > 0 in the
            // shader so non-skin materials remain visually identical.
            'u_subsurface_color'    => [$material->subsurfaceColor->r, $material->subsurfaceColor->g, $material->subsurfaceColor->b],
            'u_subsurface_strength' => $material->subsurfaceStrength,
            // Cloth (mirrors OpenGL backend - same uniform names).
            'u_cloth'               => $material->cloth ? 1 : 0,
            'u_cloth_strength'      => $material->clothStrength,
            'u_cloth_frequency'     => $material->clothFrequency,
            'u_cloth_phase'         => $material->clothPhase,
            'u_cloth_anchor_top'    => $material->clothAnchorTop ? 1 : 0,
            // Foliage: two-sided opaque lighting + vertex wind (see Material).
            'u_two_sided'           => $material->twoSided && $material->alpha >= 1.0 ? 1 : 0,
            'u_foliage_wind'        => $material->foliageWind ? 1 : 0,
            ...BodyWave::uniforms($material->bodyWave),
            'u_wind_flutter'        => $material->windFlutter,
            'u_foliage_tufts'       => $material->windTufts ? 1 : 0,
            // Grass blades (Material::$grass, GrassSystem).
            'u_grass'               => $material->grass ? 1 : 0,
            'u_grass_shade'         => $material->grass ? 1 : 0,
            'u_grass_bend'          => $material->grassBend,
            'u_grass_tip'           => [$material->grassTip->r, $material->grassTip->g, $material->grassTip->b],
            'u_grass_look'          => [(float) $material->grassBands, $material->grassVariation, $material->grassRootShade, $material->grassPatchScale],
            'u_proc_mode'           => $procMode,
            // Water (proc_mode 2): enable GPU vertex wave animation.
            'u_vertex_anim'         => $procMode === 2 ? 1 : 0,
            'u_season_tint'         => $procMode === 1
                ? [$material->albedo->r / 0.77, $material->albedo->g / 0.66, $material->albedo->b / 0.41]
                : [1.0, 1.0, 1.0],
        ];
        if ($procMode === 9) {
            $u['u_moon_phase'] = $material->roughness;
        }
        foreach ($procParams as $name => $default) {
            $u[$name] = $material->params[$name] ?? $default;
        }
        $u['u_material_mip_bias'] = $material->mipBias;
        foreach (array_slice($material->splatLayers, 0, 4) as $i => $layer) {
            $u["u_splat_color[{$i}]"] = [$layer->color->r, $layer->color->g, $layer->color->b, $layer->roughness];
            $u["u_splat_pattern[{$i}]"] = [(float) NormalPattern::codeFor($layer->pattern), $layer->patternScale, $layer->height, 0.0];
        }
        return $u;
    }

    /**
     * Upload a batch of uniforms in a single native call when the php-vio build
     * provides vio_set_uniforms, else fall back to per-uniform vio_set_uniform.
     * Both write byte-identical cbuffer state; the batch form just avoids the
     * per-uniform PHP→C call overhead on the hot draw path.
     *
     * @param array<string, int|float|array<float>> $pairs
     */
    private function setUniforms(array $pairs): void
    {
        if ($this->batchUniforms) {
            vio_set_uniforms($this->ctx, $pairs);
            return;
        }
        foreach ($pairs as $name => $value) {
            vio_set_uniform($this->ctx, $name, $value);
        }
    }

    /**
     * Bind the material's albedo texture (if any) and the two texture-state
     * uniforms. The texture bind is ALWAYS issued per draw (never deduped):
     * cbuffer-uniform stickiness is verified, but texture-slot binding
     * stickiness across pipeline binds is not, so re-issuing the bind keeps
     * slot 0 correct regardless of what a prior material bound. The two
     * uniforms are cbuffer values and follow the sticky dedup.
     */
    /** The material whose textures the slots hold after the last {@see bindMaterialTextures()} (null: unknown, per-instance textures, bindless). */
    private ?Material $boundTexturesFor = null;

    private function bindMaterialTextures(Material $material, bool $instanceTextures = false): void
    {
        // Under the bindless table the albedo is a slot uniform deduped by its key, and a batch with textures of its
        // own leaves the table's flag behind (see drawTexturedInstances): only those nulls end a run of the material.
        $this->boundTexturesFor = $instanceTextures || ($this->bindlessBuilt && !$this->perfBindlessRuns) ? null : $material;
        $hasTexture = false;
        if ($material->oceanTexture !== null && (ProcModeShaderRegistry::textureUnits() ?? 0) > self::OCEAN_SLOT) {
            $ocean = $this->resolveTexture($material->oceanTexture);
            if ($ocean !== null) {
                vio_set_uniform($this->ctx, 'u_ocean_tex', self::OCEAN_SLOT);
                vio_bind_texture($this->ctx, $ocean, self::OCEAN_SLOT);
            }
        }
        if ($material->vatTexture !== null && self::vatMode() > 0) {
            $vat = $this->resolveTexture($material->vatTexture);
            if ($vat !== null) {
                vio_set_uniform($this->ctx, 'u_vat_tex', self::VAT_SLOT);
                vio_bind_texture($this->ctx, $vat, self::VAT_SLOT);
            }
        }
        // Tangent-space normal map (shader plan 5.1); white when the material has none,
        // so the declared sampler always has a texture behind it.
        if (ProcModeShaderRegistry::normalMapAvailable()) {
            $normalTex = $material->normalTexture !== null ? $this->resolveTexture($material->normalTexture) : null;
            if ($normalTex === null) {
                $this->ensureWhiteTexture();
            }
            $bound = $normalTex ?? $this->whiteTexture;
            if ($bound !== null) {
                vio_bind_texture($this->ctx, $bound, ProcModeShaderRegistry::NORMAL_MAP_SLOT);
            }
            $hasNormal = $normalTex !== null ? 1 : 0;
            if ($hasNormal !== $this->lastHasNormalTexture) {
                $this->setUniforms(['u_has_normal_texture' => $hasNormal, 'u_normal_texture' => ProcModeShaderRegistry::NORMAL_MAP_SLOT]);
                $this->lastHasNormalTexture = $hasNormal;
            }
        }
        if ($this->mapSlots !== []) {
            $this->bindMaterialMaps($material);
        }
        if ($this->bindlessBuilt) {
            $this->bindAlbedoSlot($material, $instanceTextures);
            return;
        }
        if ($material->albedoTexture !== null && ($this->textureManager !== null || isset($this->gpuTextures[$material->albedoTexture]))) {
            $vioTex = $this->resolveTexture($material->albedoTexture, $material->albedoSrgb);
            if ($vioTex !== null) {
                vio_bind_texture($this->ctx, $vioTex, 0);
                $hasTexture = true;
            }
        }
        // The two state uniforms are sticky like the material uniforms: only a
        // change of u_has_albedo_texture (or a fresh pipeline) uploads them.
        $has = $hasTexture ? 1 : 0;
        if ($has !== $this->lastHasAlbedoTexture) {
            $this->setUniforms([
                'u_has_albedo_texture' => $has,
                'u_albedo_texture'     => 0,
            ]);
            $this->lastHasAlbedoTexture = $has;
        }
    }

    /**
     * The material maps the programs are built with: each sampler gets the material's texture, or white
     * so it is never left unbound; the uniform says which of the two it is.
     */
    private function bindMaterialMaps(Material $material): void
    {
        foreach ($this->mapSlots as $value => $slot) {
            $map = MaterialMap::from($value);
            $id = $map->textureOf($material);
            $texture = $id !== null ? $this->resolveTexture($id, $map === MaterialMap::Emission && $material->emissionSrgb) : null;
            if ($texture === null) {
                $this->ensureWhiteTexture();
            }
            $bound = $texture ?? $this->whiteTexture;
            if ($bound !== null) {
                vio_bind_texture($this->ctx, $bound, $slot);
            }
            $has = $texture !== null ? 1.0 : 0.0;
            [$uniform, $state] = match ($map) {
                MaterialMap::Orm => ['u_orm_map', [$has, $material->occlusionStrength]],
                MaterialMap::Emission => ['u_emission_map', $texture !== null ? 1.0 : ($id !== null ? 2.0 : 0.0)],
                MaterialMap::DetailNormal => ['u_detail_normal', [$has, $material->detailNormalScale, $material->detailNormalIntensity]],
            };
            // Sticky like the other material uniforms: upload on a change (or a fresh pipeline) only.
            $key = is_array($state) ? implode(':', $state) : (string) $state;
            if (($this->lastMapState[$value] ?? null) !== $key) {
                $this->setUniforms([$uniform => $state, $map->sampler() => $slot]);
                $this->lastMapState[$value] = $key;
            }
        }
    }

    /**
     * The GPU texture of a texture id. $srgb asks for the upload in a native sRGB format (colour maps of
     * materials that opted in); where there is none (php-vio without the feature, a raw-pixel plate, a
     * registered GPU image) it is the same texture as without the flag.
     */
    private function resolveTexture(string $textureId, bool $srgb = false): ?VioTexture
    {
        if (isset($this->gpuTextures[$textureId])) {
            return $this->gpuTextures[$textureId];
        }
        // An unloaded texture must leave this cache too, or it stays on the GPU.
        // Only those: dropping one this frame already bound would free it mid frame.
        $removals = $this->textureManager?->removals() ?? 0;
        if ($removals !== $this->textureCacheRemovals) {
            $this->textureCacheRemovals = $removals;
            foreach ($this->textureCache as $id => $_) {
                if ($this->textureManager?->has($id) !== true) {
                    if (isset($this->albedoSlots[$id]) && function_exists('vio_texture_release_index')) {
                        vio_texture_release_index($this->ctx, $this->albedoSlots[$id][0]);
                    }
                    unset($this->textureCache[$id], $this->albedoSlots[$id]);
                }
            }
            foreach ($this->srgbTextureCache as $id => $_) {
                if ($this->textureManager?->hasSrgb($id) !== true) {
                    $key = self::srgbSlotKey($id);
                    if (isset($this->albedoSlots[$key]) && function_exists('vio_texture_release_index')) {
                        vio_texture_release_index($this->ctx, $this->albedoSlots[$key][0]);
                    }
                    unset($this->srgbTextureCache[$id], $this->albedoSlots[$key]);
                }
            }
        }

        if ($srgb && $this->textureManager !== null && $this->textureManager->srgbAvailable()) {
            if (isset($this->srgbTextureCache[$textureId])) {
                return $this->srgbTextureCache[$textureId];
            }
            $uploadStart = hrtime(true);
            $vioTex = $this->textureManager->srgbTexture($textureId);
            if ($vioTex !== null) {
                FrameSpikeRecorder::note(FrameSpikeRecorder::NOTE_UPLOAD, 1, hrtime(true) - $uploadStart);
                return $this->srgbTextureCache[$textureId] = $vioTex;
            }
        }

        if (isset($this->textureCache[$textureId])) {
            return $this->textureCache[$textureId];
        }

        if ($this->textureManager === null) {
            return null;
        }

        $uploadStart = hrtime(true);
        if (!$this->textureManager->has($textureId)) {
            try {
                $this->textureManager->load($textureId);
            } catch (\RuntimeException) {
                return null;
            }
        }

        $texture = $this->textureManager->get($textureId);
        if ($texture === null) {
            return null;
        }

        // Bind the manager's upload: it already carries the mip chain and the
        // anisotropy level (or the KTX2 container). Decoding the file again
        // here doubled the load work and dropped both; a .ktx2 path could not
        // be decoded at all.
        $vioTex = $this->textureManager->vioTexture($textureId);
        if ($vioTex === null) {
            $loaded = vio_texture($this->ctx, ['file' => $texture->path]);
            if ($loaded === false) {
                return null;
            }
            $vioTex = $loaded;
        }

        $this->textureCache[$textureId] = $vioTex;
        FrameSpikeRecorder::note(FrameSpikeRecorder::NOTE_UPLOAD, 1, hrtime(true) - $uploadStart);
        return $vioTex;
    }

    // ----------------------------------------------------------------
    // Storage-buffer instances (GPU-simulated instance matrices)
    // ----------------------------------------------------------------

    /**
     * Draw instances whose matrices live in a GPU storage buffer (e.g. the GPU
     * particle simulation). The regular programs read instance matrices from
     * vertex attributes, which a storage draw does not bind - the instances
     * would all collapse onto the origin. The 'default_storage' program reads
     * instanceModels[gl_InstanceIndex] from the buffer instead and shares
     * mesh3d.frag, so the instances are lit like any other mesh. The draw
     * switches to it for the current pass and back to the regular pipeline.
     */
    private function drawStorageInstances(DrawMeshInstanced $cmd, Material $material, VioMesh $mesh, int $instanceCount): void
    {
        $storage = $cmd->storageBuffer;
        $inputs = $this->sceneUniformInputs;
        if (!$storage instanceof \VioBuffer || $inputs === null || !$this->ensureStorageInstancing()) {
            return;
        }

        $pass = $this->currentScenePass;
        if ($this->motionThisFrame && !$this->ensureStorageMotionShader()) {
            return;
        }
        if (!$this->ensureStorageVariant($this->sceneVariant)) {
            return;
        }
        $cull = $this->currentSceneCull;
        PerfProfiler::begin('render3d.submit.storage_draw');
        $this->bindPipeline($pass, storageInstances: true, cull: $cull);
        [$frameState, $hasShadowMap, $dirLights] = $inputs;
        $this->uploadFrameUniforms($frameState, $this->perfProgramCache);
        $this->uploadShadowUniforms($hasShadowMap, $dirLights);
        $this->uploadSsaoUniforms();
        $this->uploadSdfAoUniforms();
        $this->uploadSnippetInputs();
        $this->uploadMotionUniforms();
        $this->applyMaterialUniforms($material, $cmd->materialId);
        $this->bindMaterialTextures($material);
        $this->bindMeshAabb($cmd->meshId);
        vio_set_uniform($this->ctx, 'u_use_instancing', 1);
        $this->applyGbufferWrite(1);

        vio_bind_storage_buffer($this->ctx, $storage, 0, VIO_COMPUTE_READ);
        $args = $cmd->indirectArgs;
        $t = $this->profiling ? hrtime(true) : 0;
        if ($args instanceof \VioBuffer && $this->indirectDrawAvailable()) {
            // GPU-driven count: the compute pass that filled the buffer also
            // wrote the draw arguments, so nothing is read back.
            vio_draw_indirect($this->ctx, $mesh, $args, max(1, $cmd->indirectMaxDraws));
        } else {
            vio_draw_instanced_from_buffer($this->ctx, $mesh, $instanceCount);
        }
        if ($this->profiling) {
            $this->nativeNs += hrtime(true) - $t;
        }
        vio_set_uniform($this->ctx, 'u_use_instancing', 0);

        // Back to the pass's regular program. Its cbuffer still holds the frame
        // uniforms; bindPipeline() resets the per-draw material / mesh dedup.
        $this->bindPipeline($pass, cull: $cull);
        PerfProfiler::end();
    }

    // ----------------------------------------------------------------
    // Tessellation (shader plan 10.2, Material::$tessellation)
    // ----------------------------------------------------------------

    /** True while bindPipeline() should pick the tessellation twin of the pass program. */
    private bool $tessMode = false;
    private ?bool $tessSupport = null;
    /** @var array<string, true> programs whose tessellation twin did not compile */
    private array $tessFailed = [];

    private function tessellationAvailable(): bool
    {
        return $this->tessSupport ??= defined('VIO_FEATURE_TESSELLATION') && defined('VIO_PATCHES')
            && vio_supports_feature($this->ctx, VIO_FEATURE_TESSELLATION);
    }

    /**
     * Direct3D takes the control stage as the engine's own hull shader
     * (TessellationShaderSource::controlHlsl()) where php-vio accepts HLSL stages.
     */
    private function hullShaderOverride(): bool
    {
        return $this->conventions()->isDirect3D()
            && defined('VIO_FEATURE_HLSL_STAGE_OVERRIDE')
            && vio_supports_feature($this->ctx, (int) constant('VIO_FEATURE_HLSL_STAGE_OVERRIDE'));
    }

    /** The vertex / control / evaluation twin of a scene program (TessellationShaderSource). */
    private function tessShader(string $program): ?\VioShader
    {
        $id = $program . '#tess';
        if (isset($this->shaderCache[$id])) {
            return $this->shaderCache[$id];
        }
        $src = $this->programSources[$program] ?? null;
        if ($src === null || isset($this->tessFailed[$id])) {
            return null;
        }
        $start = hrtime(true);
        $config = [
            'vertex' => TessellationShaderSource::vertex(),
            'tess_control' => TessellationShaderSource::control(),
            'tess_eval' => TessellationShaderSource::evaluation($src[0]),
            'fragment' => $src[1],
            'format' => $this->conventions()->shaderSourceFormat(),
        ];
        if ($this->hullShaderOverride()) {
            $config['hlsl'] = ['tess_control' => TessellationShaderSource::controlHlsl()];
        }
        try {
            $shader = vio_shader($this->ctx, $config);
        } catch (\RuntimeException $e) {
            fwrite(STDERR, "[VioRenderer3D] tessellation unavailable for '{$program}': {$e->getMessage()}\n");
            $shader = false;
        }
        FrameSpikeRecorder::note(FrameSpikeRecorder::NOTE_SHADER, 1, hrtime(true) - $start);
        $this->noteCompile($id, hrtime(true) - $start);
        if (!$shader instanceof \VioShader) {
            $this->tessFailed[$id] = true;
            return null;
        }
        return $this->shaderCache[$id] = $shader;
    }

    /**
     * Run $draw with the tessellation twin of the pass program bound (its constants
     * start empty, so the frame inputs go in first), then go back to the regular
     * program. Without a twin the draw runs untessellated.
     */
    private function drawTessellated(callable $draw): void
    {
        $pass = $this->currentScenePass;
        $cull = $this->currentSceneCull;
        $inputs = $this->sceneUniformInputs;
        $plain = function () use ($draw): void {
            // The regular program draws it; tessMode only stops the recursion.
            $this->tessMode = true;
            $draw();
            $this->tessMode = false;
        };
        if ($pass === 'prepass' || $inputs === null) {
            $plain();
            return;
        }
        $this->tessMode = true;
        $bound = $this->bindPipeline($pass, cull: $cull);
        $this->tessMode = false;
        if (!$bound) {
            $this->bindPipeline($pass, cull: $cull);
            $plain();
            return;
        }
        $this->tessMode = true;
        [$frameState, $hasShadowMap, $dirLights] = $inputs;
        $this->uploadFrameUniforms($frameState);
        $this->uploadShadowUniforms($hasShadowMap, $dirLights);
        $this->uploadSsaoUniforms();
        $this->uploadSdfAoUniforms();
        $this->uploadSnippetInputs();
        $this->uploadMotionUniforms();
        if ($pass !== 'opaque') {
            if (ProcModeShaderRegistry::sceneDepthRequired()) {
                $this->uploadSceneDepthInputs();
            }
            if (self::sceneColorAvailable()) {
                $this->uploadSceneColorInputs();
            }
        }
        $eye = $this->cameraPosition;
        vio_set_uniform($this->ctx, 'u_tess_eye', $eye !== null ? [$eye->x, $eye->y, $eye->z] : [0.0, 0.0, 0.0]);
        $draw();
        $this->tessMode = false;
        $this->bindPipeline($pass, cull: $cull);
    }
    // ----------------------------------------------------------------
    // Hi-Z occlusion culling (shader plan 9.1, GraphicsSettings::$occlusionCulling)
    // ----------------------------------------------------------------

    /** Texture unit of the Hi-Z pyramid in the meshlet programs, -1 = culling off. */
    private int $hizUnitBuilt = -1;
    private ?VioRenderTarget $hizTarget = null;
    /** @var array{0: int, 1: int, 2: int} level-0 width, height, mip count */
    private array $hizSize = [0, 0, 0];
    private bool $hizReady = false;

    /**
     * The last frame tested meshlets against a Hi-Z pyramid. Needs a sampleable scene
     * depth: an offscreen scene target (temporal AA, bloom, render scale) or the MRT
     * path, not a scene drawn straight into the window.
     */
    public function occlusionCullingRan(): bool
    {
        return $this->hizReady;
    }

    /**
     * Unit for the pyramid in the task stage: the highest the backend offers, at most
     * 31, above every fixed scene unit. -1 without depth mipmaps or enough units.
     */
    private function hizUnit(): int
    {
        if (!defined('VIO_FEATURE_DEPTH_MIPMAPS') || !defined('VIO_DEPTH_REDUCE_MAX')
            || !vio_supports_feature($this->ctx, (int) constant('VIO_FEATURE_DEPTH_MIPMAPS'))) {
            return -1;
        }
        $units = ProcModeShaderRegistry::textureUnits() ?? 0;
        $unit = min($units - 1, 31);
        return $unit > self::OCEAN_SLOT ? $unit : -1;
    }

    /**
     * The Hi-Z pyramid of this frame's depth prepass: level 0 holds the farthest depth
     * of each 4x4 block of the scene depth, the mips (VIO_DEPTH_REDUCE_MAX) the farthest
     * below them. Built between the prepass and the shading pass, so the meshlets the
     * prepass hid are skipped in the same frame - nothing pops in a frame late.
     */
    private function buildHiZ(?VioRenderTarget $hdrTarget, int $w, int $h): bool
    {
        $quad = $this->screenQuad;
        $depth = $this->sceneDepthTexture();
        if ($hdrTarget !== null || $quad === null || $depth === null || $w < 4 || $h < 4) {
            return false;
        }
        $hw = intdiv($w + 3, 4);
        $hh = intdiv($h + 3, 4);
        if ($this->hizTarget === null || $this->hizSize[0] !== $hw || $this->hizSize[1] !== $hh) {
            $this->hizTarget = vio_render_target($this->ctx, [
                'width' => $hw, 'height' => $hh, 'depth_only' => true, 'mipmaps' => true,
                'depth_reduction' => (int) constant('VIO_DEPTH_REDUCE_MAX'),
            ]) ?: null;
            $this->hizSize = [$hw, $hh, (int) floor(log(max($hw, $hh), 2)) + 1];
        }
        $hizTarget = $this->hizTarget;
        if ($hizTarget === null) {
            return false;
        }
        if (!isset($this->shaderCache['hiz_downsample'])) {
            try {
                $this->compileShaderFromFiles('hiz_downsample', 'postprocess.vert.glsl', 'hiz_downsample.frag.glsl');
            } catch (\RuntimeException) {
                return false;
            }
        }
        vio_unbind_render_target($this->ctx);
        vio_bind_render_target($this->ctx, $hizTarget);
        // Created with the depth-only target bound: D3D12 bakes its formats into the PSO.
        if (!isset($this->pipelineCache['hiz_downsample'])) {
            $pipeline = $this->createPipeline([
                'shader' => $this->shaderCache['hiz_downsample'],
                'depth_test' => true,
                'depth_write' => true,
                'depth_func' => VIO_DEPTH_LEQUAL,
                'cull_mode' => VIO_CULL_NONE,
                'blend' => VIO_BLEND_NONE,
            ]);
            if ($pipeline === false) {
                $this->restoreSceneTarget($w, $h);
                return false;
            }
            $this->pipelineCache['hiz_downsample'] = $pipeline;
        }
        vio_viewport($this->ctx, 0, 0, $hw, $hh);
        vio_clear($this->ctx, 0.0, 0.0, 0.0, 1.0);
        vio_bind_pipeline($this->ctx, $this->pipelineCache['hiz_downsample']);
        vio_bind_texture($this->ctx, $depth, 0);
        vio_set_uniform($this->ctx, 'u_depth', 0);
        vio_draw($this->ctx, $quad);
        vio_unbind_render_target($this->ctx);
        $mips = vio_generate_mipmaps($this->ctx, $hizTarget);
        $this->restoreSceneTarget($w, $h);
        $this->gpuMark('hiz');
        return $mips !== false;
    }

    /** Back to the scene target after a side pass in the middle of the scene. */
    private function restoreSceneTarget(int $w, int $h): void
    {
        vio_unbind_render_target($this->ctx);
        if ($this->mrtThisFrame && $this->mrtTarget !== null) {
            vio_bind_render_target($this->ctx, $this->mrtTarget);
        } else {
            $this->bindSceneTarget(null);
        }
        vio_viewport($this->ctx, 0, 0, $w, $h);
    }
    // ----------------------------------------------------------------
    // Bindless materials (shader plan 10.1, GraphicsSettings::$bindlessMaterials)
    // ----------------------------------------------------------------

    private ?bool $bindlessSupport = null;
    /** The scene programs were compiled with PHPOLYGON_BINDLESS_MATERIALS. */
    private bool $bindlessBuilt = false;
    /** A setting compiled into the programs changed: rebuild them at the next frame. */
    private bool $shaderRebuild = false;

    /**
     * EFFECT_OFF defines of the effects switched off in the settings, compiled into
     * every mesh program ({@see EffectSwitches}).
     *
     * @var list<string>
     */
    private array $effectOff = [];

    /** An effect switch changed: rebuild the mesh programs at the next frame start. */
    private bool $effectRebuild = false;
    /** @var array<string, array{0: VioTexture, 1: int}> albedo texture id -> texture and its slot code (slot * 2 + clamped) */
    private array $albedoSlots = [];
    /** Resident "has texture:slot" of the bound program, null = unknown. */
    private ?string $lastAlbedoSlot = null;

    /** Backend has a bindless texture table with the anisotropic sampler (VIO_FEATURE_BINDLESS). */
    public function bindlessSupported(): bool
    {
        return $this->bindlessSupport ??= function_exists('vio_texture_index') && defined('VIO_FEATURE_BINDLESS')
            && vio_supports_feature($this->ctx, VIO_FEATURE_BINDLESS);
    }

    /** True when the scene programs read material textures from the bindless table. */
    public function bindlessMaterialsActive(): bool
    {
        return $this->bindlessBuilt;
    }

    /**
     * Slot code of an albedo texture: its table slot * 2, + 1 when it is clamped to the
     * edge (loadRgba plates, engine-made images) so the shader takes the clamped table
     * sampler. Added on first use; null when it does not load.
     */
    private function albedoSlot(string $textureId, bool $srgb = false): ?int
    {
        // A key of its own for the sRGB upload, only where there can be one.
        $srgb = $srgb && !isset($this->gpuTextures[$textureId]) && $this->textureManager?->srgbAvailable() === true;
        $key = $srgb ? self::srgbSlotKey($textureId) : $textureId;
        if (isset($this->albedoSlots[$key])) {
            return $this->albedoSlots[$key][1];
        }
        if ($this->textureManager === null && !isset($this->gpuTextures[$textureId])) {
            return null;
        }
        $tex = $this->resolveTexture($textureId, $srgb);
        if ($tex === null) {
            return null;
        }
        // No sRGB upload after all: that is the linear texture, whose slot lives under the plain id.
        if ($srgb && !$this->textureManager->hasSrgb($textureId)) {
            return $this->albedoSlot($textureId);
        }
        $slot = vio_texture_index($this->ctx, $tex);
        if ($slot === false) {
            return null;
        }
        $clamped = isset($this->gpuTextures[$textureId]) || $this->textureManager?->isClamped($textureId) === true;
        $code = $slot * 2 + ($clamped ? 1 : 0);
        $this->albedoSlots[$key] = [$tex, $code];
        return $code;
    }

    /** The bindless-table key of a texture's sRGB upload. */
    private static function srgbSlotKey(string $textureId): string
    {
        return "\0srgb:" . $textureId;
    }

    /** The white texture's slot: the albedo of an instance without a texture of its own. */
    private function whiteSlot(): int
    {
        if ($this->whiteTexture === null) {
            return 0;
        }
        if (!isset($this->albedoSlots["\0white"])) {
            $slot = vio_texture_index($this->ctx, $this->whiteTexture);
            $this->albedoSlots["\0white"] = [$this->whiteTexture, ($slot === false ? 0 : $slot) * 2 + 1];
        }
        return $this->albedoSlots["\0white"][1];
    }

    /**
     * The material's albedo as a table slot instead of a bound unit. A batch with
     * per-instance textures always samples: instances without one read the material's
     * texture, or white.
     */
    private function bindAlbedoSlot(Material $material, bool $instanceTextures): void
    {
        $slot = $material->albedoTexture !== null ? $this->albedoSlot($material->albedoTexture, $material->albedoSrgb) : null;
        $has = $slot !== null || $instanceTextures;
        $slot ??= $this->whiteSlot();
        $key = ($has ? '1:' : '0:') . $slot;
        if ($key !== $this->lastAlbedoSlot) {
            $this->setUniforms(['u_has_albedo_texture' => $has ? 1 : 0, 'u_albedo_slot' => $slot]);
            $this->lastAlbedoSlot = $key;
            $this->lastHasAlbedoTexture = $has ? 1 : 0;
        }
    }

    /**
     * Instance matrices with each instance's own albedo slot in m[3].w (2 + slot;
     * 1 keeps the draw's), read and cleared by the vertex stage.
     *
     * @param list<?string> $textures
     * @param bool $srgb the drawing material's $albedoSrgb
     */
    private function withInstanceSlots(string $packed, int $count, array $textures, bool $srgb): string
    {
        $records = str_split($packed, 64);
        for ($i = 0; $i < $count && $i < count($records); $i++) {
            $id = $textures[$i] ?? null;
            $slot = $id !== null ? $this->albedoSlot($id, $srgb) : null;
            if ($slot !== null) {
                $records[$i] = substr($records[$i], 0, 60) . pack('g', 2.0 + $slot);
            }
        }
        return implode('', $records);
    }

    /**
     * A batch with per-instance albedo textures: one draw through the bindless
     * table, or - without it - one draw per texture, each with its instances.
     */
    private function drawTexturedInstances(DrawMeshInstanced $cmd, Material $material, VioMesh $mesh, string $packed, int $count): void
    {
        if ($this->bindlessBuilt) {
            // The flag now says "textured": the next draw of this material must set it again.
            $this->boundTexturesFor = null;
            $this->bindAlbedoSlot($material, true);
            $this->drawInstanced($mesh, $this->withInstanceSlots($packed, $count, $cmd->albedoTextures, $material->albedoSrgb), $count);
            return;
        }
        // The albedo unit ends up with the last group's texture, not the material's.
        $this->boundTexturesFor = null;
        $groups = [];
        for ($i = 0; $i < $count; $i++) {
            $id = $cmd->albedoTextures[$i] ?? null;
            $groups[$id ?? "\0material"][] = substr($packed, $i * 64, 64);
        }
        foreach ($groups as $id => $records) {
            $texture = $id === "\0material" ? $material->albedoTexture : $id;
            $vioTex = $texture !== null ? $this->resolveTexture($texture, $material->albedoSrgb) : null;
            if ($vioTex !== null) {
                vio_bind_texture($this->ctx, $vioTex, 0);
            }
            $has = $vioTex !== null ? 1 : 0;
            if ($has !== $this->lastHasAlbedoTexture) {
                $this->setUniforms(['u_has_albedo_texture' => $has, 'u_albedo_texture' => 0]);
                $this->lastHasAlbedoTexture = $has;
            }
            $this->drawInstanced($mesh, implode('', $records), count($records));
        }
    }
    // ----------------------------------------------------------------
    // Mesh-shader path (shader plan 10.1, GraphicsSettings::$meshShaders)
    // ----------------------------------------------------------------

    /** True while bindPipeline() should pick the meshlet twin of the pass program. */
    private bool $meshletMode = false;
    private ?bool $meshShaderSupport = null;
    /** @var array<string, true> programs whose meshlet twin did not compile */
    private array $meshletFailed = [];
    /** @var array<string, array{version: int, count: int, radius: float, vertices: \VioBuffer, meshlets: \VioBuffer, indices: \VioBuffer, chunks: int, perDispatch: int}|false> */
    private array $meshletMeshes = [];
    /** @var array<string, array{0: \VioBuffer, 1: int}> instance matrices by content, with the frame they were last used in */
    private array $meshletInstances = [];
    private int $meshletFrame = 0;
    /** @var array<int, bool> meshletEligible() per command object id, for the opaque pass in progress (PHPOLYGON_PERF_MESHLET_HOIST) */
    private array $meshletEligibleMemo = [];
    /** @var array<string, array{0: string, 1: string}> static batch key => the packed bytes and the instance buffer key they hashed to */
    private array $meshletKeyMemo = [];
    /** @var array<string, bool> material id => vertex animation, for the meshlet run in progress */
    private array $meshletAnimatedMemo = [];
    /** The buffers the last meshlet draw of this run left on slots 0..3; a draw with the same ones skips the bind. */
    private ?\VioBuffer $meshletBoundVertices = null;
    private ?\VioBuffer $meshletBoundInstances = null;
    /** @var array<int, int> nanoseconds per MS_* step of the meshlet path (profiling only) */
    private array $meshletNs = [0, 0, 0, 0, 0, 0];
    /** @var array<string, int> counters of the meshlet path (profiling only) */
    private array $meshletCounts = ['draws' => 0, 'eligible_hit' => 0, 'key_hit' => 0, 'key_miss' => 0, 'texture_skip' => 0, 'bind_skip' => 0, 'buffer_new' => 0];
    private const array MS_STEP_NAMES = ['eligible', 'material', 'texture', 'instance', 'bind', 'dispatch'];
    private const int MS_ELIGIBLE = 0;
    private const int MS_MATERIAL = 1;
    private const int MS_TEXTURE = 2;
    private const int MS_INSTANCE = 3;
    private const int MS_BIND = 4;
    private const int MS_DISPATCH = 5;
    /** @var array<string, int> nanoseconds per named part of the opaque pass (profiling only) */
    private array $opaquePartNs = ['setup' => 0, 'prepass' => 0, 'main_loop' => 0, 'meshlet_prepass' => 0, 'meshlet_opaque' => 0, 'skinned' => 0];
    /** Meshlet draws of the last frame, and how many task groups they launched (tests, profiling). */
    private int $meshletDrawCount = 0;

    /** Backend has mesh pipelines (VIO_FEATURE_MESH_SHADER); probed once. */
    public function meshShadersAvailable(): bool
    {
        return $this->meshShaderSupport ??= function_exists('vio_draw_mesh_tasks') && defined('VIO_FEATURE_MESH_SHADER')
            && vio_supports_feature($this->ctx, VIO_FEATURE_MESH_SHADER);
    }

    /** Instanced draws of the last frame that went through the mesh-shader path. */
    public function meshletDrawCount(): int
    {
        return $this->meshletDrawCount;
    }

    /** The mesh-shader path is wanted, supported and the scene uses the built-in programs. */
    private function meshletsActive(): bool
    {
        $this->meshletDrawCount = 0;
        if (!$this->settings->meshShaders || !$this->meshShadersAvailable() || $this->activeShaderId() !== 'default') {
            return false;
        }
        // Instance buffers no draw used for two seconds are released.
        if ((++$this->meshletFrame & 127) === 0) {
            // The key memo holds the bytes of its batches: dropped with the buffers, it refills in one frame.
            $this->meshletKeyMemo = [];
            foreach ($this->meshletInstances as $key => [, $used]) {
                if ($this->meshletFrame - $used > 120) {
                    unset($this->meshletInstances[$key]);
                }
            }
        }
        return true;
    }

    private int $shadowMaterialsVersion = -1;

    /**
     * The memo is cleared at every frame start; a collector also clears it when the material registry changed
     * since (a material registered between two collectors would otherwise be read from the old answers).
     */
    private function syncShadowMaterials(): void
    {
        $version = MaterialRegistry::version();
        if ($version !== $this->shadowMaterialsVersion) {
            $this->shadowMaterialsVersion = $version;
            $this->shadowMaterials?->beginFrame();
        }
    }

    /**
     * What the shadow collectors need of a material id: the material, whether it may cast a
     * shadow, whether it glows. Answered once per id and frame (PHPOLYGON_PERF_SHADOW_MEMO),
     * else looked up for every draw as before.
     *
     * @return array{0: ?Material, 1: bool, 2: bool}
     */
    private function shadowMaterialOf(string $materialId): array
    {
        $memo = $this->perfShadowMemo ? $this->shadowMaterials : null;
        $hit = $memo?->get($materialId);
        if ($hit !== null) {
            return $hit;
        }
        $material = MaterialRegistry::get($materialId);

        return ($memo ?? new Shadow\ShadowMaterialMemo())->put(
            $materialId,
            $material,
            $material !== null && $this->castsShadow($materialId),
            $material !== null && self::emitsLight($material),
        );
    }

    /**
     * Instanced opaque batches with CPU-side instance matrices and the frame's base
     * program qualify; vertex-animation textures move vertices arbitrarily, so the
     * meshlet bounds would not hold.
     */
    private function meshletEligible(DrawMeshInstanced $cmd, Material $material, string $materialId): bool
    {
        if (!$this->perfMeshletHoist) {
            return $this->meshletEligibleUncached($cmd, $material, $materialId);
        }
        // The depth prepass and the shading loop ask the same question of the same command: answered once per pass.
        $id = spl_object_id($cmd);
        $hit = $this->meshletEligibleMemo[$id] ?? null;
        if ($hit !== null) {
            if ($this->profiling) {
                $this->meshletCounts['eligible_hit']++;
            }
            return $hit;
        }

        return $this->meshletEligibleMemo[$id] = $this->meshletEligibleUncached($cmd, $material, $materialId);
    }

    private function meshletEligibleUncached(DrawMeshInstanced $cmd, Material $material, string $materialId): bool
    {
        if ($cmd->storageBuffer !== null || $material->vatTexture !== null || $material->oceanTexture !== null || $material->tessellation > 0.0 || $material->depthBias !== 0.0 || self::needsCutout($material) || ($cmd->albedoTextures !== [] && !$this->bindlessBuilt)) {
            return false;
        }
        if ($this->variantsThisFrame && !$material->grass) {
            $variant = ProcModeShaderRegistry::variantOf(ProcModeRegistry::resolve($materialId));
            if ($variant !== ProcModeShaderRegistry::BASE_VARIANT && $variant !== $this->frameBaseVariant) {
                return false;
            }
        }
        return $this->meshletMesh($cmd->meshId) !== null;
    }

    /**
     * The meshlet buffers of a registered mesh, built once per mesh version.
     *
     * @return array{version: int, count: int, radius: float, vertices: \VioBuffer, meshlets: \VioBuffer, indices: \VioBuffer, chunks: int, perDispatch: int}|null
     */
    private function meshletMesh(string $meshId): ?array
    {
        $version = MeshRegistry::version($meshId);
        $cached = $this->meshletMeshes[$meshId] ?? null;
        if ($cached !== null && ($cached === false || $cached['version'] === $version)) {
            return $cached === false ? null : $cached;
        }
        $data = MeshRegistry::get($meshId);
        if ($data === null || $data->indices === [] || $data->vertices === []) {
            $this->meshletMeshes[$meshId] = false;
            return null;
        }
        $meshlets = \PHPolygon\Geometry\MeshletBuilder::build($data);
        $radius = 0.0;
        for ($i = 0; $i < $meshlets->count; $i++) {
            $m = $meshlets->meshlet($i);
            $radius = max($radius, sqrt($m['center'][0] ** 2 + $m['center'][1] ** 2 + $m['center'][2] ** 2) + $m['radius']);
        }
        $vertices = vio_storage_buffer($this->ctx, ['data' => $meshlets->vertices]);
        $words = vio_storage_buffer($this->ctx, ['data' => $meshlets->meshlets]);
        $indices = vio_storage_buffer($this->ctx, ['data' => $meshlets->indices]);
        if (!$vertices instanceof \VioBuffer || !$words instanceof \VioBuffer || !$indices instanceof \VioBuffer) {
            $this->meshletMeshes[$meshId] = false;
            return null;
        }
        // Task groups per instance, and the instances one dispatch may carry: at most 65535 groups per axis and
        // 2^22 task groups per dispatch. Constant for the mesh, so worked out here and not per draw.
        $chunks = intdiv($meshlets->count + MeshletShaderSource::TASK_GROUP - 1, MeshletShaderSource::TASK_GROUP);
        return $this->meshletMeshes[$meshId] = [
            'version' => $version, 'count' => $meshlets->count, 'radius' => $radius,
            'vertices' => $vertices, 'meshlets' => $words, 'indices' => $indices,
            'chunks' => $chunks, 'perDispatch' => max(1, min(65535, intdiv(4194304, max(1, $chunks)))),
        ];
    }

    /**
     * The task + mesh twin of a scene program (MeshletShaderSource), with the
     * program's fragment stage - depth-only for the prepass. Null when it does not
     * compile; the program is then never tried again.
     */
    private function meshletShader(string $program, bool $depthOnly): ?\VioShader
    {
        $id = $program . '#ms' . ($depthOnly ? '#pz' : '');
        if (isset($this->shaderCache[$id])) {
            return $this->shaderCache[$id];
        }
        $src = $this->programSources[$program] ?? null;
        if ($src === null || isset($this->meshletFailed[$id])) {
            return null;
        }
        $start = hrtime(true);
        try {
            $shader = vio_shader($this->ctx, [
                // The prepass draws everything it frustum-culls: no pyramid code there.
                'task' => MeshletShaderSource::task($src[0], $depthOnly ? -1 : $this->hizUnitBuilt),
                'mesh' => MeshletShaderSource::mesh($src[0]),
                'fragment' => $depthOnly ? self::withDefine($src[1], 'PHPOLYGON_DEPTH_ONLY') : $src[1],
                'format' => $this->conventions()->shaderSourceFormat(),
            ]);
        } catch (\RuntimeException $e) {
            fwrite(STDERR, "[VioRenderer3D] meshlet path unavailable for '{$program}': {$e->getMessage()}\n");
            $shader = false;
        }
        FrameSpikeRecorder::note(FrameSpikeRecorder::NOTE_SHADER, 1, hrtime(true) - $start);
        if (!$shader instanceof \VioShader) {
            $this->meshletFailed[$id] = true;
            return null;
        }
        return $this->shaderCache[$id] = $shader;
    }

    /**
     * Draw the collected meshlet batches of $pass ('prepass' or 'opaque') with the
     * meshlet twin of the pass program, then go back to the regular one. Its
     * constants start empty, so the frame uniforms go in first. When the twin is
     * unavailable the batches take the vertex path.
     *
     * @param list<array{0: DrawMeshInstanced, 1: Material}> $draws
     */
    private function drawMeshletRun(array $draws, string $pass): void
    {
        if ($draws === []) {
            return;
        }
        $inputs = $this->sceneUniformInputs;
        if ($pass === 'opaque') {
            $this->sceneVariant = $this->frameBaseVariant;
        }
        $this->meshletMode = true;
        $bound = $this->bindPipeline($pass);
        $this->meshletMode = false;
        // A pipeline bind starts the run: nothing of the last one is known to be bound.
        $this->meshletBoundVertices = null;
        $this->meshletBoundInstances = null;
        $this->meshletAnimatedMemo = [];
        if ($inputs === null || !$bound) {
            $this->bindPipeline($pass);
            foreach ($draws as [$cmd, $material]) {
                $this->drawMeshInstancedCommand($cmd, $material);
            }
            return;
        }
        [$frameState, $hasShadowMap, $dirLights] = $inputs;
        $this->uploadFrameUniforms($frameState);
        $this->uploadShadowUniforms($hasShadowMap, $dirLights);
        if ($pass !== 'prepass') {
            $this->uploadSsaoUniforms();
            $this->uploadSdfAoUniforms();
        }
        $this->uploadSnippetInputs();
        $this->uploadMotionUniforms();
        $hiz = $this->hizUnitBuilt >= 0 && $pass === 'opaque' && $this->hizReady && $this->hizTarget !== null;
        if ($this->hizUnitBuilt >= 0 && $pass === 'opaque') {
            // The task stage always declares the pyramid: something valid is bound.
            $tex = $hiz ? vio_render_target_texture($this->hizTarget) : $this->whiteTexture;
            if ($tex !== null) {
                vio_bind_texture($this->ctx, $tex, $this->hizUnitBuilt);
            }
            vio_set_uniform($this->ctx, 'u_ms_hiz', $hiz ? [(float) $this->hizSize[0], (float) $this->hizSize[1], (float) ($this->hizSize[2] - 1), 1.0] : [1.0, 1.0, 0.0, 0.0]);
        }
        foreach ($draws as [$cmd, $material]) {
            $this->drawMeshletInstances($cmd, $material);
        }
        if ($hiz && $this->whiteTexture !== null) {
            // The pyramid is a depth target again next frame: not left bound for reading.
            vio_bind_texture($this->ctx, $this->whiteTexture, $this->hizUnitBuilt);
        }
        $this->bindPipeline($pass);
    }

    /**
     * One instanced batch as meshlets: a task group per 32 meshlets per instance.
     *
     * With PHPOLYGON_PERF_MESHLET_HOIST the draws of a run (one pipeline bind) do not repeat what the one before
     * them left in place: the textures of one material, the three buffers of one mesh and the instance buffer of
     * one batch stay bound, the bytes of a static batch are hashed once, and the animation flag of a material is
     * looked up once. Every skipped call would have set the state it finds.
     */
    private function drawMeshletInstances(DrawMeshInstanced $cmd, Material $material): void
    {
        $mesh = $this->meshletMesh($cmd->meshId);
        if ($mesh === null) {
            return;
        }
        $prof = $this->profiling;
        $hoist = $this->perfMeshletHoist;
        $t = $prof ? (int) hrtime(true) : 0;
        $this->applyMaterialShadingRate($material);
        $continuesRun = $cmd->materialId === $this->lastMaterialId;
        if (!$continuesRun) {
            $this->applyMaterialUniforms($material, $cmd->materialId);
            $this->lastMaterialId = $cmd->materialId;
        }
        if ($prof) {
            $now = (int) hrtime(true);
            $this->meshletNs[self::MS_MATERIAL] += $now - $t;
            $t = $now;
        }
        if ($hoist && $this->perfTextureSkip && $continuesRun && $this->boundTexturesFor === $material && $cmd->albedoTextures === []) {
            if ($prof) {
                $this->meshletCounts['texture_skip']++;
            }
        } else {
            $this->bindMaterialTextures($material, $cmd->albedoTextures !== []);
        }
        if (($material->cloth || $material->foliageWind) && $cmd->meshId !== $this->lastMeshId) {
            $this->bindMeshAabb($cmd->meshId);
            $this->lastMeshId = $cmd->meshId;
        }
        if ($this->lastUseInstancing !== 1) {
            vio_set_uniform($this->ctx, 'u_use_instancing', 1);
            $this->lastUseInstancing = 1;
        }
        $this->applyGbufferWrite(1);
        if ($prof) {
            $now = (int) hrtime(true);
            $this->meshletNs[self::MS_TEXTURE] += $now - $t;
            $t = $now;
        }

        [$packed, $count] = $this->resolveInstanceData($cmd->meshId, $material, $cmd);
        if (!is_string($packed)) {
            // A persistent instance buffer: the storage path hashes and uploads bytes, the command carries them.
            $packed = $cmd->packedMatrices;
        }
        if ($count <= 0 || $packed === '') {
            return;
        }
        $key = null;
        $memoKey = null;
        if ($cmd->albedoTextures !== []) {
            $packed = $this->withInstanceSlots($packed, $count, $cmd->albedoTextures, $material->albedoSrgb);
        } elseif ($hoist && $cmd->isStatic && $cmd->staticKey !== null) {
            // The same bytes as the last time (the very same string, so the compare stops at the pointer): same key.
            $memoKey = $cmd->staticKey;
            $memo = $this->meshletKeyMemo[$memoKey] ?? null;
            if ($memo !== null && $memo[0] === $packed) {
                $key = $memo[1];
                if ($prof) {
                    $this->meshletCounts['key_hit']++;
                }
            }
        }
        if ($key === null) {
            $key = strlen($packed) . ':' . hash('xxh128', $packed);
            if ($memoKey !== null) {
                $this->meshletKeyMemo[$memoKey] = [$packed, $key];
            }
            if ($prof) {
                $this->meshletCounts['key_miss']++;
            }
        }
        $entry = $this->meshletInstances[$key] ?? null;
        if ($entry === null) {
            $buffer = vio_storage_buffer($this->ctx, ['data' => $packed]);
            if (!$buffer instanceof \VioBuffer) {
                return;
            }
            $entry = [$buffer, 0];
            if ($prof) {
                $this->meshletCounts['buffer_new']++;
            }
        }
        if ($entry[1] !== $this->meshletFrame) {
            $entry[1] = $this->meshletFrame;
            $this->meshletInstances[$key] = $entry;
        }
        if ($prof) {
            $now = (int) hrtime(true);
            $this->meshletNs[self::MS_INSTANCE] += $now - $t;
            $t = $now;
        }

        if (!$hoist || $this->meshletBoundVertices !== $mesh['vertices']) {
            vio_bind_storage_buffer($this->ctx, $mesh['vertices'], 0, VIO_COMPUTE_READ);
            vio_bind_storage_buffer($this->ctx, $mesh['meshlets'], 1, VIO_COMPUTE_READ);
            vio_bind_storage_buffer($this->ctx, $mesh['indices'], 2, VIO_COMPUTE_READ);
            $this->meshletBoundVertices = $mesh['vertices'];
        } elseif ($prof) {
            $this->meshletCounts['bind_skip']++;
        }
        if (!$hoist || $this->meshletBoundInstances !== $entry[0]) {
            vio_bind_storage_buffer($this->ctx, $entry[0], 3, VIO_COMPUTE_READ);
            $this->meshletBoundInstances = $entry[0];
        }
        // Vertex animation moves vertices out of the rest-pose spheres: cull with a margin.
        $animated = $hoist ? ($this->meshletAnimatedMemo[$cmd->materialId] ??= $this->animatesVertices($material, $cmd->materialId)) : $this->animatesVertices($material, $cmd->materialId);
        $margin = $animated ? 0.5 * $mesh['radius'] : 0.0;
        $chunks = $mesh['chunks'];
        $perDispatch = $mesh['perDispatch'];
        if ($prof) {
            $now = (int) hrtime(true);
            $this->meshletNs[self::MS_BIND] += $now - $t;
            $t = $now;
        }
        for ($base = 0; $base < $count; $base += $perDispatch) {
            vio_set_uniform($this->ctx, 'u_ms_params', [(float) $mesh['count'], (float) $base, (float) $count, $margin]);
            $tn = $prof ? (int) hrtime(true) : 0;
            vio_draw_mesh_tasks($this->ctx, $chunks, min($perDispatch, $count - $base), 1);
            if ($prof) {
                $this->nativeNs += (int) hrtime(true) - $tn;
            }
        }
        if ($prof) {
            $this->meshletNs[self::MS_DISPATCH] += (int) hrtime(true) - $t;
            $this->meshletCounts['draws']++;
        }
        $this->meshletDrawCount++;
    }

    /** Whether a material moves its vertices on the GPU (the meshlet bounds then need a margin). */
    private function animatesVertices(Material $material, string $materialId): bool
    {
        return $material->grass || $material->foliageWind || $material->cloth || $material->bodyWave !== null
            || ProcModeRegistry::resolve($materialId) === 2;
    }

    /**
     * Pre-compile the storage-instance programs, e.g. behind a splash, so the
     * first GPU-simulated draw does not stall on a shader compile. False when
     * the backend has no vertex-stage storage buffers or the compile failed.
     */
    public function warmStorageInstancing(): bool
    {
        $this->warmShaders();
        return $this->ensureStorageInstancing();
    }

    /** The PHPOLYGON_MOTION twin of the storage-instance MRT program, compiled on first temporal use. */
    private function ensureStorageMotionShader(): bool
    {
        if (isset($this->shaderCache['default_storage_mrt_mv'])) {
            return true;
        }
        try {
            $vert = self::withDefine($this->meshVertexSource(true), 'PHPOLYGON_MOTION');
            $frag = $this->meshFragmentSource();
            $this->compileShader('default_storage_mrt_mv', $vert, self::withMrtDefine(self::withDefine($frag, 'PHPOLYGON_MOTION')));
        } catch (\RuntimeException $e) {
            fwrite(STDERR, "[VioRenderer3D] storage-instance motion shader unavailable: {$e->getMessage()}\n");
            return false;
        }
        return true;
    }

    /** The storage-instance programs of a shader variant, compiled at first use. */
    private function ensureStorageVariant(string $variant): bool
    {
        if ($variant === ProcModeShaderRegistry::BASE_VARIANT) {
            return true;
        }
        $id = 'default_storage@' . $variant;
        if ($this->motionThisFrame ? isset($this->shaderCache['default_storage_mrt_mv@' . $variant]) : isset($this->shaderCache[$id])) {
            return true;
        }
        try {
            $vert = $this->meshVertexSource(true);
            $frag = $this->meshFragmentSource($variant);
            $this->compileShader($id, $vert, $frag);
            if ($this->mrtSupported()) {
                $this->compileShader('default_storage_mrt@' . $variant, $vert, self::withMrtDefine($frag));
            }
            if ($this->motionThisFrame) {
                $this->compileShader(
                    'default_storage_mrt_mv@' . $variant,
                    self::withDefine($vert, 'PHPOLYGON_MOTION'),
                    self::withMrtDefine(self::withDefine($frag, 'PHPOLYGON_MOTION')),
                );
            }
        } catch (\RuntimeException $e) {
            fwrite(STDERR, "[VioRenderer3D] storage-instance programs of variant '{$variant}' unavailable: {$e->getMessage()}\n");
            return false;
        }
        return true;
    }

    private function ensureStorageInstancing(): bool
    {
        if ($this->storageInstancingReady !== null) {
            return $this->storageInstancingReady;
        }
        $this->storageInstancingReady = false;
        if (!function_exists('vio_draw_instanced_from_buffer')
            || !defined('VIO_FEATURE_VERTEX_STORAGE')
            || !vio_supports_feature($this->ctx, VIO_FEATURE_VERTEX_STORAGE)
        ) {
            return false;
        }
        try {
            $vert = $this->meshVertexSource(true);
            $frag = $this->meshFragmentSource();
            $this->compileShader('default_storage', $vert, $frag);
            if ($this->mrtSupported()) {
                $this->compileShader('default_storage_mrt', $vert, self::withMrtDefine($frag));
            }
            $this->storageInstancingReady = true;
        } catch (\RuntimeException $e) {
            fwrite(STDERR, "[VioRenderer3D] storage-buffer instancing unavailable: {$e->getMessage()}\n");
        }
        return $this->storageInstancingReady === true;
    }

    /**
     * mesh3d.vert with the instance matrix taken from a storage buffer (binding
     * 0, indexed by gl_InstanceIndex) instead of the per-instance vertex
     * attributes. Derived by text so the vertex stage stays one source; throws
     * when the anchors no longer match.
     */
    public static function storageInstancingVertexSource(string $vertexSource): string
    {
        $src = str_replace("\r\n", "\n", $vertexSource);
        $edits = [
            "#version 410 core\n" => "#version 450\n",
            "layout(location = 3) in vec4 a_instance_col0;\nlayout(location = 4) in vec4 a_instance_col1;\nlayout(location = 5) in vec4 a_instance_col2;\nlayout(location = 6) in vec4 a_instance_col3;\n"
                => "// Instance matrices from the storage buffer bound at slot 0 (vio_bind_storage_buffer).\nlayout(std430, binding = 0) readonly buffer InstanceStorage { mat4 instanceModels[]; };\n",
            "        model = mat4(a_instance_col0, a_instance_col1, a_instance_col2, a_instance_col3);\n"
                => "        model = instanceModels[gl_InstanceIndex];\n",
        ];
        foreach ($edits as $old => $new) {
            if (substr_count($src, $old) !== 1) {
                throw new \RuntimeException('mesh3d.vert.glsl changed; storageInstancingVertexSource() anchors need updating');
            }
            $src = str_replace($old, $new, $src);
        }
        return $src;
    }

    // ----------------------------------------------------------------
    // Outline pass (DrawOutline)
    // ----------------------------------------------------------------

    /** Stencil-capable backend (php-vio >= 2.12, VIO_FEATURE_STENCIL); probed once. */
    private ?bool $outlineSupported = null;

    /** True when {@see DrawOutline} commands are drawn on this backend (it has a stencil buffer). */
    public function outlineSupported(): bool
    {
        return $this->outlineSupported ??= defined('VIO_FEATURE_STENCIL')
            && defined('VIO_CMP_NOTEQUAL')
            && vio_supports_feature($this->ctx, VIO_FEATURE_STENCIL);
    }

    /**
     * Outline every DrawOutline of the frame into the bound scene target.
     *
     * Pass 1 writes each mesh into the stencil buffer; the colour stays as it
     * is because the draw blends with alpha 0. Pass 2 redraws the meshes pushed
     * outward by their pixel width where the stencil is still empty - the ring.
     * All parts are masked before any ring is drawn, so touching parts of one
     * object get a single outline without a seam between them. Depth test is
     * off in both passes: the outline stays visible behind other geometry and
     * looks the same on the forward and the MRT path (whose depth lives in the
     * MRT target, not in the scene target bound here).
     *
     * @param list<DrawOutline> $outlines
     */
    private function renderOutlinePass(array $outlines, int $viewportW, int $viewportH): void
    {
        if ($outlines === [] || !$this->outlineSupported() || !isset($this->shaderCache['outline'])) {
            return;
        }
        $view = $this->currentViewMatrix;
        $projection = $this->currentProjectionMatrix;
        if ($view === null || $projection === null) {
            return;
        }
        $hdr = $this->sceneTargetIsHdr();
        $mask = $this->outlinePipeline(true, $hdr);
        $ring = $this->outlinePipeline(false, $hdr);
        if ($mask === null || $ring === null) {
            return;
        }

        $draws = [];
        foreach ($outlines as $outline) {
            $mesh = $this->uploadMesh($outline->meshId);
            if ($mesh !== null) {
                $draws[] = [$outline, $mesh, $this->meshAabb($outline->meshId)];
            }
        }
        if ($draws === []) {
            return;
        }

        PerfProfiler::begin('render3d.submit.outline');
        try {
            vio_viewport($this->ctx, 0, 0, $viewportW, $viewportH);
            $viewArr = $view->toArray();
            $projectionArr = $projection->toArray();
            foreach ([true, false] as $isMask) {
                vio_bind_pipeline($this->ctx, $isMask ? $mask : $ring);
                vio_set_uniform($this->ctx, 'u_view', $viewArr);
                vio_set_uniform($this->ctx, 'u_projection', $projectionArr);
                vio_set_uniform($this->ctx, 'u_viewport_size', [(float) $viewportW, (float) $viewportH]);
                vio_set_uniform($this->ctx, 'u_linear_output', $hdr ? 1 : 0);
                foreach ($draws as [$outline, $mesh, $aabb]) {
                    $c = $outline->color;
                    vio_set_uniform($this->ctx, 'u_model', $outline->modelMatrix->toArray());
                    vio_set_uniform($this->ctx, 'u_mesh_local_aabb_min', $aabb['min']);
                    vio_set_uniform($this->ctx, 'u_mesh_local_aabb_max', $aabb['max']);
                    vio_set_uniform($this->ctx, 'u_outline_width_px', $isMask ? 0.0 : max(0.0, $outline->widthPx));
                    vio_set_uniform($this->ctx, 'u_outline_color', [$c->r, $c->g, $c->b, $isMask ? 0.0 : $c->a]);
                    vio_draw($this->ctx, $mesh);
                }
            }
        } finally {
            PerfProfiler::end();
            // A later scene-geometry bind must re-upload its material state.
            $this->resetDrawStateCache();
        }
        $this->gpuMark('outline');
    }

    /** Mask (stencil ALWAYS/REPLACE) or ring (stencil NOTEQUAL, no write) pipeline, cached per target format. */
    private function outlinePipeline(bool $mask, bool $hdr): ?\VioPipeline
    {
        $key = 'outline:' . ($mask ? 'mask' : 'ring') . ($hdr ? ':hdr' : '');
        if (!isset($this->pipelineCache[$key])) {
            $pipeline = $this->createPipeline([
                'shader' => $this->shaderCache['outline'],
                'depth_test' => false,
                'depth_write' => false,
                'cull_mode' => VIO_CULL_NONE,
                'blend' => VIO_BLEND_ALPHA,
                'hdr' => $hdr,
                'stencil' => $mask
                    ? ['func' => VIO_CMP_ALWAYS, 'ref' => 1, 'pass' => VIO_STENCIL_REPLACE]
                    : ['func' => VIO_CMP_NOTEQUAL, 'ref' => 1, 'write_mask' => 0],
            ]);
            if ($pipeline === false) {
                return null;
            }
            $this->pipelineCache[$key] = $pipeline;
        }
        return $this->pipelineCache[$key];
    }

    // ----------------------------------------------------------------
    // Uniform helpers
    // ----------------------------------------------------------------

    /**
     * u_time of the bound mesh program: a shader variant follows the reduced-motion
     * entry under its name, the base program (no name) keeps the engine time.
     */
    private function programTime(float $time): float
    {
        $name = explode(self::GRID_SUFFIX, explode(self::NOGRID_SUFFIX, explode(self::CUTOUT_SUFFIX, $this->sceneVariant)[0])[0])[0];
        return $name === ProcModeShaderRegistry::BASE_VARIANT || str_starts_with($name, self::PROFILE_PREFIX)
            || $name === ProcModeShaderRegistry::GRID_VARIANT || $name === ProcModeShaderRegistry::GRID_CUT_VARIANT
            || $name === ProcModeShaderRegistry::LITE_VARIANT || $name === ProcModeShaderRegistry::LITE_CUT_VARIANT
            || $name === ProcModeShaderRegistry::NOGRID_VARIANT || $name === ProcModeShaderRegistry::NOGRID_CUT_VARIANT
            ? $time
            : EffectRegistry::effectTime(EffectRegistry::get($name), $time);
    }

    /**
     * @param array{ambientColor: Color, ambientIntensity: float, dirLights: list<SetDirectionalLight>, pointLights: list<AddPointLight>, spotLights: list<AddSpotLight>, rectLights: list<AddRectLight>, fogColor: Color, fogNear: float, fogFar: float, waveEnabled: bool, waveAmplitude: float, waveFrequency: float, wavePhase: float, ftMode: \PHPolygon\Rendering\Quality\FieldtracingMode, ftIntensity: float, ftAoRadius: float} $state
     */
    private function uploadFrameUniforms(array $state, bool $mayReuse = true): void
    {
        if ($this->currentViewMatrix === null || $this->currentProjectionMatrix === null) {
            if ($this->flashDbgEnabled()) {
                fprintf(STDERR, "[flashdbg] uploadFrameUniforms SKIPPED — no view/projection matrix this frame\n");
            }
            return;
        }
        if ($mayReuse && $this->perfUniformCache && $this->programHolds('frame')) {
            $this->rebindFrameResources($state);
            if ($this->profiling) {
                PerfProfiler::record('render3d.count.frame_uniforms_reused', 0);
            }
            return;
        }
        PerfProfiler::begin('render3d.submit.frame_uniforms');
        vio_set_uniform($this->ctx, 'u_view', $this->currentViewMatrix->toArray());
        vio_set_uniform($this->ctx, 'u_projection', $this->currentProjectionMatrix->toArray());
        vio_set_uniform($this->ctx, 'u_light_falloff', $this->physicalLightFalloff ? 1.0 : 0.0);
        vio_set_uniform($this->ctx, 'u_pattern_filter', $this->patternFiltering ? 1.0 : 0.0);
        vio_set_uniform($this->ctx, 'u_grime_amount', $this->grimeAmount);
        // Linear output: when the scene target is FP16 (HDR offscreen path) the
        // mesh shader skips its inline ACES+gamma and writes unclamped linear
        // colour; the resolve pass tonemaps. Otherwise it tonemaps inline (LDR).
        // The MRT attachments are always linear: compositeMrt() tonemaps for an
        // LDR scene target.
        vio_set_uniform($this->ctx, 'u_linear_output', ($this->sceneTargetIsHdr() || $this->mrtThisFrame) ? 1 : 0);
        if ($this->mrtThisFrame) {
            // Fragment-stage copy of the view matrix for the G-buffer attachment
            // (view normal + linear view depth), and the default "writes the
            // G-buffer" — a fresh cbuffer would read 0 = opted out.
            vio_set_uniform($this->ctx, 'u_gbuffer_view', $this->currentViewMatrix->toArray());
            vio_set_uniform($this->ctx, 'u_gbuffer_write', 1);
            $this->lastGbufferWrite = 1;
        }

        if ($this->cameraPosition !== null) {
            vio_set_uniform($this->ctx, 'u_camera_pos', [
                $this->cameraPosition->x, $this->cameraPosition->y, $this->cameraPosition->z,
            ]);
        }

        $ac = $state['ambientColor'];
        $ai = $state['ambientIntensity'];
        $piScale = M_PI; // compensate Lambertian /π in Cook-Torrance BRDF
        // Raw color + scaled intensity; the shader multiplies them ONCE
        // (color × intensity). Premultiplying the color here too would apply
        // intensity and π quadratically — ambient dimming (night, storms)
        // would respond as intensity² instead of linearly.
        vio_set_uniform($this->ctx, 'u_ambient_color', [$ac->r, $ac->g, $ac->b]);
        vio_set_uniform($this->ctx, 'u_ambient_intensity', $ai * $piScale);
        if ($this->hemiSpecular > 0.0) {
            vio_set_uniform($this->ctx, 'u_hemi_specular', $this->hemiSpecular);
        }
        $this->frameAmbientLight = [$ac->r * $ai * $piScale, $ac->g * $ai * $piScale, $ac->b * $ai * $piScale];
        $skyAmbient = $this->skyAmbient;
        $sky = $this->pendingSky;
        if ($skyAmbient !== null && $sky !== null && $skyAmbient->fromCubemap && $this->skySh !== null) {
            $coef = $this->skySh->irradianceCoefficients($skyAmbient->gain);
            foreach ($coef as $i => $v) {
                vio_set_uniform($this->ctx, 'u_sky_sh' . $i, [$v[0], $v[1], $v[2]]);
            }
            vio_set_uniform($this->ctx, 'u_sky_amb_mode', 2.0);
            // The mean colour (band 0) stands in where the GI gather recovers albedo from ambient.
            $this->frameAmbientLight = [$coef[0][0] * 0.282095, $coef[0][1] * 0.282095, $coef[0][2] * 0.282095];
        } elseif ($skyAmbient !== null && $sky !== null) {
            $k = $skyAmbient->gain * $piScale;
            $b = $skyAmbient->groundBounce;
            $up = [$sky->zenithColor->r * $k, $sky->zenithColor->g * $k, $sky->zenithColor->b * $k];
            $side = [$sky->horizonColor->r * $k, $sky->horizonColor->g * $k, $sky->horizonColor->b * $k];
            $down = [$sky->groundColor->r * $k * $b, $sky->groundColor->g * $k * $b, $sky->groundColor->b * $k * $b];
            vio_set_uniform($this->ctx, 'u_sky_amb_up', $up);
            vio_set_uniform($this->ctx, 'u_sky_amb_side', $side);
            vio_set_uniform($this->ctx, 'u_sky_amb_down', $down);
            vio_set_uniform($this->ctx, 'u_sky_amb_mode', 1.0);
            // The GI gather recovers albedo from ambient / this: the mean of the three is the best single colour.
            $this->frameAmbientLight = [($up[0] + $side[0] + $down[0]) / 3.0, ($up[1] + $side[1] + $down[1]) / 3.0, ($up[2] + $side[2] + $down[2]) / 3.0];
        } else {
            vio_set_uniform($this->ctx, 'u_sky_amb_mode', 0.0);
        }

        $dirCount = min(count($state['dirLights']), 4);

        // Flash-hunt diagnostic (PHPOLYGON_FLASH_DEBUG=1): these per-frame
        // values should only ever drift slowly. A step change in ONE frame is
        // exactly the kind of glitch that reads as a dark/bright flash, so log
        // old -> new whenever something jumps.
        if ($this->flashDbgEnabled()) {
            $d0 = $state['dirLights'][0] ?? null;
            $sig = [
                'dirCount'  => $dirCount,
                'intensity' => $d0->intensity ?? -1.0,
                'dirY'      => $d0?->direction->y ?? 0.0,
                'ambient'   => $ai,
                'cloudCov'  => $this->pendingSky->cloudCover ?? -1.0,
            ];
            $p = $this->flashDbgPrev;
            if ($p !== []) {
                $jumps = [];
                if ($sig['dirCount'] !== $p['dirCount'])                  $jumps[] = sprintf('dirCount %d->%d', $p['dirCount'], $sig['dirCount']);
                if (abs($sig['intensity'] - $p['intensity']) > 0.25)      $jumps[] = sprintf('sunIntensity %.3f->%.3f', $p['intensity'], $sig['intensity']);
                if (abs($sig['dirY'] - $p['dirY']) > 0.05)                $jumps[] = sprintf('sunDirY %.3f->%.3f', $p['dirY'], $sig['dirY']);
                if (abs($sig['ambient'] - $p['ambient']) > 0.05)          $jumps[] = sprintf('ambient %.3f->%.3f', $p['ambient'], $sig['ambient']);
                if (abs($sig['cloudCov'] - $p['cloudCov']) > 0.05)        $jumps[] = sprintf('cloudCover %.3f->%.3f', $p['cloudCov'], $sig['cloudCov']);
                if ($jumps !== []) {
                    fprintf(STDERR, "[flashdbg] %s  frame-uniform jump: %s\n", date('H:i:s'), implode(', ', $jumps));
                }
            }
            $this->flashDbgPrev = $sig;
        }

        vio_set_uniform($this->ctx, 'u_dir_light_count', $dirCount);
        $this->frameSunDirection = $dirCount > 0 ? $state['dirLights'][0]->direction->mul(-1.0) : null;
        for ($i = 0; $i < $dirCount; $i++) {
            $dl = $state['dirLights'][$i];
            vio_set_uniform($this->ctx, "u_dir_lights[{$i}].direction", [$dl->direction->x, $dl->direction->y, $dl->direction->z]);
            vio_set_uniform($this->ctx, "u_dir_lights[{$i}].color", [$dl->color->r, $dl->color->g, $dl->color->b]);
            vio_set_uniform($this->ctx, "u_dir_lights[{$i}].intensity", $dl->intensity * $piScale);
        }
        // Only the primary light scatters in the volumetric fog; uploaded as a dim
        // so an unset uniform (0) means full scattering.
        $volumetricScale = $dirCount > 0 ? $state['dirLights'][0]->volumetricScale : 1.0;
        vio_set_uniform($this->ctx, 'u_volumetric_light_dim', 1.0 - max(0.0, min(1.0, $volumetricScale)));

        // The shader supports 8 point lights, but a scene can register many more
        // (street lamps, props, the cargo-plane interior, …). Upload the 8
        // NEAREST to the camera so close lights — e.g. the plane the player is
        // riding during the intro — always win instead of being dropped by
        // command order.
        PerfProfiler::begin('render3d.submit.light_prep');
        $pointLights = $this->nearestPointLights($state['pointLights']);
        if ($this->lightGridSupported()) {
            $this->uploadLightGrid($pointLights, $piScale);
        }
        PerfProfiler::end();
        $ptCount = min(count($pointLights), 8);
        vio_set_uniform($this->ctx, 'u_point_light_count', $ptCount);
        // The same lamps for the halos the sky pass draws (next frame's sky).
        $this->skyHaloLights = [];
        for ($i = 0; $i < $ptCount; $i++) {
            $hl = $pointLights[$i];
            $this->skyHaloLights[] = [$hl->position->x, $hl->position->y, $hl->position->z, $hl->radius];
            $this->skyHaloLights[] = [$hl->color->r * $hl->intensity * $piScale, $hl->color->g * $hl->intensity * $piScale, $hl->color->b * $hl->intensity * $piScale, 0.0];
        }
        for ($i = 0; $i < $ptCount; $i++) {
            $pl = $pointLights[$i];
            vio_set_uniform($this->ctx, "u_point_lights[{$i}].position", [$pl->position->x, $pl->position->y, $pl->position->z]);
            vio_set_uniform($this->ctx, "u_point_lights[{$i}].color", [$pl->color->r, $pl->color->g, $pl->color->b]);
            vio_set_uniform($this->ctx, "u_point_lights[{$i}].intensity", $pl->intensity * $piScale);
            vio_set_uniform($this->ctx, "u_point_lights[{$i}].radius", $pl->radius);
        }

        $spotCount = min(count($state['spotLights']), 4);
        vio_set_uniform($this->ctx, 'u_spot_light_count', $spotCount);
        for ($i = 0; $i < $spotCount; $i++) {
            $sl = $state['spotLights'][$i];
            vio_set_uniform($this->ctx, "u_spot_lights[{$i}].position", [$sl->position->x, $sl->position->y, $sl->position->z]);
            vio_set_uniform($this->ctx, "u_spot_lights[{$i}].direction", [$sl->direction->x, $sl->direction->y, $sl->direction->z]);
            vio_set_uniform($this->ctx, "u_spot_lights[{$i}].color", [$sl->color->r, $sl->color->g, $sl->color->b]);
            vio_set_uniform($this->ctx, "u_spot_lights[{$i}].intensity", $sl->intensity * $piScale);
            vio_set_uniform($this->ctx, "u_spot_lights[{$i}].range", $sl->range);
            vio_set_uniform($this->ctx, "u_spot_lights[{$i}].angle", $sl->angle);
            vio_set_uniform($this->ctx, "u_spot_lights[{$i}].penumbra", $sl->penumbra);
        }

        // Rectangular area lights (mesh3d: exact form factor + representative point).
        $rects = $state['rectLights'];
        $rectCount = min(count($rects), 4);
        vio_set_uniform($this->ctx, 'u_rect_light_count', $rectCount);
        vio_set_uniform($this->ctx, 'u_season_grade', $this->seasonGrade);
        vio_set_uniform($this->ctx, 'u_sandstorm', $this->sandstorm);
        vio_set_uniform($this->ctx, 'u_sandstorm_wind', $this->sandstormWind);
        for ($i = 0; $i < $rectCount; $i++) {
            $rl = $rects[$i];
            vio_set_uniform($this->ctx, "u_rect_lights[{$i}].center", [$rl->center->x, $rl->center->y, $rl->center->z]);
            vio_set_uniform($this->ctx, "u_rect_lights[{$i}].axisX", [$rl->axisX->x, $rl->axisX->y, $rl->axisX->z]);
            vio_set_uniform($this->ctx, "u_rect_lights[{$i}].axisY", [$rl->axisY->x, $rl->axisY->y, $rl->axisY->z]);
            $ri = $rl->intensity * $piScale;
            vio_set_uniform($this->ctx, "u_rect_lights[{$i}].color", [$rl->color->r * $ri, $rl->color->g * $ri, $rl->color->b * $ri]);
            vio_set_uniform($this->ctx, "u_rect_lights[{$i}].range", $rl->range);
        }

        $fc = $state['fogColor'];
        vio_set_uniform($this->ctx, 'u_fog_color', [$fc->r, $fc->g, $fc->b]);
        vio_set_uniform($this->ctx, 'u_fog_near', $state['fogNear']);
        vio_set_uniform($this->ctx, 'u_fog_far', $state['fogFar']);

        // Both stages animate with the same time; the fragment stage reads it under its
        // own name (mesh3d.frag: a name declared in both stages reaches only the vertex
        // stage on D3D11 / D3D12 / Vulkan / Metal).
        $time = $this->programTime($this->globalTime);
        vio_set_uniform($this->ctx, 'u_time', $time);
        vio_set_uniform($this->ctx, 'u_frag_time', $time);
        $this->uploadInstanceMotion();
        // Wind for fragment looks (lawn waves, shader plan 6.1): xz direction, intensity.
        vio_set_uniform($this->ctx, 'u_frag_wind', $this->fragWind());
        vio_set_uniform($this->ctx, 'u_ao_strength', $this->settings->ambientOcclusion->strength());

        // Fieldtracing (SDF GI) — float mode (int-in-UBO is unreliable across
        // SPIRV-Cross targets). Off => 0.0 => strict no-op in the mesh shader.
        vio_set_uniform($this->ctx, 'u_ft_mode', (float) $this->fieldtracingModeCode($state['ftMode']));
        vio_set_uniform($this->ctx, 'u_ft_intensity', $state['ftIntensity']);
        vio_set_uniform($this->ctx, 'u_ft_ao', $state['ftAoRadius']);

        // Baked irradiance probe field (ProbesOnly+ tiers): bind the 3D texture
        // and its world transform so the mesh shader reconstructs directional
        // ambient GI from the SH-L1 coeffs instead of the flat hemisphere. Gated
        // on the tier being enabled AND a field being uploaded; otherwise the
        // shader's u_probe_enabled=0 path falls back to the analytic hemisphere.
        $probeOn = $state['ftMode'] !== Quality\FieldtracingMode::Off
            && $this->probeTex !== null
            && $this->probeOrigin !== null && $this->probeSize !== null;
        if ($probeOn) {
            vio_bind_texture($this->ctx, $this->probeTex, self::PROBE_SLOT);
            vio_set_uniform($this->ctx, 'u_probe_origin', [$this->probeOrigin->x, $this->probeOrigin->y, $this->probeOrigin->z]);
            vio_set_uniform($this->ctx, 'u_probe_size', [$this->probeSize->x, $this->probeSize->y, $this->probeSize->z]);
            vio_set_uniform($this->ctx, 'u_probe_range', $this->probeRange);
        }
        // sampler3D units are assigned unconditionally for the same reason as
        // u_environment_map below (GL unit-0 type aliasing kills the draw).
        vio_set_uniform($this->ctx, 'u_probe_field', self::PROBE_SLOT);
        vio_set_uniform($this->ctx, 'u_probe_enabled', $probeOn ? 1.0 : 0.0);

        // Reflection probe cubemap: bind the baked environment so water mirrors it.
        // Cached by source identity in loadCubemap; u_has_environment_map=0 falls
        // back to the sky-tint reflection. (Bind is name-mapped to the sampler's
        // HLSL register by vio, so the logical unit here is arbitrary.)
        $envCube = $this->loadCubemap(self::ENV_CUBEMAP_ID) ?? $this->envCubemap?->cubemap();
        if ($envCube !== null) {
            vio_bind_cubemap($this->ctx, $envCube, self::ENV_CUBEMAP_SLOT);
        }
        // Always point the sampler at its own unit, bound or not: a samplerCube
        // left at the GLSL default (unit 0) aliases the sampler2D albedo unit and
        // OpenGL rejects the whole draw (INVALID_OPERATION) — nothing renders.
        vio_set_uniform($this->ctx, 'u_environment_map', self::ENV_CUBEMAP_SLOT);
        vio_set_uniform($this->ctx, 'u_has_environment_map', $envCube !== null ? 1 : 0);
        // Last mip level of the bound cube (0 for un-mipped baked probes) so the
        // shader can map roughness → LOD with textureLod().
        vio_set_uniform($this->ctx, 'u_env_mip_max',
            ($envCube !== null && $this->envCubemap !== null && $envCube === $this->envCubemap->cubemap())
                ? VioEnvironmentCubemap::mipMax() : 0.0);

        // Cloud-shadow uniforms: the mesh samples the SAME cloud density field
        // toward the sun (sky_clouds.frag mirror) so the volumetric clouds cast
        // moving shadow patches on the world. cover 0 → cloudShadow() no-ops.
        // The cloudShadows graphics setting gates ONLY this mesh-side path —
        // the sky pass keeps its clouds; they just stop dimming the world.
        $sky = $this->pendingSky;
        if ($sky !== null && $this->settings->cloudShadows) {
            $wd = $sky->cloudWindDirection;
            $wl = sqrt($wd->x * $wd->x + $wd->z * $wd->z);
            vio_set_uniform($this->ctx, 'u_cloud_cover', $sky->cloudCover);
            vio_set_uniform($this->ctx, 'u_cloud_altitude', $sky->cloudAltitude);
            vio_set_uniform($this->ctx, 'u_cloud_density', $sky->cloudDensity);
            vio_set_uniform($this->ctx, 'u_cloud_wind_dir',
                [$wl > 1e-6 ? $wd->x / $wl : 1.0, $wl > 1e-6 ? $wd->z / $wl : 0.0]);
            // Same drift as the sky cloud pass so shadow patches track the clouds.
            vio_set_uniform($this->ctx, 'u_cloud_offset', $sky->cloudDrift());
        } else {
            vio_set_uniform($this->ctx, 'u_cloud_cover', 0.0);
        }
        $this->bindCloudShadowMap();

        // Color grading + vignette per-frame.
        $grade = $this->settings->colorGrading->params();
        vio_set_uniform($this->ctx, 'u_grade_lift',        $grade['lift']);
        vio_set_uniform($this->ctx, 'u_grade_gamma',       $grade['gamma']);
        vio_set_uniform($this->ctx, 'u_grade_gain',        $grade['gain']);
        vio_set_uniform($this->ctx, 'u_grade_saturation', $grade['saturation']);
        vio_set_uniform($this->ctx, 'u_vignette_intensity', $this->settings->vignetteIntensity);
        vio_set_uniform($this->ctx, 'u_micro_shadow', $this->settings->microShadows ? 1.0 : 0.0);
        // With the froxel volume this frame the per-pixel march steps aside (no double fog).
        vio_set_uniform($this->ctx, 'u_volumetric_fog', $this->settings->volumetricFog && !$this->froxelThisFrame ? 1 : 0);
        vio_set_uniform($this->ctx, 'u_ssr_intensity', $this->settings->ssr->intensity());
        // Hand-off gate: when the real ray-marched SSR pass owns reflections this
        // frame, suppress the forward wetness surrogate so they don't double-apply
        // (the pass composites the reflection into the HDR buffer afterwards).
        vio_set_uniform($this->ctx, 'u_ssr_enabled', $this->ssrEnabledThisFrame() ? 1 : 0);
        vio_set_uniform($this->ctx, 'u_viewport_size',
            [(float)$this->backbufferWidth, (float)$this->backbufferHeight]);

        // The sky and horizon colours of the reflection fallback: the game's SetSkyColors (sticky, like SetSky), else the
        // fixed day values this renderer always used.
        $skyColors = $this->skyColors;
        vio_set_uniform($this->ctx, 'u_sky_color', $skyColors !== null ? [$skyColors->skyColor->r, $skyColors->skyColor->g, $skyColors->skyColor->b] : [0.55, 0.70, 0.85]);
        vio_set_uniform($this->ctx, 'u_horizon_color', $skyColors !== null ? [$skyColors->horizonColor->r, $skyColors->horizonColor->g, $skyColors->horizonColor->b] : [0.85, 0.88, 0.92]);
        vio_set_uniform($this->ctx, 'u_snow_cover', $this->snowCover);
        vio_set_uniform($this->ctx, 'u_rain_wetness', $this->rainWetness);
        vio_set_uniform($this->ctx, 'u_rain_dry_below', $this->rainDryBelow);
        vio_set_uniform($this->ctx, 'u_rain_walls', $this->rainWalls);
        vio_set_uniform($this->ctx, 'u_vertex_anim', 0); // enabled per-material in applyMaterial
        vio_set_uniform($this->ctx, 'u_wave_amplitude', $state['waveAmplitude']);
        vio_set_uniform($this->ctx, 'u_wave_frequency', $state['waveFrequency']);
        vio_set_uniform($this->ctx, 'u_wave_phase', $state['wavePhase']);

        // Cloth + wind defaults. SetWind during command dispatch
        // overrides; cloth=0 keeps the per-vertex sway off until a
        // Material with cloth=true binds via applyMaterial.
        vio_set_uniform($this->ctx, 'u_cloth', 0);
        vio_set_uniform($this->ctx, 'u_wind_direction', [
            $this->windDirection[0], $this->windDirection[1], $this->windDirection[2],
        ]);
        vio_set_uniform($this->ctx, 'u_wind_intensity', $this->windIntensity);
        vio_set_uniform($this->ctx, 'u_foliage_motion', $this->foliageMotion);
        vio_set_uniform($this->ctx, 'u_foliage_fade', $this->foliageFade);
        $this->uploadGrassFrameUniforms();
        vio_set_uniform($this->ctx, 'u_mesh_local_aabb_min', [0.0, 0.0, 0.0]);
        vio_set_uniform($this->ctx, 'u_mesh_local_aabb_max', [0.0, 0.0, 0.0]);
        $this->markProgram('frame');
        PerfProfiler::end();
    }

    /**
     * The rest of {@see uploadFrameUniforms()} for a program that already holds this
     * view's values: the context's texture and buffer binds, and the few uniforms a draw
     * overwrites (their defaults come back, as after a full upload).
     *
     * @param array{ambientColor: Color, ambientIntensity: float, dirLights: list<SetDirectionalLight>, pointLights: list<AddPointLight>, spotLights: list<AddSpotLight>, rectLights: list<AddRectLight>, fogColor: Color, fogNear: float, fogFar: float, waveEnabled: bool, waveAmplitude: float, waveFrequency: float, wavePhase: float, ftMode: \PHPolygon\Rendering\Quality\FieldtracingMode, ftIntensity: float, ftAoRadius: float} $state
     */
    private function rebindFrameResources(array $state): void
    {
        $defaults = [
            'u_vertex_anim' => 0,
            'u_cloth' => 0,
            'u_mesh_local_aabb_min' => [0.0, 0.0, 0.0],
            'u_mesh_local_aabb_max' => [0.0, 0.0, 0.0],
        ];
        if ($this->mrtThisFrame) {
            $defaults['u_gbuffer_write'] = 1;
            $this->lastGbufferWrite = 1;
        }
        $this->setUniforms($defaults);

        if ($this->lightGridSupported()) {
            $this->rebindLightGrid(count($state['pointLights']));
        }
        if ($state['ftMode'] !== Quality\FieldtracingMode::Off
            && $this->probeTex !== null && $this->probeOrigin !== null && $this->probeSize !== null) {
            vio_bind_texture($this->ctx, $this->probeTex, self::PROBE_SLOT);
        }
        $envCube = $this->loadCubemap(self::ENV_CUBEMAP_ID) ?? $this->envCubemap?->cubemap();
        if ($envCube !== null) {
            vio_bind_cubemap($this->ctx, $envCube, self::ENV_CUBEMAP_SLOT);
        }
        $this->bindCloudShadowMap(false);
    }

    /**
     * The point lights in the order the shader's eight uniform slots take them: nearest to
     * the camera first (the command order when they all fit). Sorted once per view.
     *
     * @param list<AddPointLight> $pointLights
     * @return list<AddPointLight>
     */
    private function nearestPointLights(array $pointLights): array
    {
        if (count($pointLights) <= 8 || $this->currentViewMatrix === null) {
            return $pointLights;
        }
        if ($this->perfUniformCache && $this->sortedPointLights !== null && $this->sortedPointLights[0] === $this->uniformEpoch) {
            return $this->sortedPointLights[1];
        }
        $cam = $this->currentViewMatrix->inverse()->getTranslation();
        $cx = $cam->x;
        $cy = $cam->y;
        $cz = $cam->z;
        usort($pointLights, static function (AddPointLight $a, AddPointLight $b) use ($cx, $cy, $cz): int {
            $da = ($a->position->x - $cx) ** 2 + ($a->position->y - $cy) ** 2 + ($a->position->z - $cz) ** 2;
            $db = ($b->position->x - $cx) ** 2 + ($b->position->y - $cy) ** 2 + ($b->position->z - $cz) ** 2;
            return $da <=> $db;
        });
        $this->sortedPointLights = [$this->uniformEpoch, $pointLights];

        return $pointLights;
    }

    /** Frame-global grass state (SetGrass): distance bands and benders. */
    /**
     * Snippet uniforms and samplers on the bound mesh program. A declared sampler is
     * always bound, white without a texture: an unbound one reads an empty SRV on D3D12.
     */
    private function uploadSnippetInputs(): void
    {
        // The scene copies change during the frame: always handed over.
        if (ProcModeShaderRegistry::sceneDepthRequired()) {
            $this->uploadSceneDepthInputs();
        }
        if (self::sceneColorAvailable()) {
            $this->uploadSceneColorInputs();
        }
        $uniforms = !($this->perfProgramCache && $this->programHolds('snippet'));
        if ($uniforms && $this->snippetParameters !== []) {
            $this->setUniforms($this->snippetParameters);
        }
        foreach (ProcModeShaderRegistry::samplers() as $name => $slot) {
            $id = $this->snippetTextures[$name] ?? null;
            if ($name === PlanarReflection::SAMPLER) {
                $this->bindPlanarReflection($slot, $uniforms);
                continue;
            }
            if ($name === Reflection\PlanarMirrors::SAMPLER) {
                $this->bindPlanarMirror($slot, $uniforms);
                continue;
            }
            if (ProcModeShaderRegistry::isCubeSampler($name)) {
                $this->bindSnippetCubemap($name, $slot, $id, $uniforms);
                continue;
            }
            $texture = $id !== null ? $this->resolveTexture($id) : null;
            if ($texture === null) {
                $this->ensureWhiteTexture();
                $texture = $this->whiteTexture;
            }
            // Name first: php-vio resolves the slot through the bound program's
            // sampler map, which knows a unit once the uniform was set.
            if ($texture !== null) {
                if ($uniforms) {
                    vio_set_uniform($this->ctx, $name, $slot);
                }
                vio_bind_texture($this->ctx, $texture, $slot);
            }
        }
        $this->markProgram('snippet');
    }

    /**
     * The depth copy on the bound mesh program. Before the copy exists, and in the
     * opaque pass, the slot holds white: last frame's copy may be the target of this
     * frame's, and a texture cannot be sampled while it is being written.
     */
    private function uploadSceneDepthInputs(): void
    {
        $texture = $this->sceneDepthCopied && $this->sceneDepthCopy !== null
            ? vio_render_target_texture($this->sceneDepthCopy)
            : null;
        if ($texture === null) {
            $this->ensureWhiteTexture();
            $texture = $this->whiteTexture;
        }
        if ($texture !== null) {
            vio_set_uniform($this->ctx, 'u_scene_depth', self::SCENE_DEPTH_SLOT);
            vio_bind_texture($this->ctx, $texture, self::SCENE_DEPTH_SLOT);
        }
        vio_set_uniform($this->ctx, 'u_scene_depth_ready', $this->sceneDepthCopied ? 1.0 : 0.0);
        $view = $this->currentViewMatrix?->toArray();
        if ($view !== null) {
            vio_set_uniform($this->ctx, 'u_scene_view_z', [$view[2], $view[6], $view[10], $view[14]]);
        }
    }

    /**
     * Remember where the benders walked: a point whenever one moved a third of its
     * radius from its last footprint; points older than GRASS_TRAIL_SECONDS go.
     */
    private function recordGrassTrail(): void
    {
        $now = $this->globalTime;
        $this->grassTrail = array_values(array_filter($this->grassTrail, static fn (array $p): bool => $now - $p[3] < self::GRASS_TRAIL_SECONDS && $now >= $p[3]));
        foreach ($this->grassPush as $b) {
            if ($b[3] <= 0.0) {
                continue;
            }
            $near = false;
            foreach ($this->grassTrail as $p) {
                if (($p[0] - $b[0]) ** 2 + ($p[1] - $b[2]) ** 2 < ($b[3] * 0.35) ** 2) {
                    $near = true;
                    break;
                }
            }
            if (!$near) {
                $this->grassTrail[] = [$b[0], $b[2], $b[3], $now];
            }
        }
        if (count($this->grassTrail) > self::GRASS_TRAIL_POINTS) {
            $this->grassTrail = array_slice($this->grassTrail, -self::GRASS_TRAIL_POINTS);
        }
    }

    private function uploadGrassFrameUniforms(): void
    {
        for ($i = 0; $i < self::GRASS_TRAIL_POINTS; $i++) {
            $p = $this->grassTrail[$i] ?? null;
            $w = 0.0;
            if ($p !== null) {
                $strength = 1.0 - ($this->globalTime - $p[3]) / self::GRASS_TRAIL_SECONDS;
                $w = $strength > 0.0 ? floor(min($p[2], 9.0) * 100.0) + min($strength, 1.0) * 0.99 : 0.0;
            }
            vio_set_uniform($this->ctx, "u_grass_trail[{$i}]", $p !== null ? [$p[0], $p[1], 0.0, $w] : [0.0, 0.0, 0.0, 0.0]);
        }
        vio_set_uniform($this->ctx, 'u_grass_range', $this->grassRange);
        vio_set_uniform($this->ctx, 'u_grass_far_fade', [$this->grassRange[0], $this->grassRange[1]]);
        foreach ($this->grassPush as $i => $slot) {
            vio_set_uniform($this->ctx, "u_grass_push[{$i}]", $slot);
        }
    }

    private function extractCameraPosition(Mat4 $viewMatrix): Vec3
    {
        $inv = $viewMatrix->inverse();
        $m = $inv->toArray();
        return new Vec3($m[12], $m[13], $m[14]);
    }

    /** @return float[] 9-float flat mat3 */
    private function computeNormalMatrix(Mat4 $model): array
    {
        $inv = $model->inverse();
        $m = $inv->toArray();
        // u_normal_matrix is a GLSL mat3, uploaded column-major on every backend (php-vio
        // packs it as std140 columns for HLSL / MSL too). Its columns are those of
        // transpose(inverse(model)), i.e. the ROWS of inverse(model): Mat4::toArray() is
        // column-major, so row r of the inverse is m[r], m[4 + r], m[8 + r]. Sending the
        // columns of the inverse instead turned normals of a rotated single draw the
        // other way round (a box turned 90 degrees showed its lit face black; instanced
        // draws, which compute transpose(inverse(model)) in the shader, were right).
        return [
            $m[0], $m[4], $m[8],
            $m[1], $m[5], $m[9],
            $m[2], $m[6], $m[10],
        ];
    }

    private static function lookAt(Vec3 $eye, Vec3 $target, Vec3 $up): Mat4
    {
        $f = $target->sub($eye)->normalize();
        $s = $f->cross($up)->normalize();
        $u = $s->cross($f);

        return new Mat4([
            $s->x, $u->x, -$f->x, 0.0,
            $s->y, $u->y, -$f->y, 0.0,
            $s->z, $u->z, -$f->z, 0.0,
            -$s->dot($eye), -$u->dot($eye), $f->dot($eye), 1.0,
        ]);
    }
}

