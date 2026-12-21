<?php

declare(strict_types=1);

/**
 * Cost of a skinned humanoid figure (`HumanoidLayout::merged(..., skinned: true)`), no GPU: bake time against the
 * unskinned merge, vertices and triangles per detail level, GPU bytes, and the per-frame CPU cost of posing a squad
 * of 4 and a crowd of 200 through PosePlayerSystem + SkinnedMeshRendererSystem (palettes solved and shared).
 * Run: php -d memory_limit=-1 benchmarks/humanoid-skinned.php [runs] [frames]
 */

require __DIR__ . '/../vendor/autoload.php';

use PHPolygon\Animation\PoseLibrary;
use PHPolygon\Character\FigurePart;
use PHPolygon\Character\HumanoidDetail;
use PHPolygon\Character\HumanoidKit;
use PHPolygon\Character\HumanoidLayout;
use PHPolygon\Character\HumanoidMotion;
use PHPolygon\Character\HumanoidSpec;
use PHPolygon\Character\MergedFigure;
use PHPolygon\Character\PaletteBinding;
use PHPolygon\Component\PosePlayer;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Geometry\PackedSkinnedMeshData;
use PHPolygon\Geometry\SkinnedMeshRegistry;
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
printf("%-14s %9s %9s %12s %12s %12s %12s\n", 'config', 'tris', 'vertices', 'skinned ms', 'unskinned ms', 'GPU kB/mesh', 'rig+bind ms');
$figures = [];
foreach ($configs as $name => $spec) {
    $layout = new HumanoidLayout(new HumanoidKit($spec));
    $layout->parts($materials);   // builds and registers the kit meshes once
    $plain = $layout->merged($materials, palette: $binding);
    $skinned = $layout->merged($materials, palette: $binding, skinned: true);
    $unskinnedMs = ms(static fn () => $layout->mergeRequest($materials, palette: $binding)->run(), $runs);
    $skinnedMs = ms(static fn () => $layout->mergeRequest($materials, palette: $binding, skinned: true)->run(), $runs);
    $skin = $skinned->skin();
    $gpuKb = $skinned->groups[0]->skinnedMesh($skin)->vertexCount() * PackedSkinnedMeshData::GPU_STRIDE / 1024.0;
    $rigMs = ms(static fn () => \PHPolygon\Character\FigureSkin::forSpec($spec), $runs);
    // Both columns are the whole mergeRequest()->run() of the same palette figure, kit meshes already built.
    printf("%-14s %9d %9d %12.1f %12.1f %12.1f %12.2f\n", $name, $skinned->triangleCount(), $skinned->vertexCount(), $skinnedMs, $unskinnedMs, $gpuKb, $rigMs);
    $figures[$name] = [$spec, $skinned->register()];
}
echo "\n";

/**
 * @return array{update: float, render: float, palettes: int, solved: int, commands: int}
 */
function crowd(MergedFigure $figure, HumanoidSpec $spec, int $count, int $distinctPoses, string $clip, int $frames): array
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
    $stats = ['palettes' => 0, 'solved' => 0, 'commands' => 0];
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
            $stats = ['palettes' => $s['palettes'], 'solved' => $s['solved'], 'commands' => $s['commands']];
        }
    }

    return ['update' => median($update), 'render' => median($render)] + $stats;
}

[$spec, $figure] = $figures['full, clothed'];
HumanoidMotion::document($spec)->register();
printf("%-34s %9s %10s %10s %10s %9s %9s\n", 'crowd (full detail, palette figure)', 'figures', 'update ms', 'render ms', 'total ms', 'palettes', 'solved/f');
foreach ([
    ['squad of 4, 4 poses', 4, 4, 'humanoid/walk'],
    ['crowd of 200, 8 shared poses', 200, 8, 'humanoid/walk'],
    ['crowd of 200, 200 own poses', 200, 200, 'humanoid/walk'],
    ['crowd of 200, all in one pose', 200, 1, 'humanoid/idle'],
] as [$label, $count, $distinct, $clip]) {
    $r = crowd($figure, $spec, $count, $distinct, $clip, $frames);
    printf("%-34s %9d %10.3f %10.3f %10.3f %9d %9d\n", $label, $count, $r['update'], $r['render'], $r['update'] + $r['render'], $r['palettes'], $r['solved']);
}
