<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Thread;

use PHPUnit\Framework\TestCase;
use PHPolygon\Thread\ParallelCapability;
use PHPolygon\Thread\WorkerValue;

class WorkerValueTest extends TestCase
{
    public function testStructureAndScalarTypesSurviveUnchanged(): void
    {
        $in = ['a' => 1, 'bb' => [1.5, true, null, 'text', 7 => 'seven'], 'ccc' => ['d' => 'x', 'ee' => '', 3 => 3]];

        $this->assertSame($in, WorkerValue::own($in));
    }

    public function testStringsAreRebuiltNotShared(): void
    {
        $s = str_repeat('k', 40) . random_int(1000, 9999);
        $copy = WorkerValue::own($s);

        $this->assertSame($s, $copy);
        // A new zend_string has its own refcount of 1 (+1 for the call): it is not the caller's variable.
        $before = $s;
        $s .= 'x';
        $this->assertSame($before, $copy);
    }

    public function testAListOfNumbersComesBackUntouched(): void
    {
        $floats = array_map(static fn (int $i): float => $i * 0.25, range(0, 999));

        $this->assertSame($floats, WorkerValue::own($floats));
        $this->assertSame([[1.5, 2.5], ['a' => 1, 'b' => [true, null]]], WorkerValue::own([[1.5, 2.5], ['a' => 1, 'b' => [true, null]]]));
    }

    public function testNumericStringKeysKeepTheirMeaning(): void
    {
        $this->assertSame([5 => 'five', 'k' => 'v', 7 => ['x' => 1]], WorkerValue::own([5 => 'five', 'k' => 'v', 7 => ['x' => 1]]));
    }

    /**
     * The same hazard through a channel: what a Thread\Subsystem sends the scheduler. A literal read after its thread is gone must
     * still be intact.
     */
    public function testChannelResultsOutliveTheirThread(): void
    {
        if (!ParallelCapability::isAvailable()) {
            $this->markTestSkipped('ext-parallel (ZTS) not available');
        }
        $name = 'wv_test_' . bin2hex(random_bytes(4));
        $channel = \parallel\Channel::make($name, \parallel\Channel::Infinite);
        $bootstrap = ParallelCapability::autoloadBootstrap();
        $runtime = $bootstrap !== null ? new \parallel\Runtime($bootstrap) : new \parallel\Runtime();
        $future = $runtime->run(static function (string $channelName): void {
            $c = \parallel\Channel::open($channelName);
            for ($i = 0; $i < 3; $i++) {
                $c->send(WorkerValue::own(\PHPolygon\Tests\Thread\Jobs\StreamingTestJobs::literals(4, \PHPolygon\Thread\WorkerCache::instance())));
            }
            $c->send(null);
        }, [$name]);

        $got = [];
        while (($m = $channel->recv()) !== null) {
            $got[] = $m;
        }
        $future?->value();
        $runtime->close();
        $channel->close();
        $junk = [];
        for ($i = 0; $i < 150_000; $i++) {
            $junk[] = str_repeat('z', 64) . $i;
        }

        $this->assertCount(3, $got);
        foreach ($got as $list) {
            $this->assertIsArray($list);
            $this->assertCount(4, $list);
            foreach ($list as $entry) {
                $this->assertSame('mat_glass_blue_literal', $entry['mat']);
                $this->assertSame('plain_literal', $entry['tag']);
            }
        }
        $this->assertCount(150_000, $junk);
    }

    public function testLongStringsAreLeftAlone(): void
    {
        $big = str_repeat('m', WorkerValue::COPY_LIMIT + 10);

        $this->assertSame($big, WorkerValue::own($big));
        $this->assertSame(['k' => $big], WorkerValue::own(['k' => $big]));
    }
}
