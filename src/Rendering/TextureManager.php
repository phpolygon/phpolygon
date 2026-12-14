<?php

declare(strict_types=1);

namespace PHPolygon\Rendering;

use RuntimeException;

/**
 * The texture manager games work with. This base class holds no textures and
 * uploads nothing; the engine's managers are {@see VioTextureManager} (php-vio)
 * and {@see \PHPolygon\Testing\NullTextureManager} (headless).
 */
class TextureManager
{
    protected string $basePath;

    public function __construct(string $basePath = '')
    {
        $this->basePath = rtrim($basePath, '/');
    }

    public function applySettings(GraphicsSettings $settings): void {}

    public function load(string $id, ?string $path = null): Texture
    {
        throw new RuntimeException(
            "Cannot load texture '{$id}': " . self::class . ' has no GPU backend. '
            . 'Use the manager of a running engine ($engine->textures).',
        );
    }

    /**
     * A texture from raw RGBA8 pixels (top row first), no file and no GD involved.
     * Null when this backend cannot take raw pixels.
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
        return null;
    }

    public function has(string $id): bool
    {
        return false;
    }

    public function unload(string $id): void {}

    public function clear(): void {}

    public function setBasePath(string $path): void
    {
        $this->basePath = rtrim($path, '/');
    }
}
