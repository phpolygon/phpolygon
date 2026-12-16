<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\ProgressBoard;
use PHPolygon\Component\SurfaceText;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\Serializer\AttributeSerializer;
use PHPolygon\ECS\World;
use PHPolygon\Event\EventDispatcher;
use PHPolygon\Event\ProgressBoardActivated;
use PHPolygon\Math\Vec3;
use PHPolygon\Prefab\ProgressBoardPrefab;
use PHPolygon\Scene\SceneBuilder;
use PHPolygon\System\ProgressBoardSystem;
use PHPUnit\Framework\TestCase;

final class ProgressBoardSystemTest extends TestCase
{
    private World $world;
    /** @var array<string, int> */
    private array $ids;
    private int $calls = 0;
    private int $language = 0;
    private ProgressBoardSystem $system;
    /** @var list<ProgressBoardActivated> */
    private array $events = [];

    protected function setUp(): void
    {
        $this->world = new World();
        $builder = new SceneBuilder();
        ProgressBoardPrefab::place(
            $builder,
            'Board',
            new Vec3(10.0, 2.0, 5.0),
            new Vec3(0.0, 0.0, 1.0),
            2.0,
            1.0,
            'plate_mat',
            'track_mat',
            'fill_mat',
            new SurfaceText(),
        );
        $this->ids = $builder->materialize($this->world);
        $dispatcher = new EventDispatcher();
        $dispatcher->listen(ProgressBoardActivated::class, function (ProgressBoardActivated $e): void {
            $this->events[] = $e;
        });
        // A toy translation: "<key>|<language>" with the parameters named in it.
        $resolve = function (string $key, array $params): string {
            $this->calls++;
            $text = "{$key}/" . $this->language;
            foreach ($params as $name => $value) {
                $text .= " {$name}={$value}";
            }

            return $text;
        };
        $this->system = new ProgressBoardSystem($resolve, $dispatcher, fn (): int => $this->language);
        $this->world->addSystem($this->system);
    }

    private function board(): ProgressBoard
    {
        return $this->world->getComponent($this->ids['Board'], ProgressBoard::class);
    }

    private function text(): SurfaceText
    {
        return $this->world->getComponent($this->ids['Board_Text'], SurfaceText::class);
    }

    private function fill(): Transform3D
    {
        return $this->world->getComponent($this->ids['Board_Fill'], Transform3D::class);
    }

    public function testThePrefabBuildsTheNamedPartsAndABoardThatKnowsItsTrack(): void
    {
        foreach (['Board', 'Board_Plate', 'Board_Text', 'Board_Track', 'Board_Fill'] as $name) {
            self::assertArrayHasKey($name, $this->ids);
        }
        self::assertEqualsWithDelta(2.0 * 0.94, $this->board()->trackWidth, 1e-9);
        self::assertSame(ProgressBoard::MAX_LINES, $this->text()->maxLines);
        self::assertFalse($this->world->getComponent($this->ids['Board_Fill'], MeshRenderer::class)->visible, 'empty bar: no fill');
    }

    public function testKeysAreResolvedByTheGamesResolverWithTheirParametersAndReadyTextsNeedNoResolver(): void
    {
        $this->board()->setLine(0, 'board.build', ['name' => 'Pier', 'pct' => 40]);
        $this->board()->setText(1, 'Ready text');
        $this->system->update($this->world, 0.016);
        self::assertSame("board.build/0 name=Pier pct=40\nReady text", $this->text()->text);
        self::assertSame(1, $this->calls, 'only the key line asked the resolver');
        self::assertSame(['board.build/0 name=Pier pct=40', 'Ready text'], $this->system->linesOf($this->world, $this->ids['Board']));
    }

