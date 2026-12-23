<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPolygon\Component\ParticleEmitter;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Command\DrawMeshInstanced;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\System\ParticleSystem;
use PHPUnit\Framework\TestCase;

/**
 * Emitters that cannot spawn skip their origin and distance check, and the eye of a camera is
 * taken once per view instance. Neither may change what a frame does: the checksum below was
 * recorded with the code before the change (same seed, same sequence).
 */
final class ParticleSystemRestTest extends TestCase
{
    private const GOLDEN = '942a2e4249eb5d35d9675b9ead056768';

    public function testSeededSequenceMatchesTheRecordedRun(): void
    {
        $previous = ini_set('serialize_precision', '-1');
        try {
            mt_srand(99);
            $list = new RenderCommandList();
            $sys = new ParticleSystem($list);
            $world = new World();
            $emitters = [];
            for ($i = 0; $i < 12; $i++) {
                $e = $world->createEntity();
                $em = new ParticleEmitter(rate: $i % 3 === 0 ? 0.0 : 25.0, lifetime: 0.8, maxParticles: 40, activeDistance: $i % 4 === 0 ? 30.0 : 0.0);
                $e->attach($em);
                $e->attach(new Transform3D(position: new Vec3($i * 6.0 - 30.0, 0.0, -10.0)));
                $emitters[] = $em;
            }
            $proj = Mat4::perspective(deg2rad(70), 16 / 9, 0.1, 500.0);
            $sum = '';
            for ($f = 0; $f < 200; $f++) {
                if ($f % 17 === 0) {
                    $emitters[mt_rand(0, 11)]->rate = (float) mt_rand(0, 40);
                }
                if ($f % 23 === 0) {
                    $emitters[mt_rand(0, 11)]->spawnAccumulator = 1.5;
                }
                $x = $f < 100 ? 0.0 : ($f - 100) * 0.7;
                $view = Mat4::lookAt(new Vec3($x, 1.7, 0.0), new Vec3($x, 1.7, -1.0), new Vec3(0, 1, 0));
                $list->clear();
                $list->add(new SetCamera($view, $proj));
                $sys->update($world, 1 / 60);
                $sys->render($world);
                foreach ($list->ofType(DrawMeshInstanced::class) as $cmd) {
                    $sum = md5($sum . json_encode($cmd->flatMatrices) . $cmd->instanceCount);
                }
                foreach ($emitters as $em) {
                    $sum = md5($sum . json_encode($em->particles) . $em->spawnAccumulator);
                }
            }
        } finally {
            ini_set('serialize_precision', (string) $previous);
        }

        self::assertSame(self::GOLDEN, $sum);
        self::assertSame(29280519, mt_rand(), 'the random sequence is consumed in the same order');
    }

    public function testIdleEmitterSpawnsOnceItIsOwedAParticle(): void
    {
        $world = new World();
        $sys = new ParticleSystem(new RenderCommandList());
        $e = $world->createEntity();
        $em = new ParticleEmitter(rate: 0.0, lifetime: 5.0, maxParticles: 10);
        $e->attach($em);
        $e->attach(new Transform3D(position: new Vec3(3.0, 0.0, 0.0)));

        $sys->update($world, 1.0);
        self::assertSame([], $em->particles);

        $em->spawnAccumulator = 2.0;
        $sys->update($world, 0.1);
        self::assertCount(2, $em->particles);
        self::assertSame(3.0, $em->particles[0][0]);

        $em->rate = 10.0;
        $sys->update($world, 0.1);
        self::assertCount(3, $em->particles);
    }
}
