<?php

declare(strict_types=1);

/**
 * Cost of soft weights and finger joints on a skinned humanoid (`HumanoidLayout::merged(..., skinned: true, weights:,
 * fingers:)`), no GPU: bake time per detail level for rigid / soft / soft + fingers (kit meshes already built), and the
 * per-frame CPU of posing a squad of 4 and a crowd of 200 with the 17-joint and the 47-joint rig.
 * Run: php -d memory_limit=-1 benchmarks/humanoid-soft-weights.php [runs] [frames]
 */

require __DIR__ . '/../vendor/autoload.php';

use PHPolygon\Character\FigurePart;
use PHPolygon\Character\HumanoidDetail;
use PHPolygon\Character\HumanoidKit;
use PHPolygon\Character\HumanoidLayout;
use PHPolygon\Character\HumanoidMotion;
use PHPolygon\Character\HumanoidSoftWeights;
use PHPolygon\Character\HumanoidSpec;
use PHPolygon\Character\MergedFigure;
use PHPolygon\Character\PaletteBinding;
use PHPolygon\Component\PosePlayer;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\SurfacePalette;
use PHPolygon\System\PosePlayerSystem;
use PHPolygon\System\SkinnedMeshRendererSystem;
use PHPolygon\System\Transform3DSystem;

$runs = (int) ($argv[1] ?? 7);
$frames = (int) ($argv[2] ?? 120);
$materials = [
    FigurePart::CHEST => 'm_shirt', FigurePart::SHIRT => 'm_shirt', FigurePart::PANTS => 'm_pants', FigurePart::SKIN => 'm_skin',
    FigurePart::HAIR => 'm_hair', FigurePart::SHOE => 'm_shoe', FigurePart::EYE_WHITE => 'm_eye', FigurePart::PUPIL => 'm_pupil',
    FigurePart::GLINT => 'm_glint', FigurePart::MOUTH => 'm_mouth',
];
$i = 0;
foreach (array_unique(array_values($materials)) as $id) {
    MaterialRegistry::register($id, new Material(albedo: new Color(0.1 + 0.07 * $i, 0.3, 0.5), roughness: 0.3 + 0.05 * $i));
    $i++;
}
$binding = new PaletteBinding(SurfacePalette::fromMaterials(array_values(array_unique(array_values($materials)))), 'fig_palette', true);

function median(array $xs): float
{
    sort($xs);
    $n = count($xs);

    return $n % 2 === 1 ? $xs[intdiv($n, 2)] : ($xs[$n / 2 - 1] + $xs[$n / 2]) / 2.0;
}

function ms(callable $f, int $runs): float
{
    $t = [];
    for ($r = 0; $r < $runs; $r++) {
        $a = hrtime(true);
        $f();
        $t[] = (hrtime(true) - $a) / 1e6;
    }

    return median($t);
}

printf("PHP %s, %d runs (median), %d frames per crowd measurement\n\n", PHP_VERSION, $runs, $frames);
$configs = [
    'full, clothed' => new HumanoidSpec(),
    'medium' => (new HumanoidSpec())->withDetail(HumanoidDetail::medium()),
    'low' => (new HumanoidSpec())->withDetail(HumanoidDetail::low()),
    'full, naked' => (new HumanoidSpec())->asNaked(),
];
$modes = ['rigid' => [HumanoidSoftWeights::RIGID, false], 'soft' => [HumanoidSoftWeights::SOFT, false], 'soft+fingers' => [HumanoidSoftWeights::SOFT, true]];
printf("bake (mergeRequest()->run(), palette figure), ms:\n%-14s %10s %10s %14s %20s\n", 'config', 'rigid', 'soft', 'soft+fingers', 'vertices (rigid/sf)');
$figure = null;
foreach ($configs as $name => $spec) {
    $layout = new HumanoidLayout(new HumanoidKit($spec));
    $layout->parts($materials);
    $times = [];
    $vertices = [];
    foreach ($modes as $mode => [$weights, $fingers]) {
        $times[$mode] = ms(static fn () => $layout->mergeRequest($materials, palette: $binding, skinned: true, weights: $weights, fingers: $fingers)->run(), $runs);
        $vertices[$mode] = $layout->merged($materials, palette: $binding, skinned: true, weights: $weights, fingers: $fingers)->vertexCount();
    }
    printf("%-14s %10.1f %10.1f %14.1f %12d/%d\n", $name, $times['rigid'], $times['soft'], $times['soft+fingers'], $vertices['rigid'], $vertices['soft+fingers']);
}
echo "\n";

