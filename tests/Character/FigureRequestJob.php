<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Character;

use PHPolygon\Character\FigureMerger;
use PHPolygon\Character\HumanoidKit;
use PHPolygon\Character\HumanoidLayout;
use PHPolygon\Character\HumanoidSpec;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Thread\WorkerCache;

/**
 * A job handler for {@see SkinnedFigureTest}: the whole chain on a worker thread, from the spec to the merged bytes.
 * The worker rebuilds the default layout, builds the request from packed meshes (so it builds and registers nothing)
 * and merges it; it reports whether any kit mesh reached its mesh registry.
 */
final class FigureRequestJob
{
    /**
     * @param array{packed: array<string, string>, materials: array<string, string>, skinned: bool} $payload
     * @return array{result: list<string>|list<array{0: string, 1: string, 2: string}>, registered: int}
     */
    public static function run(mixed $payload, WorkerCache $cache): array
    {
        $layout = new HumanoidLayout(new HumanoidKit(new HumanoidSpec()));
        $request = $layout->mergeRequestPacked($payload['materials'], $payload['packed'], skinned: $payload['skinned']);
        $registered = 0;
        foreach ($layout->kit->ids() as $id) {
            $registered += MeshRegistry::has($id) ? 1 : 0;
        }

        return ['result' => FigureMerger::job($request->payload(), $cache), 'registered' => $registered];
    }
}
