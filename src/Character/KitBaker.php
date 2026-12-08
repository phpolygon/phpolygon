<?php

declare(strict_types=1);

namespace PHPolygon\Character;

use PHPolygon\Geometry\MeshData;

/**
 * Writes the procedural parts of a {@see HumanoidKit} out as editable
 * `<id>.mesh.json` assets. A game's bake script is one call of {@see run()}:
 *
 *   exit(KitBaker::run($argv, $kit, __DIR__ . '/../assets/meshes'));
 *
 * Existing files are never overwritten without --force or --only: re-baking
 * discards whatever was authored in the editor.
 */
final class KitBaker
{
    public function __construct(
        private readonly HumanoidKit $kit,
        private readonly string $directory,
    ) {}

    /** The asset file's content: {name, raw: {vertices, normals, uvs, indices}}. */
    public static function encode(string $id, MeshData $mesh): string
    {
        return json_encode(
            [
                'name' => $id,
                'raw' => [
                    'vertices' => $mesh->vertices,
                    'normals' => $mesh->normals,
                    'uvs' => $mesh->uvs,
                    'indices' => $mesh->indices,
                ],
            ],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
    }

    public function path(string $id): string
    {
        return rtrim($this->directory, '/\\') . "/{$id}.mesh.json";
    }

    /** Write one part, replacing an existing asset. */
    public function write(string $id): MeshData
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0o755, true) && !is_dir($this->directory)) {
            throw new \RuntimeException("Cannot create {$this->directory}");
        }
        $mesh = $this->kit->generate($id);
        if (@file_put_contents($this->path($id), self::encode($id, $mesh)) === false) {
            throw new \RuntimeException("Failed to write {$this->path($id)}");
        }

        return $mesh;
    }

    /**
     * The parts whose asset is missing or does not hold exactly the geometry the
     * kit generates. Empty = the kit reproduces the baked assets. Compares the
     * values of the JSON source (not its bytes, so line endings do not matter, and
     * never a compiled .mesh.bin, which is single precision).
     *
     * @return list<string> mesh ids
     */
    public function differing(): array
    {
        $differing = [];
        foreach ($this->kit->ids() as $id) {
            if (!self::holds($this->path($id), $this->kit->generate($id))) {
                $differing[] = $id;
            }
        }

        return $differing;
    }

    private static function holds(string $path, MeshData $mesh): bool
    {
        $json = is_file($path) ? file_get_contents($path) : false;
        $data = $json === false ? null : json_decode($json, true);
        $raw = is_array($data) ? ($data['raw'] ?? null) : null;
        if (!is_array($raw)) {
            return false;
        }
        $arrays = ['vertices' => $mesh->vertices, 'normals' => $mesh->normals, 'uvs' => $mesh->uvs, 'indices' => $mesh->indices];
        foreach ($arrays as $key => $expected) {
            $actual = $raw[$key] ?? null;
            if (!is_array($actual) || count($actual) !== count($expected)) {
                return false;
            }
            foreach ($expected as $i => $value) {
                $stored = $actual[$i] ?? null;
                // JSON writes a whole float as an integer: compare as numbers.
                if ((!is_int($stored) && !is_float($stored)) || (float) $stored !== (float) $value) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Command-line front end.
     *
     *   (no option)            write only the missing parts
     *   --force                re-bake everything, DISCARDING edits
     *   --only=<id>,<id>       re-bake just these parts
     *   --list                 show the status, write nothing
     *   --check                compare the assets with the kit, write nothing; exit 1 on a difference
     *   --out=<dir>            write to another directory
     *
     * @param array<array-key, mixed> $argv
     * @param ?\Closure(string): void $print output sink (default: STDOUT)
     * @return int exit code
     */
    public static function run(array $argv, HumanoidKit $kit, string $defaultDirectory, ?\Closure $print = null): int
    {
        $print ??= static function (string $text): void {
            echo $text;
        };
        $force = false;
        $list = false;
        $check = false;
        $only = null;
        $directory = $defaultDirectory;
        foreach ($argv as $arg) {
            $arg = is_string($arg) ? $arg : '';
            if ($arg === '--force') {
                $force = true;
            } elseif ($arg === '--list') {
                $list = true;
            } elseif ($arg === '--check') {
                $check = true;
            } elseif (str_starts_with($arg, '--out=')) {
                $directory = substr($arg, 6);
            } elseif (str_starts_with($arg, '--only=')) {
                $only = array_values(array_filter(array_map('trim', explode(',', substr($arg, 7)))));
                $unknown = array_diff($only, $kit->ids());
                if ($unknown !== []) {
                    $print('Unknown part id(s): ' . implode(', ', $unknown) . "\n");

                    return 1;
                }
            }
        }

        $baker = new self($kit, $directory);
        if ($check) {
            $differing = $baker->differing();
            foreach ($differing as $id) {
                $print(sprintf("%-16s %s\n", $id, is_file($baker->path($id)) ? 'differs from the kit' : 'missing'));
            }
            $print(sprintf("%d of %d parts match -> %s\n", count($kit->ids()) - count($differing), count($kit->ids()), $directory));

            return $differing === [] ? 0 : 1;
        }

        $written = 0;
        $skipped = 0;
        foreach ($kit->ids() as $id) {
            $exists = is_file($baker->path($id));
            if ($list) {
                $print(sprintf("%-16s %s\n", $id, $exists ? 'authored asset' : 'procedural fallback'));
                continue;
            }
            if ($only !== null && !in_array($id, $only, true)) {
                continue;
            }
            if ($exists && !$force && $only === null) {
                $print(sprintf("%-16s skip (exists - use --force to re-bake)\n", $id));
                $skipped++;
                continue;
            }
            try {
                $mesh = $baker->write($id);
            } catch (\RuntimeException $e) {
                $print($e->getMessage() . "\n");

                return 1;
            }
            $print(sprintf("%-16s baked  (%d verts, %d tris)\n", $id, $mesh->vertexCount(), intdiv(count($mesh->indices), 3)));
            $written++;
        }
        if (!$list) {
            $print(sprintf("\n%d baked, %d skipped -> %s\n", $written, $skipped, $directory));
        }

        return 0;
    }
}
