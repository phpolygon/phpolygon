<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Content;

use PHPUnit\Framework\TestCase;
use PHPolygon\Content\ContentPacks;

class ContentPacksTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/content-packs-' . bin2hex(random_bytes(4));
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root . '/*') ?: [] as $directory) {
            if (is_file($directory . '/pack.json')) {
                unlink($directory . '/pack.json');
            }
            rmdir($directory);
        }
        rmdir($this->root);
    }

    public function testAMissingFolderHoldsNoPacks(): void
    {
        $this->assertSame([], ContentPacks::discover($this->root . '/nowhere'));
    }

    public function testPacksAreFoundSortedWithTheirManifest(): void
    {
        $this->pack('beta', '{"id": "beta"}');
        $this->pack('alpha', '{"id": "alpha", "steamAppId": 480, "title": "Alpha"}');
        mkdir($this->root . '/no-manifest');

        $packs = ContentPacks::discover($this->root);

        $this->assertSame(['alpha', 'beta'], array_keys($packs));
        $this->assertSame(480, $packs['alpha']->steamAppId);
        $this->assertSame('Alpha', $packs['alpha']->data['title']);
        $this->assertNull($packs['beta']->steamAppId);
        $this->assertSame($this->root . '/alpha/lang/de.json', $packs['alpha']->path('lang/de.json'));
    }

    public function testBrokenPacksAreReportedAndLeftOut(): void
    {
        $this->pack('broken', '{');
        $this->pack('renamed', '{"id": "other"}');
        $this->pack('badapp', '{"id": "badapp", "steamAppId": "480"}');
        $this->pack('good', '{"id": "good"}');

        $reported = [];
        $packs = ContentPacks::discover($this->root, function (string $directory, string $reason) use (&$reported): void {
            $reported[] = basename($directory);
        });

        $this->assertSame(['good'], array_keys($packs));
        sort($reported);
        $this->assertSame(['badapp', 'broken', 'renamed'], $reported);
    }

    public function testAPathCannotLeaveThePack(): void
    {
        $this->pack('alpha', '{"id": "alpha"}');
        $pack = ContentPacks::discover($this->root)['alpha'];

        foreach (['', '../x', 'a/../../x', '/etc/hosts', 'C:\\x', '..\\x'] as $bad) {
            try {
                $pack->path($bad);
                $this->fail("accepted \"{$bad}\"");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testOutsideAPharPacksLiveUnderTheProject(): void
    {
        $this->assertSame('/game/dlc', ContentPacks::directory('/game/'));
        $this->assertSame('/game/addons', ContentPacks::directory('/game', 'addons'));
    }

    private function pack(string $name, string $manifest): void
    {
        mkdir($this->root . '/' . $name);
        file_put_contents($this->root . '/' . $name . '/pack.json', $manifest);
    }
}
