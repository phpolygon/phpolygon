<?php

declare(strict_types=1);

namespace PHPolygon\Tests\UI\Widget;

use PHPolygon\Math\Rect;
use PHPolygon\Rendering\ScaledRenderer2D;
use PHPolygon\Runtime\Input;
use PHPolygon\UI\DefinitionRow;
use PHPolygon\UI\DefinitionRowLayout;
use PHPolygon\UI\UIContext;
use PHPolygon\UI\UIScale;
use PHPolygon\UI\UIStyle;
use PHPolygon\UI\Widget\Button;
use PHPolygon\UI\Widget\Callout;
use PHPolygon\UI\Widget\Label;
use PHPolygon\UI\Widget\Sizing;
use PHPolygon\UI\Widget\TextArea;
use PHPolygon\UI\Widget\VBox;
use PHPolygon\UI\Widget\Widget;
use PHPolygon\UI\Widget\WidgetTree;
use PHPUnit\Framework\TestCase;

/**
 * Widgets make room for a script whose line box exceeds their size-based estimate, and
 * lay out as before for Latin text and for renderers without font metrics.
 */
final class TallScriptLayoutTest extends TestCase
{
    private const string TALL = 'ที่ปั่น';
    private const float SIZE = 20.0;

    public function testASingleLineLabelTakesTheLineBox(): void
    {
        [$renderer, $label] = $this->layOut(new Label(self::TALL));

        self::assertEqualsWithDelta(40.0, $label->getMeasuredHeight(), 1e-9);
        $top = $label->getBounds()->y;
        // ascent 26 - TOP baseline 12.
        self::assertEqualsWithDelta($top + 14.0, $renderer->texts[0][2], 1e-9);
    }

    public function testLatinTextKeepsTheOldLayout(): void
    {
        [$renderer, $label] = $this->layOut(new Label('Hello'));

        self::assertEqualsWithDelta(self::SIZE, $label->getMeasuredHeight(), 1e-9);
        self::assertEqualsWithDelta($label->getBounds()->y, $renderer->texts[0][2], 1e-9);
    }

    public function testARendererWithoutMetricsKeepsTheOldLayout(): void
    {
        $renderer = new LineMetricsRenderer(400, 400);
        $renderer->active = false;
        [, $label] = $this->layOut(new Label(self::TALL), $renderer);

        self::assertEqualsWithDelta(self::SIZE, $label->getMeasuredHeight(), 1e-9);
        self::assertEqualsWithDelta($label->getBounds()->y, $renderer->texts[0][2], 1e-9);
    }

    public function testMeasuringOutsideATreeKeepsTheOldLayout(): void
    {
        $this->layOut(new Label(self::TALL)); // the tree must give its renderer back
        $label = new Label(self::TALL);
        $label->measure(400.0, 400.0, $this->style());

        self::assertEqualsWithDelta(self::SIZE, $label->getMeasuredHeight(), 1e-9);
    }

    public function testAWrappedLabelStepsByThePitch(): void
    {
        $label = new Label(self::TALL . "\n" . self::TALL);
        $label->wrap = true;
        $label->sizing = Sizing::wrap();
        $label->sizing->fillWidth = true;
        [$renderer] = $this->layOut($label);

        self::assertEqualsWithDelta(80.0, $label->getMeasuredHeight(), 1e-9);
        self::assertEqualsWithDelta(40.0, $renderer->texts[1][2] - $renderer->texts[0][2], 1e-9);
        self::assertEqualsWithDelta($label->getBounds()->y + 14.0, $renderer->texts[0][2], 1e-9);
    }

    public function testALabelInAFixedLowBoxIsNotPushedFurtherOut(): void
    {
        $label = new Label(self::TALL);
        $label->sizing = Sizing::fixed(200.0, self::SIZE);
        [$renderer] = $this->layOut($label);

        self::assertEqualsWithDelta($label->getBounds()->y, $renderer->texts[0][2], 1e-9);
    }

