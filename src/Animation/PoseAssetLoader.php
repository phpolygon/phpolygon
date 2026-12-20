<?php

declare(strict_types=1);

namespace PHPolygon\Animation;

/**
 * Reads `*.pose.json` files ({@see PoseDocument}) and registers their rigs and clips in
 * {@see PoseLibrary}.
 */
final class PoseAssetLoader
{
    public const SUFFIX = '.pose.json';

    /** Read one file and register it. */
    public static function loadFile(string $path): PoseDocument
    {
        $json = is_file($path) ? file_get_contents($path) : false;
        if ($json === false) {
            throw new \RuntimeException("PoseAssetLoader: cannot read '{$path}'");
        }
        try {
            $document = PoseDocument::fromJson($json);
        } catch (\InvalidArgumentException $e) {
            throw new \InvalidArgumentException("{$path}: {$e->getMessage()}", 0, $e);
        }
        $document->register();
        return $document;
    }

    /**
     * Load every `*.pose.json` directly in $dir, in file name order. A file that fails, or
     * repeats the id of an earlier one, goes to $onError and is skipped; without $onError
     * the exception is thrown.
     *
     * @param (callable(string, \Throwable): void)|null $onError
     * @return array<string, PoseDocument> id => document
     */
    public static function registerAll(string $dir, ?callable $onError = null): array
    {
        $documents = [];
        $files = [];
        foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $file) {
            if (str_ends_with($file, self::SUFFIX)) {
                $files[] = rtrim($dir, '/\\') . '/' . $file;
            }
        }
        foreach ($files as $path) {
            try {
                $json = file_get_contents($path);
                $document = PoseDocument::fromJson($json === false ? '' : $json);
                if (isset($documents[$document->id])) {
                    throw new \InvalidArgumentException("{$path}: id '{$document->id}' is already taken");
                }
                $document->register();
                $documents[$document->id] = $document;
            } catch (\Throwable $e) {
                if ($onError === null) {
                    throw $e;
                }
                $onError($path, $e);
            }
        }
        return $documents;
    }
}
