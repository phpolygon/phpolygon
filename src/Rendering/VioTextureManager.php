<?php

declare(strict_types=1);

namespace PHPolygon\Rendering;

use PHPolygon\Log\Log;
use PHPolygon\Runtime\PerfProfiler;
use RuntimeException;
use VioContext;
use VioTexture;

class VioTextureManager extends TextureManager
{
    /** @var array<string, Texture> */
    private array $vioManagedTextures = [];

    /** @var array<string, VioTexture> */
    private array $vioTextureObjects = [];

    private string $vioBasePath;
    private int $nextId = 1;
    private ?VioRenderer2D $renderer = null;

    /** Anisotropic filtering level (1..16) applied to textures loaded from now on; follows GraphicsSettings. */
    private int $anisotropy = 4;

    /**
     * Mip levels dropped from KTX2 textures loaded from now on (TextureQuality:
     * Full 0, Half 1, Quarter 2). A pre-built chain lets the tier cut upload
     * size and VRAM at the source instead of only biasing the sampler.
     */
    private int $ktx2MipOffset = 0;

    /** Whether this context can take KTX2 containers (php-vio >= 2.18); probed once. */
    private ?bool $ktx2Available = null;

    private int $removals = 0;

    /**
     * sRGB uploads, apart from the linear ones: one id can be a colour map of one
     * material and data (a normal map, a mask) of another. Never registered with
     * the 2D renderer, which draws stored values into a display-referred target.
     *
     * @var array<string, VioTexture>
     */
    private array $srgbObjects = [];

    /** @var array<string, string> the path each file upload was asked with (not its .ktx2 sibling) */
    private array $sourcePaths = [];

    /** @var array<string, true> ids whose sRGB upload was refused (tried and logged once) */
    private array $srgbRefused = [];

    private ?bool $srgbSupport = null;

    public function __construct(
        private readonly VioContext $ctx,
        string $basePath = '',
    ) {
        parent::__construct($basePath);
        $this->vioBasePath = rtrim($basePath, '/');
    }

    public function setRenderer(VioRenderer2D $renderer): void
    {
        $this->renderer = $renderer;
    }

    public function load(string $id, ?string $path = null): Texture
    {
        if (isset($this->vioManagedTextures[$id])) {
            return $this->vioManagedTextures[$id];
        }

        $filePath = $path ?? $this->sourcePath($id);

        if (!file_exists($filePath)) {
            throw new RuntimeException("Texture file not found: {$filePath}");
        }

        PerfProfiler::begin('texture.upload');
        try {
            // A .ktx2 sibling wins over the source image: it carries the finished
            // mip chain (no driver-side generation) and usually BC-compressed
            // pixels, so the upload is a fraction of the PNG's and the
            // texture-quality tier can drop whole levels. Falls back to the
            // image when the container or its format is not supported here.
            $ktx2 = $this->ktx2Sibling($filePath);
            if ($ktx2 !== null) {
                $vioTex = $this->loadKtx2($ktx2);
                if ($vioTex !== null) {
                    $this->sourcePaths[$id] = $filePath;
                    return $this->register($id, $vioTex, $ktx2);
                }
            }

            // Mip chain + anisotropic filtering: without mips a texture seen at
            // a distance (sign plates, nameplates, decals) aliases into a
            // shimmer as the sampler skips across texels; the driver's mip
            // selection plus anisotropy keeps oblique views crisp instead of
            // smeared. Both keys are honoured from php-vio 2.9 on (mip chains
            // on D3D12 from 2.10) and are silently ignored by older builds,
            // which then behave exactly as before.
            $vioTex = vio_texture($this->ctx, [
                'file' => $filePath,
                'mipmaps' => true,
                'anisotropy' => $this->anisotropy,
            ]);
            if ($vioTex === false) {
                throw new RuntimeException("Failed to load texture via vio: {$filePath}");
            }

            $this->sourcePaths[$id] = $filePath;
            return $this->register($id, $vioTex, $filePath);
        } finally {
            PerfProfiler::end();
        }
    }

    /**
     * Clamped, so a mip of a plate never wraps its opposite edge in. php-vio
     * builds the mip chain.
     */
    public function loadRgba(string $id, int $width, int $height, string $rgba): ?Texture
    {
        if (isset($this->vioManagedTextures[$id])) {
            return $this->vioManagedTextures[$id];
        }

        PerfProfiler::begin('texture.upload');
        try {
            $vioTex = vio_texture($this->ctx, [
                'data' => $rgba,
                'width' => $width,
                'height' => $height,
                'wrap' => VIO_WRAP_CLAMP,
                'mipmaps' => true,
                'anisotropy' => $this->anisotropy,
            ]);
            if ($vioTex === false) {
                return null;
            }
            $this->clampedIds[$id] = true;
            return $this->register($id, $vioTex, "rgba://{$id}");
        } finally {
            PerfProfiler::end();
        }
    }

