<?php

declare(strict_types=1);

namespace PHPolygon\Rendering;

use PHPolygon\Rendering\Accessibility\AccessibilitySettings;
use PHPolygon\Rendering\Quality\AntiAliasing;
use PHPolygon\Rendering\Quality\ColorGradingPreset;
use PHPolygon\Rendering\Quality\FieldtracingMode;
use PHPolygon\Rendering\Quality\MeshLodTier;
use PHPolygon\Rendering\Quality\QualityMode;
use PHPolygon\Rendering\Quality\ScreenSpaceAO;
use PHPolygon\Rendering\Quality\ScreenSpaceReflections;
use PHPolygon\Rendering\Quality\ShaderQuality;
use PHPolygon\Rendering\Quality\ShadowCascades;
use PHPolygon\Rendering\Quality\ShadowQuality;
use PHPolygon\Rendering\Quality\ShadingRate;
use PHPolygon\Rendering\Quality\GrassQuality;
use PHPolygon\Rendering\Quality\SurfaceRelief;
use PHPolygon\Rendering\Quality\GraphicsCapabilities;
use PHPolygon\Rendering\Quality\TextureQuality;
use PHPolygon\Rendering\Quality\UpscaleQuality;
use PHPolygon\Rendering\Quality\Upscaler;

/**
 * Immutable graphics-settings value object.
 *
 * Defaults reproduce the engine's pre-existing rendering behaviour 1:1, so
 * shipping games that have no graphics.json on disk render identically to
 * before this system was introduced. All updates produce a new instance via
 * the with() helper - never mutate fields directly.
 *
 * JSON serialisation is hand-written here (and not driven by Component
 * attributes) because GraphicsSettings is not a Component - it is a player
 * settings record persisted alongside save games.
 */
final class GraphicsSettings
{
    /** Lowest render scale without a temporal upscaler (and the slider minimum). */
    public const RENDER_SCALE_MIN = 0.5;
    /** Lowest render scale a temporal upscaler may reconstruct from (~1/3, Ultra Performance). */
    public const TEMPORAL_RENDER_SCALE_MIN = 0.33;
    public const RENDER_SCALE_MAX = 2.0;

