<?php

declare(strict_types=1);

namespace PHPolygon\Runtime;

/**
 * Reads a frame timeline recorded by {@see PerfProfiler::startTimeline()}: where the time of a frame goes, and above
 * all the time that NO section covers (waiting for the GPU or the present, work outside every begin()/end() pair).
 *
 * Per frame: the frame length, the part covered by top-level sections and the rest; per section name the self time
 * (its length minus its direct children); and the gaps between consecutive top-level sections, largest first, named
 * by the section before and after. Everything is a median over the recorded frames, in milliseconds.
 */
final class PerfTimeline
{
    /** A gap shorter than this is clock noise, in nanoseconds. */
    private const int GAP_MIN_NS = 50_000;

    /**
     * @param array{frames: list<array{start:int, end:int}>, events: list<array{frame:int, name:string, start:int, end:int, depth:int}>} $timeline
     * @return array{
     *     frames: int,
     *     frameMs: array{median: float, p95: float, max: float},
     *     coveredMs: array{median: float, p95: float, max: float},
     *     uncoveredMs: array{median: float, p95: float, max: float},
     *     totalMs: array<string, float>,
     *     selfMs: array<string, float>,
     *     gaps: list<array{after: string, before: string, ms: float}>
     * }
     */
    public static function analyse(array $timeline): array
    {
        $byFrame = [];
        foreach ($timeline['events'] as $event) {
            $byFrame[$event['frame']][] = $event;
        }

        $frameMs = [];
        $coveredMs = [];
        $uncoveredMs = [];
        $total = [];
        $self = [];
        $gaps = [];
        $count = count($timeline['frames']);
        foreach ($timeline['frames'] as $index => $frame) {
            $events = $byFrame[$index] ?? [];
            $length = $frame['end'] - $frame['start'];
            $top = array_values(array_filter($events, static fn (array $e): bool => $e['depth'] === 0));
            usort($top, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);

            $covered = 0;
            $cursor = $frame['start'];
            $after = '(frame start)';
            foreach ($top as $e) {
                $covered += $e['end'] - $e['start'];
                if ($e['start'] - $cursor >= self::GAP_MIN_NS) {
                    $key = $after . "\0" . $e['name'];
                    $gaps[$key][$index] = ($gaps[$key][$index] ?? 0) + $e['start'] - $cursor;
                }
                if ($e['end'] > $cursor) {
                    $cursor = $e['end'];
                }
                $after = $e['name'];
            }
            if ($frame['end'] - $cursor >= self::GAP_MIN_NS) {
                $key = $after . "\0(frame end)";
                $gaps[$key][$index] = ($gaps[$key][$index] ?? 0) + $frame['end'] - $cursor;
            }

            $frameMs[] = $length / 1e6;
            $coveredMs[] = $covered / 1e6;
            $uncoveredMs[] = ($length - $covered) / 1e6;

            foreach (self::selfTimes($events) as $i => $selfNs) {
                $name = $events[$i]['name'];
                $total[$name][$index] = ($total[$name][$index] ?? 0) + $events[$i]['end'] - $events[$i]['start'];
                $self[$name][$index] = ($self[$name][$index] ?? 0) + $selfNs;
            }
        }

        $gapList = [];
        foreach ($gaps as $key => $perFrame) {
            [$after, $before] = explode("\0", $key);
            $gapList[] = ['after' => $after, 'before' => $before, 'ms' => self::medianOver($perFrame, $count) / 1e6];
        }
        usort($gapList, static fn (array $a, array $b): int => $b['ms'] <=> $a['ms']);

        return [
            'frames' => $count,
            'frameMs' => self::stats($frameMs),
            'coveredMs' => self::stats($coveredMs),
            'uncoveredMs' => self::stats($uncoveredMs),
            'totalMs' => self::medians($total, $count),
            'selfMs' => self::medians($self, $count),
            'gaps' => $gapList,
        ];
    }

    /**
     * Writes the analysis to `$path` and the raw frames and events to `$path.raw.json`.
     *
     * @param array{frames: list<array{start:int, end:int}>, events: list<array{frame:int, name:string, start:int, end:int, depth:int}>} $timeline
     */
    public static function write(array $timeline, string $path): void
    {
        $flags = JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES;
        file_put_contents($path, json_encode(self::analyse($timeline), $flags));
        file_put_contents($path . '.raw.json', json_encode($timeline, JSON_THROW_ON_ERROR));
    }

    /**
     * Self time per event: its length minus the length of its direct children (the events one level deeper inside it).
     *
     * @param list<array{frame:int, name:string, start:int, end:int, depth:int}> $events
     * @return array<int, int> nanoseconds by index into $events
     */
    private static function selfTimes(array $events): array
    {
        $byDepth = [];
        foreach ($events as $i => $e) {
            $byDepth[$e['depth']][] = $i;
        }
        $out = [];
        foreach ($events as $i => $e) {
            $children = 0;
            foreach ($byDepth[$e['depth'] + 1] ?? [] as $j) {
                $c = $events[$j];
                if ($c['start'] >= $e['start'] && $c['end'] <= $e['end']) {
                    $children += $c['end'] - $c['start'];
                }
            }
            $out[$i] = max(0, $e['end'] - $e['start'] - $children);
        }

        return $out;
    }

    /**
     * @param array<string, array<int, int>> $perName nanoseconds by name and frame index
     * @return array<string, float> median milliseconds over all frames (a frame without the section counts as 0), largest first
     */
    private static function medians(array $perName, int $frames): array
    {
        $out = [];
        foreach ($perName as $name => $perFrame) {
            $out[$name] = self::medianOver($perFrame, $frames) / 1e6;
        }
        arsort($out);

        return $out;
    }

    /** @param array<int, int> $perFrame */
    private static function medianOver(array $perFrame, int $frames): float
    {
        $values = array_values($perFrame);
        for ($i = count($values); $i < $frames; $i++) {
            $values[] = 0;
        }

        return self::median(array_map(static fn (int $v): float => (float) $v, $values));
    }

    /**
     * @param list<float> $values
     * @return array{median: float, p95: float, max: float}
     */
    private static function stats(array $values): array
    {
        if ($values === []) {
            return ['median' => 0.0, 'p95' => 0.0, 'max' => 0.0];
        }
        sort($values);

        return [
            'median' => self::median($values),
            'p95' => $values[(int) floor(0.95 * (count($values) - 1))],
            'max' => $values[count($values) - 1],
        ];
    }

    /** @param list<float> $values */
    private static function median(array $values): float
    {
        if ($values === []) {
            return 0.0;
        }
        sort($values);
        $n = count($values);

        $h = intdiv($n, 2);

        return $n % 2 === 1 ? array_sum(array_slice($values, $h, 1)) : array_sum(array_slice($values, $h - 1, 2)) / 2.0;
    }
}
