<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Docs;

use PHPUnit\Framework\TestCase;

/**
 * Keeps the feature index of the root CLAUDE.md and the per-directory CLAUDE.md files honest: every class, test and
 * section heading they name has to exist.
 */
class ClaudeIndexTest extends TestCase
{
    private const INDEX_HEADING = '## Index: what the engine already does';

    private static string $root;

    /** @var array<string, list<string>> basename => relative paths */
    private static array $srcFiles = [];

    /** @var array<string, true> */
    private static array $testNames = [];

    /** @var array<string, true> relative src paths with forward slashes */
    private static array $relPaths = [];

    /** @var list<string> */
    private static array $lines = [];

    public static function setUpBeforeClass(): void
    {
        self::$root = str_replace('\\', '/', dirname(__DIR__, 2));
        foreach (self::phpFiles(self::$root . '/src') as $rel) {
            self::$relPaths[str_replace('\\', '/', $rel)] = true;
            self::$srcFiles[basename($rel, '.php')][] = $rel;
        }
        foreach (self::phpFiles(self::$root . '/tests') as $rel) {
            self::$testNames[basename($rel, '.php')] = true;
        }
        self::$lines = file(self::$root . '/CLAUDE.md', FILE_IGNORE_NEW_LINES) ?: [];
    }

    public function testIndexSectionExistsAndHasRows(): void
    {
        $rows = $this->indexRows();
        $this->assertGreaterThan(40, count($rows), 'the index should list the engine features');
    }

    public function testIndexClassesExist(): void
    {
        $errors = [];
        foreach ($this->indexRows() as [$keywords, $code]) {
            foreach ($this->tokens($code) as $token) {
                if (!$this->classExists($token)) {
                    $errors[] = "class not found: $token (row: " . substr($keywords, 0, 40) . ')';
                }
            }
        }
        $this->assertSame([], $errors);
    }

    public function testIndexTestsExist(): void
    {
        $errors = [];
        foreach ($this->indexRows() as [$keywords, , , $tests]) {
            $tokens = $this->tokens($tests);
            if ($tokens === []) {
                $errors[] = 'row without tests: ' . substr($keywords, 0, 40);
            }
            foreach ($tokens as $token) {
                if (!isset(self::$testNames[$token])) {
                    $errors[] = "test not found: $token";
                }
            }
        }
        $this->assertSame([], $errors);
    }

    public function testIndexSectionsExist(): void
    {
        $errors = [];
        foreach ($this->indexRows() as [$keywords, , $sections]) {
            if (trim($sections) === 'no section') {
                continue;
            }
            foreach (explode(';', $sections) as $item) {
                $error = $this->sectionError(trim($item));
                if ($error !== null) {
                    $errors[] = $error . ' (row: ' . substr($keywords, 0, 40) . ')';
                }
            }
        }
        $this->assertSame([], $errors);
    }

    public function testDirectoryFilesNameRealThings(): void
    {
        $errors = [];
        $checked = 0;
        foreach ($this->directoryFiles() as $path) {
            $text = (string) file_get_contents($path);
            if (!str_contains($text, "\nClasses:")) {
                continue;
            }
            $checked++;
            $rel = substr($path, strlen(self::$root) + 1);
            foreach (explode("\n", $text) as $line) {
                if (preg_match('/^(Classes|Entry):(.*)$/', $line, $m) === 1) {
                    foreach ($this->tokens($m[2]) as $token) {
                        if (!$this->classExists($token, dirname($path))) {
                            $errors[] = "$rel: class not found: $token";
                        }
                    }
                } elseif (preg_match('/^Tests:(.*)$/', $line, $m) === 1) {
                    foreach ($this->tokens($m[1]) as $token) {
                        if (!isset(self::$testNames[$token])) {
                            $errors[] = "$rel: test not found: $token";
                        }
                    }
                } elseif (preg_match('/^Docs:(.*)$/', $line, $m) === 1 && trim($m[1]) !== 'no section') {
                    foreach (explode(';', $m[1]) as $item) {
                        $error = $this->sectionError(trim($item));
                        if ($error !== null) {
                            $errors[] = "$rel: $error";
                        }
                    }
                }
            }
        }
        $this->assertGreaterThan(10, $checked, 'the feature directories should carry a CLAUDE.md');
        $this->assertSame([], $errors);
    }

