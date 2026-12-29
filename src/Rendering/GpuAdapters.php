<?php

declare(strict_types=1);

namespace PHPolygon\Rendering;

/**
 * The GPUs a game may offer in its graphics menu ({@see GraphicsSettings::$gpu}).
 * Reads php-vio's adapter listing without opening a context; software adapters
 * (WARP, llvmpipe) are left out. The choice is stored by name, which stays valid
 * when the order of the adapters changes, and applied when the window opens.
 */
final class GpuAdapters
{
    /**
     * Hardware adapters of a backend - 'auto' merges every backend's list, one
     * entry per name, in php-vio's order (discrete cards first).
     *
     * @return list<array{name: string, type: string, vramBytes: int}>
     */
    public static function available(string $backend = 'auto'): array
    {
        if (!function_exists('vio_adapters')) {
            return [];
        }
        try {
            $all = $backend === 'auto' ? vio_adapters() : vio_adapters($backend);
        } catch (\ValueError) {
            return [];
        }
        $seen = [];
        $out = [];
        foreach ($all as $list) {
            foreach ($list as $a) {
                if (!is_string($a['name'] ?? null) || $a['name'] === '') {
                    continue;
                }
                $type = is_string($a['device_type'] ?? null) ? $a['device_type'] : 'unknown';
                if ($type === 'software' || isset($seen[$a['name']])) {
                    continue;
                }
                $seen[$a['name']] = true;
                $out[] = ['name' => $a['name'], 'type' => $type, 'vramBytes' => is_int($a['vram_bytes'] ?? null) ? $a['vram_bytes'] : 0];
            }
        }
        return $out;
    }

    /**
     * The adapter of an open device, by the name it reports (vio_gpu_info()['name']): its type and PCI
     * vendor from vio_adapters(), 'unknown' / 0 where the listing does not have it. Null without a name.
     *
     * @return array{name: string, type: string, vendorId: int}|null
     */
    public static function named(string $gpuName, string $backend): ?array
    {
        if ($gpuName === '') {
            return null;
        }
        $unlisted = ['name' => $gpuName, 'type' => 'unknown', 'vendorId' => 0];
        if (!function_exists('vio_adapters')) {
            return $unlisted;
        }
        try {
            $list = vio_adapters($backend)[$backend] ?? [];
        } catch (\ValueError) {
            return $unlisted;
        }
        foreach ($list as $a) {
            if (($a['name'] ?? null) === $gpuName) {
                return [
                    'name' => $gpuName,
                    'type' => is_string($a['device_type'] ?? null) ? $a['device_type'] : 'unknown',
                    'vendorId' => is_int($a['vendor_id'] ?? null) ? $a['vendor_id'] : 0,
                ];
            }
        }

        return $unlisted;
    }

    /** Whether a stored choice still names an available GPU ('' = automatic is always valid). */
    public static function isAvailable(string $gpu, string $backend = 'auto'): bool
    {
        if ($gpu === '') {
            return true;
        }
        foreach (self::available($backend) as $a) {
            if ($a['name'] === $gpu) {
                return true;
            }
        }
        return false;
    }
}
