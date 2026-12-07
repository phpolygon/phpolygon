<?php

declare(strict_types=1);

namespace PHPolygon\Content;

/**
 * Finds the content packs installed next to a game.
 *
 * Layout: `<root>/<id>/pack.json`, where the manifest holds at least
 * `{"id": "<id>"}` (the folder name) and optionally `"steamAppId"`.
 *
 * Finding a pack says nothing about the right to use it - the game decides that,
 * for example with {@see \PHPolygon\Platform\SteamSession::isDlcInstalled()}.
 */
final class ContentPacks
{
    public const string MANIFEST = 'pack.json';

    private function __construct() {}

    /**
     * Where packs belong: next to the shipped binary in a packaged game (outside
     * the PHAR, so they can be installed on their own), under the project root
     * otherwise.
     */
    public static function directory(string $projectRoot, string $folder = 'dlc'): string
    {
        $phar = \Phar::running(false);
        $base = $phar !== '' ? dirname($phar) : rtrim($projectRoot, '/\\');

        return $base . '/' . $folder;
    }

    /**
     * Every readable pack under $root, keyed by id and sorted by it. A broken
     * pack is left out and reported - it must not keep the game from starting.
     *
     * @param ?callable(string $directory, string $reason): void $onError
     * @return array<string, ContentPack>
     */
    public static function discover(string $root, ?callable $onError = null): array
    {
        if (!is_dir($root)) {
            return [];
        }

        $packs = [];
        foreach (scandir($root) ?: [] as $name) {
            $directory = rtrim($root, '/\\') . '/' . $name;
            $manifest = $directory . '/' . self::MANIFEST;
            if ($name === '.' || $name === '..' || !is_file($manifest)) {
                continue;
            }

            $data = json_decode((string) file_get_contents($manifest), true);
            $appId = is_array($data) ? ($data['steamAppId'] ?? null) : null;
            $reason = match (true) {
                !is_array($data) => self::MANIFEST . ' is not valid JSON',
                ($data['id'] ?? null) !== $name => '"id" must equal the folder name',
                $appId !== null && (!is_int($appId) || $appId <= 0) => '"steamAppId" must be a positive integer',
                default => null,
            };
            if ($reason !== null) {
                if ($onError !== null) {
                    $onError($directory, $reason);
                }
                continue;
            }

            /** @var array<array-key, mixed> $data */
            $packs[$name] = new ContentPack($name, $directory, is_int($appId) ? $appId : null, $data);
        }
        ksort($packs);

        return $packs;
    }
}
