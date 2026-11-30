<?php

declare(strict_types=1);

namespace PHPolygon\Rendering\Quality;

/**
 * The default {@see SystemLoadProbe}: CPU load from the operating system, GPU load from `nvidia-smi` when the
 * machine has it. Each source that cannot be read is left out; with none, the answer is null.
 *
 * - CPU on Windows: `Get-CimInstance Win32_Processor` through PowerShell (locale independent, about two seconds
 *   for the process start; a risk in a packaged windowless build, where the child may flash a console window - untested);
 *   elsewhere the one-minute load average minus this process's own core, divided by the logical cores
 *   (`sys_getloadavg()`, no process).
 * - GPU: `nvidia-smi --query-gpu=utilization.gpu` (the busiest adapter). AMD and Intel adapters are not read.
 *
 * The parsers are static and pure, for tests.
 */
final class HostLoadProbe implements SystemLoadProbe
{
    /**
     * nvidia-smi documents `utilization.gpu` as the share of the past sample period in which a kernel was running, and
     * that period as between 1/6 s and 1 s depending on the product: a read right after the benchmark would see its own
     * frames, so the tuner waits this long (1 s plus a margin) before the after-measurement read.
     */
    public const GPU_SAMPLE_PERIOD_SECONDS = 1.1;

    public function settleSeconds(): float
    {
        return self::GPU_SAMPLE_PERIOD_SECONDS;
    }

    public function busy(): ?float
    {
        $values = array_filter([$this->cpu(), $this->gpu()], static fn(?float $v): bool => $v !== null);

        return $values === [] ? null : max($values);
    }

    /** CPU utilisation 0..1 or null. */
    public function cpu(): ?float
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $out = self::run('powershell -NoProfile -NonInteractive -Command "(Get-CimInstance Win32_Processor | Measure-Object -Property LoadPercentage -Average).Average"');

            return $out === null ? null : self::parsePercent($out);
        }
        if (!function_exists('sys_getloadavg')) {
            return null;
        }
        $load = sys_getloadavg();
        if ($load === false) {
            return null;
        }
        $cores = max(1, self::logicalCores());

        // The one-minute average includes this process, which spins one core through the benchmark frames: take that
        // core off. Limit: an average over a minute still lags behind work that started or stopped just now.
        return max(0.0, min(1.0, ($load[0] - 1.0) / $cores));
    }

    /** GPU utilisation 0..1 (busiest adapter) or null. */
    public function gpu(): ?float
    {
        $out = self::run('nvidia-smi --query-gpu=utilization.gpu --format=csv,noheader,nounits');

        return $out === null ? null : self::parseGpuUtilisation($out);
    }

    /** "60" or "60,5" (a German decimal comma) -> 0.6; anything else -> null. */
    public static function parsePercent(string $output): ?float
    {
        $text = trim(str_replace(',', '.', $output));
        if ($text === '' || !is_numeric($text)) {
            return null;
        }

        return max(0.0, min(1.0, (float) $text / 100.0));
    }

    /** One integer percent per adapter and line (nvidia-smi csv, nounits); the highest -> 0..1, null when none parses. */
    public static function parseGpuUtilisation(string $output): ?float
    {
        $best = null;
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            $value = self::parsePercent($line);
            if ($value !== null && ($best === null || $value > $best)) {
                $best = $value;
            }
        }

        return $best;
    }

    private static function logicalCores(): int
    {
        if (PHP_OS_FAMILY === 'Linux' && is_readable('/proc/cpuinfo')) {
            $info = (string) file_get_contents('/proc/cpuinfo');

            return max(1, (int) preg_match_all('/^processor\b/m', $info));
        }
        $out = self::run(PHP_OS_FAMILY === 'Darwin' ? 'sysctl -n hw.logicalcpu' : 'nproc');

        return $out !== null && ctype_digit(trim($out)) ? max(1, (int) trim($out)) : 1;
    }

    private static function run(string $command): ?string
    {
        if (!function_exists('exec')) {
            return null;
        }
        $lines = [];
        $code = 1;
        @exec($command . (PHP_OS_FAMILY === 'Windows' ? ' 2>NUL' : ' 2>/dev/null'), $lines, $code);

        return $code === 0 && $lines !== [] ? implode("\n", $lines) : null;
    }
}
