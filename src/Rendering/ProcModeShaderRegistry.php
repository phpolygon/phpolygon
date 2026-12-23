<?php

declare(strict_types=1);

namespace PHPolygon\Rendering;

/**
 * Holds the GLSL shader SNIPPETS a game injects to give {@see ProcModeRegistry}
 * modes their own looks, and splices them into the engine's base mesh3d shaders at
 * compile time.
 *
 * The engine base shaders ship only the `u_proc_mode == 0` standard-PBR arm plus
 * sentinel comments marking where the game's proc_mode code goes:
 *  - {@see HELPERS_SENTINEL}  — file scope, the
 *    game's per-mode helper functions.
 *  - {@see BRANCHES_SENTINEL} — inside `main()`, the
 *    `u_proc_mode == N` branch ladder (everything except the mode-0/else arm).
 *
 * A game registers, per mode, its helper text and branch text (per GLSL family and
 *. At compile time the renderer calls {@see spliceGlsl()}
 * to replace each sentinel with the assembled snippet region, then hands the result
 * to the normal pipeline (glslang → SPIR-V → SPIRV-Cross on transpiling backends,
 * or straight to the driver). No new pipeline — the splice is pure string assembly.
 *
 * BYTE-IDENTITY: the assembled region reproduces the pre-migration shader exactly.
 * That needs the snippets concatenated in ORIGINAL FILE ORDER, which is NOT the same
 * for every region (a file's helper functions and its branch ladder are ordered
 * differently, and VIO/GL diverge). So emission order is an explicit per-region
 * list set via {@see setOrder()}; concatenation is separator-free (each snippet is a
 * contiguous slice of the original region, carrying its own surrounding whitespace).
 *
 * Per-dialect divergence: the two GLSL families (VIO `source/vio` and native-GL
 * `source`) can need different helper text for the same mode (their noise/helper
 * APIs differ) — see the `$glHelpers`/`$glBranch` params. (A mode implemented
 * in one dialect may be absent in another). A mode absent from a dialect simply
 * registers no snippet there.
 *
 * The engine ships no native-GL mesh shader and no renderer splices that family any
 * more: the `$gl*` parameters are accepted so existing registrations keep working,
 * and nothing compiles what they hold.
 *
 * PROGRAM VARIANTS (vio family only; the native-GL family has one program and
 * always takes every mode): the übershader must not grow with every look. A game
 * moves modes out of the base program with {@see defineVariant()}: those modes
 * compile into a program of their own, which can also leave out engine paths it
 * never reaches ({@see ShaderPath}), and the renderer switches program per material.
 * {@see omitFromBase()} leaves paths out of the base program. Without any of this
 * the assembled source is the same as before, and so is the frame.
 *
 * The branch ladder of a program is assembled from whatever modes it holds, so a
 * mode can be left out or moved: the first arm opens with `if`, the others with
 * `} else if`, and the ladder closes with the `} else` of the mode-0 arm wherever
 * the registered snippets put them.
 *
 * SNIPPET UNIFORMS: {@see declareUniform()} and {@see declareSampler()} add file-scope
 * declarations to every mesh program (forward, MRT, motion, storage, each variant).
 * Values travel as {@see Command\SetShaderParameter} / {@see Command\SetShaderTexture}.
 * Uniforms live in the fragment stage, where snippets run, and a name must not exist
 * in the engine's stages: a uniform declared in two stages is not set in both on D3D12.
 *
 * SCENE DEPTH: {@see requireSceneDepth()} gives programs the opaque scene's depth for
 * transparent surfaces and particles. It costs a copy per frame, only with a consumer.
 *
 * PARAMETERS WITHOUT NEW MATERIAL IDS: {@see declareMaterialParameter()} adds a uniform
 * filled from {@see Material::$params}, {@see enableInstanceParams()} three floats per
 * draw or instance.
 */
final class ProcModeShaderRegistry
{
    // Helper sentinels are line comments: they replace a run of file-scope helper
    // functions and sit alone on a line, so nothing follows them on the line.
    public const HELPERS_SENTINEL = '// PHPOLYGON:PROCMODE_HELPERS';

    // Branch sentinels are BLOCK comments on purpose. The branch region ends at the
    // mode-0 `else` keyword, so the retained ` {<mode-0 body>}` follows the sentinel
    // ON THE SAME LINE. A line comment would swallow that `{`; a block comment does
    // not — leaving `/* … */ { … }`, a valid bare block. That keeps the engine base
    // a COMPILABLE mode-0-only shader when no game has registered (or the sentinel is
    // replaced by empty), while a full splice still reproduces the original exactly.
    public const BRANCHES_SENTINEL = '/* PHPOLYGON:PROCMODE_BRANCHES */';

    // Post-color hook. A game-specific colour transform applied to the final lit
    // colour (e.g. an underwater absorption tint keyed off world position). Unlike
    // the proc_mode regions this is NOT per-mode and NOT tied to u_proc_mode — it is
    // a single, whole-scene post-lighting pass. Two GLSL sentinels: one at file scope
    // for the helper function definition, one in main() for the call. Both are LINE
    // comments (each sits alone / at the end of the base's leading indent), so when no
    // game registers a transform they replace with '' and the base stays a valid,
    // untinted shader.
    public const POSTCOLOR_HELPERS_SENTINEL = '// PHPOLYGON:POSTCOLOR_HELPERS';
    public const POSTCOLOR_SENTINEL = '// PHPOLYGON:POSTCOLOR';

