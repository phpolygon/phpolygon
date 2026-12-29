<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering\Text;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPolygon\Rendering\Text\BidiOrder;

/**
 * UAX #9 rule N0: both brackets of a pair get one direction. Without it each
 * bracket is an ordinary neutral on its own, and the closing one of a call inside
 * a right-to-left sentence took the paragraph direction: it jumped to the left of
 * the identifier and was drawn mirrored.
 *
 * Arabic letters stand as "م"/"ن" in the input and as "M"/"N" in the expected
 * screen order (left to right).
 */
final class BidiOrderPairedBracketTest extends TestCase
{
    /** What ends up on screen, left to right, with mirrored glyphs at odd levels. */
    private static function screen(string $logical, ?int $base = null): string
    {
        $chars = mb_str_split(strtr($logical, ['M' => 'م', 'N' => 'ن']));
        $levels = BidiOrder::levels($chars, $base)['levels'];
        $out = '';
        foreach (BidiOrder::visualOrder($levels) as $i) {
            $out .= ($levels[$i] & 1) === 1 ? BidiOrder::mirror($chars[$i]) : $chars[$i];
        }

        return strtr($out, ['م' => 'M', 'ن' => 'N']);
    }

    /** @return iterable<string, array{string, string}> logical => screen */
    public static function rightToLeftParagraphs(): iterable
    {
        yield 'call at the end' => ['MN f($a)', 'f($a) NM'];
        yield 'call before a full stop' => ['MN f($a).', '.f($a) NM'];
        yield 'call with two arguments' => ['MN gate($under, $near)', 'gate($under, $near) NM'];
        yield 'call between Arabic words' => ['MN f($a) NM', 'MN f($a) NM'];
        yield 'nested calls' => ['MN f(g($a))', 'f(g($a)) NM'];
        yield 'square brackets' => ['MN $a[0]', '$a[0] NM'];
        yield 'braces' => ['MN if {x}', 'if {x} NM'];
        // Arabic inside the brackets: the pair follows the paragraph.
        yield 'Arabic in brackets' => ['MN (MN)', '(NM) NM'];
        // Left-to-right content but Arabic in front: the pair follows the paragraph.
        yield 'Latin in brackets after Arabic' => ['MN (abc) NM', 'MN (abc) NM'];
        // An unmatched bracket stays a neutral.
        yield 'unmatched opening' => ['MN f( NM', 'MN )f NM'];
    }

    #[DataProvider('rightToLeftParagraphs')]
    public function testBracketPairsInARightToLeftParagraph(string $logical, string $expected): void
    {
        self::assertSame($expected, self::screen($logical));
    }

    public function testAPairWithOnlyRightToLeftTextInALeftToRightParagraphKeepsItsBrackets(): void
    {
        // Content opposite to the paragraph, context before it too: both brackets go right to left.
        self::assertSame('abc (NM) NM', self::screen('abc MN (MN)'));
        // Content opposite, context in the paragraph direction: both stay left to right.
        self::assertSame('abc (NM) def', self::screen('abc (MN) def'));
    }

    public function testACombiningMarkFollowsItsBracket(): void
    {
        $chars = mb_str_split("\u{0645} f(a)\u{064E}");
        $levels = BidiOrder::levels($chars)['levels'];
        self::assertSame($levels[5], $levels[6], 'the mark after ")" has the level of ")"');
        self::assertSame($levels[3], $levels[5], 'both brackets have one level');
    }

    public function testMoreThanSixtyThreeOpenBracketsStopThePairing(): void
    {
        $text = "\u{0645} " . str_repeat('(', 64) . 'a' . str_repeat(')', 64);
        $levels = BidiOrder::levels(mb_str_split($text))['levels'];
        self::assertCount(mb_strlen($text), $levels);
    }
}
