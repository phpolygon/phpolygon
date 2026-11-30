<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Camera;

use InvalidArgumentException;
use PHPolygon\Camera\CameraPointerConfig;
use PHPolygon\Camera\CameraPointerControl;
use PHPolygon\Camera\GroundCamera;
use PHPolygon\Camera\OrbitCamera;
use PHPolygon\Camera\PointerClick;
use PHPolygon\Math\ScreenPointUnprojector;
use PHPolygon\Math\Vec2;
use PHPolygon\Math\Vec3;
use PHPolygon\Runtime\KeyModifiers;
use PHPolygon\Testing\ScriptedInput;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class CameraPointerControlTest extends TestCase
{
    private const W = 1600;
    private const H = 900;
    private const LEFT = CameraPointerConfig::BUTTON_LEFT;
    private const RIGHT = CameraPointerConfig::BUTTON_RIGHT;
    private const MIDDLE = CameraPointerConfig::BUTTON_MIDDLE;

    private ScriptedInput $input;
    private CameraPointerControl $control;
    private OrbitCamera $camera;

    protected function setUp(): void
    {
        $this->input = new ScriptedInput();
        $this->control = new CameraPointerControl();
        $this->camera = new OrbitCamera(distance: 40.0);
        $this->camera->update(0.0, self::W, self::H);
    }

    private function unprojector(): ScreenPointUnprojector
    {
        return new ScreenPointUnprojector(
            $this->camera->viewMatrix(),
            $this->camera->projectionMatrix(self::W, self::H),
            self::W,
            self::H,
        );
    }

    private function ground(float $x, float $y): Vec3
    {
        $point = $this->unprojector()->screenToGround($x, $y);
        self::assertNotNull($point);

        return $point;
    }

    /** One frame: the control, then the camera. */
    private function frame(
        bool $overUi = false,
        float $scale = 1.0,
        ?\Closure $canGrab = null,
        ?string $view = null,
        ?GroundCamera $camera = null,
    ): ?PointerClick {
        $click = $this->control->update(
            $camera ?? $this->camera,
            $this->input,
            $this->unprojector(),
            $overUi,
            $scale,
            $canGrab,
            $view,
        );
        $this->input->endFrame();
        $this->camera->update(0.0, self::W, self::H);

        return $click;
    }

    private function press(int $button, float $x = 800.0, float $y = 500.0): void
    {
        $this->input->setMouse($x, $y)->clickMouse($button);
        $this->frame();
    }

    public function testAReleaseBelowTheThresholdIsAClickAndMovesNothing(): void
    {
        $this->press(self::LEFT);
        $this->input->setMouse(803.0, 504.0);
        self::assertNull($this->frame());
        $this->input->releaseMouse(self::LEFT);
        $click = $this->frame();
        self::assertNotNull($click);
        self::assertSame(self::LEFT, $click->button);
        self::assertSame(803.0, $click->position->x);
        self::assertSame(0.0, $this->camera->target()->x);
        self::assertNull($this->control->grabbedButton());
    }

    public function testPressAndReleaseWithinOneFrameClicks(): void
    {
        $this->input->setMouse(800.0, 500.0)->clickMouse(self::LEFT);
        $this->input->releaseMouse(self::LEFT);
        self::assertNotNull($this->frame());
    }

    public function testOnlyClickButtonsClick(): void
    {
        $this->press(self::RIGHT);
        $this->input->releaseMouse(self::RIGHT);
        self::assertNull($this->frame());
    }

    #[TestWith([0])]
    #[TestWith([2])]
    public function testDraggingTakesTheGroundAlong(int $button): void
    {
        $this->press($button);
        $ground = $this->ground(800.0, 500.0);
        $this->input->setMouse(860.0, 530.0);
        $this->frame();
        self::assertTrue($this->control->isDragging());
        self::assertFalse($this->control->isOrbiting());
        $now = $this->ground(860.0, 530.0);
        self::assertEqualsWithDelta($ground->x, $now->x, 1e-6);
        self::assertEqualsWithDelta($ground->z, $now->z, 1e-6);
        $this->input->releaseMouse($button);
        self::assertNull($this->frame(), 'A drag is no click.');
    }

    public function testTheRightButtonOrbits(): void
    {
        $this->press(self::RIGHT);
        $this->input->setMouse(900.0, 540.0);
        $this->frame();
        self::assertEqualsWithDelta(360.0 - 35.0, $this->camera->yaw(), 1e-9);
        self::assertEqualsWithDelta(45.0 + 14.0, $this->camera->pitch(), 1e-9);
        self::assertSame(0.0, $this->camera->target()->x);
    }

    public function testTheThresholdAndTheSensitivityScaleWithTheUi(): void
    {
        $this->input->setMouse(800.0, 500.0)->clickMouse(self::RIGHT);
        $this->frame(scale: 2.0);
        $this->input->setMouse(811.0, 500.0);
        $this->frame(scale: 2.0);
        self::assertFalse($this->control->isDragging(), '11 units are below 6 logical pixels at scale 2.');
        $this->input->setMouse(820.0, 500.0);
        $this->frame(scale: 2.0);
        self::assertEqualsWithDelta(360.0 - 10.0 * 0.35, $this->camera->yaw(), 1e-9);
    }

    public function testTheMiddleButtonDragsAtOnceAndOrbitsWithShift(): void
    {
        $this->press(self::MIDDLE);
        self::assertTrue($this->control->isDragging());
        $this->input->setMouse(801.0, 500.0);
        $this->frame();
        self::assertNotSame(0.0, $this->camera->target()->x);
        $this->input->releaseMouse(self::MIDDLE);
        $this->frame();

        $this->input->press(KeyModifiers::KEY_RIGHT_SHIFT);
        $this->press(self::MIDDLE);
        self::assertTrue($this->control->isOrbiting());
        $this->input->setMouse(750.0, 500.0);
        $this->frame();
        self::assertEqualsWithDelta(17.5, $this->camera->yaw(), 1e-9);
    }

    public function testACameraThatCannotOrbitIsPanned(): void
    {
        $flat = new class implements GroundCamera {
            /** @var list<array{float, float}> */
            public array $pans = [];

            public function zoomBy(float $steps, ?Vec3 $anchor = null): void {}

            public function pan(float $dx, float $dz): void
            {
                $this->pans[] = [$dx, $dz];
            }

            public function groundHeight(): float
            {
                return 0.0;
            }
        };
        $this->input->setMouse(800.0, 500.0)->clickMouse(self::RIGHT);
        $this->frame(camera: $flat);
        $this->input->setMouse(860.0, 500.0);
        $this->frame(camera: $flat);
        self::assertFalse($this->control->isOrbiting());
        self::assertCount(1, $flat->pans);
        self::assertLessThan(0.0, $flat->pans[0][0]);
    }

    public function testThePanelsBlockTheStartTheWheelAndTheClick(): void
    {
        $this->input->setMouse(800.0, 500.0)->clickMouse(self::LEFT)->setScroll(0.0, 2.0);
        $this->frame(overUi: true);
        self::assertNull($this->control->grabbedButton());
        self::assertSame(40.0, $this->camera->distance());

        $this->press(self::RIGHT);
        $this->input->setMouse(900.0, 500.0);
        $this->frame(overUi: true);
        self::assertNotSame(0.0, $this->camera->yaw(), 'A running drag goes on over a panel.');
        $this->input->releaseMouse(self::RIGHT);
        self::assertNull($this->frame(overUi: true));
        self::assertNull($this->control->grabbedButton());

        $this->press(self::LEFT);
        $this->input->releaseMouse(self::LEFT);
        self::assertNull($this->frame(overUi: true));
    }

    public function testSomebodyElseMayClaimAPress(): void
    {
        $asked = [];
        $canGrab = function (int $button, Vec2 $pointer) use (&$asked): bool {
            $asked[] = $button;

            return $button === self::MIDDLE;
        };
        $this->input->setMouse(800.0, 500.0)->clickMouse(self::LEFT)->clickMouse(self::MIDDLE);
        $this->frame(canGrab: $canGrab);
        self::assertSame([self::LEFT, self::MIDDLE], $asked);
        self::assertSame(self::MIDDLE, $this->control->grabbedButton());
    }

    public function testADragEndsWhenTheViewOrTheCameraChanges(): void
    {
        $this->input->setMouse(800.0, 500.0)->clickMouse(self::RIGHT);
        $this->frame(view: 'a');
        $this->input->setMouse(900.0, 500.0);
        $this->frame(view: 'b');
        self::assertNull($this->control->grabbedButton());
        self::assertSame(0.0, $this->camera->yaw());

        $this->press(self::RIGHT);
        $other = new OrbitCamera();
        $this->input->setMouse(900.0, 500.0);
        $this->frame(camera: $other);
        self::assertNull($this->control->grabbedButton());
        self::assertSame(0.0, $other->yaw());
    }

    public function testCancelLetsGo(): void
    {
        $this->press(self::RIGHT);
        $this->control->cancel();
        $this->input->setMouse(900.0, 500.0);
        $this->frame();
        self::assertSame(0.0, $this->camera->yaw());
    }

    public function testTheWheelZoomsTowardsThePointerAndIsCapped(): void
    {
        $this->input->setMouse(950.0, 560.0)->setScroll(0.0, 50.0);
        $anchor = $this->ground(950.0, 560.0);
        $this->frame();
        self::assertEqualsWithDelta(40.0 / 1.2 ** 5, $this->camera->distance(), 1e-9);
        $now = $this->ground(950.0, 560.0);
        self::assertEqualsWithDelta($anchor->x, $now->x, 1e-6);
        self::assertEqualsWithDelta($anchor->z, $now->z, 1e-6);
    }

    public function testButtonsAndKeysAreConfigurable(): void
    {
        $this->control = new CameraPointerControl(new CameraPointerConfig(
            panButtons: [self::RIGHT],
            orbitButtons: [self::LEFT],
            modifiedOrbitButtons: [],
            clickButtons: [self::RIGHT],
            immediateButtons: [],
            yawDegreesPerPixel: -1.0,
            pitchDegreesPerPixel: 0.0,
        ));
        $this->press(self::LEFT);
        $this->input->setMouse(810.0, 600.0);
        $this->frame();
        self::assertEqualsWithDelta(10.0, $this->camera->yaw(), 1e-9);
        self::assertSame(45.0, $this->camera->pitch());
        $this->input->releaseMouse(self::LEFT);
        $this->frame();
        $this->press(self::MIDDLE);
        self::assertNull($this->control->grabbedButton(), 'An unlisted button is left alone.');
    }

    /** @param array<string, mixed> $arguments */
    #[TestWith([['orbitButtons' => [0]]])]
    #[TestWith([['modifiedOrbitButtons' => [1]]])]
    #[TestWith([['clickButtons' => [4]]])]
    #[TestWith([['immediateButtons' => [0]]])]
    #[TestWith([['dragThreshold' => -1.0]])]
    public function testContradictingSettingsAreRejected(array $arguments): void
    {
        $this->expectException(InvalidArgumentException::class);
        new CameraPointerConfig(...$arguments);
    }
}
