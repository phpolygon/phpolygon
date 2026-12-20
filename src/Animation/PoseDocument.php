<?php

declare(strict_types=1);

namespace PHPolygon\Animation;

use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;

/**
 * One figure as data: a {@see PoseRig}, its keyframe {@see PoseClip}s and, optionally,
 * the {@see PosePart} each joint moves. Read from and written to versioned JSON
 * (`*.pose.json`, {@see PoseAssetLoader}), so an editor can author what a game plays.
 *
 * Angles are stored in degrees exactly as authored: only rotations given to
 * {@see Pose::degrees()} can be saved. A rig's rest orientation is `rest` (degrees,
 * {@see PoseRig::jointDegrees()}) or, for a rig built from quaternions, `restQuat`.
 * Procedural clips are code and cannot be saved.
 *
 * {@see register()} puts the rig into {@see PoseLibrary} as `<id>` and every clip as
 * `<id>/<clip name>`.
 */
final class PoseDocument
{
    public const VERSION = 1;

    /**
     * @param array<string, PoseClip> $clips clip name => clip
     * @param array<string, PosePart> $parts joint name => the part it moves
     */
    public function __construct(
        public readonly string $id,
        public readonly PoseRig $rig,
        public readonly array $clips = [],
        public readonly array $parts = [],
    ) {
    }

    /** The {@see PoseLibrary} id of a clip of this document. */
    public function clipId(string $clip): string
    {
        return $this->id . '/' . $clip;
    }

    public function register(): void
    {
        PoseLibrary::registerRig($this->id, $this->rig);
        foreach ($this->clips as $name => $clip) {
            PoseLibrary::registerClip($this->clipId($name), $clip);
        }
    }

    /**
     * @return array<string, mixed>
     * @throws \LogicException for a procedural clip or a pose built from quaternions
     * @throws \InvalidArgumentException when the result would not load again
     */
    public function toArray(): array
    {
        $joints = [];
        foreach ($this->rig->joints() as $j) {
            $joint = ['name' => $j['name'], 'parent' => $j['parent'], 'offset' => self::vec($j['offset'])];
            $q = $j['rest'];
            if ($j['restDegrees'] !== null) {
                $joint['rest'] = $j['restDegrees'];
            } elseif ($q->x !== 0.0 || $q->y !== 0.0 || $q->z !== 0.0 || $q->w !== 1.0) {
                $joint['restQuat'] = [$q->x, $q->y, $q->z, $q->w];
            }
            $part = $this->parts[$j['name']] ?? null;
            if ($part !== null) {
                $joint['part'] = ['mesh' => $part->meshId, 'material' => $part->materialId, 'offset' => self::vec($part->offset)];
            }
            $joints[] = $joint;
        }
        foreach (array_keys($this->parts) as $name) {
            if (!$this->rig->has((string) $name)) {
                throw new \InvalidArgumentException("PoseDocument '{$this->id}': part of unknown joint '{$name}'");
            }
        }

        $data = ['_version' => self::VERSION, 'id' => $this->id, 'joints' => $joints];
        foreach ($this->clips as $name => $clip) {
            $data['clips'][$name] = $this->clipToArray((string) $name, $clip);
        }
        // What is written must load again (a clip posing a joint the rig lacks, NaN, ...).
        self::fromArray($data);
        return $data;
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
            throw new \InvalidArgumentException('PoseDocument: invalid JSON: ' . $e->getMessage(), 0, $e);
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
        self::keys($data, '', ['_version', 'id', 'joints'], ['clips']);
        $id = self::name($data['id'], 'id', slash: false);

        $rig = new PoseRig();
        $parts = [];
        $joints = $data['joints'];
        if (!is_array($joints) || $joints === [] || !array_is_list($joints)) {
            self::fail('joints', 'must be a non-empty list');
        }
        foreach ($joints as $i => $joint) {
            $path = "joints[{$i}]";
            $joint = self::object($joint, $path);
            self::keys($joint, $path, ['name', 'parent', 'offset'], ['rest', 'restQuat', 'part']);
            $name = self::name($joint['name'], "{$path}.name");
            if ($rig->has($name)) {
                self::fail("{$path}.name", "joint '{$name}' is defined twice");
            }
            $parent = $joint['parent'];
            if ($parent !== null && (!is_string($parent) || !$rig->has($parent))) {
                self::fail("{$path}.parent", 'must be null or the name of an earlier joint');
            }
            $offset = self::vec3($joint['offset'], "{$path}.offset");
            if (array_key_exists('rest', $joint) && array_key_exists('restQuat', $joint)) {
                self::fail($path, "has both 'rest' and 'restQuat'");
            }
            if (array_key_exists('rest', $joint)) {
                $rig->jointDegrees($name, $parent, $offset, self::triple($joint['rest'], "{$path}.rest"));
            } elseif (array_key_exists('restQuat', $joint)) {
                [$x, $y, $z, $w] = self::numbers($joint['restQuat'], 4, "{$path}.restQuat");
                if (abs($x * $x + $y * $y + $z * $z + $w * $w - 1.0) > 1e-6) {
                    self::fail("{$path}.restQuat", 'must be a unit quaternion');
                }
                $rig->joint($name, $parent, $offset, new Quaternion($x, $y, $z, $w));
            } else {
                $rig->joint($name, $parent, $offset);
            }
            if (array_key_exists('part', $joint)) {
                $part = self::object($joint['part'], "{$path}.part");
                self::keys($part, "{$path}.part", ['mesh', 'material'], ['offset']);
                $parts[$name] = new PosePart(
                    self::text($part['mesh'], "{$path}.part.mesh"),
                    self::text($part['material'], "{$path}.part.material"),
                    array_key_exists('offset', $part) ? self::vec3($part['offset'], "{$path}.part.offset") : null,
                );
            }
        }

        $clips = [];
        foreach (self::object($data['clips'] ?? [], 'clips') as $name => $clip) {
            $name = self::name($name, 'clips', slash: false);
            $clips[$name] = self::clipFromArray($clip, "clips.{$name}", $rig);
        }

        return new self($id, $rig, $clips, $parts);
    }

