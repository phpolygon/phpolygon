<?php

declare(strict_types=1);

/**
 * Stand-in worker for ShaderCacheWarmerTest: speaks the warmer's protocol without opening an engine or a GPU context.
 * Usage: php shader_cache_warm_child.php --progress=<f> --heartbeat=<f> --marker=<f> --stale=<s> --mode=ok|fail|die|hang
 */

use PHPolygon\Rendering\ShaderCacheWarmer;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$opt = ShaderCacheWarmer::parseArgs($argv);
$mode = 'ok';
foreach ($argv as $a) {
    if (str_starts_with($a, '--mode=')) {
        $mode = substr($a, 7);
    }
}
$write = static function (array $state) use ($opt): void {
    ShaderCacheWarmer::writeProgress($opt['progress'], $state);
};

switch ($mode) {
    case 'ok':
        $write(['state' => 'running', 'done' => 1, 'total' => 3, 'program' => 'default']);
        $write(['state' => 'running', 'done' => 2, 'total' => 3, 'program' => 'default_mrt']);
        file_put_contents($opt['marker'], 'ok');
        $write(['state' => 'done', 'done' => 3, 'total' => 3, 'program' => '']);
        exit(0);
    case 'fail':
        $write(['state' => 'failed', 'done' => 0, 'total' => 0, 'program' => 'boom']);
        exit(1);
    case 'die':
        exit(3);
    case 'hang':
        $write(['state' => 'running', 'done' => 1, 'total' => 9, 'program' => 'slow']);
        $deadline = microtime(true) + 30.0; // a hard cap: the test must never leave this running
        while (microtime(true) < $deadline) {
            if (ShaderCacheWarmer::parentGone($opt['heartbeat'], $opt['stale'])) {
                file_put_contents($opt['progress'] . '.gone', 'parent gone');
                exit(0);
            }
            usleep(50_000);
        }
        exit(4);
}
exit(2);
