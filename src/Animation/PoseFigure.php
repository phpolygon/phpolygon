<?php

declare(strict_types=1);

namespace PHPolygon\Animation;

use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\NameTag;
use PHPolygon\Component\PosePlayer;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;

/**
 * Builds the entities of a {@see PoseDocument} figure in a World: a root with the
 * {@see PosePlayer}, one bound child per joint in the rest pose, and the joint's
 * {@see PosePart} on it (on a child of its own when the part has an offset, because the
 * player writes the joint entity's transform).
 */
final class PoseFigure
{
    private function __construct() {}

    /**
     * @param string $clip clip name of the document to play, '' = none
     * @return int the root entity id
     */
    public static function spawn(
        World $world,
        PoseDocument $document,
        ?Vec3 $position = null,
        ?Quaternion $rotation = null,
        string $clip = '',
    ): int {
        if (PoseLibrary::rig($document->id) !== $document->rig) {
            throw new \LogicException("PoseFigure: call register() on document '{$document->id}' first");
        }
        if ($clip !== '' && !isset($document->clips[$clip])) {
            throw new \InvalidArgumentException("PoseFigure: document '{$document->id}' has no clip '{$clip}'");
        }

        $root = $world->createEntity();
        $rootTransform = new Transform3D($position, $rotation);
        $root->attach($rootTransform);
        $root->attach(new NameTag($document->id));

        $bindings = [];
        foreach ($document->rig->solve(new Pose()) as $joint => [$at, $turn]) {
            $entity = $world->createEntity();
            $transform = new Transform3D($at, $turn);
            $entity->attach($transform);
            $entity->attach(new NameTag("{$document->id}.{$joint}"));
            $rootTransform->addChild($transform, $entity->id, $root->id);
            $bindings[$joint] = $entity->id;

            $part = $document->parts[$joint] ?? null;
            if ($part === null) {
                continue;
            }
            $holder = $entity;
            if ($part->offset->x !== 0.0 || $part->offset->y !== 0.0 || $part->offset->z !== 0.0) {
                $holder = $world->createEntity();
                $offset = new Transform3D($part->offset);
                $holder->attach($offset);
                $holder->attach(new NameTag("{$document->id}.{$joint}.part"));
                $transform->addChild($offset, $holder->id, $entity->id);
            }
            $holder->attach(new MeshRenderer($part->meshId, $part->materialId));
        }

        $root->attach(new PosePlayer($document->id, $bindings, $clip === '' ? '' : $document->clipId($clip)));
        return $root->id;
    }
}
