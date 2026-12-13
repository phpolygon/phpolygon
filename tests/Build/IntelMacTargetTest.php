<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Build;

use PHPUnit\Framework\TestCase;

/** There is no macos-x86_64 runtime: the CLI must refuse the target, not fail on a download. */
final class IntelMacTargetTest extends TestCase
{
    public function testIntelMacTargetIsRefused(): void
    {
        [$code, $output] = $this->dryRun('macos-x86_64');

        self::assertSame(1, $code, $output);
        self::assertStringContainsString('Intel Macs (macos-x86_64) are no longer supported', $output);
    }

    public function testMacosShorthandMeansAppleSiliconOnly(): void
    {
        [$code, $output] = $this->dryRun('macos');

        self::assertSame(0, $code, $output);
        self::assertStringContainsString('arm64', $output);
        self::assertStringNotContainsString('macos-x86_64', $output);
    }

    /** @return array{int, string} */
    private function dryRun(string $target): array
    {
        $project = sys_get_temp_dir() . '/phpolygon-intel-' . bin2hex(random_bytes(4));
        mkdir($project);
        file_put_contents($project . '/build.json', '{"name": "IntelProbe", "version": "1.0.0"}');

        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/bin/phpolygon', 'build', $target, '--dry-run'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $project,
        );
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        $code = proc_close($process);

        unlink($project . '/build.json');
        @rmdir($project);

        return [$code, $output];
    }
}