    /** @return list<list<string>> the four cells of every table row of the index */
    private function indexRows(): array
    {
        $start = null;
        foreach (self::$lines as $i => $line) {
            if (str_starts_with($line, self::INDEX_HEADING)) {
                $start = $i;
                break;
            }
        }
        $this->assertNotNull($start, 'index section missing');

        $rows = [];
        for ($i = $start + 1; $i < count(self::$lines); $i++) {
            $line = self::$lines[$i];
            if (preg_match('/^## /', $line) === 1) {
                break;
            }
            if (!str_starts_with($line, '|') || str_starts_with($line, '|---') || str_starts_with($line, '| Keywords')) {
                continue;
            }
            $cells = array_map('trim', explode('|', trim($line, '| ')));
            $this->assertCount(4, $cells, "table row needs four cells: $line");
            $rows[] = $cells;
        }
        return $rows;
    }

    /** @return list<string> */
    private function tokens(string $cell): array
    {
        preg_match_all('/`([^`]+)`/', $cell, $m);
        $out = [];
        foreach ($m[1] as $token) {
            if (preg_match('/^[A-Z][A-Za-z0-9]*(\\\\[A-Z][A-Za-z0-9]*)*$/', $token) === 1) {
                $out[] = $token;
            }
        }
        return $out;
    }

    /** @param ?string $base directory the token may also be relative to (a directory CLAUDE.md) */
    private function classExists(string $token, ?string $base = null): bool
    {
        if (str_contains($token, '\\')) {
            $path = str_replace('\\', '/', $token) . '.php';
            // Case-exact: is_file() ignores case on Windows and macOS, the CI runs on Linux.
            $rel = 'src/' . $path;
            if (isset(self::$relPaths[$rel])) {
                return true;
            }
            if ($base !== null) {
                $own = str_replace('\\', '/', substr($base, strlen(self::$root) + 1)) . '/' . $path;
                return isset(self::$relPaths[$own]);
            }
            return false;
        }
        return isset(self::$srcFiles[$token]);
    }

    /** One item: `"Heading"` or `"Heading" > bold lead-in`. */
    private function sectionError(string $item): ?string
    {
        if (preg_match('/^"([^"]+)"(?:\s*>\s*(.+))?$/', $item, $m) !== 1) {
            return "section item not understood: $item";
        }
        $heading = $m[1];
        $at = null;
        foreach (self::$lines as $i => $line) {
            if (preg_match('/^#{1,6} (.+)$/', $line, $h) === 1 && str_contains($h[1], $heading)) {
                $at = $i;
                break;
            }
        }
        if ($at === null) {
            return "heading not found: $heading";
        }
        if (isset($m[2])) {
            $term = trim($m[2]);
            $end = count(self::$lines);
            for ($j = $at + 1; $j < $end; $j++) {
                if (str_starts_with(self::$lines[$j], '## ')) {
                    $end = $j;
                    break;
                }
                if (str_contains(self::$lines[$j], $term)) {
                    return null;
                }
            }
            return "lead-in '$term' not found under: $heading";
        }
        return null;
    }

    /** @return list<string> absolute paths of the CLAUDE.md files below src/ */
    private function directoryFiles(): array
    {
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::$root . '/src', \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file instanceof \SplFileInfo && $file->getFilename() === 'CLAUDE.md') {
                $out[] = $file->getPathname();
            }
        }
        sort($out);
        return $out;
    }

    /** @return list<string> */
    private static function phpFiles(string $dir): array
    {
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $out[] = substr($file->getPathname(), strlen(self::$root) + 1);
            }
        }
        return $out;
    }
}
