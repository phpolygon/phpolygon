<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering\Text;

use PHPolygon\Rendering\Text\BidiOrder;
use PHPUnit\Framework\TestCase;

/**
 * Directional isolates (UAX #9, X5a-X6a): a value inside a sentence of the other
 * direction keeps its own order. Program output "[a;b;]" quoted in an Arabic
 * sentence used to show as "[;a;b]", because its last ";" and "]" took the
 * direction of the sentence.
 */
final class BidiOrderIsolateTest extends TestCase
{
    /** What a reader sees from left to right, isolate controls left out, brackets mirrored. */
    private static function visual(string $text): string
    {
        $chars = mb_str_split($text);
        $levels = BidiOrder::levels($chars)['levels'];
        self::assertCount(count($chars), $levels);
        $out = '';
        foreach (BidiOrder::visualOrder($levels) as $i) {
            if (!BidiOrder::isIsolate($chars[$i])) {
                $out .= $levels[$i] % 2 === 1 ? BidiOrder::mirror($chars[$i]) : $chars[$i];
            }
        }

        return $out;
    }

    public function testAnIsolatedValueInAnArabicSentenceStaysLeftToRight(): void
    {
        self::assertSame('[a;b;] :با', self::visual('اب: ' . BidiOrder::isolateLtr('[a;b;]')));
    }

    public function testSeveralIsolatesKeepTheOrderOfTheSentence(): void
    {
        $text = 'اب ' . BidiOrder::isolateLtr('1;') . ' دج ' . BidiOrder::isolateLtr('2;');

        self::assertSame('2; جد 1; با', self::visual($text));
    }

    public function testArabicInsideALeftToRightIsolateStartsAtTheLeft(): void
    {
        // "!" ends the program's line: at the right, although the line holds Arabic only.
        self::assertSame('با!', self::visual(BidiOrder::isolateLtr('اب!')));
    }

    public function testAnIsolateDoesNotSetTheDirectionOfItsParagraph(): void
    {
        self::assertSame(1, BidiOrder::paragraphLevel(mb_str_split(BidiOrder::isolateLtr('abc') . ' اب')));
        self::assertSame(0, BidiOrder::paragraphLevel(mb_str_split(BidiOrder::isolateLtr('اب!'))));
    }

    public function testAnIsolateCutOffByTruncationRunsToTheEndOfTheLine(): void
    {
        $cut = mb_substr(BidiOrder::isolateLtr('[a;b;]'), 0, -1);

        self::assertSame('[a;b;] :با', self::visual('اب: ' . $cut));
    }

    public function testAFirstStrongIsolateTakesTheDirectionOfItsContent(): void
    {
        self::assertSame('fail: !جد', self::visual('fail: ' . "\u{2068}" . 'دج!' . "\u{2069}"));
    }

    public function testStripIsolatesRemovesOnlyTheControls(): void
    {
        self::assertSame('a [b] c', BidiOrder::stripIsolates('a ' . BidiOrder::isolateLtr('[b]') . ' c'));
        self::assertSame('plain', BidiOrder::stripIsolates('plain'));
    }
}