    // Surface hook. A game-specific change of the SURFACE before lighting, for every
    // fragment that reaches the lit path (proc_mode arms that return early never get
    // there): it has the last word on `albedo`, `roughness` and `metallic`, may
    // `discard`, and adds self-lit colour through `surfaceEmission` (local light,
    // fogged like the material emission). Reads `v_worldPos`, `N`, `V` and, with
    // instance params, `v_instance_params`. Helpers at file scope after the proc_mode
    // helpers, so they can use those and the engine noise; {@see SurfaceEffects}
    // is an engine library of building blocks for it. Both sentinels are line
    // comments and replace with '' when no game registers a hook.
    public const SURFACE_HELPERS_SENTINEL = '// PHPOLYGON:SURFACE_HELPERS';
    public const SURFACE_SENTINEL = '// PHPOLYGON:SURFACE';

    /** File scope of the fragment stage, where the generated declarations land. */
    public const UNIFORMS_SENTINEL = '// PHPOLYGON:SNIPPET_UNIFORMS';

    /** First texture slot of snippet samplers; the engine's mesh programs use 0-10. */
    public const FIRST_SAMPLER_SLOT = 12;

    /** Slots above FIRST_SAMPLER_SLOT for declared samplers. */
    public const MAX_SAMPLERS = 4;

    /**
     * Ordinary samplers one program could hold before php-vio 2.40: its D3D12 path
     * numbered them t0..t7 and put the comparison samplers at t8.
     */
    public const SAMPLER_REGISTERS = 8;

    /**
     * Since php-vio 2.40 D3D12 and Vulkan hold 12 ordinary samplers (comparison ones from
     * register 12; D3D11, OpenGL and Metal 16): `vio_backend_info()['samplers']`.
     */
    public const SAMPLER_REGISTERS_2_40 = 12;

    /**
     * Comparison samplers of mesh3d.frag (cascades and the spot shadow): since php-vio
     * reports its texture units (vio_texture_units) they come out of the same units.
     */
    public const COMPARISON_SAMPLERS = 4;

    /** Texture units of the running context, null = not known yet (older php-vio). */
    private static ?int $textureUnits = null;

    /**
     * The context's texture units per stage (php-vio `vio_texture_units()['units']`):
     * the backend's own limit, any unit may compare. Null forgets it.
     */
    public static function setTextureUnits(?int $units): void
    {
        self::$textureUnits = $units !== null && $units > 0 ? $units : null;
        // Snippets declare their samplers before any context exists: lay the slots out again for what this one offers.
        $index = 0;
        foreach (self::$samplers as $name => $_) {
            self::$samplers[$name] = self::samplerSlot($index++);
        }
    }

    /**
     * Unit of the $index-th declared snippet sampler. With many units they step over 15 to 18: the normal map's, and
     * the units the renderer fixes above the fourth snippet slot (scene copy of refracting glass, vertex animation
     * texture, ocean texture). A snippet sampler on one of those would be overwritten, or overwrite them.
     */
    private static function samplerSlot(int $index): int
    {
        $slot = self::FIRST_SAMPLER_SLOT + $index;
        if ((self::$textureUnits ?? 0) <= self::FIRST_SAMPLER_SLOT + self::MAX_SAMPLERS) {
            return $slot;
        }
        foreach (self::reservedUnits() as $reserved) {
            if ($slot >= $reserved) {
                $slot++;
            }
        }

        return $slot;
    }

    /**
     * Units of 15 to 18 the context has and the renderer holds: the normal map's, then the scene copy (16, more than
     * 16 units), the vertex animation texture (17) and the ocean volume (18). Ascending.
     *
     * @return list<int>
     */
    private static function reservedUnits(): array
    {
        $units = self::$textureUnits ?? 0;

        return array_values(array_filter(range(self::NORMAL_MAP_SLOT, self::NORMAL_MAP_SLOT + 3), static fn (int $u): bool => $u < $units));
    }

    public static function textureUnits(): ?int
    {
        return self::$textureUnits;
    }

    /** Units a sampler-less texture (read by texelFetch) may use, null = unknown. */
    private static ?int $fetchUnits = null;

    /**
     * php-vio `vio_texture_units()['fetch_units']`: texture slots that need no sampler state, so a
     * texelFetch-only texture may sit above the sampler limit (D3D11, D3D12 with FXC). Absent on
     * older php-vio; null forgets it.
     */
    public static function setFetchUnits(?int $units): void
    {
        self::$fetchUnits = $units !== null && $units > 0 ? $units : null;
    }

    public static function fetchUnits(): ?int
    {
        return self::$fetchUnits;
    }

    /**
     * Samplers snippets may declare: the units above FIRST_SAMPLER_SLOT when the
     * context's units are known, else MAX_SAMPLERS.
     */
    public static function maxSamplers(): int
    {
        $n = self::$textureUnits !== null ? max(self::MAX_SAMPLERS, self::$textureUnits - self::FIRST_SAMPLER_SLOT) : self::MAX_SAMPLERS;
        // Above 16 units snippets skip the units the renderer holds (see samplerSlot()); up to 16
        // they keep all four and the normal map yields when the fourth is declared.
        return $n > self::MAX_SAMPLERS ? max(self::MAX_SAMPLERS, $n - count(self::reservedUnits())) : $n;
    }

    /** Ordinary sampler registers of the php-vio this process runs on. */
    public static function samplerRegisters(): int
    {
        if (self::$textureUnits !== null) {
            return self::$textureUnits - self::COMPARISON_SAMPLERS;
        }
        $vio = phpversion('vio');

        return is_string($vio) && version_compare($vio, '2.40.0', '>=') ? self::SAMPLER_REGISTERS_2_40 : self::SAMPLER_REGISTERS;
    }

