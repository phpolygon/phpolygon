<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Geo;

use InvalidArgumentException;
use PHPolygon\Geo\GeoBounds;
use PHPolygon\Geo\GeoJson;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GeoJsonTest extends TestCase
{
    private const COLLECTION = '{"type":"FeatureCollection","features":[
        {"type":"Feature","properties":{"name":"square"},"geometry":{"type":"Polygon","coordinates":[
            [[0,0],[4,0],[4,4],[0,4],[0,0]],
            [[1,1],[2,1],[2,2],[1,2],[1,1]]]}},
        {"type":"Feature","properties":null,"geometry":{"type":"MultiPolygon","coordinates":[
            [[[10,0],[11,0],[11,1],[10,0]]],
            [[[12,0],[13,0],[13,1],[12,0]]]]}},
        {"type":"Feature","properties":{},"geometry":{"type":"MultiLineString","coordinates":[[[0,0],[1,1]],[[2,2],[3,3]]]}},
        {"type":"Feature","properties":{},"geometry":{"type":"GeometryCollection","geometries":[
            {"type":"Point","coordinates":[13.4,52.5,34.0]},
            {"type":"LineString","coordinates":[[0,0],[1,0]]}]}},
        {"type":"Feature","properties":{},"geometry":null}
    ]}';

    public function testReadsPolygonsWithHolesAndDropsTheClosingPoint(): void
    {
        $features = GeoJson::features(self::COLLECTION);

        self::assertCount(5, $features);
        self::assertSame(['name' => 'square'], $features[0]->properties);
        self::assertCount(1, $features[0]->polygons);
        self::assertSame([[0.0, 0.0], [4.0, 0.0], [4.0, 4.0], [0.0, 4.0]], $features[0]->polygons[0][0]);
        self::assertCount(2, $features[0]->polygons[0]);
        self::assertSame([], $features[1]->properties);
        self::assertCount(2, $features[1]->polygons);
    }

    public function testReadsLinesPointsAndCollections(): void
    {
        $features = GeoJson::features(self::COLLECTION);

        self::assertCount(2, $features[2]->lines);
        self::assertSame([[13.4, 52.5]], $features[3]->points);
        self::assertSame([[[0.0, 0.0], [1.0, 0.0]]], $features[3]->lines);
        self::assertSame([], $features[4]->polygons);
    }

    public function testAcceptsASingleFeatureOrABareGeometry(): void
    {
        self::assertCount(1, GeoJson::features('{"type":"Point","coordinates":[1,2]}'));
        self::assertCount(1, GeoJson::features('{"type":"Feature","geometry":{"type":"Point","coordinates":[1,2]}}'));
    }

    public function testRingsCollectsEveryOutlineAndHole(): void
    {
        self::assertCount(4, GeoJson::rings(GeoJson::features(self::COLLECTION)));
    }

    /** @return array<string, array{string}> */
    public static function broken(): array
    {
        return [
            'not json' => ['{'],
            'no type' => ['{"features":[]}'],
            'unknown geometry' => ['{"type":"Circle","coordinates":[]}'],
            'bad position' => ['{"type":"Point","coordinates":["a",1]}'],
            'short ring' => ['{"type":"Polygon","coordinates":[[[0,0],[1,0],[0,0]]]}'],
        ];
    }

    #[DataProvider('broken')]
    public function testRefusesBrokenDocuments(string $json): void
    {
        $this->expectException(InvalidArgumentException::class);
        GeoJson::features($json);
    }

    public function testBoundsClipARingToTheRectangle(): void
    {
        $bounds = new GeoBounds(0.0, 0.0, 10.0, 10.0);
        $clipped = $bounds->clip([[-5.0, -5.0], [5.0, -5.0], [5.0, 5.0], [-5.0, 5.0]]);

        self::assertEqualsCanonicalizing([[0.0, 0.0], [5.0, 0.0], [5.0, 5.0], [0.0, 5.0]], $clipped);
        self::assertSame([], $bounds->clip([[20.0, 20.0], [21.0, 20.0], [21.0, 21.0]]));
    }

    public function testBoundsRefuseAnEmptyRectangle(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new GeoBounds(5.0, 0.0, 5.0, 1.0);
    }
}
