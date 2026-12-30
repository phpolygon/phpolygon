<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPUnit\Framework\TestCase;
use PHPolygon\Component\NameTag;
use PHPolygon\Component\RigidAttachment;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;
use PHPolygon\System\RigidAttachmentSystem;

class RigidAttachmentSystemTest extends TestCase
{
    private World $world;

    private Transform3D $anchor;

    private Transform3D $part;

    private RigidAttachment $attachment;

    protected function setUp(): void
    {
        $this->world = new World();
        $this->anchor = new Transform3D(position: new Vec3(10.0, 0.0, 0.0));
        $this->world->createEntity()->attach(new NameTag('hull'))->attach($this->anchor);
        $this->part = new Transform3D(position: new Vec3(12.0, 1.0, 0.0));
        $this->attachment = RigidAttachment::at('hull', $this->anchor->position, $this->anchor->rotation, $this->part->position, $this->part->rotation);
        $this->world->createEntity()->attach($this->part)->attach($this->attachment);
        $this->world->addSystem(new RigidAttachmentSystem());
    }

    public function testThePartKeepsItsPlaceWhileTheAnchorStands(): void
    {
        $this->world->update(0.1);

        self::assertEqualsWithDelta(12.0, $this->part->position->x, 1e-9);
        self::assertEqualsWithDelta(1.0, $this->part->position->y, 1e-9);
    }

    public function testThePartFollowsAMovedAndTurnedAnchor(): void
    {
        $this->world->update(0.1);
        $this->anchor->position = new Vec3(0.0, 0.0, 5.0);
        $this->anchor->rotation = Quaternion::fromAxisAngle(new Vec3(0.0, 1.0, 0.0), M_PI / 2.0);
        $this->world->update(0.1);

        // Local +X turns to world -Z.
        self::assertEqualsWithDelta(0.0, $this->part->position->x, 1e-9);
        self::assertEqualsWithDelta(1.0, $this->part->position->y, 1e-9);
        self::assertEqualsWithDelta(3.0, $this->part->position->z, 1e-9);
        self::assertEqualsWithDelta(3.0, $this->part->worldMatrix->getTranslation()->z, 1e-9);
    }

    public function testAHiddenPartIsSunkAndComesBack(): void
    {
        $this->attachment->hidden = true;
        $this->world->update(0.1);
        self::assertEqualsWithDelta(1.0 - RigidAttachmentSystem::SUNK, $this->part->position->y, 1e-9);

        $this->attachment->hidden = false;
        $this->world->update(0.1);
        self::assertEqualsWithDelta(1.0, $this->part->position->y, 1e-9);
    }

    public function testAnotherWriterIsNotFoughtWhileNothingChanges(): void
    {
        $this->world->update(0.1);
        $this->part->position = new Vec3(1.0, 2.0, 3.0);
        $this->world->update(0.1);

        self::assertEqualsWithDelta(2.0, $this->part->position->y, 1e-9);
    }

    public function testAMissingAnchorLeavesThePartAlone(): void
    {
        $this->attachment->anchor = 'nothing';
        $this->attachment->hidden = true;
        $this->world->update(0.1);

        self::assertEqualsWithDelta(1.0, $this->part->position->y, 1e-9);
    }
}
