<?php

declare(strict_types=1);

namespace PHPolygon\Testing;

use PHPolygon\Component\AmbientLight;
use PHPolygon\Component\Camera3DComponent;
use PHPolygon\Component\DirectionalLight;
use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\Transform3D;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Color;
use PHPolygon\Scene\SceneBuilder;

/**
 * Fixed views of humanoid figures in a plain studio, for before / after images of
 * a change to a figure kit. It compares nothing and captures nothing: the caller
 * runs the engine, aims the camera shot by shot and saves the frames. Camera and
 * light are fixed, so two runs show the same pixels.
 */
final class FigurePreview
{
    /** Frames to wait after aiming before a shot is saved. */
    public const int SETTLE_FRAMES = 6;

    /**
     * Orbit views around a figure's ground point (the figure faces +Z):
     * name => [target x, target height, distance, orbit angle (0 = from the front), field of view].
     */
    public const array VIEWS = [
        'portrait-front' => [0.0, 1.66, 1.05, 0.0, 30.0],
        'portrait-34' => [0.0, 1.66, 1.05, 0.62, 30.0],
        'full-front' => [0.0, 0.92, 3.6, 0.0, 38.0],
        'full-side' => [0.0, 0.92, 3.6, M_PI / 2.0, 38.0],
        'full-34' => [0.0, 0.92, 3.6, -0.7, 38.0],
        'full-back' => [0.0, 0.92, 3.6, M_PI, 38.0],
        'upper-34' => [0.0, 1.30, 1.9, 0.55, 32.0],
        // The figure's own right hand (at -X): from the front, from outside, from inside-front.
        'hand-front' => [-0.245, 0.73, 0.55, 0.0, 28.0],
        'hand-outer' => [-0.245, 0.73, 0.55, -M_PI / 2.0, 28.0],
        'hand-inner' => [-0.245, 0.73, 0.55, 0.85, 28.0],
        'feet' => [0.0, 0.12, 1.1, 0.7, 34.0],
    ];

    /** First-person views: name => camera pitch (radians, negative = down). */
    public const array EYE_VIEWS = [
        'fp-35' => -0.62,
        'fp-55' => -0.96,
        'fp-80' => -1.40,
    ];

    /**
     * @param array<string, array{origin: Vec3, views: list<string>, facesAway?: bool}> $figures
     *        figure name => ground point, wanted views and whether it faces -Z instead of +Z
     * @param list<string> $onlyFigures empty = all
     * @param list<string> $onlyViews empty = all
     * @return list<FigurePreviewShot>
     */
    public static function shots(array $figures, array $onlyFigures = [], array $onlyViews = []): array
    {
        $shots = [];
        foreach ($figures as $figure => $setup) {
            if ($onlyFigures !== [] && !in_array($figure, $onlyFigures, true)) {
                continue;
            }
            foreach ($setup['views'] as $view) {
                if ($onlyViews !== [] && !in_array($view, $onlyViews, true)) {
                    continue;
                }
                [$tx, $ty, $dist, $orbit, $fov] = self::VIEWS[$view]
                    ?? throw new \InvalidArgumentException("Unknown preview view '{$view}'");
                if ($setup['facesAway'] ?? false) {
                    $orbit += M_PI;
                    $tx = -$tx;
                }
                $target = $setup['origin']->add(new Vec3($tx, $ty, 0.0));
                $shots[] = new FigurePreviewShot(
                    "{$figure}-{$view}",
                    // A camera at yaw a looks toward (-sin a, 0, -cos a).
                    $target->add(new Vec3(sin($orbit) * $dist, 0.0, cos($orbit) * $dist)),
                    Quaternion::fromEuler(0.0, fmod($orbit, 2.0 * M_PI), 0.0),
                    $fov,
                    0.05,
                );
            }
        }

        return $shots;
    }

    /**
     * The {@see EYE_VIEWS} through the eyes of a figure standing at $origin and
     * facing -Z.
     *
     * @param list<string> $onlyViews empty = all
     * @return list<FigurePreviewShot>
     */
    public static function eyeShots(
        string $figure,
        Vec3 $origin,
        array $onlyViews = [],
        float $eyeHeight = 1.68,
        float $fov = 75.0,
        float $near = 0.3,
    ): array {
        $shots = [];
        foreach (self::EYE_VIEWS as $view => $pitch) {
            if ($onlyViews !== [] && !in_array($view, $onlyViews, true)) {
                continue;
            }
            $shots[] = new FigurePreviewShot(
                "{$figure}-{$view}",
                $origin->add(new Vec3(0.0, $eyeHeight, 0.0)),
                Quaternion::fromEuler($pitch, 0.0, 0.0),
                $fov,
                $near,
                true,
            );
        }

        return $shots;
    }

    /**
     * Floor, sun, ambient light and camera ("Preview_*"). The floor mesh and its
     * material are registered by the caller.
     */
    public static function declareStudio(SceneBuilder $builder, string $floorMeshId, string $floorMaterialId, Vec3 $floorPosition): void
    {
        $builder->entity('Preview_Floor')
            ->with(new Transform3D(position: $floorPosition))
            ->with(new MeshRenderer(meshId: $floorMeshId, materialId: $floorMaterialId));
        $builder->entity('Preview_Sun')
            ->with(new Transform3D())
            ->with(new DirectionalLight(
                direction: (new Vec3(0.45, -0.75, -0.55))->normalize(),
                color: new Color(1.0, 0.97, 0.92),
                intensity: 0.55,
            ));
        $builder->entity('Preview_Ambient')
            ->with(new AmbientLight(color: new Color(0.72, 0.78, 0.88), intensity: 0.10));
        $builder->entity('Preview_Camera')
            ->with(new Transform3D(position: new Vec3(0.0, 1.6, 3.0)))
            ->with(new Camera3DComponent(fov: 30.0, near: 0.05, far: 200.0));
    }

    /** Put the studio camera onto a shot. */
    public static function aim(FigurePreviewShot $shot, Transform3D $camera, Camera3DComponent $lens): void
    {
        $camera->position = $shot->eye;
        $camera->rotation = $shot->rotation;
        $camera->worldMatrix = $camera->getLocalMatrix();
        $lens->fov = $shot->fov;
        $lens->near = $shot->near;
    }
}
