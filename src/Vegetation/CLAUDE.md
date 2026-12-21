# Vegetation - the plant family and grass

Purpose: parametric plants (trees, bushes, flowers), their growth stages, LODs and placement; grass tufts, blade shapes and masks.
Classes: `PlantSpec`, `PlantVariant`, `PlantGenerator`, `PlantLibrary`, `PlantPlacement`, `PlantMeshBuilder`, `PlantLod`, `GrowthStage`, `GrassCellBuilder`, `GrassMask`, `GrassTuftMesh`, `GrassGroundRaster`, `FoliageColliders`
Entry: a `PlantVariant` is a `PlantSpec` plus materials, registered by id in `PlantLibrary` at boot (meshes are generated lazily); `PlantPlacement` lays out avenues, rings and clusters and filters keep-out zones; grass is `Component\GrassField` driven by `System\GrassSystem`.
Tests: `PlantGeneratorTest`, `PlantPlacementTest`, `PlantVariantTest`, `GrassMaskTest`, `GrassSystemTest`
Docs: "Vegetation"; "Grass blades"
Before building anew: check this directory and the index in the root CLAUDE.md ("Index: what the engine already does").
