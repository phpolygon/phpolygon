<?php

declare(strict_types=1);

namespace PHPolygon\Rendering;

use GL\Texture\Texture2D;
use PHPolygon\Runtime\PerfProfiler;
use RuntimeException;

class TextureManager
{
    /** @var array<string, Texture> */
    private array $textures = [];

    private string $basePath;

    /**
     * Live texture-quality settings: anisotropy (1, 2, 4, 8, 16) and LOD bias.
     * These are applied at upload time inside load(); applySettings() updates
     * the values for subsequent loads but does not touch existing textures.
     */
    private int $anisotropy = 4;
    private float $lodBias = 0.0;

    public function __construct(string $basePath = '')
    {
        $this->basePath = rtrim($basePath, '/');
    }

    public function applySettings(GraphicsSettings $settings): void
    {
        $this->anisotropy = max(1, $settings->anisotropy);
        $this->lodBias = $settings->textureQuality->lodBias();
    }

    public function load(string $id, ?string $path = null): Texture
    {
        if (isset($this->textures[$id])) {
            return $this->textures[$id];
        }

        $filePath = $path ?? ($this->basePath ? $this->basePath . '/' . $id : $id);

        if (!file_exists($filePath)) {
            throw new RuntimeException("Texture file not found: {$filePath}");
        }

        $tex2d = Texture2D::fromDisk($filePath);
        $width = $tex2d->width();
        $height = $tex2d->height();

        PerfProfiler::begin('texture.upload');

        // Create OpenGL texture
        $glId = 0;
        glGenTextures(1, $glId);
        $texId = $glId;
        glBindTexture(GL_TEXTURE_2D, $texId);

        glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_MIN_FILTER, GL_LINEAR);
        glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_MAG_FILTER, GL_LINEAR);
        glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_WRAP_S, GL_CLAMP_TO_EDGE);
        glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_WRAP_T, GL_CLAMP_TO_EDGE);

        // Texture-quality bias: positive bias selects smaller mip levels.
        if ($this->lodBias > 0.0 && defined('GL_TEXTURE_LOD_BIAS')) {
            /** @var int $lodBiasPname */
            $lodBiasPname = constant('GL_TEXTURE_LOD_BIAS');
            @glTexParameterf(GL_TEXTURE_2D, $lodBiasPname, $this->lodBias);
        }
        // Anisotropic filtering, requires GL_EXT_texture_filter_anisotropic
        // (4.6+ core: GL_TEXTURE_MAX_ANISOTROPY). Suppressed on drivers
        // without the extension via @-silencing rather than a feature probe -
        // a missing constant would just be a no-op at the GL level.
        if ($this->anisotropy > 1 && defined('GL_TEXTURE_MAX_ANISOTROPY')) {
            /** @var int $anisoPname */
            $anisoPname = constant('GL_TEXTURE_MAX_ANISOTROPY');
            @glTexParameterf(GL_TEXTURE_2D, $anisoPname, (float)$this->anisotropy);
        }

        glTexImage2D(
            GL_TEXTURE_2D,
            0,
            GL_RGBA,
            $width,
            $height,
            0,
            $tex2d->channels() === 4 ? GL_RGBA : GL_RGB,
            GL_UNSIGNED_BYTE,
            $tex2d->buffer()
        );

        glBindTexture(GL_TEXTURE_2D, 0);

        PerfProfiler::end();

        $texture = new Texture($texId, $width, $height, $filePath);
        $this->textures[$id] = $texture;
        return $texture;
    }

    /**
     * A texture from raw RGBA8 pixels (top row first), no file and no GD involved.
     * Null when this backend cannot take raw pixels; the base GL manager cannot,
     * and its 3D renderer samples no material textures anyway.
     */
    public function loadRgba(string $id, int $width, int $height, string $rgba): ?Texture
    {
        return null;
    }

    /**
     * Whether this backend can upload textures in a native sRGB format
     * (php-vio with VIO_FEATURE_TEXTURE_SRGB). Without it every texture is
     * sampled as stored, and the sRGB requests below fall back to that.
     */
    public function srgbAvailable(): bool
    {
        return false;
    }

    /**
     * Upload the sRGB version of a texture file ahead of its first use: the one
     * materials with {@see Material::$albedoSrgb} / {@see Material::$emissionSrgb}
     * sample, without a linear upload beside it. Without such a call it is made
     * on first use. False when the backend has no sRGB textures or the file does
     * not load; the materials then sample the linear upload.
     */
    public function loadSrgb(string $id, ?string $path = null): bool
    {
        return false;
    }

    /**
     * {@see loadRgba()} for sRGB-encoded pixels: the pixels are not kept after an
     * upload, so a raw image that materials are to sample as sRGB has to come in
     * through here (a plate loaded with loadRgba() stays linear). Where the
     * backend has no sRGB textures this is loadRgba(). False when the backend
     * takes no raw pixels.
     */
    public function loadRgbaSrgb(string $id, int $width, int $height, string $rgba): bool
    {
        return $this->loadRgba($id, $width, $height, $rgba) !== null;
    }

    public function get(string $id): ?Texture
    {
        return $this->textures[$id] ?? null;
    }

    public function has(string $id): bool
    {
        return isset($this->textures[$id]);
    }

    public function unload(string $id): void
    {
        if (isset($this->textures[$id])) {
            $tex = $this->textures[$id];
            $glId = $tex->glId;
            glDeleteTextures(1, $glId);
            unset($this->textures[$id]);
        }
    }

    public function clear(): void
    {
        foreach (array_keys($this->textures) as $id) {
            $this->unload($id);
        }
    }

    public function setBasePath(string $path): void
    {
        $this->basePath = rtrim($path, '/');
    }
}
