<?php

declare(strict_types=1);

/**
 * Cost of a humanoid figure as flat part entities against the merged rest pose, per detail level and for a
 * naked body: triangles, entities, instanced draws of N figures (counted from the Renderer3DSystem command list,
 * no GPU), merge time and the packed payload. Run: php -d memory_limit=-1 benchmarks/humanoid-merge.php [figures] [runs]
 */

require __DIR__ . '/../vendor/autoload.php';

use PHPolygon\Character\FigureMerger;
use PHPolygon\Character\FigurePart;
use PHPolygon\Character\HumanoidDetail;
use PHPolygon\Character\HumanoidKit;
use PHPolygon\Character\HumanoidLayout;
use PHPolygon\Character\HumanoidSpec;
use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Command\DrawMeshInstanced;
use PHPolygon\Rendering\NullRenderer3D;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Scene\SceneBuilder;
use PHPolygon\System\Renderer3DSystem;
use PHPolygon\System\Transform3DSystem;
use PHPolygon\Thread\AsyncJobPool;
use PHPolygon\Thread\ParallelCapability;

$figures = (int) ($argv[1] ?? 20);
$runs = (int) ($argv[2] ?? 5);
$materials = [
    FigurePart::CHEST => 'm_shirt', FigurePart::SHIRT => 'm_shirt', FigurePart::PANTS => 'm_pants', FigurePart::SKIN => 'm_skin',
    FigurePart::HAIR => 'm_hair', FigurePart::SHOE => 'm_shoe', FigurePart::EYE_WHITE => 'm_eye', FigurePart::PUPIL => 'm_pupil',
    FigurePart::GLINT => 'm_glint', FigurePart::MOUTH => 'm_mouth',
];

/** @return array{entities: int, draws: int} */
function drawsOf(callable $fill, int $figures): array
{
    $builder = new SceneBuilder();
    $entities = 0;
    for ($i = 0; $i < $figures; $i++) {
        $root = $builder->entity("F{$i}")->with(new Transform3D(position: new Vec3($i * 1.5, 0.0, 0.0)));
        $entities += 1 + $fill($root, $i);
    }
    $world = new World();
    $builder->materialize($world);
    $spy = new class extends NullRenderer3D {
        /** @var list<DrawMeshInstanced> */
        public array $instanced = [];
        public int $single = 0;

        public function render(RenderCommandList $commandList): void
        {
            $this->instanced = $commandList->ofType(DrawMeshInstanced::class);
            $this->single = count($commandList->ofType(\PHPolygon\Rendering\Command\DrawMesh::class));
        }
    };
    $world->addSystem(new Transform3DSystem());
    $world->addSystem(new Renderer3DSystem($spy, new RenderCommandList()));
    for ($f = 0; $f < 3; $f++) {
        $world->update(1.0 / 60.0);
        $world->render();
    }

    return ['entities' => $entities, 'draws' => count($spy->instanced) + $spy->single];
}

$configs = [
    'full, clothed' => new HumanoidSpec(),
    'medium' => (new HumanoidSpec())->withDetail(HumanoidDetail::medium()),
    'low' => (new HumanoidSpec())->withDetail(HumanoidDetail::low()),
    'full, naked' => (new HumanoidSpec())->asNaked(),
];

printf("%d figures, %d merge runs (median), PHP %s, parallel %s\n\n", $figures, $runs, PHP_VERSION, ParallelCapability::isAvailable() ? 'yes' : 'no');
printf("%-14s %9s %9s %7s %7s %9s %9s %9s %9s\n", 'config', 'tris/fig', 'parts', 'groups', 'ent/fig', "draws(N=$figures)", 'draws merged', 'merge ms', 'payload kB');
foreach ($configs as $name => $spec) {
    $layout = new HumanoidLayout(new HumanoidKit($spec));
    $flat = $layout->parts($materials);
    $tris = 0;
    foreach ($flat as $p) {
        $tris += MeshRegistry::get($p->meshId)->triangleCount();
    }
    $request = $layout->mergeRequest($materials);
    $times = [];
    for ($r = 0; $r < $runs; $r++) {
        $t = hrtime(true);
        $merged = $request->run();
        $times[] = (hrtime(true) - $t) / 1e6;
    }
    sort($times);
    $merged->register();
    $payloadBytes = strlen(serialize($request->payload()));

    $flatDraws = drawsOf(static function ($root, int $i) use ($flat): int {
        foreach ($flat as $p) {
            $root->child("P_{$i}_{$p->name}")->with(new Transform3D(position: $p->position, rotation: $p->rotation))
                ->with(new MeshRenderer(meshId: $p->meshId, materialId: $p->materialId, castShadows: $p->castShadows, batchable: true));
        }

        return count($flat);
    }, $figures);
    $mergedDraws = drawsOf(static function ($root, int $i) use ($merged): int {
        foreach ($merged->groups as $g => $group) {
            $root->child("G_{$i}_{$g}")->with(new Transform3D())
                ->with(new MeshRenderer(meshId: $group->meshId, materialId: $group->materialId, castShadows: $group->castShadows, batchable: true));
        }

        return count($merged->groups);
    }, $figures);

    printf(
        "%-14s %9d %9d %7d %7s %9d %9d %9.1f %9.0f\n",
        $name,
        $tris,
        count($flat),
        count($merged->groups),
        $flatDraws['entities'] / $figures . '>' . $mergedDraws['entities'] / $figures,
        $flatDraws['draws'],
        $mergedDraws['draws'],
        $times[intdiv($runs, 2)],
        $payloadBytes / 1024,
    );
    if ($merged->triangleCount() !== $tris) {
        fwrite(STDERR, "triangle mismatch\n");
    }
}

if (ParallelCapability::isAvailable()) {
    $request = (new HumanoidLayout(new HumanoidKit()))->mergeRequest($materials);
    $inline = FigureMerger::merge($request->payload());
    printf("\nworker parity and wall time (full, clothed, %d jobs):\n", 8);
    foreach ([0, 2, 4] as $workers) {
        $pool = new AsyncJobPool($workers, '512M', 60.0, 1);
        $pool->register('figure', FigureMerger::class . '::job');
        $t = hrtime(true);
        for ($i = 0; $i < 8; $i++) {
            $pool->submit("f{$i}", 0, 0, 'figure', $request->payload());
        }
        $done = 0;
        $same = true;
        while ($done < 8) {
            foreach ($pool->collect() as $res) {
                $same = $same && $res->value === $inline;
                $done++;
            }
            usleep(200);
        }
        printf("  %d workers: %7.1f ms for 8 merges, identical to the calling thread: %s\n", $workers, (hrtime(true) - $t) / 1e6, $same ? 'yes' : 'NO');
        $pool->shutdown();
    }
}
