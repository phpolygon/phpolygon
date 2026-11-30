<?php

declare(strict_types=1);

namespace PHPolygon\Thread;

/**
 * Makes a value safe to hand back from a worker thread.
 *
 * ext-parallel (1.2.13, measured on PHP 8.5.5 ZTS, Windows) returns a worker's request-interned strings, the compile-time
 * literals of every file the worker loaded (array keys such as `'mat'`, ids such as `'mat_glass'`, class constants), to the
 * receiving thread BY POINTER into the worker's own interned table. The table is freed when the worker's runtime ends
 * (`Runtime::close()`, a kill, a recycle, process exit): from then on the receiver holds dangling strings. They read as
 * whatever reuses the page, and a static cache keyed by one (`$cache[$id] = ...`) crashes the process at exit
 * (0xC0000005 inside `zend_array_destroy`). It holds for `Future::value()` and for `Channel::recv()` alike. Strings built at
 * run time (`'a' . $i`, `pack()`, a slice) are copied properly.
 *
 * {@see own()} rebuilds a result so that every string and every string array key is a freshly allocated, non-interned copy.
 * Call it in the worker, on the worker's time, just before the value crosses (`$out->send(WorkerValue::own($result))`), or on
 * the receiving side while the worker is still alive. Strings at or above {@see COPY_LIMIT} bytes are left alone: a
 * compile-time literal that long does not occur in practice, and a packed mesh or a matrix block (the bulk of a result) is
 * built at run time and would only be copied twice for nothing. A list without strings (the usual numeric result) is
 * returned as it is, after one scan.
 */
final class WorkerValue
{
    /** Strings of this many bytes or more are not copied (see the class doc). */
    public const int COPY_LIMIT = 65536;

    private function __construct() {}

    /**
     * @param mixed $value scalars, strings and arrays of those (what `parallel` can copy)
     * @return mixed the same value, rebuilt where it holds strings
     */
    public static function own(mixed $value): mixed
    {
        if (is_string($value)) {
            return self::copyString($value);
        }
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            // Int keys only: values are replaced in place, and an array of numbers is never copied at all.
            $out = $value;
            foreach ($value as $k => $v) {
                if (is_string($v)) {
                    $out[$k] = self::copyString($v);
                } elseif (is_array($v)) {
                    $out[$k] = self::own($v);
                }
            }

            return $out;
        }
        $out = [];
        foreach ($value as $k => $v) {
            $out[is_string($k) ? self::copyString($k) : $k] = self::own($v);
        }

        return $out;
    }

    /** A new, non-interned string with the same bytes (empty and one-byte strings are permanent in PHP and need none). */
    private static function copyString(string $s): string
    {
        $n = strlen($s);
        if ($n < 2 || $n >= self::COPY_LIMIT) {
            return $s;
        }

        // Concatenating allocates a new string and a partial substr() allocates another: neither can hand the original back.
        return substr($s . "\0", 0, $n);
    }
}