/** @return array{update: float, render: float, palettes: int, solved: int} */
function crowd(MergedFigure $figure, int $count, int $distinctPoses, string $clip, int $frames): array
{
    $world = new World();
    $list = new RenderCommandList();
    $world->addSystem(new PosePlayerSystem());
    $world->addSystem(new Transform3DSystem());
    $system = new SkinnedMeshRendererSystem($list);
    $world->addSystem($system);
    for ($i = 0; $i < $count; $i++) {
        $e = $world->createEntity();
        $e->attach(new Transform3D(position: new Vec3(($i % 20) * 1.2 - 12.0, 0.0, -4.0 - intdiv($i, 20) * 1.5)));
        $e->attach($figure->skinnedRenderer());
        $player = new PosePlayer('humanoid', [], $clip);
        $player->time = ($i % $distinctPoses) * (1.0 / $distinctPoses);
        $e->attach($player);
    }
    $camera = new SetCamera(Mat4::lookAt(new Vec3(0.0, 6.0, 8.0), new Vec3(0.0, 0.0, -8.0), new Vec3(0.0, 1.0, 0.0)), Mat4::perspective(deg2rad(60.0), 1.6, 0.1, 500.0));
    $update = [];
    $render = [];
    $stats = ['palettes' => 0, 'solved' => 0];
    for ($f = 0; $f < 30 + $frames; $f++) {
        $a = hrtime(true);
        $world->update(1.0 / 60.0);
        $b = hrtime(true);
        $list->clear();
        $list->add($camera);
        $world->render();
        $c = hrtime(true);
        if ($f >= 30) {
            $update[] = ($b - $a) / 1e6;
            $render[] = ($c - $b) / 1e6;
            $s = $system->stats();
            $stats = ['palettes' => $s['palettes'], 'solved' => $s['solved']];
        }
    }

    return ['update' => median($update), 'render' => median($render)] + $stats;
}

$spec = new HumanoidSpec();
$layout = new HumanoidLayout(new HumanoidKit($spec));
$layout->parts($materials);
printf("%-40s %8s %10s %10s %10s %9s\n", 'crowd (full detail, palette figure)', 'figures', 'update ms', 'render ms', 'total ms', 'solved/f');
foreach ([['17 joints, rigid', false, HumanoidSoftWeights::RIGID], ['17 joints, soft', false, HumanoidSoftWeights::SOFT], ['47 joints, soft+fingers', true, HumanoidSoftWeights::SOFT]] as [$label, $fingers, $weights]) {
    $figure = $layout->merged($materials, palette: $binding, skinned: true, weights: $weights, fingers: $fingers)->register();
    HumanoidMotion::document($spec, 'humanoid', $fingers)->register();
    foreach ([['squad of 4, 4 poses', 4, 4, 'humanoid/walk'], ['crowd of 200, 8 shared poses', 200, 8, 'humanoid/walk'], ['crowd of 200, 200 own poses', 200, 200, 'humanoid/walk']] as [$what, $count, $distinct, $clip]) {
        $r = crowd($figure, $count, $distinct, $clip, $frames);
        printf("%-40s %8d %10.3f %10.3f %10.3f %9d\n", $label . ': ' . $what, $count, $r['update'], $r['render'], $r['update'] + $r['render'], $r['solved']);
    }
}
