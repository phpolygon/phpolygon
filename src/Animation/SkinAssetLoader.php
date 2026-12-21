<?php

declare(strict_types=1);

namespace PHPolygon\Animation;

/** Reads and writes `*.skin.json` files ({@see SkinDocument}). */
final class SkinAssetLoader
{
    public const SUFFIX = '.skin.json';

    /** @throws \InvalidArgumentException naming the file when the document is not valid */
    public static function loadFile(string $path): SkinDocument
    {
        $json = is_file($path) ? file_get_contents($path) : false;
        if ($json === false) {
            throw new \RuntimeException("SkinAssetLoader: cannot read '{$path}'");
        }
        try {
            return SkinDocument::fromJson($json);
        } catch (\InvalidArgumentException $e) {
            throw new \InvalidArgumentException("{$path}: {$e->getMessage()}", 0, $e);
        }
    }

    public static function saveFile(string $path, SkinDocument $document): void
    {
        if (file_put_contents($path, $document->toJson() . "\n") === false) {
            throw new \RuntimeException("SkinAssetLoader: cannot write '{$path}'");
        }
    }
}