    /** Ordinary samplers of mesh3d.frag: environment, the probe field, albedo, SSAO, SDF AO. */
    private const ENGINE_SAMPLERS = 5;

    /**
     * Ordinary samplers of mesh3d.frag on this php-vio: since 2.40 (12 registers) the
     * cloud shadow map (PHPOLYGON_CLOUD_SHADOW_MAP) and the point shadow cube
     * (PHPOLYGON_POINT_SHADOW) join them.
     */
    public static function engineSamplers(): int
    {
        return self::ENGINE_SAMPLERS + (self::cloudShadowMapAvailable() ? 1 : 0) + (self::pointShadowAvailable() ? 1 : 0)
            + (self::normalMapAvailable() ? 1 : 0);
    }

    /**
     * Texture unit of Material::$normalTexture in mesh3d.frag: the last of the four
     * snippet slots every backend has (D3D12 offers 16 units). With more units snippets
     * skip it; with 16 it is the normal map's while the game declares at most three
     * snippet samplers.
     */
    public const NORMAL_MAP_SLOT = 15;

    /**
     * Whether mesh3d.frag reads tangent-space normal maps (PHPOLYGON_NORMAL_MAP): php-vio's
     * 12 sampler registers, and NORMAL_MAP_SLOT free - more than 16 units, or at most
     * three snippet samplers. Decided when the programs are built.
     */
    public static function normalMapAvailable(): bool
    {
        if (self::samplerRegisters() < self::SAMPLER_REGISTERS_2_40) {
            return false;
        }
        return (self::$textureUnits ?? 0) > self::FIRST_SAMPLER_SLOT + self::MAX_SAMPLERS
            || count(self::$samplers) < self::MAX_SAMPLERS;
    }

    /** Units a context is assumed to offer while php-vio reports none. */
    private const MIN_TEXTURE_UNITS = 16;

    /** First and last unit material maps take on a context with many units: above the vertex stage's, below the Hi-Z pyramid's. */
    private const HIGH_MAP_UNITS = [19, 30];

    /**
     * Texture units of the material maps among $needed that a mesh program of this context has room for, by
     * {@see MaterialMap} value. Maps yield to everything declared before them: a map gets a unit that no
     * snippet sampler (nor the scene depth) holds, and only while every program has an ordinary sampler
     * register left after its snippet samplers. A map missing from the result is not compiled; the
     * materials naming it draw without it. $needed is served in {@see MaterialMap::cases()} order, so with
     * little room the ORM texture comes first and the detail normal map yields first.
     *
     * @param list<MaterialMap> $needed
     * @return array<string, int>
     */
    public static function materialMapSlots(array $needed): array
    {
        if ($needed === [] || self::samplerRegisters() < self::SAMPLER_REGISTERS_2_40) {
            return [];
        }
        $registers = PHP_INT_MAX;
        foreach ([self::BASE_VARIANT, ...self::variants()] as $variant) {
            $declared = count(array_filter(array_keys(self::$samplers), static fn (string $n): bool => self::samplerIn($n, $variant)));
            $registers = min($registers, self::samplerBudget($variant) - $declared);
        }
        $units = self::$textureUnits ?? self::MIN_TEXTURE_UNITS;
        $candidates = [];
        [$low, $high] = self::HIGH_MAP_UNITS;
        // The top unit is the Hi-Z pyramid's (VioRenderer3D::hizUnit()).
        for ($unit = min($units - 2, $high); $unit >= $low; $unit--) {
            $candidates[] = $unit;
        }
        // The snippet slots below the normal map's (snippets fill them from the bottom), then the scene
        // depth's unit while no program reads it.
        for ($unit = self::NORMAL_MAP_SLOT - 1; $unit >= self::FIRST_SAMPLER_SLOT; $unit--) {
            $candidates[] = $unit;
        }
        if (!self::sceneDepthRequired()) {
            $candidates[] = self::FIRST_SAMPLER_SLOT - 1;
        }
        $free = array_values(array_diff($candidates, self::$samplers));

        $slots = [];
        foreach (MaterialMap::cases() as $map) {
            if (!in_array($map, $needed, true) || $free === [] || count($slots) >= $registers) {
                continue;
            }
            $slots[$map->value] = array_shift($free);
        }

        return $slots;
    }

    /**
     * Whether mesh3d.frag reads the point shadow cube: a plain samplerCube (the four
     * comparison samplers are taken), so only with php-vio's 12 sampler registers.
     */
    public static function pointShadowAvailable(): bool
    {
        return self::samplerRegisters() >= self::SAMPLER_REGISTERS_2_40;
    }

    /** Whether mesh3d.frag reads a baked cloud shadow map (php-vio with 12 sampler registers). */
    public static function cloudShadowMapAvailable(): bool
    {
        return self::samplerRegisters() >= self::SAMPLER_REGISTERS_2_40;
    }

    /** Of those, the ones {@see ShaderPath::ProbeGi} takes out of a program. */
    private const PROBE_SAMPLERS = 1;

    private const UNIFORM_TYPES = ['float', 'int', 'vec2', 'vec3', 'vec4', 'mat4'];

    public const FAMILY_VIO = 'vio';
    public const FAMILY_GL = 'gl';

    public const REGION_GLSL_HELPERS = 'glsl_helpers';
    public const REGION_GLSL_BRANCHES = 'glsl_branches';

