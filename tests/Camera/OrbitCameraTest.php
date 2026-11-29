<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Camera;

use InvalidArgumentException;
use PHPolygon\Camera\OrbitCamera;
use PHPolygon\Camera\OrbitCameraConfig;
use PHPolygon\Camera\OrbitSubject;
use PHPolygon\Math\Rect;
use PHPolygon\Math\ScreenPointUnprojector;
use PHPolygon\Math\Vec2;
use PHPolygon\Math\Vec3;
use PHPolygon\Math\Vec4;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class OrbitCameraTest extends TestCase
{
    private const W = 1600;
    private const H = 900;

    /** A view area off the middle of the viewport, as between side panels. */
    private function area(): Rect
    {
        return new Rect(300.0, 60.0, 900.0, 700.0);
    }

    private function camera(?OrbitCameraConfig $config = null): OrbitCamera
    {
        $camera = new OrbitCamera($config ?? new OrbitCameraConfig(), 40.0);
        $camera->setViewArea($this->area());
        $camera->update(0.0, self::W, self::H);

        return $camera;
    }

    private function settle(OrbitCamera $camera): void
    {
        $camera->update(0.0, self::W, self::H);
    }

    private function screenOf(OrbitCamera $camera, Vec3 $point): Vec2
    {
        $clip = $camera->projectionMatrix(self::W, self::H)->multiply($camera->viewMatrix())
            ->multiplyVec4(new Vec4($point->x, $point->y, $point->z, 1.0));
        self::assertGreaterThan(0.0, $clip->w);

        return new Vec2(
            ($clip->x / $clip->w + 1.0) / 2.0 * self::W,
            (1.0 - $clip->y / $clip->w) / 2.0 * self::H,
        );
    }

    private function groundUnder(OrbitCamera $camera, Vec2 $screen): Vec3
    {
        $unprojector = new ScreenPointUnprojector(
            $camera->viewMatrix(),
            $camera->projectionMatrix(self::W, self::H),
            self::W,
            self::H,
        );
        $point = $unprojector->screenToGround($screen->x, $screen->y, $camera->groundHeight());
        self::assertNotNull($point);

        return $point;
    }

    #[TestWith([0.0, 45.0, 0.0])]
    #[TestWith([73.0, 12.0, 3.0])]
    #[TestWith([211.0, 80.0, -2.0])]
    public function testTheTargetStandsInTheMiddleOfTheViewArea(float $yaw, float $pitch, float $height): void
    {
        $camera = $this->camera();
        $camera->setGroundHeight($height);
        $camera->orbit($yaw, $pitch - $camera->pitch());
        $this->settle($camera);
        $screen = $this->screenOf($camera, $camera->target());
        self::assertEqualsWithDelta(750.0, $screen->x, 1e-6);
        self::assertEqualsWithDelta(410.0, $screen->y, 1e-6);
        self::assertSame($height, $camera->target()->y);
    }

    public function testWithoutAViewAreaTheProjectionIsCentred(): void
    {
        $camera = $this->camera();
        $camera->setViewArea(null);
        $screen = $this->screenOf($camera, $camera->target());
        self::assertEqualsWithDelta(self::W / 2, $screen->x, 1e-6);
        self::assertEqualsWithDelta(self::H / 2, $screen->y, 1e-6);
    }

    #[TestWith([0.0, 45.0, 0.0])]
    #[TestWith([73.0, 16.0, 2.5])]
    #[TestWith([211.0, 80.0, -1.0])]
    public function testZoomingKeepsTheAnchorUnderThePointer(float $yaw, float $pitch, float $height): void
    {
        $camera = $this->camera();
        $camera->setGroundHeight($height);
        $camera->orbit($yaw, $pitch - $camera->pitch());
        $this->settle($camera);
        $pointer = new Vec2(860.0, 520.0);
        $anchor = $this->groundUnder($camera, $pointer);
        foreach ([2.0, 3.5, -4.0] as $steps) {
            $camera->zoomBy($steps, $anchor);
            for ($i = 0; $i < 30; $i++) {
                $camera->update(1.0 / 60.0, self::W, self::H);
                $screen = $this->screenOf($camera, $anchor);
                self::assertEqualsWithDelta($pointer->x, $screen->x, 1e-5, "steps {$steps}, frame {$i}");
                self::assertEqualsWithDelta($pointer->y, $screen->y, 1e-5, "steps {$steps}, frame {$i}");
            }
        }
    }

    public function testAFarAnchorIsIgnored(): void
    {
        $camera = $this->camera();
        $camera->zoomBy(1.0, new Vec3(1000.0, 0.0, 0.0));
        $this->settle($camera);
        self::assertSame(0.0, $camera->target()->x);
        self::assertEqualsWithDelta(40.0 / 1.2, $camera->distance(), 1e-9);
    }

    public function testZoomPitchAndPanAreLimitedAndYawWraps(): void
    {
        $camera = $this->camera();
        $camera->zoomBy(100.0);
        self::assertSame(2.0, $camera->distance());
        $camera->zoomBy(-100.0);
        self::assertSame(200.0, $camera->distance());
        $camera->orbit(0.0, 500.0);
        self::assertSame(85.0, $camera->pitch());
        $camera->orbit(0.0, -500.0);
        self::assertSame(10.0, $camera->pitch());
        $camera->orbit(-30.0, 0.0);
        self::assertSame(330.0, $camera->yaw());
        $camera->rotate(3);
        self::assertEqualsWithDelta(15.0, $camera->yaw(), 1e-9);
        $camera->tilt(100);
        self::assertSame(85.0, $camera->pitch());

        // One call moves at most panLimit x shown distance.
        $camera->snapTo(0.0, 45.0, 20.0, Vec3::zero());
        $camera->pan(300.0, 400.0);
        self::assertEqualsWithDelta(6.0, $camera->target()->x, 1e-9);
        self::assertEqualsWithDelta(8.0, $camera->target()->z, 1e-9);
    }

    public function testBoundsHoldTheViewCentreFromTheNextUpdate(): void
    {
        $camera = $this->camera();
        $subject = new OrbitSubject(new Vec3(10.0, 0.0, -5.0), 4.0, 3.0);
        $camera->setBounds($subject->groundBounds(2.0));
        $camera->centerOn(new Vec3(500.0, 0.0, -500.0));
        $this->settle($camera);
        self::assertSame(16.0, $camera->target()->x);
        self::assertSame(-10.0, $camera->target()->z);
        $camera->setBounds(null);
        $camera->centerOn(new Vec3(500.0, 0.0, -500.0));
        $this->settle($camera);
        self::assertSame(500.0, $camera->target()->x);
    }

    public function testTheTopViewTogglesAndRestoresThePitch(): void
    {
        $camera = $this->camera(new OrbitCameraConfig(topPitch: 80.0));
        $camera->tilt(1);
        $camera->toggleTopView();
        self::assertTrue($camera->isTopView());
        self::assertSame(80.0, $camera->pitch());
        $camera->rotate(1);
        self::assertTrue($camera->isTopView(), 'Turning keeps the top view.');
        $camera->toggleTopView();
        self::assertFalse($camera->isTopView());
        self::assertSame(55.0, $camera->pitch());
        $camera->toggleTopView();
        $camera->orbit(0.0, -1.0);
        self::assertFalse($camera->isTopView(), 'Tilting leaves it.');
        self::assertSame(79.0, $camera->pitch());
    }

    #[TestWith([0.0, 45.0, 0.0])]
    #[TestWith([37.0, 12.0, 6.0])]
    #[TestWith([160.0, 84.0, 3.0])]
    #[TestWith([281.0, 30.0, 12.0])]
    public function testFramingPutsTheWholeSubjectIntoTheViewArea(float $yaw, float $pitch, float $rise): void
    {
        $camera = $this->camera();
        $camera->setGroundHeight(1.5);
        $camera->setSubject(new OrbitSubject(new Vec3(30.0, 99.0, -12.0), 14.0, 8.0, $rise, 2.0));
        $camera->orbit($yaw, $pitch - $camera->pitch());
        $this->settle($camera);
        $area = $this->area();
        $touches = false;
        foreach ([-16.0, 16.0] as $dx) {
            foreach ([-10.0, 10.0] as $dz) {
                foreach ([0.0, $rise] as $dy) {
                    $screen = $this->screenOf($camera, new Vec3(30.0 + $dx, 1.5 + $dy, -12.0 + $dz));
                    self::assertGreaterThanOrEqual($area->left() - 1e-5, $screen->x);
                    self::assertLessThanOrEqual($area->right() + 1e-5, $screen->x);
                    self::assertGreaterThanOrEqual($area->top() - 1e-5, $screen->y);
                    self::assertLessThanOrEqual($area->bottom() + 1e-5, $screen->y);
                    $gap = min(
                        $screen->x - $area->left(),
                        $area->right() - $screen->x,
                        $screen->y - $area->top(),
                        $area->bottom() - $screen->y,
                    );
                    $touches = $touches || $gap < 1e-4;
                }
            }
        }
        self::assertTrue($touches, 'The framing is as close as it can be.');
        self::assertSame(30.0, $camera->target()->x);
        self::assertSame(-12.0, $camera->target()->z);
    }

    public function testFramingEndsByHandAndFitReturnsToIt(): void
    {
        $camera = $this->camera();
        $camera->setSubject(new OrbitSubject(Vec3::zero(), 20.0, 10.0, homeYaw: -10.0));
        $camera->fit();
        $this->settle($camera);
        self::assertTrue($camera->isFitted());
        self::assertSame(350.0, $camera->yaw());
        $framed = $camera->distance();

        // The framing follows a smaller view area.
        $camera->setViewArea(new Rect(300.0, 60.0, 450.0, 350.0));
        $this->settle($camera);
        self::assertGreaterThan($framed, $camera->distance());
        $camera->setViewArea($this->area());

        $camera->rotate(1);
        self::assertFalse($camera->isFitted(), 'Another yaw than the home yaw.');
        $camera->rotate(-1);
        $camera->zoomBy(2.0);
        self::assertFalse($camera->isFitted());
        $zoomed = $camera->distance();
        $camera->setViewArea(new Rect(300.0, 60.0, 450.0, 350.0));
        $this->settle($camera);
        self::assertSame($zoomed, $camera->distance());

        $camera->setViewArea($this->area());
        $camera->tilt(1);
        $camera->fit();
        $this->settle($camera);
        self::assertTrue($camera->isFitted());
        self::assertSame(45.0, $camera->pitch());
        self::assertEqualsWithDelta($framed, $camera->distance(), 1e-9);
    }

    public function testALargeSubjectExtendsTheZoomRange(): void
    {
        $camera = $this->camera(new OrbitCameraConfig(maxDistance: 50.0));
        $camera->setSubject(new OrbitSubject(Vec3::zero(), 200.0, 200.0));
        $this->settle($camera);
        $framed = $camera->distance();
        self::assertGreaterThan(50.0, $framed);
        $camera->zoomBy(1.0);
        $camera->zoomBy(-100.0);
        self::assertSame($framed, $camera->distance());
        $camera->setSubject(null);
        $this->settle($camera);
        $camera->zoomBy(-1.0);
        self::assertSame(50.0, $camera->distance());
    }

    public function testTheFirstUpdateJumpsAndLaterOnesMoveSmoothlyAtAnyFrameRate(): void
    {
        $subject = new OrbitSubject(new Vec3(10.0, 0.0, 10.0), 5.0, 5.0, homeYaw: 90.0);
        $cameras = [new OrbitCamera(), new OrbitCamera()];
        foreach ($cameras as $camera) {
            $camera->setSubject($subject);
            $camera->fit();
            $camera->update(1.0 / 60.0, self::W, self::H);
            self::assertSame(90.0, $camera->shownYaw());
            self::assertSame($camera->distance(), $camera->shownDistance());
            self::assertSame(10.0, $camera->target()->x);
            $camera->setGroundHeight(4.0);
            $camera->rotate(2);
            $camera->tilt(1);
            $camera->zoomBy(2.0);
        }
        for ($i = 0; $i < 6; $i++) {
            $cameras[0]->update(1.0 / 60.0, self::W, self::H);
        }
        for ($i = 0; $i < 24; $i++) {
            $cameras[1]->update(1.0 / 240.0, self::W, self::H);
        }
        self::assertGreaterThan(90.0, $cameras[0]->shownYaw());
        self::assertLessThan(120.0, $cameras[0]->shownYaw());
        self::assertEqualsWithDelta($cameras[0]->shownYaw(), $cameras[1]->shownYaw(), 1e-9);
        self::assertEqualsWithDelta($cameras[0]->shownPitch(), $cameras[1]->shownPitch(), 1e-9);
        self::assertEqualsWithDelta($cameras[0]->shownDistance(), $cameras[1]->shownDistance(), 1e-9);
        self::assertEqualsWithDelta($cameras[0]->target()->y, $cameras[1]->target()->y, 1e-9);
    }

    public function testYawTakesTheShortWayRound(): void
    {
        $camera = new OrbitCamera(yaw: 350.0);
        $camera->update(0.0, self::W, self::H);
        $camera->rotate(2);
        $camera->update(0.02, self::W, self::H);
        $yaw = $camera->shownYaw();
        self::assertTrue($yaw > 350.0 || $yaw < 20.0, "Shown yaw {$yaw}.");
    }

    public function testSnappingFliesFromThereAndForgettingJumps(): void
    {
        $camera = new OrbitCamera();
        $camera->setSubject(new OrbitSubject(Vec3::zero(), 5.0, 5.0));
        $camera->snapTo(20.0, 120.0, 500.0, new Vec3(40.0, 2.0, 0.0));
        self::assertSame(500.0, $camera->shownDistance(), 'A start position is not limited in distance.');
        self::assertSame(85.0, $camera->pitch(), 'The pitch is.');
        self::assertSame(2.0, $camera->groundHeight());
        $camera->setGroundHeight(0.0);
        $camera->fit();
        $camera->update(1.0 / 60.0, self::W, self::H);
        self::assertGreaterThan($camera->distance(), $camera->shownDistance());
        self::assertGreaterThan(0.0, $camera->target()->x);

        $camera->forgetHistory();
        $camera->update(1.0 / 60.0, self::W, self::H);
        self::assertSame($camera->distance(), $camera->shownDistance());
        self::assertSame(0.0, $camera->target()->x);
    }

    public function testOnlyJumpsAreCuts(): void
    {
        $camera = new OrbitCamera();
        $camera->update(1.0 / 60.0, self::W, self::H);
        self::assertTrue($camera->consumeCut());
        self::assertFalse($camera->consumeCut());
        $camera->orbit(120.0, 0.0);
        $camera->zoomBy(5.0);
        $camera->update(1.0 / 60.0, self::W, self::H);
        self::assertFalse($camera->consumeCut());
        $camera->snapTo(0.0, 45.0, 10.0, Vec3::zero());
        self::assertTrue($camera->consumeCut());
        $camera->forgetHistory();
        $camera->update(1.0 / 60.0, self::W, self::H);
        self::assertTrue($camera->consumeCut());
    }

    #[TestWith([0.0, 45.0])]
    #[TestWith([123.0, 12.0])]
    #[TestWith([300.0, 85.0])]
    public function testPoseAndGroundAxesFollowTheView(float $yaw, float $pitch): void
    {
        $camera = $this->camera();
        $camera->setViewArea(null);
        $camera->orbit($yaw, $pitch - $camera->pitch());
        $this->settle($camera);
        $pose = $camera->pose();
        self::assertTrue($pose->position->equals($camera->eye(), 1e-9));
        self::assertTrue($pose->forward()->equals($camera->target()->sub($camera->eye())->normalize(), 1e-9));
        $middle = $this->screenOf($camera, $camera->target());
        $right = $this->screenOf($camera, $camera->target()->add($camera->groundRight()));
        $forward = $this->screenOf($camera, $camera->target()->add($camera->groundForward()));
        self::assertGreaterThan($middle->x, $right->x);
        self::assertEqualsWithDelta($middle->y, $right->y, 1e-6);
        self::assertLessThan($middle->y, $forward->y);
        self::assertEqualsWithDelta($middle->x, $forward->x, 1e-6);
    }

    #[TestWith([['maxPitch' => 90.0]])]
    #[TestWith([['minPitch' => -90.0]])]
    #[TestWith([['minPitch' => 50.0, 'maxPitch' => 40.0]])]
    #[TestWith([['defaultPitch' => 5.0]])]
    #[TestWith([['topPitch' => 88.0]])]
    #[TestWith([['minDistance' => 0.0]])]
    #[TestWith([['minDistance' => 30.0, 'maxDistance' => 20.0]])]
    #[TestWith([['zoomStep' => 1.0]])]
    #[TestWith([['fov' => 180.0]])]
    #[TestWith([['near' => 10.0, 'far' => 5.0]])]
    #[TestWith([['turnRate' => NAN]])]
    #[TestWith([['anchorReach' => NAN]])]
    /** @param array<string, float> $arguments */
    public function testBadLimitsAreRejected(array $arguments): void
    {
        $this->expectException(InvalidArgumentException::class);
        new OrbitCameraConfig(...$arguments);
    }
}