    public function __construct(
        public readonly QualityMode $mode = QualityMode::Manual,
        public readonly float $targetFps = 60.0,
        public readonly float $renderScale = 1.0,
        public readonly ShadowQuality $shadowQuality = ShadowQuality::Medium,
        public readonly float $shadowDistance = 50.0,
        public readonly float $viewDistance = 200.0,
        public readonly AntiAliasing $antiAliasing = AntiAliasing::Fxaa,
        public readonly int $anisotropy = 4,
        public readonly bool $vsync = true,
        public readonly int $fpsCap = 0,
        public readonly TextureQuality $textureQuality = TextureQuality::Full,
        public readonly ShaderQuality $shaderQuality = ShaderQuality::Full,
        public readonly bool $cloudShadows = true,
        public readonly bool $bloom = true,
        /**
         * Depth prepass (shader plan 9.1): opaque surfaces first write depth only, the
         * full shading then runs once per pixel. Saves GPU time where much overlaps,
         * costs a second CPU submission of the opaque draws.
         */
        public readonly bool $depthPrepass = false,
        /** Foveated shading (shader plan 9.1): coarser at the screen edges (VRS Tier 2). */
        public readonly bool $foveatedShading = false,
        /** Sky cloud cache (shader plan 9.1): raymarched clouds into a cube twice a second. */
        public readonly bool $skyCloudCache = false,
        /** Temporal SSAO (shader plan 9.1): rotating noise accumulated while the camera holds still. */
        public readonly bool $temporalSsao = false,
        /** Ray-traced sun shadows (shader plan 10.1, VIO_FEATURE_RAY_QUERY). */
        public readonly bool $rayTracedShadows = false,
        /** Ray-traced reflections on smooth surfaces (shader plan 10.1, VIO_FEATURE_RAY_QUERY). */
        public readonly bool $rayTracedReflections = false,
        /** Ray-traced update of the irradiance probe field (shader plan 10.1, VIO_FEATURE_RAY_QUERY). */
        public readonly bool $rayTracedProbes = false,
        /** Ray-traced one-bounce diffuse light per pixel (shader plan 10.2, VIO_FEATURE_RAY_QUERY). */
        public readonly bool $rayTracedGi = false,
        /** Screen-space radiosity (shader plan 10.2): one bounce of the direct light between neighbouring pixels; MRT path. */
        public readonly bool $screenSpaceGi = false,
        /** Mesh-shader path (shader plan 10.1, VIO_FEATURE_MESH_SHADER): instanced opaque batches as frustum-culled meshlets. */
        public readonly bool $meshShaders = false,
        /** Bindless materials (shader plan 10.1, VIO_FEATURE_BINDLESS): albedo from the texture table, per-instance textures in one draw. */
        public readonly bool $bindlessMaterials = false,
        /** Hi-Z occlusion culling (shader plan 9.1): the mesh-shader path skips meshlets the depth prepass hides; needs $meshShaders and $depthPrepass. */
        public readonly bool $occlusionCulling = false,
        public readonly bool $hdr = true,
        /**
         * Low input latency: cap the CPU at ONE frame ahead of presentation
         * (php-vio 'frame_latency' => 1, a waitable swapchain on D3D11 / D3D12)
         * instead of DXGI's default queue of three. Costs a little throughput
         * when the GPU is the bottleneck; applied when the window is created,
         * so a change takes effect on the next start.
         */
        public readonly bool $lowLatency = false,
        /**
         * Variable rate shading for the 3D scene pass (php-vio >= 2.19,
         * VIO_FEATURE_SHADING_RATE): Half shades 2x2 pixel blocks once, Quarter
         * 4x4 - the cheapest performance tier since geometry, depth and the
         * resolution stay untouched. UI and post-processing run at full rate;
         * backends without the feature ignore it.
         */
        public readonly ShadingRate $shadingRate = ShadingRate::Full,
        /**
         * HDR10 display output (php-vio 'hdr_output', D3D11 / D3D12): a 10-bit
         * ST 2084 backbuffer when the display is in HDR mode; the resolve
         * shaders then PQ-encode the tonemapped image with hdrPaperWhite nits
         * as display white. Applied at window creation. Independent of $hdr
         * (the FP16 scene target), which stays the source of the highlights.
         */
        public readonly bool $hdrOutput = false,
        public readonly float $hdrPaperWhite = 200.0,
        public readonly bool $fog = true,
        public readonly MeshLodTier $meshLod = MeshLodTier::High,
        public readonly ScreenSpaceAO $ambientOcclusion = ScreenSpaceAO::Medium,
        public readonly ColorGradingPreset $colorGrading = ColorGradingPreset::Neutral,
        public readonly float $vignetteIntensity = 0.0,
        public readonly bool $volumetricFog = false,
        public readonly ScreenSpaceReflections $ssr = ScreenSpaceReflections::Off,
        public readonly FieldtracingMode $fieldtracing = FieldtracingMode::Off,
        /**
         * Relief of materials with a procedural normal pattern (Material::$cavity
         * and $parallaxDepth): Parallax applies both, Cavity only darkens the
         * recesses, Off renders the flat pattern. Materials without relief values
         * render the same in every tier.
         */
        public readonly SurfaceRelief $surfaceRelief = SurfaceRelief::Parallax,
        /**
         * Upscaler for render scales below 1: Off stretches bilinearly, Fsr1 runs
         * AMD FidelityFX Super Resolution 1 (edge-adaptive upscale + contrast-
         * adaptive sharpening). No effect at render scale 1 and on renderers that
         * do not implement it (see GraphicsCapabilities).
         */
        public readonly Upscaler $upscaler = Upscaler::Off,
        /** Sharpening of the FSR upscaler: 0 = soft, 1 = strongest. */
        public readonly float $upscaleSharpness = 0.9,
        /**
         * Render-scale preset of the upscaler. Custom (the default) keeps
         * $renderScale in charge; any other preset overrides it while an
         * upscaler is selected - see effectiveRenderScale().
         */
        public readonly UpscaleQuality $upscaleQuality = UpscaleQuality::Custom,
        /**
         * Grass blades near the camera (GrassSystem): Off leaves the ground
         * material alone; Low..Ultra are stylised blades with more density and
         * reach per level; Realistic draws many thin folded blades with light
         * transmission. Every level is a GrassDetail parameter set.
         */
        public readonly GrassQuality $grassQuality = GrassQuality::Medium,
        /**
         * On/off state of a game's effects by name (a fullscreen pass, an
         * AdaptiveStep). An effect absent from here is in its default state, and the
         * saved settings hold nothing for it.
         *
         * @var array<string, bool>
         */
        public readonly array $effects = [],
        /**
         * Accessibility and comfort choices (colour vision, flash limit, contrast, ...).
         * A value object of its own: quality presets and the adaptive controller never
         * touch it. Saved only when it differs from the defaults.
         */
        public readonly AccessibilitySettings $accessibility = new AccessibilitySettings(),
        /**
         * The GPU to render on, by its name as {@see GpuAdapters::available()} lists it;
         * '' = automatic (php-vio's choice, the discrete card first). Applied when the
         * window opens, i.e. after a restart; a GPU that is gone falls back to automatic.
         */
        public readonly string $gpu = '',
        /**
         * Froxel fog (shader plan 4.2): with volumetricFog on, the fog light is computed
         * once per frame in a 160 x 90 x 64 grid over the view (sun through the shadow
         * cascades plus the nearest lamps) and added after the opaque pass - over the
         * sky too - instead of an eight-step shadow march per shaded pixel. Needs a
         * backend that samples scene depth; elsewhere the march stays.
         */
        public readonly bool $froxelFog = false,
        /**
         * Micro-shadows and bent normals (shader plan 5.1): direct light at a grazing
         * angle does not reach into occluded cavities (AO against the light's angle), and
         * sky light / probe GI in them comes from the cavity's opening (the surface's
         * normal before maps and patterns). Uses the AO the shading sees: SSAO on the
         * forward path, cavity and curvature terms always.
         */
        public readonly bool $microShadows = false,
        /**
         * Screen-space subsurface scattering (shader plan 6.2): on the MRT path the light
         * on skin (materials with subsurface on a closed surface) is blurred over a few
         * millimetres in the image, red furthest - soft shadow edges on faces and hands.
         * Needs the G-buffer (builds it when nothing else does).
         */
        public readonly bool $screenSpaceSss = false,
        /**
         * Baked light (shader plan 3.3): with a light volume provided (SetBakedLight), sky
         * and sun visibility baked once from the SDF are looked up per pixel - soft
         * occlusion and far shadows for the cost of one texture fetch. The live SDF trace
         * wins where its tier runs. Needs the G-buffer (builds it when nothing else does).
         */
        public readonly bool $bakedLight = false,
        /**
         * Point lights with a shadow (PointLight::$castsShadow) drawn per frame, 0..
         * {@see self::POINT_SHADOW_LIGHTS_MAX}. 1 (the default) is the single depth cube
         * with its own sampler; more render one cube per ranked light into a layered
         * depth target, re-rendered only when the light or a caster in its sphere changed.
         * 0 switches point shadows off. Without a layered depth target on the backend the
         * renderer stays at one light.
         */
        public readonly int $pointShadowLights = 1,
        /**
         * Local lights per kind that Renderer3DSystem emits per frame, the nearest ones
         * ({@see \PHPolygon\Rendering\Lighting\LocalLightBudget}); 0 (the default) = no
         * budget of its own, the system's limits apply (point: the renderer's, up to 512
         * with the light grid; spot 8; rect 4). A budget above a limit changes nothing; a
         * lowest quality tier sets small ones, e.g. 8 point lights keep the frame on the
         * uniform lights and off the light grid.
         */
        public readonly int $pointLightBudget = 0,
        public readonly int $spotLightBudget = 0,
        public readonly int $rectLightBudget = 0,
        /**
         * Layout of the sun's shadow cascades (count, half extents, resolution per
         * cascade, whether $shadowDistance caps them). The defaults are the renderer's
         * historic three cascades; see {@see ShadowCascades}. Saved only when changed.
         */
        public readonly ShadowCascades $shadowCascades = new ShadowCascades(),
    ) {
    }

