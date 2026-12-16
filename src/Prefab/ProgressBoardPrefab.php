<?php

declare(strict_types=1);

namespace PHPolygon\Prefab;

use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\ProgressBoard;
use PHPolygon\Component\SurfaceText;
use PHPolygon\Component\Transform3D;
use PHPolygon\Geometry\QuadMesh;
use PHPolygon\Math\Vec3;
use PHPolygon\Scene\EntityDeclaration;
use PHPolygon\Scene\SceneBuilder;

/**
 * A {@see ProgressBoard} as scene content: a plate, three lines of text on it ({@see TextPlate}) and a progress bar (a
 * track and a fill that {@see \PHPolygon\System\ProgressBoardSystem} widens). The root entity carries the board component
 * and faces `$normal`; its children are named `<name>_Plate`, `<name>_Text`, `<name>_Track` and `<name>_Fill`, which is how
 * the system finds them. The carrier (a post, a wall) is the caller's, like with {@see TextPlate}; a free-standing board
 * needs something behind it or a second board on the back, because the plate is one quad.
 *
 * Materials are the game's: the plate, the empty track and the fill of the bar.
 */
final class ProgressBoardPrefab
{
    /** Share of the width the text and the bar use. */
    private const float INSET = 0.94;

    private function __construct() {}

    /**
     * @param Vec3 $center middle of the board's face
     * @param Vec3 $normal direction the board faces, towards the reader
     * @param SurfaceText $text look of the text (colours, font, background); width, height and line count are set here
     * @param ?Vec3 $up reading "up"; default world up
     * @param float $barHeight height of the bar in metres
     */
    public static function place(
        SceneBuilder $builder,
        string $name,
        Vec3 $center,
        Vec3 $normal,
        float $width,
        float $height,
        string $plateMaterial,
        string $trackMaterial,
        string $fillMaterial,
        SurfaceText $text,
        ?Vec3 $up = null,
        float $barHeight = 0.08,
    ): EntityDeclaration {
        if ($width <= 0.0 || $height <= 0.0 || $barHeight <= 0.0 || $barHeight >= $height * 0.5) {
            throw new \InvalidArgumentException('A progress board needs a positive size and a bar below half its height');
        }
        $component = new ProgressBoard();
        $component->trackWidth = $width * self::INSET;
        $trackWidth = $width * self::INSET;
        $barY = -$height / 2.0 + $barHeight * 1.5;
        $textHeight = $height - $barHeight * 3.0;

        $root = $builder->entity($name)
            ->with(new Transform3D(position: $center, rotation: TextPlate::facing($normal, $up)))
            ->with($component);
        self::quad($root, $name . '_Plate', new Vec3(0.0, 0.0, 0.0), new Vec3($width, $height, 1.0), $plateMaterial);

        $label = clone $text;
        $label->width = $trackWidth;
        $label->height = $textHeight;
        $label->maxLines = ProgressBoard::MAX_LINES;
        TextPlate::place($builder, $name . '_Text', new Vec3(0.0, $barHeight * 1.5, 0.0), new Vec3(0.0, 0.0, 1.0), $label, up: new Vec3(0.0, 1.0, 0.0), parent: $root);

        self::quad($root, $name . '_Track', new Vec3(0.0, $barY, 0.012), new Vec3($trackWidth, $barHeight, 1.0), $trackMaterial);
        self::quad($root, $name . '_Fill', new Vec3(-$trackWidth / 2.0, $barY, 0.016), new Vec3(1.0e-4, $barHeight, 1.0), $fillMaterial, false);

        return $root;
    }

    private static function quad(EntityDeclaration $parent, string $name, Vec3 $position, Vec3 $scale, string $material, bool $visible = true): EntityDeclaration
    {
        return $parent->child($name)
            ->with(new Transform3D(position: $position, scale: $scale))
            ->with(new MeshRenderer(meshId: QuadMesh::unit(), materialId: $material, castShadows: false, batchable: true, visible: $visible));
    }
}
