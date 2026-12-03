<?php

declare(strict_types=1);

namespace PHPolygon\Rendering;

/**
 * An optional texture map of {@see Material} that vio/mesh3d.frag only reads when its program is
 * built for it (`#ifdef PHPOLYGON_<value>`): without a registered material naming one, the programs
 * are those without the maps. The order of the cases is the order in which they get a texture unit
 * ({@see ProcModeShaderRegistry::materialMapSlots()}).
 */
enum MaterialMap: string
{
    /** {@see Material::$ormTexture} */
    case Orm = 'ORM_MAP';
    /** {@see Material::$emissionTexture} */
    case Emission = 'EMISSION_MAP';
    /** {@see Material::$detailNormalTexture} */
    case DetailNormal = 'DETAIL_NORMAL_MAP';

    public function define(): string
    {
        return 'PHPOLYGON_' . $this->value;
    }

    /** The texture id $material names for this map, null for none. */
    public function textureOf(Material $material): ?string
    {
        return match ($this) {
            self::Orm => $material->ormTexture,
            self::Emission => $material->emissionTexture,
            self::DetailNormal => $material->detailNormalTexture,
        };
    }

    /** The fragment stage sampler of the map. */
    public function sampler(): string
    {
        return match ($this) {
            self::Orm => 'u_orm_texture',
            self::Emission => 'u_emission_texture',
            self::DetailNormal => 'u_detail_normal_texture',
        };
    }
}