    /** Largest local-light budget a setting may hold (the light grid's own limit). */
    public const LIGHT_BUDGET_MAX = 512;

    private static function clampLightBudget(int $v): int
    {
        return max(0, min(self::LIGHT_BUDGET_MAX, $v));
    }

    /** Shadowed point lights at most: six layers each in one 2D array target (64 layers). */
    public const POINT_SHADOW_LIGHTS_MAX = 8;

    private static function clampPointShadowLights(int $v): int
    {
        return max(0, min(self::POINT_SHADOW_LIGHTS_MAX, $v));
    }

    public function effectEnabled(string $name, bool $default = true): bool
    {
        return $this->effects[$name] ?? $default;
    }

    /**
     * Produce a new GraphicsSettings with selected fields overridden.
     * Pass null (or omit) to keep the existing value for any field. $effects is
     * merged into the existing states, name by name.
     *
     * @param array<string, bool>|null $effects
     */
    public function with(
        ?QualityMode $mode = null,
        ?float $targetFps = null,
        ?float $renderScale = null,
        ?ShadowQuality $shadowQuality = null,
        ?float $shadowDistance = null,
        ?float $viewDistance = null,
        ?AntiAliasing $antiAliasing = null,
        ?int $anisotropy = null,
        ?bool $vsync = null,
        ?int $fpsCap = null,
        ?TextureQuality $textureQuality = null,
        ?ShaderQuality $shaderQuality = null,
        ?bool $cloudShadows = null,
        ?bool $bloom = null,
        ?bool $depthPrepass = null,
        ?bool $foveatedShading = null,
        ?bool $skyCloudCache = null,
        ?bool $temporalSsao = null,
        ?bool $rayTracedShadows = null,
        ?bool $rayTracedReflections = null,
        ?bool $rayTracedProbes = null,
        ?bool $rayTracedGi = null,
        ?bool $screenSpaceGi = null,
        ?bool $meshShaders = null,
        ?bool $bindlessMaterials = null,
        ?bool $occlusionCulling = null,
        ?bool $hdr = null,
        ?bool $lowLatency = null,
        ?ShadingRate $shadingRate = null,
        ?bool $hdrOutput = null,
        ?float $hdrPaperWhite = null,
        ?bool $fog = null,
        ?MeshLodTier $meshLod = null,
        ?ScreenSpaceAO $ambientOcclusion = null,
        ?ColorGradingPreset $colorGrading = null,
        ?float $vignetteIntensity = null,
        ?bool $volumetricFog = null,
        ?ScreenSpaceReflections $ssr = null,
        ?FieldtracingMode $fieldtracing = null,
        ?SurfaceRelief $surfaceRelief = null,
        ?Upscaler $upscaler = null,
        ?float $upscaleSharpness = null,
        ?UpscaleQuality $upscaleQuality = null,
        ?GrassQuality $grassQuality = null,
        ?array $effects = null,
        ?AccessibilitySettings $accessibility = null,
        ?string $gpu = null,
        ?bool $froxelFog = null,
        ?bool $microShadows = null,
        ?bool $screenSpaceSss = null,
        ?bool $bakedLight = null,
        ?int $pointShadowLights = null,
        ?int $pointLightBudget = null,
        ?int $spotLightBudget = null,
        ?int $rectLightBudget = null,
        ?ShadowCascades $shadowCascades = null,
    ): self {
        $nextUpscaler = $upscaler ?? $this->upscaler;
        // Leaving a temporal upscaler re-clamps a sub-half render scale.
        $nextRenderScale = $renderScale !== null || $nextUpscaler !== $this->upscaler
            ? self::clampRenderScale($renderScale ?? $this->renderScale, $nextUpscaler)
            : $this->renderScale;
        return new self(
            mode: $mode ?? $this->mode,
            targetFps: $targetFps ?? $this->targetFps,
            renderScale: $nextRenderScale,
            shadowQuality: $shadowQuality ?? $this->shadowQuality,
            shadowDistance: $shadowDistance ?? $this->shadowDistance,
            viewDistance: $viewDistance ?? $this->viewDistance,
            antiAliasing: $antiAliasing ?? $this->antiAliasing,
            anisotropy: $anisotropy !== null ? self::clampAnisotropy($anisotropy) : $this->anisotropy,
            vsync: $vsync ?? $this->vsync,
            fpsCap: $fpsCap !== null ? self::clampFpsCap($fpsCap) : $this->fpsCap,
            textureQuality: $textureQuality ?? $this->textureQuality,
            shaderQuality: $shaderQuality ?? $this->shaderQuality,
            cloudShadows: $cloudShadows ?? $this->cloudShadows,
            bloom: $bloom ?? $this->bloom,
            depthPrepass: $depthPrepass ?? $this->depthPrepass,
            foveatedShading: $foveatedShading ?? $this->foveatedShading,
            skyCloudCache: $skyCloudCache ?? $this->skyCloudCache,
            temporalSsao: $temporalSsao ?? $this->temporalSsao,
            rayTracedShadows: $rayTracedShadows ?? $this->rayTracedShadows,
            rayTracedReflections: $rayTracedReflections ?? $this->rayTracedReflections,
            rayTracedProbes: $rayTracedProbes ?? $this->rayTracedProbes,
            rayTracedGi: $rayTracedGi ?? $this->rayTracedGi,
            screenSpaceGi: $screenSpaceGi ?? $this->screenSpaceGi,
            meshShaders: $meshShaders ?? $this->meshShaders,
            bindlessMaterials: $bindlessMaterials ?? $this->bindlessMaterials,
            occlusionCulling: $occlusionCulling ?? $this->occlusionCulling,
            hdr: $hdr ?? $this->hdr,
            lowLatency: $lowLatency ?? $this->lowLatency,
            shadingRate: $shadingRate ?? $this->shadingRate,
            hdrOutput: $hdrOutput ?? $this->hdrOutput,
            hdrPaperWhite: max(80.0, min(1000.0, $hdrPaperWhite ?? $this->hdrPaperWhite)),
            fog: $fog ?? $this->fog,
            meshLod: $meshLod ?? $this->meshLod,
            ambientOcclusion: $ambientOcclusion ?? $this->ambientOcclusion,
            colorGrading: $colorGrading ?? $this->colorGrading,
            vignetteIntensity: $vignetteIntensity !== null ? max(0.0, min(1.0, $vignetteIntensity)) : $this->vignetteIntensity,
            volumetricFog: $volumetricFog ?? $this->volumetricFog,
            ssr: $ssr ?? $this->ssr,
            fieldtracing: $fieldtracing ?? $this->fieldtracing,
            surfaceRelief: $surfaceRelief ?? $this->surfaceRelief,
            upscaler: $nextUpscaler,
            upscaleSharpness: $upscaleSharpness !== null ? max(0.0, min(1.0, $upscaleSharpness)) : $this->upscaleSharpness,
            upscaleQuality: $upscaleQuality ?? $this->upscaleQuality,
            grassQuality: $grassQuality ?? $this->grassQuality,
            effects: $effects !== null ? [...$this->effects, ...$effects] : $this->effects,
            accessibility: $accessibility ?? $this->accessibility,
            gpu: $gpu ?? $this->gpu,
            froxelFog: $froxelFog ?? $this->froxelFog,
            microShadows: $microShadows ?? $this->microShadows,
            screenSpaceSss: $screenSpaceSss ?? $this->screenSpaceSss,
            bakedLight: $bakedLight ?? $this->bakedLight,
            pointShadowLights: $pointShadowLights !== null ? self::clampPointShadowLights($pointShadowLights) : $this->pointShadowLights,
            pointLightBudget: $pointLightBudget !== null ? self::clampLightBudget($pointLightBudget) : $this->pointLightBudget,
            spotLightBudget: $spotLightBudget !== null ? self::clampLightBudget($spotLightBudget) : $this->spotLightBudget,
            rectLightBudget: $rectLightBudget !== null ? self::clampLightBudget($rectLightBudget) : $this->rectLightBudget,
            shadowCascades: $shadowCascades ?? $this->shadowCascades,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toJson(): array
    {
        $json = [
            'mode' => $this->mode->value,
            'targetFps' => $this->targetFps,
            'renderScale' => $this->renderScale,
            'shadowQuality' => $this->shadowQuality->value,
            'shadowDistance' => $this->shadowDistance,
            'viewDistance' => $this->viewDistance,
            'antiAliasing' => $this->antiAliasing->value,
            'anisotropy' => $this->anisotropy,
            'vsync' => $this->vsync,
            'fpsCap' => $this->fpsCap,
            'textureQuality' => $this->textureQuality->value,
            'shaderQuality' => $this->shaderQuality->value,
            'cloudShadows' => $this->cloudShadows,
            'bloom' => $this->bloom,
            'depthPrepass' => $this->depthPrepass,
            'foveatedShading' => $this->foveatedShading,
            'skyCloudCache' => $this->skyCloudCache,
            'temporalSsao' => $this->temporalSsao,
            'rayTracedShadows' => $this->rayTracedShadows,
            'rayTracedReflections' => $this->rayTracedReflections,
            'rayTracedProbes' => $this->rayTracedProbes,
            'rayTracedGi' => $this->rayTracedGi,
            'screenSpaceGi' => $this->screenSpaceGi,
            'meshShaders' => $this->meshShaders,
            'bindlessMaterials' => $this->bindlessMaterials,
            'occlusionCulling' => $this->occlusionCulling,
            'hdr' => $this->hdr,
            'lowLatency' => $this->lowLatency,
            'shadingRate' => $this->shadingRate->value,
            'hdrOutput' => $this->hdrOutput,
            'hdrPaperWhite' => $this->hdrPaperWhite,
            'fog' => $this->fog,
            'meshLod' => $this->meshLod->value,
            'ambientOcclusion' => $this->ambientOcclusion->value,
            'colorGrading' => $this->colorGrading->value,
            'vignetteIntensity' => $this->vignetteIntensity,
            'volumetricFog' => $this->volumetricFog,
            'froxelFog' => $this->froxelFog,
            'microShadows' => $this->microShadows,
            'screenSpaceSss' => $this->screenSpaceSss,
            'bakedLight' => $this->bakedLight,
            'ssr' => $this->ssr->value,
            'fieldtracing' => $this->fieldtracing->value,
            'surfaceRelief' => $this->surfaceRelief->value,
            'upscaler' => $this->upscaler->value,
            'upscaleSharpness' => $this->upscaleSharpness,
            'upscaleQuality' => $this->upscaleQuality->value,
            'grassQuality' => $this->grassQuality->value,
        ];
        if ($this->effects !== []) {
            $json['effects'] = $this->effects;
        }
        if (!$this->accessibility->isDefault()) {
            $json['accessibility'] = $this->accessibility->toJson();
        }
        if ($this->gpu !== '') {
            $json['gpu'] = $this->gpu;
        }
        if ($this->pointShadowLights !== 1) {
            $json['pointShadowLights'] = $this->pointShadowLights;
        }
        foreach (['pointLightBudget', 'spotLightBudget', 'rectLightBudget'] as $field) {
            if ($this->{$field} !== 0) {
                $json[$field] = $this->{$field};
            }
        }
        if (!$this->shadowCascades->isDefault()) {
            $json['shadowCascades'] = $this->shadowCascades->toJson();
        }
        return $json;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromJson(array $data): self
    {
        $defaults = new self();
        $upscaler = self::enumFrom(Upscaler::class, $data['upscaler'] ?? null) ?? $defaults->upscaler;
        return new self(
            mode: self::enumFrom(QualityMode::class, $data['mode'] ?? null) ?? $defaults->mode,
            targetFps: self::asFloat($data['targetFps'] ?? null) ?? $defaults->targetFps,
            renderScale: ($v = self::asFloat($data['renderScale'] ?? null)) !== null ? self::clampRenderScale($v, $upscaler) : $defaults->renderScale,
            shadowQuality: self::enumFrom(ShadowQuality::class, $data['shadowQuality'] ?? null) ?? $defaults->shadowQuality,
            shadowDistance: self::asFloat($data['shadowDistance'] ?? null) ?? $defaults->shadowDistance,
            viewDistance: self::asFloat($data['viewDistance'] ?? null) ?? $defaults->viewDistance,
            antiAliasing: self::enumFrom(AntiAliasing::class, $data['antiAliasing'] ?? null) ?? $defaults->antiAliasing,
            anisotropy: ($v = self::asInt($data['anisotropy'] ?? null)) !== null ? self::clampAnisotropy($v) : $defaults->anisotropy,
            vsync: self::asBool($data['vsync'] ?? null) ?? $defaults->vsync,
            fpsCap: ($v = self::asInt($data['fpsCap'] ?? null)) !== null ? self::clampFpsCap($v) : $defaults->fpsCap,
            textureQuality: self::enumFrom(TextureQuality::class, $data['textureQuality'] ?? null) ?? $defaults->textureQuality,
            shaderQuality: self::enumFrom(ShaderQuality::class, $data['shaderQuality'] ?? null) ?? $defaults->shaderQuality,
            cloudShadows: self::asBool($data['cloudShadows'] ?? null) ?? $defaults->cloudShadows,
            bloom: self::asBool($data['bloom'] ?? null) ?? $defaults->bloom,
            depthPrepass: self::asBool($data['depthPrepass'] ?? null) ?? $defaults->depthPrepass,
            foveatedShading: self::asBool($data['foveatedShading'] ?? null) ?? $defaults->foveatedShading,
            skyCloudCache: self::asBool($data['skyCloudCache'] ?? null) ?? $defaults->skyCloudCache,
            temporalSsao: self::asBool($data['temporalSsao'] ?? null) ?? $defaults->temporalSsao,
            rayTracedShadows: self::asBool($data['rayTracedShadows'] ?? null) ?? $defaults->rayTracedShadows,
            rayTracedReflections: self::asBool($data['rayTracedReflections'] ?? null) ?? $defaults->rayTracedReflections,
            rayTracedProbes: self::asBool($data['rayTracedProbes'] ?? null) ?? $defaults->rayTracedProbes,
            rayTracedGi: self::asBool($data['rayTracedGi'] ?? null) ?? $defaults->rayTracedGi,
            screenSpaceGi: self::asBool($data['screenSpaceGi'] ?? null) ?? $defaults->screenSpaceGi,
            meshShaders: self::asBool($data['meshShaders'] ?? null) ?? $defaults->meshShaders,
            bindlessMaterials: self::asBool($data['bindlessMaterials'] ?? null) ?? $defaults->bindlessMaterials,
            occlusionCulling: self::asBool($data['occlusionCulling'] ?? null) ?? $defaults->occlusionCulling,
            hdr: self::asBool($data['hdr'] ?? null) ?? $defaults->hdr,
            lowLatency: self::asBool($data['lowLatency'] ?? null) ?? $defaults->lowLatency,
            shadingRate: self::enumFrom(ShadingRate::class, $data['shadingRate'] ?? null) ?? $defaults->shadingRate,
            hdrOutput: self::asBool($data['hdrOutput'] ?? null) ?? $defaults->hdrOutput,
            hdrPaperWhite: max(80.0, min(1000.0, self::asFloat($data['hdrPaperWhite'] ?? null) ?? $defaults->hdrPaperWhite)),
            fog: self::asBool($data['fog'] ?? null) ?? $defaults->fog,
            meshLod: self::enumFrom(MeshLodTier::class, $data['meshLod'] ?? null) ?? $defaults->meshLod,
            ambientOcclusion: self::enumFrom(ScreenSpaceAO::class, $data['ambientOcclusion'] ?? null) ?? $defaults->ambientOcclusion,
            colorGrading: self::enumFrom(ColorGradingPreset::class, $data['colorGrading'] ?? null) ?? $defaults->colorGrading,
            vignetteIntensity: ($v = self::asFloat($data['vignetteIntensity'] ?? null)) !== null ? max(0.0, min(1.0, $v)) : $defaults->vignetteIntensity,
            volumetricFog: self::asBool($data['volumetricFog'] ?? null) ?? $defaults->volumetricFog,
            ssr: self::enumFrom(ScreenSpaceReflections::class, $data['ssr'] ?? null) ?? $defaults->ssr,
            fieldtracing: self::enumFrom(FieldtracingMode::class, $data['fieldtracing'] ?? null) ?? $defaults->fieldtracing,
            surfaceRelief: self::enumFrom(SurfaceRelief::class, $data['surfaceRelief'] ?? null) ?? $defaults->surfaceRelief,
            upscaler: $upscaler,
            upscaleSharpness: ($v = self::asFloat($data['upscaleSharpness'] ?? null)) !== null ? max(0.0, min(1.0, $v)) : $defaults->upscaleSharpness,
            upscaleQuality: self::enumFrom(UpscaleQuality::class, $data['upscaleQuality'] ?? null) ?? $defaults->upscaleQuality,
            grassQuality: self::enumFrom(GrassQuality::class, $data['grassQuality'] ?? null) ?? $defaults->grassQuality,
            effects: self::effectStates($data['effects'] ?? null),
            accessibility: AccessibilitySettings::fromJson($data['accessibility'] ?? null),
            gpu: is_string($data['gpu'] ?? null) ? trim($data['gpu']) : '',
            froxelFog: self::asBool($data['froxelFog'] ?? null) ?? $defaults->froxelFog,
            microShadows: self::asBool($data['microShadows'] ?? null) ?? $defaults->microShadows,
            screenSpaceSss: self::asBool($data['screenSpaceSss'] ?? null) ?? $defaults->screenSpaceSss,
            bakedLight: self::asBool($data['bakedLight'] ?? null) ?? $defaults->bakedLight,
            pointShadowLights: ($v = self::asInt($data['pointShadowLights'] ?? null)) !== null ? self::clampPointShadowLights($v) : $defaults->pointShadowLights,
            pointLightBudget: ($v = self::asInt($data['pointLightBudget'] ?? null)) !== null ? self::clampLightBudget($v) : $defaults->pointLightBudget,
            spotLightBudget: ($v = self::asInt($data['spotLightBudget'] ?? null)) !== null ? self::clampLightBudget($v) : $defaults->spotLightBudget,
            rectLightBudget: ($v = self::asInt($data['rectLightBudget'] ?? null)) !== null ? self::clampLightBudget($v) : $defaults->rectLightBudget,
            shadowCascades: ShadowCascades::fromJson($data['shadowCascades'] ?? null),
        );
    }

    /** @return array<string, bool> */
    private static function effectStates(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $states = [];
        foreach ($value as $name => $state) {
            if (is_string($name) && is_bool($state)) {
                $states[$name] = $state;
            }
        }
        return $states;
    }

    /**
     * The upscaler that runs: the selected one, or - given the renderer's
     * capabilities - the first of its fallback chain the renderer implements.
     */
    public function effectiveUpscaler(?GraphicsCapabilities $capabilities = null): Upscaler
    {
        return $capabilities !== null ? $capabilities->resolveUpscaler($this->upscaler) : $this->upscaler;
    }

    /**
     * The per-axis scale the 3D scene renders at. With an upscaler selected, a
     * preset other than Custom replaces $renderScale. The result is clamped to
     * the floor of the upscaler that actually runs: a third of the resolution
     * only for a temporal one, half otherwise - so a temporal choice that falls
     * back to a spatial upscaler never renders below what that one can rescue.
     */
    public function effectiveRenderScale(?GraphicsCapabilities $capabilities = null): float
    {
        $preset = $this->upscaler !== Upscaler::Off ? $this->upscaleQuality->renderScale() : null;
        return self::clampRenderScale($preset ?? $this->renderScale, $this->effectiveUpscaler($capabilities));
    }

    private static function asFloat(mixed $v): ?float
    {
        if (is_int($v) || is_float($v)) {
            return (float)$v;
        }
        if (is_string($v) && is_numeric($v)) {
            return (float)$v;
        }
        return null;
    }

    private static function asInt(mixed $v): ?int
    {
        if (is_int($v)) {
            return $v;
        }
        if (is_float($v)) {
            return (int)$v;
        }
        if (is_string($v) && is_numeric($v)) {
            return (int)$v;
        }
        return null;
    }

    private static function asBool(mixed $v): ?bool
    {
        if (is_bool($v)) {
            return $v;
        }
        if (is_int($v)) {
            return $v !== 0;
        }
        return null;
    }

    private static function clampRenderScale(float $v, Upscaler $upscaler): float
    {
        $min = $upscaler->isTemporal() ? self::TEMPORAL_RENDER_SCALE_MIN : self::RENDER_SCALE_MIN;
        return max($min, min(self::RENDER_SCALE_MAX, $v));
    }

    private static function clampAnisotropy(int $v): int
    {
        $allowed = [1, 2, 4, 8, 16];
        if (in_array($v, $allowed, true)) {
            return $v;
        }
        // Snap to closest allowed value
        $best = 4;
        $bestDist = PHP_INT_MAX;
        foreach ($allowed as $a) {
            $d = abs($a - $v);
            if ($d < $bestDist) {
                $bestDist = $d;
                $best = $a;
            }
        }
        return $best;
    }

    private static function clampFpsCap(int $v): int
    {
        if ($v <= 0) {
            return 0;
        }
        $allowed = [30, 60, 120, 144];
        if (in_array($v, $allowed, true)) {
            return $v;
        }
        return 0;
    }

    /**
     * @template T of \BackedEnum
     * @param class-string<T> $enum
     * @param mixed $value
     * @return T|null
     */
    private static function enumFrom(string $enum, mixed $value): ?\BackedEnum
    {
        if (!is_string($value)) {
            return null;
        }
        return $enum::tryFrom($value);
    }
}