    /** The base program: every mode no variant claims. */
    public const BASE_VARIANT = '';

    /** @var array<int, array{vio: string, gl: string}> */
    private static array $glslHelpers = [];
    /** @var array<int, array{vio: string, gl: string}> */
    private static array $glslBranch = [];
    /** @var array{vio: string, gl: string}|null helper def for the post-color transform */
    private static ?array $postColorHelpers = null;
    /** @var array{vio: string, gl: string}|null call site for the post-color transform */
    private static ?array $postColorCall = null;
    /** @var array{vio: string, gl: string}|null file-scope helpers of the surface hook */
    private static ?array $surfaceHelpers = null;
    /** @var array{vio: string, gl: string}|null statement(s) of the surface hook in main() */
    private static ?array $surfaceCall = null;
    /** @var array<string, list<int>> region → explicit mode emission order */
    private static array $order = [];
    /** @var array<string, array{modes: list<int>, omit: list<ShaderPath>, lazy: bool, keepOrder: bool}> name → variant */
    private static array $variants = [];
    /** @var array<int, string> mode → variant name */
    private static array $modeVariant = [];
    /** @var list<ShaderPath> paths the base program leaves out */
    private static array $baseOmissions = [];
    /** @var array<string, string> uniform name → GLSL type */
    private static array $uniforms = [];
    /** @var array<string, int> sampler name → texture slot */
    private static array $samplers = [];
    /** @var array<string, list<string>|null> sampler name → the programs that declare it, null = all */
    private static array $samplerPrograms = [];

    /** @var array<string, true> samplers declared as samplerCube */
    private static array $cubeSamplers = [];
    /** @var array<string, int|float|list<float>> material parameter uniform → default */
    private static array $materialParameters = [];
    private static bool $instanceParams = false;
    /** @var list<string>|null programs that read the scene depth, null = all of them */
    private static ?array $sceneDepthPrograms = [];
    /** @var array<string, array{vio: string, gl: ?string, programs: list<string>|null}> name → shared helper library */
    private static array $libraries = [];

    /**
     * Register the GLSL for one proc_mode.
     *
     * @param string      $helpers   file-scope helper functions (VIO family / default)
     * @param string      $branch    the mode's branch arm(s) inside `main()` (VIO / default)
     * @param string|null $glHelpers native-GL helper variant; falls back to $helpers
     * @param string|null $glBranch  native-GL branch variant; falls back to $branch
     */
    public static function registerGlsl(int $mode, string $helpers, string $branch, ?string $glHelpers = null, ?string $glBranch = null): void
    {
        self::$glslHelpers[$mode] = [
            self::FAMILY_VIO => $helpers,
            self::FAMILY_GL => $glHelpers ?? $helpers,
        ];
        self::$glslBranch[$mode] = [
            self::FAMILY_VIO => $branch,
            self::FAMILY_GL => $glBranch ?? $branch,
        ];
    }


    /**
     * Register the game's post-color transform: a helper function definition (file
     * scope) and its call statement (inside main()), spliced at the POSTCOLOR
     * sentinels. Applies to the final lit colour for the whole scene, independent of
     * u_proc_mode. The two GLSL families can diverge (comment wording / helper API),
     * so pass native-GL variants when they differ; each falls back to the VIO text.
     *
     * @param string      $helpers file-scope helper function text (VIO family / default)
     * @param string      $call    the call statement inside main() (VIO family / default)
     * @param string|null $glHelpers native-GL helper variant; falls back to $helpers
     * @param string|null $glCall    native-GL call variant; falls back to $call
     */
    public static function registerPostColorGlsl(string $helpers, string $call, ?string $glHelpers = null, ?string $glCall = null): void
    {
        self::$postColorHelpers = [self::FAMILY_VIO => $helpers, self::FAMILY_GL => $glHelpers ?? $helpers];
        self::$postColorCall = [self::FAMILY_VIO => $call, self::FAMILY_GL => $glCall ?? $call];
    }

    /**
     * Register a helper library: file-scope GLSL that several modes call, emitted once per
     * program at the helpers sentinel, before the modes' own helpers (a function in two
     * modes' helpers would be defined twice in one program). Libraries keep their
     * registration order; registering a name again replaces it. $gl is the native-GL
     * text; null leaves the library out of that family (it may sample snippet textures,
     * which the GL renderer does not bind). $programs limits it like {@see declareSampler()}.
     *
     * @param list<string>|null $programs null = every program
     */
    public static function registerLibrary(string $name, string $vio, ?string $gl = null, ?array $programs = null): void
    {
        self::$libraries[$name] = ['vio' => $vio, 'gl' => $gl, 'programs' => $programs];
    }

    /** The libraries a program holds, concatenated. */
    public static function libraries(string $family = self::FAMILY_VIO, ?string $variant = null): string
    {
        $out = '';
        foreach (self::$libraries as $library) {
            $programs = $library['programs'];
            if ($programs !== null && $variant !== null && !in_array($variant, $programs, true)) {
                continue;
            }
            $out .= $family === self::FAMILY_VIO ? $library['vio'] : ($library['gl'] ?? '');
        }

        return $out;
    }

    public static function postColorHelpers(string $family = self::FAMILY_VIO): string
    {
        return self::$postColorHelpers[$family] ?? self::$postColorHelpers[self::FAMILY_VIO] ?? '';
    }

    public static function postColorCall(string $family = self::FAMILY_VIO): string
    {
        return self::$postColorCall[$family] ?? self::$postColorCall[self::FAMILY_VIO] ?? '';
    }

