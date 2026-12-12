<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\TestCase;
use PHPolygon\Math\Mat4;
use PHPolygon\Rendering\Shadow\PointShadowReach;

/** Reach keys of batches by the caller's name for them: the same bytes again take the key without hashing. */
final class PointShadowReachKeyedTest extends TestCase
{
    private static function packed(Mat4 ...$matrices): string
    {
        $bytes = '';
        foreach ($matrices as $m) {
            $bytes .= pack('f*', ...$m->toArray());
        }

        return $bytes;
    }

    public function testTheSameBytesUnderTheSameNameGiveTheKeyOfBatch(): void
    {
        $reach = new PointShadowReach();
        $bytes = self::packed(Mat4::translation(3.0, 0.0, 0.0));
        $expected = (new PointShadowReach())->batch($bytes, 1, 1.0);

        self::assertSame($expected, $reach->batchKeyed('cell|box|wall', $bytes, 1, 1.0));
        // A frame later, the same bytes in a fresh string object.
        $reach->beginFrame();
        self::assertSame($expected, $reach->batchKeyed('cell|box|wall', self::packed(Mat4::translation(3.0, 0.0, 0.0)), 1, 1.0));
    }

    public function testChangedBytesCountOrRadiusNeverTakeTheOldKey(): void
    {
        $reach = new PointShadowReach();
        $a = self::packed(Mat4::translation(3.0, 0.0, 0.0));
        $b = self::packed(Mat4::translation(3.0, 0.5, 0.0));
        $keyA = $reach->batchKeyed('name', $a, 1, 1.0);

        $keyB = $reach->batchKeyed('name', $b, 1, 1.0);
        self::assertNotSame($keyA, $keyB);
        self::assertSame($reach->batch($b, 1, 1.0), $keyB);

        $keyRadius = $reach->batchKeyed('name', $b, 1, 2.0);
        self::assertNotSame($keyB, $keyRadius);

        $two = self::packed(Mat4::translation(3.0, 0.5, 0.0), Mat4::translation(4.0, 0.0, 0.0));
        $keyTwo = $reach->batchKeyed('name', $two, 2, 2.0);
        self::assertNotSame($keyRadius, $keyTwo);
        self::assertSame(2, intdiv(strlen($two), 64));
    }

    public function testTheTokenOfAKeyedBatchEqualsTheOneOfAnUnkeyedBatch(): void
    {
        $reach = new PointShadowReach();
        $bytes = self::packed(Mat4::translation(3.0, 0.0, 0.0), Mat4::translation(50.0, 0.0, 0.0));
        $keyed = $reach->batchKeyed('n', $bytes, 2, 1.0);
        $other = new PointShadowReach();
        $plain = $other->batch($bytes, 2, 1.0);
        self::assertNotNull($keyed);
        self::assertNotNull($plain);

        self::assertNotSame('', $other->token($plain, 0.0, 0.0, 0.0, 10.0));
        self::assertSame(
            $other->token($plain, 0.0, 0.0, 0.0, 10.0),
            $reach->token($keyed, 0.0, 0.0, 0.0, 10.0),
        );
    }

    public function testAnUnknownRadiusIsNotKeyedAtAll(): void
    {
        $reach = new PointShadowReach();

        self::assertNull($reach->batchKeyed('n', self::packed(Mat4::identity()), 1, null));
    }

    public function testAnEntryNotSeenForAFrameIsForgottenAndRebuilt(): void
    {
        $reach = new PointShadowReach();
        $bytes = self::packed(Mat4::translation(3.0, 0.0, 0.0));
        $key = $reach->batchKeyed('n', $bytes, 1, 1.0);

        $reach->beginFrame();
        $reach->beginFrame();
        $reach->beginFrame();

        self::assertSame($key, $reach->batchKeyed('n', $bytes, 1, 1.0));
        self::assertNotSame('', $reach->token((string) $key, 0.0, 0.0, 0.0, 10.0));
    }
}
