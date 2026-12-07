<?php

declare(strict_types=1);

namespace PHPolygon\Content;

/**
 * One installed content pack: a directory with a `pack.json` manifest, shipped
 * apart from the game itself (an add-on, a DLC depot, a mod folder).
 *
 * The engine only knows the identity of a pack. Everything else the manifest
 * says is the game's business and stays readable through {@see $data}.
 */
final readonly class ContentPack
{
    /**
     * @param ?int $steamAppId the Steam app that owns this pack, null for a free one
     * @param array<array-key, mixed> $data the whole decoded manifest
     */
    public function __construct(
        public string $id,
        public string $directory,
        public ?int $steamAppId = null,
        public array $data = [],
    ) {}

    /**
     * Absolute path of a file or folder inside the pack.
     *
     * @throws \InvalidArgumentException for a path that could leave the pack
     */
    public function path(string $relative): string
    {
        $relative = str_replace('\\', '/', $relative);
        if ($relative === '' || $relative[0] === '/' || str_contains($relative, ':')
            || in_array('..', explode('/', $relative), true)) {
            throw new \InvalidArgumentException("Not a path inside content pack \"{$this->id}\": \"{$relative}\"");
        }

        return $this->directory . '/' . $relative;
    }
}