    /**
     * Register the game's surface hook (see {@see SURFACE_SENTINEL}): file-scope
     * helpers and the statement(s) inside main(), spliced into every mesh program
     * (forward, MRT, motion, storage, each variant; the native-GL program with the GL
     * text). Pass '' as $glCall to leave the native-GL renderer untouched, e.g. for a
     * hook that needs instance params (vio family only).
     *
     * @param string      $helpers   file-scope helper text (VIO family / default)
     * @param string      $call      statement(s) inside main() (VIO family / default)
     * @param string|null $glHelpers native-GL helper variant; falls back to $helpers
     * @param string|null $glCall    native-GL call variant; falls back to $call
     */
    public static function registerSurfaceGlsl(string $helpers, string $call, ?string $glHelpers = null, ?string $glCall = null): void
    {
        self::$surfaceHelpers = [self::FAMILY_VIO => $helpers, self::FAMILY_GL => $glHelpers ?? $helpers];
        self::$surfaceCall = [self::FAMILY_VIO => $call, self::FAMILY_GL => $glCall ?? $call];
    }

    /**
     * The base program compiled with PHPOLYGON_SURFACE_CUT defined. A surface hook that
     * may `discard` (dissolve, holes) wraps the discard in `#ifdef PHPOLYGON_SURFACE_CUT`:
     * `discard` in a program costs early depth testing for every draw it renders, also
     * where it is never taken (measured: about 1.3 ms of opaque time at 1080p on a busy
     * view). The renderer draws with this program only while the game says a cut runs.
     */
    public const string SURFACE_CUT_VARIANT = 'surface_cut';

    /**
     * The base program of ShaderQuality::Lite: compiled with PHPOLYGON_LITE (reduced lighting)
     * and without the lighting-only {@see ShaderPath::liteOmissions()}. The names are not
     * lower snake case, so no game variant can take them. The renderer draws every
     * base-variant material with it while the tier is on; a game's own variants keep their
     * programs. LITE_CUT_VARIANT is the same program while a surface cut runs.
     */
    public const string LITE_VARIANT = 'tier:lite';
    public const string LITE_CUT_VARIANT = 'tier:lite_cut';

    /**
     * The base program without the world light grid: byte for byte the base program minus
     * PHPOLYGON_LIGHT_GRID (a fragment shader that touches a storage buffer loses the early
     * depth test on Direct3D). The renderer draws base-variant materials with it while the
     * frame's point lights fit the uniform array ({@see Lighting\LightGridGate}); a game's
     * own variants and shader profiles keep their programs, so a frame with a profile
     * registered never uses it. NOGRID_CUT_VARIANT is the same program while a surface cut runs.
     */
    public const string NOGRID_VARIANT = 'tier:nogrid';
    public const string NOGRID_CUT_VARIANT = 'tier:nogrid_cut';

    /**
     * The mirror of the grid-less twins, for a renderer whose graphics settings keep every frame
     * under the uniform lights (a point light budget of 1..8): the base program is then built
     * WITHOUT the light grid, and the program with it is this variant (GRID_CUT_VARIANT under a
     * surface cut; a game's variants take the suffix `+grid`), compiled when a frame first needs
     * it instead of behind the splash.
     */
    public const string GRID_VARIANT = 'tier:grid';
    public const string GRID_CUT_VARIANT = 'tier:grid_cut';

    private static bool $surfaceCut = false;

    /** Whether surface hooks may discard this frame (see SURFACE_CUT_VARIANT). */
    public static function setSurfaceCut(bool $on): void
    {
        self::$surfaceCut = $on;
    }

    public static function surfaceCutActive(): bool
    {
        return self::$surfaceCut && self::hasSurfaceHook();
    }

    /** Whether a game registered a surface hook, so that a surface cut can change programs. */
    public static function hasSurfaceHook(): bool
    {
        return (self::$surfaceCall[self::FAMILY_VIO] ?? '') !== '';
    }

    public static function surfaceHelpers(string $family = self::FAMILY_VIO): string
    {
        return self::$surfaceHelpers[$family] ?? self::$surfaceHelpers[self::FAMILY_VIO] ?? '';
    }

    public static function surfaceCall(string $family = self::FAMILY_VIO): string
    {
        return self::$surfaceCall[$family] ?? self::$surfaceCall[self::FAMILY_VIO] ?? '';
    }

    /**
     * Declare the emission order (list of modes, in original file order) for a region.
     * Required for byte-identity when more than one mode is registered.
     *
     * @param list<int> $modeOrder
     */
    public static function setOrder(string $region, array $modeOrder): void
    {
        self::$order[$region] = $modeOrder;
    }

    /**
     * Give $modes a program of their own. $omit lists the engine paths that program
     * is compiled without: modes that return early (water, unlit panels) never reach
     * the lighting patterns, and the variant is then far smaller than the base.
     * Helpers must be self-contained within the variant: a helper of a mode outside
     * it is not there. $lazy compiles it at first use instead of behind the splash,
     * for looks only some scenes need.
     *
     * The opaque pass groups draws by program, so a variant's draws normally move to
     * their own run. Where two opaque surfaces meet at the same depth (a sea plane
     * along a shore, a decal on a wall) the earlier draw keeps the pixel, and that
     * move changes which one it is. $keepOrder leaves this variant's draws at their
     * material position among the base program's draws: the image is that of the
     * base program, for a pipeline switch per change of program in the run.
     *
     * @param list<int>        $modes
     * @param list<ShaderPath> $omit
     */
    public static function defineVariant(string $name, array $modes, array $omit = [], bool $lazy = false, bool $keepOrder = false): void
    {
        if (preg_match('/^[a-z][a-z0-9_]*$/', $name) !== 1) {
            throw new \InvalidArgumentException("Shader variant name '{$name}' must be lower snake case");
        }
        foreach ($modes as $mode) {
            $owner = self::$modeVariant[$mode] ?? $name;
            if ($owner !== $name) {
                throw new \InvalidArgumentException("proc_mode {$mode} already belongs to shader variant '{$owner}'");
            }
            self::$modeVariant[$mode] = $name;
        }
        self::$variants[$name] = ['modes' => $modes, 'omit' => $omit, 'lazy' => $lazy, 'keepOrder' => $keepOrder];
        self::$variantsVersion++;
    }

