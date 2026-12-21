# Terrain - heightmaps, chunks, scatter, coasts

Purpose: height data, terrain meshes (single or chunked), rule-based scattering of objects over a heightmap, coast rasters for water shaders.
Classes: `HeightmapData`, `TerrainMeshBuilder`, `TerrainChunk`, `TerrainScatterGenerator`, `ScatterRules`, `ScatterInstance`, `CoastField`, `CoastTexture`, `RegenerableTerrain`
Entry: `HeightmapData` -> `TerrainMeshBuilder`; `Component\Terrain` and `Component\TerrainScatter` hold the result in a scene. For a flat or zoned ground built from code see `Geometry\HeightfieldGround`.
Tests: `HeightmapDataTest`, `TerrainMeshBuilderTest`, `TerrainScatterGeneratorTest`, `CoastFieldTest`, `CoastTextureTest`
Docs: "VioRenderer3D scene passes" > Water building blocks
Gaps: terrain has no root section of its own; the coast raster is described under the water building blocks.
Before building anew: check this directory and the index in the root CLAUDE.md ("Index: what the engine already does").
