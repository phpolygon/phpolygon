<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Geometry\Atlas;

use PHPUnit\Framework\TestCase;
use PHPolygon\Geometry\Atlas\ChartAtlas;
use PHPolygon\Thread\ParallelCapability;

require_once __DIR__ . '/AtlasTestMeshes.php';

final class ChartAtlasThreadTest extends TestCase
{
    public function testAWorkerThreadBuildsTheSameAtlas(): void
    {
        $bootstrap = ParallelCapability::isAvailable() ? ParallelCapability::autoloadBootstrap() : null;
        if ($bootstrap === null) {
            $this->markTestSkipped('ext-parallel (ZTS) not available');
        }
        $mesh = AtlasTestMeshes::cluster();
        $here = ChartAtlas::build($mesh['positions'], $mesh['indices'], 200.0);

        $runtime = new \parallel\Runtime($bootstrap);
        $future = $runtime->run(static function (array $positions, array $indices): array {
            $atlas = \PHPolygon\Geometry\Atlas\ChartAtlas::build($positions, $indices, 200.0);

            return [$atlas->width, $atlas->height, md5(serialize([$atlas->remap, $atlas->uvs, $atlas->indices, $atlas->axes]))];
        }, [$mesh['positions'], $mesh['indices']]);
        $there = $future?->value();
        $runtime->close();

        self::assertSame([$here->width, $here->height, md5(serialize([$here->remap, $here->uvs, $here->indices, $here->axes]))], $there);
    }
}