    /** Bumped when the variants (and with them the program a mode draws with) change; {@see OpaqueDrawOrderCache} keys on it. */
    private static int $variantsVersion = 0;

    public static function variantsVersion(): int
    {
        return self::$variantsVersion;
    }

    /**
     * Leave paths out of the base program, for a game none of whose base-program
     * materials uses them. {@see omissionViolations()} is the test for that promise.
     *
     * @param list<ShaderPath> $paths
     */
    public static function omitFromBase(array $paths): void
    {
        self::$baseOmissions = $paths;
    }

    /**
     * Declare a fragment-stage uniform for snippets, set per frame with
     * {@see Command\SetShaderParameter}. Until a command names it, it holds zero.
     */
    public static function declareUniform(string $name, string $type): void
    {
        self::assertName($name);
        if (isset(self::$samplers[$name])) {
            throw new \InvalidArgumentException("Snippet uniform '{$name}' is already a sampler");
        }
        if (!in_array($type, self::UNIFORM_TYPES, true)) {
            throw new \InvalidArgumentException("Snippet uniform '{$name}': type '{$type}' is not one of " . implode(', ', self::UNIFORM_TYPES));
        }
        self::$uniforms[$name] = $type;
    }

    /**
     * Declare a sampler2D for snippets, bound with {@see Command\SetShaderTexture};
     * until then it reads white. Vio family only: the native-GL renderer binds no
     * snippet textures, so a look that samples one registers a GL branch without it.
     *
     * A program holds few samplers ({@see samplerBudget()}): the base program has room
     * for one. $programs limits the declaration to some programs (variant names,
     * BASE_VARIANT for the base one); a variant without {@see ShaderPath::ProbeGi} has
     * room for four.
     *
     * $cube declares a samplerCube instead: its {@see Command\SetShaderTexture} id names a
     * {@see CubemapRegistry} entry, and until one is set it reads the sky environment.
     *
     * @param list<string>|null $programs null = every program
     * @return int the texture slot
     */
    public static function declareSampler(string $name, ?array $programs = null, bool $cube = false): int
    {
        self::assertName($name);
        if (isset(self::$uniforms[$name])) {
            throw new \InvalidArgumentException("Snippet sampler '{$name}' is already a uniform");
        }
        if (isset(self::$samplers[$name])) {
            return self::$samplers[$name];
        }
        if (count(self::$samplers) >= self::maxSamplers()) {
            throw new \InvalidArgumentException('Snippets can declare at most ' . self::maxSamplers() . ' samplers');
        }
        self::$samplerPrograms[$name] = $programs;
        if ($cube) {
            self::$cubeSamplers[$name] = true;
        }

        return self::$samplers[$name] = self::samplerSlot(count(self::$samplers));
    }

    /**
     * Give programs `sceneLinearDepth()` and `sceneDepthDelta()`: the depth of the opaque
     * scene behind a fragment, for what the transparent pass draws (soft particles,
     * water edges, decals). Takes a sampler of each program's budget. The renderer
     * copies the depth per frame while this is set, and a frame without a readable depth (MSAA,
     * a backend without VIO_FEATURE_RENDER_TARGET_DEPTH_SAMPLE) answers "far away". Vio family
     * only: a look that reads it registers a GL branch without.
     *
     * @param list<string>|null $programs null = every program
     */
    public static function requireSceneDepth(?array $programs = null): void
    {
        self::$sceneDepthPrograms = $programs;
    }

    public static function sceneDepthRequired(): bool
    {
        return self::$sceneDepthPrograms !== [];
    }

    private static function readsSceneDepth(string $variant): bool
    {
        return self::$sceneDepthPrograms === null || in_array($variant, self::$sceneDepthPrograms, true);
    }

    /** Ordinary samplers a program has left for snippets. */
    public static function samplerBudget(string $variant = self::BASE_VARIANT): int
    {
        $omit = $variant === self::BASE_VARIANT ? self::$baseOmissions : (self::$variants[$variant]['omit'] ?? []);
        $engine = self::engineSamplers() - (in_array(ShaderPath::ProbeGi, $omit, true) ? self::PROBE_SAMPLERS : 0);

        return self::samplerRegisters() - $engine - (self::readsSceneDepth($variant) ? 1 : 0);
    }

    /**
     * Whether a sampler is declared in a program.
     */
    private static function samplerIn(string $name, ?string $variant): bool
    {
        $programs = self::$samplerPrograms[$name] ?? null;

        return $programs === null || $variant === null || in_array($variant, $programs, true);
    }

