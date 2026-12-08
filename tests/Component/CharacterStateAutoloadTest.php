<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Component;

use Composer\Autoload\ClassLoader;
use PHPUnit\Framework\TestCase;
use PHPolygon\Component\CharacterState;

/**
 * Game code may name the enum before anything has loaded CharacterController3D.
 * The check asks Composer for the file, so it does not depend on what earlier
 * tests loaded.
 */
final class CharacterStateAutoloadTest extends TestCase
{
    public function testTheEnumAutoloadsOnItsOwn(): void
    {
        $found = false;
        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            $found = $found || $loader->findFile(CharacterState::class) !== false;
        }

        self::assertTrue($found, 'CharacterState has no PSR-4 file of its own');
    }
}
