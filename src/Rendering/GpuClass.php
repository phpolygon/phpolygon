<?php

declare(strict_types=1);

namespace PHPolygon\Rendering;

/**
 * A group of GPUs a game treats the same way, recognised by what php-vio says about an adapter
 * without measuring it: the name, the PCI vendor and the device type. Used for first-run defaults
 * ({@see GraphicsSettingsManager::applyFirstRunShaderQuality()}).
 */
final class GpuClass
{
    /**
     * @param string       $namePattern regex the adapter name has to match
     * @param int          $vendorId    PCI vendor, 0 = any; an adapter whose vendor is unknown (0) passes
     * @param list<string> $deviceTypes accepted 'discrete' | 'integrated' | 'software', [] = any; 'unknown' passes
     */
    public function __construct(
        public readonly string $namePattern,
        public readonly int $vendorId = 0,
        public readonly array $deviceTypes = [],
    ) {
    }

    /**
     * Intel's integrated "HD Graphics" and "UHD Graphics" parts. Iris, Arc and the generations
     * that are only called "Intel Graphics" are not in it.
     */
    public static function intelEntryLevelIntegrated(): self
    {
        return new self(
            '/\bIntel\b.*\bU?HD(\([^)]*\))?\s+Graphics\b/i',
            vendorId: 0x8086,
            deviceTypes: ['integrated'],
        );
    }

    /** @param array{name: string, type: string, vendorId: int} $adapter {@see GpuAdapters::named()} */
    public function matches(array $adapter): bool
    {
        if (preg_match($this->namePattern, $adapter['name']) !== 1) {
            return false;
        }
        if ($this->vendorId !== 0 && $adapter['vendorId'] !== 0 && $adapter['vendorId'] !== $this->vendorId) {
            return false;
        }

        return $this->deviceTypes === [] || $adapter['type'] === 'unknown' || in_array($adapter['type'], $this->deviceTypes, true);
    }
}