    public function testNothingIsResolvedAgainUntilSomethingChangesOrTheLanguageDoes(): void
    {
        $this->board()->setLine(0, 'a');
        $this->system->update($this->world, 0.016);
        $calls = $this->calls;
        $this->system->update($this->world, 0.016);
        $this->system->update($this->world, 0.016);
        self::assertSame($calls, $this->calls, 'a still board costs nothing');

        $this->board()->setLine(0, 'a');
        $this->system->update($this->world, 0.016);
        self::assertSame($calls, $this->calls, 'the same line again is no change');

        $this->language = 1;
        $this->system->update($this->world, 0.016);
        self::assertSame('a/1', $this->text()->text);

        $before = $this->calls;
        $this->board()->touch();
        $this->system->update($this->world, 0.016);
        self::assertSame($before + 1, $this->calls, 'touch() draws once more');
    }

    public function testTheBarGrowsFromItsLeftEndAndHidesAtZero(): void
    {
        $track = $this->board()->trackWidth;
        $this->board()->setProgress(0.25);
        $this->system->update($this->world, 0.016);
        self::assertEqualsWithDelta($track * 0.25, $this->fill()->scale->x, 1e-9);
        self::assertEqualsWithDelta(-$track / 2.0 + $track * 0.125, $this->fill()->position->x, 1e-9, 'left end stays put');
        self::assertTrue($this->world->getComponent($this->ids['Board_Fill'], MeshRenderer::class)->visible);

        $this->board()->setProgress(1.0);
        $this->system->update($this->world, 0.016);
        self::assertEqualsWithDelta($track, $this->fill()->scale->x, 1e-9);
        self::assertEqualsWithDelta(0.0, $this->fill()->position->x, 1e-9);

        $this->board()->setProgress(0.0);
        $this->system->update($this->world, 0.016);
        self::assertFalse($this->world->getComponent($this->ids['Board_Fill'], MeshRenderer::class)->visible);

        $this->board()->setProgress(7.0);
        self::assertSame(1.0, $this->board()->progress, 'clamped');
    }

    public function testAUseIsReportedOncePerActivationWithTheResolvedLines(): void
    {
        $this->board()->setLine(0, 'k', ['n' => 3]);
        $this->board()->setProgress(0.5);
        $this->board()->activate();
        $this->board()->activate();
        $this->system->update($this->world, 0.016);

        self::assertCount(2, $this->events);
        self::assertSame($this->ids['Board'], $this->events[0]->entityId);
        self::assertSame(0.5, $this->events[0]->progress);
        self::assertSame(['k/0 n=3'], $this->events[0]->lines);
        self::assertSame([$this->ids['Board'], $this->ids['Board']], $this->system->takeActivated());
        self::assertSame([], $this->system->takeActivated());

        $this->system->update($this->world, 0.016);
        self::assertCount(2, $this->events, 'not again');
    }

    public function testSlotsAreLimitedAndAnEmptiedLineLeavesTheDialogue(): void
    {
        $board = $this->board();
        $board->setLine(0, 'x');
        $board->setLine(2, 'z');
        self::assertSame(['x/0', 'z/0'], $this->system->linesOf($this->world, $this->ids['Board']));
        $board->clearLine(0);
        self::assertSame(['z/0'], $this->system->linesOf($this->world, $this->ids['Board']));
        $this->expectException(\InvalidArgumentException::class);
        $board->setLine(3, 'too many');
    }

    public function testTheBoardSurvivesTheSerializer(): void
    {
        $board = new ProgressBoard();
        $board->setLine(1, 'm', ['a' => 1]);
        $board->setProgress(0.75);
        $board->trackWidth = 1.5;
        $serializer = new AttributeSerializer();
        $back = $serializer->fromArray($serializer->toArray($board), ProgressBoard::class);

        self::assertInstanceOf(ProgressBoard::class, $back);
        self::assertSame(0.75, $back->progress);
        self::assertSame(1.5, $back->trackWidth);
        self::assertSame('m', $back->lines[1]['key']);
        self::assertSame(['a' => 1], $back->lines[1]['params']);
    }

    public function testThePrefabRefusesAnImpossibleSize(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ProgressBoardPrefab::place(new SceneBuilder(), 'X', new Vec3(0, 0, 0), new Vec3(0, 0, 1), 1.0, 0.1, 'a', 'b', 'c', new SurfaceText(), barHeight: 0.08);
    }
}