    public function testAButtonGrowsAndCentresTheLineBox(): void
    {
        $button = new Button(self::TALL);
        [$renderer] = $this->layOut($button);
        $b = $button->getBounds();

        self::assertEqualsWithDelta(40.0, $b->height, 1e-9);
        // MIDDLE draw: baseline = y + 12 - 9; the box (26 above, 14 below) fills the button.
        $baseline = $renderer->texts[0][2] + 3.0;
        self::assertEqualsWithDelta($b->y, $baseline - 26.0, 1e-9);
        self::assertEqualsWithDelta($b->y + $b->height, $baseline + 14.0, 1e-9);
    }

    public function testALatinButtonKeepsItsHeight(): void
    {
        $button = new Button('OK');
        [$renderer] = $this->layOut($button);
        $b = $button->getBounds();

        self::assertEqualsWithDelta(self::SIZE + 12.0, $b->height, 1e-9);
        self::assertEqualsWithDelta($b->y + $b->height / 2.0, $renderer->texts[0][2], 1e-9);
    }

    public function testATextAreaHoldsItsRowsAtThePitch(): void
    {
        $area = new TextArea('', self::TALL . "\n" . self::TALL . "\nlast\nfourth");
        $area->rows = 4;
        [$renderer] = $this->layOut($area);

        self::assertEqualsWithDelta(4 * 40.0 + $area->padding->vertical(), $area->getMeasuredHeight(), 1e-9);
        self::assertCount(4, $renderer->texts, 'all four rows are visible');
        self::assertEqualsWithDelta(40.0, $renderer->texts[3][2] - $renderer->texts[2][2], 1e-9);
    }

    public function testACalloutStepsByThePitch(): void
    {
        $callout = new Callout();
        $callout->anchor = new Rect(200.0, 300.0, 0.0, 0.0);
        $callout->lines = [self::TALL, self::TALL];
        [$renderer] = $this->layOut($callout);

        self::assertEqualsWithDelta(40.0, $renderer->texts[1][2] - $renderer->texts[0][2], 1e-9);
    }

    public function testAScaledRendererReportsLogicalUnits(): void
    {
        $scale = new UIScale();
        $scale->set(2.0);
        $m = (new ScaledRenderer2D(new LineMetricsRenderer(400, 400), $scale))->textLineMetrics(self::TALL, 10.0);

        self::assertNotNull($m);
        self::assertSame([10.0, 13.0, 7.0, 20.0, 6.0, 9.0], [$m->size, $m->ascent, $m->descent, $m->pitch, $m->topBaseline, $m->alignHeight]);
    }

    public function testADisclosureHoldsATallLabel(): void
    {
        $ui = new UIContext(new LineMetricsRenderer(400, 400), new Input(), new UIStyle(fontSize: self::SIZE));

        self::assertEqualsWithDelta(40.0, $ui->disclosureHeight(self::TALL, 300.0), 1e-9);
        self::assertEqualsWithDelta($ui->rowHeight(), $ui->disclosureHeight('Latin', 300.0), 1e-9);
    }

    public function testADefinitionRowHeadLineGrowsForATallTerm(): void
    {
        $row = new DefinitionRow(self::TALL, 'body', bodySize: self::SIZE, rowGap: 0.0);
        $layout = DefinitionRowLayout::compute(
            $row,
            300.0,
            'default',
            static fn (string $text, string $font, float $size): float => mb_strlen($text) * $size * 0.5,
            static fn (string $font, float $size, string $text): float => $size * (preg_match('/[^\x00-\x7F]/', $text) === 1 ? 2.0 : 1.2),
        );

        $body = array_values(array_filter($layout->items, static fn (array $i): bool => $i['part'] === 'body'))[0];
        self::assertEqualsWithDelta(40.0, $body['y'], 1e-9);
        self::assertEqualsWithDelta(0.0, $layout->items[0]['y'], 1e-9);
    }

    private function style(): UIStyle
    {
        return new UIStyle(fontSize: self::SIZE);
    }

    /** @return array{LineMetricsRenderer, Widget} */
    private function layOut(Widget $widget, ?LineMetricsRenderer $renderer = null): array
    {
        $renderer ??= new LineMetricsRenderer(400, 600);
        $root = new VBox();
        $root->addChild($widget);
        $tree = new WidgetTree($root, $renderer, new Input(), 400.0, 600.0, $this->style());
        $tree->performLayout();
        $tree->draw();

        return [$renderer, $widget];
    }
}
