# Physics - collision, ground, rays

Purpose: 3D and 2D collision tests, a spatial hash, packed box and triangle indexes, ray and segment queries, ground probing and step assist for characters.
Classes: `Collision3D`, `Collision2D`, `CollisionMath`, `SpatialHash3D`, `BoxColliderIndex`, `BVH`, `Raycaster3D`, `RaycastHit3D`, `GroundProbe`, `GroundQuery`, `StepAssist`, `RampPose`, `OrientedBox`, `CellColliderGrid`
Entry: `System\Physics3DSystem` and `System\RigidBody3DSystem` run the world; `Raycaster3D` answers line-of-sight and hit queries; `Component\CharacterController3D` uses `StepAssist` and `GroundProbe`.
Tests: `Collision3DTest`, `BoxColliderIndexTest`, `BVHTest`, `GroundProbeTest`, `Raycaster3DTest`, `CellColliderGridTest`
Docs: "Physics queries"; "Character collision"; "Box-collider index"; "Collider BVH"
Before building anew: check this directory and the index in the root CLAUDE.md ("Index: what the engine already does").
