<?php

declare(strict_types=1);

namespace PHPolygon\Geo;

use InvalidArgumentException;
use JsonException;

/**
 * Reads GeoJSON (RFC 7946): a FeatureCollection, a single Feature or a bare geometry. Pure, safe inside a worker.
 * A third coordinate (altitude) is dropped; a malformed document is refused.
 */
final class GeoJson
{
    /** @return list<GeoFeature> */
    public static function features(string $json): array
    {
        try {
            $document = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('Invalid GeoJSON: ' . $e->getMessage(), previous: $e);
        }
        if (!is_array($document) || !is_string($document['type'] ?? null)) {
            throw new InvalidArgumentException('Invalid GeoJSON: no "type".');
        }
        $entries = match ($document['type']) {
            'FeatureCollection' => self::list($document['features'] ?? null, 'features'),
            'Feature' => [$document],
            default => [['type' => 'Feature', 'geometry' => $document]],
        };
        $features = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                throw new InvalidArgumentException('Invalid GeoJSON: a feature is not an object.');
            }
            $polygons = $lines = $points = [];
            self::geometry($entry['geometry'] ?? null, $polygons, $lines, $points);
            $properties = $entry['properties'] ?? [];
            /** @var array<string, mixed> $properties */
            $properties = is_array($properties) ? $properties : [];
            $features[] = new GeoFeature($properties, $polygons, $lines, $points);
        }

        return $features;
    }

    /**
     * Every ring of every polygon, outlines and holes alike: what an even-odd fill needs.
     *
     * @param list<GeoFeature> $features
     * @return list<list<array{0: float, 1: float}>>
     */
    public static function rings(array $features): array
    {
        $rings = [];
        foreach ($features as $feature) {
            foreach ($feature->polygons as $polygon) {
                foreach ($polygon as $ring) {
                    $rings[] = $ring;
                }
            }
        }

        return $rings;
    }

    /**
     * @param list<list<list<array{0: float, 1: float}>>> $polygons
     * @param list<list<array{0: float, 1: float}>> $lines
     * @param list<array{0: float, 1: float}> $points
     */
    private static function geometry(mixed $geometry, array &$polygons, array &$lines, array &$points): void
    {
        if ($geometry === null) {
            return;
        }
        if (!is_array($geometry) || !is_string($geometry['type'] ?? null)) {
            throw new InvalidArgumentException('Invalid GeoJSON: a geometry without a type.');
        }
        $coordinates = $geometry['coordinates'] ?? null;
        switch ($geometry['type']) {
            case 'Polygon':
                $polygons[] = self::polygon($coordinates);
                break;
            case 'MultiPolygon':
                foreach (self::list($coordinates, 'coordinates') as $polygon) {
                    $polygons[] = self::polygon($polygon);
                }
                break;
            case 'LineString':
                $lines[] = self::positions($coordinates);
                break;
            case 'MultiLineString':
                foreach (self::list($coordinates, 'coordinates') as $line) {
                    $lines[] = self::positions($line);
                }
                break;
            case 'Point':
                $points[] = self::position($coordinates);
                break;
            case 'MultiPoint':
                array_push($points, ...self::positions($coordinates));
                break;
            case 'GeometryCollection':
                foreach (self::list($geometry['geometries'] ?? null, 'geometries') as $part) {
                    self::geometry($part, $polygons, $lines, $points);
                }
                break;
            default:
                throw new InvalidArgumentException("Invalid GeoJSON: unknown geometry '{$geometry['type']}'.");
        }
    }

    /** @return list<list<array{0: float, 1: float}>> */
    private static function polygon(mixed $coordinates): array
    {
        $rings = [];
        foreach (self::list($coordinates, 'coordinates') as $ring) {
            $positions = self::positions($ring);
            if (count($positions) > 1 && $positions[0] === $positions[count($positions) - 1]) {
                array_pop($positions);
            }
            if (count($positions) < 3) {
                throw new InvalidArgumentException('Invalid GeoJSON: a ring needs three distinct positions.');
            }
            $rings[] = $positions;
        }

        return $rings;
    }

    /** @return list<array{0: float, 1: float}> */
    private static function positions(mixed $value): array
    {
        return array_map(self::position(...), self::list($value, 'coordinates'));
    }

    /** @return array{0: float, 1: float} */
    private static function position(mixed $value): array
    {
        $x = is_array($value) ? ($value[0] ?? null) : null;
        $y = is_array($value) ? ($value[1] ?? null) : null;
        if ((!is_int($x) && !is_float($x)) || (!is_int($y) && !is_float($y))) {
            throw new InvalidArgumentException('Invalid GeoJSON: a position is not a pair of numbers.');
        }

        return [(float) $x, (float) $y];
    }

    /** @return list<mixed> */
    private static function list(mixed $value, string $name): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidArgumentException("Invalid GeoJSON: '$name' is not an array.");
        }

        return $value;
    }
}
