<?php

declare(strict_types=1);

namespace PHPolygon\Support;

/**
 * Keeps an unserialized object as small as a built one. Without `__unserialize()` PHP gives every restored
 * object a property hash table of its own, three to four times the memory, and clones keep it. The format of
 * the string does not change.
 *
 * For classes that exist by the hundred thousand and travel between threads or caches.
 */
trait RestoresCompactly
{
    /** @param array<array-key, mixed> $data */
    public function __unserialize(array $data): void
    {
        foreach ($data as $key => $value) {
            $name = (string) $key;
            // A restored list is a hash table, twice the size of the packed array a built one has.
            if (is_array($value) && array_is_list($value)) {
                $value = array_values($value); // @phpstan-ignore arrayValues.list (the call repacks)
            }
            // "\0Class\0name" is private to Class, "\0*\0name" is protected.
            if ($name !== '' && $name[0] === "\0") {
                [, $scope, $name] = explode("\0", $name, 3);
                if ($scope !== '*' && $scope !== self::class) {
                    /** @var class-string $scope */
                    $assign = \Closure::bind(function (string $name, mixed $value): void {
                        $this->{$name} = $value;
                    }, $this, $scope);
                    $assign($name, $value);

                    continue;
                }
            }
            $this->{$name} = $value;
        }
    }
}