    /** Refuse a declaration no D3D12 compile would take (error X4610, overlapping SRV ranges). */
    public static function assertSamplerBudget(): void
    {
        foreach ([self::BASE_VARIANT, ...self::variants()] as $variant) {
            $declared = count(array_filter(array_keys(self::$samplers), static fn (string $n): bool => self::samplerIn($n, $variant)));
            $budget = self::samplerBudget($variant);
            if ($declared > $budget) {
                $program = $variant === self::BASE_VARIANT ? 'the base program' : "variant '{$variant}'";
                throw new \InvalidArgumentException("Snippets declare {$declared} samplers in {$program}, it has room for {$budget}");
            }
        }
    }

    /** @return array<string, int> sampler name → texture slot */
    public static function samplers(): array
    {
        return self::$samplers;
    }

    /** Whether $name was declared as a samplerCube (its SetShaderTexture id names a cubemap). */
    public static function isCubeSampler(string $name): bool
    {
        return isset(self::$cubeSamplers[$name]);
    }

    /** The generated declarations of a family. */
    public static function uniformDeclarations(string $family = self::FAMILY_VIO, ?string $variant = null): string
    {
        $out = '';
        foreach (self::$uniforms as $name => $type) {
            $out .= "uniform {$type} {$name};\n";
        }
        if ($family === self::FAMILY_VIO) {
            foreach (self::$samplers as $name => $_) {
                if (self::samplerIn($name, $variant)) {
                    $type = isset(self::$cubeSamplers[$name]) ? 'samplerCube' : 'sampler2D';
                    $out .= "uniform {$type} {$name};\n";
                }
            }
        }

        return $out;
    }

    /**
     * Declare a uniform that each material fills from {@see Material::$params}; a
     * material without a value gets $default, so a draw never sees another
     * material's value. Uploaded with the material's other uniforms.
     *
     * @param int|float|list<float> $default
     */
    public static function declareMaterialParameter(string $name, string $type, int|float|array $default): void
    {
        self::declareUniform($name, $type);
        self::$materialParameters[$name] = $default;
    }

    /** @return array<string, int|float|list<float>> uniform → default */
    public static function materialParameters(): array
    {
        return self::$materialParameters;
    }

    /**
     * Give every mesh program `v_instance_params`, a flat vec3 of the fragment stage,
     * from {@see Command\DrawMesh::$params} or {@see InstanceParams}. Grass keeps
     * m[0].w for its hash: its x reads 0. Vio family only.
     */
    public static function enableInstanceParams(): void
    {
        self::$instanceParams = true;
    }

    public static function instanceParamsEnabled(): bool
    {
        return self::$instanceParams;
    }

    /**
     * Refuse a snippet name the engine's stages already use: on D3D12 it would be set
     * in one stage only, or in the wrong cbuffer slot, without any error.
     */
    public static function assertUniqueUniforms(string $vertexSource, string $fragmentSource): void
    {
        foreach ([...array_keys(self::$uniforms), ...array_keys(self::$samplers)] as $name) {
            $pattern = '/^\s*uniform\s+\w+\s+' . preg_quote($name, '/') . '\b/m';
            if (preg_match($pattern, $vertexSource) === 1 || preg_match($pattern, $fragmentSource) === 1) {
                throw new \InvalidArgumentException("Snippet uniform '{$name}' is already a uniform of the engine's mesh shader");
            }
        }
    }

    private static function assertName(string $name): void
    {
        if (preg_match('/^u_[a-z0-9_]+$/', $name) !== 1) {
            throw new \InvalidArgumentException("Snippet uniform name '{$name}' must look like u_snake_case");
        }
    }

    public static function hasVariants(): bool
    {
        return self::$variants !== [];
    }

    /** @return list<string> variant names, without the base program */
    public static function variants(): array
    {
        return array_keys(self::$variants);
    }

    public static function isLazyVariant(string $variant): bool
    {
        return self::$variants[$variant]['lazy'] ?? false;
    }

    /** The program a mode's fragments are drawn with. */
    public static function variantOf(int $mode): string
    {
        return self::$modeVariant[$mode] ?? self::BASE_VARIANT;
    }

    /**
     * The program run a mode's opaque draws are sorted into: its variant, or the base
     * program's for a variant defined with `keepOrder`.
     */
    public static function sortVariantOf(int $mode): string
    {
        $variant = self::$modeVariant[$mode] ?? self::BASE_VARIANT;
        return $variant !== self::BASE_VARIANT && self::$variants[$variant]['keepOrder'] ? self::BASE_VARIANT : $variant;
    }

    /**
     * The `#define`s of a program's fragment stage.
     *
     * @return list<string>
     */
    public static function variantDefines(string $variant = self::BASE_VARIANT): array
    {
        $omit = $variant === self::BASE_VARIANT ? self::$baseOmissions : (self::$variants[$variant]['omit'] ?? []);

        $defines = array_map(static fn (ShaderPath $path): string => $path->define(), $omit);
        if (self::readsSceneDepth($variant)) {
            $defines[] = 'PHPOLYGON_SCENE_DEPTH';
        }
        if (self::$instanceParams) {
            $defines[] = 'PHPOLYGON_INSTANCE_PARAMS';
        }

        return $defines;
    }

    /**
     * Materials drawn with a program that leaves out a path they need, as
     * `material id => [path, ...]`. Meant for a game's test suite.
     *
     * @return array<string, list<ShaderPath>>
     */
    public static function omissionViolations(): array
    {
        $violations = [];
        foreach (MaterialRegistry::ids() as $id) {
            $material = MaterialRegistry::get($id);
            if ($material === null) {
                continue;
            }
            $variant = $material->grass ? self::BASE_VARIANT : self::variantOf(ProcModeRegistry::resolve($id));
            $omit = $variant === self::BASE_VARIANT ? self::$baseOmissions : (self::$variants[$variant]['omit'] ?? []);
            foreach ($omit as $path) {
                if ($path->neededBy($material)) {
                    $violations[$id][] = $path;
                }
            }
        }

        return $violations;
    }

