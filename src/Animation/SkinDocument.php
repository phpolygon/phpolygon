<?php

declare(strict_types=1);

namespace PHPolygon\Animation;

use PHPolygon\Geometry\MeshData;
use PHPolygon\Geometry\SkinnedMeshData;

/**
 * The skin weights of one mesh against one rig, as data. Read from and written to versioned JSON
 * (`*.skin.json`, {@see SkinAssetLoader}), so an editor can author what a game skins with.
 *
 * The document does not hold the mesh: it names it (`mesh.source` `asset` = a project mesh asset,
 * `code` = a mesh a generator makes at run time) and records how many vertices that mesh has, so a
 * changed mesh is noticed instead of silently mis-skinned. `rig` names the {@see PoseDocument}
 * whose joints the weights refer to.
 *
 * Weights are sparse: a vertex that is not listed binds with weight 1 to `fallback`. A listed
 * vertex has one to four joints with positive weights that sum to 1, which is exactly what
 * {@see SkinnedMeshData} can carry, so what is saved is what is drawn.
 */
final class SkinDocument
{
    public const VERSION = 1;
    public const INFLUENCES = SkinnedMeshData::INFLUENCES;
    public const SOURCES = ['asset', 'code'];

    /**
     * @param array<int, array<string, float>> $weights vertex index => joint name => weight (listed vertices only)
     */
    public function __construct(
        public readonly string $id,
        public readonly string $rig,
        public readonly string $meshSource,
        public readonly string $meshName,
        public readonly int $vertexCount,
        public readonly string $fallback,
        public readonly array $weights = [],
    ) {
        if (!in_array($meshSource, self::SOURCES, true)) {
            self::fail('mesh.source', "must be one of 'asset', 'code'");
        }
        if ($id === '' || $rig === '' || $meshName === '') {
            self::fail('id', "'id', 'rig' and the mesh name must not be empty");
        }
        if ($vertexCount < 1) {
            self::fail('vertexCount', 'must be at least 1');
        }
        if ($fallback === '') {
            self::fail('fallback', 'must name a joint');
        }
        foreach ($weights as $vertex => $joints) {
            $path = "weights[v={$vertex}]";
            if ($vertex < 0 || $vertex >= $vertexCount) {
                self::fail("{$path}.v", "must be 0..{$vertexCount}");
            }
            if ($joints === [] || count($joints) > self::INFLUENCES) {
                self::fail("{$path}.w", 'needs 1 to ' . self::INFLUENCES . ' joints (at most ' . self::INFLUENCES . ' per vertex)');
            }
            $sum = 0.0;
            foreach ($joints as $joint => $weight) {
                if ((string) $joint === '') {
                    self::fail("{$path}.w", 'a joint name must not be empty');
                }
                if (!is_finite($weight) || $weight <= 0.0 || $weight > 1.0) {
                    self::fail("{$path}.w.{$joint}", 'must be a positive number up to 1');
                }
                $sum += $weight;
            }
            if (abs($sum - 1.0) > 1e-4) {
                self::fail("{$path}.w", 'weights must sum to 1, got ' . $sum);
            }
        }
    }

    /**
     * Every vertex's influences, fallback included.
     *
     * @return list<array<string, float>>
     */
    public function influences(): array
    {
        $all = [];
        for ($v = 0; $v < $this->vertexCount; $v++) {
            $all[] = $this->weights[$v] ?? [$this->fallback => 1.0];
        }
        return $all;
    }

    /**
     * Build from a full per-vertex list; vertices that only say "all weight on the fallback joint"
     * are left out of the document.
     *
     * @param list<array<string, float>> $influences
     */
    public static function fromInfluences(
        string $id,
        string $rig,
        string $meshSource,
        string $meshName,
        array $influences,
        string $fallback,
    ): self {
        $weights = [];
        foreach ($influences as $vertex => $joints) {
            if (count($joints) === 1 && isset($joints[$fallback]) && abs($joints[$fallback] - 1.0) < 1e-9) {
                continue;
            }
            $weights[(int) $vertex] = $joints;
        }
        return new self($id, $rig, $meshSource, $meshName, count($influences), $fallback, $weights);
    }

    /**
     * @throws \InvalidArgumentException when the mesh is not the one these weights were made for or a joint is missing
     */
    public function toSkinnedMesh(MeshData $mesh, PoseRig $rig): SkinnedMeshData
    {
        if ($mesh->vertexCount() !== $this->vertexCount) {
            throw new \InvalidArgumentException(
                "SkinDocument '{$this->id}': the mesh has {$mesh->vertexCount()} vertices, the weights were made for {$this->vertexCount}",
            );
        }
        $this->assertJointsIn($rig);
        return SkinnedMeshData::fromInfluences($mesh, $this->influences(), $rig);
    }

