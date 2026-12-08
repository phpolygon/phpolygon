<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Testing;

use PHPolygon\Component\Camera3DComponent;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Math\Vec3;
use PHPolygon\Scene\SceneBuilder;
use PHPolygon\Testing\FigurePreview;
use PHPUnit\Framework\TestCase;

final class FigurePreviewTest extends TestCase
{
    public function testShotsLookAtTheFigureFromItsFront(): void
    {
        $figures = [
            'a' => ['origin' => new Vec3(0.0, 0.0, 0.0), 'views' => ['full-front', 'feet']],
            'b' => ['origin' => new Vec3(30.0, 0.0, -30.0), 'views' => ['full-front'], 'facesAway' => true],
        ];
        $shots = FigurePreview::shots($figures);

        self::assertSame(['a-full-front', 'a-feet', 'b-full-front'], array_column($shots, 'name'));
        self::assertTrue($shots[0]->eye->equals(new Vec3(0.0, 0.92, 3.6), 1e-9));
        self::assertTrue($shots[2]->eye->equals(new Vec3(30.0, 0.92, -33.6), 1e-9));
        self::assertSame(['a-feet'], array_column(FigurePreview::shots($figures, ['a'], ['feet']), 'name'));
    }

    public function testEyeShotsAreFirstPersonAndAimSetsTheCamera(): void
    {
        $shots = FigurePreview::eyeShots('player', new Vec3(1.0, 0.0, 2.0));
        self::assertCount(3, $shots);
        self::assertTrue($shots[0]->firstPerson);

        $builder = new SceneBuilder();
        FigurePreview::declareStudio($builder, 'floor', 'floor_mat', new Vec3(0.0, -0.1, 0.0));
        $world = new World();
        $map = $builder->materialize($world);
        $camera = $world->getComponent($map['Preview_Camera'], Transform3D::class);
        $lens = $world->getComponent($map['Preview_Camera'], Camera3DComponent::class);
        FigurePreview::aim($shots[0], $camera, $lens);

        self::assertSame(75.0, $lens->fov);
        self::assertSame(0.3, $lens->near);
        self::assertTrue($camera->position->equals(new Vec3(1.0, 1.68, 2.0), 1e-9));
    }
}