    /** @return array<string, mixed> */
    private function clipToArray(string $name, PoseClip $clip): array
    {
        if ($clip->isProcedural()) {
            throw new \LogicException("PoseDocument '{$this->id}': clip '{$name}' is procedural (a closure) and cannot be saved");
        }
        $keys = [];
        foreach ($clip->keys() as [$time, $pose]) {
            $degrees = $pose->authoredDegrees();
            if ($degrees === null) {
                throw new \LogicException("PoseDocument '{$this->id}': a key of clip '{$name}' was built from quaternions; only poses from Pose::degrees() can be saved");
            }
            $key = ['time' => $time];
            if ($degrees !== []) {
                $key['rotations'] = $degrees;
            }
            if ($pose->translations !== []) {
                $key['translations'] = array_map(self::vec(...), $pose->translations);
            }
            if ($pose->rootOffset !== null) {
                $key['rootOffset'] = self::vec($pose->rootOffset);
            }
            $keys[] = $key;
        }
        return ['loop' => $clip->authoredLoop(), 'smooth' => $clip->isSmooth(), 'keys' => $keys];
    }

    private static function clipFromArray(mixed $data, string $path, PoseRig $rig): PoseClip
    {
        $data = self::object($data, $path);
        self::keys($data, $path, ['loop', 'smooth', 'keys']);
        $loop = self::flag($data['loop'], "{$path}.loop");
        $smooth = self::flag($data['smooth'], "{$path}.smooth");
        if (!is_array($data['keys']) || $data['keys'] === [] || !array_is_list($data['keys'])) {
            self::fail("{$path}.keys", 'must be a non-empty list');
        }
        $keys = [];
        $last = 0.0;
        foreach ($data['keys'] as $i => $key) {
            $at = "{$path}.keys[{$i}]";
            $key = self::object($key, $at);
            self::keys($key, $at, ['time'], ['rotations', 'translations', 'rootOffset']);
            $time = self::number($key['time'], "{$at}.time");
            if ($time < $last) {
                self::fail("{$at}.time", 'must not be negative or before the previous key');
            }
            $last = $time;

            $degrees = [];
            foreach (self::jointMap($key, 'rotations', $at, $rig) as $joint => $value) {
                $degrees[(string) $joint] = self::triple($value, "{$at}.rotations.{$joint}");
            }
            $translations = [];
            foreach (self::jointMap($key, 'translations', $at, $rig) as $joint => $value) {
                $translations[(string) $joint] = self::vec3($value, "{$at}.translations.{$joint}");
            }
            $root = array_key_exists('rootOffset', $key) ? self::vec3($key['rootOffset'], "{$at}.rootOffset") : null;
            $keys[] = [$time, Pose::degrees($degrees, $root, $translations)];
        }
        return PoseClip::keyframes($keys, $loop, $smooth);
    }

