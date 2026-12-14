<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Audio;

use PHPUnit\Framework\TestCase;
use PHPolygon\Audio\VioAudioBackend;

/** A clip a backend cannot open stays silent; it never ends the game. */
final class UnplayableClipTest extends TestCase
{
    public function testVioBackendSurvivesAClipTheDecoderRefuses(): void
    {
        if (!function_exists('vio_audio_load')) {
            self::markTestSkipped('php-vio is not loaded');
        }
        $backend = new VioAudioBackend();
        // A PHP source file: it exists, and no audio decoder opens it.
        $backend->load('chime', __FILE__);

        self::assertSame(0, $backend->play('chime'));
        self::assertSame(0, $backend->play('chime'));
    }

    public function testVioBackendSurvivesMissingAndUnknownClips(): void
    {
        if (!function_exists('vio_audio_load')) {
            self::markTestSkipped('php-vio is not loaded');
        }
        $backend = new VioAudioBackend();
        $backend->load('gone', __DIR__ . '/does-not-exist.opus');

        self::assertSame(0, $backend->play('gone'));
        self::assertSame(0, $backend->play('never-loaded'));
    }
}