    private function sourcePath(string $id): string
    {
        return $this->sourcePaths[$id] ?? ($this->vioBasePath !== '' ? $this->vioBasePath . '/' . $id : $id);
    }

    public function srgbAvailable(): bool
    {
        return $this->srgbSupport ??= defined('VIO_FEATURE_TEXTURE_SRGB')
            && vio_supports_feature($this->ctx, (int) constant('VIO_FEATURE_TEXTURE_SRGB'));
    }

    public function loadSrgb(string $id, ?string $path = null): bool
    {
        if (!$this->srgbAvailable()) {
            return false;
        }
        if ($path !== null) {
            unset($this->srgbRefused[$id]);
        }
        return isset($this->srgbObjects[$id]) || $this->uploadSrgbFile($id, $path) !== null;
    }

    public function loadRgbaSrgb(string $id, int $width, int $height, string $rgba): bool
    {
        if (!$this->srgbAvailable()) {
            return $this->loadRgba($id, $width, $height, $rgba) !== null;
        }
        if (isset($this->srgbObjects[$id])) {
            return true;
        }

        PerfProfiler::begin('texture.upload');
        try {
            $vioTex = vio_texture($this->ctx, [
                'data' => $rgba,
                'width' => $width,
                'height' => $height,
                'wrap' => VIO_WRAP_CLAMP,
                'mipmaps' => true,
                'anisotropy' => $this->anisotropy,
                'srgb' => true,
            ]);
            if ($vioTex === false) {
                return false;
            }
            $this->clampedIds[$id] = true;
            $this->srgbObjects[$id] = $vioTex;
            unset($this->srgbRefused[$id]);
            return true;
        } finally {
            PerfProfiler::end();
        }
    }

    /**
     * The sRGB upload of $id, made from its file on first need. Null when the
     * backend has no sRGB textures, the id has no file (a loadRgba() plate) or
     * the upload is refused: the caller then takes {@see vioTexture()}.
     */
    public function srgbTexture(string $id): ?VioTexture
    {
        if (isset($this->srgbObjects[$id])) {
            return $this->srgbObjects[$id];
        }
        if (isset($this->srgbRefused[$id]) || !$this->srgbAvailable()) {
            return null;
        }
        return $this->uploadSrgbFile($id, null);
    }

    /** Whether an sRGB upload of $id is alive. */
    public function hasSrgb(string $id): bool
    {
        return isset($this->srgbObjects[$id]);
    }

    private function uploadSrgbFile(string $id, ?string $path): ?VioTexture
    {
        if ($path === null && isset($this->vioManagedTextures[$id]) && !isset($this->sourcePaths[$id])) {
            $this->srgbRefused[$id] = true;
            Log::warning("texture '{$id}' holds raw pixels uploaded linear; use loadRgbaSrgb() to sample it as sRGB");
            return null;
        }
        $filePath = $path ?? $this->sourcePath($id);
        if (!file_exists($filePath)) {
            return null;
        }

        PerfProfiler::begin('texture.upload');
        try {
            $vioTex = null;
            $ktx2 = $this->ktx2Sibling($filePath);
            if ($ktx2 !== null) {
                $vioTex = $this->loadKtx2($ktx2, true);
            }
            if ($vioTex === null) {
                $loaded = @vio_texture($this->ctx, [
                    'file' => $filePath,
                    'mipmaps' => true,
                    'anisotropy' => $this->anisotropy,
                    'srgb' => true,
                ]);
                if ($loaded === false) {
                    $this->srgbRefused[$id] = true;
                    Log::warning("texture '{$id}' could not be uploaded as sRGB, it is sampled as stored: {$filePath}");
                    return null;
                }
                $vioTex = $loaded;
            }
            $this->sourcePaths[$id] = $filePath;
            return $this->srgbObjects[$id] = $vioTex;
        } finally {
            PerfProfiler::end();
        }
    }

    private function register(string $id, VioTexture $vioTex, string $filePath): Texture
    {
        $textureId = $this->nextId++;
        $this->vioTextureObjects[$id] = $vioTex;

        $size = function_exists('vio_texture_size') ? vio_texture_size($vioTex) : [0, 0];
        $texture = new Texture($textureId, $size[0], $size[1], $filePath);
        $this->vioManagedTextures[$id] = $texture;

        if ($this->renderer !== null) {
            $this->renderer->registerVioTexture($textureId, $vioTex);
        }

        return $texture;
    }

    /**
     * The .ktx2 file that stands in for an image path (same directory and stem),
     * or null when there is none. A path that already names a .ktx2 is returned
     * as is.
     */
    public static function ktx2Sibling(string $imagePath): ?string
    {
        if (preg_match('/\.ktx2$/i', $imagePath) === 1) {
            return is_file($imagePath) ? $imagePath : null;
        }
        $candidate = preg_replace('/\.(png|jpe?g|tga|bmp|gif|psd)$/i', '.ktx2', $imagePath, 1, $replaced);
        if ($candidate === null || $replaced !== 1 || !is_file($candidate)) {
            return null;
        }
        return $candidate;
    }