    public static function glslHelpers(string $family = self::FAMILY_VIO, ?string $variant = null): string
    {
        return self::assemble(
            self::$glslHelpers,
            self::REGION_GLSL_HELPERS,
            static fn (mixed $entry): string => self::pickFamily($entry, $family),
            $variant,
        );
    }

    public static function glslBranches(string $family = self::FAMILY_VIO, ?string $variant = null): string
    {
        $arms = [];
        foreach (self::modesIn(self::$glslBranch, self::REGION_GLSL_BRANCHES, $variant) as $mode) {
            $arm = self::pickFamily(self::$glslBranch[$mode], $family);
            if ($arm !== '') {
                $arms[] = $arm;
            }
        }

        return self::ladder($arms);
    }

    /**
     * Join branch arms into a ladder that opens with `if` and leaves the `} else` of
     * the mode-0 arm at its end, wherever the arms carried them. Arms that already
     * form such a ladder come back unchanged, byte for byte.
     *
     * @param list<string> $arms
     */
    private static function ladder(array $arms): string
    {
        if ($arms === []) {
            return '';
        }
        $close = "\n    } else\n";
        $out = '';
        foreach ($arms as $i => $arm) {
            if (preg_match('/\}\s*else\s*$/', $arm, $tail) === 1) {
                $close = $tail[0];
                $arm = substr($arm, 0, -strlen($tail[0]));
            }
            $arm = $i === 0
                ? preg_replace('/^(\s*)\}\s*else\s+if\b/', '$1if', $arm)
                : preg_replace('/^(\s*)if\b/', '$1} else if', $arm);
            $out .= $arm ?? '';
        }

        return $out . $close;
    }


    /**
     * Pick the per-family snippet for a GLSL entry, falling back to the VIO text
     * when the requested family has none. Accepts the raw store value ({@see assemble}
     * erases the entry shape to mixed) and returns '' for anything malformed.
     */
    private static function pickFamily(mixed $entry, string $family): string
    {
        if (!is_array($entry)) {
            return '';
        }
        $value = $entry[$family] ?? $entry[self::FAMILY_VIO] ?? '';

        return is_string($value) ? $value : '';
    }

    /**
     * The registered modes of a region in the declared order (falling back to
     * registration order). $variant selects one program's modes, null all of them.
     *
     * @param array<int, mixed> $store
     * @return list<int>
     */
    private static function modesIn(array $store, string $region, ?string $variant): array
    {
        $modes = [];
        foreach (self::$order[$region] ?? array_keys($store) as $mode) {
            if (isset($store[$mode]) && ($variant === null || self::variantOf($mode) === $variant)) {
                $modes[] = $mode;
            }
        }

        return $modes;
    }

    /**
     * Concatenate the registered snippets for a region, separator-free. Modes absent
     * from $store or contributing an empty string are skipped.
     *
     * @param array<int, mixed> $store
     */
    private static function assemble(array $store, string $region, callable $pick, ?string $variant): string
    {
        $out = '';
        foreach (self::modesIn($store, $region, $variant) as $mode) {
            $piece = $pick($store[$mode]);
            if (is_string($piece)) {
                $out .= $piece;
            }
        }

        return $out;
    }

    /**
     * Splice the assembled helpers + branches (+ post-color hook) into a base GLSL
     * fragment shader. $variant selects one program's modes (BASE_VARIANT = those no
     * variant claims); null takes every mode, which is what the one program of the
     * native-GL renderer needs.
     */
    public static function spliceGlsl(string $source, string $family = self::FAMILY_VIO, ?string $variant = null): string
    {
        $source = str_replace(self::UNIFORMS_SENTINEL, self::uniformDeclarations($family, $variant), $source);
        $source = str_replace(self::HELPERS_SENTINEL, self::libraries($family, $variant) . self::glslHelpers($family, $variant), $source);
        $source = str_replace(self::BRANCHES_SENTINEL, self::glslBranches($family, $variant), $source);
        $source = str_replace(self::POSTCOLOR_HELPERS_SENTINEL, self::postColorHelpers($family), $source);
        $source = str_replace(self::POSTCOLOR_SENTINEL, self::postColorCall($family), $source);
        // SURFACE is a prefix of SURFACE_HELPERS: the helpers go first.
        $source = str_replace(self::SURFACE_HELPERS_SENTINEL, self::surfaceHelpers($family), $source);
        $source = str_replace(self::SURFACE_SENTINEL, self::surfaceCall($family), $source);

        return $source;
    }


    public static function clear(): void
    {
        self::$textureUnits = null;
        self::$fetchUnits = null;
        self::$glslHelpers = [];
        self::$glslBranch = [];
        self::$postColorHelpers = null;
        self::$postColorCall = null;
        self::$surfaceHelpers = null;
        self::$surfaceCall = null;
        self::$surfaceCut = false;
        self::$order = [];
        self::$variants = [];
        self::$modeVariant = [];
        self::$variantsVersion++;
        self::$baseOmissions = [];
        self::$uniforms = [];
        self::$samplers = [];
        self::$samplerPrograms = [];
        self::$cubeSamplers = [];
        self::$sceneDepthPrograms = [];
        self::$libraries = [];
        self::$materialParameters = [];
        self::$instanceParams = false;
    }
}
