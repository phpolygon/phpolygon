<?php

declare(strict_types=1);

namespace PHPolygon\Rendering;

/**
 * Per-backend rendering conventions.
 *
 * Different GPU APIs disagree on three coordinate conventions that leak up into
 * engine and shader code:
 *
 *   1. Clip-space depth range — OpenGL maps NDC z to [-1, 1]; D3D11/D3D12, Metal
 *      and Vulkan use [0, 1]. The engine's {@see \PHPolygon\Math\Mat4} projection
 *      builders emit the OpenGL convention. When vio transpiles GLSL → HLSL it
 *      applies SPIRV-Cross' FIXUP_DEPTH_CONVENTION, so the *rasterised* depth is
 *      remapped for us on D3D — but any depth math the engine does in PHP (e.g.
 *      a shadow-compare reference) must know the target range itself.
 *   2. Framebuffer/render-target Y origin — OpenGL is bottom-left (y-up); D3D and
 *      Vulkan are top-left (y-down). Sampling a render target authored with the
 *      GL convention on a y-down backend needs a clip-Y flip.
 *   3. Shader source ingestion — only the OpenGL backend takes raw GLSL; every
 *      other vio backend must transpile (GLSL → SPIR-V → HLSL/MSL).
 *
 * Historically these were handled with scattered `vio_backend_name($ctx) === 'opengl'`
 * checks and an inline `$flipY = ($backend === 'd3d11' || 'd3d12')` in the CSM
 * path. This value object centralises that knowledge so a single place owns each
 * convention. Obtain one from the engine via {@see \PHPolygon\Engine::backendConventions()},
 * or directly with {@see self::forBackend()}.
 *
 * Backend names match {@see vio_backend_name()}:
 *   'opengl', 'd3d11', 'd3d12', 'metal', 'vulkan' (and 'unknown' when vio is
 *   unavailable — treated as OpenGL-like, the safe headless default).
 */
final class BackendConventions
{
    /** @var array<string, self> */
    private static array $cache = [];

    private function __construct(
        public readonly string $backend,
        private readonly bool $depthRaw = false,
    ) {
    }

    /** Conventions by backend name, for a depth buffer that holds (ndc_z + 1) / 2. */
    public static function forBackend(string $backend): self
    {
        $backend = strtolower($backend);

        return self::$cache[$backend] ??= new self($backend);
    }

    /**
     * Conventions of a live context. Only Metal is asked how it stores depth: php-vio
     * up to 2.39 hands GLSL clip z to Metal unremapped, so the depth buffer holds raw
     * ndc_z (and what lies at ndc_z < 0 is clipped); from 2.40 it remaps like D3D and
     * Vulkan and says so in vio_backend_info()['conventions']['clip_z_remap']. The
     * question is not put to other backends: vio_backend_info() takes ~200 ms on D3D12.
     */
    public static function forContext(\VioContext $ctx): self
    {
        $backend = strtolower(vio_backend_name($ctx));
        if ($backend !== 'metal') {
            return self::forBackend($backend);
        }
        $info = function_exists('vio_backend_info') ? vio_backend_info($ctx) : [];
        $conventions = is_array($info['conventions'] ?? null) ? $info['conventions'] : [];
        $raw = !((bool) ($conventions['clip_z_remap'] ?? false));

        return self::$cache[$backend . ($raw ? ':raw' : '')] ??= new self($backend, $raw);
    }

    /**
     * True when the depth buffer holds raw ndc_z instead of (ndc_z + 1) / 2: Metal
     * before php-vio 2.40. Passes that turn stored depth back into view depth read it.
     */
    public function depthStoredRaw(): bool
    {
        return $this->depthRaw;
    }

    public function name(): string
    {
        return $this->backend;
    }

    public function isOpenGL(): bool
    {
        return $this->backend === 'opengl' || $this->backend === 'unknown';
    }

    public function isDirect3D(): bool
    {
        return $this->backend === 'd3d11' || $this->backend === 'd3d12';
    }

    public function isMetal(): bool
    {
        return $this->backend === 'metal';
    }

    public function isVulkan(): bool
    {
        return $this->backend === 'vulkan';
    }

    /**
     * True when clip-space depth lands in [0, 1] (D3D/Metal/Vulkan), false for
     * OpenGL's [-1, 1]. Use when the engine computes depth values in PHP that
     * must agree with what the GPU stores.
     */
    public function depthZeroToOne(): bool
    {
        return !$this->isOpenGL();
    }

    /**
     * True when the backend's render-target Y origin is top-left (D3D/Metal),
     * so a render target authored with the GL (bottom-left) convention must have
     * its sample/clip Y flipped. False for OpenGL.
     *
     * Metal behaves like D3D here — php-vio test 089 documents that a render
     * target sampled with GL-style UVs comes out V-flipped on Metal (row 0 = NDC
     * top), so shadow-map lookups and cubemap face captures must flip clip-Y
     * exactly as on D3D. Vulkan too: php-vio's Vulkan 3D path (>= 2.21) appends
     * y = -y to every vertex stage, so row 0 is NDC top as well (php-vio test 123).
     */
    public function flipRenderTargetClipY(): bool
    {
        return $this->isDirect3D() || $this->isMetal() || $this->isVulkan();
    }

    /**
     * The vio shader-source format constant for this backend. OpenGL ingests raw
     * GLSL ({@see VIO_SHADER_GLSL_RAW}); every other backend must transpile
     * ({@see VIO_SHADER_GLSL}). Centralises the former scattered
     * `vio_backend_name($ctx) === 'opengl'` checks.
     */
    public function shaderSourceFormat(): int
    {
        return $this->isOpenGL() ? VIO_SHADER_GLSL_RAW : VIO_SHADER_GLSL;
    }

    /**
     * The engine's GLSL as this backend's compiler takes it. The sources are
     * written with the Vulkan built-in gl_InstanceIndex (storage-buffer instancing,
     * GPU skinning); a raw OpenGL compile only knows gl_InstanceID. The two differ
     * by the base instance alone, so a draw of these programs must keep firstInstance
     * at 0 (the engine's indirect-argument kernels write 0). Every other backend gets
     * the source unchanged.
     */
    public function shaderSource(string $source): string
    {
        return $this->isOpenGL() ? str_replace('gl_InstanceIndex', 'gl_InstanceID', $source) : $source;
    }
}