    /** True when the runtime can create textures from KTX2 containers (php-vio >= 2.18). */
    public function ktx2Available(): bool
    {
        return $this->ktx2Available ??= function_exists('vio_texture_ktx2');
    }

    /**
     * Upload a KTX2 container with the current tier's mip offset. Null when the
     * runtime cannot take it (older php-vio, unsupported format or backend), so
     * the caller falls back to the source image; a warning from php-vio is
     * swallowed here because the fallback is the intended answer. A container
     * with zlib supercompression is inflated first ({@see Ktx2Container::inflate()}),
     * since php-vio only takes plain ones. With $srgb an _SRGB container gets a
     * native sRGB texture; a UNORM one declares linear data and stays so.
     */
    private function loadKtx2(string $path, bool $srgb = false): ?VioTexture
    {
        if (!$this->ktx2Available()) {
            return null;
        }
        $bytes = @file_get_contents($path);
        if ($bytes === false || $bytes === '') {
            return null;
        }
        $bytes = Ktx2Container::inflate($bytes);
        if ($bytes === null) {
            return null;
        }
        $options = [
            'filter' => VIO_FILTER_LINEAR,
            'wrap' => VIO_WRAP_REPEAT,
            'anisotropy' => $this->anisotropy,
            'mip_offset' => $this->ktx2MipOffset,
            'mipmaps' => true,
        ];
        if ($srgb) {
            $options['srgb'] = true;
            if (!Ktx2Container::isSrgb($bytes)) {
                Log::warning("KTX2 texture asked for as sRGB declares a linear format and stays linear (write it as an _SRGB format): {$path}");
            }
        }
        $tex = @vio_texture_ktx2($this->ctx, $bytes, $options);
        return $tex === false ? null : $tex;
    }

    /**
     * The GPU texture behind a loaded id: the one upload with the mip chain,
     * anisotropy and (when present) the KTX2 container. The 3D renderer binds
     * this object instead of decoding the file a second time.
     */
    public function vioTexture(string $id): ?VioTexture
    {
        return $this->vioTextureObjects[$id] ?? null;
    }

    public function get(string $id): ?Texture
    {
        return $this->vioManagedTextures[$id] ?? null;
    }

    public function has(string $id): bool
    {
        return isset($this->vioManagedTextures[$id]);
    }

    /** @var array<string, true> textures created clamped to the edge (loadRgba) */
    private array $clampedIds = [];

    /**
     * Whether texture $id was created clamped to the edge (plates, signs: loadRgba)
     * rather than repeating - a reader that brings its own sampler, such as the
     * bindless table, picks the matching wrap mode.
     */
    public function isClamped(string $id): bool
    {
        return isset($this->clampedIds[$id]);
    }

    public function unload(string $id): void
    {
        $texture = $this->vioManagedTextures[$id] ?? null;
        if ($texture !== null) {
            $this->renderer?->unregisterVioTexture($texture->glId);
        }
        unset($this->vioTextureObjects[$id], $this->srgbObjects[$id], $this->sourcePaths[$id], $this->srgbRefused[$id]);
        unset($this->vioManagedTextures[$id], $this->clampedIds[$id]);
        $this->removals++;
    }

    public function clear(): void
    {
        foreach ($this->vioManagedTextures as $texture) {
            $this->renderer?->unregisterVioTexture($texture->glId);
        }
        $this->vioTextureObjects = [];
        $this->vioManagedTextures = [];
        $this->srgbObjects = [];
        $this->sourcePaths = [];
        $this->srgbRefused = [];
        $this->removals++;
    }

    /**
     * Counts removals. A holder of VioTexture objects (the 3D renderer's cache)
     * drops them when this changed, else the GPU memory stays taken.
     */
    public function removals(): int
    {
        return $this->removals;
    }

    public function setBasePath(string $path): void
    {
        $this->vioBasePath = rtrim($path, '/');
        parent::setBasePath($path);
    }

    /**
     * Apply graphics settings to the vio sampler state.
     *
     * Vio handles the sampler internally; the only knob exposed at PHP level
     * is the optional vio_set_default_anisotropy() helper (where it exists).
     * The base TextureManager already stores the values for any future
     * texture-resize work, so we delegate first and then attempt the vio call.
     */
    public function applySettings(GraphicsSettings $settings): void
    {
        parent::applySettings($settings);

        // Textures loaded from here on pick up the new level; already-uploaded
        // ones keep theirs (vio samplers are baked at creation).
        $this->anisotropy = max(1, min(16, $settings->anisotropy));
        // KTX2 chains: the tier's LOD bias becomes whole levels dropped at upload.
        $this->ktx2MipOffset = max(0, (int) round($settings->textureQuality->lodBias()));

        if (function_exists('vio_set_default_anisotropy')) {
            try {
                @vio_set_default_anisotropy($this->ctx, $settings->anisotropy);
            } catch (\Throwable $e) {
                // Older vio builds may not expose this helper - ignore.
            }
        }
    }
}