    /** @throws \InvalidArgumentException naming the first joint the rig lacks */
    public function assertJointsIn(PoseRig $rig): void
    {
        $names = [$this->fallback => true];
        foreach ($this->weights as $joints) {
            foreach (array_keys($joints) as $joint) {
                $names[(string) $joint] = true;
            }
        }
        foreach (array_keys($names) as $joint) {
            if (!$rig->has((string) $joint)) {
                throw new \InvalidArgumentException("SkinDocument '{$this->id}': joint '{$joint}' is not in the rig '{$this->rig}'");
            }
        }
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $weights = [];
        $vertices = array_keys($this->weights);
        sort($vertices);
        foreach ($vertices as $v) {
            $weights[] = ['v' => $v, 'w' => $this->weights[$v]];
        }
        return [
            '_version' => self::VERSION,
            'id' => $this->id,
            'rig' => $this->rig,
            'mesh' => ['source' => $this->meshSource, 'name' => $this->meshName],
            'vertexCount' => $this->vertexCount,
            'fallback' => $this->fallback,
            'weights' => $weights,
        ];
    }

    public function toJson(): string
    {
        return json_encode(
            $this->toArray(),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
        );
    }

    public static function fromJson(string $json): self
    {
        try {
            $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException('SkinDocument: invalid JSON: ' . $e->getMessage(), 0, $e);
        }
        return self::fromArray(is_array($data) ? $data : []);
    }

    /**
     * @param array<mixed> $data
     * @throws \InvalidArgumentException naming the offending path
     */
    public static function fromArray(array $data): self
    {
        if (($data['_version'] ?? null) !== self::VERSION) {
            self::fail('_version', 'must be ' . self::VERSION);
        }
        self::onlyKeys($data, '', ['_version', 'id', 'rig', 'mesh', 'vertexCount', 'fallback', 'weights']);
        $id = $data['id'] ?? null;
        $rig = $data['rig'] ?? null;
        $fallback = $data['fallback'] ?? null;
        if (!is_string($id)) {
            self::fail('id', 'must be a string');
        }
        if (!is_string($rig)) {
            self::fail('rig', 'must be a string');
        }
        if (!is_string($fallback)) {
            self::fail('fallback', 'must be a string');
        }
        $mesh = $data['mesh'] ?? null;
        if (!is_array($mesh)) {
            self::fail('mesh', 'must be an object');
        }
        self::onlyKeys($mesh, 'mesh', ['source', 'name']);
        if (!isset($mesh['source'], $mesh['name']) || !is_string($mesh['source']) || !is_string($mesh['name'])) {
            self::fail('mesh', "needs string 'source' and 'name'");
        }
        if (!in_array($mesh['source'], self::SOURCES, true)) {
            self::fail('mesh.source', "must be one of 'asset', 'code'");
        }
        $count = $data['vertexCount'] ?? null;
        if (!is_int($count) || $count < 1) {
            self::fail('vertexCount', 'must be an integer of at least 1');
        }

        $list = $data['weights'] ?? null;
        if (!is_array($list) || !array_is_list($list)) {
            self::fail('weights', 'must be a list');
        }
        $weights = [];
        foreach ($list as $i => $entry) {
            $path = "weights[{$i}]";
            if (!is_array($entry)) {
                self::fail($path, 'must be an object');
            }
            self::onlyKeys($entry, $path, ['v', 'w']);
            $v = $entry['v'] ?? null;
            if (!is_int($v) || $v < 0 || $v >= $count) {
                self::fail("{$path}.v", "must be an integer 0..{$count}");
            }
            if (isset($weights[$v])) {
                self::fail("{$path}.v", "vertex {$v} is listed twice");
            }
            $w = $entry['w'] ?? null;
            if (!is_array($w) || $w === []) {
                self::fail("{$path}.w", 'must be an object of joint => weight');
            }
            $clean = [];
            foreach ($w as $joint => $weight) {
                if (!is_int($weight) && !is_float($weight)) {
                    self::fail("{$path}.w.{$joint}", 'must be a number');
                }
                $clean[(string) $joint] = (float) $weight;
            }
            $weights[$v] = $clean;
        }

        return new self($id, $rig, $mesh['source'], $mesh['name'], $count, $fallback, $weights);
    }

    /**
     * @param array<mixed> $data
     * @param list<string> $allowed
     */
    private static function onlyKeys(array $data, string $path, array $allowed): void
    {
        foreach (array_keys($data) as $key) {
            if (!in_array($key, $allowed, true)) {
                self::fail($path === '' ? (string) $key : "{$path}.{$key}", 'is not a known key');
            }
        }
    }

    private static function fail(string $path, string $message): never
    {
        throw new \InvalidArgumentException("SkinDocument: {$path} {$message}");
    }
}
