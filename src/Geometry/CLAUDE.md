# Geometry - procedural meshes and mesh tooling

Purpose: code-driven meshes (no imported models), mesh data and registries, caches, simplification, skinned and packed data, heightfield ground, hair, hands, UV atlases.
Classes: `MeshData`, `MeshRegistry`, `BoxMesh`, `SphereMesh`, `LatheMesh`, `HullLoftMesh`, `SweepMesh`, `PolygonExtrude`, `WallWithOpenings`, `ConformingSurfaceSet`, `HeightfieldGround`, `ShippingContainerMesh`, `RubbleHeapMesh`, `MeshCache`, `MeshAccumulator`, `PackedMeshData`, `SkinnedMeshData`, `MorphTargets`, `VatBaker`, `MeshDecimator`, `MeshletBuilder`, `HairMesh`, `Atlas\ChartAtlas`, `Hand\HandMesh`
Entry: build a `MeshData` with a generator, register it in `MeshRegistry` under an id, reference the id from `Component\MeshRenderer`. Finished meshes are cached by `MeshCache` / `MeshSetCache`.
Tests: `GeometryKitTest`, `MeshDataTest`, `MeshRegistryTest`, `MeshCacheTest`, `HeightfieldGroundTest`, `ChartAtlasTest`
Docs: "Procedural geometry"; "UV unwrap and atlas packing"; "Mesh assets"
Before building anew: search the class list (there are about 100 files) and the index in the root CLAUDE.md ("Index: what the engine already does") for the shape you need.