    /**
     * @param array<mixed> $key
     * @return array<mixed>
     */
    private static function jointMap(array $key, string $field, string $path, PoseRig $rig): array
    {
        $map = self::object($key[$field] ?? [], "{$path}.{$field}");
        foreach (array_keys($map) as $joint) {
            if (!$rig->has((string) $joint)) {
                self::fail("{$path}.{$field}.{$joint}", 'the rig has no such joint');
            }
        }
        return $map;
    }

    /** @return array<mixed> */
    private static function object(mixed $value, string $path): array
    {
        if (!is_array($value)) {
            self::fail($path, 'must be an object');
        }
        return $value;
    }

    /**
     * @param array<mixed> $data
     * @param list<string> $required
     * @param list<string> $optional
     */
    private static function keys(array $data, string $path, array $required, array $optional = []): void
    {
        $prefix = $path === '' ? '' : "{$path}.";
        foreach ($required as $key) {
            if (!array_key_exists($key, $data)) {
                self::fail($prefix . $key, 'is missing');
            }
        }
        foreach (array_keys($data) as $key) {
            if (!in_array($key, $required, true) && !in_array($key, $optional, true)) {
                self::fail($prefix . $key, 'is not a known field');
            }
        }
    }

    /** Ids and names are map keys: integer-like ones would turn into ints in PHP. */
    private static function name(mixed $value, string $path, bool $slash = true): string
    {
        if (!is_string($value) || $value === '' || preg_match('/^-?\d+$/', $value) === 1
            || (!$slash && str_contains($value, '/'))) {
            self::fail($path, 'must be a non-empty, non-numeric string' . ($slash ? '' : " without '/'"));
        }
        return $value;
    }

    private static function text(mixed $value, string $path): string
    {
        if (!is_string($value) || $value === '') {
            self::fail($path, 'must be a non-empty string');
        }
        return $value;
    }

    private static function flag(mixed $value, string $path): bool
    {
        if (!is_bool($value)) {
            self::fail($path, 'must be true or false');
        }
        return $value;
    }

    private static function number(mixed $value, string $path): float
    {
        if (!is_int($value) && !is_float($value) || !is_finite((float) $value)) {
            self::fail($path, 'must be a finite number');
        }
        return (float) $value;
    }

    /** @return list<float> */
    private static function numbers(mixed $value, int $count, string $path): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) !== $count) {
            self::fail($path, "must be a list of {$count} numbers");
        }
        $out = [];
        foreach ($value as $i => $number) {
            $out[] = self::number($number, "{$path}[{$i}]");
        }
        return $out;
    }

    /** @return array{0: float, 1: float, 2: float} */
    private static function triple(mixed $value, string $path): array
    {
        [$x, $y, $z] = self::numbers($value, 3, $path);
        return [$x, $y, $z];
    }

    private static function vec3(mixed $value, string $path): Vec3
    {
        return new Vec3(...self::triple($value, $path));
    }

    /** @return array{0: float, 1: float, 2: float} */
    private static function vec(Vec3 $v): array
    {
        return [$v->x, $v->y, $v->z];
    }

    private static function fail(string $path, string $message): never
    {
        throw new \InvalidArgumentException("PoseDocument: {$path} {$message}");
    }
}
