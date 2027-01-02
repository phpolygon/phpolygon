# CLAUDE.md — PHPolygon Engine

PHP-native game engine with AI-first authoring. This file governs how Claude Code
works in this repository. Read it fully before writing any code.

---

## Engine identity

**PHPolygon** is a standalone PHP-native game engine. The primary authoring tool
is Claude Code. Worlds, characters, and game logic are written entirely in PHP —
no external 3D modelling tools (Blender, Maya, etc.) and no imported model files
(.fbx, .obj, .gltf) are part of the workflow. Geometry is generated procedurally
from PHP code.

Render backend: php-vio, for window, input, audio, 2D, 3D and textures, behind `Renderer2DInterface` and
`Renderer3DInterface` / `RenderCommandList`. A windowed engine needs the extension; without it the constructor
throws a `RuntimeException` that names it (`Engine::assertWindowBackend()`). A headless engine runs without it.

The legacy paths are gone (breaking change): the standalone OpenGL renderer and its passes, the NanoVG `Renderer2D`,
`VulkanRenderer3D`, both php-glfw audio backends, `GlCapabilities` / `Engine::glFeatureTier()` and every use of
php-glfw and php-vulkan. `EngineConfig::$useNative3D` and `$renderBackend3D` stay accepted for existing games:
`useNative3D: true` and any `renderBackend3D` other than `'opengl'` / `'null'` write one log line and select nothing
(`Engine::ignoredRendererSettings()`). The graphics API is `$vioBackend`. `'metal'` / `'vulkan'` additionally keep
one event pump before the 3D renderer is built.

Games are built in separate repositories and require `phpolygon/phpolygon`
via Composer.

### Rule: never reference a specific game (code OR comments)

The engine is game-agnostic. **Nothing in this repository may name or describe a
specific game** — not in code, comments, docblocks, shaders, tests, build
templates, identifiers, strings, or magic constants. This includes (but is not
limited to) "Code Rescue", "Code Tycoon", "CodeCity", "Tutorial Island", and any
district/scene/feature names from a downstream game.

- Describe behaviour generically ("the consuming game", "the SDF volume", "a
  reflection probe") — never by the game that happens to use it.
- Motivate a perf note or fix by the *mechanism*, not the game it surfaced in
  (write "HUD-heavy panels with dynamic strings", not "<game>'s money panel").
- **No game-specific values baked into engine code or shaders.** Coordinates,
  world offsets, water heights, layout constants etc. that belong to one game's
  scene must come from the game via uniforms/parameters/config — never hardcoded
  here. A hardcoded game constant is a coupling bug, not just a naming one.

If you find an existing reference, remove/genericize it. If genericizing would
change behaviour (e.g. a hardcoded scene constant), surface it as a coupling to
parameterize rather than silently leaving it.

---

## Index: what the engine already does - look here first

**Rule: before building anything a second game could also use, search this index (Grep for a keyword, English or
German) and the matching `src/<Dir>/CLAUDE.md`. If the capability exists, use it and extend it. If it is missing,
build it as an engine extension (spec and presets in, no game names or game values), not inside the game.**

Columns: keywords (EN / DE) | namespace and main classes (under `src/`, `PHPolygon\...`) | section of this file
(`"Heading"`, optionally `> bold lead-in`) | tests (under `tests/`). "no section" means the feature has no root
section; the `src/<Dir>/CLAUDE.md` of its directory carries the short description. Every class, heading and test in
this table existed in the tree when the index was written; keep a row correct when you move or rename a class.

### People, figures, animation

| Keywords | Code | Section | Tests |
|---|---|---|---|
| figure, human, humanoid, person, character, body, head, face, hair, skin tone, gender, body type, avatar, character creator, Figur, Mensch, Körper, Kopf, Gesicht, Haare, Hautton, Geschlecht | `Character\HumanoidSpec`, `Character\BodyDimensions`, `Character\BodyProfiles`, `Character\HeadSpec`, `Character\HairSpec`, `Character\FaceSpec`, `Character\Stance`, `Character\HumanoidKit`, `Character\HumanoidLayout`, `Character\KitBaker`, `Character\SocketContract` | "Humanoid figures" | `HumanoidKitTest`, `HumanoidLayoutTest`, `KitBakerTest` |
| merged figure, one mesh per figure, fuse parts, naked body, nude, base body for clothes, figure LOD, detail level, nackter Körper, verschmelzen, Detailgrad | `Character\MergedFigure`, `Character\MergedFigureGroup`, `Character\FigureMergeRequest`, `Character\FigureMerger`, `Character\HumanoidDetail`, `Character\HumanoidSpec`, `Character\BodyProfiles` | "Humanoid figures" | `MergedFigureTest`, `NakedBodyTest`, `MergedFigureDrawTest` |
| soft weights, soft skinning, finger joints, grip pose, hand grip, weiche Gewichte, Finger greifen, skinned figure, animated merged figure, one entity that walks, rigged humanoid, humanoid skeleton, aim pose, hold weapon, weapon on hand, joint anchor, base clips, idle walk aim, skinniertes Männchen, Skelett der Figur, Zielpose | `Character\HumanoidRig`, `Character\HumanoidMotion`, `Character\FigureSkin`, `Character\MergedFigure`, `Character\FigureMergeRequest`, `Character\FigureMerger`, `Character\HumanoidLayout`, `Character\HumanoidSoftWeights`, `Character\HumanoidHands`, `Character\HandGrip` | "Humanoid figures" > Skinned figure | `SkinnedFigureTest`, `VioSkinnedFigureTest`, `SoftWeightsTest`, `HumanoidHandsTest` |
| surface palette, several looks in one material, one entity per figure, palette texture, Materialpalette | `Rendering\SurfacePalette`, `Rendering\PaletteEntry`, `Character\PaletteBinding` | "Humanoid figures" > Surface palette | `SurfacePaletteTest`, `PaletteMergeTest`, `VioSurfacePaletteTest` |
| walk, gait, feet, stride, Gang, Laufen, Schritt | `Character\HumanoidGait`, `Character\PlantedGait`, `Character\FigureStance`, `Component\HumanoidWalker`, `System\HumanoidWalkSystem` | "Humanoid figures" | `PlantedGaitTest`, `HumanoidWalkSystemTest` |
| first-person body, own arms, own hands, Ego-Perspektive, Ego-Arme, eigener Körper | `Character\FirstPersonBodyBuilder`, `Character\FirstPersonTuning`, `Character\BodyDriverInterface`, `Component\FigureBodyPart`, `System\FirstPersonBodySystem` | "Humanoid figures" | `FirstPersonBodySystemTest` |
| carry, push, pull, grip, hands on object, tragen, schieben, ziehen, Griff | `Component\HumanoidHaul`, `Character\HaulRig`, `Component\HaulLink`, `System\HaulLinkSystem` | "Humanoid figures" | `HaulRigTest`, `HumanoidHaulWalkTest`, `HaulLinkSystemTest` |
| talk, gesture, look around, conversation, idle, reden, Gespräch, umsehen | `Character\SocialRig`, `System\HumanoidSocialRigSystem`, `System\IdleSocialSystem`, `Component\Conversation`, `Social\ConversationTimeline` | "Route followers and transports" | `RouteTurningAndSocialTest`, `ConversationRigAndGroupTest` |
| face a target, look at, turn to, Blickrichtung, zuwenden | `Component\FigureFacing`, `System\FigureFacingSystem`, `Component\IdleLook` | "Humanoid figures" | `FigureFacingSystemTest` |
| studio shots of a figure, preview, Figurenvorschau | `Testing\FigurePreview`, `Testing\FigurePreviewShot` | "Humanoid figures" | `FigurePreviewTest` |
| pose, keyframe, clip, joint, forward kinematics, work animation, Pose, Animation, Gelenk | `Animation\PoseRig`, `Animation\PoseClip`, `Animation\PoseLibrary`, `Animation\PoseDocument`, `Animation\PoseFigure`, `Animation\SkinDocument`, `Component\PosePlayer`, `System\PosePlayerSystem` | "Pose clips" | `PoseClipTest`, `PoseDocumentTest`, `SkinDocumentTest` |
| skeleton, skinning, bones, morph targets, blend shapes, crowd, vertex animation texture, Skelett, Skinning, Menschenmenge | `Geometry\SkinnedMeshData`, `Geometry\SkinnedMeshRegistry`, `Geometry\MorphTargets`, `Geometry\VatBaker`, `Geometry\PackedSkinnedMeshData`, `Animation\BakedClipSet`, `Component\SkinnedMeshRenderer`, `System\SkinnedMeshRendererSystem` | "GPU skinning"; "Skinned renderer component" | `SkinnedMeshRendererSystemTest`, `PackedSkinnedMeshDataTest`, `VioSkinnedRendererTest` |
| facial expression, blink, eyes follow, Mimik, Blinzeln | `Animation\Face\Blink`, `Animation\Face\ExpressionSet`, `Animation\Face\LookAt` | "E-B / E-C / E-D data layer" | `SkinningTest` |
| hair mesh, hair cards, strands, Haarmodell, Haarkarten | `Geometry\HairMesh`, `Geometry\HairCardMesh`, `Geometry\HairGuides`, `Geometry\HairGuide` | "Character engine work E-A" | `HairMeshTest`, `HairCardMeshTest`, `VioHairTest` |
| hand mesh, fingers, Hand, Finger | `Geometry\Hand\HandMesh`, `Geometry\Hand\HandShape`, `Geometry\Hand\FingerShape` | "Procedural geometry" | `HandMeshTest` |
| body template, subdivision, landmark warp, deform to a template | `Geometry\CatmullClark`, `Geometry\MeshAdjacency`, `Geometry\LandmarkWarp`, `Geometry\TemplateDeformer` | "Body template building blocks" | `CatmullClarkTest`, `LandmarkWarpTest` |

### Combat, AI, movement

| Keywords | Code | Section | Tests |
|---|---|---|---|
| weapon, shooting, sprint, jump, stamina, Sprinten, Springen, Ausdauer, damage, health, armor, damage mitigation, Rüstung, Panzerung, melee, projectile, ammo, magazine, reload, overheat, Munition, Magazin, Nachladen, Überhitzen, perception, squad, Waffe, Schießen, Schaden, Leben, Nahkampf, Wahrnehmung, Trupp | `Component\Weapon`, `Component\WeaponReliability`, `Component\WeaponMagazine`, `Component\Health`, `Component\Armor`, `Component\MeleeAttack`, `Component\Projectile`, `Component\Perception`, `Component\ShooterController`, `Component\ShooterIntent`, `Component\ShooterStamina`, `Component\SquadMember`, `Component\SquadOrder`, `System\WeaponSystem`, `System\DamageSystem`, `System\PerceptionSystem`, `System\SquadSystem` | "Shooter combat" | `ArmorTest`, `WeaponAmmoTest`, `ShooterCombatTest`, `ShooterSystemsTest`, `PerceptionSystemTest`, `SquadSystemTest` |
| navigation, pathfinding, navmesh, A*, funnel, avoidance, steering, Navigation, Wegfindung, Ausweichen | `Navigation\NavMesh`, `Navigation\NavMeshGenerator`, `Navigation\AStarPathfinder`, `Navigation\FunnelSmoother`, `Navigation\NavPathService`, `Navigation\TiledNavMesh`, `Navigation\Steering\LocalAvoidance`, `Navigation\Steering\SteeringPipeline`, `Component\NavMeshAgent`, `Component\NavMeshSurface`, `Component\NavMeshObstacle`, `System\NavigationSystem` | "Navigation agents" | `NavMeshTest`, `NavigationSystemTest`, `NavPathServiceTest`, `LocalAvoidanceTest` |
| attach, ride on a vehicle, rigid group, parts follow a mover, ship, truck, cargo on a mover, mitfahren, anhaengen | `Component\RigidAttachment`, `System\RigidAttachmentSystem` | "Rigid attachments" | `RigidAttachmentSystemTest` |
| patrol, waypoints, route, timetable, transport run, Streife, Route, Fahrplan | `Component\Patrol`, `Component\RouteFollower`, `Component\TransportRun`, `Transport\RouteTimetable`, `Transport\TransportCycle`, `Component\HaulerBrain`, `System\HaulerBrainSystem`, `System\RouteFollowerSystem` | "Route followers and transports" | `RouteFollowerSystemTest`, `RouteTimetableTest`, `TransportCycleTest`, `HaulerBrainSystemTest` |
| awareness, suspicion, sight cone, hearing, noise, last known position, forgetting, alarm, stealth, Verdacht, Sichtkegel, Gehör, Geräusch, letzte Position, Vergessen, Alarm | `Component\Awareness`, `System\AwarenessSystem`, `Tactics\NoiseBoard`, `Event\AwarenessChanged` | "Tactical AI" > Senses with a memory | `AwarenessSystemTest` |
| waypoint patrol, guard round, patrol group, formation, meeting, relieve a post, Streife, Wegpunkte, Wache, Patrouillengruppe, Ablösung | `Component\WaypointPatrol`, `System\WaypointPatrolSystem`, `Event\PatrolPointReached`, `Event\PatrolsMet` | "Tactical AI" > Waypoint patrols | `WaypointPatrolSystemTest` |
| tactics, cover, flanking, ambush, squad coordination, search, enemy AI, spawn out of sight, Taktik, Deckung, Flanke, Hinterhalt, Gegner-KI | `Tactics\TacticalPlanner`, `Tactics\TacticalQuery`, `Tactics\TacticalLimits`, `Tactics\TacticalRole`, `Tactics\SightBoxes` | "Tactical AI" > Planner | `TacticalPlannerTest`, `SightBoxesTest` |
| herd, grazing, swarm, flock, Herde, Schwarm | `Component\Grazer`, `System\HerdSystem`, `Component\Swarm`, `System\SwarmSystem` | "Grazing herds"; "Game hooks round" | `HerdSystemTest` |
| platformer, 2D character, jump, Plattformer, Sprung | `Component\PlatformerController`, `System\PlatformerControllerSystem`, `System\Physics2DSystem`, `Physics\Collision2D` | no section | `PlatformerControllerTest`, `Physics2DSystemTest` |
| far simulation, simulate off-screen, activity tier, dormancy, Fernsimulation, Aktivitätsstufe | `Simulation\FarSimulationSubsystem`, `Simulation\FarSimulationRunner`, `Activity\ActivityService`, `Activity\ActivityTier`, `Component\ActivityRegion` | "Phase 4 of the visibility plan" | `AsyncFarSimulationTest`, `ActivitySystemTest` |

### Physics, collision, queries

| Keywords | Code | Section | Tests |
|---|---|---|---|
| collision, collider, physics, rigid body, hinge, Kollision, Physik, Starrkörper | `Physics\Collision3D`, `Physics\CollisionMath`, `Physics\SpatialHash3D`, `Component\BoxCollider3D`, `Component\MeshCollider3D`, `Component\RigidBody3D`, `System\Physics3DSystem`, `System\RigidBody3DSystem` | "Box-collider index"; "Collider BVH" | `Collision3DTest`, `BoxColliderIndexTest`, `BVHTest`, `RigidBody3DSystemTest` |
| character controller, ground, steps, slopes, ramp, Bodenkontakt, Treppe, Rampe | `Component\CharacterController3D`, `Physics\StepAssist`, `Physics\GroundProbe`, `Physics\GroundQuery`, `Physics\RampPose`, `Physics\OrientedBox` | "Character collision" | `GroundProbeTest`, `GroundQueryTest`, `RampPoseTest` |
| raycast, line of sight, hitscan, segment test, Strahl, Sichtlinie | `Physics\Raycaster3D`, `Physics\RaycastHit3D`, `Physics\BVH` | "Physics queries" | `Raycaster3DTest`, `Raycaster3DSegmentBlockedTest` |
| streamed colliders, collider grid, Kollisionsraster | `Physics\CellColliderGrid`, `Physics\ColliderCell`, `Physics\TriangleCell` | "CellColliderGrid" | `CellColliderGridTest`, `CellColliderGridTrianglesTest` |
| triggers, collision events, Auslöser | `Event\TriggerEnter`, `Event\TriggerExit`, `Event\CollisionEnter`, `Event\CollisionExit` | no section | `EventsTest` |

### World, terrain, plants, water, weather

| Keywords | Code | Section | Tests |
|---|---|---|---|
| terrain, heightmap, coast, scatter, Gelände, Höhenkarte, Küste, Streuung | `Terrain\HeightmapData`, `Terrain\TerrainMeshBuilder`, `Terrain\TerrainScatterGenerator`, `Terrain\ScatterRules`, `Terrain\CoastField`, `Terrain\CoastTexture`, `Component\Terrain`, `Component\TerrainScatter` | "VioRenderer3D scene passes" > Water building blocks | `HeightmapDataTest`, `TerrainMeshBuilderTest`, `CoastFieldTest`, `TerrainScatterGeneratorTest` |
| world map, GeoJSON, coastline, country outlines, longitude latitude, map projection, Lambert, equirectangular, Weltkarte, Landkarte, Küstenlinie, Kartenprojektion, Länge Breite | `Geo\GeoJson`, `Geo\GeoFeature`, `Geo\GeoBounds`, `Geo\Projection`, `Geo\EquirectangularProjection`, `Geo\LambertConformalConicProjection`, `Geo\PolygonRaster` | "Geographic data and map projections" | `GeoJsonTest`, `ProjectionTest`, `PolygonRasterTest` |
| heightfield ground, zones, holes, flat blocks, Höhenfeld | `Geometry\HeightfieldGround`, `Geometry\HeightfieldGrid`, `Geometry\HeightfieldZones`, `Geometry\HeightfieldHole`, `Component\HeightmapCollider3D` | "Procedural geometry" | `HeightfieldGroundTest`, `HeightfieldZoneBorderTest` |
| vegetation, plants, trees, bushes, grass, palm, forest, Vegetation, Pflanzen, Bäume, Gras, Wald | `Vegetation\PlantSpec`, `Vegetation\PlantVariant`, `Vegetation\PlantGenerator`, `Vegetation\PlantLibrary`, `Vegetation\PlantPlacement`, `Vegetation\GrassCellBuilder`, `Component\GrassField`, `System\GrassSystem`, `Prefab\PalmTree` | "Vegetation"; "Grass blades" | `PlantGeneratorTest`, `PlantPlacementTest`, `GrassSystemTest`, `PalmTreeTest` |
| foliage instances, wind sway, Laub, Wind | `Component\FoliageInstances`, `System\FoliageInstanceSystem`, `Component\PalmSway`, `Component\Wind`, `System\WindSystem` | "Wind from rain and snow" | `FoliageInstanceSystemTest` |
| water, ocean, waves, foam, disturbance, Wasser, Meer, Wellen, Schaum | `Rendering\Water\WaterShading`, `Rendering\Ocean\OceanSpectrum`, `Component\WaterDisturber`, `System\WaterDisturbanceSystem` | "VioRenderer3D scene passes" > Water building blocks | `VioWaterShadingTest`, `WaterDisturbanceSystemTest` |
| weather, rain, snow, season, day night, sky, Wetter, Regen, Schnee, Jahreszeit, Tag und Nacht, Himmel | `Component\Weather`, `Component\Season`, `Component\DayNightCycle`, `System\WeatherSystem`, `System\SeasonSystem`, `System\DayNightSystem`, `System\RainShowerSystem`, `Rendering\ProceduralSky` | "Weather darkness"; "Game hooks round" | `WeatherLightDarknessTest`, `DayNightSystemTest` |
| fog, atmosphere, haze, sun shafts, Nebel, Dunst, Sonnenstrahlen | `Component\Atmosphere`, `Component\FogVolume`, `Component\HeightFog`, `System\AtmosphereFogSystem`, `System\SunShaftsSystem`, `System\HeatHazeSystem` | no section | `AtmosphericEnvironmentalSystemTest`, `HeatHazeSystemTest` |
| particles, GPU particles, Partikel | `Component\ParticleEmitter`, `System\ParticleSystem`, `System\GpuParticleBaker`, `System\GpuParticleLedger` | "Visual quality additions" | `ParticleSystemTest`, `GpuParticleBakerTest` |
| interior volume, block the sky, sky light indoors, aging, heat source, Innenraum, Himmelslicht, Alterung | `Component\InteriorVolume`, `System\InteriorVolumeSystem`, `Component\AgingVolume`, `System\AgingSystem`, `Component\HeatSource` | "Interior volumes and the sky" | `InteriorVolumeSystemTest`, `VioInteriorSkyBlockTest` |

### Machines, scenes that change, interactive props

| Keywords | Code | Section | Tests |
|---|---|---|---|
| roller shutter, gate, portcullis, door, Rolltor, Tor, Fallgitter, Tür | `Component\RollerShutter`, `System\RollerShutterSystem`, `Geometry\RollerShutterMesh`, `Prefab\Door\DoorBuilder`, `Prefab\Door\RollerShutterBuilder`, `Prefab\Door\PortcullisBuilder` | "Roller shutter gates"; "Portcullis" | `RollerShutterSystemTest`, `RollerShutterBuilderTest`, `DoorBuilderTest` |
| signals, machine motion, switch, spin, Signale, Maschine | `Component\Signals`, `Component\SignalTrack`, `Component\SignalSwitch`, `Component\SignalSpin`, `System\SignalMotionSystem`, `Motion\SignalSource` | "Signal motion" | `SignalMotionSystemTest`, `SignalWiringTest` |
| standing vehicle, world moves past, passing scenery, endless tunnel, train ride, lift ride, segment ring, treadmill, vorbeiziehende Strecke, Fahrt, Bahnfahrt, Tunnel | `Motion\PassingTrack`, `Motion\PassingView`, `Motion\PassingFrame`, `Motion\SegmentRing`, `Motion\RingSlot` | "Passing track" | `PassingTrackTest`, `SegmentRingTest` |
| staged scene, progress-driven world change, repair stages, Baufortschritt, Stufen | `Component\StagedPart`, `Component\StagedMover`, `Component\StagedDemonstration`, `System\StagedSceneSystem`, `Staging\StagedDriver` | "Staged scenes" | `StagedSceneSystemTest`, `StagedSceneDataTest` |
| progress board, sign with a bar, Fortschrittstafel | `Component\ProgressBoard`, `System\ProgressBoardSystem`, `Prefab\ProgressBoardPrefab` | "Progress board" | `ProgressBoardSystemTest` |
| crane, slot stack, stacking, cargo, Kran, Stapel, Fracht | `Component\Crane`, `System\CraneSystem`, `Component\SlotStack`, `System\SlotStackSystem`, `Transport\CargoOrder` | "Overhead cranes"; "Stacks of equal things" | `CraneSystemTest` |
| grid replay, recorded run, Aufzeichnung | `Staging\Grid\GridTimeline`, `Staging\Grid\GridRunDriver` | "Grid replays" | `GridTimelineTest` |
| text on a surface, sign text, Schrift auf Flächen, Schilder | `Component\SurfaceText`, `System\SurfaceTextSystem`, `Rendering\Text\SurfaceTextBaker`, `Prefab\TextPlate` | "Text on surfaces" | `SurfaceTextSystemTest`, `TextPlateTest`, `SurfaceTextBakerTest` |
| buildings, roofs, furniture, vehicles, Gebäude, Dächer, Möbel, Fahrzeuge | `Prefab\Roof\RoofBuilder`, `Prefab\Furniture\TableBuilder`, `Prefab\Furniture\ShelfBuilder`, `Prefab\Vehicles\Car` | "Procedural geometry" | `RoofBuilderTest`, `FurnitureBuilderTest`, `CarTest` |

### Geometry and meshes

| Keywords | Code | Section | Tests |
|---|---|---|---|
| procedural mesh, box, sphere, lathe, loft, sweep, extrude, bevel, Mesh, Geometrie, prozedural | `Geometry\MeshData`, `Geometry\MeshRegistry`, `Geometry\BoxMesh`, `Geometry\SphereMesh`, `Geometry\LatheMesh`, `Geometry\HullLoftMesh`, `Geometry\SweepMesh`, `Geometry\PolygonExtrude`, `Geometry\BevelBoxMesh` | "Procedural geometry" | `MeshDataTest`, `GeometryKitTest`, `HullLoftMeshTest` |
| walls with openings, conforming surfaces, abutting, decals, Wände, Öffnungen, Anschlüsse | `Geometry\WallWithOpenings`, `Geometry\ConformingSurfaceSet`, `Geometry\ConformingRegionMesh`, `Geometry\DecalMeshBuilder` | "Procedural geometry" | `ConformingSurfaceSetTest`, `DecalMeshBuilderTest` |
| shipping container, rubble heap, debris, yard props, Container, Schutthaufen, Trümmer | `Geometry\ShippingContainerMesh`, `Geometry\RubbleHeapMesh` | "Procedural geometry" > Shipping containers and rubble heaps | `ShippingContainerMeshTest`, `RubbleHeapMeshTest` |
| mesh cache, merged registry, accumulator, packed mesh, Mesh-Cache | `Geometry\MeshCache`, `Geometry\MeshSetCache`, `Geometry\MeshAccumulator`, `Geometry\MergedMeshRegistry`, `Geometry\PackedMeshData` | "PackedMeshData"; "Mesh assets" | `MeshCacheTest`, `MeshAccumulatorTest`, `MeshRegistryPackedTest` |
| mesh LOD, decimation, meshlets, hierarchical LOD, impostors, Detailstufen | `Geometry\MeshDecimator`, `Geometry\MeshSimplifier`, `Geometry\MeshletBuilder`, `Rendering\Hlod\HlodBuilder`, `Rendering\Impostor\ImpostorBaker` | "Procedural geometry"; "Visual quality additions" | `HlodBuilderTest`, `MeshletBuilderTest`, `VioImpostorTest` |
| UV unwrap, atlas, chart packing | `Geometry\Atlas\ChartAtlas`, `Geometry\Atlas\AtlasPagePacker` | "UV unwrap and atlas packing" | `ChartAtlasTest`, `AtlasPagePackerTest` |
| mirrors, reflections, Spiegel, Reflexion | `Rendering\Reflection\PlanarMirrors`, `Rendering\Reflection\MirrorSelector`, `Rendering\Reflection\ReflectionProbes`, `System\PlanarMirrorSystem`, `Component\PlanarMirror` | "Planar mirrors" | `PlanarMirrorSystemTest`, `MirrorSelectorTest` |
| SDF volumes, baked light, probes, Distanzfelder | `Fieldtracing\Volume\SdfVolume`, `Fieldtracing\GpuProbeBaker`, `Fieldtracing\GpuSdfBaker`, `Fieldtracing\Bake\MeshSdfBaker` | "VioRenderer3D scene passes" > SDF trace pass | `SdfVolumeTest`, `MeshSdfBakerTest` |
| vector math, matrices, quaternions, noise, random, Mathematik, Zufall | `Math\Vec3`, `Math\Mat4`, `Math\Quaternion`, `Math\Noise`, `Math\Rng`, `Math\KeyedRandom`, `Math\Polyline` | "3D Math" | `Mat4Test`, `QuaternionTest`, `RngNoiseTest` |

### Rendering, shaders, graphics

| Keywords | Code | Section | Tests |
|---|---|---|---|
| rendering, 3D renderer, passes, command list, Rendern | `Rendering\VioRenderer3D`, `Rendering\RenderCommandList`, `Rendering\Renderer3DInterface`, `Rendering\InstanceBatcher`, `System\Renderer3DSystem` | "Render interface: Layered"; "RenderCommandList"; "VioRenderer3D scene passes" | `VioEngineFrameOrderTest`, `InstanceBatcherTest` |
| material, texture, PBR, material maps, albedo, Material, Textur | `Rendering\Material`, `Rendering\MaterialRegistry`, `Rendering\MaterialMap`, `Rendering\TextureManager`, `Rendering\SurfaceVariation`, `Rendering\EmissionFlicker` | "VioRenderer3D scene passes" > Material maps; "Surface variation"; "Emission flicker" | `MaterialTest`, `MaterialMapTest`, `SurfaceVariationTest`, `EmissionFlickerTest` |
| shader, GLSL, shader cache, shader hooks, Shader | `Rendering\ShaderManager`, `Rendering\ShaderRegistry`, `Rendering\ProcModeShaderRegistry`, `Rendering\ShaderCacheWarmer` | "Shader management"; "Shaders" | `ValidateShadersTest`, `ShaderVariantRegistryTest` |
| lights, shadows, point light shadow, cascades, light grid, Licht, Schatten | `Component\PointLight`, `Component\SpotLight`, `Component\DirectionalLight`, `Component\RectAreaLight`, `Component\AmbientLight`, `Component\EmissiveAreaLight`, `Rendering\Lighting\LightGrid`, `Rendering\Lighting\LocalLightBudget`, `Rendering\Shadow\PointShadowPlanner`, `Rendering\LightCones` | "Shadowed point lights"; "Sun shadow cascades" | `LightGridTest`, `LightConesTest`, `LocalLightBudgetTest` |
| post processing, image look, tone mapping, fullscreen pass, Nachbearbeitung | `Rendering\PostProcess\FullscreenPass`, `Rendering\PostProcess\ImageLook`, `Rendering\PostProcess\VioImageChain` | "VioRenderer3D scene passes" > Fullscreen pass chain | `FullscreenPassRegistryTest`, `ImageLookTest` |
| graphics quality, presets, upscaler, auto-tuning, anti-aliasing, Grafikqualität | `Rendering\GraphicsSettings`, `Rendering\GraphicsSettingsManager`, `Rendering\Quality\GraphicsAutoTuner`, `Rendering\Quality\AdaptiveQualityController`, `Rendering\Quality\AntiAliasing` | "Graphics Quality Settings" | `AdaptiveQualityControllerTest`, `GraphicsSettingsFieldtracingTest` |
| weak GPU first-run default, integrated Intel, device class, schwache Grafikkarte, Erststart | `Rendering\GpuClass`, `Rendering\GpuAdapters`, `Rendering\GraphicsSettingsManager::applyFirstRunShaderQuality()`, `migrateShaderQuality()` | "Graphics Quality Settings" > **First-run shader tier** | `GpuClassTest`, `FirstRunShaderQualityTest`, `ShaderQualityMigrationTest` |
| GPU backend, php-vio, Vulkan, Metal, Direct3D | `Rendering\GpuAdapters`, `Rendering\BackendConventions`, `Rendering\VioInstanceBufferSink` | "GPU backends"; "Boundary to php-vio" | `BackendConventionsTest` |
| draw order, culling, static chunks, instancing, Culling, Instanzierung | `Rendering\InstanceBatcher`, `Rendering\InstancedBatchCuller`, `Rendering\StaticChunks`, `Rendering\Frustum`, `Visibility\VisibilityService`, `Visibility\SpatialIndex` | "VisibilityService / SpatialIndex"; "Static chunks" | `InstancedBatchCullerTest`, `VisibilityServiceTest`, `SpatialIndexTest` |
| transparency, glass, decals, depth bias, Transparenz, Glas | `Rendering\TransparentDrawSorter`, `Rendering\TransparentDrawBatcher`, `Rendering\Material`, `Component\DecalVolume`, `System\DecalSystem` | "Decal depth offset"; "VioRenderer3D scene passes" > Transparency | `TransparentDrawSorterTest`, `MaterialDepthBiasTest` |
| 2D rendering, sprites, fonts, text, Schrift, Sprite | `Rendering\VioRenderer2D`, `Rendering\Renderer2DInterface`, `Rendering\SpriteSheet`, `Rendering\Text\FontChain`, `Rendering\Text\TextRasterizer`, `Rendering\Text\FontVerticalMetrics`, `Rendering\Effect2D\Effect2DRegistry` | "VioRenderer2D" | `Effect2DRegistryTest`, `FontVerticalMetricsTest` |
| cameras, orbit, fly-through, cinematic, isometric, follow, Kamera, Kamerafahrt | `Camera\OrbitCamera`, `Camera\CameraFlight`, `Camera\CameraFlightChain`, `Camera\GroundCamera`, `Component\Camera3DComponent`, `Component\FollowCamera`, `Component\IsometricCamera` | "Camera flights"; "Orbit camera" | `OrbitCameraTest`, `CameraFlightTest`, `CameraFlightChainTest` |
| timeline, beats, spoken line schedule, Zeitleiste | `Timeline\Beat`, `Timeline\BeatSchedule` | "Beat schedule" | `BeatScheduleTest` |
| subtitles, captions, closed captions, spoken line on screen, Untertitel | `Timeline\SubtitleCue`, `Timeline\SubtitleTrack`, `UI\SubtitleBox` | "Subtitles" | `SubtitleTrackTest`, `SubtitleBoxTest` |

### UI, input, text

| Keywords | Code | Section | Tests |
|---|---|---|---|
| UI, immediate mode, widgets, buttons, text fields, dropdown, scroll, Oberfläche, Schaltfläche, Textfeld | `UI\UIContext`, `UI\AutoScroll` (self-running scroll, credits, Abspann), `UI\UIStyle`, `UI\UIScale`, `UI\UISystem`, `UI\PanelLayout`, `UI\Widget\Button` | "UIContext" | `UIContextTest`, `UIScaleTest`, `ButtonVariantTest` |
| menu, main menu, pause menu, dialog, settings screen, menu footer, key legend, menu background, parallax, menu sound, panel anchor, safe area, language switch, Menü, Hauptmenü, Pausenmenü, Fußzeile, Tastenlegende, Menühintergrund | `UI\Menu\Menu`, `UI\Menu\MenuItem`, `UI\Menu\MenuFooter`, `UI\Menu\MenuAnchor`, `UI\Menu\MenuBackdrop`, `UI\Menu\ParallaxBackdrop`, `UI\Menu\MenuSoundEvent`, `UI\GraphicsOptionsPanel` | "Menu kit" | `MenuTest`, `MenuInputRenderTest`, `MenuRowExtrasTest`, `MenuFooterTest`, `MenuBarsInputTest`, `MenuBackdropTest`, `MenuSoundTest` |
| accessibility, screen reader, keyboard focus, Barrierefreiheit | `UI\Accessibility\AccessibilityBridge`, `UI\Widget\FocusState`, `UI\Widget\FocusStyle` | "Widget accessibility" | `AccessibilityBridgeTest`, `KeyboardNavigationTest` |
| text editing, text area, code editor widget, Texteingabe | `UI\TextEdit\TextEditModel`, `UI\TextAreaView` | "text areas (code editing)"; "UIContext — text fields" | `TextEditModelTest`, `UIContextTextAreaTest` |
| input, key bindings, rebind, gamepad, Eingabe, Tastenbelegung | `Input\InputMap`, `Input\InputAction`, `Input\KeyLabel`, `Runtime\VioInput`, `System\InputMapSystem` | "InputMap"; "VioInput" | `InputMapTest`, `InputRebindTest`, `VioInputTest` |
| localisation, language, translations, Sprache, Übersetzung | `Locale\LocaleManager`, `Locale\LocaleMatcher`, `Platform\LanguageResolver`, `Platform\SteamLanguage` | "Start language" | `LocaleManagerTest`, `LanguageResolverTest` |

### Audio

| Keywords | Code | Section | Tests |
|---|---|---|---|
| audio, sound, music, volume, channels, ducking, Audio, Klang, Musik, Lautstärke | `Audio\AudioManager`, `Audio\AudioChannel`, `Audio\AudioClip`, `Audio\VioAudioBackend`, `Component\AudioSource`, `System\AudioSystem` | "Audio channels" | `AudioManagerTest`, `AudioSystemTest`, `AudioDuckTest` |
| 3D sound, listener, attenuation, pan, Raumklang | `Audio\Spatial\AudioListener`, `Audio\Spatial\Attenuation`, `Audio\SpatialAudioBackendInterface`, `System\AudioListenerSystem` | "Spatial audio" | `SpatialAudioManagerTest`, `AttenuationTest`, `AudioListenerTest` |
| layered music, stems, Musikschichten | `Audio\StemPlayer`, `Audio\StemSchedule` | "Stem player" | `StemPlayerTest`, `StemScheduleTest` |
| footsteps, step sounds, surface sound, Schrittgeräusche | `Audio\StepCadence`, `Audio\StepEvent`, `Audio\VariantBag` | "Footsteps" | `StepCadenceTest`, `VariantBagTest` |
| DSP, resampling, vocoder, loudness, audio codecs, FLAC, Opus, WAV | `Audio\Dsp\Resampler`, `Audio\Dsp\Voice\Vocoder`, `Audio\Dsp\Fft`, `Audio\Codec\FlacWriter`, `Audio\Codec\WavReader` | "Audio DSP" | `ResamplerTest`, `VocoderTest`, `FlacWriterTest` |
| speech synthesis, text to speech, voices, Sprachsynthese, Vertonung, Stimme | `Audio\Speech\SpeechConfig`, `Audio\Speech\ChatterboxSynthesizer`, `Audio\Dsp\Voice\VoiceChain`, `Audio\Dsp\Voice\VoiceProfile` | "Speech synthesis" | `SpeechConfigTest`, `VoiceChainTest`, `VoiceProfileTest` |

### Runtime, data, infrastructure

| Keywords | Code | Section | Tests |
|---|---|---|---|
| ECS, entity, component, system, world, query, Entität, Komponente | `ECS\World`, `ECS\Entity`, `ECS\EntityQuery`, `ECS\AbstractComponent`, `ECS\AbstractSystem`, `ECS\SystemPhase` | "ECS: Hybrid model" | `WorldTest` |
| entity references, links between entities, Entitätsverweise | `ECS\EntityReferences`, `ECS\Attribute\EntityRef` | "Entity references" | `EntityRefMarkerTest`, `EntityReferenceLoadTest` |
| scene, prefab, scene builder, layout sockets, scene loading, Szene, Vorlage | `Scene\Scene`, `Scene\SceneBuilder`, `Scene\SceneManager`, `Scene\Prefab`, `Scene\PrefabRegistry`, `Scene\SceneFrame` | "Scene authoring"; "Layout sockets"; "Turned groups" | `SceneBuilderTest`, `SceneManagerTest`, `LayoutSocketsTest`, `SceneFrameTest` |
| save games, slots, autosave, Spielstand, Speichern | `SaveGame\SaveManager`, `SaveGame\SaveSlot`, `SaveGame\SaveSlotInfo`, `SaveGame\Autosave` | no section | `SaveManagerTest`, `AutosaveTest` |
| world streaming, cells, async loading, frame budget, Streaming, Zellen | `Streaming\CellStreamer`, `Streaming\UnitStreamer`, `Streaming\FrameBudget`, `Runtime\FrameBudgetRunner`, `Thread\AsyncJobPool`, `Rendering\CellInstanceBuffers` | "World streaming"; "Frame-budgeted background work" | `CellStreamerTest`, `UnitStreamerTest`, `AsyncJobPoolTest`, `FrameBudgetRunnerTest` |
| collider trees in a thread, BVH prebuild, loading time, Kollisionsbaum, Ladezeit | `Physics\BvhPrebuild`, `Physics\BVH` | "Collider trees in worker threads" | `BvhPrebuildTest` |
| build a scene in a thread, parallel scene build, loading time, hand over declarations, Szene im Thread bauen, Ladezeit | `Scene\SceneFragment`, `Scene\SceneBuilder::adopt()`, `Thread\AsyncJobPool` | "Scene parts from a worker" | `SceneFragmentTest` |
| threads, parallel jobs, workers, background, Threads, parallele Jobs | `Thread\ThreadScheduler`, `Thread\AsyncJobPool`, `Thread\WorkerValue`, `Thread\Subsystem\AISubsystem`, `Thread\Subsystem\WorkerPoolSubsystem` | "Parallel threads for heavy logic"; "Thread scheduler" | `ThreadSchedulerTest`, `AsyncJobPoolTest`, `AISubsystemTest` |
| game clock, calendar, supply, capacity, Spielzeit, Kalender, Versorgung | `Simulation\GameClock`, `Simulation\SupplyCircuit`, `Simulation\SupplyFailover` | "Game clock"; "Supply circuit" | `GameClockTest`, `SupplyCircuitTest` |
| player command, command bus, serialisable action, Befehl, Spieleraktion | `Command\CommandBus`, `Command\CommandRegistry`, `Command\Refusal` | "Multiplayer" | `CommandBusTest` |
| multiplayer, network, host, client, sockets, Steam networking, Mehrspieler, Netzwerk | `Net\HostSession`, `Net\ClientSession`, `Net\SocketTransport`, `Net\SteamTransport`, `Net\StateChannel`, `Net\Protocol` | "Multiplayer" | `SessionTest`, `SocketSessionTest`, `ProtocolTest` |
| content packs, DLC ownership, Inhaltspakete | `Content\ContentPack`, `Content\ContentPacks` | "Content packs" | `ContentPacksTest` |
| game loop, window, fixed timestep, clock, crash guard, Spielschleife, Fenster | `Runtime\GameLoop`, `Runtime\VioWindow`, `Runtime\Window`, `Runtime\Clock`, `Runtime\CrashGuard`, `Runtime\Heartbeat`, `Engine` | "Window"; "Headless mode" | `GameLoopPipelinedTest`, `WindowTest`, `HeadlessEngineTest` |
| profiling, frame spikes, performance, logging, Leistungsmessung, Protokoll | `Runtime\PerfProfiler`, `Runtime\FrameSpikeRecorder`, `Runtime\HardwareProfiler`, `Log\Log`, `Log\LogFile` | "Performance profiling"; "Frame spike recorder"; "Engine log" | `PerfProfilerTest`, `FrameSpikeRecorderTest`, `LogTest` |
| splash, loading screen, warm-up, shader precompile, Ladebildschirm, Vorwärmen | `Runtime\LoadingSequence`, `Runtime\Warmup\WarmupRunner`, `Runtime\Warmup\SlicedWarmupTask`, `Runtime\Warmup\Slice`, `Runtime\Warmup\SlicedLoad`, `Branding\CodeStreamStudioSplash` | "Splash screen"; "Loading screens of a game"; "Warm-up tasks" | `LoadingSequenceTest`, `WarmupRunnerTest`, `SlicedWarmupTaskTest`, `SlicedLoadTest`, `EngineSplashWorkTest`, `CodeStreamStudioSplashTest` |
| first frame, first-frame hitch, dry run, scene warm-up, shadow warm-up, visibility warm-up, erster Frame, Szene vorwärmen | `Engine`, `Rendering\VioRenderer3D`, `System\Renderer3DSystem`, `System\Camera3DSystem`, `Visibility\VisibilityService` | "Material programs, stepped (`warmMaterialPrograms()`)" > Scene first frame | `VioSceneWarmTest`, `Renderer3DSystemDryRunTest`, `Camera3DSystemDryRunTest`, `EngineWarmFirstFrameTest` |
| build, package, PHAR, icons, release assets, Build, Paketierung | `Build\GameBuilder`, `Build\PharBuilder`, `Build\PlatformPackager`, `Build\BuildConfig`, `Icon\WindowIconSet` | "Build system" | `BuildConfigTest`, `PharBuilderTest`, `PlatformPackagerTest` |
| testing, visual regression, screenshots, scripted input, Tests, Bildvergleich | `Testing\GameTestCase`, `Testing\VisualTestCase`, `Testing\ScreenshotComparer`, `Testing\ScriptedInput` | "Testing and visual regression testing" | `GameTestCaseSelfTest`, `ScreenshotComparerTest`, `ScriptedInputTest` |
| editor export, prototype export, component schema | `Prototype\PrototypeExporter`, `Prototype\ComponentSchemaGenerator`, `Scene\PrefabRegistry` | no section | `PrototypeExporterTest`, `ComponentSchemaGeneratorTest` |

### Core components, events

| Keywords | Code | Section | Tests |
|---|---|---|---|
| transform, position, mesh renderer, sprite renderer, 2D camera, Transform, Position, Sprite | `Component\Transform3D`, `Component\Transform2D`, `Component\MeshRenderer`, `Component\SpriteRenderer`, `Component\Camera2DComponent`, `System\Transform3DSystem`, `System\Renderer2DSystem`, `System\Camera2DSystem` | "3D Components"; "3D Systems" | `Transform3DSystemTest`, `Component3DTest`, `SceneRenderingTest` |
| joints, hinge, linear joint, Gelenk, Scharnier | `Component\HingeJoint`, `Component\LinearJoint`, `Component\RigidBody3D` | no section | `RigidBody3DSystemTest` |
| spawner, collectible, pickup, goal, mover, spin, bob, stomp, Spawner, Sammelobjekt, Ziel | `Component\Spawner`, `Component\Collectible`, `Component\Goal`, `Component\Mover`, `Component\SpinBob`, `Component\Stompable`, `System\SpawnerSystem`, `System\CollectibleSystem`, `System\GoalSystem`, `System\MoverSystem`, `System\StompSystem` | no section | `CollectibleSystemTest`, `GoalSystemTest` |
| world text, name tag, billboard, outline, selection highlight, Weltschrift, Namensschild, Umriss | `Component\WorldText`, `Component\NameTag`, `Component\Billboard`, `Component\Outline`, `System\WorldTextSystem`, `System\BillboardSystem`, `System\OutlineSystem` | "Text on surfaces"; "Visual quality additions"; "VioRenderer3D scene passes" > Outline pass | `WorldTextSystemTest`, `BillboardSystemTest`, `OutlineSystemTest` |
| events, event dispatcher, scene lifecycle events, Ereignisse | `Event\EventDispatcher`, `Event\SceneLoaded`, `Event\EntitySpawned`, `Event\EntityDestroyed`, `Event\RouteStopReached`, `Event\TransportDelivered` | no section | `EventsTest` |

---

## Geographic data and map projections

`PHPolygon\Geo` turns real map data into geometry a game can draw. `GeoJson::features()` reads a document into
`GeoFeature`s (positions `[longitude, latitude]` in degrees), `GeoBounds::clip()` cuts rings to the region of
interest before projecting, a `Projection` (`EquirectangularProjection`, `LambertConformalConicProjection`) maps
degrees to metres (x east, y north), and `PolygonRaster::coverage()` fills projected rings into a node grid with the
even-odd rule, so a land/sea contour can be cut at 0.5. All of it is pure and runs inside a worker. The engine
ships no map data; a game brings its own files and their licence notice.

## Boundary to php-vio – the engine is the source of truth

All information lives in the engine. At start-up (and later through worker threads, when the PHP
game logic hands something over) it passes the data to php-vio so C can process it.

- php-vio only processes what the engine hands over: data and generic jobs (draw, compute, encode,
  text shaping). Copies and derived data in C are fine as long as C is never the source.
- C invents no data and no rules: no thresholds, rankings, quality tiers or defaults that affect the
  game and that the engine neither specified nor can query or override. A default is documented and
  overridable by an option.
- C never decides WHAT is drawn (visibility, LOD, order). It executes what the engine decides, even
  when execution runs on the GPU (e.g. GPU culling through compute).
- New capability: report raw data / capabilities upward first (`vio_gpu_info()`, feature flags);
  the engine makes the decision.
- Known deviations (to be removed): backend choice for `auto` with its calibration run
  (`vio_benchmark_backends`), temperature-to-pressure thresholds in `src/vio_thermal.c`.

## Architecture decisions (settled — do not revisit without explicit instruction)

### ECS: Hybrid model
- **Entities** are PHP objects with a component array. They have identity and lifecycle.
- **Components** own *per-entity* behaviour: `onAttach()`, `onUpdate()`, `onDetach()`,
  `onInspectorGUI()`. They may hold data and per-entity logic.
- **Systems** own *cross-entity* logic: physics, collision, economy, pathfinding.
  A System iterates components across multiple entities.
- **Discipline rule:** never put cross-entity logic in a Component. Never put
  per-entity render or state logic in a System. When in doubt, ask which boundary
  the code crosses.

### Parallel threads for heavy logic
Owner's ground rule for all games on the engine (2026-12-19): heavy logic systems such as AI run on parallel
threads. Build them as jobs over plain copied data (never the World) whose answers arrive after a fixed number
of ticks, with an inline fallback without ext-parallel that gives the same answers in the same ticks.
`Navigation\NavPathService` is the reference.

### Scene parts from a worker – `Scene\SceneFragment`
Building a large scene is pure PHP and can run in worker threads while the main thread shows its splash.
`SceneFragment::capture(fn (SceneBuilder $b) => ...)` in the worker returns one string with the declarations and the
meshes and materials the callback registered; `SceneFragment::apply($string, $builder)` on the main thread registers
them and appends the declarations (`SceneBuilder::adopt()`). Apply the fragments in the order the parts would have
been built. What cannot be copied (a closure, a `WeakMap`, a lazy mesh) throws in `capture()`: build that part on the
main thread. A callback must not depend on statics another part fills. Run the jobs through `Thread\AsyncJobPool`
(call `collect()` once after `submit()` so the workers start) and build directly when `isInline()`.
A job's fragment holds only what its worker did not have yet, so register all fragments before placing any
declaration where something in between reads the registries. A class that travels by the hundred thousand
uses `Support\RestoresCompactly` (`RestoresCompactlyTest`): a plainly unserialized object takes three to four
times the memory of a built one.

### Scene authoring: PHP-canonical / split
- **PHP is always the canonical source of truth** for scene structure (entities,
  components, configuration).
- **JSON is the intermediate format** for the Vue/NativePHP editor. It is generated
  from PHP and consumed by the editor. The editor writes JSON back; a bidirectional
  transpiler converts to/from PHP.
- **Runtime state** (save games, dynamic positions, live game state) is always JSON.
- Use PHP 8.x `#[Attribute]` annotations to drive serialisation via Reflection.
  New components must never implement manual `toJson()` / `fromJson()` methods —
  the serialiser handles this automatically.
- Scene PHP files are version-controlled as code. JSON files are derived artefacts.
- **The generated PHP carries exactly the document's values** (`PhpCodeGenerator`). A constructor
  argument is written only where the parameter means the same as the property of its name (a promoted
  one, or the same non-array type); everything else is assigned after construction, as
  `AttributeSerializer::fromArray()` does. So a constructor may take `list<Vec3>` or a value object
  over a flat property (`RouteFollower`, `SignalTrack`, `TransportRun`). A value that cannot be
  written throws instead of being skipped.
  `tests/Scene/Transpiler/ComponentCodegenRoundTripTest.php` round-trips every component found in
  `src/`: a new array property needs a realistic value there unless its `@var` element type is plain,
  and a property a constructor validates, clamps or normalises needs a valid one.

### Layout sockets — how level parts fit together
When a room, hall or yard is built from independent parts (walls, ceiling, doors,
lights, furniture, screens), each part publishes where the others may attach or must
keep clear as plain data from `PHPolygon\Scene\Layout\`, instead of everyone guessing
coordinates:
- `Opening(name, center, normal, width, height, kind, ?up)` — door/window/pass-through;
  `center` = middle of the BOTTOM edge in the wall's centre plane, `normal` = the
  direction you pass through. `top()` (lintel, for a sign), `middle()`, `across()`,
  `clearance(depth)` → the `Zone` to keep free on both sides.
- `MountPoint(name, position, normal, kind)` — one attachment point ON a surface,
  `normal` away from it (down for a ceiling). `offset(d)`.
- `MountLine(name, start, end, normal, kind)` — a run along a surface (rail, tray,
  screen strip). `pointAt(t)`, `pointAtDistance(m)`, `midpoint()`, `length()`.
- `Zone(name, min, max, kind)` / `Zone::around(name, center, half, kind)` — an
  axis-aligned box (walk zone, keep-out, viewing zone, station footprint).
  `contains[XZ]()`, `overlaps[XZ]()` (touching faces do not overlap), `expanded(m)`.

All four are immutable, carry a free `kind` tag the game chooses (the engine gives it
no meaning), and live in the publisher's space — usually room-local. `transformed(Mat4)`
moves any of them into another space (the room's world matrix); exact for translations
and quarter turns, which is how rooms are normally placed. Normals are normalised on
construction; a zero normal or a zero-sized opening throws.

### Turned groups — `Scene\SceneFrame`
A room or hall that stands at an angle to the world axes is built as if its origin were
(0, 0, 0) and its axes the world's, then placed: `SceneFrame::mark($builder)` before
building, `(new SceneFrame($origin, $yaw))->place($builder, $mark)` after. Every top-level
entity declared in between moves to `origin + yaw · position` and gets the turn in its OWN
rotation (children follow their parent). Not a parent transform on purpose: a box collider
collides as an oriented box only with its own rotation; turned through a parent it collides
as its world AABB. Sockets the prefab hands back go through `point()`, `direction()` and
`yaw()` (object yaw as in `Quaternion::fromEuler(0, yaw, 0)`).

### Scene load memory – declarations are released
`SceneManager::loadScene()` / `loadSceneProgressive()` materialize with `SceneBuilder::materializeAndRelease()`:
each top-level declaration is cloned into the World and then `EntityDeclaration::dispose()`d (components, children
and the parent links that would keep the tree for the cycle collector), so the builder is empty when `onLoad`
runs and the declarations of a 90,000-entity scene no longer stay alive through the loader. Nothing in the engine
reads declarations after materialization (editor/serialisation paths build their own builder), but a scene that
stashes `$builder` or a declaration in `build()` and reads it later finds it empty: copy what it needs instead.
Persistent tracking uses the names `materializeAndRelease()` collects. `SceneBuilder::release()` does the same
for a builder materialized by hand. The components are still cloned (a component object a scene kept is not the
one in the world; skipping the clone changed no measured number). `benchmarks/scenarios/SceneLoadMemory.php`
(90,000 entities, Transform3D + MeshRenderer + BoxCollider3D, every tenth with a child; PHP 8.5.12, 2026-11-26):
peak +434.8 -> +331.6 MB, heap during `onLoad` +433.4 -> +327.6 MB (3 runs each, progressive and sync, identical) (the rest is the World itself).

### Render interface: Layered
- `RenderContextInterface` — base: `beginFrame()`, `endFrame()`, `clear()`,
  `setViewport()`
- `Renderer2DInterface extends RenderContextInterface` — 2D backend (VioRenderer2D, NullRenderer2D, GD for tests)
- `Renderer3DInterface extends RenderContextInterface` — 3D backend (VioRenderer3D or NullRenderer3D)

`Renderer3DInterface` is driven by a **RenderCommandList** from day one. PHP builds
the command list; the backend executes it. This keeps game code fully backend-agnostic:

```
Game Code / Scene
      ↓  (builds)
RenderCommandList        ← pure PHP data, no GPU calls
      ↓  (executed by)
┌───────────────┬──────────────────┬──────────────────┬──────────────────┬──────────────────┐
VioRenderer3D                      NullRenderer3D
(windowed)                         (headless/tests)
```

**Do not design `Renderer3DInterface` around the OpenGL state-machine model.**
A backend consumes the command list; it never exposes GPU state to the game.

### RenderCommandList — available commands

All commands are plain PHP value objects (no methods, only constructor properties):

| Command class | Purpose |
|---|---|
| `SetCamera` | `viewMatrix: Mat4`, `projectionMatrix: Mat4`, `cut: bool` (first frame / teleport / camera switch: temporal passes drop their history; camera systems set it via `CameraCutDetector`) |
| `SetAmbientLight` | `color: Color`, `intensity: float` |
| `SetDirectionalLight` | `direction: Vec3`, `color: Color`, `intensity: float` |
| `AddPointLight` | `position: Vec3`, `color: Color`, `intensity: float`, `radius: float` |
| `DrawMesh` | `meshId: string`, `materialId: string`, `modelMatrix: Mat4`, `prevModelMatrix: ?Mat4` (last frame's matrix when the entity moved, else null; set by `Renderer3DSystem`), `params: ?float[]` (three floats, see "Parameters without new material ids") |
| `DrawMeshInstanced` | `meshId: string`, `materialId: string`, `matrices: Mat4[]` |
| `SetSkybox` | `cubemapId: string` |
| `SetFog` | `color: Color`, `near: float`, `far: float` |
| `SetShader` | `shaderId: ?string` — override active shader for subsequent draws; `null` resets to material-driven |
| `SetShaderParameter` | `name: string`, `value: int\|float\|float[]` — a uniform declared with `ProcModeShaderRegistry::declareUniform()`; also reaches fullscreen passes; sticky |
| `SetShaderTexture` | `name: string`, `textureId: ?string` — a sampler declared with `ProcModeShaderRegistry::declareSampler()` or named by a fullscreen pass; sticky |
| `DrawOutline` | `meshId: string`, `modelMatrix: Mat4`, `color: Color`, `widthPx: float` — screen-space outline, drawn after the scene (see "Outline pass") |

Commands are appended to `RenderCommandList` during the scene tick. The
`Renderer3DSystem` flushes the list once per frame.

**Shader animation time (`u_time`)** follows the simulated time, not the frame
count: the engine sums every update step and passes it to renderers that
implement `AnimationClockInterface` (Vio, Null) before `beginFrame()`.
Never advance animation time by a constant per rendered frame - water and
vertex animation would run 2.4x too fast at 144 fps. Screenshot tests pin it with
`Engine::setAnimationTime()`; an undriven renderer falls back to 1/60 s per frame.

**One uniform name per stage.** php-vio's cbuffer backends (D3D11, D3D12, Vulkan, Metal;
not OpenGL) set a uniform declared in BOTH stages of a program in the vertex stage only -
the fragment copy reads 0, without an error (measured 2026-11-03 on php-vio 2.40.3 Windows,
2.40.0 macOS). The vio `mesh3d.frag` therefore declares `u_frag_time` and
`#define u_time u_frag_time`; `uploadFrameUniforms()` sets both names with the same
(reduced-motion gated) value, so snippets keep writing `u_time` in the fragment stage.
Up to v0.96.0 every fragment-side `u_time` animation of a mesh snippet stood still on those
backends. `StageUniformNamesTest` refuses a uniform declared in both stages of any vio
program; `VioFragmentTimeTest` reads the fragment time back on the base program, a variant
and the MRT path.

### Shader management
Shader text lives in files, never in PHP heredocs (`scripts/validate-shaders.php`, CI job `"Shader validation`"):
`resources/shaders/source/` holds whole programs (`#version` first, braces closed),
`resources/shaders/lib/` the libraries and fragments a renderer splices in (water, reflections,
`SurfaceEffects`, tessellation control parts and the Direct3D hull shader `control.hlsl`, meshlet mains with `@NAME@` slots filled by `strtr`).


Games control shaders via the `Shader` facade or `$engine->shaders`:

```php
use PHPolygon\Support\Facades\Shader;

Shader::available();           // ['default', 'unlit', 'normals', 'depth', 'shadow', 'skybox', 'fxaa']
Shader::use('unlit');          // global override — all draws use 'unlit'
Shader::active();              // 'unlit'
Shader::isOverridden();        // true
Shader::reset();               // back to material-driven selection

// Register a custom shader
Shader::register('toon', new ShaderDefinition(
    'resources/shaders/source/toon.vert.glsl',
    'resources/shaders/source/toon.frag.glsl',
));

// Per-material shader assignment
MaterialRegistry::register('debug_flat', new Material(
    albedo: new Color(1.0, 0.0, 1.0),
    shader: 'unlit',
));
```

**Architecture:**
- **`ShaderManager`** (`$engine->shaders`) — game-facing service, emits `SetShader`
  commands into the `RenderCommandList`
- **`Shader` facade** — static proxy to `ShaderManager`
- **`ShaderDefinition`** — value object: `vertexPath`, `fragmentPath` (GLSL sources)
- **`ShaderRegistry`** — static registry mapping shader IDs to definitions
- **`Material::$shader`** — string ID (defaults to `'default'`), per-material shader
- **`SetShader` command** — render command for frame-level override

Priority: `SetShader` override > `Material::$shader` > `'default'`

Built-in shaders (compiled by `VioRenderer3D` from `resources/shaders/source/vio/`):

| Shader ID | Purpose | Source files |
|---|---|---|
| `default` | Full PBR: lighting, shadows, fog, 10 procedural modes | `mesh3d.vert/frag.glsl` |
| `unlit` | Albedo + emission + fog only, no lighting (perf baseline); draws instanced batches (`u_use_instancing`, since the Lite change: before, every instance collapsed onto the origin) | `unlit.vert/frag.glsl` |
| `normals` | Debug: visualize surface normals as RGB | `normals.vert/frag.glsl` |
| `depth` | Debug: visualize depth buffer (white=near, black=far) | `depth.vert/frag.glsl` |
| `shadow` | Depth-only pass for shadow maps (used internally by renderer) | `shadow.vert/frag.glsl` |
| `skybox` | Cubemap skybox (used internally by SetSkybox command) | `skybox.vert/frag.glsl` |
| `fxaa` | Fullscreen post-process AA (used internally when AntiAliasing::FXAA is selected) | `fxaa.vert/frag.glsl` |

A custom shader is registered in `ShaderRegistry` under an ID of its own, compiled lazily on first use and cached;
a built-in ID cannot be replaced that way. Unknown shader IDs fall back to `'default'`.

Custom shaders must use the same vertex attribute layout as built-in shaders
(location 0–2: position/normal/uv, 3–6: instance matrix). Uniforms that the
shader does not declare are silently ignored — a minimal shader only needs
`u_model`, `u_view`, `u_projection`, and `u_use_instancing`.

### GPU backends
php-vio is the only graphics backend. It dispatches to Metal (macOS), D3D11 / D3D12 (Windows), Vulkan or OpenGL via
`vio_create('auto', ...)`. php-metal-gpu / `MetalRenderer3D`, `VulkanRenderer3D` and the php-glfw renderers were
retired; native code belongs in php-vio.

vio's runtime backend can be inspected via `vio_backend_name($ctx)`,
which returns `'metal'`, `'d3d11'`, `'d3d12'`, `'vulkan'`, or `'opengl'`. Backend-specific
quirks (like the Y-flipped render-target convention on D3D) live in VioRenderer3D
behind a `vio_backend_name()` switch.

The engine wires the backends at startup: headless = null window, renderers and input; otherwise the vio ones.

### VioRenderer3D scene passes — forward vs. MRT

`VioRenderer3D::render()` has two ways to produce the scene (`docs/rfcs/mrt-gbuffer.md`):

- **Forward** (every backend): shadow cascades → G-buffer geometry pass (`gbuffer.vert/frag`,
  only when SSAO / SDF-AO / SSR need it) → SSAO + SDF-AO → sky → opaque → transparent →
  SSR → post. The mesh shader samples the AO maps inside its lighting.
- **MRT** (php-vio ≥ 2.11 with `VIO_FEATURE_MRT`, taken whenever the frame needs the
  G-buffer, the built-in shader is active and the scene target is single-sampled):
  shadow → sky + opaque + transparent into a 4×RGBA16F target (`o_sun`, `o_local`,
  `o_ambient`, `o_gbuffer` — `mesh3d.frag` compiled with `PHPOLYGON_MRT`) → SSAO + SDF-AO
  read attachment 3 → `composite.frag` writes `sun·sdfShadow + local + ambient·ssao·sdfAo`
  into the real scene target → SSR → post. One geometry submission less per frame; the
  image is the forward image up to FP16 rounding (`VioRendererMrtTest`,
  `MrtMeshShaderHeadlessTest` pin both).

**Backends of the G-buffer effects** (`VioScreenSpaceParityTest`). SDF-AO, SSR and the FP16
scene target they read (`GraphicsSettings::$hdr`) run on every backend vio transpiles for: D3D11/D3D12,
Vulkan, Metal (`screenSpaceEffectsSupported()`). Up to v0.93.0 they were gated to Direct3D; Vulkan and Metal
drew the wetness surrogate and an LDR target. SSAO runs on the same backends since v0.96.3 (`VioRenderer3D::SSAO_BACKENDS`,
`ssaoRunsOn()`, pinned by `VioSsaoBackendsTest`; up to v0.96.1 Direct3D only, `PHPOLYGON_SSAO=1` / `=0` forces it on / off).
Their flips come from `BackendConventions`, their depth is linear view depth from the G-buffer, so the stored depth convention
plays no part. php-vio's OpenGL backend keeps the surrogates. `PHPOLYGON_VIO_PARITY=0` restores the Direct3D-only gate for A/B images.
The parity test measures centre and size of each effect against D3D12 numbers written into the test.
- **SSAO filters the G-buffer in the shader** on every SSAO backend (`ssaoFiltersInShader()`, `SSAO_SHADER_FILTER_BACKENDS`,
  `u_filter_in_shader` in `ssao.frag`: four `texelFetch`, float weights). Every tap of the pass lands between G-buffer texels
  (the centre of a half-res pixel is the corner of four full-res texels). Metal samples render-target textures NEAREST, so the
  centre depth came from one row or the other per pixel row: streaks along far flat ground. Hardware bilinear filtering (the APIs
  ask only 8 bits of subtexel weight; the exact float filter cures it, WARP never shows it) puts the reconstructed position off a far
  flat surface by more than the 0.025 m bias: false occlusion, the same on Vulkan and D3D12 on an RTX 2080 (mean darkening of an
  open floor seen from 150 m: 14 % at 1280x720, 32 % from 400 m; with the shader filter 0.02 % on D3D12, Vulkan and Metal).
  `VioSsaoFlatSurfaceTest` pins it; only a hardware adapter shows the defect. Direct3D uses the filter too, so its frames differ
  from v0.96.1 where SSAO falsely darkened far flat ground (luminance MAD 0.3–0.6 on aerial views of a game);
  `PHPOLYGON_SSAO_FILTER=0` restores the sampler (frames of v0.96.1 on Direct3D), `=1` forces the filter on every backend.
  Cost at 1920x1080, `ssao` GPU mark (occlusion + blur), median of 279 frames, 3 runs each, measured 2026-11-03: Vulkan 0.137 ->
  0.154 ms, D3D12 0.180 -> 0.215 ms (RTX 2080, idle GPU), Metal 0.293 -> 0.316 ms (M5, php-vio 2.40.0).
- **SSAO rotation noise is a 4x4 ordered-dither tile** (`NOISE_TILE` in `ssao.frag`: 16 evenly spaced angles, one per half-res
  texel). It used to be a hash of `floor(uv * noise_scale)`, i.e. ONE random angle per 4x4 block, so the 4x4 blur window saw at
  most four angles and the residue showed as a dark mottled seam along concave interior corners (D3D12, RTX 2080, Medium).
  Now an aligned 4x4 window holds each rotation once and the noise cancels. `VioSsaoConcaveCornerTest` measures the row-to-row
  standard deviation of the blurred AO along a vertical wall corner (forward/MRT path, measured 2026-11-26: D3D12 RTX 0.0233 -> 0.0000, Vulkan RTX 0.0215 -> 0.0000, D3D12 UHD 630 0.0227 -> 0.0000, Vulkan UHD 630 0.0215 -> 0.0000; the temporal path 0.0077-0.0088 -> 0.0000; the contact shadow stays, corner darkening 0.38-0.40 before, 0.3804 after).
- **Screen-space contact shadows** (`VioContactShadowPass` trait, `contact_shadow.frag`, MRT frames with SSAO while the sun is up;
  `VioContactShadowTest`). A 12-step, 0.6 m march toward the sun through the G-buffer writes the sun factor and the view depth into
  an FP16 target of the G-buffer's size (GPU mark `contact`); the composite averages it over the 3x3 pixels in the receiver's tangent
  plane. The march start is offset by a 3x3 tile, so every window holds all nine offsets. Three rules, each pinned by the test:
  read single texels (`texelFetch`): a filtered read at a silhouette invents a depth between two surfaces, or between a surface and
  the sky's 0, and rays passing behind hit it (dots around thin objects and along the sky line); count a texel only if it lies above
  the receiver's tangent plane (G-buffer vertex normal): else a flat floor under a low sun shadows itself; and average the result:
  whether a ray meets a thin occluder depends on where its samples fall. Up to v0.137.0 the march ran inside the composite with
  filtered reads and per-pixel noise nothing averaged. `PHPOLYGON_CONTACT_SHADOWS=0` turns them off.
  Cost, `contact` + `composite` GPU marks, RTX 2080, D3D12, floor in nearly every pixel (the march's worst case), median of 5
  interleaved runs of 600 frames, 2026-12-04, GPU shared with other work (the marks repeated within 1 %, one outlier aside; frame
  totals did not): 1280x720 off 0.034 ms, v0.137.0 0.124, now 0.189; 1920x1080 off 0.071, v0.137.0 0.291, now 0.420.
  A march that does not compile costs the contact shadows only. `composite.frag` now declares eight ordinary samplers, all D3D12
  has (t0..t7, see "A program holds few samplers"): another input there needs a slot freed first.
- **Stored depth:** `BackendConventions::forContext()` asks Metal (only Metal: `vio_backend_info()` costs
  ~200 ms on D3D12) for `conventions.clip_z_remap`. Up to php-vio 2.39 the key is missing: Metal stores raw
  ndc z and clips what lies below 0 (`depthStoredRaw()`); from 2.40 it stores (ndc z + 1) / 2 like the others.
  The scene depth copy and the temporal dilate read the flag, so neither converts twice on 2.40.
- **Fixed by php-vio 2.40, not here:** cascade shadows on Metal up to 2.39. The shadow pass renders with the
  GL projection, half of each cascade's depth range is clipped and the stored compare value is wrong, so Metal
  shows shadows where D3D12 has none (a sunlit courtyard almost black). Settings with shadows off give the D3D12 image.

Rules that follow from it:
- Anything added to the mesh shader's lighting must be routed into one of the three
  accumulators (`sunAcc` = primary directional light, `ambientAcc` = AO-modulated terms,
  `localAcc` = everything else) — never into a separate output.
- Game snippets keep writing `frag_color` (it is `o_local` under MRT); the post-colour hook
  (`applyPostColor`) must stay affine in the colour — it is evaluated at 0 and 1 and
  distributed over the split outputs.
- The attachments' alpha is coverage for the composite (blend over the clear colour, divide
  it back out). `mrtCoverage()` forces 1 for opaque draws (material alpha 1, blending off),
  whatever alpha the shading computed, and `outputColor()` gives an early-returning branch's
  alpha to ALL attachments. Otherwise a branch that fades to alpha 0 (water at the shore)
  shows the clear colour (black) through an opaque surface, or darkens what lies behind an
  invisible transparent one (`VioMrtEarlyReturnAlphaTest`). Snippets must therefore end with
  `frag_color = outputColor(c, alpha); return;`, not a raw `vec4`.
- New pipelines that draw into the scene target need an MRT variant (see `bindPipeline`,
  `bindSkyPipeline`: `attachments` + `attachment_blend` / `attachment_color_mask`).
- Escape hatches: `PHPOLYGON_VIO_MRT=0` forces the forward path, `=1` skips the php-vio
  version gate. `mrtActive()` tells tests which path a frame took.

**SDF trace pass (SDF-AO + soft sun shadow, `VioSdfAoTest`).** Runs only when all of these hold: the frame's
Fieldtracing tier is `SdfOcclusion` or `SdfBounce` (`GraphicsSettings::$fieldtracing` or a `SetFieldtracing` in
the list), the context has `VIO_FEATURE_TEXTURE_3D`, a `SetFieldtracingVolume` reached the renderer (the game bakes and
sends it; the engine bakes nothing), the backend is gated in (every backend php-vio transpiles to, see `screenSpaceEffectsSupported()`; not OpenGL) and `PHPOLYGON_SDF_AO` is not `0`. Then it forces the
G-buffer, writes R = AO and G = sun shadow at full resolution, blurs them and marks `sdfao`; otherwise none of it exists
and the frame is the probes-only frame byte for byte. No `sdfao` mark in a profile therefore means one of the
conditions failed, usually the missing volume. `BoxSdf` takes the size first, then the centre.
Measured 2026-11-02, RTX 2080, php-vio 2.40.0, D3D12, 1920x1080, 36 boxes in a 64³ volume, FXAA + bloom, median of 300 frames,
3 runs per path: `sdfao` 0.42 ms forward and MRT (plus `gbuffer` 0.04 ms forward); the GPU frame grows by 0.36-0.47 ms forward and
0.49 ms MRT. On WARP the pass is about 2.3 ms at 160x120 (CPU, no measure of a GPU).

**Frame order** (`VioEngineFrameOrderTest`). The engine loop calls `renderer3D->beginFrame()` before `renderer2D->beginFrame()` opens
the frame (`vio_begin`), so settings can reallocate targets while no command list is open. The scene target is therefore bound in
`VioRenderer3D::frameOpened()` (the engine calls it right after `vio_begin`; `deferSceneTargetBind()` switches it on), cleared to opaque
black as the 2D clear after `vio_begin` used to do while the target was bound. On Vulkan php-vio takes a target bound before
`vio_begin` for a frame that is never presented: up to v0.92.0 every frame with the offscreen path (FXAA, the default) stayed black there,
offscreen and in a window (measured 2026-11-02, RTX 2080, php-vio 2.39.0). D3D12 frames are byte for byte those of v0.92.0. Code that
opens the frame itself before `beginFrame()` (plain tests, not `renderToImage()`) keeps the immediate bind; `render()` and `endFrame()`
bind a pending target too. `renderToImage()` itself now also calls `beginFrame()` before `vio_begin()` (it used to do the reverse) -
harmless for this particular bind, since `renderingToImage` disables the offscreen pipeline outright and `renderToImage()` binds its
own target manually either way, but not harmless for the ray-traced-scene update below, which cannot run inside an open frame at all -
see there.

**Ray-traced scene update: order and failure handling** (`VioRtSecondUpdateAfterContentSwapTest`). `updateRayTracedScene()`'s
content-driven call - `vio_acceleration_structure_update()`, used for every build after the very first one - must run outside an open
`vio_begin()`/`vio_end()` frame; php-vio refuses it and returns `false` otherwise (its own test 199, step F). Because `renderToImage()`
used to open `vio_begin()` BEFORE calling `beginFrame()` (the reverse of the order directly above), a SECOND or later real content
change reached purely through `renderToImage()` (as every ray-traced-scene test does) always ran inside an already-open frame and
silently failed - and `updateRayTracedScene()` discarded that return value and advanced `$rtBuiltKey` regardless of it, so the refused
update was recorded as "built" anyway: the acceleration structure froze on its OLD content forever, not one frame behind - permanently,
since the next frame's `$rtBuiltKey === $rtPendingKey` early return never retries once it is wrongly satisfied. Both fixed: the frame
order above, and `updateRayTracedScene()` now only advances `$rtBuiltKey` (and swaps in the new albedo buffer) on a REAL success, so a
still-possible refusal (any other caller that opens its own frame before calling `beginFrame()`) just retries next frame instead of
freezing. Ray-traced shadows, reflections, GI and probes share `$rtScene`/`$rtBuiltKey`/`$rtAlbedoBuffer`, so all four were frozen by
this, not only shadows. `VioRtStaticBatchContentSwapTest`'s straight-down sun over a top-down camera puts the shadow exactly under the
box, hidden by the box's own top face from that camera - a "the shadow is simply gone" reading while investigating this area is
consistent with that self-occlusion, not a third bug; `VioRtSecondUpdateAfterContentSwapTest` tilts the light (like
`VioRayTracedShadowTest`) so the shadow actually reaches the camera, and asserts it lands at the NEW position after the second update,
not the old one and not nowhere.
**Transparency** (material `alpha < 1`; `VioRendererTransparencyTest`, `TransparentDrawSorterTest`):
- Only the opaque pass writes depth. The transparent pipelines (`transparent`, `transparent_water`,
  forward and MRT) test against the opaque depth and never write it, so a pane drawn first does not
  hide water, the far face of a glass box or a submerged pane drawn after it.
- Order is set once per frame by `Rendering\TransparentDrawSorter` (called by `Renderer3DSystem::render()`
  over the WHOLE list, so particles and instanced batches from other systems join): stable back to
  front by the view depth of the nearest point of each draw's world AABB, camera = the list's last
  `SetCamera` (eye offset and interpolation included). Reflective water (`ProcModeRegistry::isReflectiveWater()`,
  proc modes 2 / 11) is drawn before every other transparent. Draws never cross a `ClearDepthBuffer`
  or `SetShader`. Lists handed to `VioRenderer3D::render()` directly are drawn in submission order.
- Instanced transparent batches with up to `PER_INSTANCE_SORT_MAX` (256) CPU instances are re-ordered
  per instance (emitted non-static); larger batches keep their order and storage-buffer batches sort
  as nearest. Rules for games: build glass as single entities or small batches, never as one big
  static instanced batch; one mesh = one sort unit, so a glass box intersecting other glass can still
  layer wrongly — split long facades into panes.
- Inside one mesh the far faces go first: without depth writes the triangle order of a closed mesh
  decided which face ended on top (a thin textured box – a text panel – showed its far face mirrored
  over the near one). The transparent pass therefore draws every mesh that is not flat and one-sided
  twice, `VIO_CULL_FRONT` (far faces) then `VIO_CULL_BACK` (near faces); a flat one-sided mesh
  (`MeshData::facesOneWay()`, by winding, cached per registry version – panes, quads, particles,
  water planes) keeps one unculled draw. Winding
  must be CCW-outward for transparent closed meshes; a mesh with flipped winding layers inside out
  (it never disappears).
- Runs of identical panes: `Renderer3DSystem::$batchTransparentRuns = true` (default false) merges, AFTER the
  sort, neighbouring transparent `DrawMesh` commands of one flat one-sided mesh + material + shadow flag into one
  non-static `DrawMeshInstanced` (`TransparentDrawBatcher`; only draws next to each other in the sorted order
  join, so nothing else is drawn between them and the instances keep their back-to-front order). A draw with a
  previous matrix (mover), `params`, `excludeFromGbuffer` or `shadowOnly`, a closed mesh (far faces then near
  faces per draw cannot be one instanced draw), another command or another transparent draw in between all stay
  separate. `$transparentDrawsSaved` = draws saved by the last render(). Tests: `TransparentDrawBatcherTest`,
  GPU `VioTransparentBatchTest` (batched = separate pixels, within 1 per byte).
- The vio mesh shader lights transparent fragments with the viewer-facing normal (a pane's back face
  shades like its front). Clearcoat IBL honours `Material::$useEnvironmentMap` like the base IBL.

**Outline pass** (`DrawOutline`, php-vio >= 2.12 with `VIO_FEATURE_STENCIL`): runs on both paths after SSR
and before post-processing, into the bound scene target. Pass 1 draws every outlined mesh into the
stencil buffer (alpha-0 blend, colour untouched), pass 2 redraws them pushed outward by a constant
pixel width (`outline.vert` extrudes from the projected centre of the mesh AABB, not along split
normals) where the stencil is still 0. All parts are masked before any ring, so touching parts of one
object share a single outline. Depth test is off: the outline shows through geometry and looks the
same forward and MRT. Backends without stencil (Metal) skip it; `outlineSupported()` reports it.
`VioRendererOutlineTest` pins ring position, seam-free parts and the MRT path.

**Temporal AA / TAAU** (`AntiAliasing::Taa`, `Upscaler::Taau`; needs MRT plus
`VIO_FEATURE_RENDER_TARGET_DEPTH_SAMPLE`, gated per feature, not per php-vio version):
- The frame takes the MRT path even without G-buffer consumers. `Quality\TemporalCamera` jitters the
  projection (`TemporalJitter`, phases scale with the upscale ratio) and keeps last frame's UNJITTERED
  view-projection; shadow and environment passes stay unjittered. History resets on `SetCamera::$cut`,
  render/display resize, `applySettings()` and `resetTemporalHistory()`; `temporalFrame()` reports it.
- `mesh3d` with `PHPOLYGON_MOTION` (only together with `PHPOLYGON_MRT`) adds `o_motion` (RG16F,
  attachment 4, `prevUv - uv` in texture space - the Y sign follows `flipRenderTargetClipY()`) and
  `o_reactive` (R8, attachment 5, transparent coverage, additive). Opaque pipelines mask 5, transparent
  ones mask 4, sky/skybox both; their cache keys carry `:mv`.
- **Reactive opaque surfaces** (`Material::$reactive` 0..1, `withReactive()`; `VioReactiveMaterialTest`): for opaque surfaces whose
  content moves while they stand still (scrolling scanlines, screens, running text), which have no motion vector and streak under the
  history. In a frame whose opaque draws include such a material (`OpaqueDrawOrder::sort(..., $reactive)`, sorted before the first
  opaque bind) every opaque pipeline opens attachment 5 (key `:rx`) and writes `reactiveValue()` = max(`u_material_reactive`,
  transparent coverage): its value on the reactive surface, 0 elsewhere, so a surface drawn later in front of it takes the mask away in
  any order. The resolve and the native upscalers read the same attachment. Without such a material the pipelines, masks and frames
  are those of v0.96.1; the shader gained one uniform. Measured 2026-11-03, WARP, 160x112, scanlines moving ~1.5 px per frame, 24 TAA
  frames: mean |TAA - frame without history| on the surface 32.9 -> 21.9 (luma 0..255), stripe contrast 27.3 -> 38.1 of 52.7
  (`VioTaaPass::REACTIVE_STRENGTH` 0.6 caps how far the history is dropped). Moved entities upload `u_prev_model`
  behind a sticky `u_has_prev` (from `DrawMesh::$prevModelMatrix`); vertex animation replays at
  `u_time_prev`. Without a temporal technique nothing of this exists (4 attachments, same shaders).
- `PostProcess\VioTaaPass` runs in the present stage after composite/SSR/outlines and before bloom:
  `taa_dilate` (render size: nearest-depth motion, sky motion reconstructed from depth, farthest depth)
  and `taa_resolve` (display size: narrow jitter-aware reconstruction, Catmull-Rom history, YCoCg
  variance clip - wider where nothing moves -, disocclusion, weighted accumulation in Karis space).
  History ping-pongs in RGBA16F; RCAS sharpens the finished frame (`upscaleSharpness`); FXAA never
  runs on top. Without the feature TAA falls back to FXAA and TAAU along `Upscaler::fallbackChain()`.
- Debug: `PHPOLYGON_VIO_DEBUG_VIEW=motion|reactive|depth|history` (`VioMotionDebugPass`, also listed in
  the DevMonitor); `PHPOLYGON_VIO_TEMPORAL=0` switches the path off. Tests: `VioRendererMotionVectorTest`
  (vector error against the analytic reprojection), `VioTaaResolveTest` (SSIM against 4x SSAA, trail,
  cut), `VioTemporalDebugViewTest`.
- **Native upscalers** (`Upscaler::Fsr3`, `Upscaler::Dlss`; php-vio `vio_upscaler_*`, D3D12 / Vulkan):
  offered only with `VIO_FEATURE_UPSCALER_NATIVE` and `vio_upscaler_supported()` - otherwise the note is
  php-vio's `reason`. `PostProcess\VioNativeUpscalerPass` holds the upscaler and its display-size storage
  output; it is synced in `beginFrame()` (recreated on provider / preset / size / HDR change, destroyed
  when left), never mid-frame. A preset renders at `vio_upscaler_render_size()` (DLSS optimal settings)
  with the provider's jitter cycle (`TemporalCamera::begin(..., $phaseCount)`). `resolveTemporal()`
  dispatches it before `VioTaaPass`; conventions live in `Quality\UpscalerDispatch` (jitter y negated,
  `mv_scale` = render size with the y sign of the target orientation, unjittered motion, near/far/fov from
  the unjittered projection). FSR's RCAS replaces the engine's. A failed create/dispatch is logged once,
  the provider leaves the capabilities and the chain moves on; the stored setting stays
  (`PHPOLYGON_VIO_UPSCALER_FAIL=create|dispatch` forces it). CPU section `render3d.post.upscale`.
  Game side: `EngineConfig::$dlssProjectId` (GUID, -> `vio.dlss_project_id`, overrides the build's baked
  one), `$upscalerRuntimePath` (-> `vio.ffx_path` / `vio.dlss_path` / `vio.dlss_plugin_path`; '' for a built
  game - php-vio looks next to the exe first), runtime DLLs shipped by the build (`build.json` `upscalers`,
  see "Native upscaler runtimes" under Build system). Tests:
  `VioNativeUpscalerTest` (needs `'headless_hardware' => true`: WARP refuses), `UpscalerDispatchTest`.
- **The DLSS query is lazy.** The first DLSS call per context blocks while NGX initialises, whichever
  `vio_upscaler_*` it is (supported, info, render_size, create). `VIO_FEATURE_UPSCALER_NATIVE` means "any provider":
  on a php-vio without `vio_upscaler_prepare` it initialises NGX too when FSR 3 is missing, on a newer one it can be
  true on NVIDIA without DLSS until the worker failed, so it is read only after a provider said yes. The render path therefore resolves through
  `knownCapabilities()`, which asks no slow provider: DLSS stays in `GraphicsCapabilities::$pendingUpscalers`
  (not offered, note "Checking this device ...") and nothing touches the provider, the disk or `vio_adapters`.
  Only a selected DLSS depends on that state, no other fallback chain contains it. How it is asked depends on
  php-vio: `function_exists('vio_upscaler_prepare')` gives the worker-thread path, `state` `idle` after
  `vio_upscaler_prepare` (a plugin without the slots) or an older php-vio the blocking one.
  - **Worker thread** (`Quality\UpscalerPreparation`, advanced from `settleUpscalerProbes()`, so from the splash and
    every `beginFrame()`; `state` is read every 0.3 s with `$probe = false`, not per frame). A selected DLSS is
    `pending` and the frames run on the next entry of the chain, FSR 3 or TAAU. `ready`: a stored setting waits for
    a cut (`upscalerCutPoint()`: `$engine->graphics->upscalerCutPoint()` for a game's loading screen or pause,
    `SceneLoaded` and `SetCamera::$cut` count by themselves, a cut during `preparing` is not saved; note "Ready,
    starts at the next scene change"), one the player chose in a running game (`applySettings()` after the first
    frame) or with no temporal frame on screen yet goes at once. The switch sets `offscreenDirty` and resets the
    history; `syncNativeUpscaler()` then destroys FSR, creates DLSS, the render size comes from the provider and the
    first dispatch has `'reset' => true`. A game with one scene and no cut stays on the stand-in for the session.
    `failed`: stays on the stand-in, `reason` becomes the note and goes to `game.log`, not stored (with `$probe =
    false` php-vio names no driver; the next process prepares in the background again). A stored "no" starts nothing.
    While `preparing` php-vio answers `supported` / `render_size` with false: `graphicsCapabilities()` waits for
    the worker rather than taking that for an answer.
  - **Blocking:** `settleUpscalerProbes()` behind the splash (`Engine`, label "Preparing upscaler"), else at the next
    `beginFrame()`. Frames start after the answer, there is never a stand-in frame. A stored "no" spares the
    query and the chain moves on; a stored "yes" does not, the provider has to initialise to run.
    `applySettings()` never queries on either path: it may run mid-frame.
  - **Settings screen:** `$engine->graphics->capabilities()` -> `requestGraphicsCapabilities()`, never blocks.
    Disk first, then the worker; without one the query runs at the next `beginFrame()`, so that frame's
    "checking" is on screen during the freeze. Call it from the screen, not at start-up.
  - **`VioRenderer3D::graphicsCapabilities()`:** the complete answer, blocking; tools and tests.
  - **Disk:** `Quality\UpscalerProbeCache`, `<shaderCachePath>/upscaler-probe.json` (`''` = none), one entry per
    provider and `deviceKey()` = backend, PCI ids, adapter name and driver from `vio_adapters`, php-vio version,
    NGX project id; the newest `MAX_ENTRIES` stay, so the two GPUs of a hybrid laptop keep their own answers.
    An entry is also tied to size and mtime of the libraries `vio_upscaler_info` named: plugin and runtime for
    a yes, the plugin alone for a no up to php-vio 2.38.1 (it clears `library` on a refusal, so a patch that changes
    only `nvngx_dlss.dll` does not reopen that no). Anything else - broken file, other format, other device, changed
    library - is no answer and is queried again. Stored: a yes, and a no with `driver` set, i.e. the provider
    looked at the device. "Plugin or runtime library not found" leaves `driver` empty
    (`UpscalerProbeResult::fromProviderInfo()`, `$cacheable`) and is not stored: it takes under 1 ms and the next
    build may ship them. A library that cannot be stamped (php-vio reports paths in the ANSI code page: outside
    ASCII that is no UTF-8 and fits no JSON key) means that answer is not stored and `game.log` says so; the other
    entries stay. Such an install path pays the query once per process until php-vio reports UTF-8. Without `vio_adapters` or a listed adapter: no disk, one query per process.
  `Quality\LazyUpscalerProbe` holds the order memory -> disk -> provider. Note `upscaler` in the frame spike
  line. Measured 2026-10-30, RTX 2080, driver 621.01, php-vio 2.38.1: first DLSS call 4.2-5.4 s on D3D12,
  4.0 s on Vulkan, per context; plugin or `nvngx_dlss.dll` not found 0.4-0.7 ms; `vio_backend_info` ~200 ms on D3D12 against
  `vio_adapters` 6 ms. Start to frame 2 (`Engine`, offscreen, skipSplash, empty scene, shader cache
  warm, median of 5, D3D12): TAA 6.67 -> 0.66 s, FSR 3 5.59 -> 0.67 s, DLSS selected 5.56 -> 5.46 s (the provider
  has to initialise). Settings screen: 5.1 s once, then 6-10 ms for the first `capabilities()` of a process.
  Worker path, 2026-10-31, unreleased php-vio build with `vio_upscaler_prepare`, real 1920x1080 window, D3D12, 576
  boxes, stored DLSS, 5 runs: first frame 1.51-1.56 s after process start with a 0.2 s splash, DLSS ready 3.4-3.7 s
  later; frame p50 4.7-5.0 ms while preparing against 4.0-4.1 ms on FSR 3 alone (2 runs), p99 8.4-11.9 against 5.1-6.5,
  max 9.9-16.7 against 7.0-11.6; the switch frame 67-79 ms, the next 9.5-18 ms, then normal. Not measured in a shipped game.
  Tests: `LazyUpscalerProbeTest`, `UpscalerPreparationTest` (no GPU), `VioUpscalerProbeTest` (hardware, DLSS plugin),
  `VioUpscalerPrepareTest` (php-vio's test plugin through `PHPOLYGON_TEST_UPSCALER_PLUGIN`).

**Storage-buffer instances** (`DrawMeshInstanced::fromStorageBuffer`, e.g. GPU particles): the matrices never
leave GPU memory, but the regular programs read instance matrices from vertex attributes. The draw
therefore switches to `default_storage` (`storageInstancingVertexSource()`: mesh3d.vert with
`instanceModels[gl_InstanceIndex]` from the SSBO at binding 0, same mesh3d.frag, MRT twin) for the current
pass and back. Compiled lazily or via `warmStorageInstancing()`. They cast no shadow and stay out of the
forward G-buffer. A count-only test cannot catch a wrong instance source — `VioRendererIndirectDrawTest`
checks the position.

**Environment cube on Vulkan (open php-vio defect):** up to php-vio 2.40.0 `vio_bind_cubemap` hands Vulkan the GL unit
unmapped, while 2D textures go through the shader's sampler map. The mesh shader's `u_environment_map` (unit 10) therefore
reads 0 on Vulkan: every IBL reflection is black there, a smooth metal goes black, a metal with a roughness or metallic pattern
turns dark with bright bands. D3D12 and Metal are right. Measured 2026-11-02, RTX 2080: smooth gold cylinder under `SetSky`,
mean luma of the cylinder 13 on Vulkan against 187 on D3D12 (and 187 on Metal, Apple M5, php-vio 2.35.0). Nothing in the engine works around it.

**Render targets created inside a frame on OpenGL (open php-vio defect):** up to php-vio 2.41.0 `vio_render_target()` on OpenGL ends with
`glBindFramebuffer(0)` and does not rebind the target that was bound, while php-vio still counts it as bound; the draws after it land in no
readable target. Every target the renderer creates lazily inside a frame is exposed. Seen through `renderToImage()` with shadows off: the
placeholder shadow target is created inside that frame, so the first image of a renderer is black (17 of the 18 OpenGL failures of the
`native-gpu` group, RTX 2080, 2026-11-06). Direct3D 11/12 and Vulkan keep the binding. Nothing in the engine works around it.

**Instanced draws on a second D3D11 context (open php-vio defect):** up to php-vio 2.41.0 `vio_draw_instanced` on D3D11 keeps its instance
buffer in a function-static that outlives the device. A later context whose draw fits that buffer binds the old device's buffer and the device
is removed (`DXGI_ERROR_DRIVER_INTERNAL_ERROR`), on WARP and on hardware (RTX 2080, 2026-11-06). Only processes that open several D3D11
contexts meet it (`VioGrassRenderTest`, `VioSurfaceTextRenderTest` in the full group, not alone). Nothing in the engine works around it.

**A renderer goes with its last reference.** `VioRenderer3D` must never sit in a reference cycle (closures bound to `$this` in
its own properties, a child holding it back): its GPU objects would then live until the cycle collector runs, possibly after the
context was destroyed. On OpenGL that hit an open php-vio defect (2.43.1): the per-program caches (`gl_shadow_cache`, not cleared
when a context ends; `gl_uloc_cache` is) are keyed by GL program id only, a program still referenced at `vio_destroy` leaves its
entries behind, and the next context hands the same ids out again - stale shadow-sampler locations, then a stack overwrite in
the first draw (access violation, `VioGrassRenderTest` after any OpenGL test in the full group, 2026-11-10), or an empty image.
The DLSS probe holds the renderer weakly for this; `VioRendererLifetimeTest` checks that a renderer is freed with its variable.

**Context state is not renderer state.** Bindings a renderer makes outlive it on the context. The light grid's fragment storage
buffers sit in D3D11's output-merger slots behind the render targets; a forward renderer left them bound, the temporal renderer
made next on the same context believed nothing was bound and its reactive attachment stayed empty (`VioReactiveMaterialTest`,
2026-11-10). A new renderer therefore starts as if the grid were bound and clears the slots in its first temporal frame.

**Tessellation hull shader on Direct3D.** Where php-vio takes HLSL stages (`VIO_FEATURE_HLSL_STAGE_OVERRIDE`) the control stage
goes in as the engine's own hull shader (`resources/shaders/lib/tessellation/control.hlsl`, `TessellationShaderSource::controlHlsl()`).
php-vio's transpiled hull shader replays the control-point main three times inside the patch constant function; with edge levels
that depend on the control points the Intel UHD 630 D3D12 driver aborts the process while creating the pipeline ("internal
compiler error, abnormal program termination", 2026-11-10, php-vio 2.43.1). The HLSL has to declare the GLSL control stage's
uniforms in the same order (`TessellationShaderSourceTest`).

**Sine hash, pinned per backend** (`VioRenderer3D::preciseHashOn()`, `PRECISE_HASH_BACKENDS`, `VioPreciseHashTest`). `hash21` in
`vio/mesh3d.frag` is `fract(sin(dot(p, c)) * 43758.5453)`: one ulp of the dot product (near 1e6 for lattice points a few
hundred units out) is a different hash. `noise()` reads each lattice point from both cells beside it, and a driver that fuses or
reorders the dot product differently at the two reads breaks value noise at every cell edge; where a cell is smaller than a pixel
the `bumps` / `noise` normal patterns (and everything else built on `noise()`, snippets included) turn into per-pixel grain.
`PHPOLYGON_PRECISE_HASH` compiles the hash with `precise` and a fixed `fma` order, and `noise()` takes its four corners from the
integer lattice point (`precise` does not reach the `i + vec2(1,0)` in the caller; with float corners the Intel UHD 630 Vulkan
driver still broke 39 edges of the test wall). On for Vulkan and, since 2026-11-10, D3D12: there the rounding also follows the
program, so a material drawn by a shader variant or a slimmer base program shaded the default surface detail's noise differently
(`VioShaderVariantRenderTest` MRT, RTX 2080: 69 bytes off by 1-3; the default surface detail makes every rough material read
`noise()` since 953714a). D3D12 frames changed with it: on the noise wall of `VioPreciseHashTest` 1230 of 16384 pixels, mean |diff| 1.9 (RTX 2080),
2815 pixels, mean 5.8 (UHD 630). D3D11 gives plain and pinned hash byte for byte and stays plain; Metal is unmeasured.
`PHPOLYGON_PRECISE_HASH=0` / `=1` switch it off / on for every backend.
Measured 2026-11-03, php-vio 2.40.3, noise painted as grey at ~18 px per cell, neighbour jumps > 40 with plain / pinned hash:
Vulkan RTX 2080 283 / 0, D3D12 RTX 2080 55 / 0 (the defect exists there too, rarer), D3D12 WARP 0 / 0. Patterned ground from
40 m (960x540, `bumps` x6, FXAA, AO Medium, v0.97.0), mean |L - 3x3 mean| over the ground: Vulkan 0.88 -> 0.45, D3D12 0.46
unchanged (byte for byte). A game's 60 aerial shots (960x540, same graphics, on v0.96.3): mean luminance difference Vulkan to D3D12 2.90 -> 0.12,
the D3D12 frames with the change pixel for pixel those without. GPU cost not measured cleanly (GPU shared with a running game). With the pin the Vulkan frame equals the D3D12 frame compiled with it (3 of 518 400 pixels differ by at most 0.2 luma).
Not fixed by the pin: at a noise coordinate of ~1.4e5 (`bumps` x6 on UVs near 3000) the hash has no variation left and the
pattern is flat on both backends; at ~1e4 it still works (measured, same scene).

**3D textures:** `resolveTexture()` binds the `VioTextureManager` upload (`vioTexture()`: mip chain,
anisotropy, KTX2 container) — never decode the file a second time for 3D.

**Albedo filter per material** (`Material::$mipBias`, `$anisotropy`, `withTextureFilter()`; `VioMaterialTextureFilterTest`). Vio mesh
shader only. php-vio bakes a texture's sampler at creation (one anisotropy per texture, no per-bind state), so both
work in the shader: `mipBias` adds levels to the `textureGrad` gradients (with `u_mip_bias` of temporal upscaling), `anisotropy` above
the player's setting takes `ceil(material / setting)` taps, at most 16, along the footprint's long axis in texels (`sampleAlbedoTexture()`),
each with the hardware filter over its share. Default 0 / 0 is the one-tap path: frames byte for byte those of v0.96.1. Measured 2026-11-03,
WARP, 192x128, a 512x128 text texture against the same view at 4x4 resolution box-filtered (what the pixel ideally shows): a 3 x 0.75 m panel
at 30 m (3.7 texels per pixel) with `mipBias` -1: stroke contrast 6.2 -> 15.0 of 15.5, correlation 0.86 -> 0.77 (a finer mip aliases a
little without temporal AA; -0.5: 9.2, 0.83); the panel turned 80 degrees with `anisotropy` 16: setting 1x contrast 19.8 -> 23.7 of 23.4,
correlation 0.73 -> 0.87; setting 4x 23.0 -> 24.1, 0.83 -> 0.86.

**Material maps** (`Material::$ormTexture` + `$occlusionStrength`, `$emissionTexture`, `$detailNormalTexture` +
`$detailNormalScale` / `$detailNormalIntensity`; `withOrmTexture()`, `withEmissionTexture()`, `withDetailNormal()`;
`Rendering\MaterialMap`; `MaterialMapTest`, `VioMaterialMapsTest`). Vio mesh shader only.
- ORM: glTF layout, linear data. R darkens the ambient terms only (by `$occlusionStrength`), G multiplies `$roughness`,
  B multiplies `$metallic` (default 0: set 1 to take it from the map), before patterns, wear and wetness. The MRT G-buffer
  follows the textured values; the forward-path `gbuffer.frag` (SSR reflectivity with MSAA or without MRT) and the
  ray-traced hit materials still read the constants.
- Emission: RGB multiplies `$emission` (which stays the colour / strength factor). Where it cannot be sampled (map not
  available, texture missing, a `SetShader` override such as `unlit`) the material emits nothing.
- Detail normal: tiled `$detailNormalScale` times per UV unit, bent over the surface's normal including `$normalTexture`
  and normal patterns; not in the Lite tier. The texture has to repeat (file or KTX2; `loadRgba()` plates are clamped).
  All maps read the mesh UV (no triplanar, no flipbook cells).
- **Compiled only on demand.** A program gets a map (`PHPOLYGON_ORM_MAP`, `_EMISSION_MAP`, `_DETAIL_NORMAL_MAP`) once a
  registered material names one; the set only grows. Without such a material the program source is unchanged (the pinned
  preprocess hash) and so are the frames. A map registered after the warm rebuilds the mesh programs once, like an
  automatic omission: register materials before `warmShaders()` or drive `warmMaterialPrograms()`.
- **Samplers** (`ProcModeShaderRegistry::materialMapSlots()`). One unit and one ordinary sampler register per map. Maps
  yield to snippet samplers and the scene depth, in the order ORM, emission, detail (detail yields first). With 16 units
  (D3D11, D3D12, Metal) they take free slots 14, 13, 12, then 11 without `requireSceneDepth()`; with more units
  (OpenGL, Vulkan) units 30 downwards. Of the 12 registers the engine holds 8, so all three fit beside the scene depth and
  no snippet sampler, or beside one snippet sampler without it. A map left out is logged once and not drawn;
  `VioRenderer3D::activeMaterialMaps()` lists what the programs have. A program that fails to compile with maps drops them.
- **Colour textures are sampled as stored by default** (`$emissionTexture` and `$albedoTexture` alike, KTX2 sRGB formats
  included); a material opts into sRGB, see the next paragraph.
- **GPU cost**, measured 2026-12-03, RTX 2080, Vulkan, 1920x1080, 128 full-screen walls drawn back to front (fill-bound
  overdraw), AA / shadows / SSAO off, 1024² textures, detail scale 8, 3 runs of 200 frames, GPU at 1980-1995 MHz, opaque
  ms (median of the runs). These are program configurations, not a price per map: how the driver compiles each program
  moves the number more than sampling does. No map: 6.89. All three compiled, material using none: 6.66; in that same
  program using ORM +0.04, emission +0.01, detail +0.55, all three +0.63. A program built with only one map: ORM 7.27,
  emission 6.20, detail 8.51. The emission texel is sampled before the lighting on purpose: sampled after it, the
  all-maps program cost a material using no map 0.4 ms more than no map at all (8-wall variant of the scene).
  D3D12 cost is not measured (the headless pass without a post chain read back black, so its timings say nothing).

**sRGB textures, opt-in** (`Material::$albedoSrgb`, `$emissionSrgb`, `withSrgbTextures(albedo: true, emission: true)`;
php-vio >= 2.48 with `VIO_FEATURE_TEXTURE_SRGB`, probed per context by `VioTextureManager::srgbAvailable()`; `SrgbTextureTest`,
`VioSrgbTextureTest`). Vio mesh programs only; no shader text changes, the sampler converts.
- An opted-in colour map gets a native sRGB upload: the shader reads linear values, filtering and mips are linear, alpha is
  untouched. `$albedoSrgb` covers `$albedoTexture`, the per-instance `DrawMeshInstanced::$albedoTextures` drawn with the
  material (bound and bindless) and the skinned cut-out shadow; `$emissionSrgb` covers `$emissionTexture`. Normal, ORM,
  detail normal, VAT, ocean and snippet textures are data and always read as stored. Default off: the frames are those of
  before, byte for byte. Without the feature the flags change
  nothing.
- **An sRGB upload is its own GPU texture**, cached apart from the linear one under the same id, so one file can be a
  colour map of one material and data of another. It is never registered with the 2D renderer (2D draws stored values into
  a display-referred target). It is made from the file at the first opted-in draw; `TextureManager::loadSrgb($id, ?$path)`
  makes it ahead without a linear upload (a `load()` preload would leave an unused linear one beside it). `unload($id)`
  drops both.
- **Raw pixels** are not kept after an upload: a plate that materials sample as sRGB comes in through
  `loadRgbaSrgb($id, $w, $h, $rgba)` (without the feature that is `loadRgba()`). A `loadRgba()` plate or a
  `registerGpuTexture()` image stays as stored under an opted-in material (plates: one `game.log` warning).
- **KTX2:** an opted-in upload passes `'srgb' => true`; only an `_SRGB` container (`Ktx2Container::isSrgb()`) is converted,
  a UNORM one declares linear data and stays so (one `game.log` warning). Pre-bakes that write siblings for sRGB art have to
  write them as `_SRGB` (`Ktx2Container::bc7(..., vkFormat: Ktx2Container::VK_FORMAT_BC7_SRGB)`; the default is UNORM, and
  so is `SurfaceTextDirectoryStore`, whose plates are linear): else the PNG is converted in development and its sibling is
  not in the shipped game.
- Switching an existing material set over changes its look: sRGB art read as stored renders lifted and washed out, and
  albedo tints or light levels tuned against that have to be revisited.
- `vio_texture_load_async` (`'srgb'` since 2.48) is not used by the engine.

**KTX2 files:** a `.ktx2` beside an image path wins (`VioTextureManager::ktx2Sibling()`).
`PHPolygon\Rendering\Ktx2Container` writes them for pre-bakes (`bc7()`, `build()`, `ddsPayload()`)
and, with `zlibLevel` 1-9, compresses each mip level with zlib (KTX2 supercompression scheme 3).
php-vio only takes plain containers, so `loadKtx2()` runs `Ktx2Container::inflate()` first
(plain = untouched; Basis/Zstd = refused, the image path loads instead). Zstd is not offered: the
shipped runtimes have zlib (the gzip PHAR needs it), not zstd. Measured on 329 BC7 hologram
textures: 144.5 MB -> 18.0 MB, inflating all of them +0.3 s (~1 ms per texture).

**Mesh shader programs and variants** (`ProcModeShaderRegistry`, `ShaderPath`; `ShaderVariantRegistryTest`,
`VioShaderVariantRenderTest`). The mesh shader is not meant to grow with every look. Nothing here is on by default:
without a definition the program is the v0.92.0 shader (the test pins its hash with the guards removed).
- `defineVariant($name, $modes, $omit = [], $lazy = false, $keepOrder = false)` moves proc modes into a program of their own. `$omit`
  lists `ShaderPath`s it is compiled without (`#ifndef PHPOLYGON_OMIT_*` in `vio/mesh3d.frag`): a mode that returns
  early reaches no lighting pattern. `$lazy` compiles at first use instead of behind the splash.
  `omitFromBase($paths)` does the same for the base program. `omissionViolations()` lists materials drawn with a
  program that lacks a path they need; call it in a game's test suite.
- A variant holds only its own helpers: one mode calling a helper of a mode outside the variant does not compile.
  A variant that fails is logged, and its materials draw as standard PBR.
- Each program needs its forward, MRT and motion twin plus storage twins; cache keys and shader ids carry `@<variant>`.
  `selectVariant()` switches per material, the first draw of a program in a frame uploads its frame uniforms
  (cbuffers are per program), and shadow, AO and snippet textures are bound at every switch: `vio_bind_texture` resolves a slot
  through the bound program's sampler map, which knows a unit once `vio_set_uniform(name, slot)` ran, so name before bind. Environment
  and probe textures are bound with the frame uniforms, once per program and frame. `OpaqueDrawOrder` groups by program, the
  transparent pass keeps its order and pays that per change. Without variants it is one bool test per draw.
- **Equal depth decides by order.** Where two opaque surfaces share a depth (sea and sand along a shore, a coplanar decal) the
  earlier draw keeps the pixel, so moving a mode into its own run can change pixels there. `defineVariant(..., keepOrder: true)`
  sorts the variant's draws as the base program (`sortVariantOf()`): they stay at their material position and the image is that of
  the base program, for a pipeline switch at each change of program in the run (`OpaqueDrawOrderTest`,
  `VioShaderVariantRenderTest::testAKeepOrderVariantDrawsEqualDepthLikeTheBaseProgram`).
- The GL renderer has one program: `spliceGlsl()` without a variant takes every mode.
- The branch ladder is assembled per program (`glslBranches()`), so modes can be left out or moved: the first arm
  opens with `if`, others with `} else if`, the `} else` of the mode-0 arm lands at the end wherever a snippet carried
  it. A complete ladder comes back byte for byte. A helper order or branch order may simply omit modes.
- Measured 2026-11-02, php-vio 2.39.0, D3D12 on WARP (CPU; compile runs on the CPU either way), cold `vio_shader`,
  median of 5 per program, a real game's 14 modes and post-colour hook as snippets, the machine busy with another
  process: engine alone 6.9 s, all 14 modes 14.1 s, the 7 modes in use 9.9 s; split into base (3 surface looks) 6.8 s,
  water looks without every `ShaderPath` 1.4 s, one unlit look 0.6 s (8.8 s together, the forward programs alone). Leaving out
  `NormalPatterns` halves a program (9.9 -> 4.7 s, 3 runs); no other single path moves it by more than 2 s. Metal
  and Vulkan on an Apple M5 (php-vio 2.35.0): repeat compiles 16-52 ms and 25-95 ms; a first compile on Metal took 1.1-1.6 s,
  one sample per case, so nothing to compare. Compile time is a D3D12 problem.

**Shader tier cap** (`GraphicsSettingsManager::capShaderQuality($max, GpuClass, ?adapter)`, `ShaderQualityCapTest`): for a GPU
that cannot take a tier at all. Every change through the manager (menu, presets, adaptive controller, calibration, `TourBenchmark`
via its `maxShaderQuality` argument) is lowered to `$max`, a stored file is rewritten; a settings screen offers no tier above
`maxShaderQuality()`. Not persisted, call it in every run from `onInit`.

**Shader quality tier `Lite`** (`ShaderQuality::Lite`, `GraphicsSettings::$shaderQuality`; `VioShaderQualityLiteTest`, `benchmarks/shader-tier-lite.php`).
A lit tier between `Full` and `Unlit`. It is the base program compiled as the variant `ProcModeShaderRegistry::LITE_VARIANT`
(`PHPOLYGON_LITE`), not a shader override: instancing, the proc-mode ladder, the surface hook, MRT/motion twins and cut-outs keep working,
and a game selects it with `with(shaderQuality: ShaderQuality::Lite)` (no `Shader::use`; a game's own override still wins). It keeps albedo,
emission, distance fog, a hemispherical ambient term (or the sky ambient of `SetSkyAmbient`; point and spot lights follow `SetLightFalloff`), the sun as Lambert plus a Blinn-Phong highlight with one shadow tap (hard cascade
switch), up to 8 point / 4 spot / 2 sun lights without shadows or specular, and the three accumulators of the shared tail. It drops IBL,
clearcoat, area lights, curvature AO, micro shadows, probes, ray queries, cloud shadows, height fog/rain/sand, decals, rain, the world
drift of albedo and `ShaderPath::liteOmissions()` (normal and surface patterns, wetness, weathering, subsurface, material and figure
looks, snow, volumetrics); a game's own `defineVariant` programs keep their looks (they take the grid-less twin below). **The program has no light grid**: a fragment shader that
touches a storage buffer (a UAV on Direct3D) loses the early depth test there, so every hidden fragment of an opaque pass is shaded. That
alone is the cost: Intel UHD 630, D3D12, 1280x720, 1024 instanced draws / 65 536 instances, opaque GPU ms (median of 100 frames, 3 runs in
rotating order, 2026-11-27): Full 372.7, Lite 3.6, Unlit 3.5 (Lite with 8 lights 3.6); with MRT + SSAO Medium 379.9 / 12.7 / (Unlit never takes MRT) 3.6;
Vulkan 254.2 / 11.2 / 4.8; Full with `PHPOLYGON_LIGHT_GRID=0` 3.4 (MRT + SSAO 35.3). RTX 2080 D3D12 is not fill-bound there: 0.49 / 0.49 / 0.50
(MRT + SSAO 2.11 / 0.83 / 0.30; 4K: Full 2.71, without the grid 2.11, Lite 2.71, Unlit 2.07). The sun shadow pass (about 28 ms on the UHD in this
scene) is the same in every tier. Metal is untested. `AdaptiveTierStack` steps Full -> Lite -> Unlit.

**Light grid gate** (`Rendering\Lighting\LightGridGate`, `ProcModeShaderRegistry::NOGRID_VARIANT`, `VioLightGridGateTest`, `VioBindlessWithoutGridTest`).
The Full mesh program declares the light grid's three storage buffers, and a fragment shader that touches a storage buffer (a UAV on Direct3D) loses
the early depth test, so an opaque pass shaded every hidden fragment even with at most eight point lights (the grid is off then). Each frame
now asks the gate: more than eight `AddPointLight` take the grid at once, a frame is released from it after 60 quiet frames (no flip around
the limit). A grid-less frame draws base materials with `tier:nogrid` (`tier:nogrid_cut` under a surface cut), the base program compiled without
`PHPOLYGON_LIGHT_GRID`, and a game's own `defineVariant` programs with their `<name>+nogrid` twin (`water+nogrid+cutout` is a name too), in the Full
and the Lite tier. The shader text is untouched: the base program and its pinned preprocess hash are as before, the twins only leave out the
grid define (so an image with at most eight lights is the old one, pixel for pixel: forward, MRT + SSAO, shadows, cut-outs, surface cut,
variants, Lite; d3d12 on RTX 2080 and UHD 630, vulkan, d3d11, opengl). A twin that fails to compile falls back to the program with the grid,
not to plain PBR. The twins are compiled behind the splash with the other warm programs (their cost: see below); storage-instance twins
(`default_storage@...`) still compile at their first draw, as in Lite. **Shader profiles** (`ShaderProfiles`) switch the base program per material
and are built from the grid program, so a frame with a profile registered keeps the grid program (the gate is off for it).
`PHPOLYGON_LIGHT_GRID_GATE=0` restores the grid program in every frame. `GraphicsSettings::$pointLightBudget` (8 on a lowest tier) keeps a frame
under the limit: the budget caps only what `Renderer3DSystem` emits, a light a game puts into the command list itself still counts.
Measured 2026-11-27, Intel UHD 630, D3D12, 1280x720, `benchmarks/shader-tier-lite.php` (1024 instanced draws / 65 536 instances, Full tier, opaque GPU ms,
median of 60 frames, 3 runs each): 6 point lights 3.46-3.52 with the gate (`base_variant` `tier:nogrid`) against 360.9 without it; 12 lights 298.8-302.2 and
24 lights 299.0-300.9 with or without it (the grid program in both: the switch costs nothing and gains nothing). In a real scene of a consuming game
(same engine, gate off / on, single runs of 60 samples): frame / opaque ms 153.3 / 117.6 -> 89.7 / 55.3 (open yard), 363.3 / 330.7 -> 90.1 / 57.8 (interior),
unchanged 105.7 / 70.7 vs 106.0 / 70.6 in a view that emits more than eight point lights, which with `pointLightBudget` 8 gives 83.1 / 50.1 (81.8 / 49.8 again).
What stays (50-58 ms opaque, `tier:nogrid`, forward path) is the Full shading itself: the same game views in Lite measure 12-26 ms opaque.
`PHPOLYGON_LIGHT_GRID=0` used to fail to compile when `bindlessMaterials` was on (the bindless table needs `GL_ARB_shading_language_420pack`, which only the
grid block emitted); fixed together with the gate.
Cost: the twins double the mesh programs compiled behind the splash. Cold shader cache, a consuming game's program set (proc-mode variants, surface hook,
bindless on), `new VioRenderer3D` + first frame, single runs 2026-11-27: UHD 630 / D3D12 121.5 s -> 188.5 s, RTX 2080 / D3D12 99.6 s -> 181.6 s; warm cache 4.0 -> 7.4 s
and 1.5 -> 2.6 s. The cache persists, so it is a first-start cost; a **point light budget of 1..8** (`GraphicsSettings::$pointLightBudget`) takes that cost away: the mesh programs are then built WITHOUT the grid (`gridSkipMode()`, no twins, nothing with the grid compiled behind the splash), and a frame that still carries more than eight point lights (lights a game puts into the command list itself) compiles `tier:grid` / `tier:grid_cut` / `<name>+grid` at the start of the first such frame. Same cold cache and game program set, budget 8, 2026-11-27, single runs: UHD 630 120.4 s (without twins 121.5 s, with twins 188.5 s), warm 4.0 s; RTX 2080 100.5 s (99.6 s / 181.6 s), warm 1.5 s. A changed budget rebuilds the mesh programs at the next frame; no budget, a budget above 8, `PHPOLYGON_LIGHT_GRID_GATE=0` and registered shader profiles keep the twin scheme above.
RTX 2080 is not fill bound in the synthetic scene: opaque 0.49 ms with and without the gate at 6, 12 and 24 lights (3 runs).

Skinned draws follow the frame's grid choice like other draws (a game variant takes its `+nogrid` / `+grid` twin,
the base material the frame's base program), and a rebuild of the mesh programs builds the skinned programs again
(`VioSkinnedVariantTest`).

**Local light budget** (`GraphicsSettings::$pointLightBudget`, `$spotLightBudget`, `$rectLightBudget`, `Rendering\Lighting\LocalLightBudget`, `Renderer3DSystemLightBudgetTest`).
Per kind, `Renderer3DSystem` keeps at most that many of the lights that reach the view: the nearest by the distance to the light's sphere, a light that was in last frame keeps its
slot against a challenger less than 6 m nearer. 0 (default, and what an old save loads) = no budget of its own: point lights up to the renderer's limit (512 with the grid), spot 8, rect 4.
The Engine pushes the settings into every `Renderer3DSystem` at start and on a change (`applyGraphicsSettings()`; a system added after start takes them when it is added, through `World::onSystemAdded()`, `Renderer3DSystemLateAddTest`). Lights a game adds to the command list itself, late hooks included (`EmissiveLights`), are not counted against the budget. A game's lowest
tier sets 8 / 4 / 4: that also keeps every frame under the light grid gate above. No options-panel entry; see `docs/graphics-settings.md`.
**Snippet uniforms and samplers** (`SnippetUniformRegistryTest`, `VioSnippetUniformTest`). `ProcModeShaderRegistry::declareUniform('u_fx_level', 'float')`
and `declareSampler('u_fx_map', $programs)` add file-scope declarations at `// PHPOLYGON:SNIPPET_UNIFORMS` (both `mesh3d.frag` copies)
to every mesh program: forward, MRT, motion, storage, each variant. Values travel in the command list, `SetShaderParameter(name,
value)` and `SetShaderTexture(name, textureId)`; both are sticky, like the rest of the frame state, and uploaded once per
program and frame. No declaration, no upload.
- Names are `u_snake_case`, fragment stage only, and may not repeat a uniform of the engine's stages: `assertUniqueUniforms()`
  refuses it at `warmShaders()`. A uniform in two stages is not set in both on D3D12, a uniform that is never set holds zero.
- **A program holds few samplers.** php-vio's D3D12 path numbers ordinary samplers t0..t7 in declaration order and starts
  comparison samplers at t8; `mesh3d.frag` already declares 7. Nine in one program fail with error X4610. So the base
  program has room for 1 (`samplerBudget()`), a program without `ShaderPath::ProbeGi` for 4; `declareSampler()` takes
  the programs that should have it, `assertSamplerBudget()` checks at `warmShaders()`. Slots 12..15 (`FIRST_SAMPLER_SLOT`).
- Slots are laid out again when the context's units become known (games declare before the renderer exists): with more
  than 16 units they step over the normal map's unit 15. Up to v0.167.0 a fourth sampler declared early stayed on 15 while
  the normal map was compiled in and bound white over it (a planar reflection read white on D3D12 with shader model 6).
- With more than 16 units the fourth and later snippet samplers start at unit 19: units 15 to 18 are the normal map's, the scene copy of refracting glass (16), the vertex animation texture (17) and the ocean volume (18). Up to v0.168.1 the fourth took 16, and every switch to a program of its own bound its placeholder over the scene copy: refracting panes turned dark (`VioRefractionTest::testDeclaredSnippetSamplersDoNotChangeRefraction`). A declared sampler is always bound: white without a texture, because an unbound one reads an empty SRV on D3D12. Only
  `sampler2D`, resolved through the texture manager.

**Fullscreen pass chain** (`PostProcess\FullscreenPass`, `FullscreenPassRegistry`, `PostStage`; `FullscreenPassRegistryTest`,
`VioFullscreenPassTest`). A game adds passes to the image chain without touching the renderer. A pass that is off, misses a feature, cannot compile or needs a depth the frame
does not have leaves the frame as if it did not exist (same bytes, no target, `fullscreenPassAvailable($name)` for a settings UI).
```php
FullscreenPassRegistry::register(new FullscreenPass('film_grain', PostStage::Final, $path, order: 10,
    features: ['VIO_FEATURE_RENDER_TARGET_DEPTH_SAMPLE'], depth: true, samplers: ['u_grain_noise']));
AdaptiveTierStack::registerStep(new AdaptiveStep('film_grain', AdaptiveSlot::AfterBloom));
$engine->graphics->update(fn (GraphicsSettings $s) => $s->with(effects: ['film_grain' => false]));
```
- Stages: `Scene` (render size, scene colour, before the temporal resolve; its result is written back into the scene
  target, so a native upscaler sees it), `Display` (after the resolve, before bloom), `Final` (finished sRGB-encoded image,
  before the HDR10 encoding and the UI; the present is redirected into an RGBA8 target, `fullscreen_blit` encodes afterwards).
- A pass is a fragment file on `postprocess.vert`: `u_source` (slot 0), `v_uv`, from the renderer `u_resolution` and `u_time`,
  with `$depth` the raw depth in `u_scene_depth_raw` (slot 1), the samplers it names (slots 2-7) from `SetShaderTexture`, every
  `SetShaderParameter` value it declares. Linear scene colour in the first two stages on an HDR target.
- It costs the offscreen path and three targets per size and format, only while a pass runs; GPU mark `post.<name>`, profiler
  section `render3d.post.<name>`. `renderToImage()` draws straight into the caller's target and runs no pass, like bloom.
- `GraphicsSettings::$effects` holds on/off by name; a save file without it stays as it was. `AdaptiveStep` places an effect at an
  `AdaptiveSlot` of the stack. Compiled at first use: register before `warmShaders()` does not pre-compile it, the first frame does.
- **Run-time switch** (`FullscreenPassRegistry::setActive($name, bool)`, `isActive()`): the game turns a pass on and off from the next frame
  (photo mode, visor, sketch view) without writing a setting, so nothing is re-applied, rebuilt or recompiled and the temporal history
  stays. The player's setting decides first (`FullscreenPass::enabledBy()` needs both). A switched-off pass leaves the frame byte for byte
  as without it (`VioImageLookTest::testARunTimeSwitchedPassLeavesTheFrameAsWithoutIt`). `forStage()` is cached per registry version.
- Measured 2026-11-02, RTX 2080, php-vio 2.39.0, 1920x1080, 201 draws, FXAA + bloom, GPU frame median of 300 frames, one run per
  case: a Final pass (one texture read, a hash) `post.grain` 0.134 ms on D3D12 / 0.135 ms on Vulkan, frame +0.06 ms on both; a Scene
  pass that copies, with the blit back, frame +0.08 ms (D3D12) / +0.05 ms (Vulkan).

**Image look** (`PostProcess\ImageLook`, `Command\SetImageLook`, `PostProcess\VioImageChain`, `image_*.frag.glsl`; `ImageLookTest`,
`VioImageLookTest`). The look of the image chain per area and time of day, sent by the game (sticky; `ImageLook::lerp()` blends two).
The default look (and `SetImageLook(null)`) is the v0.97 chain: nothing below is compiled or allocated and frames are byte for byte
those of v0.97. Otherwise, in the present after the Display stage:
```php
ColorLutRegistry::register('harbour_day', ColorLut::fromGrade(new ColorGrade(temperature: 0.2, saturation: 0.95), 16)); // or ColorLut::fromCube($text)
$list->add(new SetImageLook(new ImageLook(autoExposure: new AutoExposure(reference: 0.18, strength: 0.4),
    bloomLevels: 6, lut: 'harbour_day', lutBlend: 'harbour_dusk', lutBlendWeight: $t, deband: 1.0, sharpen: 0.25)));
```
- Order: bloom (`bloomLevels` 1 = the single half-res blur of v0.97 with the look's threshold; 2..7 = mip chain, 13-tap down with
  Karis-weighted prefilter on the first level, tent up, `bloomScatter` per level, normalised to one level's weight) -> auto exposure
  (centre-weighted log2 luminance of the linear scene colour before bloom, 4x4 reductions to 1x1, a one-texel FP16 state adapting
  exponentially, `exposure = 2^clamp(strength * (log2(reference) - adapted), minEv, maxEv)`, no CPU read-back; a cut, the first frame,
  a pinned clock or a gap over 0.25 s take the metered value at once, so screenshots are deterministic) -> `image_finish`: bloom add,
  `2^exposureEv` x auto, tonemap (`Tonemapper::Aces` = the old curve; `Sigmoid` = own log2 sigmoid with a 12 % gamut inset in the
  manner of AgX, mid grey where ACES puts it - not Blender's AgX), encode, LUT (two 3D tables blended, `vio_texture_3d`, needs
  `VIO_FEATURE_TEXTURE_3D`, without it the table is skipped), saturation pulse, film grain, deband dither (+-`deband` 8-bit steps,
  triangular), chromatic aberration on the scene taps - into an RGBA8 target the present takes as display-referred colour: player grade,
  vignette, FXAA / FSR 1 / the temporal present as for an LDR scene (FXAA therefore runs on tonemapped values on this path).
  `sharpen` runs FSR 1's RCAS after FXAA / passthrough on the path without upscaler (FSR 1 and the temporal present sharpen already).
  Then the Final passes and the accessibility pass as before.
- Bloom still needs `GraphicsSettings::$bloom`; exposure and tonemap only act on the HDR scene path (`$hdr`), an LDR scene comes
  tonemapped from the mesh shader and gets bloom, LUT and the rest. php-vio's OpenGL backend always renders the LDR scene, where nothing
  reaches the default bloom threshold (1.3 linear); `VioImageLookTest` skips its exposure, auto-exposure and bloom-chain cases there.
- **Comfort options win**, enforced in `VioImageChain::finishUniforms()` (pure, tested): no saturation pulse while the player lowers world
  saturation or asks for reduced motion; no grain and no colour fringes while the contrast mode is on (its Sobel outlines would trace
  them); grain stands still under reduced motion. Auto exposure adapts over seconds and runs before the flash limit, which sees the
  adapted image. The night boost measures the finished image, so a brighter auto-exposed night gets less boost, never more.
- Register entries: `ImageChainEffects` (`image_bloom_chain`, `image_auto_exposure`, `image_finish`, `image_lut`, `image_deband`,
  `image_saturation_pulse`, `image_grain`, `image_chromatic_aberration`, `image_sharpen`), registered by the Engine like the
  accessibility entries. GPU marks `bloom`, `image.exposure`, `image.finish`, `image.sharpen`; CPU section `render3d.post.image`.
- Vio family only; `renderToImage()` runs none of it, like bloom.

**Scene depth for transparents** (`ProcModeShaderRegistry::requireSceneDepth($programs)`, `VioSceneDepthTest`). The transparent
pass tests against the depth buffer, so it cannot sample it. With a consumer the renderer copies it as linear view depth
(`scene_depth_copy.frag`, RGBA16F, one fullscreen draw) between the opaque and transparent pass, leaves and rebinds the scene target and
marks `scene_depth`; opaque draws see the copy as absent. Snippets in the listed programs call `sceneLinearDepth()` and
`sceneDepthDelta()` (how far the opaque surface lies behind the fragment, world units), both forward and MRT, particles included.
A frame without a readable depth (MSAA, no `VIO_FEATURE_RENDER_TARGET_DEPTH_SAMPLE`) answers 60000, i.e. no soft edge: snippets
need no branch of their own. A consumer forces the offscreen path. It takes one sampler of the program's budget, slot 11. Vio family
only. Without `requireSceneDepth()` no copy, no target, no sampler, no uniform.
Measured the same way as the pass chain: `scene_depth` 0.039 ms (D3D12) / 0.055 ms (Vulkan) at 1920x1080; the frame total moved within
its noise (-0.02 / -0.08 ms). Stored depth is (ndcZ + 1) / 2, raw ndcZ on Metal before php-vio 2.40
(`BackendConventions::depthStoredRaw()`, see "Backends of the G-buffer effects"). `u_scene_depth_raw` of a fullscreen
pass is that stored value.

**Light cones** (`Component\LightCone`, `System\LightConeSystem`, `Command\DrawLightCone`, `Rendering\LightCones`,
`vio/light_cone.vert|frag.glsl`; `LightConesTest`, `LightConeSystemTest`, `VioLightConeMeshTest`). The visible beam of a spot light,
per lamp and without any fog setting (the air-wide scattering of `HeightFog::$lightHalo` in the mesh shader is a different thing and
adds on top when both are on).
```php
$lamp->attach(new SpotLight(new Vec3(0.2, -1.0, -0.3), Color::hex('#FFD08C'), 4.0, 9.0, 0.38, 0.25))
     ->attach(new LightCone(density: 0.06, length: 1.0, edgeSoftness: 0.5, axisFade: 0.6, maxDistance: 120.0));
$world->addSystem(new LightConeSystem($commandList));   // after the camera, before Renderer3DSystem
```
- The cone has no colour or brightness of its own: `LightConeSystem` reads position (Transform3D), direction, angle, penumbra, range,
  colour and intensity of the `SpotLight` on the same entity every frame, so whatever dims or switches the light does the same to the
  beam. Brightness = colour x intensity x `density`; a light at intensity 0, `enabled = false` or no SpotLight emits nothing. Inner
  angle = angle x (1 - max(penumbra, `edgeSoftness`)). Beams whose bounding sphere misses the frustum are skipped, the beam fades over
  the last quarter of `maxDistance`, the `MAX_CONES` (16) nearest are drawn.
- `VioRenderer3D` draws them after the opaque pass (and the froxel fog), before the transparent pass, additively into the scene target
  (MRT: attachment 1, `o_local`, like the froxel fog), one unit cone mesh per beam (`LightCones::mesh()` / `modelMatrix()`, 24 sides,
  circumscribing the exact cone). The fragment finds the stretch of the view ray inside the exact cone (`coneInterval()`), ends it at the
  opaque surface from the scene depth copy (`captureSceneDepth()`, taken for the beams if no other consumer took it) and sums the spot
  light's cone factor and windowed falloff at 12 jittered points. So the beam fades into walls and floors instead of ending in a line,
  shows from inside the cone, and dims by `axisFade` x |dot(view, axis)|^6 when seen along its axis. LDR scene target: the add goes
  through the mesh shader's ACES + gamma (a little brighter over dark ground than on an HDR or MRT target: mid-beam +209 against +183
  of 255 in `VioLightConeMeshTest`, RTX 2080).
- **Without a readable depth** (MSAA, no `VIO_FEATURE_RENDER_TARGET_DEPTH_SAMPLE`) the near faces are drawn depth-tested: the beam is cut
  hard where it enters geometry, and from inside the cone the far faces show, depth-tested. `PHPOLYGON_LIGHT_CONE_DEPTH=0` forces this path
  for A/B images. `lightConeStats()` tells tests how many beams a frame drew and on which path.
- Light is not occluded: the shader knows where the VIEW is blocked, not where the LIGHT is (no shadow lookup). A beam that should end
  at a wall in front of the lamp needs a shorter `length`.
- Effect register: `LightCones::EFFECT` = `light_cone` (tier Low, unlit fallback Same, GL fallback Off, reduced motion Static, flash class
  None; cost not measured yet), registered by the Engine at start-up, a game entry of the same name wins.
  `GraphicsSettings::$effects['light_cone'] = false` draws no beam: the frame is byte for byte the one without beams. Vio family only; the
  Compiled at first use (forward and `_mrt` twin), pipelines per depth mode,
  culled side and target format. GPU mark `light_cone`, CPU section `render3d.submit.light_cone`.
- Tested on hardware (RTX 2080, php-vio 2.43.1, 2026-11-10): D3D12, D3D11 and Vulkan give the same numbers; OpenGL (vio)
  has no MRT, draws the forward LDR path and passes too; D3D12 WARP passes. Metal untested. In the test scene the added light 1 px above the floor contact is +1.3 of 255 with
  the depth (+102 depth-tested), mid-beam +183.

**Helper libraries** (`ProcModeShaderRegistry::registerLibrary($name, $vio, $gl = null, $programs = null)`, `ShaderLibraryRegistryTest`).
File-scope GLSL several modes call, emitted once per program at the helpers sentinel, before the modes' own helpers (the same
function in two modes' helpers would be defined twice). Registration order is kept, a name registered again replaces it.
`$programs` limits it like `declareSampler()`. Without a library the assembled source is byte for byte the old one.
No renderer compiles the native-GL family any more: `$gl` and the other `$gl*` parameters of the registry are accepted for
existing registrations only.

**Water building blocks** (`Rendering\Water\WaterShading`, `Terrain\CoastTexture`, `Component\WaterDisturber`,
`System\WaterDisturbanceSystem`; `CoastTextureTest`, `ShaderLibraryRegistryTest`, `WaterDisturbanceSystemTest`). The engine draws no
water; a game's proc-mode snippet calls these functions and decides colours and strengths.
- `WaterShading::register($coast = true, $disturbances = true, $programs = null)` declares the uniforms and registers the library
  `phpolygon_water` (`resources/shaders/source/vio/water/*.glsl`) for the listed programs. Vio family only.
- Coast (one sampler, `u_water_coast`): `waterCoast(xz)` -> (signed distance to the shoreline in m, > 0 at sea; water depth in m;
  coverage), `waterShoreFoam(xz, d, t, look)` (edge line plus bands running shoreward) - the bands carry their grain and break-up with them (sampled at a position moved along the coast normal by the distance the bands travelled, break-up per band index and along-coast position), the edge line pulses with a ~7 s swash offset along the coast; `VioShoreFoamTest`. Tunable: `waterShoreFoamTuned(xz, d, t, look, tune)` with `tune` = (swash period in s, default 7, > 0; grain scale, default 1, 2 = twice as fine; break-up scale along the coast, default 1; edge-line strength, default 1, 0 = no line); band speed and line width stay in `look` (z, x). `waterShoreFoam()` is the defaults (`WATER_SHORE_FOAM_TUNE`), image identical to before. A game whose wave state changes speed or period over time should not feed `t`: `waterShoreFoamPhased(xz, d, look, tune, travelled, swashCycles)` takes the metres the bands have travelled and the swash phase in periods, which the game integrates itself, so nothing jumps when a value changes, `waterShoreWetness(xz, landDistance, t,
  reach, runup, period)` (wet band on land, optional swash). Without a coast set it answers open water 10 km out. The data is a
  `CoastTexture`: one or more `CoastField`s baked to RGBA8 (R distance, G depth, B coverage, row 0 = minimum z), `save()`/`load()`
  (JSON header + zlib), `sample()` decodes on the CPU like the sampler. `CoastField::waterline($ground, $level, ...)` counts only
  terrain above the water level as land: a skirt running on under the water otherwise puts the shore at its outer rim. Hand it to
  the shader with `VioTextureManager::loadRgba()` + `WaterShading::coastCommands()` (sticky).
- Waves (no sampler): `waterFootprint(worldPos)` (m per pixel), `waterLayerFade(scale, footprint)` (1 from 8 px per cycle, 0 at
  4), `waterDetailSlope(xz, t, a, b, footprint)` (two detail layers, skipped once faded: far water is cheaper and does not shimmer),
  `waterCrestFoam(xz, t, amount, footprint)` (whitecaps). Grain noise is wrapped every 256 / 512 m for value-noise precision.
- Disturbances, no render target: `WaterDisturber` (`WAKE` or `RIPPLE`, `active`, `strength`, `fullSpeed`, `spacing`, `interval`) on
  an entity; `WaterDisturbanceSystem($commandList, $wakeLife, $rippleLife, $wakeEffect, $rippleEffect)` keeps each wake's trail (a
  point every `spacing` m, the newest at the hull, a jump over 30 m starts a new trail) and the rings, and uploads 16 trail points
  (`u_water_wake_0..3`, mat4 columns x, z, age, strength; negative strength starts a trail) and 8 rings (`u_water_ripple_0..1`) in
  `render()`. The shader draws `waterWake(xz, look)` (churned lane plus Kelvin arms, foam and slope) and `waterRipples(xz, look)`
  analytically. With effect names it follows reduced motion (`Reduced` slows its clock, `Frozen` stops it, `Off` clears).
  Register after the systems that move the disturbers, before `Renderer3DSystem`.
- **Soft coast edges** (opt-in, `CoastTexture::shapeDepth($metresPerMetre, $softness)` and `featherCoverage($metres)`, after
  `bake()` or `load()`, then `save()`; `CoastTextureShapeDepthTest`). A look that colours by `waterCoast().y` shows whatever
  outline the baked depth has: a seabed made of plates (a square shelf round a round island, depth 0 on it and 30 m just
  outside) gives a straight turquoise edge with a cliff. `shapeDepth(0.35, 24.0)` lifts every water texel to at least
  0.35 m of depth per metre of ROUND shore distance (12 m at 35 m out, so the plate's corners fade with distance, not with
  the square) and blurs the depth over about 24 m, over water texels only (land does not pull the shallows down); distance,
  coverage and land are untouched. The coverage channel is 1 or 0 per texel, so anything scaled by `coast.z` (whitecaps that
  begin far from every shore) switches in one texel along the raster's straight border: `featherCoverage(40.0)` turns that
  into a ramp of about that width. A texture neither is called on is byte for byte what it was. Cost (a 1183 x 908 raster,
  PHP 8.5.12): `shapeDepth` 1.7 s, so run it in the bake step, not at start-up. A game has to re-save its raster (or call
  these after `load()`); a new engine version alone changes no pixel.

**Parameters without new material ids** (`InstanceParamsTest`, `VioInstanceParamsRenderTest`).
- Per material: `ProcModeShaderRegistry::declareMaterialParameter('u_fx_wear', 'float', 0.0)`, values in `Material::$params` by uniform
  name (`withParams()` merges; copies keep them). Uploaded with the material's other uniforms, so a material without a value
  gets the default, never the last material's.
- Per draw or instance: `enableInstanceParams()` gives the fragment stage `v_instance_params`, a flat vec3, in every mesh program. From
  `DrawMesh::$params` (`u_draw_params`) or, for instances, the unused `m[0..2].w` of the matrix: `InstanceParams::matrix()` /
  `write()` for flat buffers. No new vertex layout, works with storage-buffer instances, a batch that changes stays one draw. Every
  vertex stage reading instance matrices clears the three (`mesh3d`, `gbuffer`, `shadow`, `depth`; compiled with
  `PHPOLYGON_INSTANCE_PARAMS`). Such a matrix only works in an instanced draw: a single draw would multiply by it unchanged.
  Grass has its hash in `m[0].w`, its x reads 0. `MeshRenderer::$shaderParams` (not serialized) is the entity's way in, batched
  or not. Vio family only. Without it the shader and the vertex stages are the old ones and a draw pays one bool test.
- **A 4th float per instance** (`InstanceParamsExtraTest`, `VioInstanceExtraRenderTest`): `InstanceParams::withExtra($matrix, $value)` /
  `writeExtra($flat, $i, $value)` put `-$value` into `m[15]` (a plain matrix has w = 1, so `< 0.5` is the marker; layouts without it are
  untouched; a bindless albedo slot, `m[15] > 1.5`, and the extra exclude one another). The fragment stage reads it as `v_instance_extra`
  (flat float, 0 without), e.g. a tint or palette index (integers below 2^24 stay exact); mesh, G-buffer, shadow, depth-view and
  minimap vertex stages put w back to 1, so the instance stays where its matrix puts it in every pass (pixel-identical to a plain
  matrix, tested for colour, G-buffer and shadow) **Paths that do not know the 4th float** (do not give them such matrices):
  tessellation (`TessellationShaderSource` reads the instance attributes unchanged), the skinned / palette draws (`VioSkinnedDraws`
  read their own matrix records; their programs derived from mesh3d / shadow compile the block but never get `u_instance_motion`, so
  no extrapolation), the storage-buffer and mesh-shader instance readers (they feed the mesh3d vertex body, so w is restored there, but
  they are untested with it), and the minimap / depth-view programs (w restored, no extrapolation).
- **Velocity extrapolation** (`InstanceParams::packVelocity($vx, $vz, $range = 8.0)`, `VioRenderer3D::setInstanceMotion($secondsSinceTick,
  $range)`): a simulation that ticks slower than the display (a crowd at 20 Hz) packs a planar velocity into the 4th float (12 bits per
  axis over +-range m/s, an exact float32 integer in 1 .. 2^24; 4 mm/s steps at 8 m/s) and tells the renderer once per frame how long ago
  the tick was; the mesh, G-buffer and shadow vertex stages add `velocity * seconds` to x and z (`u_instance_motion`, set only with
  `enableInstanceParams()`), so all three passes agree - pixel-identical to moving the matrix on the CPU (`InstanceParams::extrapolated()`
  is that mirror). It SHARES the 4th float with a tint: while the frame extrapolates, every instanced draw's 4th float is read as a
  velocity (index 0 and "no 4th float" stay still), so keep tinted batches out of a frame that extrapolates or give them 0. Planar only
  (y is not moved) and no previous-frame correction for the motion vectors: a full 3D velocity or a TAA-exact one needs a wider
  per-instance record (php-vio request: instance stride 80 B with a second vec4 attribute).

**Surface cut** (`ProcModeShaderRegistry::setSurfaceCut()` / `SURFACE_CUT_VARIANT`). `discard` anywhere in a program costs early depth testing for every draw it renders, also where it is never taken: measured on a game city view (RTX 2080, D3D12, 1080p) about 1.3 ms of opaque time. So a hook puts its discards inside `#ifdef PHPOLYGON_SURFACE_CUT`; the base program is compiled without them, and a second program `default@surface_cut` (base + that define, compiled on first use) draws the opaque base draws only in frames where the game set `setSurfaceCut(true)` – e.g. while a dissolve runs. `VioSurfaceHookRenderTest::testDiscardOnlyWhileACutRuns` holds it.

**Surface hook** (`ProcModeShaderRegistry::registerSurfaceGlsl()`, `SurfaceHookRegistryTest`, `VioSurfaceHookRenderTest`). A game's change of
the SURFACE before lighting, for every fragment that reaches the lit path (arms that return early – water, unlit panels – never get there):
the last word on `albedo`, `roughness`, `metallic`, may `discard` (only inside `#ifdef PHPOLYGON_SURFACE_CUT`, see below), and adds self-lit colour through `surfaceEmission` (summed with
`u_emission` into `localAcc`, fogged like it, so `applyPostColor` stays affine). Helpers land after the proc_mode helpers
(`// PHPOLYGON:SURFACE_HELPERS`), the call after snow (`// PHPOLYGON:SURFACE`), in both mesh3d.frag copies and every program; '' as GL call
leaves the native-GL program alone (needed for hooks that read `v_instance_params`). Without a hook both sentinels vanish and the frame is
the old one byte for byte. `Rendering\SurfaceEffects::glsl()` is a library of building blocks for it (prefix `sfx_`, no uniform, no varying,
sine-free hash): 3D value noise, dissolve with edge glow, ring front and "behind the front", scan build-up with scanline, antialiased
world-space wire grid (needs derivatives: per-primitive uniform control flow, before any discard), blocky glitch, saturation, weathering by
amount, distance to a segment, travelling pulse bands. The shadow pass knows nothing of the hook: a surface cut away by it still casts its
shadow, so a game hides the caster (`MeshRenderer::$castShadows`) while it matters.

**Effect register** (`Rendering\Effects\EffectRegistry`, `EffectRegistryTest`). Plain data, nothing here touches a frame. A game registers one
`EffectDefinition` per effect: name (that of its pass or variant), lowest `EffectTier`, `EffectCost` (measured GPU ms with adapter, backend,
resolution, date; null until measured), `EffectFallback` for `ShaderQuality::Unlit` and for the GL family (read by no renderer), `ReducedMotion`,
`FlashClass`. `assertComplete()` in a game's test fails for a fullscreen pass, shader variant or 2D effect without an entry, `budget($tier)` sums
what is measured and names what is not, `flashing()` lists what has to go through the flash limit. The engine registers only the entries of
its own accessibility options (`Accessibility\AccessibilityEffects`, names `a11y_*`, at `Engine` start-up; a game entry of the same name wins).
`setReducedMotion($on, $motionScale)` and `setFlashLimit($on)` hold the player's choice; `GraphicsSettingsManager` sets both from
`AccessibilitySettings` whenever it applies settings (call them directly only without a manager). `effectTime($entry, $time)` is the `u_time`
an effect sees: 0 under the flash limit for `FlashClass::Flashing`, 0 under reduced motion for `Frozen` / `Off` (a 3D effect cannot be taken
out), `$time * $motionScale` for `Reduced`, the engine time otherwise and for a name without an entry. 2D effects (held at 0, `u_motion`),
every fullscreen pass (by pass name) and every shader variant (by variant name, `u_time` and `u_time_prev`) follow it; the base mesh program has
no name and keeps the engine time, so water, plants and every look left in it run on. On D3D12 (WARP, php-vio 2.40.3) a mesh-shader snippet
read `u_time` as 0 in the fragment stage (declared in both stages, see "Snippet uniforms"); the gate is therefore tested on vertex animation.

**Accessibility options** (`Rendering\Accessibility\AccessibilitySettings` in `GraphicsSettings::$accessibility`, `PostProcess\VioAccessibilityPass`,
`a11y_apply|a11y_reduce|a11y_state.frag.glsl`; `AccessibilitySettingsTest`, `ComfortMotionTest`, `VioAccessibilityPassTest`). A value object of
its own, saved under `accessibility` only when it differs from the defaults, never touched by presets, the auto tuner or the adaptive
controller. Every default is off: then no pass, target or compile exists, and frames are byte for byte those of v0.95.0 (6 settings x 3
frames, D3D12 WARP and RTX 2080, Vulkan RTX 2080, Metal Apple M5 php-vio 2.40.0, 2026-11-02).
```php
$engine->graphics->update(fn (GraphicsSettings $s) => $s->with(accessibility: $s->accessibility->with(
    colorVision: ColorVisionMode::Deuteranopia, flashLimit: true, comfortVignette: 0.6)));
$list->add(SetFocusRegion::aroundBox($min, $max, $view, $projection)); // a terminal; SetFocusRegion::clear() ends it
$list->add(new SetComfortVignette(0.5));                               // a lift, swimming; 0 hands it back to the camera
```
- One fullscreen draw over the finished image, after the Final-stage passes, before the HDR10 encoding and the UI (the pass does not
  touch the UI; colour vision reaches it on the CPU, see the next point).
- **Colour vision in the UI** (`Accessibility\ColorVisionFilter`, `VioRenderer2DColorVisionTest`, `ColorVisionFilterTest`): `VioRenderer2D`
  takes the option from `applyEffectSettings()` (the settings manager calls it) and corrects every draw colour - rects, outlines,
  circles, lines, arcs, text, the clear - with the same model (decode, `ColorVision::correct()`, or `simulate()` for the developer
  view, encode; alpha kept), cached per packed colour. `ScaledRenderer2D` hands colours on unchanged, so it is corrected too.
  Sprites and 2D effect output are not: correcting texels would take a pass per sprite. `setColorVisionScope(false)` leaves the UI
  to a game that corrects it itself, a closure `fn (Color $c): bool` narrows it (only the state colours); `colorVisionFilter()` is the
  filter for colours that leave the renderer (effect parameters, markers). Off: one null test per draw, frames byte for byte those
  of v0.96.1. The GD and Null renderers have none. Status red / green as a deuteranope sees them: dE76 5.9 -> 53.2 (WARP). Order: night boost, contrast (encoded), saturation, colour vision,
  focus dim, comfort vignette, flash gain (linear). `renderToImage()` runs none.
  `accessibilityAvailable()` for a settings screen. GPU mark `post.a11y` (it also holds the present draw before it), CPU section
  `render3d.post.a11y`.
- `colorVision` (+ `colorVisionStrength`, `colorVisionSimulate` = developer view): Machado 2009 simulation, correction by error
  redistribution (Fidaner 2005); `ColorVision` holds the same model on the CPU. Status red / green (encoded 0.85/0.2/0.2, 0.2/0.65/0.2)
  as a deuteranope sees them: dE76 6.0 uncorrected, 53.5 corrected on the GPU (WARP and Metal).
- `contrast` 0..1: steeper curve around mid grey plus dark Sobel outlines on luminance edges. `worldSaturation` 1..0, luminance kept.
- `flashLimit`: the mean relative luminance of the image may change by at most `VioAccessibilityPass::FLASH_RATE` = 0.3 per second.
  WCAG 2.3.1 counts a general flash as a pair of opposing changes of at least 0.1 and allows three per second (0.6 per second); half of
  that keeps a full-screen flash at 1.5 per second at most, a cut from black to white takes 3.3 s. 4x4 reductions to one texel, a
  one-texel FP16 state carries the shown luminance, the image is scaled by the gain (at most 4x, so a cut to black still darkens at once).
  It works on the mean of the whole frame: a flash on a small part of the screen is limited only by its share of the mean (the time hold of
  `Flashing` effects is the second layer). Pinned clocks (screenshots), gaps over 0.25 s and the first frame start afresh.
- `nightBoost` 0..1: gamma below 1 on the encoded image, weighted by the frame's mean linear luminance (full below 0.02, none above
  0.12; design values). `comfortVignette` 0..1: `ComfortMotion` closes the edges from 30 to 120 degrees per second of turning or 3 to
  10 units per second of motion, rises in 0.1 s, fades in 0.4 s (design values), plus the game's `SetComfortVignette` floor; the pass runs
  every frame while the option is above 0. `focusDim` 0..1 outside `SetFocusRegion` (screen fractions, origin top left, sticky); without
  a region it runs no pass, and a region set in a frame that had no offscreen target shows from the next frame. `reducedMotion` /
  `motionScale`: see the effect register above, no pass of its own.
- Costs (GPU frame with against without, median of 5 x 300 frames, RTX 2080, php-vio 2.40.3, 1920x1080, 201 draws, FXAA + bloom, GPU otherwise idle, 2026-11-03), D3D12 / Vulkan in ms: colour vision 0.092 / 0.076, saturation 0.084 / 0.084, contrast 0.113 / 0.104, flash limit 0.114 / 0.136, night boost 0.119 / 0.141, comfort vignette 0.086 / 0.081, focus dim 0.086 / 0.078, reduced motion 0.001 / 0.003, all at once 0.155 / 0.177. The D3D12 values are the `EffectCost` entries of `AccessibilityEffects`.

### Shaders
- Authoring language: **GLSL** (human- and AI-readable plaintext)
- Runtime: php-vio takes the GLSL of `resources/shaders/source/vio/` and transpiles it per backend (SPIR-V, HLSL,
  MSL); `resources/shaders/compiled/` holds SPIR-V of compute samples
- Claude Code writes GLSL. Never write SPIR-V by hand.
- Shader naming: `name.vert.glsl` / `name.frag.glsl` → `name.vert.spv` / `name.frag.spv`

### 3D Math
The following value objects exist or must be added before any 3D rendering work:

| Class | Status | Purpose |
|---|---|---|
| `Vec2` | Done | 2D vector |
| `Vec3` | Done | 3D vector, cross/dot product |
| `Vec4` | Needed | Homogeneous coordinates, RGBA |
| `Mat3` | Done | 2D transforms |
| `Mat4` | **Needed** | 3D transforms, MVP matrix |
| `Quaternion` | **Needed** | 3D rotation without Gimbal Lock |
| `Rect` | Done | 2D axis-aligned rectangle |

`Mat4` and `Quaternion` are pure PHP value objects — no GPU dependency. They must
be implemented and fully tested before any 3D backend work begins.

### 3D Components
Components follow the same ECS discipline as 2D. 3D-specific components:

| Component | Purpose |
|---|---|
| `Transform3D` | `position: Vec3`, `rotation: Quaternion`, `scale: Vec3`, world/local matrix |
| `Camera3DComponent` | `fov: float`, `near: float`, `far: float`, projection type |
| `MeshRenderer` | `meshId: string`, `materialId: string`, `castShadows: bool` |
| `DirectionalLight` | `direction: Vec3`, `color: Color`, `intensity: float` |
| `PointLight` | `color: Color`, `intensity: float`, `radius: float`, `castsShadow`, `shadowPriority`, `shadowResolution` (see "Shadowed point lights") |
| `CharacterController3D` | Capsule collision, gravity, slope detection, `stepHeight` (on every collider, see "Character collision"); `groundEntityId` names what it stands on (see "Physics queries") |
| `Outline` | `enabled`, `color`, `widthPx`, `includeChildren` — outline this entity's mesh (and its children's) |
| `RollerShutter` / `GateActivator` | Curtain of a roller shutter gate / a body such gates notice (see "Roller shutter gates") |
| `SurfaceText` | Text fixed on a surface in world space, by literal or translation key (see "Text on surfaces") |
| `LightCone` | Visible beam of the `SpotLight` on the same entity: `density`, `length`, `edgeSoftness`, `axisFade`, `maxDistance`, `enabled` (see "Light cones") |

`Transform3D` replaces `Transform2D` in 3D scenes. Never mix 2D and 3D transform
components on the same entity.

### 3D Systems

| System | Purpose |
|---|---|
| `Renderer3DSystem` | Collects `MeshRenderer` + `Transform3D`, builds `RenderCommandList`, flushes |
| `RollerShutterSystem` | Opens and closes `RollerShutter` gates, curtain mesh and collider follow; after whatever moves bodies, BEFORE `Physics3DSystem` |
| `SkinnedMeshRendererSystem` | Emits `DrawSkinnedMesh` for `SkinnedMeshRenderer` figures (palettes, culling, LODs); before `Renderer3DSystem` |

`Renderer3DSystem` culling and selection (`Renderer3DSystemCullingTest`): the camera position is the
inverse view of the queued `SetCamera`; frustum radii use the world-matrix scale (parents included).
Frustum membership for every `MeshRenderer`+`Transform3D` entity comes from
`VisibilityService::visibleEntities()` (see "VisibilityService / SpatialIndex" below), not a local bin
cull - a separate screen-size LOD drop still runs locally in the draw loop (`$lodNearDistance`/
`$minScreenRatio`, the mesh's own bounding sphere via `MeshBounds`). `MeshRenderer::$castShadows`
travels as `DrawMesh::$castShadows` into the shadow pass. Point and spot lights whose influence sphere
misses the frustum take no slot; the rest rank by the camera's distance to the sphere (0 inside), then
to the centre, capped at `MAX_POINT_LIGHTS` / `MAX_SPOT_LIGHTS` - their own frustum planes
(`Renderer3DSystem::activeSetCamera()`), independent of VisibilityService.

Static instanced batches (`DrawMeshInstanced::$isStatic`) are cached by `VioRenderer3D` under
`$staticKey` (or mesh + shader + material). A Mat4 batch is re-uploaded when its count or first/last
matrix change (the same first/last Mat4 OBJECTS skip the fingerprint - Mat4 is immutable); a flat
batch (`DrawMeshInstanced::flat()`) is compared whole, so re-sending the same float array costs
nothing and any changed instance is re-uploaded. Pass a distinct `staticKey` per batch that shares
mesh and material, and call `VioRenderer3D::invalidateStaticInstances()` for subtler edits of a Mat4
batch or on scene unload. `collectRayTracedScene()` follows the same whole-array convention for its
own rebuild signature: a keyed static flat batch that keeps its `staticKey` and instance count but
swaps its mesh, material or matrices (a construction-state reveal replacing N "ruin" instances with N
"finished" ones under one key) gets a new generation number, folded into the signature that decides
whether `vio_acceleration_structure_update()` runs - `staticKey . count($flat)` alone could not tell
the two apart and left the structure on the old geometry indefinitely, not just one frame behind.
Each instanced command is packed once per `render()` - the shadow,
G-buffer and colour passes reuse it. A keyed static flat batch re-sent with the very same float array
is answered from `VioRenderer3D::$staticFlatHits` before the per-frame cache (no compare, no weak
reference). The opaque pass orders draws with `OpaqueDrawOrder` (the former `(material, mesh, moved)`
comparator order, sorted on string keys in C) and keeps `u_use_instancing`, `u_has_albedo_texture`
and the mesh AABB (read only by cloth sway, so uploaded for cloth materials only) sticky like the
material uniforms - reset at every pipeline bind. The shadow pass sets `u_use_instancing` once per
cascade.

`MeshRenderer::$batchable` merges, after culling, what is left of one mesh + material + shadow flag
into one `DrawMeshInstanced` (`Renderer3DSystemBatchingTest`); a batch of one stays a `DrawMesh`. For
repeating meshes: transparent
materials stay single (sorting; merging their runs after the sort is `Renderer3DSystem::$batchTransparentRuns`),
and so does `excludeFromGbuffer`.

**Movers** (`Renderer3DSystemMoverBatchingTest`): an entity that moved keeps its own draw (its motion vector),
unless the renderer answers `writesMotionVectors()` with false. Then the movers of one mesh + material + shadow
flag share an instanced draw of their own, apart from the resting one. They stay single without that method,
while any `rayTraced*` setting is on (the ray-traced scene collects single draws, not these batches), and with a
displacing or dappled material. The auto-batches carry a measured sphere (`BatchBounds`) so lamps and cascades
can skip them; they are unbounded for an unknown mesh, a displacing material
(`BatchBounds::materialDisplacesVertices()`), a shader override, and with `ShadowCascades::$minCasterTexels`
set (a bounded batch would be sieved by size, single draws are not). The settings reach the system through
`applyGraphicsSettings()`. `PHPOLYGON_PERF_MOVER_BATCH=0`: movers single, auto-batches unbounded.

Instanced batches are culled automatically, not only per-entity: `InstancedBatchCuller` (owned by
`VioRenderer3D`) derives a world-space bounding sphere for every batch whose matrices live on the CPU
- largest instance-matrix axis scale x the mesh's own radius around its origin (`BatchBounds`, the
same conservative measure `GpuInstanceCuller`'s compute shader uses, hardened for sheared matrices) -
and drops a batch whose sphere lies fully outside the camera frustum before `resolveInstanceData*()`,
any buffer upload or pipeline/state binding runs for it. Nobody has to pass a bound: a caller only
does so for a storage-buffer/indirect batch (its matrices never reach PHP, so without one it is never
culled), for a cheaper bound it already knows, or `BatchBounds::unbounded()` to pin a batch that must
never drop. Static batches (`$isStatic`/`$staticKey`) cache their
derived sphere alongside the cached instance buffer - one test per frame once it exists, re-derived
only when the batch's fingerprint changes. Non-static batches are derived per frame up to
`InstancedBatchCuller::DYNAMIC_DERIVE_MAX` instances; larger ones without an explicit bound are never
culled (walking their matrices every frame would cost what the cull saves). A material whose vertex
stage can move a vertex out of the mesh's own extent (cloth, foliage wind, grass, body wave, breathing,
fur, tessellation, VAT, ocean/water animation, a custom shader) is never culled from a derived bound -
only an explicit one is trusted then.

The shadow pass tests a batch against the caster volume it could reach instead of the camera: the
sun's largest-cascade light prism (`sunCasterVolume()`, no near/far plane - a tall caster toward the
sun always stays in) for the directional casters, the union of the local lights' range spheres
(`localShadowLightSpheres()`) for spot/point casters - never the camera frustum, so an off-screen
caster still shadows what is in view. `PHPOLYGON_NO_CULL=1` disables every batch test (the same switch
`Renderer3DSystem`'s per-entity cull, `ParticleSystem`'s off-screen pause and `LightConeSystem`'s own
frustum test already use); `PHPOLYGON_DRAW_DEBUG=1` logs batches/drawn/culled/shadow-culled/
bounds-derived to STDERR every 60 frames. `VioRenderer3D::instancedBatchCullStats()` returns the same
counters for tests and tooling.

Not covered by this pass (left for a later plan, not built here): the planar-reflection pass draws
every batch into its mirrored view regardless of position (`renderPlanarReflectionPass()`), the
minimap redraws the whole command list against its own ortho view every refresh
(`renderMinimapIfDue()`), and the ray-traced-scene collector rebuilds its instance list from every
static caster every frame regardless of range (`collectRayTracedScene()`). Light cones are already
culled one layer up, before they reach the renderer (`LightConeSystem::cones()` tests each cone's own
bounding sphere against the camera frustum and caps at `MAX_CONES` nearest).

`Renderer3DSystem` iterates `VisibilityService::visibleEntities()` - grid-cell order, not the
`query(MeshRenderer, Transform3D)` pool order it used before Phase 2 of the visibility plan - and reads
the `MeshRenderer`/`Transform3D` component pools directly by id for each: cheaper than the query's
generator/Entity-wrapper overhead once a scene holds thousands of hidden renderers (parts drawn through
an instanced batch). `Transform3DSystem` skips dormant entities - dormant roots and dormant children
with their subtrees; a dormant child whose ancestor moved while it slept is recomputed on its first
awake tick (its world matrix may be stale while it sleeps). `World::setEntityDormant()` fires no
attach/detach event, so `VisibilityService` cannot exclude a dormant entity from its SpatialIndex
incrementally - `visibleEntities()`/`isVisible()` filter it at READ time via `World::isDormant()`
instead.

`Transform3DSystem` does NOT walk the whole `Transform3D` pool every tick (Phase 1 of the
visibility/activity-tier plan, `feat/transform-active-set` branch off v0.103.0, 2026-11-11):
`position`/`rotation`/`scale`/`parentEntityId` are
PHP 8.4+ hooked properties that mark their entity dirty in a small `TransformDirtyQueue` instead of
the system discovering changes by comparing floats on every entity every tick. Each tick processes
only the drained dirty queue, entities woken from dormancy, and a 1/32 round-robin sample of the
"resting" (untouched) set - the safety net that catches in-place `Vec3`/`Quaternion` writes, which
never run a hook (`$t->position->x = …` - call `Transform3D::touch()` right after one, or accept up to
N ticks of detection latency (N = the safety-net divisor, default 32) before the safety net catches it and the entity is reprocessed every
tick from then on; one dev-log line per entity, `PHPOLYGON_DEV_WARNINGS=0` silences it). A resting
entity's `worldMatrix` instance never changes - the identity trick other code relies on (see
`Renderer3DSystem`'s `$entityBinMatrix`/`prevModelMatrix` above) still holds.

The divisor N is configurable: `new Transform3DSystem(128)` or `setSafetyNetDivisor(128)` (must be >= 1; read back with
`safetyNetDivisor()`; `Transform3DSystem::DEFAULT_SAFETY_NET_DIVISOR` = 32, the default, so behaviour is unchanged unless
a game opts in; `Transform3DSystemSafetyNetDivisorTest`). Per-tick scan cost is proportional to 1/N: a game that calls
`touch()` after every in-place write should raise it to 128 (headless, 30,000 resting entities, PHP 8.5.12, 2026-12-23,
alternating runs: 1.2-3.1 ms -> 0.3-0.5 ms per tick; noisy, an estimate of the order, not a benchmark). The catch warning
and its "up to N ticks late" text name the configured value.

Dormant entities are not sampled (`Transform3DSystemDormantSamplingTest`): a sleeper the safety net meets is
parked; after `World::dormancyVersion()` changes it rejoins and is compared at once. The parked set is scanned
at most every 8 ticks. `PHPOLYGON_PERF_DORMANT_SAMPLING=0` keeps sleepers in the sampled set.

The stale-dormant set (a sleeper that was written to, or whose ancestor moved, while asleep - one entry per such entity,
tens of thousands in a streamed world) is looked at again only when `World::dormancyVersion()` changed (an entity can leave the
set only by waking), not every tick (`Transform3DSystemStaleScanTest`). Walking it every tick was nearly all of the 11.3 ms a frame
the system cost in a streamed island scene (measured 2026-12-18, RTX 2080 / D3D12, phase timers inside update()); with it gone the
system needs 0.3 ms there (`benchmarks/transform-dormant-stale.php`: 30,000 entities, 20,000 sleepers, 100 movers: 2.97 -> 0.59 ms
per tick, median of 3 runs). `Transform3DSystem::tickStats()` / `tickTotals()` / `resetTickTotals()` expose what a tick did
(`hooked` drained from the dirty queue, `sampled`/`caught` by the safety net, `woken`, `stale`/`staleScanned`, `roots`,
`visited` by the hierarchy walk, `rebuilt` matrices) - the first thing to read when the system looks expensive.

New API: `World::observe(class, onAttach, onDetach)` for incremental per-component-class indexes
(fires from `attachComponent()`/`detachComponent()` AND from `destroyEntity()`'s/`clear()`'s own
teardown, so an observer never misses a component leaving); `Transform3DSystem::movedThisTick():
list<int>` - entity ids whose world matrix was rebuilt the LAST `update()` call only (reset every tick,
`Transform3DSystemTest::testMovedThisTickContent`); `Transform3DSystem::drainMovedSinceLastDrain():
list<int>` - the same ids ACCUMULATED across possibly several fixed-timestep `update()` calls per
rendered frame (`GameLoop::runPipelined()` can run more than one before the next render) and cleared
only by its own call - what `VisibilityService` actually drains, once per `beginFrame()`
(`testDrainMovedSinceLastDrainAccumulatesAcrossTicks`).

### VisibilityService / SpatialIndex (Phase 2 of the visibility/activity-tier plan, 2026-11-11)

`PHPolygon\Visibility\VisibilityService`, resolved per `World` via `VisibilityService::forWorld($world)`
(one instance per `World` - a static `WeakMap<World, VisibilityService>`, so both `$engine->visibility`
and `Renderer3DSystem` - which many tests construct standalone, without an Engine - resolve the SAME
instance for a given World with no required constructor wiring on either side) replaces
`Renderer3DSystem`'s former 256 m bin cull (rebuilt every 30 frames) and its full `MeshRenderer` pool
scan.

Holds a `PHPolygon\Visibility\SpatialIndex`: an XZ grid, 32 m cells (`SpatialIndex::CELL_SIZE`), flat
per-cell handle sets - no periodic rebuild, maintained only by `register()`/`update()`/`remove()` calls
driven from events:
- `World::observe()` on `Transform3D` and `MeshRenderer` attach/detach (either order) registers/removes
  the entry for a MeshRenderer+Transform3D pair;
- `MeshRenderer`'s `$visible`/`$meshId` PHP 8.4 hooked properties mark a `MeshRendererChangeQueue`
  (mirrors `Transform3D`'s `TransformDirtyQueue`/hooks exactly) - `$visible = false` removes the entry,
  back to `true` re-adds it, a `$meshId` change re-derives the bounding sphere;
- `Transform3DSystem::drainMovedSinceLastDrain()`, if a `Transform3DSystem` is registered on the World
  (found via `World::getSystems()`, no required wiring) - a moved entry gets a fresh sphere the same
  frame it moves, not after a rebuild delay.

`beginFrame($view, $projection)` (called from `Renderer3DSystem::renderCommands()`, inside the
`render3d.build_commands` profiler span, under its own nested `render3d.visibility`) classifies every
occupied cell against the frustum into OUTSIDE / INSIDE / INTERSECTED (`SpatialIndex::classify()`, the
Lengyel AABB-vs-plane test per cell, inflated by the cell's largest member radius and real Y range so a
large object - e.g. a kilometre-wide water plane - registered near one cell's centre does not make the
whole cell look only 32 m wide): INSIDE cells contribute every member without a further test,
INTERSECTED cells run the exact sphere test per member. A mesh id not yet in `MeshRegistry`
(`MeshBounds::worldSphere()` returns null) registers as `unbounded` - excluded from every cell's bounds
and never culled, upgraded once its `meshId` changes to a known one. `null` for $view/$projection (no
active camera) or `PHPOLYGON_NO_CULL=1` disables classification - every registered, non-dormant entry is
visible, the same diagnostic switch `Renderer3DSystem`'s own light culling already honoured.

API: `visibleEntities()` (what `Renderer3DSystem` iterates - dormant entities excluded at read time, see
above), `isVisible(handle)`, `sees(center, radius, ?maxDistance)` and `testSphere(x, y, z, radius)` (ad
hoc queries against the current frame's camera, independent of the index), `frame(): ?ViewVolume` (the
raw view/projection/planes/eye, for a future consumer that needs them directly), `tierAt(x, z): bool` (a
stub ahead of Phase 4's real `ActivityTier` enum - just "is this cell's classification OUTSIDE or not"),
and direct `register()`/`update()`/`remove()` on `index()` for a producer that isn't `World`-driven
(reserved for Phase 3's batches/emitters/lights - entries already carry `kind`/`owner`/`castsShadow`/
`alwaysVisible` so that phase does not reshape them again).

### Phase 3 of the visibility plan (2026-11-11): one cull spot, shadow casters, fog cap

`VisibilityService::beginFrameFrom(World $world, RenderCommandList $commands)` derives `beginFrame()`'s
inputs itself - the most recent `SetCamera`/`SetFog` and the first lit `DirectionalLight` (one sun drives
shadows, the same assumption `VioRenderer3D`'s own shadow pass makes) - and is the entry point every
render-phase system now calls first: `Camera3DSystem` (right after it pushes `SetCamera`, since it is the
conventional first render-phase system), `GrassSystem`, `FoliageInstanceSystem`, `ParticleSystem` and
`Renderer3DSystem`. `LightConeSystem::cones(World, SetCamera)` stays a public static entry point several
tests and a benchmark call directly with their own camera, so it calls `beginFrame()` with that camera's
matrices itself rather than deriving from a command list. Registration order no longer matters:
`beginFrame()` memoizes on its own inputs (camera matrices BY INSTANCE IDENTITY - the engine's existing
convention, see `Transform3DSystem`'s worldMatrix identity trick - plus fog-far, light direction and
`SpatialIndex::version()`, a counter bumped on every `register()`/`remove()`), so the FIRST caller each
frame does the real classification and every later caller with the same inputs is a no-op
(`VisibilityService::memoStats()`: `viewHits`/`viewMisses`/`casterHits`/`casterMisses`). A caller that knows only
the camera calls `beginFrameForView()` (`LightConeSystem::cones()` does): for the camera the memo already holds it keeps the
frame's fog cap and sun, so it is a hit instead of a classification without fog that the next full caller had to undo
(measured 2026-12-18 in a streamed island scene: 3 real classifications per frame at ~4.7 ms each, now 1;
`VisibilityOncePerFrameTest`). The six systems
the plan's "Ist-Zustand" named as each computing its own frustum (`Renderer3DSystem`, `ParticleSystem`,
`LightConeSystem`, `FoliageInstanceSystem`, `GrassSystem`, `Motion/MotionView.php`) now all go through
`VisibilityService::testSphere()`/`sees()` instead - `MotionView` holds a `PHPolygon\Rendering\ViewVolume`
(the same value object `frame()` returns) rather than a raw planes array, but deliberately does NOT read a
live `VisibilityService`: its whole purpose is staying frozen at the PREVIOUS frame's camera, including
through a frame where `capture()` sees no `SetCamera` at all - a live service would answer null then and
wrongly unfreeze everything (see `MotionViewTest`).

**Cost of the classification, measured 2026-12-22** with the frame timeline (`PerfProfiler::startTimeline()`,
sections `visibility.sync`, `visibility.classify_view` (`view.planes` / `view.cells` / `view.inside` /
`view.intersected`), `visibility.classify_casters`), CodeCity scene, RTX 2080, D3D12, median of 3 interleaved
A/B runs per viewpoint, per frame: `visibility.begin_frame` 2.13 -> 1.30 ms (yard) and 1.83 -> 1.14 ms (harbour);
`sync` 0.63 -> 0.21 / 0.20, `classify_view` 0.83 -> 0.62 / 0.67 -> 0.54, `classify_casters` 0.61 -> 0.42 / 0.47 -> 0.36.
Three changes, none changes a result:
- A removal or a shrinking move only marks its cell; the cell's bounds are recomputed once when next read
  (`SpatialIndexRemoveCostTest`). Rebuilding after every removal was quadratic: 70,000 renderers handed over to
  instancing in one frame cost 2.7 s.
- `SpatialIndex::register()` of an entry that did not change returns without touching the index (no version bump,
  so no memo is dropped); a move within one cell updates the entry in place and rescans the cell for its bounds
  only when the old entry defined them (`moveWithinCell()`); the handle still goes to the end of its cell. In the
  yard scene per frame 8.5 of ~22 re-registrations carried an identical sphere and 14 moved within their cell
  (`SpatialIndexReregisterTest`: equal to an index built from scratch, bounds included).
- `classifyView()` / `classifyCasters()` run the sphere, fog and caster tests inline over `cellMembers()` /
  `entryMap()` instead of three method calls per handle; an inside cell with no handle beyond the fog distance
  is added whole, one wholly beyond it is skipped (`fogModeOfCell()`, with a margin: a handle at the border is
  tested itself); `classify()` caches the padded box of each cell until its bounds change. With an occluder set the
  old per-handle path stays (`classifyCellsWithOcclusion()`). `VisibilityServiceClassifyOracleTest` checks the
  visible and shadow-only sets against a brute-force test of every entity, with fog, dormancy, minimum radius and
  moving entities.
- Not parallel on purpose: the scene has 2653 index entries in 272 cells (30 cut by the frustum with 680 members,
  3 inside), every remaining part is 0.2-0.4 ms, a worker job costs 0.13 ms round trip (`AsyncJobPool`, documented
  above) plus packing and copying the entries, and the result would arrive a frame late for a camera that has
  already turned (a margin would have to be culled in, which costs what is saved). `sync` reads the `World` and
  `Transform3DSystem`, which a worker cannot.

**Resting systems (2026-12-23, branch `perf/resting-systems`).** A render or update system that did its full work every
frame although nothing it reads changed now rests, with a cheap signature and an A/B switch; the frame on which an input
changes does what it did before (each one has an oracle test that runs a seeded sequence through a resting and an
always-run instance and compares everything they emit or write). All of these rest only on a BIT-IDENTICAL input: a
camera that looks around, or a figure that walks, does not rest. Headless microbenchmarks (a script outside the repo:
median of 7 interleaved runs, rest on / off, per frame; php 8.5, no GPU):
- `Camera3DSystem` keeps the previous frame's view and projection `Mat4` while the new ones have the same 16 values
  (`Mat4::equals()`); the visibility memo compares matrices by instance identity, so a still camera used to
  reclassify the whole scene every frame. 3000 static meshes, `Transform3DSystem` + `update()` + `render()`: 0.159 /
  0.691 ms. The memo still misses on every change of `SpatialIndex::version()` (an entity that moves, appears or hides):
  with 14 movers the same scene costs 0.679 / 0.680 ms, with 200 movers 2.759 / 2.521 ms (no gain, within noise). So a
  scene with moving entities gains nothing from this; classifying only the entries that changed would be the next step.
  Because the memo now lives across frames, `VisibilityService` also keys the shadow-caster pass on
  `World::dormancyVersion()` (a woken caster used to stay missing until something else moved), invalidates in
  `setMinShadowCasterRadius()` / `setOcclusionSource()`, and `allowsStillMatrices()` is false while an occluder is set (its
  verdict can change under a still camera), so the camera then builds new matrices every frame as before.
  `PHPOLYGON_CAMERA_REST=0` builds new matrices every frame. `Camera3DSystemRestTest`, `VisibilityServiceDormancyMemoTest`.
- `FoliageInstanceSystem`: a component whose `SetCamera` view and projection instances, settings (`version`, the five
  distances, `castShadows`, `glow`, `cullMargin`, `rebuildDistance`, `cellSize`, `frustumCulling`) and cull state equal
  last frame's re-sends its stored batches without testing a cell or building a signature; the eye is inverted once per
  view instance. `lastRestCount` counts them; `$rest = false` switches it off. 4 x 1500 plants, still camera: 0.019 /
  1.596 ms. Needs the still-camera instances above: while the camera moves it does what it did before.
  `FoliageInstanceSystemRestTest`.
- `ParticleSystem`: an emitter with rate 0 and less than one particle owed no longer reads its world position or tests
  `activeDistance` in `update()` (`spawnRows()` returned nothing for it); the camera eye is inverted once per view
  instance. GPU tier on a SOFTWARE adapter (d3d12, "Microsoft Basic Render Driver", headless, one `update()` + one
  `render()` per frame without a frame begin/end; a real GPU differs), before / after: 40 idle emitters `update()` 0.085 /
  0.053 ms, 120 idle 0.247 / 0.152 ms; `render()` is unchanged (0.18 ms for 40 idle, 0.50 ms for 120). Eight live GPU
  emitters cost 2.3 ms in `render()` (about 0.29 ms each there: two compute dispatches and the spawn inject), unchanged: a
  frame with live emitters is paid for by the live emitters. Not skipped on purpose: an idle GPU emitter's `render()` work,
  because the off-screen pause, the ledger clock and its `paused` flag depend on every frame. `ParticleSystemRestTest`
  (checksum recorded with the code before the change).
- `HumanoidWalkSystem`: a figure that stands where `stand()` last put it (root position and rotation equal; not moving,
  settling, hauling or just released; a floor sample for both feet) skips the whole step: no floor probes, no part
  writes, no dirty marks. `FigureFooting::$rest` holds the record; `$rest = false` switches it off. 150 standing figures:
  0.263 / 1.983 ms. The contact-shadow part is owned by this system (a foreign write to it is no longer undone every
  frame). A game that moves a standing figure's root every tick (a path that rewrites its height) does not rest.
  `HumanoidWalkSystemRestTest` (includes a floor that streams in under one foot).
- `SignalMotionSystem`: a free-running `SignalSpin` that is off, fully ramped down, seated and in range returns before the
  view test and the ramp step. 200 stopped spins: 0.151 / 0.312 ms. `SignalMotionSystemRestTest`. Tracks are not
  rested: their `frozen` flag, spawn pulses and `fullChannel` are written every step.
Not changed on purpose: `Transform3DSystem` (already queue-driven; its cost is the movers), `RouteFollowerSystem` /
`StagedSceneSystem` (real motion), the visibility classification itself.
Shadow casters: `shadowOnlyEntities()` - entities outside `visibleEntities()` (dormant excluded, same as
the visible set) that still cast a shadow. Classified the same way as the camera - `SpatialIndex::classify()`
against four side planes of a prism along the sun's direction, no near/far ("a tall caster toward the sun
always stays in"), from `PHPolygon\Rendering\SunCasterVolume::planes()` (an extraction of
`VioRenderer3D`'s private `computeLightProjView()`/`sunCasterVolume()` - texel-snapped centre, headroom
backoff, the `abs(dy) > 0.999` up-vector switch near the poles - `VioRenderer3D::sunCasterVolume()` now
delegates here with its own `CASCADE_ORTHO_SIZES`/`SHADOW_MAP_RESOLUTION`; `SunCasterVolumeTest` hand-
derives the expected planes independently to guard the extraction). `setMinShadowCasterRadius()` sieves
casters below a world-metre threshold - an absolute-size approximation of the plan's "Texel-Schwelle für
kleine Werfer" (a true projected-texel measure needs the renderer's actual cascade size/resolution, which
this engine-level service does not own); 0.0 (default) never sieves - a game with its own sourced
threshold (code-rescue's `InstancedSendPolicy::SHADOW_MIN_HEIGHT`) sets it, the engine guesses nothing.
`Renderer3DSystem` emits every `shadowOnlyEntities()` id as an extra `DrawMesh(shadowOnly: true)` - always
single, unbatched draws (never merged into `$batches`, so a shadow-only instance can never end up inside a
visible batch's `DrawMeshInstanced`, which has no flag of its own), not tracked in `$lastDrawnMatrix` (the
shadow pass reads only `modelMatrix`, never `prevModelMatrix`). `VioRenderer3D::withoutShadowOnlyDraws()`
drops them from `$viewCommands` (the list "the camera's passes" - G-buffer, prepass, opaque, meshlets,
transparent - draw) right after the existing `InstancedBatchCuller::visible()` filter; `collectShadowDraws()`
(the shadow pass) needs no change at all - it already reads the full, unfiltered `$commands`, which is
why an off-screen caster never got a shadow before: it simply never got any `DrawMesh` command at all, not
because the shadow pass filtered it out. Minimap, planar reflection and the ray-traced scene collector
read the full list too and are correctly unaffected: a shadow-only draw may legitimately be visible from
THEIR viewpoint even though it is not from the main camera's (`Renderer3DSystemShadowOnlyTest`).

Fog cap: `beginFrame()`'s `$fogFar` (from the active `SetFog::$far`, no cap when there is none - the
engine applies no game-specific far-plane/view-distance logic of its own, unlike code-rescue's own
`RenderDistanceSystem`) excludes an entry from `visibleEntities()`/`isVisible()` once its surface distance
from the camera exceeds it - never applied to `shadowOnlyEntities()` (a caster beyond the fog still
shadows what is in front of it).

`OcclusionSource` (`setOcclusionSource()`): an optional occluder test wired into the classification's
INTERSECTED-cell path, same place as the fog cap. No concrete implementation ships with the engine - like
`tierAt()`'s Phase-4 stub, this only wires the call site in.

`InstancedBatchCuller` is UNCHANGED (the plan's "Nicht tun" forbids redesigning the batch bounds, and
`VioRenderer3D` - which owns it - has no ECS `World` to resolve `VisibilityService::forWorld()` with, and
culls views the service does not classify at all: the mirrored reflection, the jittered projection, the
minimap, the shadow prisms). `InstancedBatchCullerTest::testAgreesWithVisibilityServiceTestSphereForTheSameCameraAndSpheres()`
confirms the two independent cull paths agree for the same camera and sphere, which is what the plan
actually asks for ("ihr Test ruft später testSphere()/frame()").

Measured 2026-11-11 (PHP 8.5.5 CLI, this sandbox, `NullRenderer3D`, `Renderer3DSystem` in isolation - no
other Phase-3 consumer present, so the benchmark cannot show the memo's actual target - six systems
sharing ONE real classification instead of each computing their own): with a FRESH `SetCamera`/`Mat4`
instance every frame (a moving camera, forcing a memo miss every single frame - the realistic case; an
earlier run that reused one `SetCamera` object for 300 frames understated this by making every frame but
the first a near-zero-cost memo hit, the "a cache can make a measurement meaningless" trap), 6,150 mixed
hidden/off-screen/on-screen entities, 300 frames, 3 runs each: `render3d.build_commands` went from
~3.3-3.4 ms (Phase 2) to ~3.7-4.3 ms (Phase 3) - a measured ~10-25% REGRESSION in this system alone, from
`beginFrameFrom()`'s own command-list/World derivation plus the new per-candidate fog/occlusion branch in
`classifyView()`'s INTERSECTED path. With a directional light active, `shadowOnlyEntities()` added 111
(sun straight down) to 553 (grazing sun) draws in this scenario - the count swings with sun elevation
because the caster prism has no near/far plane, as expected; with `SetFog` active (80 m far),
`render3d.build_commands` dropped sharply (fewer entities survive the cap) - a real win tied to that
scenario, not a general Phase 3 effect. The multi-system benefit the plan actually targets (five fewer
redundant `Frustum::planes()` computations when `GrassSystem`/`FoliageInstanceSystem`/`LightConeSystem`/
`ParticleSystem` are also present) is NOT measured here - building that scenario was out of scope for this
benchmark; reported as open, not claimed.

### Phase 4 of the visibility plan (2026-11-11): activity tiers, regions, the far-simulation substrate

`PHPolygon\Activity\ActivityTier` (`Visible`/`Near`/`Far`/`Dormant`). An entity never acquires any tier
beyond Visible unless a game attaches `PHPolygon\Component\Relevance` (`mode: Always|Near|Auto`,
`radius`) to it AND registers `PHPolygon\Activity\ActivitySystem` - the engine never does either on its
own, satisfying the plan's explicit "Standard bleibt jeder Tick, alle": an unmodified system must not
silently start skipping an entity just because tiers exist in the codebase now.

`World`'s part is deliberately thin - Far does NOT remove an entity from `componentPool()`/`query()` the
way Dormant does (that was the design this phase almost got wrong before review caught it): `$far` is a
membership flag only, `componentPoolFar(class)` is a FILTERED VIEW for a system that wants to skip these
ids itself, never the only way to reach them. `setEntityTier()`/`entityTier()`/`isFar()` mirror
`setEntityDormant()`/`isDormant()`'s existing shape and do NOT walk a Transform hierarchy either - same
"the CALLER toggles whole subtrees" contract. `entityTier()` can only ever answer Visible, Far or
Dormant - Near has no World-level storage distinction from Visible (nothing there ever treats them
differently); `ActivitySystem` tracks the Near/Visible split itself for its own hysteresis.
`World::registerPassiveComponent()`/`isPassiveComponent()` is a pure REGISTRY stub -
`ComponentInterface::onUpdate()` is not actually invoked anywhere in the engine's own loop (checked before
building this), so there is no per-tick callback for a passive class to skip yet; flagged, not guessed.

`AbstractSystem::tierPolicy(): PHPolygon\Activity\TierPolicy` defaults to `everyTick()` and is NOT read by
`World::update()`/any system's own loop - only by (not yet built) Phase 6 tooling deciding whether to hand
a system's Far entities to a far core instead of ticking them per frame. Overriding it today changes
nothing by itself; flagged the same way `VisibilityService::tierAt()` was flagged ahead of need in Phase 2.
`VisibilityService::tierAt()` itself is UNCHANGED (still the Phase 2 `bool` stub, "is this cell's
classification outside or not") - upgrading its return type to `ActivityTier` was suggested during review
but would require either duplicating `ActivitySystem`'s distance logic inside `VisibilityService` or an
inverted dependency (Visibility depending on Activity, which already depends on Visibility); left as a
known gap rather than guessed at.

`ActivitySystem` (opt-in, constructed with `PHPolygon\Activity\ActivityService` + an optional live
view-distance closure + near-radius/far-multiplier overrides - NOT new required `EngineConfig` fields;
`EngineConfig::$activityNearRadius`/`$activityFarRadiusMultiplier` exist as `?float` overrides a game
reads and passes through itself, since the engine never constructs an `ActivitySystem` automatically) is
the only thing that ever calls `setEntityTier()` by distance. Its `update()`:
- reads the eye from `VisibilityService::forWorld($world)->frame()?->cameraPosition`, keeping the LAST
  known one when there is no camera this tick (the same convention `MotionView` already uses) - with no
  eye ever seen, nothing is touched;
- NEVER assigns Dormant to an entity `VisibilityService::isVisible()` currently considers visible (capped
  at Far instead) - the plan's own "Nicht tun: Dormanz nicht gegen Renderkosten", enforced here rather
  than left to the caller; the one-frame lag between "was visible last frame" and "is visible now" mirrors
  `MotionView`'s own lag for the opposite reason;
- applies a hysteresis band (10% of each radius, a DESIGN VALUE) at both the near and far boundaries,
  directionally aware (which threshold variant applies depends on the entity's PREVIOUS tier), so
  something sitting right on a boundary does not flip every tick;
- applies the computed tier to the WHOLE `Transform3D` subtree of the `Relevance`-carrying root, mirroring
  `setEntityDormant()`'s own documented whole-subtree requirement;
- calls `ActivityService::notify()` once per REAL change only (idempotent re-application is silent), and
  `VisibilityService::invalidate()` whenever Dormant is entered or left (see the dormancy/memo fix below).

`RelevanceMode::Always` is never touched; `::Near` never goes below Far (capped, like the visible-entity
guard); `::Auto` is the full range. `PHPolygon\Component\ActivityRegion` (`tag`, `wakeRadius`, reserved
`boundsMin`/`boundsMax`) groups entities `ActivityService::requestAwake(tag, reason)`/`release(tag, reason)`
can force to Near regardless of distance, reference-counted by `$reason` (two independent callers both
holding a region awake don't fight over when to release it) - the plan's "Vorab-Wecken" is `$wakeRadius`,
a margin ActivitySystem treats the entity as that much closer than it really is. Phase 4 ships TAG-based
grouping only; `$boundsMin`/`$boundsMax` are stored but NOT read by `ActivitySystem` - spatial region
membership is an open gap, flagged rather than guessed (code-rescue's own `RegionDormancySystem`, read
for reference, also only needs tag/id-list grouping, not spatial bounds, for its current use).

A latent Phase 3 bug the Phase 4 work surfaced in review before it shipped: `World::setEntityDormant()`
fires no event and does not bump `SpatialIndex::version()`, so with a camera held still across
`beginFrame()` calls, `shadowOnlyEntities()` used to bake its dormancy check into `$shadowOnlySet` at
CLASSIFICATION time (only re-run on a memo miss) instead of filtering fresh at read time the way
`visibleEntities()` already did - a dormant entity could keep getting shadow-only draws, and a woken
off-screen caster could never cast again. Fixed: `shadowOnlyEntities()` now filters dormancy fresh on
every call (mirroring `visibleEntities()`), and `VisibilityService::invalidate()` forces the next
`beginFrame()` to reclassify from scratch - `ActivitySystem` calls it on every Dormant transition
(`VisibilityServiceDormancyMemoTest`, written to fail against the old behaviour first).

`PHPolygon\Simulation\{SimulationKernel,SimulationTransport,InlineTransport,FarSimulationRunner}` - the
substrate Phase 6 will put a threaded transport behind, built here running everything inline on the main
thread (the plan's "wird zuerst gebaut"). A kernel operates on PER-ENTITY scalar records, not whole-system
state (the plan's merge-order wording - "Tick, Entity-Id, Folgenummer" - literally names entity ids):
`export(World, id)`/`import(World, id, record)` touch the World once each, on a Near->Far handover and a
Far->Near takeback; `step(records, dt)` is PURE (no World, no global RNG - "Zufall aus dem Datensatz" means
any randomness lives in the record itself, e.g. a carried seed the kernel advances) and must treat every
record independently (the result for one id must not depend on which others are present in the same
call - `FarSimulationRunner::takeback()` relies on this to flush one record alone). `InlineTransport`
sorts records into ascending id order before calling `step()` - the plan's determinism requirement, with
nothing concurrent to merge yet. `FarSimulationRunner` fixes the far clock at 10 Hz (`FIXED_HZ`/`FIXED_DT`,
the plan's decision 7) via a `GameLoop`-style accumulator per kernel name, capped at `MAX_STEPS_PER_TICK`
(4, a design value) whole steps per `tick()` call so a stall defers rather than bursts - the DEFERRED
remainder is never dropped, only delayed to a later `tick()` call. `takeback()` flushes every step still
owed (via the SAME epsilon-tolerant boundary check `tick()`'s own loop uses - repeated float subtraction of
0.1 s left the accumulator a hair below an exact multiple often enough that the first version of this
class's OWN determinism test caught a real missing-step bug from it) before `import()`, WITHOUT
decrementing the shared accumulator (the same owed time still reaches the record's batch siblings on a
later `tick()` call). Result: the same handover/takeback id sequence and the same TOTAL elapsed simulated
time import an identical record regardless of how `tick()` calls were chunked or budget-paced
(`FarSimulationRunnerTest::testSameTotalElapsedTimeImportsAnIdenticalRecordRegardlessOfChunking`) - the
plan's decision 6 ("gleiche Übergabefolge ergibt gleichen Zustand", not required to be bit-identical with
real time, which this never claims either). NOT wired to `ActivitySystem` automatically - Fern-Simulation
is voluntary per system (decision 5): a system registers its own kernel and listens to
`ActivityService::addObserver()` itself to call `handover()`/`takeback()` for its own entities. No system
in this engine registers one yet.

`$engine->activity` (`PHPolygon\Activity\ActivityService`) is always present but fully inert until a game
constructs an `ActivitySystem` with it - mirrors `$engine->visibility`'s always-present-but-inert-until-used
shape from Phase 2.

Measured 2026-11-11 (same sandbox and caveats as Phase 3's own numbers above - absolute figures vary
session to session on this shared machine, only the relative comparison is load-bearing): the default
path (no `ActivitySystem` registered) is unchanged from Phase 3's own moving-camera benchmark - nothing in
`VisibilityService`'s or `Renderer3DSystem`'s hot path was touched beyond the dormancy-memo fix, which is
a no-op scan when `$shadowOnlySet` is empty (no directional light). `ActivitySystem` itself, OPTED IN,
5,000 `Relevance` entities spread over a 1 km square, 300 ticks, 3 runs: ~4.7-4.9 ms per tick - a real,
non-trivial cost for a system that opted in (the same class of "naive full scan" cost `Transform3DSystem`
started with before Phase 1's own optimisation - not addressed here, flagged as a future target). The
plan's actual multi-system savings this phase enables (an opted-in system skipping its Far entities in
favour of a 10 Hz far core) are NOT measured - no system in this engine has registered a
`SimulationKernel` yet to show savings from.

### Phase 6 of the visibility plan (2026-11-11): FarSimulationSubsystem in a thread

Built directly on the hardened `ThreadScheduler` (Phase 5 of this plan, a separate branch merged in before
this phase started: kept `parallel\Future`s instead of discarding them, `pollAll()`/`recvAll()` split and
bounded instead of an unconditional blocking `Channel::recv()`, dead-worker detection, the `__log`/
`__timings` side channel). `PHPolygon\Simulation\ChannelTransport implements SimulationTransport` is the
threaded counterpart of Phase 4's `InlineTransport`; `PHPolygon\Simulation\FarSimulationSubsystem
implements \PHPolygon\Thread\SubsystemInterface` is the bridge between the two unrelated abstractions -
`SimulationKernel`'s per-entity-record contract (Phase 4) and `ThreadScheduler`'s whole-subsystem
send/poll cycle (pre-existing). Carries only the kernel's class NAME (a string) and scalar records across
the channel, never an object - "keine ECS-Objekte und kein voller Weltzustand über Kanäle", the same
constraint Phase 4's per-entity records already satisfied for the inline case. A kernel used with
`ChannelTransport` needs a no-argument constructor: the worker thread reconstructs a fresh instance per
job from the class name alone (`new $kernelClass()`), the same way `ThreadScheduler::boot()` already
instantiates every registered `SubsystemInterface`.

`ThreadScheduler::register()`/`boot()` construct the `SubsystemInterface` themselves (`new
$subsystemClass()`, no constructor arguments) - `ChannelTransport` cannot inject its own
`FarSimulationSubsystem` instance, so its constructor resolves the ACTUAL registered one back out via
`ThreadScheduler::getSubsystems()[$name]` instead (throws `InvalidArgumentException` if that name is not
a booted `FarSimulationSubsystem`). `ChannelTransport::step()` stays SYNCHRONOUS from
`FarSimulationRunner`'s point of view - `queueJob()`, then `sendAll()`+`pollAll($timeoutMicros)` (blocking,
`ThreadScheduler::DEFAULT_POLL_TIMEOUT_US` by default - the SAME `parallel\Events` code path the engine
log's own worker thread already runs in production on every ZTS platform including macOS ARM), then reads
the result back and throws `RuntimeException` if the worker never answered. Passing `timeoutMicros: 0`
switches to the OTHER `Events` path (non-blocking) the Phase 5 scheduler-hardening work itself flagged as
the real open risk there, unexercised by any shipped code - `ChannelTransportTest::testChannelTransportThrowsWhenTheWorkerDoesNotAnswerInTime()`
deliberately uses it to trigger the error path, but production code should not pass 0 here without
separately verifying that platform. REQUIRES a `ThreadScheduler` with ONLY a `FarSimulationSubsystem`
registered - `sendAll()`/`pollAll()` act on every registered subsystem, not one by name, so sharing the
scheduler with an unrelated subsystem (AI, physics, audio) would send/poll that one too on every
`step()` call here; a game wanting both gets a dedicated scheduler for far-simulation.

`FarSimulationRunner::takebackAll(World $world)` (new) flushes and imports EVERY currently handed-over
record across every registered kernel - the plan's "Snapshot beim Speichern": far-simulation state must
reach a save file even while a record sits mid-flight in a worker thread. Needed no transport-specific
code at all - `takeback()`'s existing flush already calls the kernel's TRANSPORT, not the kernel directly,
and `ChannelTransport::step()` already blocks until the worker answers, exactly like `InlineTransport` has
always done synchronously.

The required parity (Phase 4's determinism contract, extended to the threaded transport): for the same
records and dt, `InlineTransport` and `ChannelTransport` import an IDENTICAL state
(`ChannelTransportTest::testInlineAndChannelTransportProduceAnIdenticalResultForTheSameInput()`,
`testFarSimulationRunnerWithChannelTransportMatchesInlineOverSeveralTicks()` - the same `FarSimulationRunner`
driving both transports for 7 ticks lands on the same record). All real-threading tests (this test class,
mirroring `ThreadSchedulerHardeningTest`'s own pattern) require ZTS PHP with ext-parallel and keep the
same orphaned-worker safety net in `tearDown()` - an unshut-down worker blocked on its `_in` channel's
`recv()` can hang the whole PHPUnit process, not just the one test.

Not wired to anything automatically: the plan's own wording ("Lohnt erst mit nennenswerter
Fern-Simulation") is why this ships as scaffolding, not a default. No game system registers a
`SimulationKernel` with either transport yet, so the real benefit (actual overlap with the main thread,
once a kernel exists heavy enough to be worth it) stays unproven - not claimed here, exactly like Phase
3's multi-system cull-sharing benefit and Phase 4's far-core savings were left unmeasured for the same
reason (nothing to measure yet).

Measured 2026-11-11 (same sandbox/caveats as the numbers already in this file): `InlineTransport::step()`
vs `ChannelTransport::step()` for the SAME trivial kernel (50 records, `height += rate * dt`), 500 calls,
2 runs - Inline ~0.006 ms/call, Channel ~15.1 ms/call, a measured ~2,400-2,500x overhead. This is the
direct, quantified cost of one `parallel\Events`-bounded poll round trip per call, dwarfing anything a
cheap kernel's own step() could possibly do - confirming the plan's "lohnt erst mit nennenswerter
Fern-Simulation" is not a hedge but an accurate description of where this transport actually pays off
(a kernel whose own step() cost approaches or exceeds this overhead, stepped rarely enough - 10 Hz, not
the main loop's 60 - that the per-step cost still nets out ahead of running it inline on the main thread).

### Phase 6b of the visibility plan (2026-11-11): the ~15ms cause, and an async pipeline

Two follow-ups to Phase 6, both requested after review: find the ACTUAL cause of the measured ~15ms/call
`ChannelTransport::step()` overhead rather than guess at it, and add an async submit()/collect() pipeline
so a far-tick does not pay that cost synchronously on the main thread.

**Finding (1), corrected**: Phase 6's report attributed the ~15ms to `ThreadScheduler::pollOne()` calling
`\parallel\Channel::open("{$name}_out")` by NAME on every poll instead of caching a handle - that
attribution was WRONG, disproven by a direct discriminator (`open()` by name + plain blocking `recv()`,
no `Events`: ~0.01ms/call, same as a cached handle). Root cause, isolated with discriminator benchmarks
(not guessed): `ThreadScheduler::boot()` creates its `_in`/`_out` channels with `\parallel\Channel::Infinite`
(buffered) - `send()` on a buffered channel returns immediately, without the worker having consumed it
yet. `pollOne()`'s `\parallel\Events::poll()` then has to actually WAIT for the worker to wake up, notice
the new input, compute, and send a reply - and that wait is bounded below by this Windows build's thread
wake-up granularity, measured directly at ~14.6-16ms minimum (submit->ready latency distribution,
100 samples: min 14.6ms, p50 16.1ms, p90 48.5ms, max 138.5ms - also showing a long, variable tail, not a
flat constant). An UNBUFFERED `new \parallel\Channel()` (the control the reviewer's own CPU-only check
used) makes `send()` itself block until the worker's `recv()` takes it - a rendezvous that leaves the two
threads already synchronised by the time `send()` returns, so the following `poll()` usually wins the race
in well under 1ms instead of waiting out a full wake-up cycle. `addFuture()` (always added by `pollOne()`
when the worker is alive) contributes a smaller, independent cost on top even on an unbuffered channel
(~7.4ms average over 200 calls - roughly half the calls paying something close to the same wake-up
latency) - not chased down further; the buffered-channel effect alone already accounts for the full
measured ~15ms (named-lookup-per-call, cached-handle, and anonymous-vs-named channels were all ruled out
as NOT the cause - each measured ~15ms with a buffered channel regardless, and ~0.01-15ms depending only
on buffered-vs-not). **Labelled as Windows-measured, 2026-11-11, this dev machine, PHP 8.5.5 ZTS CLI** -
not verified on macOS or Linux, where thread wake-up granularity is expected to differ (an estimate, not a
measurement, until run there). This is a property of `ThreadScheduler`'s own channel setup (shared by
every subsystem, not specific to `FarSimulationSubsystem`/`ChannelTransport`) - reported here, not fixed:
`src/Thread/ThreadScheduler.php` belongs to the scheduler-hardening branch, out of this phase's scope. A
plausible fix (caching per-subsystem channel handles instead of `Channel::open()` by name would not help,
per the discriminators above - the buffering itself is the cause) would be using a bounded/synchronous
channel for `_in`, which has its own tradeoffs (a slow worker could then block `sendAll()`) not evaluated
here - left for whoever owns that file next.

**Correction (fix/unbuffered-scheduler-channels, 2026-11-11), channel buffering was NOT the full cause**:
the plausible fix above was tried - `ThreadScheduler::boot()`'s `_in` channel is now unbuffered, `_out`
deliberately left buffered (own tradeoffs, see `ThreadScheduler`'s class doc). Measured through the real
`sendAll()`/`pollAll()` path, this DOES remove the ~15ms cost for a worker with ZERO compute time (down
to ~7.6ms average, not ~0.01ms - see below for why), but a worker doing ANY real work at all (measured
with a 1ms or 5ms CPU-bound spin, not `usleep()` - see below) still costs ~15ms/call, unchanged. A
follow-up discriminator (plain blocking `\parallel\Channel::recv()` vs. `\parallel\Events::poll()`, same
worker, same wait) isolated the REAL floor: `recv()` costs ~1.0ms total for a worker busy 1ms (no added
latency, regardless of `_in`'s buffering); `Events::poll()` - what `pollOne()` actually uses, for its
dead-worker detection - costs ~15ms for the SAME wait, regardless of buffering. The ~15ms lives inside
`Events::poll()`'s own blocking wait, not in channel buffering. `pollOne()`'s `addFuture()` call (this
phase's own "not chased down further" ~7.4ms finding above) is an independent, roughly 50%-of-the-time
~15ms cost on top, present even when `Events::poll()` would otherwise return instantly - this explains the
~7.6ms *average* for the zero-compute case (an even split between calls that pay it and calls that don't).
`usleep()` for a few ms on this Windows build is itself bound by roughly the same ~15ms default timer
granularity as the thread wake-up problem - using it to simulate "worker compute time" in a benchmark
hides the real result behind an unrelated Windows timer-resolution artefact; a CPU-bound `hrtime()` spin
does not have this problem. **Net effect**: this phase's attribution ("the buffered-channel effect alone
already accounts for the full measured ~15ms") was INCOMPLETE - true for a worker with nothing to do, not
representative of one with real compute time, which is the case the phase's own "lohnt erst mit
nennenswerter Fern-Simulation" framing is actually about. The channel-capacity change is kept anyway for
the real, if narrow, win it measurably delivers - NOT a free win: `boot()` now pays a measured, unconditional
~10ms per call (see `ThreadScheduler::waitOutEarlyFailures()`), and the main thread can now block with NO
bound at all on a worker that dies in the instant between a check and a `send()`, or whose own setup hangs
before its first `recv()` - narrowed, not closed, by that same grace period and by `done()` checks in
`sendAll()`/`shutdown()` (see `ThreadScheduler`'s own class doc for exactly what is and is not covered). The
real fix (replacing `Events::poll()`'s blocking wait or routing around `addFuture()` for the common case) is
NOT done and stays open, now with a correctly isolated target instead of channel capacities. See the commit
for the full benchmark scripts and numbers (`E:\ClaudeTemp\phpolygon\unbuffered-channels-bench\`, this
machine, not guaranteed to persist, and not committed - see that commit's own report for why).

**Async submit()/collect() (2)**: `SimulationTransport` gained `submit(kernel, records, steps, dt): mixed`
/ `collect(token, wait: false): ?array` alongside the existing `step()` (kept, not replaced - still the
default, see below). `FarSimulationRunner::register(..., async: true)` is the opt-in per kernel;
`tick()`'s async branch (`tickAsync()`) keeps AT MOST one job in flight per kernel: tries a non-blocking
`collect()` of any pending job first (merging its result, `MAX_STEPS_PER_TICK`-capped chained steps,
same bounded-backlog spirit as sync mode), then, if nothing is in flight and time is owed, `submit()`s a
new job covering up to `MAX_STEPS_PER_TICK` chained steps. The one-far-tick pipeline latency is enforced
STRUCTURALLY by `tickAsync()` itself (never attempting a same-call `collect()` right after its own
`submit()`) - NOT by `InlineTransport`, whose `submit()` still computes eagerly and would happily answer
instantly if asked; it is simply never asked that soon. This is why async is opt-in rather than the new
default: a kernel that will only ever run on `InlineTransport` has no reason to pay an artificial tick of
latency gaining it nothing. `takeback()`/`takebackAll()` both now call a new private `drainPending()`
first (blocking `collect(wait: true)`) - extended from the original request (which only named
`takebackAll()`/the save path) to `takeback()` too, per review: a single Far->Near crossing mid-game can
hit the exact same "job mid-flight" situation a save can.

Merging a collected job's result only touches ids STILL present in `$this->records[$name]`
(`FarSimulationRunner::mergeResult()`) - defensive, not currently exercised by any test: this class's own
discipline (`takeback()` always drains the pending job BEFORE removing anything) means no sequence of its
own public calls can currently leave a collected result pointing at an already-removed id. Kept anyway for
a future caller that might not share that discipline; flagged honestly as unreachable dead code under
today's call patterns rather than implied to be routinely tested.

**Sharing caveat (new gap, surfaced not fixed)**: Phase 6's `FarSimulationSubsystem` already supported
several kernels queueing jobs on ONE shared subsystem instance (via a caller-chosen job id) - safe under
sync `step()` because each call fully resolves (send, receive, clear "outstanding") before the next
kernel's call starts. Async `submit()`/`collect()` does NOT fully resolve before returning, so two async
kernels sharing one `FarSimulationSubsystem`+`ThreadScheduler` can genuinely overlap in time - and
`ThreadScheduler::sendAll()` silently skips a subsystem already "outstanding", so a second kernel's
`submit()` can have its job parked in `FarSimulationSubsystem`'s internal queue and never actually sent
while the first kernel's job is still in flight, which looks from that second kernel's side like a job
that was accepted but will not answer. Not fixed (property of `ThreadScheduler`, out of scope here) -
each kernel registered with `async: true` needs its OWN dedicated `FarSimulationSubsystem` instance, not
shared with another async kernel, until the scheduler gains per-subsystem queueing.

**macOS ARM flag, extended**: async `collect(wait: false)` always polls with `timeoutMicros: 0` - the
genuinely non-blocking `Events` path Phase 5's own hardening flagged as the real open risk there
(unexercised by any shipped code before this). Async stays opt-in and off by default for exactly this
reason, same as Phase 6's `timeoutMicros: 0` constructor option already was - nothing exercises this path
unless a kernel is explicitly registered with `async: true`.

**Measured 2026-11-11 (same machine/caveats as above)**: does async actually avoid paying the ~15ms
blocking-wait cost on the calling thread? `submit()` alone: ~0.027-0.029ms/call. `collect(wait: false)`
called once per attempt, after a real 100ms gap (`FarSimulationRunner::FIXED_DT`'s own period) between
submit and collect, 200 calls, 2 runs: ~0.29-0.30ms/call average (both the misses AND the hits are cheap -
a non-blocking poll never pays the blocking wait). So yes: the MAIN THREAD's own cost per attempt dropped
from ~15.2ms (sync `step()`) to ~0.3ms (async `submit()`+`collect()`), a genuine, measured win for what
async was built to fix. The more surprising number: at exactly a 100ms gap, 105-106/200 attempts (~53%)
still found the result NOT ready - inconsistent at first glance with the ~14.6-16ms minimum latency found
above, until a direct submit->ready latency distribution (tight 1ms-interval polling instead of one check
at a fixed point) showed a long, variable tail (p90 48.5ms, max 138.5ms) - meaning "ready by the next
100ms far-tick" is NOT a reliable guarantee on this machine/build, only "ready eventually, bounded by
nothing in particular". `tickAsync()`'s design handles this correctly (a miss just keeps accumulating and
retries next tick(), nothing dropped or corrupted - the same chunking-tolerant accounting sync mode
already had), but the EFFECTIVE latency a game observes is better described as "at least one far-tick,
often two or more on this measured platform" than a hard one-tick guarantee - reported honestly rather
than claiming the one-tick number the design targets is what was actually achieved every time.

Measured 2026-11-11 (PHP 8.5.5 CLI, this repo's dev machine,
`benchmarks/micro/System/Transform3DSystemBench.php`, `benchTenThousandStaticTick`/
`benchStaticWorldTick` before vs after): 10,000 untouched entities per tick went from 4.78 ms to
0.27 ms, ~2,660 (with a small hierarchy) from 1.32 ms to 0.07 ms - both ~18x, consistent with the
1/32 sample. The hooked write itself costs more than the old plain property (`benchPositionAssignment`:
~0.23 µs -> ~0.32 µs per assignment on the same machine) - negligible next to the per-tick saving
once a scene holds more than a handful of entities.
| `Camera3DSystem` | Updates view/projection matrices, pushes `SetCamera` command |
| `Physics3DSystem` | Capsule vs AABB collision, gravity integration (Phase 7+) |
| `OutlineSystem` | Emits `DrawOutline` for every enabled `Outline`; register BEFORE `Renderer3DSystem` |
| `FoliageInstanceSystem` | Draws `FoliageInstances` (rows in world space, the entity's `Transform3D` is not applied) as static instanced batches per (stage, LOD, tint, shadow); register after `Camera3DSystem`, BEFORE `Renderer3DSystem` |
| `GrassSystem` | Grass blades of every `GrassField` near the camera (`variants x 2` packed instanced draws, `SetGrass`); register after `Camera3DSystem`, BEFORE `Renderer3DSystem` |
| `WaterDisturbanceSystem` | Wake trails and swimmer rings of every `WaterDisturber` as water-shader uniforms (see "Water building blocks"); register after the systems that move them, BEFORE `Renderer3DSystem` |
| `SurfaceTextSystem` | Keeps every `SurfaceText` on its current text and language, the only writer of those materials; register BEFORE `Renderer3DSystem` |
| `SignalMotionSystem` | Drives `SignalTrack` / `SignalSpin` / `SignalSwitch` from `Signals` channels (see "Signal motion"); BEFORE `Transform3DSystem`, with a command list also after `Camera3DSystem` and before `Renderer3DSystem` |
| `StagedSceneSystem` | Switches `StagedPart`s and drives `StagedMover`s from the game's progress keys, with demonstrations (see "Staged scenes"); after whatever records the progress, BEFORE `Transform3DSystem` and `Physics3DSystem` |
| `LightConeSystem` | `DrawLightCone` for every lit `LightCone` + `SpotLight` in view, nearest 16 (see "Light cones"); after `Camera3DSystem`, BEFORE `Renderer3DSystem` |
| `PosePlayerSystem` | Plays `PosePlayer` clips onto bound figure parts (see "Pose clips"); after navigation and the game's figure logic, BEFORE `Transform3DSystem`; command list as with `SignalMotionSystem` |

### Vegetation — the plant family (`PHPolygon\Vegetation`)

One game-agnostic generator for trees, palms, bushes and hedges; the game passes presets (sizes,
seed, materials, which stage uses which colour), the engine names nothing.

- `PlantSpec` (form `Round|Umbrella|Column|Weeping|Conifer|Palm|Bush|Hedge`, height, crown radius,
  clear trunk, lean, branch/clump/frond counts, accent count, `BareStyle`, seed, `canopy`,
  `compactImpostor`; factories `tree()`,
  `palm()`, `bush()`, `hedge()`) → `PlantGenerator::generate(spec, GrowthStage, PlantLod)` →
  `PlantParts` (`wood`, `leaf`, `accent` MeshData + height, crown centre/radius, trunk radius/height).
  Trunk = `LatheMesh` with root flare (sunk 0.15 m) and taper, main branches = tapered `SweepMesh`
  tubes, crown = 5-9 deformed foliage clumps (seam-free wobble, flattened underside, normals smoothed
  by welding), palm = ringed curved trunk sweep + fronds as folded bands. Deterministic per seed
  (`PlantGenerator::rnd()` is crc32-based, not `mt_rand`). Every part is CCW-outward with normals
  agreeing (`LatheMesh` / `SweepMesh` wind the other way - the builder flips them).
- `PlantCanopy` (`PlantSpec::$canopy`: `tufts` 90 / bush 26 / hedge 13 per metre, `groups`, `tuftSize`,
  `points` 5, `hollow`; null keeps the closed clumps, byte for byte): open foliage without any texture.
  Crown = leaf tufts (`PlantMeshBuilder::addTuft()`, a shallow star, two triangles per leaf point,
  normals follow the crown so the mass shades like a volume, lifted by 0.3 so undersides stay lit) in
  groups on the tips of secondary branches (one per group, leaving a main branch outward). The group
  sequence is low-discrepancy, so any prefix - a growth stage, a far LOD - covers the whole crown and
  nothing jumps. Bush: dark body (normals tipped down, `tiltNormals()`) inside a shell of tufts.
  Hedge: body along the segment, tufts on both flanks and the crest; LOD2 = body alone. Broadleaf,
  bush and hedge; conifers and palms ignore it.
  LOD chain of a canopy tree: Lod0 all tufts + wood; Lod1 the SAME wood (`PlantVariant::woodLod()`,
  one wood batch per stage and shadow, tints included) + a third of the tufts, larger, further in;
  Lod2 trunk, 3 branches, 14 % of the tufts; impostor jagged and one mesh (stem in the foliage part,
  normals down, so it reads as a darker green, not as bark; `compactImpostor` gives a palm the same). So a variant with LOD0, LOD1
  and impostor costs 4 draws, not 6 - LOD0 near costs one foliage draw, not a pair. Measured triangles
  (8.5 m tree, radius 3, 7 branches, closed -> canopy): Lod0 1212 -> 1216, Lod1 556 -> 556, Lod2 130 ->
  170, impostor 20 -> 28; bush 648/256/64/16 -> 316/108/68/24; hedge 1.4 m 120/64/48/16 -> 180/72/48/24.
  Tests: `PlantCanopyTest` (gaps and visible wood by an orthographic depth-buffer raster).
- `GrowthStage` `Bare` (twigs or `BareStyle::Stump`), `Sprouting` (smaller, ~35 % foliage, stake),
  `Half`, `Full`, `Bloom` (+ accent part). Same place, same plant, more each stage.
- `PlantLod` budgets for a 7-clump broadleaf: Lod0 ~1300-1600, Lod1 ~600, Lod2 ~130 triangles,
  `Impostor` ~20 (two crossed strips following the Lod2 silhouette, normals leaning outward).
- `PlantVariant` (spec + wood/leaf/accent material ids, leaf tints, per-stage leaf material,
  accent glow colour, collider switches) registers every stage x LOD x part lazily as
  `{id}_s{stage}_l{lod}_{part}`; `PlantLibrary::register()` makes it known by id.
- `FoliageInstances` (component: variant id + WORLD-space rows `[x, y, z, yaw, scale, stage, leafScale]`
  - the system, `FoliageColliders` and placement filters read them as they are, a `Transform3D` on the
  entity is ignored, and tools must not apply it either; LOD /
  impostor / shadow / max distances, `glow`) + `FoliageInstanceSystem`: 32 m cells with frustum culling
  (+12 m margin for shadows), LOD by camera distance, shadows only LOD0/1 within `shadowDistance`
  (`DrawMeshInstanced::$castShadows`), batches rebuilt only when the camera moved > 2 m, a cell
  entered/left the view, the component `version` changed or the glow level changed - otherwise the
  same float arrays are re-sent (static-batch cache hit). Edit instances through the component's
  methods (they bump `version`). `leafScale` scales the foliage around the crown centre (tween it after
  a stage change). `glow` 0..1 derives `<accent>#glow<n>` materials (8 levels) with
  `PlantVariant::$accentGlow` as full emission. Measured (micro bench, 600 trees): entities through
  Renderer3DSystem 4.4 ms, instanced steady 0.08 ms, rebuild 0.55 ms.
- `FoliageColliders::declare()` - slim trunk boxes (trees, palms), full-height hedge boxes only with
  `hedgeCollider`, nothing for bushes and foliage. `PlantPlacement` - `avenue()`, `ring()` (with
  openings), `cluster()`, `filter()` (keep-out `Zone`s + ground callable, sinks the foot).
- `PalmTree` stays as the compatibility prefab (same constructor) but builds trunk + fronds +
  coconuts + collider from the generator (was ~70 entities); a frond material that is not two-sided
  is used through a `<id>_foliage` copy. `PalmSway` and the old palm part prefabs are deprecated.

**Planted beds that grow** (`Component\BedGrowth` + `System\BedGrowthSystem`; `BedGrowthSystemTest`): on the entity of a
`FoliageInstances`, `$progress` 0..1 (the game writes it) walks its plants through `GrowthStage` Bare, Sprouting, Half, Full,
Bloom at `sproutAt` 0.01, `halfAt` 0.35, `fullAt` 0.7, `bloomAt` 1.0 (1.01 = never). Each plant lags by up to `$stagger` of
the run (seeded, so it is not the whole bed at once), the shown progress approaches the target at `$rate` per second, and a
plant that moves up a stage pops its foliage in from `$popFrom` over `$popSeconds`. The first update (a load) shows the state
at once without growing; reduced motion shows stages at once without pops. Only changed stages / leaf scales are written, so
a settled bed bumps no version and costs a compare per plant; register before `FoliageInstanceSystem`. Pops are per
instance index, so adding or removing a plant ends the running ones.

**Foliage materials.** `Material::$twoSided` lights an opaque thin shell from both sides: in
`vio/mesh3d.frag` and `vio/gbuffer.frag`, a normal that faces away from the camera is mirrored through
the triangle plane (screen-space derivative normal) - so leaf and frond backs are lit, the in-plane
part of a smooth normal survives, and authored normals that disagree with the winding are handled
too. `Material::$foliageWind`
+ `$windFlutter`: `foliageSway()` in `vio/mesh3d.vert`, `vio/gbuffer.vert` and the GL `mesh3d.vert`
(kept identical, `FoliageShaderConsistencyTest`) bends the mesh by `0.0009 * h²` m per unit wind
(h = world height above the foot, so bark and foliage of one plant stay joined), adds flutter toward
the mesh's horizontal edge, takes the phase from the instance origin and fades out between
`SetWind::$foliageFadeStart`/`End` (100/130 m); `SetWind::$foliageMotion` scales it (reduced motion,
0 = still). `Material::$windTufts` (`Material::foliage(tufts: true)`) reads flutter from the mesh of a
`PlantCanopy`: uv.x = phase of the tuft, uv.y = 0 centre .. 1 leaf tip, so tufts flutter out of step; a
material without it keeps the positional flutter on any mesh. It runs inside `animatePosition()`, so motion vectors replay it at `u_time_prev`. The
shadow pass does not sway (static shadows). `Renderer3DSystem` now emits `SetWind` from the scene's
`Wind` component (direction, gust intensity, `foliageMotion`, fade distances). Factories:
`Material::foliage()`, `Material::bark()`, `withFoliage()`, `withEmission()`.

### Grass blades (`GrassField` + `GrassSystem`)

Visible blades near the camera over any ground; beyond the fade range the ground material alone
carries the look. Game-agnostic: bounds, ground, mask, colours and density come from the game.

- `GrassField` (component): XZ bounds, `groundAt` callable (`?float`, null = no ground, no blade),
  `GrassMask`, root/tip colour, density/height multipliers, height jitter, sink, seed. Edits via
  `touch()` / `setGround()` / `setColors()` or the mask (own `version`) rebuild the cells.
- `GrassMask`: include rect/circle/polygon (inward feather), exclude path (polyline + half width),
  rect, circle, polygon, `Zone` (outward feather: fewer and shorter tufts at the edge, none inside),
  `multiply(callable)` for anything else (ground material, trampled spots). `factor(x, z)` 0..1.
  From 16 edges + areas `factor()` answers from lazy tiles (`new GrassMask(tileSize: 12.0)`): each holds
  only what reaches it, polygons cut to the tile (Sutherland-Hodgman), paths reduced to the segments in
  reach, so a query costs what is near the point and not every edge of the mask. Same values as
  `factorExhaustive()` to 1e-9, in the feather and at path kinks too (`GrassMaskTest`). One mask per ground:
  `$fieldMask->multiplyMask($shared)` shares its tiles, and an edit of it reaches `version` of every mask on
  it, through any depth, so the fields rebuild. A callable is opaque, also one wrapping a mask: after a change
  in what it returns, `GrassField::touch()`.
- `GrassGroundRaster` (`new GrassGroundRaster(fn($x, $z) => [?height, kind])`, `::fromHeight()`, `step` 1 m):
  for a ground that is slow per point. A grid point is measured when a corner needs it, once; `heightAt()`
  bilinear over the corners with ground, `coverage($x, $z, $kind)` / `anyCoverage()` soft over one step
  (`groundAt: $raster->heightAt(...)`, `$mask->multiply(...)`). One raster for all fields over a ground;
  `clear()` after the ground changed. Points sit in blocks of 16 x 16 (16 kB), at most `maxBlocks` (4096, about
  65 MB or 1 x 1 km at 1 m); the oldest block goes and is measured again if asked for, so memory has a limit
  and no read pays for a growing table. Beyond 2^35 steps a read throws (`MAX_INDEX`).
- `GrassTuftMesh` / `GrassBladeShape`: a tuft = tapered, leaning, curving blades; `uv.x` = blade
  random, `uv.y` = 0 root .. 1 tip; normals lean toward up by `upBias` (calm shading); optional folded
  midrib. Blade layout depends only on seed + blade index, so `withSegments()` is a LOD with the same
  roots and tips. `trianglesPerTuft()` = blades * (2 * segments - 1) (* 2 folded).
- `GrassDetail`: everything that sets look and cost (shape, far-LOD segments, LOD distance, tufts/m²,
  full / fade range, far height, variants, `maxInstances`, interaction, bend, push strength, colour
  bands, variation, root shade, patch noise scale, translucency, generation budget).
  `GrassQuality` (`Off | Low | Medium | High | Ultra | Realistic`, `GraphicsSettings::$grassQuality`,
  default Medium, dropdown in `GraphicsOptionsPanel`) is only a preset of it (`GrassDetail::forQuality()`):
  Low..Ultra stylised (2/3/4/7 segments, flat colour bands), Realistic thin folded blades, smooth
  gradient, strong transmission.
- `GrassSystem` (register after `Camera3DSystem`, before `Renderer3DSystem`; optional
  `GraphicsSettingsManager` makes it follow the settings): cells (12 m), jittered world grid (seamless,
  deterministic), tufts packed as f32 matrices sorted by a per-tuft hash. Generation is time-sliced:
  ALL fields share one queue, nearest cell of any field first, and one `generateBudgetMs` per frame; a
  `GrassCellBuilder` stops at the deadline and resumes next frame, one candidate being the smallest slice.
  The result does not depend on the cut (`GrassTimeSliceTest`: same bytes at any budget). The queue reaches
  one cell beyond the fade range, and a cell shows only when whole, at a density that is ~0 for a walking
  camera, so nothing pops. A missing cell in sight (`lastMissingDistance` < fade range) raises the budget
  up to `generateBurst` x at the full range: a longer frame instead of a hole; 1 = hard budget. Sight counts
  heights: a cell not built yet is taken to span what the finished cells of its field span, so a camera far
  above or below a field pays the plain budget (until the first cell of a field nothing is known and it
  counts as level). A cell a camera left is dropped half-built, an edit of field or mask drops the work too,
  and so does an exception from ground or mask, which goes on to the caller. `prewarm()` builds
  everything in reach at once: call it wherever a loading screen ends or a camera jumps, with the spot
  the camera will be at. It also runs what a game's ground and mask set up on first use (otherwise a
  single candidate of the first frame). `prewarmRadii($steps, ?$radius)` spreads it over frames: growing
  radii, each step the same area, the last the end radius, empty while grass is off; call `prewarm()` once
  per frame with each (`LoadingSequence` counts the frames). Dormant fields are not in any query: `prewarm()`
  builds nothing for them, and `render()` drops the state of a field it does not see, so a field stays awake
  from `prewarm()` to the frame that shows it. `lastPendingCells` / `lastMissingDistance` for profiles.
  Per frame the visible cells within the fade
  range contribute the PREFIX of tufts whose hash is below the density at the cell's nearest point
  minus the rebuild distance (a superset of what the shader keeps) -> one packed `DrawMeshInstanced`
  per variant and LOD (`variants x 2` draws), `castShadows: false`. Same camera = commands re-sent
  (~0.03 ms); rebuild only after `rebuildDistance` (1.5 m) or a change of the visible cell set.
  Emits `SetGrass` (ranges, far height, up to 4 `GrassBender`s nearest to the camera, push strength).
- Shader (`Material::$grass`, `Material::grass()`): the tuft hash rides in the instance matrix's
  unused `m[0].w`; every mesh vertex stage reads and clears it (`grassBlade()` in vio `mesh3d.vert`,
  vio `gbuffer.vert`, GL `mesh3d.vert`, identical - `GrassShaderConsistencyTest`). Thinning
  `clamp(((1 - fadeT) * 1.25 - hash) * 4, 0, 1)` shrinks a tuft into the ground instead of popping,
  height falls to `farHeight`, wind = `u_grass_bend * wind * height * t` with gusts travelling along
  the wind (scaled by `SetWind::$foliageMotion`, 0 = still), benders push blades outward, length kept
  (sideways bend comes down). Fragment: root (albedo) -> tip colour (`u_grass_tip`, bands or smooth),
  per-blade + field noise variation, root shade, transmission strongest at the tip (vio). The
  fragment flag is `u_grass_shade`, not `u_grass`: a uniform declared in both stages is not set in
  both on D3D11 / D3D12 / Vulkan / Metal - give every stage its own name (see "One uniform name per stage"). Grass materials never resolve to a proc mode.
- Measured (RTX 2080, D3D12, eye level over a meadow, SSAO medium; GPU = frame delta to the same scene
  without grass at 1280x720 / 1920x1080): Low +0.07 / +0.11 ms (6k tufts, 0.06 M tris, 4 draws), Medium
  +0.42 / +0.56 ms (23k, 0.73 M, 6), High +0.87 / +1.11 ms (46k, 2.1 M, 6), Ultra +2.2 / +2.6 ms (108k,
  8.5 M, 6), Realistic +1.45 / +1.8 ms (49k, 6.2 M, 8). CPU at rest 0.03-0.06 ms, walking median
  0.1-0.4 ms (rebuild peaks 0.9 ms Medium, ~4.5 ms Ultra). `examples/grass_catalog.php` renders the
  review set and, with `measure`, these numbers (at the given size).
- Cell generation measured 2026-10-31 with `benchmarks/grass-walk.php` (PHP 8.5.5 CLI without OPcache,
  Medium, headless, two fields at 5 m/s and 60 fps over a crowded synthetic mask and a slow ground, through a
  raster and tiles, `GrassSystem::render()` per tick, ticks with a GC run left out, 3 runs): p99 2.9-3.1 ms,
  max 3.3-4.2 ms, generation max 2.2 ms, no cell missing in sight, `prewarm()` 1.4-1.5 s. With `--plain` (mask
  and ground read directly) the budget stays at the burst, p50 8.2 ms, and cells miss from 18.5 m: tiles and
  raster are what makes a walk fit. A GC run costs what the heap costs, not what grass costs. Mask query
  6.2 us against 168 us exhaustively (`GrassMaskBench`), raster read 0.57 us; a raster over 1300 x 1300 points
  stays at 65 MB, its longest single read 190 us.
- Frame cost split, measured 2026-12-22 with the frame timeline (sections `grass.*`), CodeCity, RTX 2080, D3D12,
  3 interleaved runs, per frame: at rest (harbour viewpoint, every cell built) `ecs.system.grass` 0.25 ms:
  `grass.visibility` 0.066 (a memo hit of `beginFrameFrom()`), `field_state` 0.069 (the cache key sprintf and the
  material id per field), `plan` 0.016, `emit` 0.03, `generate` 0.001. In the yard viewpoint, measured in the first 178
  frames after the camera was placed without `prewarm()`, `generate` is 2.25 of 2.70 ms because the queue is
  still full and the budget (`generateBudgetMs` x burst) is spent to the deadline by design - that is a
  transient, not a steady cost, and a faster builder shortens it without lowering the per-frame figure. Inside the
  generation 2.13 ms are `GrassMask::factor()` calls, 1.48 of them the game's ground sampler behind
  `GrassGroundRaster` (a closure), the cell sort/pack (`finish()`) is below 0.001 ms. `GrassGroundRaster::coverage()`
  / `anyCoverage()` read the four corners from one block (898 vs 1181 ns per call, median of 7 alternating runs,
  same values: `GrassGroundRasterTest`).
- Why no worker for generation: what dominates it is a `groundAt` / mask closure of the game (`GrassField::$groundAt`,
  `GrassMask::multiply()`), and a closure cannot cross into `AsyncJobPool`. A worker needs the ground as data
  (a measured raster block set plus the mask tiles, both plain arrays) - the engine has the pieces
  (`GrassGroundRaster` blocks, `GrassMask` tiles) but a game's sampler would have to be measurable in the worker
  (a callable string and a payload), which is a decision per game.
- The fragment stage fades the blade colour toward the root colour near the fade range
  (`u_grass_far_fade`), so a ground tinted like the root colour takes over without a bright rim.

### Text on surfaces (`SurfaceText`)

Text that belongs to an object: a sign, a plate, a label on a device. It sits on a quad in world
space, so depth, perspective and light are the scene's own. `WorldText` is the other thing, a 2D
overlay at a projected position, flat and on top of everything; `DrawWorldText` has no consumer and is
deprecated. Markers that really belong on the screen project themselves with
`Rendering\ScreenProjection::worldToScreen()` (`margin` lets them slide past the edge) and
`cameraPosition()`.

```php
$world->addSystem(new SurfaceTextSystem($engine->locale, new SurfaceTextBaker($engine->locale, $engine->textures, $store)));

TextPlate::place($builder, 'Exit_Sign', $faceCentre, $faceNormal, new SurfaceText(
    textKey: 'sign.exit', width: 0.9, height: 0.26,
    color: Color::srgb('#F2E8D5'), background: Color::srgb('#6B4A2B'),
    baseMaterial: 'painted_wood',
), backAt: 0.06);   // also on the back face, 6 cm behind; reads correctly from there
```

- **`SurfaceText`** (component): `text` or `textKey` (wins, follows the language), `width`/`height` in
  metres, `color`, `background`, `fontId`, `padding`, `maxLines`, `pixelsPerMetre`, `lineHeight`,
  `maxFontSize` (keeps a family of signs even), `minFontSize` (reported, not enforced), `unlit` (needs
  `ProcModeRegistry::map(SurfaceTextBaker::UNLIT_MATERIAL_PREFIX, $mode)` with a mode of the game:
  `VioRenderer3D` does not read `Material::$shader`, unmapped the surface is lit),
  `baseMaterial` (roughness, patterns, metal of the plate). Change it at run time with `setText()`,
  `setTextKey()` or, after any other field, `touch()`. Colours go into the texture unchanged and the
  shader reads them as linear albedo: hand in `Color::srgb('#...')` for a hex colour, like any albedo.
  A scene file may leave out any key: the properties have inline defaults, and the two colours, which
  cannot, are read through `inkColor()` / `plateColor()`.
- **Glowing letters** (`SurfaceText::$inkEmission`, linear HDR colour, null/black = off): the letters give
  off light, the plate around them stays a lit surface (a sign at night). The texture then carries the ink
  coverage in its alpha (`TextRasterizer::render(..., inkAlpha: true)`, its own texture id: `'ink-alpha'` joins
  the content hash only for glowing surfaces, so every other id and prebaked file stays), and the text material
  gets `emission = inkEmission` with `Material::$emissionByTextureAlpha` (`withEmissionByTextureAlpha()`): the
  vio mesh shader multiplies `u_emission` by the albedo texture's alpha (`u_emission_mask`, one extra fetch on
  those materials only; without a texture the emission is 0), the vio `unlit` shader the same. The glow is the
  material's emission, so a system that dims or zeroes the emission of the id (`withEmission()` keeps the flag)
  dims or switches the letters; the baker registers an id once and leaves later changes alone, but ids that
  appear later (another language, `_glow_<hash>` per colour) start at `inkEmission`. The plain plate
  (`plainMaterial()`) has no ink and no glow. Default off: frames byte for byte
  those of v0.102.0 on D3D12, D3D11, Vulkan and OpenGL (RTX 2080 hardware adapter, php-vio 2.43.1, 2026-11-10, a
  plate with a backdrop lit and in the dark, 320x160). The mask is applied inside a uniform branch on purpose: as a
  plain multiply by 1 it moved 949 channels of an untextured backdrop by 1 on NVIDIA D3D12 (driver codegen; WARP,
  D3D11, Vulkan, OpenGL unchanged). Metal goes through the same shader, not run. `VioSurfaceTextRenderTest::testGlowingInkLightsOnlyTheLettersInTheDark`.
- **Material ids of a game's family** (`SurfaceText::$materialPrefix`, '' = `surface_text_` /
  `UNLIT_MATERIAL_PREFIX`): the text and plain materials start with the game's prefix (`<prefix>unlit_` for an
  unlit surface; map that one for the unlit proc mode), so proc-mode mappings and systems that switch emission
  by id prefix take the signs in. Texture ids keep `surface_text_`.
- **`Prefab\TextPlate`**: `place(builder, name, center, normal, text, ?backAt, ?up, standoff, ?parent, blankBack)`
  puts a quad `standoff` (2 cm) in front of a point ON the carrier's face; `Geometry\QuadMesh` (XY, normal
  +Z, one-sided, UVs in image coordinates: u along +X, v = 0 at the top edge, so a top-row-first upload
  stands upright on every backend) under the entity's scale, shared by all surfaces. The carrier
  is the caller's. Shadowless and `batchable`. The back is a second entity `<name>_Back`, a quad turned
  about up, so it is not mirrored. The opaque pass culls nothing: a quad with nothing behind it shows its
  text mirrored from behind, so a free-standing plate needs `backAt` or `blankBack` (the plate without
  text, no `SurfaceText` on it); on a carrier the carrier hides it. `TextPlate::facing()` is the rotation alone, for callers with
  their own entity. The material of the entity is `SurfaceTextBaker::plainMaterial()` until the
  system takes over.
- **Why an opaque plate.** The mesh shaders take only `.rgb` from a texture for the colour; alpha comes from the
  material (texture alpha only cuts out with `alphaCutoff` or masks emission with `emissionByTextureAlpha`).
  So the plate's background is baked in, and the surface is the visible front of the plate.
  Base material with `alpha < 1` gives a pane with text at one alpha. No shader changes.
- **`Rendering\Text\TextRasterizer`** (`vio_text_bitmap`, needs no GD and no GPU): each line separately
  through bidi, shaping and the fallback chain; lines broken in logical order with `TextWrap` (CJK
  between characters) and centred, so right-to-left text needs nothing of its own. `fit()` uses `LabelFit`
  per line count, measures the ink (marks and descenders stay inside) from one reference measurement
  per string, takes the largest size, and takes one more line only for > 10 % more size. Nothing is cut
  and no word is split, it shrinks instead: a split would tear an Arabic join or a Thai cluster.
  `TextFit::$belowMinimum` tells when the text only fits under `minFontSize`.
  `SurfaceTextBaker::fontSizeMetres()` / `layout()` are what a game's fit test over all languages reads.
- **`Rendering\Text\FontChain`**: primary font of the id (`regular`, `semibold`, `register()` adds more), then
  only the Noto faces the text needs. `signature()` names the files by content hash (xxh3), not by path, so a
  prebake from another machine matches and another font under the same name gets new textures. A Latin sign never opens a CJK face. The language picks the
  regional Han face (`zh-TW`/`zh-HK`/`zh-Hant` -> TC, `zh` -> SC, `ja`, `ko`), a language without its own
  takes the script of the text.
- **`Rendering\Text\SurfaceTextBaker`**: ids hold the content (text, font files, colours, sizes,
  `BAKE_VERSION`), so equal signs and languages that say the same with the same fonts share a texture
  and a prebaked file can never be stale. Bump `BAKE_VERSION` when the pixels of the same input change.
  Texture edges are multiples of 4 (block encoders), at most 2048; a surface that would pass that
  lowers the resolution on both edges, so the text keeps its proportions. Source order: `SurfaceTextStoreInterface`
  (`path(id)`, `store(id, rgba, w, h)`), then the rasterizer, then the plain plate in the background
  colour (php-vio without `vio_text_bitmap`: `TextureManager::loadRgba()` returns
  null there). `prebake(surfaces, locales, store)` runs on a headless world; every distinct texture once.
  `SurfaceTextDirectoryStore` is the default store (`<id>.ktx2`, RGBA8 with a finished mip chain, zlib); a
  game with a BC7 encoder implements the interface itself.
- **`SurfaceTextSystem`**: a language change touches nothing else in the world. Surfaces are resolved
  again within `bakeBudgetMs` per tick (default 4), showing the old text until the new one is there;
  `prewarm($world)` does it all at once for a loading phase. Dormant surfaces catch up when they wake.
  Textures no surface shows go once no surface changed for 8 rendered frames and no pass is open:
  frames in flight may read them and php-vio's D3D12 backend releases at once. A text changing every
  single frame keeps its old textures for as long as it does, that is an overlay's job. A dormant surface
  whose texture went turns plain (`plainMaterial()`) until it wakes and resolves. Register the system
  with the texture manager the 3D renderer uses. `TextureManager::unload()` is safe mid-game with a 2D
  renderer attached: `VioRenderer2D::unregisterVioTexture()` holds the object for 8 more `beginFrame()`s;
  `VioTextureManager::removals()` makes the 3D renderer drop its cached object too.
- **Z-fighting.** php-vio's depth is 24 bits. Share of plate pixels where the carrier wins, facing the
  camera, measured on hardware: `standoff` 1 cm fights from 100 m at near 0.1 (33 %) and from 150 m at near
  0.3; 2 cm from 150 m and from 300 m; 4 cm from 200 m and from 500 m. `STANDOFF` is 2 cm. A sign read
  from further away needs a larger `standoff`, or a carrier whose front ends behind the surface.
- Measured 2026-10-30, RTX 2080, D3D12 (`headless_hardware`):
  raster 2.2 ms per 512 x 104 text (median, 837 texts in 31 languages: 1.8 ms, p95 3.3, max 6.1), upload
  with mips 2.3 ms (max 14.8), prebaked KTX2 2.6 ms. 27 textures of 512 x 104: +9.95 MB dedicated VRAM
  (Windows counter), 7.31 MB computed; RGBA8, so a BC7 pre-bake would need about a quarter. Language pass
  over 27 surfaces 64-75 ms in all, 0.5 ms back to a language still loaded. `SurfaceTextDirectoryStore`
  31 ms per file (PHP mip chain, build time), 13 KB per file; 466 distinct files of 837 (27 texts x 31
  languages) = 6 MB. 60 surfaces at 1280 x 720, `Renderer3DSystem::render()` median of 3 runs with a
  scene of 41 draws at 1.36 ms: 27 distinct texts single draws 2.23 ms, `batchable` 2.03 ms; 8 distinct
  texts single 2.03 ms, `batchable` 1.52 ms. GPU time stayed in its noise (0.4-0.8 ms) in all cases. Idle
  `SurfaceTextSystem` tick over 200 surfaces 9 us (`benchmarks/micro/System/SurfaceTextBench.php`).

### Progress board - a sign with lines and a bar (`ProgressBoard` + `ProgressBoardSystem` + `ProgressBoardPrefab`)

A sign that shows how far something has come: up to three lines (what is built, what material is missing, how it gets
there: the meaning of a slot is the game's) and a progress bar. No game name, no language lookup in the engine
(`ProgressBoardSystemTest`, no GPU).

```php
ProgressBoardPrefab::place($builder, 'Pier_Board', $center, $normal, 1.6, 0.9, 'sign_plate', 'bar_track', 'bar_fill', new SurfaceText(color: $ink, background: $paper));
$world->addSystem(new ProgressBoardSystem(fn (string $key, array $params): string => $locale->t($key, $params), $engine->events, fn (): int => $languageCounter));
$board->setLine(0, 'board.build', ['name' => 'Pier']); $board->setText(1, 'ready string'); $board->setProgress(0.4);
$board->activate();   // the player used it; ProgressBoardActivated(entityId, progress, lines) follows, or takeActivated()
$lines = $system->linesOf($world, $id);   // plain strings for the game's own dialogue
```

- A line is a translation key with named parameters (`setLine($slot, $key, $params)`) or a ready string (`setText()`); a ready
  string wins. The system asks the closure the game gives it (`fn (string $key, array $params): string`) and writes the lines,
  joined by newlines, into the board's `SurfaceText`. Slots 0..2, more throws.
- Redraw only on change: every `setLine()` / `setText()` / `setProgress()` / `touch()` that changes something bumps a revision;
  an optional `$stamp` closure (a number that changes with the language) redraws every board after a language change. A still
  board costs a compare per tick and no resolver call.
- The bar: the fill is a child that grows from the track's left end (`trackWidth` x progress, hidden at 0). The system finds
  `<name>_Text` and `<name>_Fill` under the board's root by name suffix once; the prefab builds root + `_Plate` + `_Text` +
  `_Track` + `_Fill` (flat quads, batchable, no shadows; the carrier or a back board is the caller's, like `TextPlate`).
  Materials are the game's.
- Using it: the engine has no interaction on the main line, so the game calls `activate()` from whatever it uses (a prompt,
  a click). The system dispatches `ProgressBoardActivated` once per call with the resolved lines, and `takeActivated()`
  returns the ids for a game without an event dispatcher.
- Scene content: `ProgressBoard` is serialisable (lines, progress, track width).

### Entity references (`#[EntityRef]`)

An entity id only means something in the World or document it came from. A serialised property that holds one
carries `#[PHPolygon\ECS\Attribute\EntityRef]` (`int`, `?int`, or an array whose values are ids; `positional: true`
when the list positions mean something, as in `TransportRun::$items`). 0 and null mean "no entity".
`tests/ECS/EntityRefMarkerTest.php` fails on a serialised id-like property without the marker.

Every load path replaces document ids by the ids of the entities it created:

| Path | Where the document id comes from |
|---|---|
| `WorldImporter::apply()` | entity `id` (`WorldExporter` writes it) |
| `PrefabExporter` / `PrefabInstantiator` | node `id`, written only on referenced nodes |
| `JsonSceneLoader::load()` | entity `id`; each call is its own document |
| `SceneBuilder::materialize[AndRelease]()` | `->sourceId(n)` between `beginDocument()` / `endDocument()` (generated PHP scenes) |

- A document without ids falls back to `entity_<n>` names (what the exporters call unnamed entities).
- A reference that names no entity of its document, or an id two entities claim, is cleared (`?int` -> null, `int` -> 0,
  array entry removed or 0 when positional), logged with `Log::warning` and listed by `unresolvedReferences()` on the
  importer, instantiator, exporter and builder. A `?int` `source` cleared to null falls back to its own/ancestor `Signals`.
- Components declared outside a document keep their ids (live ids, set by code). A prefab's `build()` is code: only the
  anchor it returns belongs to the placing document.
- A `build()` whose entities refer to each other declares them between `beginDocument()` / `endDocument()` with
  `->sourceId(n)`. The anchor then is a member of both documents: the components `build()` attached and references to
  `n` from the prefab's parts resolve in the prefab's document, the id the placing side gives it and authored or
  overriding components in the placing one (`EntityDeclaration::getPrefabSourceId()` reads the inner id). This holds
  for `prefab()`, `prefabInstance()` and `spawn()->place()`.
- PHP scenes generated before this carry raw ids and no `beginDocument()`: they load as before; regenerate them.
- `JsonSceneLoader` does not load `children` of a plain entity (unchanged), so references to them are reported.

### Signal motion — machines driven by channels (`Signals` + `SignalMotionSystem`)

Parametric motion for machines, doors and displays, driven by named channels the game writes
(`tests/System/SignalMotionSystemTest.php`, no GPU). The engine gives channels no meaning; names,
speeds, lengths and the pool come from the game.

```php
$root->attach($signals = new Signals(['run' => true]));
$root->attach($track = new SignalTrack($points, $poolIds, speed: 1.2, spacing: 0.9, end: TrackEnd::Queue,
    runChannel: 'run', haltChannel: 'blocked', rampUp: 2.0, rampDown: 0.6));
$track->effect = 'machine_motion'; $track->reducedRampScale = 1.5; $track->cullRadius = 12.0;
$roller->attach(new SignalSpin(new Vec3(1, 0, 0), followTrack: $root->id, radius: 0.06));
$lamp->attach(new SignalSwitch('fault', blinkHz: 1.0, source: $root->id));
$signals->play('spawn', [0, 1, 2, 3], interval: 1.2, loop: true);   // a recorded run, as pulses
$signals->pulse('spawn', 4.0);                                       // one more item, value 4
```

- `Signals` (component, usually on the machine's root): bool channels `set()/get()`, numbers
  `setNumber()/number()`, pulses `pulse(channel, value)` (queued, at most `$maxPendingPulses` per channel,
  the rest dropped and counted in `droppedPulses()`; one consumer per pulse channel) and sequences
  `play(channel, values, interval, loop, delay)` that turn a list into pulses over time. Bools and numbers
  are `#[Property]`; pulses and sequences are runtime state.
- `SignalTrack`: items carried along a polyline (`setPoints()`; the items' parent space). The items are a
  fixed pool of entities the game builds (`$items`); free ones are hidden (MeshRenderer of the item and its
  descendants). A pulse on `$spawnChannel` puts the next free item at the start once `$spacing` is clear
  and keeps the pulse value (`valueOf()`). Moves while `$runChannel` ('' = always) is on and `$haltChannel`
  off, at `$speed` × number `$speedChannel`, eased (smoothstep of a linear drive level) over `$rampUp` /
  `$rampDown`. Items keep spacing and never pass; `TrackEnd::Queue` stops them at the end, `Recycle`
  returns them to the pool; arrivals add to number `$arrivedChannel`, bool `$fullChannel` = a pulse waits
  and no item is free. `$travel` is the total surface travel. `$alignToPath` turns item +Z along the path.
  `TrackEnd::Loop` makes the track a circuit (items wrap, all move alike, each wrap is an arrival; close
  the polyline). `$startDistances` seats the first items before the track ever runs, so a halted or
  reduced-motion circuit shows its load.
- **Scene content** needs no entity ids: a track without `$items` takes its direct children marked
  `SignalTrackItem` (declared order; points local to the track's entity), and a `SignalTrack` / `SignalSpin` /
  `SignalSwitch` / `StagedSignal` with `source` null and no `Signals` of its own uses those of its nearest
  ancestor (`Motion\SignalSource`, resolved when read, never stored).
- `SignalTrack::$rewindWhenOff`: a track that has moved and whose run channel is off again returns to its
  start (travel and drive zero, items on `$startDistances`), also while paused - for machines whose run
  channel follows a progress that a loaded save can take back. Halting does not rewind.
- `SignalSpin`: turns about a local axis on top of the rotation it had at its first update; own drive
  (the same channels and ramps, radians per second) or `$followTrack` + `$radius` (angle = track travel /
  radius: rollers turn exactly with the belt, ramps and halts included).
- `SignalSwitch`: visibility from a bool channel (`$invert`, `$blinkHz`, `$duty`). It writes only
  `MeshRenderer::$visible`, never a material or a light, so their single writers stay single.
- Reduced motion: a motion names its effect register entry (`$effect`); `Motion\MotionTime::scale()` follows
  `EffectRegistry` (`Reduced` = the player's motion scale, `Frozen` / `Off` = still, `Static` or no entry =
  full speed). Ramps also stretch by `$reducedRampScale`. A blinking switch that stands still shows a steady
  "on"; `$maxBlinkHzReduced` caps its rate. `SignalMotionSystem::$timeScale` scales everything (pause);
  sequences follow only that.
- Out of view: `$cullRadius` > 0 freezes a track or spin (nothing advances, nothing is written) while the
  sphere around the entity's world position is outside the last rendered frustum or beyond `$maxDistance`
  (`Motion\MotionView`, captured from `SetCamera` in the render phase when the system got the command list;
  without a camera nothing freezes). Pulses keep waiting. Dormant entities are not iterated at all.
- Instanced drawing: the motions write `Transform3D` and `MeshRenderer::$visible`. A system that re-reads
  world matrices every frame draws them correctly; a static instanced batch would freeze them.
- Measured 2026-11-03 (PHP 8.5.5 CLI, this repo's dev machine, `benchmarks/micro/System/SignalMotionBench.php`):
  10 belts with 50 items on them, 80 following rollers, 10 blinking switches: 0.44 ms per update without
  OPcache; a plain loop over the same scene 0.49 ms without and 0.19 ms with tracing JIT (median of 5 × 3000).

### Staged scenes — the world changes with the progress (`StagedPart` + `StagedSceneSystem`)

Parts of a scene switch state when a progress condition is met, and a short demonstration plays when
it was just met (`tests/System/StagedSceneSystemTest.php`, `StagedSceneDataTest.php`, no GPU).
Progress is a set of opaque string keys the game answers for; all content is data on components.

```php
$staged = new StagedSceneSystem(
    progress: fn (string $key): bool => $save->isDone($key),
    events: $engine->events,
    hold: fn (): bool => $editor->isOpen(),          // demonstrations wait
    paused: fn (): bool => $menu->isOpen(),          // demonstrations stand still
    drivers: ['crane' => new CraneDriver($save)],    // only for what data cannot say
);
$world->addSystem($staged);
$engine->events->listen(TaskDone::class, fn (TaskDone $e) => $staged->completed($e->key)); // AFTER the save knows it
$engine->events->listen(GameLoaded::class, fn () => $staged->restore());

$builder->entity('Hall_Deck')->with(new Transform3D($at))->with(new MeshRenderer('deck', 'wood', visible: false))
    ->with(new BoxCollider3D($size, isTrigger: true))->with(new StagedPart('hall.bridge', group: 'hall_bridge'));
$builder->entity('Hall_Barrier')/* ... */->with(new StagedPart('hall.bridge', shownWhenOn: false, group: 'hall_bridge'));
$builder->entity('Hall_Lamp')/* ... */->with(new StagedPart('hall.bridge', late: true));
$builder->entity('Hall_Crate2')/* ... */->with(new StagedPart('hall.bridge', onAt: 1.0));   // one after another
$builder->entity('Hall_Cart')->with(new Transform3D($rest))->with(new StagedMover('hall.bridge', end: $end,
    delay: 0.3, duration: 4.0, waypoints: [StagedMover::waypoint(2.0, $mid)], repeats: true));
$builder->entity('Hall_Stage')->with(new StagedDemonstration('hall.bridge', anchor: $centre, duration: 5.0));
```

- **States of a key:** rest (not reached, or waiting for its demonstration), demonstrating (`completed()`),
  settled. Progress found any other way (scene load, `restore()`, a jump, an area that appears) settles
  at once and silently; a repeated completion changes nothing; progress going back is reverted. One
  demonstration at a time for the whole world, in order of completion; they wait while `hold`, stand
  still while `paused`. A player further than `farDistance` (40 m, XZ) from the anchor gets the end state
  at once, also mid-demonstration; reduced motion (default: `EffectRegistry::reducedMotion()`) shows end
  states and no repeats. Every `repeatInterval` (20 s) one settled key with `repeats` movers within
  `repeatDistance` (25 m) replays quietly, keys taking turns.
- **`StagedPart`:** ON = `key` reached (if set) and at least `minCount` of `countKeys`; shown (visible and
  solid) while ON equals `shownWhenOn`. Counts see a key from the start of its demonstration; `late`
  parts only once it ended. `onAt` / `offAt` (exclusive) = ON window on the demonstration of `key`; a
  part with an `offAt` is OFF when settled (`settledShown` overrides). `group` = switch together or not
  at all (names are global: prefix them). `switchCollider: false` keeps a real trigger volume.
- **Standing guard:** a switched collider never flips while the player stands on it (`groundEntityId`) or
  its box (own axes, `standingMargin` / `standingReach`) holds the player; a `MeshCollider3D` is only
  guarded through the ground entity. Skipped for a part's first apply, after `restore()` / `SceneLoaded`
  and for progress found without a completion or taken back: only the parts that use that key, or every
  held flip with `$releaseAllOnSilentChange = true` (default off, so a change in one area flips nothing
  under a player in another).
- **`StagedMover`:** local rest → way points `[seconds, x, y, z]` → end, linear, after `delay` for
  `duration`; rotation turns evenly rest → end. Null rest = authored pose. Repeat: back along the path in
  `repeatSeconds` (0 = `duration`), `repeatPause`, forward.
- **Duration:** a driver's answer, else `StagedDemonstration::$duration`, else the last `onAt` / `offAt` /
  arrival of the key + `tailSeconds` (0.5). **Anchor:** declared, else the mean position of the key's
  entities — declare it for meshes baked in world space around an identity transform.
- **`StagedDriver`** (named by `driver` on parts and movers; `tag` is free data for it): `duration()`,
  `repeatDuration()`, `shown()`, `pose()`, `bind()`; null = as declared. Asked every update.
- **Running after the repair:** `StagedDriver::runs($key)` = the key keeps moving once settled; its parts
  and movers are asked with `StagedPhase::Running` and a clock from zero (stands still while `paused` and
  beyond `farDistance`, anew after lost or restored progress; reduced motion keeps `Settled`);
  `runningSeconds($key)`. `StagedSignal(key, channel, source)` sets a `Signals` bool channel every update:
  on from the start of the demonstration, so `SignalTrack` / `SignalSpin` run from the repair on. Their
  reduced motion and pause stay `SignalMotionSystem`'s business (effect register, `$timeScale`).
- **Events:** `StagedDemonstrationStarted(key, duration)`, then exactly one of
  `StagedDemonstrationFinished(key, cut)` or `StagedProgressReverted(key)`; `Reverted` also for a settled
  key that is lost. Silent settles emit nothing. Dispatched at the end of the update.
- **Sole writer** of `MeshRenderer::$visible` and `isTrigger` (unless `switchCollider` is off) of every
  part's entity (not its children) and of every mover's local position and rotation. No `SignalSwitch` on a staged part. Nothing is
  written while nothing can change, so another writer's value stays: call `invalidate()` after editing a
  staged component at run time.
- **Player:** `player: fn (World $w): ?int`; default = the first awake entity with
  `CharacterController3D` + `Transform3D`. Name it when other characters exist.
- **Not `Signals`/`SignalSwitch`:** those drive per-machine channels (visibility of a subtree, belts,
  spins) with no progress states, colliders, groups, guard or timeline. `PosePlayer` is figure animation,
  `Mover` constant velocity, `ActivityRegion` dormancy, trigger events overlap notifications.
- **Cost:** the world is searched only when staged entities change (observers; `dormancyVersion()` with a
  compare of the staged pools). Every update asks `progress` once per key. All parts are evaluated only
  after a state change; a running demonstration evaluates its timed, driven and held-back parts.
  Measured 2026-11-29 (PHP 8.5.12 CLI, i9-9900K with other test runs on the machine, no GPU, median of
  5 × 2000 updates, 3 runs, `benchmarks/micro/System/StagedSceneBench.php` driven by a plain loop:
  3,000 parts with box colliders, 40 keys, 40 movers), without OPcache / with tracing JIT: settled
  0.024 / 0.007 ms, one demonstration running 0.08-0.11 / 0.030 ms. One index rebuild with the full
  pass after it: 6.7-7.4 / 3.2-6.1 ms. The attach observers make attaching 20,000 unstaged entities
  with three observed components each slower by 9-32 / 8-18 ms (on 144-174 / 102-117 ms).

### Roller shutter gates (`RollerShutter` + `RollerShutterSystem`)

A curtain that rolls up into a drum above an opening (`tests/System/RollerShutterSystemTest.php`,
`tests/Prefab/Door/RollerShutterBuilderTest.php`, headless). Per gate two entities and two draws:
`<prefix>_Shutter` (`RollerShutter`, curtain `MeshRenderer`, `BoxCollider3D`, `Signals`) and
`<prefix>_ShutterHousing` (drum, rails after `withFrame()`; no collider - the surrounding wall has
that). Gates turn about Y only.

```php
DoorBuilder::rollerShutter(width: 4.0, height: 4.0, openSpeed: 1.2, closeSpeed: 0.8, approachRadius: 3.0)
    ->withPrefix('Dock_A')->withFrame(0.1, 0.16)
    ->configure(fn (RollerShutter $s) => $s->closeDelay = 3.0)      // every other property
    ->buildAt($builder, $opening, new DoorMaterials(panel: 'slats', frame: 'casing'));
// or ->build($builder, $openingCentre, $yawQuaternion, $materials), like every door builder

$world->addSystem(new RollerShutterSystem($engine->events, $opensFor, $blocksFor));  // before Physics3DSystem

$gate = $world->getComponent($curtainId, RollerShutter::class);
$gate->hold('carrier-7'); $gate->release('carrier-7');               // or Signals channel 'open'
$gate->press(); $gate->close(); $gate->lock(); $gate->unlock();
```

- **Triggers**, each its own flag, combinable, all off = stays shut: `$proximity` (default on;
  `$approachRadius`, `$sides` Both/Front/Back with Front = local +Z, `$openForCharacters`,
  `$openForGroups`, `GateActivator::$opens`, the system's `$opensFor` closure), `$manual` (`press()`,
  default off - the engine has no interaction system, the game calls it from its own use action),
  `$command` (`hold()` per reason, `$holdChannel` through `SignalSource`; default on). `$locked`
  ignores them all. `$openDelay` (closed gate only), `$closeDelay`, `$autoClose` (off = stays open
  until `close()` / `press()` / `lock()`), `$openSpeed` / `$closeSpeed`, `$restOpen`.
- **Something in the way** (`$obstruction`): `Reverse` (default) goes up again, `Stop` holds its
  place (state `Blocked`), `Crush` keeps closing. Which bodies count: `$blockForCharacters`,
  `$blockForGroups`, `GateActivator::$blocks`, `$blockForRigidBodies`, the `$blocksFor` closure. A
  body that does not count meets the curtain as any solid and is pushed by physics.
- **Crush:** a body is caught when the bottom edge passes its top: once per closing a
  `RollerShutterCrushed(gateId, bodyId, damage)` event, plus `$crushDamage` through
  `DamageSystem::damage()` if it has `Health` (i-frames and `ShooterGameState` lives apply). The
  collider's bottom stays just above a caught body until it has left the curtain (the mesh comes down
  all the way): no launch, nobody inside geometry, both sides stay reachable. A dead body that stays in
  the world keeps the collider raised; remove it. Approaching bodies still open a crush gate - a trap
  sets `$openForCharacters = false` or `$proximity = false`. Limits: without a `ShooterGameState`,
  `DamageSystem` refills a `Team::Player` body instead of killing it, and `Health` takes `ceil()` of the
  amount; a body that code without physics moves under the edge after it has passed its top is not
  caught, so the collider overlaps it.
- **Locking in:** the defaults lock nobody in (approach from both sides, never closes onto a body).
  That is a property of the defaults, not enforced against a game's settings.
- Bodies are `CharacterController3D`, `GateActivator` (a box turned with its entity: carriers,
  vehicles) and dynamic `RigidBody3D` with a box collider (obstruct only). A `GateActivator` replaces
  the character rules for that entity. Group strings tell player, NPC and vehicle apart.
- The curtain is never scaled: it draws `ceil(closed height / slatHeight)` slats
  (`Geometry\RollerShutterMesh`, lazy meshes keyed on the dimensions, shared between equal gates) and
  is lifted; the overshoot is inside the drum. UVs are metres.
- The curtain entity is top-level with its own yaw, because a collider turned through a parent
  collides as its world AABB. The system writes its position height, mesh, visibility and collider only
  when they change and clears the collider's cached matrix when the size does.
- Saved with the component: every setting, `$lift`, `$latched`. Holds, delays and the caught bodies are
  run-time state; the game holds again after a load.
- Measured 2026-12-14 (PHP 8.5.12 CLI, i9-9900K with other test runs on the machine, no GPU, median of 5 x 3000 updates through a plain
  loop over `benchmarks/micro/System/RollerShutterSystemBench.php`: 30 gates, 40 characters), without
  OPcache / with tracing JIT: all at rest 0.385 / 0.129 ms, all moving 0.561 / 0.212 ms per update.

#### Portcullis - the same gate with a rigid leaf (`DoorBuilder::portcullis()`, `RollerShutterLeaf::Portcullis`)

A grid of bars that keeps its shape and slides up out of the opening (`tests/System/PortcullisTest.php`). It IS a
`RollerShutter` with `$leaf = RollerShutterLeaf::Portcullis`, so every trigger, delay, lock, hold, signal channel,
obstruction policy (`Reverse` / `Stop` / `Crush`, `RollerShutterCrushed`, damage, the collider that stays clear of a caught
body) and body rule above is the same code, driven by the same `RollerShutterSystem`; only the leaf differs.

```php
DoorBuilder::portcullis(width: 3.0, height: 3.5, thickness: 0.1, openSpeed: 0.8, approachRadius: 2.5)
    ->withPrefix('Keep')
    ->configure(function (RollerShutter $g): void { $g->barSpacing = 0.22; $g->spikeHeight = 0.2; $g->hideWhenOpen = true; $g->obstruction = RollerShutterObstruction::Crush; })
    ->buildAt($builder, $opening, new DoorMaterials(panel: 'iron', frame: 'stone'));   // frame is not used
```

- One entity `<prefix>_Portcullis` (leaf mesh, `BoxCollider3D`, `RollerShutter`, `Signals`), one draw, material `panel`. The groove in
  the wall, the slot above the opening and the arch are the building's (an architecture module); a leaf raised all the way stands
  above the opening, drawn unless `$hideWhenOpen` (it vanishes into a slot the game draws).
- The leaf mesh (`RollerShutterMesh::portcullis()`): evenly spread vertical bars (`$barWidth`, at most `$barSpacing` apart, a pointed
  spike of `$spikeHeight` at each foot, 0 = blunt) and horizontal rails (`$railSpacing`, `$railHeight`), `$thickness` deep, origin at the
  middle of the bottom edge, UVs in metres. It is NOT scaled or cut while the gate moves: the same mesh at every height (lazy, keyed on
  the dimensions, shared by equal gates); the system only moves the entity, so the leaf's collider is a solid box of the opening's
  size (the bars are not collision-accurate: a gate is closed or it is not).
- Defaults differ from the roller gate on purpose: 0.1 m thick, 0.8 m/s, 3 x 3.5 m. Turns about Y only.
- Not covered: the leaf going into a groove is purely visual (nothing is cut from a wall), and a portcullis without a drum has no
  housing mesh.

### Rigid attachments (`RigidAttachment` + `RigidAttachmentSystem`)

The parts of a moving group (a vessel, a lorry with its cargo) stay top-level entities and name an anchor entity; the system
composes their pose from the anchor's. A parent transform would turn box colliders into the world AABB of the turned box,
an attachment keeps them oriented. `RigidAttachment::at()` records an entity where it stands now. `hidden` sinks an entity
(cargo not loaded, a group that is away). Written only when the anchor or the attachment changes, so another writer of the
transform is not fought while the group stands. Register after `RouteFollowerSystem`, before Transform3DSystem and physics.

### Route followers and transports (`RouteFollower` + `TransportRun` + `RouteFollowerSystem`)

Entities that drive along a route and wait for whatever is in the way, and a load - drive - unload - return
cycle on top (`tests/System/RouteFollowerSystemTest.php`, `TransportRunTest.php`, `tests/Transport/`, headless).

```php
$world->addSystem(new RouteFollowerSystem($engine->events, $blocksFor, $commandList)); // BEFORE SignalMotionSystem,
                                                                                      // RollerShutterSystem, Physics3DSystem
// top-level entity: Transform3D + mesh + RouteFollower; GateActivator so shutters notice it too
$follower = new RouteFollower($points, speed: 2.0, end: RouteEnd::PingPong,   // e.g. NavGrid::findPath() (may be null)
    acceleration: 1.0, width: 1.2, length: 2.4, height: 2.0);
$follower->addStop($follower->path()->length(), 4.0);                    // distance along the route, seconds
$wheel->attach($spin = new SignalSpin(new Vec3(1, 0, 0), radius: 0.3));  // child of the carrier
$spin->followRoute = true;

// load - drive - unload: replaces the follower's own speed, stops and end behaviour
$carrier->attach($run = new TransportRun(
    manual: new TransportEquipment(capacity: 1, loadSeconds: 3.0, unloadSeconds: 3.0, speed: 1.0),
    machine: new TransportEquipment(capacity: 6, loadSeconds: 1.0, unloadSeconds: 1.0, speed: 3.0, acceleration: 1.5),
    tier: TransportTier::Manual, totalItems: 40,          // null = endless
));
$run->setSlots($sourceSlots, $carrierSlots, $destinationSlots);          // cargo = children marked TransportItem
$run->useTier(TransportTier::Machine);                                   // takes over when the trip is over
```

- **One state.** The place is a function of `RouteFollower::$clock` (`RouteTimetable`: drive legs that start and
  end at rest, dwells; `TransportCycle`: a there-and-back timetable per trip). Saved: `clock`, `drive` (restart
  ramp), the run's `tier` / `requestedTier` / `deliveredBefore` / `travelBefore`. Everything else
  (pose, wheel travel, cargo places, counts, gate holds) follows. Changing route or equipment numbers under a
  saved clock moves the follower.
- **Order of cargo (`CargoOrder`, `TransportRun::$cargoOrder`):** slots are listed bottom up. Default `Stack`:
  taken from the top of the source, built up bottom up on the carrier, taken off top first and built up bottom
  up at the destination, so nothing floats; `TransportState::stackSlotOf($cargoSlot)` is the source and
  destination slot of a cargo slot. `Queue`: first in, first out, slot n to slot n.
- **Crew:** `$follower->addCrew($id)` / `removeCrew()` - whoever pulls, pushes or rides the carrier is not
  waited for (nor are its children); other followers still wait for it. Saved as entity ids. The follower may
  then drive into its crew (a solid carrier collider would push a `CharacterController3D`), and it does not
  notice that the hauler has fallen behind. A member that is gone at an update is dropped, because entity ids
  are reused: add crew once it exists, and after a load have it in the world before the first update.
- **In the way:** `CharacterController3D`, `GateActivator` (with `$blocks`), `RouteObstacle`, other followers,
  dynamic box rigid bodies, shutter curtains. Two more kinds are opt-in per follower, because a route that used to
  run through them would otherwise stop: `$avoidAgents` (a figure moved by a `NavMeshAgent` alone: a circle of its
  `avoidanceRadius`, `RouteFollowerSystem::AGENT_HEIGHT` = 1.8 m high from its position) and `$avoidStatic` (every
  non-trigger `BoxCollider3D`: walls, crates, pillars; a box turned about the vertical axis only is that oriented box,
  any other turn its bounding box; a floor whose top is level with the route is not in the way, a body has to reach
  5 cm above the route point). A character is never pushed either way: the follower stops. The static colliders are
  read every `RouteFollowerSystem::$staticRefresh` seconds (0.2; 0 = every update) into a 16 m grid, bodies of
  boxes whose world matrix did not change are reused, so a collider moved into a route is noticed that late at
  most. Measured 2026-12-15 (PHP 8.5, no OPcache, `E:\ClaudeTemp\phpolygon\bench\statics.php`, 20 followers):
  2.17 ms per update without static avoidance, 2.35 ms with 1000 colliders, 2.53 ms with 3000 (the first version,
  which scanned them all per follower, took 12 and 33 ms). `$blocksFor(bodyId, followerId, world)`
  narrows. The footprint is swept along the route (0.1 m resolution) with `margin` / `sideMargin`; the clock only
  advances as far as that is clear, so nothing is pushed or run into. Dwelling goes on while something waits
  ahead. Events `RouteBlocked` / `RouteCleared` / `RouteStopReached` / `RouteStopLeft` / `TransportDelivered`.
- **A ship at its berth** needs no own mover: a stop with a dwell at the quay, `acceleration` for the slow approach,
  `$reverseOnReturn` to back out, `$maxYawRate` for a wide turn; to stay moored until a load is done, switch `$runChannel`
  off on `RouteStopReached` and on again later (the remaining dwell then runs, `RouteStopLeft` follows).
- **Gates:** a shutter in reach is held (`hold('route:<id>')`) until the follower has left its clearance; a
  curtain lower than the follower is an obstacle, a locked gate keeps it waiting. `$holdGates = false` ignores
  gates altogether.
- **Far** (further than `maxDistance` from the camera, or the Far activity tier; never the frustum, so shadows
  stay): same steps, same obstacle checks, position still written; meshes hidden (`$hideWhenFar`), cargo not
  placed. That saves drawing and cargo writes, not the obstacle checks. Hiding writes `MeshRenderer::$visible`
  on the carrier's whole subtree, so put no `SignalSwitch` or `StagedPart` inside it. Dormant followers stand
  still, hold no gate and are not seen by others.
- **Slope** (`$followSlope`, off = upright, yaw only as before): the entity also pitches about its own X axis, from
  the chord of its footprint along the route (`$length` ahead of and behind its point), so a cart's nose lifts when
  its front reaches a ramp and settles when its rear has left it, not at the polyline's corner. Nose up when it
  faces the way the route rises (a back-and-forth route that turns round on the way back faces down the ramp;
  `$reverseOnReturn` keeps the nose up while backing down). Cargo slots, children and a `HaulLink` follow the
  rotation; the obstacle sweep still works on the route's own heights. Pitch changes at the pace the chord does,
  no smoothing beyond that. The pitch is about the axis across the travel direction, so it is nose up for a mesh
  whose front is not local +Z (`$yawOffset`) too.
- **Wheel contacts** (`$wheelContacts`, offsets along the nose; empty = off): the entity rests on the route's height at
  those places - pitch from the rearmost to the foremost, origin lifted so that no contact sinks below the route. For
  rigid vehicles over bumps and short ramps, where the chord of the footprint would let the wheels clip.
- **Laps and a swapped route** (`RouteEnd::Loop`, or back-and-forth, without a `TransportRun`): `$laps` counts
  finished laps (saved), `RouteLapCompleted(entityId, laps, routeChanged)` is dispatched at each wrap. A route
  handed to `$follower->queueRoute($points, [[distance, seconds], ...])` replaces route and stops AT the next wrap
  (clock back to 0 on the new one, the part of the tick past the wrap kept), not mid-lap; a second call replaces the
  first, `cancelQueuedRoute()` drops it. The new route has to begin where the lap ends - for a loop with stops the
  position of its first stop (the clock of a loop starts there) - or the follower jumps. Deterministic: the swap
  depends on the clock only, so tick size changes nothing but where in a tick the wrap falls
  (`RouteFollowerExtensionsTest`). A `TransportRun` (source - destination cycle with cargo) is not a loop and has no
  laps: its trips are its own count.
- **A figure on a carrier** (`Component\HaulLink` + `System\HaulLinkSystem`, `HaulLinkSystemTest`): a humanoid that
  pushes, pulls or helps carry the entity without per-game code. The carrier publishes two handles and a stand
  point in its own frame (+Z forward, origin at its ground point); the system puts the figure there each tick, turns
  it to the carrier's heading, gives its `NavMeshAgent::$currentVelocity` the speed it actually moves at (that drives
  `HumanoidWalkSystem`'s stride), puts its `HumanoidHaul` (created when missing) in world space on the handles, so
  the hands follow tilt and turns, and adds it to the follower's crew (`joinCrew`) so the carrier never waits for
  its own hauler. `HaulLink::push($carrier, $width, $height, $handleZ, $standBehind)`, `pull(...)` (handles ahead,
  the figure walks in front), `carryEnd($carrier, $right, $left, $stand)` for each end of a stretcher or pallet
  carried by two. Order: after `RouteFollowerSystem` and `NavigationSystem`, before `HumanoidWalkSystem`. A top-level
  carrier is read from its own position and rotation, so it is never a tick late. The figure root needs `Transform3D`,
  `NavMeshAgent` (idle; only its velocity is used) and `HumanoidWalker`, as any walker; a carrier that is gone
  leaves the figure where it stands. Backing up against the figure's facing is not supported (see `HumanoidHaul`).
- **Turning at vertices:** `RouteFollower::$maxYawRate` (radians per second, default 0 = the heading snaps to the route
  at every vertex, as before). Above 0 the heading eases toward the route's direction at most that fast, the short way
  round, so a cart takes a corner as a curve and cuts it by about speed / rate metres; a linked figure turns with it
  (it copies the carrier's heading while carrying). The eased value is `smoothedYaw`.
- **Resting beside the carrier** (`HaulLink::rest($yaw, ?$stand)`, `restLookingAt($point, ?$stand)`,
  `restLookingAtEntity($id, ?$stand)`, `resume()`, `isResting()`; heading = world heading, 0 looks along +Z): the
  hands let go (`HumanoidHaul::$weight` eases to 0 at `$easeRate` per second), the figure walks to `$stand` in the
  carrier's frame (null = stays at its carry spot, which moves with the carrier), and turns to the rest facing at
  `$turnSpeed` (default 3 rad/s). The point and the entity are read every tick, so the figure follows a moving target.
  `resume()` takes hold again, walks back and turns to the carrier's heading; only the rest and the way back are eased,
  while carrying the heading stays exactly the carrier's. The figure stays linked and in the crew throughout. Tests:
  `RouteTurningAndSocialTest`.
- **Idle figures** (`IdleLook`, `Conversation`, `System\IdleSocialSystem`, `Social\ConversationTimeline`; no clip or joint
  names in the engine): `IdleLook($seed, $range, $headRange, $period)` makes a standing figure look around: the body
  heading wanders within `$range` of the heading it stands in (a new target every `$period` s, eased at `$turnSpeed`),
  the head within `$headRange` of the body (every `$headPeriod` s, twice as fast). The head heading is the output
  `$headYaw`, for the game's head joint; `$driveBody` writes the body yaw to the `Transform3D`. Both are pure functions of
  seed and elapsed time (`Math\KeyedRandom`), never of the frame rate. `Conversation::start($world, $a, $b, $seed)` puts a
  half on each figure (returns both) and `Conversation::stop($world, $id)` ends it: both turn to each other (body at
  `$turnSpeed`, head leading up to `$headLimit`), and a shared `ConversationTimeline` says who speaks (turns of 3-8 s,
  alternating) and when the speaker gestures and the listener nods; per figure `$speaking`, `$gesture` ('' | 'gesture' |
  'nod'). A figure with a `PosePlayer` also gets the clips named on its half (`gestureClips`, `nodClips` picked by the
  beat's variant, looping `speakClip` / `listenClip`; a one-shot starts once per slot). A figure in a conversation ignores
  its `IdleLook` until `stop()`. Register `IdleSocialSystem` after whatever moves the figures, before `Transform3DSystem` and
  `PosePlayerSystem`. Not built: mouth shapes.
- **Groups and walking up** (`Conversation::startGroup($world, $ids, $seed)`, `new ConversationTimeline($seed, participants: n)`):
  any number of figures (two or more, the halves come back in the order of `$ids`, `$members` / `$participant` say who is
  who). The speaker of each turn is drawn from the seed among the others than the last (a pair still alternates, with the
  same course as before for a seed), every listener nods on its own chance (`ConversationBeat::$nodders`,
  `gestureOf($index)`), listeners face the speaker and the speaker the middle of the others. `$half->gatherDistance` > 0
  (with `$walkSpeed`) makes that figure walk up to the others first, until it is that close to the nearest one: it moves its
  `Transform3D` and sets its `NavMeshAgent::$currentVelocity` (so `HumanoidWalkSystem` animates the stride; register
  `IdleSocialSystem` after `NavigationSystem`, which would reset the velocity), `$walking` tells; the course (clock, speakers,
  gestures) starts when nobody is walking and stops again if someone is pushed more than half a metre beyond the distance.
- **Rig without a `PosePlayer`** (`System\HumanoidSocialRigSystem($spec)`, `Character\SocialRig`): for humanoid figures
  (flat parts "<figure>_<Part>") with a `Conversation` or an `IdleLook`: the head parts turn by `$headYaw` about their shared
  origin, a `'nod'` beat nods them (about 0.3 rad at 2.2 Hz), a `'gesture'` beat raises the figure's right arm (part index 0)
  to the front of the chest and moves the hand a little (`SocialRig::hand()`, `IdleLook`'s head turn needs no gesture). All
  of it is eased (about a fifth of a second) and goes back to exactly the stand pose when the beat ends or the
  conversation is stopped. Writes only the head parts and `Arm_0` / `Forearm_0` / `Hand_0`; a figure with a `PosePlayer` is
  skipped (its clips do this). Register after `IdleSocialSystem` and `HumanoidWalkSystem`. Tests: `ConversationRigAndGroupTest`.
- **Settling after a stride** (`HumanoidWalker::$settleSeconds`, default 0.25; `$amplitude` is the state): a figure whose
  speed drops under 0.05 m/s no longer freezes mid-stride; the stride amplitude runs to 0 in that time (the phase stays
  where it stopped) and the limbs end in exactly `HumanoidGait::pose(0, 0)`. 0 = at once. A game that crept at 0.055 m/s to
  keep the legs moving can drop that.
- **The pose as it is now** (`ECS\CurrentTransform::worldMatrix($world, $id)`, `position()`, `point($world, $id, $local)`):
  parents' local matrices multiplied from the fields of every `Transform3D` up the chain, so a system that runs before
  `Transform3DSystem` (and after a mover) sees where the entity is now instead of `getWorldMatrix()`'s last tick. One build
  and multiply per level; use it for the few entities a system reads, not for every entity.
- **The work cycle of a hauler** (`Component\HaulerBrain`, `Transport\HaulerJob`, `System\HaulerBrainSystem`; `HaulerBrainSystemTest`):
  the state machine that picks a hauler's job per round, swaps it without a jump, lets it rest and pairs its breaks, on top of
  `RouteFollower`, `HaulLink`, `Conversation` and `IdleLook`. It is the generic part of what a game's own hauler system did for each cart.

  ```php
  $world->addSystem(new RouteFollowerSystem($events));            // BEFORE the brain
  $world->addSystem(new HaulerBrainSystem(
      jobs: fn (string $key): array => ['carry' => new HaulerJob('carry', $points, [[6.0, 2.0], [14.0, 2.0]], ['load', 'unload']),
                                        'break' => new HaulerJob('break', $points, [[8.0, 20.0]], [HaulerJob::REST], social: true)],
      pick: fn (HaulerBrain $b, int $round, array $jobs): string => $round % 4 === 3 ? 'break' : 'carry',
      paused: fn (): bool => $menuOpen,
  ));                                                             // then HaulLinkSystem, the navigation, HumanoidWalkSystem
  $cart->attach(new HaulerBrain('cart_a', partner: 'cart_b', figureId: $figureId, offset: $cityOffset));   // on the entity with RouteFollower + Signals
  ```

  - **A job** (`HaulerJob`): a route (>= 2 points in local space, `HaulerBrain::$offset` is added), stops `[distance, seconds]` with one
    role each (`'load'`, `'unload'` ... any word; only `HaulerJob::REST` means something), `$restSide` (+1 / -1: which side the
    figure of a cart steps to), `$lookAt` (a rest faces that point: a machine it checks; null = looks around), `$social` (the rest
    of this job pairs with the partner's rest), `$data` (free). Every job route starts and ends on the hauler's home point.
  - **Rounds:** the `pick` closure names the job of a round from the game's own state (it must name a job of that key, else a
    `RuntimeException`). The job of round + 1 is kept queued on the follower, which takes it over at the wrap, so no jump;
    `HaulerBrain::$round` counts finished laps (saved), `$job` / `$queued` say what runs. The first job starts at
    `$startClock`, also after a load.
  - **Rest:** at a stop whose role is `REST` the brain sets `$resting`, eases `$rest` 0..1 over `$restEase` s (system property),
    and, for a cart figure (`$figureId`, with a `HaulLink`), steps it aside by `$restStep` and faces `$lookAt` / the partner or
    the cart's heading, resuming the carry at walking pace when the stop ends. A rest alone runs `IdleLook` (after 0.5 s, a cart
    figure 1.5 s) while it is not talking.
  - **Pairs:** two haulers whose keys name each other and whose `$social` rests overlap meet: the first to arrive waits up to
    `$chatWait` s for a partner that is on its way (`partnerComing()`: its next lap has a social rest, or it is on the way to
    one), then the one with the smaller key starts a `Conversation` (a cart figure walks up to `$chatDistance` at
    `$chatWalkSpeed`); the route clock waits while the pair walks up and at least `$chatSeconds` s of talking; the conversation
    stops when the rest or the pairing ends.
  - **Writes only** the follower's run channel (`HaulerBrain::$runChannel`, default `'run'`, set on the follower when it has none),
    its route and stops, the `HaulLink` rest state, `IdleLook::$enabled` and the `Conversation` halves. Cargo, what a stop does to the
    world, the carrier's arms and drawing stay the game's: it reads `$job`, `$resting`, `$round` and the follower's sample. The
    brain runs after the `RouteFollowerSystem`, so a pause takes hold one tick later. A parked hauler (`$enabled = false`) stands.
  - **Not built:** a loop variant of `TransportRun` with cargo; jobs that change the route without the home point.

- **World space:** route points and source / destination slots. In a group placed by a `SceneFrame` pass them
  through `$frame->point()`.
- **Gates, details:** a `GateActivator` is centred on the entity's origin, which for a follower is the ground,
  so a gate sees half its height; the hold opens gates anyway, the activator matters with `holdGates = false`
  and for blocking a closing gate. A shutter with `command = false` keeps the follower waiting like a locked
  one. A `StagedSignal` can switch `runChannel`.
- **Limits:** followers are one-way traffic - two meeting head-on, or each seeing the other at a crossing, both
  wait for ever. Turning at corners and at the ends of a back-and-forth route is instant, and the swing of the
  rear is not checked. The time left of the tick in which a drive leg ends is dropped. A `SignalSpin`
  takes the rotation it finds on its first update as rest, as before. Source and destination stock are the
  game's to show (`TransportState::$atSource` / `$delivered`). Cost per follower and obstacle is not measured.

### Grid replays — a machine that drives a recorded run (`Staging\Grid`)

For a staged robot, gantry or crane that replays moves on a grid (`GridTimelineTest`). The engine only replays: what stops a
drive, walls and goals are the game's rules, which hand in the resolved moves.
- `GridTimeline::fromStates([[x, z, heading, action], ...])` (first entry = start; heading 0 north = -z, 1 east = +x, 2, 3,
  clockwise) or `new GridTimeline(list<GridMove>)`. A move lasts its `seconds`, else `$actionSeconds[action]`, else 0.35 s
  turning, 0.55 s driving; a move that does nothing and has no time is left out. Lead 0.5 s, a run over 10 s is compressed,
  tail 0.6 s. `pose($t)` -> `GridPose` (fractional cell, yaw relative to the start heading with a right turn negative,
  `action`, `progress` 0..1, `index`), `finalPose()`.
- `GridRunDriver($timelineFor, $stepX, $stepZ, $returnSeconds = 0, $lift = null)` is a `StagedDriver` for the movers of a
  staged key: rest = the place at the start cell, a column / row further is `$stepX` / `$stepZ`, the movers of a key turn
  about the middle of their rest positions. Settled = end pose; with `$returnSeconds` the key keeps running (ease back with
  action `return`, then replay). `$lift` adds a height from the pose (a hop); carried parts or claw dips come from a
  subclass of `offset()` reading `action` and `progress`. The closure is asked every update: cache the compiled run there.

### Grazing herds (`Component\Grazer` + `System\HerdSystem`)

Animals that graze, walk to another spot and graze again (`HerdSystemTest`). On each animal: a `Grazer` with `herd` (same name
= one herd), pasture (`home`, default where it stands, and `radius`), `speed`, `grazeMin`/`grazeMax`, `spacing`, `cohesion`
(pull of new spots toward the herd's middle), `turnRate`, `fleeRadius`/`fleeSpeed`, `yawOffset` (model looks along +Z),
`grazeClip`/`walkClip` (played on a `PosePlayer` of the same entity). `state` is `grazing`, `walking` or `fleeing`.
`HerdSystem(keepOut: list<Zone>, threats: fn(): list<Vec3>, ground: fn($x, $z): float)`: the animal turns before it walks, a
walk ends rather than entering a keep-out zone (XZ) or another animal's space, a threat inside `fleeRadius` sends it away
within its pasture. Deterministic from the seed and the number of spots chosen; pairwise per herd, so for tens of animals.
No obstacle routing: put the pasture where a straight walk is free.

### Stacks of equal things (`Component\SlotStack` + `System\SlotStackSystem`)

Containers on a quay, pallets, crates (`SlotStackSystemTest`): `columns` x `rows` x `levels` slots of size `slot` (default a
6.06 x 2.59 x 2.44 m box), `gap`, `count` filled level by level from the bottom (`push()` / `pop()` give the slot index a
crane delivers to or takes from; `slotPosition($i)` its local centre, mesh centred like a box), `materials` picked per slot
from `seed`, optional `yawJitter`. One static instanced batch per material, rebuilt only when the stack or its place changes.
No colliders: the game adds what blocks. Register before `Renderer3DSystem`.

### Overhead cranes (`Component\Crane` + `System\CraneSystem`)

A gantry, portal or dockside crane (`CraneSystemTest`). Parts are the game's entities, nested: bridge (child of the crane,
the system writes its z), trolley (child of the bridge, x), hook (child of the trolley, y relative to `railHeight`),
optional rope (child of the trolley, unit mesh, stretched to the hook) and load (child of the hook, shown while
carrying). Declared scenes mark the parts with `Component\CranePart('bridge'|'trolley'|'hook'|'rope'|'load')`; the id
properties on `Crane` name a part directly instead. A `SlotStack`'s colour belongs to the slot (`materialAt($i)`): give the
load that material on `CraneLifted`, it takes the target slot's colour when set down. `request($from, $to, $tag)` queues a job (hook positions in the crane's space); `Transport\CraneCycle` flies it:
up to `safeHeight`, travel on x and z together, down, grip, up, travel, down, release, up, every segment eased.
`CraneLifted` / `CraneDelivered` (crane id, tag) tell the game to take the load from a `SlotStack` or put it somewhere.
Jobs are run-time state (not saved). Register before `Transform3DSystem`.

### Navigation agents — NavMesh paths and authored waypoints (`NavMeshAgent` + `NavigationSystem`)

```php
$agent = new NavMeshAgent(speed: 1.3, angularSpeed: 240.0, acceleration: 6.0, stoppingDistance: 0.15);
$agent->faceMovement = true;            // yaw follows the travel direction (upright), angularSpeed °/s
$agent->useCharacterController = true;  // with a CharacterController3D: XZ step only, physics settles the rest
$agent->followPath($waypoints, waits: [2 => 1.0], faceTarget: $workbench);   // no NavMesh needed
if ($agent->hasArrived()) { /* there and turned toward $workbench */ }
$agent->setDestination($goal, faceTarget: $door);                             // NavMesh search, same arrival
```

- `followPath(list<Vec3>, waits, faceTarget)` walks an authored list (halls without a NavMesh, scripted
  routes); the first point may be where the agent stands. Agents with such a path move even when the
  system has no NavMesh; a pending `setDestination()` without one still waits, as before.
- Wait points (`waits`: waypoint index → seconds, `isWaiting()`): the agent slows toward the next stop
  (a wait point still to serve, or the end) with the old arrive rule (linear below one second of walking),
  stands, then goes on. The arrive rule sums only up to that one second, so a path of any length costs
  the same per tick (before: the whole remaining path every tick; 10 agents on 400-point paths 2.2 ms →
  0.08 ms per update, `benchmarks/micro/System/NavigationPathBench.php`, no OPcache, 2026-11-03).
- `hasArrived()` = destination reached and, with `faceTarget`, turned toward it at `angularSpeed`
  (≤ 0 = at once). `faceMovement` turns while walking. `yawOffset` (radians) for models that do not
  look along local +Z. Turning writes a pure yaw quaternion.
- `useCharacterController` + a `CharacterController3D` on the entity: only the horizontal step is
  written (the waypoints' height is ignored), `Physics3DSystem` resolves walls, steps and height. Without
  it the position is written directly, height included (the old behaviour).
- All of it is opt-in; an agent that uses none of it moves exactly as before (`NavigationSystemTest`).
  Tests: `tests/Navigation/NavMeshAgentPathTest.php`.

For flat maps built from boxes, `Navigation\NavGrid` is the small alternative to a navigation
mesh: `new NavGrid($minX, $minZ, $maxX, $maxZ, $cellSize)`, `blockColliders($world,
$agentRadius)`, `findPath($from, $to)` → waypoints for `followPath()`. A* with line-of-walk
smoothing, deterministic, no slopes or overlapping floors. Tests: `tests/Navigation/NavGridTest.php`,
bench: `benchmarks/micro/System/NavGridPathBench.php`.

- **A\*** uses integer step costs (70 / 99), a bucket per estimated total and takes the latest entry first; the
  grid is one byte per cell with a blocked rim. **Smoothing** tries only the cells where the way turns, then
  halves the stretch to the next turn.
- **Unreachable goals:** a search past 1024 expanded cells flood-fills from the goal (doubling); a walled-in
  goal is refused after that. Walked components are remembered until the next `blockArea()`.
- Measured 2026-12-19 against v0.177.1 (192 x 192 m, 0.5 m cells, ~100 rectangles, no line of sight, PHP 8.5.12
  CLI without JIT, median of 5 alternating runs, mean time per call): 10 m 0.85 -> 0.33 ms, 30 m 3.84 -> 1.12 ms,
  80 m 21.2 -> 3.7 ms (200 queries each, worst 80 m query 53 -> 25 ms); goal in a sealed 8 m pocket 762 -> 0.19 ms
  (40 queries, the first 4 ms). A goal beyond a wall across the whole map still floods once: 260 -> 180 ms, later
  calls 0.1 ms, until the next `blockArea()`.
- Paths are not the same waypoints as before: 0.1-0.7 % longer in total than with every cell tried (single
  paths -5 % to +7 %).

**Searches on worker threads — `Navigation\NavPathService`** (`NavPathServiceTest`, `benchmarks/nav-path-service.php`):

```php
$paths = new NavPathService($grid, delayTicks: 2);    // one per grid, kept for the level
$paths->start();                                      // load screen: spawn workers, send the grid

// once per simulation tick
foreach ($paths->tick() as $key => $path) {           // ?list<Vec3>, null = no way
    $path === null ? $giveUp($key) : $agents[$key]->followPath($path);
}
foreach ($wantsPath as $key => [$from, $to]) {
    if (!$paths->isPending($key)) {                   // asking again every tick would never be answered
        $paths->request($key, $from, $to);
    }
}
$paths->flush();                                      // optional: workers start now, not at the next tick()
```

- An answer arrives exactly `delayTicks` calls of `tick()` after its request; a late worker is waited for
  (`stats()['waits']`). Without ext-parallel or with `workers: 0` the calling thread searches: same answers, same
  ticks. A worker that fails is covered by the calling thread (`stats()['fallbacks']`).
- The grid is as it is when the request is sent off (`flush()` / `tick()`). Workers hold a copy of the blocked
  cells, sent once and again when `NavGrid::revision()` moves (`snapshot()` / `fromSnapshot()`); they never see
  the World. A newer request of a key replaces the older; `cancel($key)` drops it. Keys that look like integers
  come back as `int` array keys.
- One `AsyncJobPool` of one worker each; `shutdown()` stops them (also on destruction).
- Measured 2026-12-19 (192 x 192 m, 0.5 m cells, 100 requesters, 8 workers, PHP 8.5.12 CLI without JIT, 16 logical
  cores with other work running, medians of 3 runs): main-thread time per tick inline -> threaded, mean 1.95 ->
  0.95 ms (p99 11 -> 3.5) at 3 answers per tick, 25.6 -> 2.1 ms (p99 85 -> 10) at 50 per tick. `start()` 175-200 ms;
  a `flush()` to all workers about 1.2 ms, 2.4 ms when the grid changed. Handing a worker a job costs this
  thread about 0.15-0.3 ms, so threading does not pay for one short search a tick.

### Shooter combat — intent, line of sight, malfunctions, melee

All opt-in, fixed 60 Hz ticks. Tests: `tests/System/ShooterCombatTest.php`.

- **Armor** (`Component\Armor`, `ArmorTest`): damage mitigation beside `Health`, applied in `DamageSystem::damage()`,
  so projectiles, hitscan, melee, ramming and crushing all go through it; without it a hit is `ceil`ed as before.
  `protection()` = `absorption` at full condition, falling linearly to `minAbsorption` at condition 0. The share of
  the rounded-up hit is collected over hits in thousandths (two 1-point hits at 50 % cost one point; the first hit is never free).
  `wearPerDamage` > 0 wears `condition` by the damage kept off (default 0: the game writes `condition`); counters
  `hits` and `absorbed`. A hit held back completely still grants i-frames and still alerts `Perception` and
  `Awareness`.
- **Ammunition** (`Component\WeaponMagazine`, `WeaponAmmoTest`): magazine, reserve (`UNLIMITED` = never runs out) and a
  reload of `reloadTicks`; without the component a weapon never runs out. One shot takes one round. A reload is asked
  for with `reloadRequested` (`ShooterIntent::$reload`), starts by a trigger pull on an empty magazine (`autoReload`,
  always for `autoFire`), keeps the rounds left and does not clear a malfunction. `dryPulls`, `reloads`,
  `reloadProgress()` for HUD and animation; `refill()` / `addReserve()` for resupply, `cancelReload()` when the weapon
  is put away. `SquadMember`s reload an empty magazine themselves. A pull during a reload, on an overheated or jammed
  weapon rolls nothing, heats nothing and counts no shot.
- **Overheat lock** (`WeaponReliability::$overheatLock`, default off): the shot that reaches `maxHeat` still happens
  and sets `overheated`; the trigger is dead until the heat is down to `unlockHeat`, cooling by
  `overheatCoolingPerTick` (0 = `coolingPerTick`). Without the lock heat only raises the failure chance.
- **Shotguns** (hitscan only, `ShotgunTest`): `Weapon::$pellets` rays per shot in a cone of half angle `Weapon::$spread` (radians).
  One pull is one shot (`shotsFired` +1, one `tryShot()`), each pellet does `damage`, line of sight per pellet; the
  pattern follows from shot and pellet number, no RNG state. A target takes the sum of its pellets as one hit (so
  i-frames do not swallow them, and `ceil` applies once). `lastShotEnds` for tracers. 1 pellet and 0 spread = as before.
  A squad member's deliberate miss turns the aim by 0.2 rad: a cone about that wide still lands pellets.
- `ShooterIntent` on a first-person `ShooterController`: the controller system reads that data
  instead of input devices (local input system, bot, or a host applying client commands).
- Sprint, jump, stamina (`ShooterMovementTest`, intent only): `ShooterController::$sprintFactor` (> 1 enables
  sprint, forward only; trigger, reload and clearing end it) and `$jumpSpeed` (> 0 enables jump, one per key
  press, needs a grounded `CharacterController3D` and `Physics3DSystem`); optional `ShooterStamina` (drain,
  rest delay, regen, jump cost, exhaustion until `recovery`). Views read `$sprinting` and `$jumps`.
- `Weapon::$requiresLineOfSight`: hitscan shots and projectiles stop at solid colliders
  (needs `Physics3DSystem`). `Weapon::$shotsFired` / `$lastShotEnd` for rules and tracers.
- `WeaponReliability`: below `reliableFrom` a shot may jam, more often when worn and hot;
  at or above it never. Seeded rolls; the game writes `condition`.
- `MeleeAttack` + `MeleeSystem`: wind-up that can be dodged, then damage.
- `Perception` + `PerceptionSystem`: alerted by sight, proximity, damage, opposing shots
  (`Weapon::$noiseRadius`) and allies' calls, which are not passed on. Behaviour stays with the
  game. Tests: `tests/System/PerceptionSystemTest.php`.
- `SquadMember` + `SquadSystem`: AI companions that follow their leader in formation, go to an
  ordered point or hold (`SquadSystem::order()`), and with `weaponsFree` shoot the nearest visible
  opponent with a deterministic `accuracy`. Run it before `NavigationSystem` and `WeaponSystem`.
- `Health::$costsLife` off: the death of a player-team companion costs no life and does not end the
  run. Tests: `tests/System/SquadSystemTest.php`.

### Tactical AI – senses, patrols, planner

Building blocks for enemies that act on their own. All numbers are the game's; the engine sets no limit by itself.
Order per tick: `AwarenessSystem`, `WaypointPatrolSystem`, the game's behaviour, `NavigationSystem`.

**Senses with a memory** (`Component\Awareness` + `System\AwarenessSystem`, `AwarenessSystemTest`). The successor of
`Perception` for games that want more than a flag (`Perception` / `PerceptionSystem` are unchanged; use one of the two
on an entity). States `Unaware → Suspicious → Alerted → Searching → Unaware`. Sight cone (`sightRange`,
`fieldOfView`, `alertFieldOfView`, `proximityRange`) raises `suspicion` by `nearGain`..`farGain` per second, 1 is the
alarm; noises (`Tactics\NoiseBoard::emit($position, $radius, $strength, $team)`, and shots via `Weapon::$noiseRadius`
without touching `Weapon::$shotsHeard`), damage and allies' calls (`callRadius`, not passed on) count too.
`lastKnownPosition` / `targetId` / `seesTarget` are what behaviour and planner read. `loseSightAfter` seconds without
contact turn the alarm into a search; `forgetAfter` seconds end it (0 = never, the default); `reset()` for
checkpoints. `AwarenessChanged` events. No random numbers, no threads: sight uses `Raycaster3D` on the World, spread
it with `sightEveryTicks` when there are many watchers.

**Waypoint patrols** (`Component\WaypointPatrol` + `System\WaypointPatrolSystem`, `WaypointPatrolSystemTest`; not the
one-axis `Patrol`). `points` as flat x, y, z, `waits`, `mode` loop / ping-pong / random (seeded), `speed`. Same
`group` name = one unit: the lowest living, unalarmed `slot` leads, the others keep a wedge formation (`spacing`),
the group goes on when all arrived (or after `regroupAfter`), turns to each other while standing, and every member
carries the route so another one can take over (a follower's own points are overwritten). `meetings[i]` names a
point where a patrol waits for another one (`meetTimeout`), both stand `meetSeconds` together (`PatrolsMet`);
`swapOnMeeting` on both exchanges the routes (relieving a post). An entity with an alarmed or suspicious `Awareness`
(or `Perception`), or `paused`, is stopped once, gets its own speed back and is left to the game. Paths: straight
lines by default, `walk: fn(Entity, Vec3)` for a path service the game ticks itself; `grid:` keeps formation places
off walls.

**Planner** (`Tactics\TacticalPlanner`, `TacticalPlannerTest`, `SightBoxesTest`): spots for one squad per request,
planned on worker threads with a fixed tick delay (`request` / `tick` / `flush`, like `NavPathService`); inline
without ext-parallel with the same answers in the same ticks. Workers get copies of the `NavGrid` and of
`SightBoxes` (`SightBoxes::fromWorld()`: box colliders as world boxes, triggers left out, turned boxes as their
bounds, no mesh or heightmap colliders). `TacticalQuery`: members (key, position, role or null), known threats,
observers (eyes), authored `candidates` and free sampling on rings around the threat, `seed`, shares for flank and
ambush, `expected` points for ambushes. Roles: `Cover` (hidden from the threat, with a peek), `Flank` (at
`flankAngle` or more from the squad's approach, both sides), `Ambush` (hidden from every observer, with a peek),
`Search` (spread around the last known position). `TacticalLimits` (min / max distance to the observers, excluded
rectangles, `hidden`, body heights and radius) applies to every spot; all are off by default. The answer is
`delayTicks` old: before something **appears** at a spot, check `TacticalLimits::permits($spot, $eyesNow, $boxes)`
again. Members for which nothing fits are missing from the answer.
One squad is one job, so a few workers are enough (pass `workers: 2` rather than one per core). Measured 2026-12-28
(`benchmarks/tactical-planner.php 150 8`: four members, four threats, 150 boxes, one request every 15th tick, PHP 8.5.12
CLI on 16 logical cores with other work running, 3 runs): main-thread time per tick inline -> threaded, mean
0.46-0.47 -> 0.035-0.037 ms, p99 11.0-12.5 -> 0.28-0.29 ms, no late worker.

### Pose clips — forward-kinematics figure animation (`PHPolygon\Animation` + `PosePlayer`)

A clip player for procedural figures built from parts (no skinning): the engine plays and blends, the
game owns the rig and every pose (`tests/Animation/PoseClipTest.php`, `tests/System/PosePlayerSystemTest.php`).

```php
PoseLibrary::registerRig('humanoid', (new PoseRig())
    ->joint('hip_r', null, new Vec3(-0.09, 0.95, 0.0))
    ->joint('knee_r', 'hip_r', new Vec3(0.0, -0.44, 0.0))
    ->joint('shoulder_r', null, new Vec3(-0.2, 1.42, 0.0), $armRest));
PoseLibrary::registerClip('work_lift', PoseClip::keyframes([
    [0.0, Pose::degrees(['shoulder_r' => [-20]])], [0.8, Pose::degrees(['shoulder_r' => [-75], 'knee_r' => [30]])],
    [1.6, Pose::degrees(['shoulder_r' => [-20]])]]));
PoseLibrary::registerClip('walk', PoseClip::procedural(0.9, true, fn (float $t): Pose => myGait($t)));
$root->attach($player = new PosePlayer('humanoid', ['hip_r' => $thighId, 'knee_r' => $calfId], seed: 7));
$player->playIdle(['idle_shrug', 'idle_look', 'idle_arms_crossed']);   // variants by seed + cycle
$player->play('walk', blend: 0.3); $player->speed = $agentSpeed / 1.3;  // walk cycle at walking speed
$player->play('work_lift', blend: 0.4);
```

- `PoseRig`: joints in FK order (parent before child; null parent = on the figure root), offset from the
  parent joint in its rest frame, rest orientation. `solve()` gives root-space position + rotation per
  joint: `rot = parentRot · rest · poseRot`, `pos = parentPos + parentRot · offset` (root joints: offset +
  pose root offset; a joint's pose translation is added to its offset, see below). That is the local transform of a part whose parent is the figure root and whose mesh
  origin sits at its joint (the flat part layout procedural figures use).
- `Pose`: rotation per joint relative to rest (missing = rest) + optional root offset (bob, sitting);
  `Pose::degrees(['joint' => [x, y, z]])` in `Quaternion::fromEuler` order; `Pose::blend()` slerps.
  **Translations** (sliding gates, pistons, trolleys): `new Pose(translations: ['leaf' => new Vec3(0, 2, 0)])`
  or `Pose::degrees($angles, $rootOffset, $translations)`, per joint in the parent's frame (root joints:
  the figure root's), added to the rig offset and lerped by `blend()` (missing = zero). In raw poses it is
  index 2 (joint => [x, y, z]), absent when no joint is translated; anything that copies or keys a raw pose
  must carry it (`SkinnedMeshRendererSystem::poseBytes()` does for the palette cache).
- `PoseClip::keyframes(keys, loop, smooth)` (lasts until the last key; repeat the first pose as the last
  key for a seamless loop; `smooth` = smoothstep per segment) or `PoseClip::procedural(duration, loop,
  closure)` for maths-driven motion like a speed-scaled gait. `PoseLibrary` holds rigs and clips by id.
- `PosePlayer` (component on the root): rig id, joint → part entity bindings, `play(clip, blend, speed)`
  (crossfade, smoothstep weight; the same clip keeps running), `playIdle(list)` (after every completed
  cycle the next variant from `crc32(seed:cycle)`, faded over `$idleBlend`), one-shots hold their last
  pose (`isFinished()`), `$speed` scales clip time. `$effect` / `$cullRadius` / `$maxDistance` as in
  signal motion; a frozen or finished figure costs no solve.
- `PosePlayerSystem` writes the bound parts' `Transform3D` position + rotation. The per-frame path works
  on plain arrays (`Pose::raw()`, `PoseClip::sampleRaw()`, `PoseRig::solveRaw()`, `Animation\QuatMath`):
  the object version cost twice as much.
- Instancing: the poses are ordinary child transforms. A drawer that re-reads the parts' world matrices
  every frame (non-static `DrawMeshInstanced`) draws any pose in one draw per mesh + material, the same
  way a walk cycle is drawn today; a cached or static instanced batch freezes them, and
  `MeshRenderer::$batchable` keeps every moved part as its own draw.
**Rigs and clips as data (`*.pose.json`, `PoseDocument`).** One file = one figure, so an editor can
author what a game plays:

```json
{"_version": 1, "id": "gate",
 "joints": [
   {"name": "frame", "parent": null, "offset": [0, 0, 0], "part": {"mesh": "gate_frame", "material": "steel"}},
   {"name": "leaf", "parent": "frame", "offset": [0, 1, 0], "rest": [0, 0, 0],
    "part": {"mesh": "gate_leaf", "material": "steel", "offset": [0, 0.5, 0]}}
 ],
 "clips": {"open": {"loop": false, "smooth": true, "keys": [
   {"time": 0},
   {"time": 1.5, "translations": {"leaf": [0, 2, 0]}, "rotations": {"frame": [0, 0, 0]}, "rootOffset": [0, 0, 0]}
 ]}}}
```

- `PoseAssetLoader::loadFile($path)` / `registerAll($dir, $onError)` register the rig as `<id>` and each clip
  as `<id>/<clip>` in `PoseLibrary` (ids and names: non-empty, not integer-like, ids and clip names without `/`).
  `PoseDocument::fromArray()/toArray()/fromJson()/toJson()/register()`.
- Validation is strict (unknown fields, parent order, unknown joints, key times not decreasing, vector
  lengths, finite numbers) and throws `InvalidArgumentException` naming the path
  (`clips.open.keys[1].rotations.leaf[2]`). `toArray()` validates its own result.
- Joints are listed parent first. `rest` is degrees (`PoseRig::jointDegrees()`), `restQuat` `[x, y, z, w]`
  keeps a rig built from quaternions; neither = identity. Angles round-trip exactly as authored. Saving throws
  `LogicException` for a procedural clip and for a pose built from quaternions (`Pose::authoredDegrees()` null).

**Skin weights as data (`*.skin.json`, `SkinDocument`).** The weights of one mesh against one rig. The document
names the mesh (`mesh.source` `asset` = a project mesh, `code` = a generator's mesh) and its `vertexCount`, and the
rig by `PoseDocument` id; it does not hold the mesh.

```json
{"_version": 1, "id": "arm_skin", "rig": "figure", "mesh": {"source": "asset", "name": "arm"},
 "vertexCount": 96, "fallback": "upperarm",
 "weights": [{"v": 40, "w": {"upperarm": 0.55, "forearm": 0.45}}, {"v": 41, "w": {"forearm": 1.0}}]}
```

- Sparse: an unlisted vertex binds with weight 1 to `fallback`. A listed vertex has 1 to 4 joints (what
  `SkinnedMeshData` carries), positive weights summing to 1, so what is saved is what is drawn.
- `SkinDocument::toSkinnedMesh($meshData, $rig)` refuses a mesh with another vertex count and a joint the rig lacks,
  then builds `SkinnedMeshData::fromInfluences()`. `SkinDocument::fromInfluences()` builds from a full per-vertex list
  and leaves out fallback-only vertices. `SkinAssetLoader::loadFile/saveFile` (suffix `.skin.json`) name the file in errors.
- `part` (optional per joint: mesh id, material id, offset in the joint's frame) is read by
  `PoseFigure::spawn($world, $document, $position, $rotation, $clip)` (after `register()`): root with
  `PosePlayer`, one bound child per joint, the `MeshRenderer` on the joint or, with an offset, on a child of it.
- `PosePlayer::$bindings` (like `SkinnedMeshRenderer::$poseEntityId`) are entity ids: serialised as plain
  numbers and NOT remapped by `PrefabInstantiator`, `WorldImporter` or `JsonSceneLoader`, so after loading
  into another World they point at the wrong entities. Spawn figures from the document or rebind after load.

- Measured 2026-11-03 (PHP 8.5.5 CLI, dev machine, `benchmarks/micro/System/PosePlayerBench.php` driven
  by a plain loop, median of 5 × 2000 updates): 10 figures × 14 joints, a crossfade always running on half
  of them: 0.50 ms per update without OPcache, 0.20 ms with tracing JIT. Same loop, signal motion bench
  0.38 / 0.17 ms, 10 waypoint walkers 0.08 / 0.03 ms. Transform propagation and drawing of the moved
  parts come on top and are not in these numbers.

### Camera flights — cinematic fly-bys (`PHPolygon\Camera`)

Pure, headless-testable path math plus a small state machine; the game owns the camera and applies each
pose to it (`tests/Camera/CameraFlightTest.php`).

```php
$flight = CameraFlight::orbitArc($landmark, radius: 60.0, height: 25.0, startAngle: 0.0, sweepAngle: M_PI, duration: 8.0);
// or CameraFlight::approach($from, $to, $lookAt, 5.0), or new CameraFlight($waypoints, $lookAtOrPerWaypointList, 10.0, CameraEasing::Smoothstep)
$player = new CameraFlightPlayer($flight, new CameraPose($pos, $yaw, $pitch), blendIn: 0.6, blendOut: 0.6);
$player->start();
// per frame:  $pose = $player->advance($dt);  → $pose->position / ->yaw / ->pitch (or ->toQuaternion())
// Escape:     $player->cancel() (or skip());   → returns origin(), the exact pose the flight started from
```

- `CameraPose`: position + yaw + pitch in radians, the engine's convention: yaw 0 looks along -Z, positive
  yaw turns counter-clockwise seen from above, positive pitch looks up; `forward = (-sin yaw·cos pitch,
  sin pitch, -cos yaw·cos pitch)`, identical to `Quaternion::fromEuler($pitch, $yaw, 0)` applied to (0, 0, -1).
  `CameraPose::lookingAt($pos, $target)` / `anglesFor($dir)` convert a look target to yaw/pitch.
  Yaw is not wrapped (a flight circling its target never jumps); compare with `equivalentTo()`.
- `CameraFlight` (immutable): >= 2 distinct waypoints, one fixed look point or one per waypoint (spline-
  interpolated), duration, `CameraEasing` (Linear / Smoothstep / EaseInOut, default EaseInOut). Centripetal
  Catmull-Rom through the waypoints (C1, no loops), flown at constant speed before easing. `evaluate($t)` is
  a pure function of t in 0..1. Bad input (< 2 waypoints, coincident neighbours, duration <= 0, wrong look
  count, non-finite) throws `InvalidArgumentException`. `orbitArc()` angle 0 is the +Z side of the centre,
  positive angles go towards +X; the first/last segment of an arc can dip up to 0.5% inside the radius.
- `CameraFlightPlayer`: `poseAt($elapsed)` is pure, `advance($dt)` only accumulates time, so 60 and 144 fps
  agree. Timeline = blendIn + flight + blendOut (smoothstep blends from/to the origin, yaw the short way;
  0 = cut). Finish, `cancel()` and `skip()` all end exactly at `origin()` (yaw may differ from the last
  flight frame by whole turns only if the flight turned further than half a turn net). `start()` while
  running throws. Use EaseInOut or Smoothstep so the flight starts at rest after the blend-in.

### Camera flight chain — several flights as one shot list (`PHPolygon\Camera\CameraFlightChain`)

`new CameraFlightChain([['flight' => $f1, 'seconds' => 4.0], ['flight' => $f2, 'seconds' => 3.0, 'blendIn' => 0.8]])`.
Each segment has its own duration (the flight's own duration is ignored; `evaluate(local / seconds)`), and a
`seconds` longer than the flight needs rests on the last pose. `blendIn` 0 = cut; otherwise the first
`blendIn` seconds glide (smoothstep, yaw the short way) from the previous segment's final pose. Pure:
`poseAt($elapsed)` (clamped to 0..`totalDuration()`), `segmentAt($elapsed)`, `segmentStart($i)`.
Tests: `tests/Camera/CameraFlightChainTest.php`.

### Beat schedule — a timeline that holds for spoken lines (`PHPolygon\Timeline`)

`new BeatSchedule([new Beat('intro', group: 1, key: 'voice.line1', minSeconds: 3.0), ...], $lineSeconds, leadIn: 0.15, tail: 0.45)`.
A beat with a key is as long as `leadIn + lineSeconds[key] + tail`, never below its minimum; beats without a
key (or with an unknown length) use the minimum. Pure value object, no clock: `at($t)` (id, group, key,
start, len, local, p), `start/length/end($id)`, `groupStart($group)`, `beatOfKey($key)`, `voiceCues()`
(key => start of the line), `total()`. The game supplies the real clip lengths per language. Tests:
`tests/Timeline/BeatScheduleTest.php`.

### Subtitles (`Timeline\SubtitleTrack` + `UI\SubtitleBox`)

`SubtitleTrack` says which line belongs to a moment, `SubtitleBox` draws it; both take time from the game (no
clock of their own) and neither knows a language.

```php
$track = SubtitleTrack::fromSchedule($schedule, $clipSecondsOfThisLanguage);   // or new SubtitleTrack([new SubtitleCue($key, $start, $seconds)])
$cue = $track->at($seconds);                                                   // null between lines
if ($cue !== null) {
    $box->draw($renderer, $locale->get($cue->key), 0, 0, $width, $height, $cue->progress($seconds), $ui->textScale());
}
```

- `fromSchedule()`: a line starts at its voice cue and lasts as long as the clip passed here, which may be shorter
  than what the schedule was built from (one shared timeline for several languages). Without a known length, as
  with no voice files, it stays until its beat ends.
- `SubtitleBox`: bottom centre of the area, wrapped (`WrappedText`), on a background, in the renderer's units. More
  lines than `maxLines` (2) become pages, each shown for its share of the characters (`progress`). Only the font
  follows `TextScale`; width, margin and padding stay. Changes no renderer state and uses the font that is set.
- The engine has no "subtitles on" setting: a game decides whether to draw.

### Passing track (`Motion\PassingTrack` + `Motion\SegmentRing`)

A ride in which the vehicle stands still and the world passes it: the player walks and looks around as on any
floor, and no floor that moves or carries a character is needed.

```php
$track = new PassingTrack(new Polyline($points), frame: PassingFrame::Heading, wheelbase: 4.0);
$ring  = SegmentRing::fitted(count: 12, longestSegment: 8.0, behind: 24.0, from: 0.0, to: $track->length());

$view = $track->at($travelled);                       // per frame
foreach ($ring->slots($travelled) as $slot) {         // pooled pieces, modelled from their origin along +Z
    [$position, $rotation] = $track->piece($slot->distance, $ring->segmentLength());
    // write $view->point($position) and $view->turn($rotation) to the piece of $slot->slot; hide if !$slot->visible
}
```

- The path is what the vehicle travels, authored where things stand at `restAt` (default: its end). At that
  distance the view is the identity, so the scenery ends up exactly where it was built.
- `PassingFrame`: `Heading` (default) turns the world with the path and keeps the vehicle level, also on a slope;
  `Fixed` only slides; `Full` also takes the slope out. `wheelbase` 0 turns at once at each corner of the path.
- Beyond either end the path runs on straight; the ring hides pieces outside `from`..`to`. Pieces are counted from
  `from`, and one that reaches past `to` is hidden: use `SegmentRing::fitted()`, or a length that divides the
  stretch.
- Not `SignalTrack` with `TrackEnd::Loop`: that moves items along a path in time, as world state. Here everything is
  a function of one distance, moves against the vehicle and comes to rest exactly where it was authored.
- Buildings that stand once (a station) are not ring pieces: pass their authored position and rotation through the
  same view, or put them under one parent and move that.
- A slot keeps its stretch until it jumps a full ring (`RingSlot::$index` changes). The jump is a teleport: keep
  it out of sight (`count`, `behind`), a renderer with motion vectors sees one frame of fast motion.
- Colliders are not part of this: the vehicle's own stay put, the passing scenery has none.

### Orbit camera — free view around a target (`PHPolygon\Camera`)

The same shape as the flights: pure, headless-testable classes, the game owns the camera and pushes
`SetCamera` (`tests/Camera/{OrbitCamera,CameraPointerControl,SmoothGroundView}Test.php`). Not a component or
system; `IsometricCamera` / `IsometricCameraSystem` stay the ECS route for a fixed orthographic view.

```php
$camera  = new OrbitCamera(new OrbitCameraConfig(fov: 40.0, minDistance: 5.0, maxDistance: 120.0), distance: 40.0);
$pointer = new CameraPointerControl(new CameraPointerConfig());

// per update:
$camera->setSubject(new OrbitSubject($center, $halfX, $halfZ, rise: 6.0, margin: 2.0, homeYaw: 20.0)); // optional
$camera->fit();                      // only when the subject is a NEW one
$camera->setViewArea($freeRect);     // screen space left free by panels; null = whole viewport
$camera->setBounds($subject->groundBounds(30.0));
$camera->setGroundHeight($floorY);
$camera->update($dt, $width, $height);

// per rendered frame, render phase: SetCamera first, then the pointer
$view = $camera->viewMatrix();
$projection = $camera->projectionMatrix($width, $height);
$commands->add(new SetCamera($view, $projection, $camera->consumeCut()));
$click = $pointer->update($camera, $input, new ScreenPointUnprojector($view, $projection, $width, $height),
    overUi: $overPanel, pixelScale: $uiScale, canGrab: $notClaimedByAnEditor, view: $screenId);
```

- Angles in degrees. Yaw as `CameraPose` (0 looks along -Z, counter-clockwise seen from above, kept in
  [0, 360)); pitch is the elevation of the eye, positive looking down = `-CameraPose::$pitch`. `pose()`
  gives the `CameraPose`, e.g. as the origin of a `CameraFlightPlayer`.
- `zoomBy(steps, ?anchor)`, `pan(dx, dz)`, `orbit(yaw, pitch)` (at once), `rotate(steps)` / `tilt(steps)`
  (smooth), `toggleTopView()`, `centerOn()`, `fit()` / `isFitted()`, `snapTo()` (start where another camera
  stands, then fly), `forgetHistory()` (next update jumps), `eye()`, `target()`, `groundRight()` /
  `groundForward()` (for keyboard panning). Every limit, step and rate is in `OrbitCameraConfig`.
- Framing holds while nobody zoomed, panned or centred; turning and tilting keep it. A framed distance may
  exceed `maxDistance`. Bounds apply in `update()`, so a pan can leave them until then.
- Pitch limits must lie strictly inside (-90, 90): `lookAt` with up (0, 1, 0) has no basis straight down.
- The anchor of a zoom stays on its pixel only when it lies on the plane at the target's height and yaw,
  pitch and height are at rest. An anchor farther than `anchorReach` x distance from the centre is ignored.
- `consumeCut()` reports jumps only. A `CameraCutDetector` on the eye would report a cut on every fast drag
  of a distant orbit camera (the eye travels past its 5 unit threshold) and reset temporal history. A switch
  from another camera is the caller's to flag.
- Viewport size, view area, pointer position and unprojector must share one coordinate space (window units).
- **Open limit:** the view area shifts the projection (`projection[2][0]` / `[2][1]`, off-centre frustum).
  The vio SSAO, SDF-AO, SSR and bounce / contact passes rebuild view positions from `u_proj00` / `u_proj11`
  alone, i.e. as if it were centred (read from the shaders, not measured).
- `GroundCamera` (zoom, pan, ground height) and `OrbitingCamera` (+ orbit) are what `CameraPointerControl`
  drives; a game's own orthographic map camera implements the first and can build on `SmoothGroundView`.
- `CameraPointerControl::update()` once per rendered frame (press edges, wheel). Buttons, modifier keys,
  threshold, sensitivity and wheel cap are `CameraPointerConfig`; defaults: left pans and clicks, right
  orbits, middle pans at once and orbits with Shift. A drag ends when the camera or the `view` key changes.

---

### Physics queries — rays and line of sight

`Raycaster3D` answers two kinds of question:

- `raycast()` / `raycastAll()` — nearest / all hits with point, normal and
  distance. Box colliders only; recomputes each box's world AABB from its
  `Transform3D` on every call, so it works without a `Physics3DSystem`.
- `segmentBlocked(World, Vec3 $from, Vec3 $to): bool` — occlusion only ("is
  anything solid between these points?"), meant for per-frame use (line of
  sight, camera/anchor checks). Tests mesh colliders and boxes (rotated ones
  exactly, via their triangles) against the data `Physics3DSystem` already
  caches on them (`MeshCollider3D::$bvh`, `BoxCollider3D::$cachedWorldAabb` /
  `$bvh` / `$cachedRotated`) — it never transforms or rebuilds anything (a turned box's 12-triangle tree is built by
  `BoxCollider3D::worldBvh()` on first use, a deferred mesh BVH on first reach). Boxes come from the `BoxColliderIndex` grid
  when the world has a physics system (see "Box-collider index").
  Triggers never block, a box containing `$from` does not block, touching a
  surface counts, heightmaps are ignored, and a collider the physics system has
  not processed yet is invisible to it.

The segment primitives behind it are public: `CollisionMath::segmentIntersectsTriangle()`
(double-sided Möller–Trumbore on [0, 1]) and `CollisionMath::segmentIntersectsAabb()`
(slab test). Do not reimplement either in a game.

**What a character stands on.** `CharacterController3D::$groundEntityId` is written by
`Physics3DSystem` at every place that sets `isGrounded` (swept landing and resting probe,
box overlap and step lift, mesh and rotated-box contact and step lift, heightmap) and
cleared with it, so null while airborne is the same fact as `isGrounded = false`. When
several surfaces ground a character in one tick, the one that set the final height wins.
Triggers never ground anything, so a floor switched to `isTrigger` is gone from the next
tick. Null while grounded = the bare ground plane, which is no entity; a floor level with
the plane stays the ground. Game systems that set `isGrounded` themselves after the physics
leave the id at the last tick's value until the next one.

`Physics\GroundProbe::under(World, CharacterController3D): ?GroundHit` turns that id into
`GroundHit(entityId, ?meshId, ?materialId)`: the mesh of the solid `MeshCollider3D`, else of
the `MeshRenderer`; the material of the `MeshRenderer`. Null in the air, on the bare plane,
and for a floor that was destroyed or became a trigger since the tick (the id can be a tick
old, depending on where the caller runs). It searches nothing, so it costs the same in any
world; a heightmap or an invisible box comes back with null ids and the game decides. It
answers for characters only. A surface without a collider (a decal path on a collider plate)
is invisible to it, as it is to the physics: the game checks those first.

### Character collision – boxes, triangles, steps

How `Physics3DSystem` moves a `CharacterController3D` (`Physics3DBoxCollisionTest`,
`Physics3DStepAssistTest`, `Physics3DWalkabilityTest`, `Physics3DGroundEntityTest`,
`CollisionMathTest`, `OrientedBoxTest`):

- **Which boxes are rotated:** any box whose rotation has |x|, |y| or |z| above 0.001 (about
  0.1 degrees) collides as a solid `Physics\OrientedBox` (centre, unit axes, half extents, cached
  on `BoxCollider3D::$cachedOriented`); only the rest as an AABB. A slightly turned long box must
  not collide as its hull, which is metres deeper than the box. `capsulePush()` measures the true
  distance outside and, with the segment inside, takes the box axis that frees it soonest, so a
  position jump past a face comes back out at any angle. `surfaceAt(x, z)` is the walkable top for
  landings, `topNear(x, z)` the top where a capsule touching the side would step on (a tilted
  board's near end, not its hull). The 12 triangles stay in `BoxCollider3D::$bvh` for
  `Raycaster3D::segmentBlocked()` only. It looks at the box's OWN rotation: a box turned only
  through a parent still collides as its world AABB.
- **Capsule against triangle:** `CollisionMath::capsuleVsTriangle()` measures the true
  distance between segment and triangle (`closestSegmentTriangle()`: a segment end or a triangle
  edge, unless the segment pierces the face). It stays per triangle, so beside the diagonal of a
  wall quad one triangle reports a slanted edge contact. `resolveMeshCollisions()` therefore works
  each iteration deepest contact first and asks every further one again from the new position:
  the face contact wins, nothing creeps up the wall, and the BVH order decides nothing.
- **Boxes thinner than a stride:** `resolveAABB()` pushes the whole way out on the side of the
  capsule's centre, not by the size of the intersection (at most the box's thickness: a 6 cm door
  leaf gave back 6 cm per tick, and 8 cm per tick walked through it). The centre has to stay on its
  side, so a stride must stay below the capsule's radius; a game with long ticks splits them.
- **Box steps** lift on contact when the rise is within `stepHeight`. Before that,
  `StepAssist::bodyFitsAt()` checks the raised capsule, from the step height above the tread up to
  the head: a contact there refuses the lift if it would push the body down or back the way the
  step pushes it. A side wall the capsule is still pressed into pushes neither, and whether it was
  resolved yet depends on collider order, so it must not decide. Lower parts are further steps, so
  box stairs work; rotated boxes do the same at `topNear()`.
- **Beams below head height:** a contact that would push a grounded capsule down has no way out,
  the floor is there. It becomes the level push that keeps the same contact distance
  (`pastBeamEdge()`, for AABBs `outOfBeamSideways()`), so the capsule stops at the beam's edge. A
  fast walker that passed the edge within one tick goes back to `settledPosition`, if it was clear
  of the shape there. In the air the push stays as it is (a jump into a ceiling), and a character
  already standing under a flat low ceiling is not held.
- **Steps on meshes** (`Physics\StepAssist::climb()`): mesh collision only pushes the shortest
  way out, so an edge blocks however low. After the tick, a character that wanted to walk and got
  less than 45 % of it is probed for a floor within `stepHeight` along the way ahead, in 5 cm
  steps to at least 5 cm past the capsule wall; usually no triangle lies in that band and nothing
  further runs. It must be grounded, or wedged and not rising: between two nosings of a narrow stair
  each edge pushes too steeply to count as floor (`MIN_WEDGE_NORMAL_Y`). A tread has
  normal.y ≥ cos(`slopeLimit`), never below 0.5; of several in a column the lowest counts. It is
  taken if the column has headroom, the rise counted from the real ground (under the capsule, centre
  to leading side) stays within `stepHeight` and the body fits all the way there. That last check
  starts one step height above the tread like `bodyFitsAt()`: lower things are further steps. A
  floor that starts under the feet is a ramp, not an edge: only this frame's way up it. Beyond
  `slopeLimit` the assist does nothing, but the capsule's push along the face still slides it upward
  at cos² of the walking speed up to the 60 degrees where `isGrounded` ends. Sets `isGrounded` and
  `groundEntityId`. `stepHeight` below 0.06 m switches it off.
- **Steps do not make anybody faster:** the lift ends just past the edge, 1 cm of overhang, which
  still carries the character about its radius ahead in one tick. That excess over the way it
  wanted to walk is `CharacterController3D::$stepDebt`, taken off the next ticks' walk in that
  direction; standing still or turning away forgives it. Over a second the distance stays within
  1 % on single edges; on stairs narrower than the capsule it ends below that (measured up to 9 %
  over 4 s at r = 0.4).
- **Wanted movement** = what game code added to the position since the last tick
  (`CharacterController3D::$settledPosition`, the end of the last tick) plus horizontal velocity × dt.
  Under 0.5 m/s it is standing, over 1 m in a tick a warp; both stay out. Nothing runs for those, so a
  crowd at rest costs one comparison each.
  A wrapper calling `update()` several times per frame is fine: every call sees its own part.

### Box-collider index – what `Physics3DSystem` costs per tick

`Physics3DSystem` no longer scans every `BoxCollider3D` each tick. `Physics\BoxColliderIndex`
(`BoxColliderIndexTest`, bench `benchmarks/physics-static-colliders.php`) keeps the collision data of every
box (aligned: AABB; turned: `OrientedBox`; the 12-triangle BVH for `Raycaster3D::segmentBlocked()` is built lazily by `BoxCollider3D::worldBvh()`, see below) and an
XZ grid over it (cell 8 m, `BoxColliderIndex::CELL_SIZE`). Per tick `physics.collect` is `sync()`: drain
the changes, nothing else. A character asks the index for the boxes near it (`boxesIn()` / `rotatedIn()`:
footprint touching an XZ rectangle), and so does every `StepAssist` probe.

- **What counts as a change:** an assignment of `Transform3D::$worldMatrix` (it has a set hook that marks the
  entity in a sink, `Transform3D::watchWorldMatrix()`, bound by the index for collider entities only: the
  matrix is the identity the old cache keyed on, and `Transform3DSystem`, doors, `StepAssist` and games all
  write it by assignment, with or without a `Transform3DSystem`); attach/detach of a `BoxCollider3D` or a
  `Transform3D` (through `World::observe()`, so destroy and `clear()` count); dormancy
  (`World::dormancyVersion()`, bumped by `setEntityDormant()`): that rebuilds the index once, because it fires no
  attach and a woken entity lands at the END of the pool.
- **`isTrigger` is not a change.** Triggers stay in the index with their caches built; the flag is read per
  candidate at query time. Flipping 1,500 colliders between trigger and solid costs nothing and needs no
  prewarm in a game. The price: the caches of triggers are built in the first
  tick, not at the flip.
- **Order is behaviour.** Resolution is sequential (each push moves the capsule for the next box), so queries
  return candidates in pool order (attach order, a woken entity last). The AABB loop in `resolveCharacters()`
  queries the area `radius + QUERY_REACH` (2 m) around the character and repeats the query from the new spot,
  continuing after the box just handled, when a push carried it further than `QUERY_REACH` (a thick box is
  pushed out of the whole way): the result is that of testing every box.
- **Boxes without a component** (`setStaticBoxes(list<{entityId, min, max}>)`, an empty list clears it): one
  static layer next to the ECS entries, used by `Physics3DSystem` for the region of its `CellColliderGrid` (see
  `setColliderSource()`). `boxesIn()` returns them after the ECS boxes, in the order given (sequence numbers from
  `STATIC_SEQ_BASE`), found by a linear XZ test, so the layer is meant for a region, not a world;
  `boxesIn(..., withStatic: false)` leaves them out (the void guard and the push-out read the grid itself, the
  layer still holds the last tick's region then). They are no triggers, no `segmentBlocked()` candidates, not
  turned boxes and not in `stats()`.
- **Oversized boxes** (more than `MAX_CELLS` = 64 grid cells: a floor slab) are not put into the grid but
  returned by every query.
- **`new Physics3DSystem(broadphase: false)`** makes every character test every box, in the same order: the
  behaviour before the index. For comparing results (the equivalence test runs random worlds both ways and
  asserts identical positions, velocities, `isGrounded` and `groundEntityId`) and for ruling the grid out.
- **The BVH of a turned box is lazy:** `BoxCollider3D::worldBvh()` builds the 12-triangle tree from the world matrix
  the caches were made from, on the first `segmentBlocked()` that reaches the box; a move drops it (`bvh = null`).
  Only `Raycaster3D` reads it, so moving a turned box no longer pays for it: index sync per moved turned box
  103-105 us -> 20-22 us (2026-11-26, PHP 8.5.12, no GPU, 3 runs, 2,000 turned boxes moved 10 times each; at
  8,500 boxes with 8 % turned `benchmarks/scenarios/BoxColliderQueries.php` gives 20.7-23.0 us). Read it through
  `worldBvh()`, not `BoxCollider3D::$bvh` (null until asked).
- **Line of sight uses the index:** `Raycaster3D::segmentBlocked()` finds the index of the world's physics system itself
  (`BoxColliderIndex::forWorld()`, a weak per-world registration made when the index binds; or pass one as the 4th
  argument) and asks `segmentCandidates($from, $to)`: the boxes in the grid cells the segment passes through, plus
  the oversized ones. The tests are the same caches as before (`cachedWorldAabb`, `worldBvh()`), so the answer is
  identical (`Raycaster3DSegmentBlockedTest` compares it with the full scan on random fields, mutation-checked).
  The pool is walked as before when no index exists, when it is the `broadphase: false` one, or while it is behind
  the world (`isCurrentFor()`: an entity went dormant or woke since its last sync). Measured (2026-11-26, PHP 8.5.12,
  no GPU, 3 runs, `benchmarks/scenarios/BoxColliderQueries.php`, 8,500 boxes, 8 % turned, 2,000 camera-length segments,
  1,122 blocked either way): 1.22-1.53 ms -> 0.014-0.017 ms per `segmentBlocked()`.
- **Not covered:** `MeshCollider3D`s are still collected per tick (one matrix-identity check each); mesh colliders in
  `segmentBlocked()` are still all asked (a root-bounds miss each, 214 of them cost little).
- **Measured** (2026-11-25, PHP 8.5.12 CLI, `benchmarks/physics-static-colliders.php`, 8,500 boxes, 8 % turned,
  1 walking + 1 standing character, 3 runs each, no GPU): tick 7.6-8.6 ms -> 0.045 ms
  (`physics.collect` 2.9-3.2 ms -> 0.001 ms, `physics.resolve` 4.4-5.1 ms -> 0.04 ms); one tick flipping
  1,500 colliders to solid 46-60 ms -> 0.06-0.12 ms; first tick 150-270 ms -> 185-205 ms (it now also builds
  the caches of the 1,500 triggers). With 40 % turned boxes the flip took 83-87 ms before and 0.06 ms after.

### Collider BVH – packed triangles, lazy build

`Physics\BVH` (`BVHTest`, `Physics3DLazyMeshBvhTest`, bench `benchmarks/scenarios/BvhMemory.php`) keeps its
triangles as ONE packed string (nine doubles each, leaf order) instead of an object graph per triangle
(`Triangle` + 3 `Vec3` + normal = ~600 B). `query()` still returns `Triangle` objects: made on first use from the
packed doubles (the exact values that went in, so every downstream answer is identical to the old tree; the tests
compare against a copy of the old class, `tests/Physics/Fixtures/LegacyBvh.php`, for the returned triangles in
order, segment and capsule tests) and kept in a cache whose budget is 20,000 objects (~12 MB) summed over ALL trees
(when it is spent, every tree drops its cache at its next query); `StepAssist` therefore compares the tread triangle by value, not identity). The build passes id lists
down the recursion instead of splicing one big array: O(n log n) (the old in-place reorder was quadratic: 200k triangles
took 47-65 s).

- **`BVH::fromMesh($vertices, $indices, ?Mat4 $world = null, bool $dropDegenerate = false)`** builds straight from
  `MeshData` arrays; with `$world` each vertex is moved once, with `$dropDegenerate` flat triangles are left out (what
  `Triangle::isDegenerate()` said). `Physics3DSystem` builds mesh colliders this way (no Triangle list in between).
  `BVH::build(Triangle[])` is unchanged for callers.
- **`new Physics3DSystem(lazyMeshBvh: true)`** (default false: build in the first tick, as before): a `MeshCollider3D`
  gets `BVH::deferred()` – the world AABB of the mesh's local bounds, padded – and builds its tree the first time a
  query reaches that box. A collider nobody comes near costs one bounds pass over its vertices and nothing else
  (`BVH::isBuilt()` tells). Query results are identical; the build moves to the first approach, one collider at a
  time (a collider of 2,600 triangles builds in ~12 ms). `Raycaster3D::segmentBlocked()` builds a deferred tree when
  its segment reaches it.
- **Measured** (2026-11-26, PHP 8.5.12 CLI, no GPU, 2 runs each): 167 mesh colliders of 2,592 triangles (432,864 in
  total): old tree build 5.05 s, retained 279.3 MB (677 B/triangle); packed tree 2.0 s, 58.3 MB (141 B/triangle), peak
  during the build 59.1 MB (old 280.2 MB). One mesh of 200,978 triangles: old 47-65 s / 637 B per triangle retained,
  packed 1.9-2.0 s / 136 B (`BvhMemory.php 200000 mesh`). 423,200 triangles in one mesh: 3.4-4.0 s, 139 B/triangle.
  The first 200 character-sized queries on a fresh tree cost 22-37 ms in total (objects made on first touch) against
  2.3-5.9 ms with the old always-resident objects; repeated queries hit the cache.

### Collider trees in worker threads – `Physics\BvhPrebuild`
A scene usually knows its collider meshes long before the world exists. `add($key, $mesh, $offset)` hands one to a
worker, `take($key, $mesh, $offset)` returns its tree (waiting if need be), `stop()` frees the threads. The tree is
the one `BVH::fromMesh()` builds on the main thread. `take()` answers null (build it yourself) without
`ext-parallel`, for a failed job, for a mesh registered anew since, or for another offset. Moving a tree between
threads costs little next to building it (457k triangles in 163 meshes: serialize 0.42 s in the worker, unserialize
0.15 s on the main thread, build 2.2 s; measured 2026-12-27).

### Procedural geometry — code-driven worlds

**PHPolygon does not use external 3D model files.** All geometry is generated
programmatically in PHP. This is a core design principle, not a limitation.

The `ProceduralMesh` system generates vertex/index buffers from PHP:

```php
// Primitives — generate and register once, draw many times
MeshRegistry::register('box_1x1x1',    BoxMesh::generate(1.0, 1.0, 1.0));
MeshRegistry::register('cylinder_r1',  CylinderMesh::generate(radius: 1.0, height: 2.0, segments: 16));
MeshRegistry::register('sphere_r1',    SphereMesh::generate(radius: 1.0, stacks: 12, slices: 16));
MeshRegistry::register('plane_10x10',  PlaneMesh::generate(10.0, 10.0));

// Composite geometry — buildings, terrain, districts from code
MeshRegistry::register('building_php', BuildingMesh::generate(
    floors: 4, width: 6.0, depth: 5.0, style: BuildingStyle::Industrial
));
```

Procedural mesh generators live in `src/Geometry/`. They return a `MeshData`
value object (vertices, normals, UVs, indices) that the backend uploads to the GPU.
Meshes are uploaded once and referenced by string ID. Instance-drawing
(`DrawMeshInstanced`) is used whenever the same mesh appears multiple times in a scene.

**Organic shapes — `LatheMesh` vs. `EllipseLoftMesh`.** `LatheMesh` revolves a
profile about Y (round sections only). `EllipseLoftMesh::generate(list<LoftRing>,
segments, capBottom, capTop, capSteps)` lofts a smooth skin through cross-sections
given bottom to top: each `LoftRing(y, xPos, xNeg, zPos, zNeg, cx, cz)` reaches its own
radius in each of ±X/±Z around an off-axis centre, blended without a crease
(the outline stays inside the radii up to a 3:1 ratio between opposite radii). Ends
close with rounded caps (`cap* = 0` → flat lid). Winding matches `LatheMesh`, the UV
seam shares its normal. Use it for anatomy (a calf fuller behind, a thigh with a front
bulge), shoes, bottles, handles; turn it with a transform to loft along X/Z.
`MeshData::mirrored(axis)` reflects a mesh and reverses the winding — a left part from
a right one without the mesh turning inside out.

**Latitude zone of a sphere – `SphereZoneMesh`.** `SphereZoneMesh::generate(radius, latFrom, latTo, rows, segments, offset = 0.0)`
builds the band between two latitudes (radians, 0 = equator, +PI/2 = +Y pole; either order) as a surface to paint on.
`offset` lifts it outward along the sphere normals. UVs: `u = 1 - j / segments` (text painted on the zone reads
left to right, not mirrored, seen from outside), `v = row / rows` (0 at `latFrom`). Normals outward, winding CCW from
outside (no back faces), seam column duplicated with identical positions. A pole row collapses to a point and its
degenerate triangles are left out (`segments` fewer per pole). Pure and deterministic.

**Shipping containers and rubble heaps.** Two generate-once, instance-often props; both pure, deterministic,
worker-safe, planar UVs in metres, tangents. `parts()` returns named pieces for separate materials, `generate()` merges.
- `ShippingContainerMesh::generate(length, height, width, corrugationPitch = 0.278, corrugationDepth = 0.036, uvScale)`:
  length along X (doors at +X), origin at the middle of the underside, outer bounds exact (stack by adding the
  height). Constants `LENGTH_20FT`/`LENGTH_40FT`/`WIDTH`/`HEIGHT_STANDARD`/`HEIGHT_HIGH_CUBE`. Parts `walls`, `doors`,
  `frame`, `castings`, `hardware` (locking bars, keepers, handles). 768 triangles (20 ft), 1120 (40 ft), 368 with
  `corrugationPitch: 0` (distance LOD). No interior.
- `RubbleHeapMesh::generate(radius, height, seed, blocks = 28, slabs = 8, beams = 4, segments = 16, rings = 4, uvScale)`:
  mound plus broken blocks, slab fragments and beams resting on it; nothing beyond `radius` or above `height`, pieces
  sink slightly into the ground (y = 0). Parts `mound`, `blocks`, `slabs`, `beams`, each on its own `Rng` stream.
  688 triangles for radius 3, height 1.5, seed 0. Generate a few seeds once and instance them.

**Bent and fused organic shapes (`TubeLoftMesh`, `Implicit\*`, `MeshDecimator`, `Hand\HandMesh`).**
- `TubeLoftMesh::generate(list<TubeStation>, Vec3 $up, segments, capStart, capEnd, capSteps)`:
  the bent counterpart of `EllipseLoftMesh`. Every `TubeStation(center, sidePos, sideNeg, up,
  down, boxiness)` has its own centre and radii; `$up` fixes the roll and must never run along
  the path; `boxiness` > 0 squares the section (soles, nails). Same winding as `LatheMesh`.
- Where several masses must be ONE skin (a hand, a branching joint) merged tubes leave jagged
  intersection lines. Sample them instead: `Implicit\DistanceGrid(origin, max, cell)` +
  `addTube()`, `smoothUnion(other, radius)` / `union(other)` over `blank()` copies of the same
  lattice, then `Implicit\SurfaceNets::generate($grid)` (closed, lathe winding) and
  `MeshDecimator::decimate($mesh, $triangles)` (quadric-error edge collapses that keep the
  topology; `MeshSimplifier::cluster()` stays the coarse distance proxy).
- `Hand\HandMesh::generate(HandShape $shape, int $triangles = 2600)`: palm with thenar and
  hypothenar pads, jointed fingers and thumb as one skin, nails as geometry on top (the
  budget is the skin's). `HandShape::relaxed($length, $girth, $curl)` is the adult preset.
  `withCuff($stations, $up)` grows a wrist stub into the skin: give it the forearm mesh's cross-sections
  and let it cross that surface at a shallow angle, so the joint shows no step.
  Frame: wrist at the origin, fingers -Y, palm +X, thumb +Z (a right hand; `mirrored()` =
  left). **Costs several seconds of CPU**: bake it into a mesh asset or cache it, never build
  it per frame or per figure.
- `MeshData::withSmoothNormals()` recomputes area-weighted normals (drops tangents).

**Procedural geometry kit (pure, thread-safe, no static state, no GPU).** For hard-surface
prefabs (facades, balustrades, ribs, trims); all return `MeshData` with tangents, all UVs
are world metres. Run them inside a worker freely (they skip `PerfProfiler::section`,
unlike older generators, to stay free of shared state).
- `MeshData::bounds()` -> `['min' => Vec3, 'max' => Vec3]`.
- `PolygonExtrude::generate(list<Vec2> $outline, float $depth, list<list<Vec2>> $holes = [], capFront, capBack, uvScale)`:
  prism along +Z (z 0..depth), any input winding, hole walls = inner faces; caps by
  ear clipping with hole bridging. Input must be simple; holes inside, not touching.
- `WallWithOpenings::parts()/generate(w, h, thickness, list<WallOpening>, uvScale)`: slab
  x 0..w, y 0..h, z 0..thickness (front = +Z), openings cut through (real reveals,
  optional arch via `archRise`), optional sill/lintel ledges as separate parts
  (`['wall','sills','lintels']`). Openings must not overlap/touch each other nor touch the
  top edge. Opening kinds: rectangle (+ arch), **floor-level notch** (`y = 0`: doors,
  shopfronts; spliced into the outline, may also touch the left/right edge, no sill) and
  **ring** (`WallOpening::ring(list<Vec2>)`, `WallOpening::circle(cx, cy, r, sides)`; a
  polygon/porthole hole, strictly inside; sill/lintel use its bounding box). The slab stays a
  closed manifold with metric UVs for all kinds. `WallOpening::isFloorLevel()`.
  `PolygonExtrude::generate(..., uvScale, string $axis = 'z')` extrudes along 'x'|'y'|'z'
  (built along Z, then `MeshData::axisRotated(2, to)`: outline (x, y) becomes (y, z) for
  'x', (z, x) for 'y'; proper rotation, winding/normals stay outward).
- `RoundMesh::cylinder(radius, length, axis = 'y', sides, caps, uvScale)`, `::sphere(radius,
  stacks, slices, axis, uvScale)`, `::lathe(list<Vec2> profile, segments, axis, uvScale)`,
  `::torus(major, minor, tubularSegments, radialSegments, axis, uvScale)`: pure (no
  PerfProfiler, worker-safe), centred, outward winding (positive signed volume), metric UVs
  (u = metres around at the vertex radius, v = metres along the surface), tangents. The old
  Cylinder/Sphere/Lathe/TorusMesh are unchanged (and their winding is not uniform: cylinder
  and sphere come out negative by signed volume, box and torus positive; RoundMesh is
  positive everywhere).
- `MeshData::mergeTransformed(list<[MeshData, Mat4]>, bool $computeTangents = true)`: batch
  place + merge (cofactor normal matrix instead of a 4x4 inverse per part, no intermediate
  meshes); equals `merge(...transformed())`; tangents recomputed once if every part has
  them. Measured (300 small parts, median of 15, PHP 8.5.5 Windows, 2026-11-12): old
  transformed+merge 8.8 ms vs new 6.1 ms without tangents; with tangents 20.7 ms (old +
  `withComputedTangents`) vs 18.3 ms - tangent computation dominates, skip it when unneeded.
  `MeshData::axisRotated(from, to)` / `axisIndex('x'|'y'|'z')`: cyclic axis rotation.
- `Profile::rect/chamferedRect/roundedRect/circle/archedRect` + `Profile::chamfer()/round()`
  (corner softening of any ring): cross-sections for `PolygonExtrude` and `SweepMesh`.
- `BevelBoxMesh::generate(w, h, d, bevel, segments, uvScale, bool $topOnly = false)`:
  rounded-edge box (smooth normals over the bevel); `$topOnly` rounds just the four edges of
  the +Y face (flat bottom, sharp vertical edges, mitred rim groins; for tiles/setts/bars).
  `MetricMesh::box/boxBetween/plane`: boxes/planes whose UV unit is one metre on every face
  (BoxMesh maps every face to 0..1). `MetricMesh::boxBetween(a, b, uvScale, int $skipFaces)`
  skips faces by mask (`FACE_POS_X|NEG_X|POS_Y|NEG_Y|POS_Z|NEG_Z`; the mesh is open there).
- `ArrayRun::line/alongPath/placements/build`: instance a mesh by count, spacing,
  spacing+`fit` (hit both ends) or `centered`; local +X is yawed onto the path tangent;
  optional per-instance `callable(int, placement): ?Mat4` for alternation/variation.
- `MeshCleanup::weld()` (position tolerance, keeps hard edges/UV seams unless told
  otherwise), `removeDegenerate()`, `compact()`, `topology()` (open / non-manifold /
  flipped edges - use it as a validity check in tests).
- `Math\Rng` (xoshiro128**, 32-bit only; `derive($key)` child streams from (seed, key),
  independent of draws) and `Math\Noise` (`value2/3`, `gradient2/3`, `fbm2/3`, lattice hash).
  Both document their exact algorithms in the class docblock and are frozen: sequences are
  byte-stable across platforms with 64-bit ints and across versions, never use
  `mt_rand`/`rand`/libm. Geometry generators use `sin/cos` (identical per platform/PHP
  build, not guaranteed across libms).
- `Physics\RampPose::fromEdges(lowEdge, highEdge, width, thickness)` -> `{position, rotation,
  size}`: entity pose + `BoxCollider3D::$size` for a walkable ramp/kerb. The engine has no
  wedge shape and needs none: a rotated `BoxCollider3D` becomes a solid `OrientedBox`
  (capsule push-out; a tilted box is walked per the controller's slope limit, see
  `Physics3DWalkabilityTest::testATiltedBoardIsWalkedWithoutJumpingToItsHighestCorner`; `RampPoseTest` itself
  only checks the pose maths); `fromEdges` puts the box's top surface
  through the two edge midpoints (unrolled). Arc kerbs: approximate with several slabs.
- Lit-window grid (`Material::$windowLights > 0`): `windowCell: [w, h]` (default `[2.2, 2.8]`, the
  old fixed grid, rendered image byte-identical on D3D12/WARP), `windowOffset: [x, y]` (border of
  the cells at offset + n * cell) and `windowUv: true` (grid follows the mesh UV, metric UVs make a
  cell metres: sticks to each placed wall instead of the world position; needs u along the wall's
  right direction, true for MetricMesh/WallWithOpenings fronts; on the back cap of a `PolygonExtrude`
  the cells line up but the interior parallax mirrors); `Material::withWindowGrid(w, h, ox,
  oy, uv)`. Shader uniforms `u_window_grid` (vec4) and `u_emissive_look.z`
  (`VioWindowGridRenderTest`).
- Transparent panes: batched after the sort by `Renderer3DSystem::$batchTransparentRuns` (see Transparency); there
  is no per-component pre-sort batching.
- Not done: per-vertex colour/attribute in `MeshData` (design note: the mesh upload is a
  fixed 8-float interleave of position/normal/uv, stride 32 bytes: vio layouts in `VioRenderer3D.php` (`interleaveMeshData`, layout
  location 0/1/2); there is no colour slot, so a baked-dirt channel needs a vertex layout and
  shader change on every backend, i.e. a separate backend feature gated per capability);
  single-facet hard chamfer on a full box (chamfer a `Profile` and extrude instead); bevel
  on `PolygonExtrude` cap edges (needs a robust polygon inset incl. holes; model a bevelled
  slab with `BevelBoxMesh(topOnly)` or sweep a chamfered `Profile`).

**Ship hulls — `HullLoftMesh` + `HullStation`.** `EllipseLoftMesh` stacks horizontal rings
along Y, so it cannot make a hull whose top edge (sheer) rises toward one end, whose keel
rocks up toward both ends and whose sides flare. `HullLoftMesh::generate(list<HullStation>,
fromRow, toRow, wall)` lofts transverse sections along Z: each `HullStation(z, points)` lists
the half-outline `[halfBreadth, y]` from keel to sheer (same point count at every station,
increasing z, the lowest point on the centre plane x = 0); the mesh mirrors it about x = 0.
End stations may be knife edges (all half-breadths 0); a lower level that closes on the
centre line before the upper ones gives a raked stem for free. The shell is smooth-shaded,
the keel line shares one normal across the centre plane, winding matches `LatheMesh`. The
top edge stays open (a deck closes it) unless `wall > 0`, which adds the inner skin inset
by `wall` and a crisp rim over the top edge (a bulwark with real thickness). `fromRow` /
`toRow` cut a band out of the profile so one loft can be split per paint (antifouling,
boot-top stripe, topsides) with shared border vertices and no seams. Generate the stations
from analytic functions of z (dense near the ends) – the mesh does not interpolate.

**Faceted solids — `MeshAccumulator`, `PlanarFrame`, `PrismClip`, `EllipsoidShell`, `DiscMesh`.**
Flat-shaded plates, shafts, pads and shells with exact, parameter-only geometry (no registry,
no random state). `MeshAccumulator(uvScale = 0.5)` collects faces with their own vertices:
`quad(a, b, c, d, hint)` / `fan(poly, hint)` wind to face `hint` (flat normal), `fanSmooth(poly,
normalAt)` winds to the per-vertex normals; planar UVs along the dominant normal axis;
degenerate triangles are skipped; `build()` → `MeshData`. With a `PlanarFrame(originX, originZ,
dirX, dirZ)` (a turned XZ frame: `point(u, y, w)`, `local(x, z)`) it also builds axis-aligned
pieces of a turned object: `rect`, `box`, `walls(..., inward)`, `bevel(top, base)`.
`PrismClip(frame, half, reach = 30)` cuts a convex polygon against a square prism:
`outside(poly)` → convex pieces (untouched polygons come back whole, no T-junctions);
`clipHalfSpace(poly, nx, nz, offset)` is the Sutherland-Hodgman step. `EllipsoidShell(cx, cy,
cz, radius, height, segments, bands)` is a faceted ellipsoid of panes (`k` azimuth, `b` band,
upper half `b >= bands / 2`) with smooth gradient normals: `point`, `normal`, `panePolys`,
`topAtRadius` / `topAt` (smooth height, the faceted panes lie a little under it),
`upperPaneAt(x, z)`, `build(keep, lowerHalf, pierce)` – `keep` selects panes, `pierce` cuts a
`PrismClip` hole out of the upper half only. `DiscMesh::generate(cx, cz, radius, segments, top,
bottom, hole)` is a thick regular disc with an optional prism hole (first vertex towards -Z).
The frame direction is normalised on construction.
`CircularHole(centreU, centreV, radius, sides = 24, axis = 'y')` is the round counterpart of `PrismClip`
(regular n-gon; `axis` 'y' = a vertical hole with centre (x, z), 'x' = centre (y, z), 'z' = centre (x, y);
corner k at angle 2 pi k / sides from the first in-plane axis towards the second): `outside(poly)` → convex
wedge pieces (piece k = beyond side k inside the wedge between the rays through its two corners, so
neighbours share a whole ray and the rim has no T-junction; a polygon that does not reach the circle
comes back whole), `contains(x, z)`, `reaches(poly)`, `cutMesh(MeshData)` (untouched triangles are copied,
cut ones become flat pieces with the triangles' mean vertex normal) and `addWall(acc, y0, y1)` (the
rim wall facing the axis, to keep a cut plate closed).
`RectCut::pieces([u0, u1, v0, v1], $holes, $minSize = 1e-3)` is "rectangle minus holes" for wall boxes
around doors and windows: a pure function returning non-overlapping `[u0, u1, v0, v1]` rectangles sorted
by u then v that cover exactly the rectangle minus the union of the holes (holes may overlap each other
or stick out; slabs with identical cover are merged, pieces thinner than `$minSize` dropped). Property
tests: area conservation, no overlap, holes uncovered. `RectCut::area($rects)` sums rectangles.
**Ground-following surfaces — `ConformingSurfaceSet` / `ConformingRegionMesh`.** Paths,
plazas, yards, borders and inlays that lie ON a terrain (no floating slab, no slab edge seen
from the side, no gap at joints). `RegionShape` gives outlines as signed distance fields
(`circle`, `rect` with yaw, `polygon`, `polyline(points, halfWidth)` with round caps,
`halfDisc`, `field(bounds, fn)`). `ConformingSurfaceSet(ground, cell = 0.5, lift = 0.025,
hemWidth = 0.35, hemSink = 0.05, uvScale)`: `add(surface, shape)` (earlier surface wins
overlaps), `border(surface, width, name)` (strip along the union's OUTER outline – joints get
none; the inside distance is re-measured to the real outline, `redistance()`),
`inlay(name, shape, layer)`, `cut(shape)`, `uvScale(part, s)`; `build()` → one `MeshData` per
part (`<surface>`, border/inlay names, `<surface>.hem`). Every top vertex = ground at exactly
that vertex + lift; the hem outside the outline falls from the lift to `hemSink` below the
ground and belongs to the nearest surface. All parts are exact partitions of one grid
(complementary clip conditions) and every part is also cut along every partition line
(`mesh(..., splits)`), so all joints share their vertices – no gap, no overlap, no T-junction.
Triangles are CCW from above, normals smoothed, UV = world XZ × scale. No collider (a few cm –
the ground collider carries the player); merge parts per material for few draws. The low-level
grid (`ConformingRegionMesh`: `covering()` snaps the origin to the cell, `stamp`/`stampShape`
with min, `derive`, `sample`, `mesh(conditions [field, ±1], height, carry, uvScale, splits)`,
height helpers `onGround()` / `hem()`) builds other regions on the same corners.
**Running out against a neighbour — `ConformingSurfaceSet::abut(RegionShape $neighbour, float $lap = 0.3)`.**
For a path that ends at an imported road, a quay, a floor whose VISIBLE ground the ground function already
reports (a neighbour missing from the ground leaves a `lift` step). The shapes of the set must reach into the
neighbour by at least `$lap`. Inside the neighbour, over `$lap`: the lift fades from `lift` to 0 (smoothstep of
the depth, `onGroundRamped()`); at `$lap` inside, where it has reached 0, the surface ends exactly (a `cut` of
the neighbour shrunk by `$lap`): a closed flush edge, no bare-ground strip and no 2.5 cm end edge (the old
`cut()` with a feather left 15 cm of ground and a 25 mm open end, a negative feather closed that but ran kerb
and hem along the neighbour); and the outline kerb and hem are formed from surfaces + neighbours together
(`unionx`), so there is no kerb and no hem inside the neighbour and a kerb band opens where a path joins it
from outside (it wraps round the two corners by its own width). Several `abut()` calls are fine (the nearest
neighbour rules the ramp). A vertex row sits on the neighbour's edge (split field `nd`), where the fade starts.
Without `abut()` the build is bit for bit the old one (`ConformingSurfaceSetGoldenTest`); a neighbour outside
the grid changes nothing. Limits: the side edges of the surface INSIDE the neighbour stay open as a wedge
that tapers from `lift` to 0 over the lap (no hem there); the neighbour must be a `RegionShape` with exact
distances (circle, rect, polygon, polyline; a `field()` must be a true distance); the kerb band ends in a
square cut where it meets the neighbour region; `GroundMemo` works as before. A `MeshSetCache` key must
contain the neighbour shapes and `$lap` like any other input (the engine stamp covers the code, not the
parameters). Game use: one `abut()` per import edge a net ends at (avenue, quay, bridge deck), shapes
overlapping that edge by >= `$lap` instead of a feathered `cut()`; keep the ground function = visible ground.
Tests: `ConformingSurfaceAbutTest`; numbers: `php examples/conforming_abut.php` (end height 25 mm / 25 mm / 0 mm,
bare ground 0.15 m / 0 / 0, kerb vertices inside the neighbour 0 / 4 / 0 for feather +0.15 / -0.15 / abut).
**Thin remnants beside a neighbour — `abut($neighbour, $lap, $minWidth)`.** A fillet that runs out TANGENTIALLY
along the neighbour's outer edge (a `blend()` mouth, a tapering shape) leaves a thin strip outside the neighbour,
with kerb and hem. `$minWidth` (default 0 = off, bit for bit v0.110.0) removes it: along each line perpendicular
to the neighbour's edge, the surfaces' reach beyond the edge `w` is measured (marching the `union` field from the
foot of the perpendicular; field `sliv`); where `w < $minWidth` the surface, its lap zone inside the neighbour, its
kerb and its hem are cut away (the cut is part of every part's conditions, like `cut()`), and where `w` is between
`$minWidth` and `$minWidth + fade` the lift fades to 0 towards the cut (fade = max(0.2, `$minWidth` / 4)), so the cut
is flush: no step, no open slab end. A path that meets the edge head on is untouched (it is long along the
perpendicular, so its corners stay), as is any surface whose reach is `$minWidth + fade` or more. Side effects: a
surface that is `$minWidth` to `$minWidth + fade` wide beside the neighbour sits a little lower where it is that
narrow; the measure uses the neighbour's perpendicular, so on a strongly curved neighbour edge it is approximate;
a strip separated from the neighbour by bare ground (`union` does not cover the edge) is not seen; with several
neighbours the nearest removal rules. `$minWidth` belongs into a `MeshSetCache` key with `$lap` and the neighbour
shapes. Game use: `CityPaths::surfaceSet()` / `AcademyPathsPrefab`: `abut($avenue, lap, minWidth)` with
`minWidth` about the kerb band plus hem plus a hand (for the 0.9 m strips and 0.5 m corner bands seen, 1.2-1.5 m),
and never above the half width of the narrowest real path that runs along a neighbour edge (a path 2 m wide
beside the edge would be removed below 2.0). `examples/conforming_abut.php` prints the strip before/after
(0.96 m2, 17 kerb / 18 hem vertices, 25 mm -> 0 m2, 0, 0, 0 mm), `ConformingSurfaceSliverTest` checks it.
**Closing the wedge edges — `abut($neighbour, $lap, $minWidth, bool $closeWedge = false)`.** The surface that fades
inside the neighbour ends on both sides in an open wedge edge (up to `lift` = 25 mm high, as long as the fade, a few
decimetres). `$closeWedge: true` lets the hem run along those edges too (the hem field leaves out only neighbours
that do NOT close; `hemRamped()` starts the hem at the FADED lift of the surface and falls to `hemSink` below the
ground, under the neighbour's own surface). Kerb is not added there; surface and kerb meshes are unchanged, only the
hem part grows. Default false = v0.110.0 bit for bit (`ConformingSurfaceWedgeTest`). Needs a hem (`hemWidth > 0`);
works with `$minWidth` (the sliver cut lines are closed the same way: the hem carries the sliver fade). Per
neighbour: with several `abut()` only those with `closeWedge` get the hem inside them. In the key of a `MeshSetCache`
put `$closeWedge` with `$lap` and `$minWidth`. Measured (`examples/conforming_abut.php`, synthetic): open edges higher
than 12 mm 4 (25 mm) -> 0. Game use: pass `true` at every `abut()` of `CityPaths::surfaceSet()` /
`AcademyPathsPrefab` / the harbour bridges; the audit script's wedge edges should then be gone.
**The end under the neighbour - `ConformingSurfaceSet::abutSink(float $sink)`.** By default the lift fades to 0, so the surface
ends exactly on the neighbour's ground: coplanar with it over its last centimetres, where the two z-fight (and where a
millimetre of mismatch between the sampled ground and the neighbour's real mesh shows the neighbour through the paving in a
ragged line). `abutSink(0.012)` ramps the lift from +lift to -sink over the lap instead (`onGroundRamped()` / `hemRamped()`
take the same `$endSink`), so the end is tucked 12 mm under the neighbour; the surface meets it along a crossing line and
nothing is coplanar. Default 0 = bit for bit the flush end (`ConformingSurfaceAbutTest`). Put `$sink` in the `MeshSetCache` key.
**Cost of a staged family** (one set per district stage, each laying the paving of the stages before it
again). `mesh()` skips the clip and split work for a cell wholly inside every condition and crossed by no
split line, rejects pieces on one side of a split line without allocating, and keys vertices by integer:
identical meshes (`ConformingSurfaceSetGoldenTest`), 5.9 s -> 4.8 s for a synthetic 5-stage family
(`php -d memory_limit=-1 benchmarks/conforming-stages.php 5 3`, 265 658 vertices, cheap ground,
2026-11-23, no OPcache). `GroundMemo` (integer-keyed 0.1 mm memo, `queries()`/`misses()`) passed to
several sets instead of a plain callable makes them share the ground samples: 198 k -> 74 k ground
calls in the same benchmark; with a ground costing ~15 us per query (`... 5 1 plain|shared 300`,
interleaved A/B on a loaded machine, 2026-11-23, synthetic): before 10.85 / 10.42 s, meshing fast
paths 9.04 / 9.13 s, plus shared memo 6.89 / 7.14 s (`shared` mode; a point within 0.1 mm of an earlier one takes its height, so
the meshes match the unshared build to ~1e-5, not bit for bit – a lone set given a callable is unchanged).
`MeshSetCache` (below) turns the whole build into one file read on the second start. NOT done: a
cross-stage cell cache (the fields differ per stage, so a cell is reusable only when all its corner
values match; estimated gain ~25-30 % of the meshing, not measured).
`SurfaceFit::measure(mesh, ground)` is the audit: lift max/min (+ position) over corners, edge
midpoints and centroids, shares above/below thresholds, and the highest OPEN edge above the
ground (= the visible slab edge; ≤ −hemSink when the hem closes everything). Between two grid
corners a cell is planar: a convex 3 m hill sags ~6 mm at `cell = 0.5`; small inlays (< 1 m)
read polygonal at 0.5 m – use a finer cell for them. `examples/conforming_surfaces.php`
renders a review set.

**Terrain ground meshes — `HeightfieldGrid` / `HeightfieldGround` / `HeightfieldHole`.** A height
function becomes ground meshes: `HeightfieldGrid::sample(minX, minZ, maxX, maxZ, cell, $height)` calls
the function once per lattice corner (+ one-cell halo) and keeps plain data (`i0, j0, nx, nz, cell,
heights`; also the constructor, `contentHash()`, `heightAt()` on exactly the meshed surface). Corners sit
at `index * cell` (absolute index, same snapping as `ConformingRegionMesh::covering`), so tiles of one cell
size share border positions, heights and normals bit for bit.
`HeightfieldGround::build($grid, $holes = [], ?\Closure $zone = null, $uvScale = 1.0, $snap = 0.05)` →
`array<zone name, MeshData>` (default zone `'ground'`; `$zone(x, z)` is asked once per triangle at its
centroid; result sorted by name). Pure and static: the same plain-data call gives the same bits, in a
worker too. `HeightfieldGround::contentKey($grid, $holes, $zoneKey, $uvScale, $snap)` folds everything
into one `MeshSetCache::fingerprint` key (a height or zone FUNCTION cannot be hashed: the grid stands for
the height function, the caller's `$zoneKey` for the zone function). Holes are plain convex outlines:
`HeightfieldHole::rect(x, z, width, depth, yaw)`, `circle(x, z, r, segments)`, `convex(points)`; they are
cut exactly into the triangles they touch (pieces welded with the points the cut leaves on neighbouring
lattice edges – no T-junctions; open edges remain only on the outer border and the hole outlines). Every
vertex lies on the grid's triangulated surface, faces are CCW from above, normals come from central
differences over the grid (zone seams and tile borders shade alike), UV = world XZ x scale. `$snap` (a
share of the cell, < 0.5): a cut closer than that to a triangle corner moves onto it; the hole outline
then moves by at most `snap * cell`. Measured on a 40 x 40 m patch at cell 2: smallest triangle angle
1.7° at the default 0.05 (circle hole), 7° at 0.2 – raise it for fewer slivers at the cost of outline
accuracy. Cost, measured on a 1400 x 1400 m grid with one hole and two zones: cell 2 m = 980k triangles in
5–9 s (noisy host) and ~0.4 GB peak; cell 11 m = 33k triangles in ~0.2 s. Bake it and cache with
`MeshSetCache`. Not covered: radial grids, concave holes (use several convex ones). A
`HeightmapCollider3D` cannot represent a hole – ground with a shaft needs a mesh collider.
*Flat blocks (opt-in).* `HeightfieldGround::build(..., $snap, $flatBlock = 0, $flatTolerance = 1e-6)`: with
`$flatBlock = B >= 2`, a square block of B x B cells (on absolute lattice multiples of B, so tiles agree)
whose corners all lie on one plane (within `$flatTolerance` m), have ground, share one zone and sit a cell
clear of every hole becomes ONE polygon fanned from its centre – 4 B triangles instead of 2 B^2 – with
EVERY lattice corner of its border kept as a vertex (collinear points included), so borders stay
watertight against blocks and single cells alike; interior corners are dropped (the surface inside
deviates from the grid by at most the tolerance, not at all for an exactly flat block). Tested: same open
edges as the cell-by-cell build, no edge in more than two triangles, shared tile borders carry the same
vertices. Measured 2026-11-25 on one 1.4 km field of a consuming game (2 m cell, grass/sand zones, 466 178
triangles): B = 8 (16 m) -25.3 %, B = 16 (32 m) -25.1 %, B = 16 with 2 cm tolerance -29.2 %; build time
unchanged (about 3.7 s, one run per variant). `contentKey()` takes the two options (only when used). *Best-fit diagonals (opt-in).*
`HeightfieldGrid::sample(..., $height, $bestFitDiagonal = true)` evaluates the function once more at every
cell centre (one halo ring of cells included) and keeps, per cell, the diagonal whose centre height (mean of
its two end corners) is closer to it – a crease along a diagonal is followed by the edge instead of cut
across (a kerb wave where a conforming path surface of finer cells meets a coarse crease). Stored in the
grid (`$diagonals`, one byte per cell, in the content hash), asked through `risingAt(i, j)`; the mesh,
`heightAt()`, `groundHeightAt()`, `triangleHasGround()` and `HeightfieldZones::closure($cell, $names,
$grid)` all follow it, tiles sampling the same function pick alike on shared borders. Ties and cells
without ground keep the chessboard. Tested: never worse than the chessboard at any cell centre. Stored corners alone cannot say which diagonal
fits the real surface (a symmetric crease ties on the four corners): derive the bytes once from the real
function with `HeightfieldGrid::bestFitDiagonals(minX, minZ, maxX, maxZ, cell, $height)` (one byte per cell,
row-major), keep them beside the corners (`LatticeCodec::packBytes`) and pass them as the last argument of
`fromCorners(...)`. `fromCorners` is for ONE grid: two tiles cut from a stored lattice with it fill their halo
corners from different neighbours and shade a shared border differently – for tiles call `sample()` with a
function that looks into the whole lattice.
*Masked ground (coasts, voids).* The height function given to `HeightfieldGrid::sample()` may return `null`
for a corner without ground: the grid then carries `$ground` (one byte per height, `isMasked()`,
`hasGround(i, j)`), and **a triangle exists only if all three corners have ground**
(`triangleHasGround(i, j, which)`; `HeightfieldGround` leaves the others out, hole cutting works as before).
A groundless corner stores a FILL height (mean of the nearest ground corners, ring by ring up to
`FILL_RINGS = 4`, corners beyond the halo asked from the function so tiles fill a shared border alike; 0 when
none), so normals along the edge of the ground follow the land and not a made-up cliff. `fromCorners(i0, j0,
nx, nz, cell, list<?float>)` builds a grid from stored corners. `groundHeightAt(x, z, $holes = [])` is the
point query on exactly the meshed triangles (`?float`: null outside, over a void triangle or strictly inside
a hole; a point on a cell edge counts for both sides, highest wins); `triangleCorners(i, j, which)` /
`triangleAt(i, j, x, z)` expose the chessboard triangulation. A grid without nulls has no mask and hashes and
meshes as before (`heightAt()` stays the clamped total function). `HeightfieldZones(i0, j0, width, height,
bytes)` holds one zone number per corner (0 = void): `triangleZone(ia, ja, which)` = void if a corner is
void, the zone if the three agree, else the most frequent zone in the 6 x 6 corner window round the cell
(ties to the lower number) – a straight border stays straight, a plain 3-corner majority saws it into
teeth; `closure($cell, [1 => 'grass', 2 => 'sand'])` is the `$zone` function for `build()`. `LatticeCodec`
stores such lattices as text: `packHeights(list<?float>, width, offset, scale = 10000)` (uint16 per corner,
0.1 mm, 0xFFFF = void, row delta to the previous ground corner, zlib, base64), `unpackHeights`,
`unpackQuantised` + `quantisedAt` (2 bytes per corner, no PHP array), `packBytes` / `unpackBytes` (zone bytes).
*Point queries are a hot path* (a consuming scene asks `groundHeightAt()` for every placement and mesh vertex while it is built): the
hole outline box is worked out once in the constructor (`HeightfieldHole::bounds()`), `HeightfieldHole::containsInterior(x, z)`
is `signedDistance() < 0` without measuring the outline for a point that is plainly outside, `groundHeightAt()` walks the
flat height / mask arrays by offset instead of building corner lists per triangle, and the fill of `sample()` visits only the
ring cells. All answer the bytes the straightforward versions did (`HeightfieldQueryEquivalenceTest` holds the old
formulation as reference and compares float for float, `GroundGenerationPinTest` pins lattice hashes and region meshes);
`ConformingRegionMesh::mesh()` clips a piece against a split line only when it can straddle it.

*Smooth zone border (opt-in).* A zone border follows triangle edges (a triangle belongs to one zone, by its centroid), so a
border at an angle to the lattice is a staircase one cell high (sand against grass on a 2 m lattice). Pass
`HeightfieldGround::build(..., $flatBlock, $flatTolerance, new HeightfieldZoneBorder('sand', 'grass', fn (int $i, int $j): float => ...))`
(or `HeightfieldZoneBorder::smoothed('sand', 'grass', fn (int $i, int $j): ?bool => isSand, 2)` (null = no ground there, e.g. sea or a hole: left out of the smoothing), which turns a binary lattice
into a value by the share of sand corners in a 5 x 5 window minus a half): the value is positive on one side, negative on the
other, and every triangle it crosses (and whose zone function answers one of the two names) is cut along the zero line of
the value interpolated over the triangle: one piece per zone. The border is then a polyline of at most one segment per
triangle exactly on the field's zero line, both zone meshes carry the same cut points (no gap, no T-junction: the union
has no new open edge inside), a third zone (a void) keeps its outline, the cells it crosses never become flat blocks, and
holes still cut first. The value closure must give one number per corner whichever tile asks. The zone function stays
mandatory: it decides every triangle the border does not cross. `contentKey()` takes the border (names and its `$key`)
only when one is used. Test: `HeightfieldZoneBorderTest`. The texture edge between the two materials stays hard; the
change is its shape (a straight or gently curving line instead of steps), not a blend.

**Design note (not built): stair and ramp collider primitive.** A consuming game builds straight, L, U
and spiral stairs as one `BoxCollider3D` per tread plus one invisible sloped walk collider per flight, so
that the character glides while every single rise stays under `stepHeight`. A generic primitive would
cover this without a box per tread: `StairCollider3D` / `RampCollider3D` components (data only: `kind`
straight | spiral, `width`, `rise`, `going`, `risers`, spiral: `innerRadius`, `outerRadius`, `turn` in
radians, `clockwise`; ramp: `length`, `width`, `height`) that the physics step answers as ONE support
surface: the ground query for a capsule returns the height of the surface under the capsule centre
(piecewise linear along the walk line, `heightAt(u, w)` in the primitive's frame, null outside it), the
controller treats it like a slope up to a configured maximum angle (no step-up probing, no `StepAssist`
body test per tread), and the sides and the underside stay solid through the usual box colliders of the
walls. Open points before building: a spiral's support height depends on the angle, so the broadphase
needs the primitive's AABB plus an exact per-point query (the same interface `HeightmapCollider3D`
already has); a head-clearance check (`minHeadroom`) belongs to the planner in the game, not the
engine; the landing between flights stays a plain box. Not implemented; decide together with the
`CharacterController3D` ground-query refactor.

**Disk cache for procedural meshes — `Geometry\MeshSetCache`.** `remember($name, $key, fn () => $set->build())`
returns `array<int|string, MeshData>` from `<dir>/<name>.<hash>.meshset` when the caller's content key
(plus an engine stamp over `src/Geometry/*.php` and the format number) matches, else builds and stores.
The CALLER's key must change whenever the result can: build it with `MeshSetCache::fingerprint(...strings)` /
`fingerprintFiles(...paths)` over the terrain/asset files, the parameters and the files of the code that builds
(the cache cannot see a ground closure). Those hash ABSOLUTE paths, so a moved install changes the key; for
a key that survives a move use `fingerprintTree($dir, ['php', 'json'], $extraFiles)` (every file below `$dir`
by RELATIVE path + content, sorted, listed with scandir so it works under `phar://`; `$extra` = single files
under `$dir`) and `fingerprintRelative($base, ...$paths)`. File contents are hashed raw (other line endings =
another key). Doubles on disk, so a hit is bit for bit the build; crc32 + length + key
digest checked on read (damaged, short or foreign file = miss and rebuild; disk errors never reach the caller);
temp file + rename; a new key retires the old file of that name; `zlibLevel` 0 (default, fastest read) to 9.
Off with `enabled: false`, `MeshSetCache::disabled()`, no directory, or `PHPOLYGON_MESH_CACHE=0` through
`MeshSetCache::fromEnvironment($dir)`. Measured (2026-11-23, `benchmarks/conforming-stages.php 5 3 cache`,
5 stages, 265 658 vertices, 21 MB on disk): cold 4.79 s (includes the write), warm 0.08-0.09 s, identical checksum.
`hits()`/`misses()` for the log. Tests: `MeshSetCacheTest`.

**Composed parts — `BoxMesh::at`, `CylinderMesh::alongX`, `BeamMesh`, `ConvexSolidMesh`.** Pieces of a kit mesh
that is merged with `MeshData::merge()`: a box by its centre, a wheel / roller lying along X
(`alongX($radius, $length, $segments, $center)`), a square bar between two points
(`BeamMesh::generate($from, $to, $thickness)`) and flat-shaded convex solids with zero UVs
(`ConvexSolidMesh::prism($top, $bottom)` = two outlines with matching corners give caps + sides, a face without
area is left out; `generate($faces, $inside)`: normals away from `$inside`). `MeshData::withBoundsPoints($min,
$max)` appends two unreferenced vertices so bounding spheres and the screen-size LOD of `Renderer3DSystem`
(beyond 45 m a radius below 0.004 x distance is skipped) see at least that box; `withoutUnusedTail()` strips them.

**Merged static sets — `Geometry\MergedMeshRegistry`.** `register($meshId, [[partMeshId, Mat4], ...],
?$boundsMin, ?$boundsMax): bool` merges placed parts (their unused tail stripped) into one world-space mesh
under a fixed id; call it every frame, it only rebuilds (and bumps the `MeshRegistry` version) when ids,
matrices, source mesh objects or bounds changed. Pass a fixed bounds box that holds every content of the id.
OPEN engine point: `Rendering\MeshBounds` caches the sphere per id and never invalidates it, so a mesh
re-registered with a larger extent keeps the old sphere - the bounds box is the way around it.

**Pitched roofs over cell footprints — `CellRoof` + `CellRoofShape` + `CellRoofFraming`.** Shed or gable over
any set of grid cells (L shapes, courtyards), cell by cell: `new CellRoof($cells, $shape, cellSize, pitch,
eaveHeight, maxRise)`; `heightAt(u, v)`, `pieces()` (split at the ridge, overhang only where a closure allows),
`edge()`, `sheet()` and `gables()` as prism bodies for `ConvexSolidMesh`, `framing()` as beams for `BeamMesh`.
Points are `Vec3(u, height, v)` in roof space; the caller maps u / v into its world (turned or mirrored is fine).
One instance per storey. Not covered: hip, mansard, skylights. For a rectangular roof as scene entities see
`Prefab\Roof\RoofBuilder`.

**Colour spaces — material albedo is LINEAR.** The lit shaders multiply light by
`Material::$albedo` as a linear value and gamma-encode (ACES, then 1/2.2) at the end.
A colour picked as an sRGB hex ("how it should look") therefore belongs in
`Color::srgb('#A85A30')` (sRGB hex → linear); `Color::hex()` stays a plain 0–1
reading of the digits and is right for values that already are linear (e.g. glTF
`baseColorFactor`), for emission/HDR intensities and for UI/2D colours. A raw-hex
albedo renders lifted and washed out. `Color::toLinear()` / `toSrgb()` convert an
existing colour. Nothing converts implicitly — choosing `srgb()` is the opt-in.

**Graph nodes (`ProceduralMesh` / `*.mesh.json` graphs).** `ProceduralMeshEvaluator`
evaluates: generators `box`, `cylinder`, `sphere`, `plane`, `torus`, `octahedron`,
`wedge`, `lathe`, `ellipseLoft`; operators `transform`, `mirror` (`keep` 0 = only the
mirrored copy), `combine`. Node params are plain numbers, so lists are numbered keys
plus a count: `lathe` → `points`, `p{i}_r`, `p{i}_y`; `ellipseLoft` → `rings`,
`r{i}_y`, `r{i}_xp`, `r{i}_xn`, `r{i}_zp`, `r{i}_zn`, `r{i}_cx`, `r{i}_cz` (missing xn →
xp, zp → xp, zn → zp) plus `segments`, `capBottom`, `capTop`, `capSteps`. The editor's
node catalogue (`resources/js/prefab/graph.ts` in the editor repo) mirrors this list —
add a node type in both places.

Benefits of this approach over file-based assets:
- Entire world is version-controlled as PHP code
- Parameters change in one place — world updates everywhere
- No external tool dependency (no Blender, no FBX pipeline)
- Claude Code can generate and iterate geometry directly
- `DrawMeshInstanced` makes large worlds cheap to render

### UV unwrap and atlas packing (`Geometry\Atlas\ChartAtlas`, `AtlasPagePacker`)

For baking textures onto procedural meshes that have no UVs. Pure PHP, no GPU, no shared state: runs on
worker threads (`ChartAtlasThreadTest`).

```php
$atlas = ChartAtlas::build($positions, $indices, $texelsPerUnit, new ChartAtlasOptions(maxSize: 1024));
// remap (source vertex per atlas vertex), uvs, indices, axes (0..5 per atlas vertex), faceAxis, faceChart,
// width, height, density, requestedDensity, chartCount, coverage
$pages = AtlasPagePacker::pack([$key => [$atlas->width, $atlas->height], ...], 2048);
// list of ['width', 'height', 'places' => [key => [x, y]]]
```

- **Charts**: connected triangles facing the same world axis (`joinThreshold` 0.45), projected along it
  (`ChartAtlas::plane()`: x → (z, y), y → (x, z), z → (x, y)). Connectivity is by shared vertex index: weld first.
  `density` is texels per unit in the projection plane. Charts are turned, never mirrored (`ChartRotation::Free`;
  `None` keeps u / v along the projection axes). A chart covering less than `minFill` (0.55) of its rectangle, or
  larger than the largest page, is cut along its longer edge.
- **Crumbs** (`crumbSize`, 4 texels): a chart shorter than that both ways joins a neighbouring chart, even facing
  away from its axis. Noisy iso-surfaces otherwise yield thousands of facets that each pay for their own padding.
  The host may then overlap itself within those few texels; `0` switches it off.
- **Packing**: charts are placed by their column outlines over a skyline (`SkylinePacker`), not by their boxes.
  `padding` (3) is kept around every chart and to the page edge: charts are at least `2 * padding` apart.
  Texel (x, y) has its centre at uv ((x + 0.5) / width, (y + 0.5) / height); charts may be turned any way, so a
  normal map baked in texture space needs a tangent frame from the UVs (the engine shaders build it from screen
  derivatives).
- **Page shapes** (`AtlasPageShape`): `Aligned` (default, multiples of `alignment` 8) is the fullest;
  `PowerOfTwo` and `SquarePowerOfTwo` for pipelines that need them. The density is only lowered when the largest
  page cannot hold the charts, then as little as needed; `density < requestedDensity` tells.
- `AtlasPagePacker` puts finished textures on shared pages (no turning, no added padding).

Measured 2026-12-04 on 197 baked part meshes of skinned figures (1.19 M triangles, 294-1050 texels per metre,
parts up to 1024), against a box shelf packer with square power-of-two pages; bytes = two RGBA8 maps at full size,
one at half edge, times 4/3 for the mip chains: textures per part 272.6 MB (coverage 8.9 %) -> 71.2 MB aligned
(33.6 %), 103.1 MB power of two, 154.5 MB square power of two; on shared 2048 pages per material 348.0 MB ->
82.3 MB with aligned parts and `AtlasPagePacker` (240.0 MB with square parts on a power-of-two quadtree).
No density was lowered by either packer. Time, i9-9900K without JIT on a machine loaded by other processes,
old and new in turn, medians of 5 rounds: all 197 parts 7.5 s -> 18.8 s aligned (2.5x), 16.8 s square (2.2x);
one mesh of 104 k / 301 k / 604 k triangles 0.59 / 1.73 / 3.81 s -> 2.30 / 5.41 / 11.75 s (3.9x / 3.1x / 3.1x).

### Planar mirrors and the hidden body (`PlanarMirrors`, `PlanarMirror`, `MeshRenderer::$hiddenFromMainCamera`)

Opt-in, game-agnostic, vio family only. Without `PlanarMirrors::register()` and without a `SetPlanarMirror` nothing exists (no pass,
target, sampler or shader text) and frames are the old ones byte for byte (D3D12 and D3D11 hardware, RTX 2080, 2 settings x 3 frames,
hashes taken before the change and after: equal). `PlanarReflection` (water, one horizontal plane) is untouched; the two may coexist. Its pass leaves out reflective water (`ProcModeRegistry::isReflectiveWater()`, proc modes 2 / 11): the water is the mirror, and a wave crest above the plane would show up in its own image.

- **Mirror** for ANY plane (wall, door, lift, ceiling): the scene mirrored at a rectangle into an FP16 linear target, sampled by the
  mirror's material. **One mirror image per frame**: `PlanarMirrorSystem` (register after `Camera3DSystem`, before `Renderer3DSystem`)
  chooses among the `PlanarMirror` components (rectangle `width` x `height` on the entity's Transform3D, reflecting toward local +Z, world
  scale multiplies it) by `MirrorSelector`: eye in front of the plane, within `maxDistance`, bounding sphere in the camera frustum, then
  the largest `(radius / distance)^2`. The others show their material's fallback. A game without the component may add
  `new SetPlanarMirror($center, $normal, $right, $halfWidth, $halfHeight, $resolutionScale, $maxDistance, $updateEvery, $layerMask, $blur, $id, $clipBias)` itself.
- **Budget controls** (all in the command / component): `resolutionScale` (0.1..1 of the scene size, default 0.5), `maxDistance` (0 = none),
  `updateEvery` n (redraw every n-th frame while the same mirror id stays chosen; the lookup is PROJECTIVE - the mirror pass's
  view-projection is uploaded as `u_mirror_viewproj` - so a kept image stays geometrically right under camera motion, only its content
  lags), `layerMask` (`RenderLayers`: WORLD 1, BODY 2, MIRROR_SURFACE 4; default `MIRROR_DEFAULT` = all but mirror panels; drop BODY to leave
  the player out), `blur` (px of the mirror texture, 9 taps, roughness), `clipBias` (clip plane 1 cm in front of the mirror). Skipped without
  a draw when seen from behind, beyond the distance, with a shader override. Per frame the pass draws only `DrawMesh` whose sphere touches the
  mirrored frustum and whose `layers & mask` is non-zero, instanced batches via `reachesPlanes()`. Opaque only, forward shading, no AO, no
  sky (alpha 0 -> the panel's fallback), point lights are those of the main view.
- **What lies behind the camera**: `VisibilityService` culls it before any command exists. With a `SetPlanarMirror` in the list
  `Renderer3DSystem` asks `VisibilityService::entitiesInVolume($planes)` for the entities the mirrored frustum sees and neither the camera
  nor the sun draws and emits them as `DrawMesh(shadowOnly: true, castShadows: false)` (camera passes skip them). `Renderer3DSystemShadowOnlyTest`-style test: `PlanarMirrorSystemTest`.
- **Material**: the engine ships the library, the game owns proc-mode numbers. `PlanarMirrors::register($programs)` declares the sampler
  `u_mirror_texture` (first free snippet slot, 12 with no other snippet sampler: never above 15, so D3D11 and D3D12-FXC with 16 units work; on SM6
  with more units it simply takes the next slot), `u_mirror_viewproj`, `u_mirror_info` and the GLSL `mirrorSample(worldPos, N, blurScale, fallback)`.
  `PlanarMirrors::registerMode($mode)` adds a ready proc mode (image x albedo, albedo x 0.2 as fallback, unlit, through `outputColor()`);
  `ProcModeRegistry::map($materialId, $mode)`. The panel's MeshRenderer belongs on `RenderLayers::MIRROR_SURFACE` so it never draws itself.
  Sampler budget: one snippet sampler of the program (see `declareSampler()`; a program with `ProbeGi` has room for one, a variant without it for four).
- **Hidden body / full-body shadow**: `MeshRenderer::$hiddenFromMainCamera` makes `Renderer3DSystem` emit the entity as `DrawMesh(shadowOnly: true,
  castShadows: $castShadows, layers: $renderLayers)`: the camera passes (opaque, G-buffer, transparent) skip it, the sun/spot/point shadow pass casts
  it, mirrors and the water reflection show it. Never batched. Arms and hands that stay visible are separate, ordinary meshes of the game. The
  ray-traced scene and the minimap read the full list and include it too; the native-GL renderer has no `shadowOnly` and would draw it. `MeshRenderer::$renderLayers`
  / `DrawMesh::$layers` (default WORLD) only matter to mirrors; a mesh with a non-default layer is not batched.
- Tests: `MirrorPlaneTest`, `MirrorSelectorTest`, `PlanarMirrorSystemTest` (CPU), `VioPlanarMirrorTest` (GPU, forward and MRT path: upright image,
  object behind the camera, hidden body in the mirror and not in the view, layer mask, distance / behind skip, `updateEvery` alignment under motion, blur).
- **Cost**, measured 2026-11-12, RTX 2080, php-vio 2.44.1, 1280x720, the `mirror` GPU mark and the GPU frame (sum of marks), median of 3 runs x 130
  frames (D3D11: 2 runs x 90), `renderToImage`, shadows Medium, a 15-draw room: so the numbers are the FIXED cost of a pass plus fill rate, not a busy scene
  (the pass redraws every draw that touches the mirrored frustum: expect it to grow with the draw count, up to the main pass's own cost at scale 1.0).
  D3D12 / D3D11 in ms: frame without mirror 0.471 / 0.473; mirror pass at scale 0.5 0.069 / 0.077, at 0.75 0.105 / 0.119, at 1.0 0.160 / 0.174; blur 4 px adds
  0.000 / 0.001 to the pass; `updateEvery` 2 halves it on average (median frame 0.063 / 0.073 = a drawing frame; the other frame costs nothing), 4 leaves
  three of four frames free. Hidden body: no extra pass; a shadow caster costs what any caster costs in the shadow pass. Orientation, winding (opaque pipelines are
  unculled) and the behind-the-camera case are pinned on D3D12 and D3D11 hardware and on WARP (forward and MRT path). The mirror target is always FP16 (8 bytes per
  pixel: 0.5 scale at 1080p = 4.1 MB, 1.0 = 16.6 MB).
- Open: one mirror per frame (two mirrors in view: the second shows its fallback); no sky or fog in the image; no transparent surfaces in the image; local lights outside
  the camera's frustum are not in the mirror's light list; untested with ray-traced shadows / reflections; native-GL ignores `SetPlanarMirror`.

### Mesh assets (`*.mesh.json` / `*.mesh.bin`)

Meshes authored in the editor or imported live as `<id>.mesh.json` (the versioned,
editable source; layouts: `raw` arrays, top-level arrays from `MeshSerializer`, or a
`nodes` graph). `PHPolygon\Geometry\MeshAssetLoader` loads them:
`registerAll($dir, $onError)` registers every asset lazily by id, `loadFile()` reads one.

- A build with `build.json` `"assets": {"meshes": "binary"}` compiles every staged
  `*.mesh.json` into `<id>.mesh.bin` and drops the JSON from the build (project tree
  untouched). `"meshZlib": 0-9` (default 6) sets the zlib level.
- `.mesh.bin` = `MeshCacheIO` format 2: 32-byte header (`PHMC`, format, flags, crc32 of
  the source JSON, counts), float32 vertices/normals/uvs/tangents, uint16 indices when
  all fit (`FLAG_INDEX16`) else uint32, payload optionally zlib (`FLAG_ZLIB`). Format 1
  (`encode()`, uint32, no flags) stays for the mesh cache and the prototype exporter.
- `loadFile('<id>.mesh.json')` prefers the `.mesh.bin` beside it while it is current:
  the JSON is gone, or its crc32 matches. A stale binary is ignored in development.
  Inside a PHAR the binary wins unchecked (a JSON there is an older build's extracted
  leftover); `MeshAssetLoader::$verifySources` overrides either way.
- Measured on 792 assets / 1.49 M vertices: 222 MB JSON -> 52.5 MB raw / 15.7 MB zlib;
  loading all of them 5.2 s (JSON) -> 0.31 s (raw) / 0.48 s (zlib). 791 of 792 use
  uint16 indices.

### Editor
- The editor is a **NativePHP desktop application** (Electron wrapper + Vue SPA).
- It has **direct filesystem access** to project directories — no HTTP server, no IPC.
- Multiple game projects are opened as workspaces (Unity-style), each in its own
  directory.
- The Game Loop runs **on demand** inside the editor's play mode. It is not
  continuously running.
- The editor is a **data editor**, not a real-time viewport. The game renders in a
  separate native window when play mode is active.
- The transpiler is called directly by the editor process — no network boundary.

---

## Naming conventions

| Concept | Convention | Example |
|---|---|---|
| Engine namespace | `PHPolygon\` | `PHPolygon\ECS\Entity` |
| Component classes | Noun, no suffix | `MeshRenderer`, `BoxCollider2D`, `Transform3D` |
| System classes | Noun + `System` | `Renderer3DSystem`, `Physics3DSystem` |
| Events | Past tense noun | `EntitySpawned`, `SceneLoaded` |
| Interfaces | `*Interface` | `RenderContextInterface`, `Renderer3DInterface` |
| JSON scene files | `snake_case.scene.json` | `main_menu.scene.json` |
| PHP scene files | `PascalCase.php` | `MainMenu.php` |
| Shader source | `name.vert.glsl` / `name.frag.glsl` | `terrain.vert.glsl` |
| Compiled shaders | `name.vert.spv` / `name.frag.spv` | `terrain.vert.spv` |
| Geometry generators | `*Mesh` | `BoxMesh`, `BuildingMesh`, `TerrainMesh` |
| Mesh IDs | `snake_case` string | `'box_1x1x1'`, `'building_php_4f'` |
| Material IDs | `snake_case` string | `'stone_wall'`, `'neon_glass'` |

---

## Anti-patterns — never do these

- **Do not** put cross-entity logic in a Component method.
- **Do not** implement `toJson()` / `fromJson()` manually on Components — use Attributes.
- **Do not** design `Renderer3DInterface` around the OpenGL state-machine model —
  game code builds a `RenderCommandList`; backends execute it.
- **Do not** import 3D model files (.fbx, .obj, .gltf, .blend) — generate geometry
  in PHP via the `ProceduralMesh` system.
- **Do not** add a graphics backend to the engine — a new API or platform belongs in php-vio.
- **Do not** start a built-in HTTP server for editor communication — the editor has
  direct filesystem access.
- **Do not** modify `game.phar` or compiled SPIR-V by hand.
- **Do not** store runtime game state in PHP files — use JSON.
- **Do not** use FFI for frame-critical calls (e.g. `SteamAPI_RunCallbacks()`) —
  use native C-extensions.
- **Do not** mix `Transform2D` and `Transform3D` on the same entity.
- **Do not** call GPU APIs (glDraw*, vkCmd*) from Systems or Components — only
  backends touch the GPU.

---

## C-extensions (available, do not reimplement in PHP)

| Extension | Purpose | Status |
|---|---|---|
| php-vio | Unified backend: window, input, audio, 2D/3D rendering, textures | **Primary** |
| php-steamworks | Steamworks SDK integration | Published on Packagist |

When writing engine code that touches GPU, Steam, or audio — use the extension.
Do not wrap extension calls in FFI unless there is an explicit reason.

### Vio backend classes

A windowed engine uses these implementations:

| Base class / interface | Vio implementation | Notes |
|---|---|---|
| `Window` | `VioMainWindow` | `vio_create('auto', ...)` — auto-selects best backend per platform |
| `InputInterface` | `VioInput` | Unified input from Vio context |
| `Renderer2DInterface` | `VioRenderer2D` | `vio_rect()`, `vio_text()`, `vio_sprite()` etc. |
| `Renderer3DInterface` | `VioRenderer3D` | 3D rendering through Vio context |
| `TextureManager` | `VioTextureManager` | `vio_texture()`, registers with VioRenderer2D |
| `AudioBackendInterface` | `VioAudioBackend` | Audio through Vio context |

`VioMainWindow` was called `VioWindow` until 0.97. php-vio 2.41 added a global `\VioWindow`
class (a further window of a context, `vio_window()`), so the engine adapter was renamed to tell
the two apart. `PHPolygon\Runtime\VioWindow` is a deprecated `class_alias` that keeps old game code
loading; it goes away before 1.0.0. New code names `VioMainWindow`; `\VioWindow` (with the leading
backslash) always means php-vio's class.

---

## Distribution model

```
mygame              ← native launcher binary (C/Go/Rust)
runtime/php         ← static PHP binary (static-php-cli, includes all extensions)
game.phar           ← engine + game logic, Opcache bytecode, not human-readable
assets/             ← open: sounds, JSON scenes, UI layouts
resources/          ← shaders (GLSL source + compiled SPIR-V), fonts
saves/              ← user data: JSON save files
mods/               ← open: PHP + assets, scanned by ModLoader
```

No `assets/models/` directory exists. Geometry lives in PHP code, not in files.

- Game core ships as PHAR with Opcache bytecode (comparable protection to C# IL).
- `mods/` is intentionally open — modders and Claude Code use the same tools.
- Build target: macOS `.app`/DMG, Linux AppImage, Windows installer, Steam depot.

---

## AI authoring workflow

Claude Code is the primary authoring tool. When generating content:

1. **Scenes** — write PHP files (canonical). JSON is derived by the transpiler.
2. **Components** — PHP classes with `#[Component]` attribute, lifecycle hooks.
3. **Geometry** — PHP classes in `src/Geometry/` or the game repo's `src/World/`.
   Use `BoxMesh`, `CylinderMesh`, `SphereMesh` as primitives. Build composite
   geometry (buildings, terrain, props) as named generators.
4. **Materials** — PHP value objects (`MaterialDefinition`) registered by string ID.
   Properties: albedo color, roughness, metallic, emission. No texture files required
   for procedural worlds; add texture support only when explicitly needed.
5. **Game logic** — PHP Systems and Components.
6. **UI layouts** — JSON (transpiled to PHP at dev time, zero runtime parser overhead).
7. **Shaders** — GLSL source files in `resources/shaders/source/`.
8. **Physics materials** — JSON definitions in `assets/physics/`.
9. **Mods** — `mod.json` + PHP class implementing `ModInterface` + assets.

Every generated file is a Git commit. Every step is reviewable. No black-box state.

**Code-driven world example:**

```php
// A PHP district scene — no model files, no Blender
class PhpDistrictScene extends Scene
{
    public function build(SceneBuilder $b): void
    {
        // Ground plane
        $b->entity('Ground')
            ->with(new Transform3D(scale: new Vec3(200, 1, 200)))
            ->with(new MeshRenderer('plane_1x1', 'cobblestone'));

        // 20 procedural buildings via instancing
        foreach ($this->buildingLayout() as $i => $pos) {
            $b->entity("Building_{$i}")
                ->with(new Transform3D(position: $pos))
                ->with(new MeshRenderer(
                    BuildingMesh::id(floors: rand(2, 5), style: BuildingStyle::Industrial),
                    'brick_wall'
                ));
        }

        // Player start
        $b->entity('Player')
            ->with(new Transform3D(position: new Vec3(0, 2, 0)))
            ->with(new CharacterController3D(height: 1.8, radius: 0.4))
            ->with(new ThirdPersonCamera(distance: 5.0, pitch: -20.0));
    }
}
```

---

## Graphics Quality Settings

Player-facing quality system: immutable `GraphicsSettings` value object,
persistent `saves/graphics.json`, first-launch calibration, optional adaptive
controller, and a drop-in `GraphicsOptionsPanel`. Full reference + integration
guide in **`docs/graphics-settings.md`**.

```php
$engine->graphics->setMode(QualityMode::Adaptive);
$engine->graphics->update(fn(GraphicsSettings $s) => $s->with(
    shadowQuality: ShadowQuality::Low,
    bloom: false,
));
```

`VioRenderer3D` implements `applySettings()` with off-screen render-scale + MSAA + FXAA. Fast path:
`renderScale == 1.0 && AA == Off` bypasses the off-screen pipeline so
default-settings games render byte-identically.

**First-run shader tier** (`GraphicsSettingsManager::applyFirstRunShaderQuality($tier, $gpuClass)`). Some GPUs do not
survive the Full mesh program: on an Intel UHD 630 (D3D12, driver 31.0.101.2145, 2026-12-29) a full scene ended in
`DXGI_ERROR_DEVICE_HUNG` with `ShaderQuality::Full` and ran with `Lite`. A game starts such players lower, from
`onInit`: `applyFirstRunShaderQuality(ShaderQuality::Lite, GpuClass::intelEntryLevelIntegrated())`. It acts only on a
run without a saved settings file (`hasStoredSettings()`), persists the tier (so the first-launch calibration does not
run for that player) and never touches saved settings. It does not stop anyone from choosing `Full` later: the options
panel, a game's presets and the adaptive controller's step up all can. `GpuClass` takes a name pattern, a PCI vendor and
device types; the Intel preset covers "HD Graphics" / "UHD Graphics", not Iris, Arc or "Intel Graphics".

Players who already have a saved file are corrected once with
`migrateShaderQuality($id, ShaderQuality::Full, ShaderQuality::Lite, GpuClass::intelEntryLevelIntegrated())`, called
right after the first-run default. The spent id is kept in `graphics.json` (`migrations`), so a tier chosen later stays.
It is spent on the first run of a matching adapter (whatever tier is stored) and on any run without a saved file (no
file is created for it); on other adapters it stays open, e.g. for a hybrid laptop that later runs on its integrated GPU.
A first run on a strong GPU spends it too. Test: `ShaderQualityMigrationTest`.
### Visual quality additions

The mesh shader runs a number of analytic visual-quality features beyond
the original render-scale / shadow / AA tier knobs. All are shader-side
so they cost only uniforms + a few ALU ops per fragment, no texture
uploads, no extra passes. All are documented in
**`docs/graphics-settings.md`**; the engine-side bullet points:

| Feature | Surface area |
|---|---|
| `NormalPattern` | `Material::$normalPattern`, 9 procedural patterns (bricks, bumps, orange peel, hammered, hexagons, wood grain, scratches, cracked, fbm noise). Tangent space derived per-fragment via dFdx/dFdy. |
| `SurfacePattern` | `Material::$surfacePattern`, 4 wear patterns that modulate albedo/roughness/metallic (worn paint, rust, brushed metal, polished rings). |
| Kit patterns (2026-11-12) | Patterns for hard-surface kits, new ids only (codes appended, existing ones untouched; Vio shader copy only, like cobblestone / roof tiles / marble / sandstone, and not in `NormalPattern::all()` / `SurfacePattern::all()`, which stay pinned lists). Lengths are metres of mesh UV at `normalScale` / `surfaceScale` 1 (metric UVs, see `MetricMesh`); a scale of 2 halves every distance. **Normal** (each with a height field for cavity/parallax): `NormalPattern::FORMWORK` (13: 0.2 m board joints, 2.4 m panel joint, 0.6 m tie-hole grid), `AGGREGATE` (14: soft pits/bumps, two octaves), `BRUSHED` (15: anisotropic strands along U, 300/m, fading below a pixel), `HAMMERED_SOFT` (16: 0.33 m shallow dimples, no rim), `WOOD_PLANKS` (17: 0.12 x 1.2 m planks, per-plank grain spacing/phase, knots, gaps). **Surface**: `SurfacePattern::MOTTLE` (8: albedo +-8 % only), `WORN_PAINT_SOFT` (9: smoothstep chips, roughness/metal deltas <= 0.1), `WOOD_PLANKS` (10: per-plank tone +-11 %, same layout as the normal pattern at the same scale). `ProceduralPatternDispatchTest` checks every code has an arm in each dispatcher. |
| Kit patterns in the shader (`ShaderPath::KitPatterns`) | The kit patterns sit behind `PHPOLYGON_OMIT_KIT_PATTERNS`, an automatic path: a program is compiled with them only once a registered material uses normal code >= 13, surface code >= 8 or a splat layer with such a pattern (a later material rebuilds the programs once). Without kit materials the program is the old one: measured on an RTX 2080 (2026-11-12), D3D12 and D3D11, 12 normal-pattern tiles + 7 surface tiles + metal spheres + plain tiles are byte-identical to the previous shader (ungated, D3D12 differed by 1 LSB on up to 33 pixels per image: NVIDIA recompiles the whole program when arms are added). `ShaderPath::Refraction` is now also needed by `frost > 0`. |
| `VioRenderer3D::setHemisphereSpecular(float)` | Opt-in, default 0 (output byte-identical, nothing compiled). Where no cubemap is bound (no SetSky, no baked `reflection_probe`) a `useEnvironmentMap` material reflects the ambient light (`SetAmbientLight` colour x intensity; sky 1.2x / ground 0.6x by the reflection's up component, averaged as roughness rises) times the strength, scaled by the ambient shadow and AO and NOT by the key light's shadow. Without it Vio reflects a fixed bright sky tint times the sun shadow, so a rough metal in the sun's shadow renders black (`VioHemisphereSpecularRenderTest`: mean red < 3 off, > 20 on; D3D12 and D3D11, RTX 2080). Switching it rebuilds the mesh programs at the next frame start. A game reaches it through the renderer instance it creates (it is not a render command). |
| Frost without a scene copy | With 16 texture units or fewer (D3D11, D3D12 with FXC) `Material::$refraction` cannot copy the scene (unit 16). A pane with `frost > 0` then clouds what lies behind it: its cover rises by `0.55 * frost` of the remaining transparency (no blur, no shift); `frost = 0` is unchanged. With more units (WARP, D3D12 `shader_model => 6`) the scene-copy blur runs as before. The real blur on D3D11/FXC needs php-vio to bind sampler-less textures beyond 16 units (engine-requests, batch 2). `VioFrostFallbackTest` (skips above 16 units). |
| Surface relief | `Material::$cavity` (darkens pattern recesses) + `$parallaxDepth` (parallax occlusion, world units) over a height field per `NormalPattern` (`nh_*` in both mesh3d.frag copies - add a height function with every new pattern). Gated per player by `GraphicsSettings::$surfaceRelief` (Off/Cavity/Parallax). |
| `Upscaler` | `GraphicsSettings::$upscaler`: `Fsr1` = AMD FSR 1 (EASU + RCAS, `fsr_easu/fsr_rcas.frag.glsl`, MIT notice kept) in the vio present when renderScale < 1; `$upscaleSharpness`. Temporal: `Taau` (engine resolve), `Fsr3` / `Dlss` (php-vio native module) with `$upscaleQuality` presets - see "Temporal AA / TAAU" and "Native upscalers" above. |
| `GraphicsCapabilities` | `$engine->graphics->capabilities()` from the renderer: VRS, HDR10, low latency, MSAA, TAA, SSR, SDF fieldtracing, relief, upscalers. Settings UIs disable what is unsupported (GraphicsOptionsPanel does). Call it from a settings screen only: it starts the DLSS query, and `pendingUpscalers` lists what is not known yet (see "The DLSS query is lazy"). |
| `Material::$wetness` | Forward-renderer SSR surrogate. Up-facing fragments get smoother + darker + brighter-IBL pass. |
| `Material::$clearcoat` + `$flakes` | Carpaint extras consumed by `proc_mode == 10`. `Material::carpaint()` factory wires them in. |
| `ScreenSpaceAO` | Curvature-based AO via `dFdx(N)`. Tiers `Off/Low/Medium/High`. Shader uniform `u_ao_strength`. |
| `ColorGradingPreset` | Lift/Gamma/Gain + saturation. Six presets. Applied in linear space before ACES. |
| `GraphicsSettings::$vignetteIntensity` | Radial darkening evaluated against `gl_FragCoord / u_viewport_size`. |
| `GraphicsSettings::$volumetricFog` | 8-step in-shader ray-march with sun-aligned phase function, shadowed per step (one CSM tap, jittered start - no glow through walls). `DirectionalLight::$volumetricScale` scales the primary light's share (the day/night cycle sets `DayNightCycle::$moonScattering` for the moon). Independent from `SetFog`. |
| ACES tone mapping | Every mesh-shader exit path runs `toneMapACES()` before gamma. Vio's HDR tonemap pass uses the same curve. |
| Camera-following shadow + texel-snap | The shadow cascades of `VioRenderer3D` centre the shadow frustum on the camera and snap to the shadow-map grid. |
| `AreaLightHelper` | Forward-pipeline rectangular area light = grid of point-light samples summing to total radiance. |
| `ParticleEmitter` + `ParticleSystem` | Three tiers, best the context supports: (1) GPU simulation — spawn ring (`GpuParticleLedger`), `GpuParticleBaker::inject()` + `stepIndirect()` compaction, one `vio_draw_indirect` per emitter, only new rows cross the bus (needs php-vio >= `GpuParticleBaker::MIN_VIO_VERSION`, compute + vertex storage + indirect draws, an indexed mesh, `ParticleSimulation::Auto`). All emitters share one kernel per shader, dispatches are recorded into the open frame (`['async' => true]`), and CPU-written upload buffers rotate (`GpuParticleState::UPLOAD_ROTATION`) so no frame in flight reads the next frame's rows; `ParticleSystem::render()` writes the spawns of ALL GPU emitters with one buffer upload (`GpuParticleBaker::injectAll()`, each spawn dispatch reads its own range) - a buffer update is a staging copy per call on D3D12; (2) CPU simulation with GPU billboards; (3) CPU storage + flat `DrawMeshInstanced`. All tiers spawn through `spawnRows()`, so the `mt_rand` order is identical. `ParticleSystem(..., gpuSimulation: false)` or `simulation: Cpu` opts out. **Off screen** (`Frustum::sphereOutside()` on a generous reach sphere – spawn offset, lifetime travel with gravity, particle size and trail – after the emitter stood still for a lifetime): a GPU emitter pauses (no upload, no dispatch, no draw; `update()` keeps spawning into the ledger) and the first frame back integrates the whole pause in ONE step whose kernel parameter `hstep` (= the last regular frame step) reproduces semi-implicit Euler of that step size – `GpuParticleLedger::takePending(..., $catchUpStep)` solves the start rows for it; a CPU emitter only skips its draw, and only when its material is below the shadow alpha (0.9). `PHPOLYGON_NO_CULL=1` disables it. |
| Particle render modes and shapes | `ParticleEmitter::$renderMode` (`ParticleRenderMode`): `Billboard` (default, camera-facing), `Stretched` (velocity-aligned streak: local +Y along the velocity, `size + speed × $stretch` long, turned about that axis towards the camera, head at the particle, trail behind; billboard at rest or along the view ray – rain, sparks, water jets) and `WorldAligned` (world axes × size – a flat ring mesh with normal +Y as an expanding ripple). Flat particle meshes for Billboard/Stretched lie in local XY facing +Z; closed meshes work everywhere. One matrix source: `ParticleOrientation::write()` (CPU) and `GpuParticleBaker::MATRIX_GLSL`, spliced into the step and billboard kernels (step params 64 bytes, billboard input 8 floats/particle) – `GpuParticleBakerTest` compares both per mode. Spawn shapes: `$radialSpeed` (horizontal outward speed in a random azimuth about world Y – umbrellas, crowns; `$radialSpokes` > 0 snaps that azimuth to N evenly spaced spokes, the first along +X – separate fountain arcs, starburst rays, same single draw), `$spawnRadius` ± `$spawnRadiusJitter` (start on a horizontal circle/band, same azimuth); they draw one `mt_rand` (azimuth) plus one for the radius jitter after x, y, z, only when set – default emitters keep the RNG order. `$activeDistance` > 0: no spawning while the last rendered camera is further away (live particles run out, no burst on return; before the first frame the emitter spawns). Colour and alpha over lifetime: `colorOverLife` packs RGBA6 into one float per particle (`ParticleColor::pack()`), the instance carries it as `particleTint`; unpack with `floor(v + 0.25)` (never `+ 0.5`: from 2^23 up a float has no fraction bits and the half would round odd values up into the next channel). |
| `ScreenSpaceReflections` | Quality enum (Off/Low/High). The ray-marched pass runs on D3D, Vulkan and Metal; without it (tier Off, php-vio's OpenGL backend) `u_ssr_intensity` scales the wetness IBL lobe. |
| `AntiAliasing::Taa` | Temporal AA, resolved by `VioTaaPass` (see [docs/graphics-settings.md](docs/graphics-settings.md)); where it cannot run, `AntiAliasing::fallback()` maps it to FXAA. |

### Surface variation - tiled floors that do not look uniform (`Material::withSurfaceVariation()`, `SurfaceVariation`)

Large paved or stone areas vary by WORLD position without per-tile geometry (`SurfaceVariationTest`, `VioSurfaceVariationTest`):
a grid of tiles in world xz where each tile gets its own brightness (`tint`) and roughness jitter and a small tilt of its
normal (`tilt`), plus low-frequency worn / stained patches (`patches`, `patchScale`) that darken and roughen. One draw per
material, no new ids.

```php
$paving = (new Material(albedo: Color::srgb('#C2B8A3'), roughness: 0.86, normalPattern: 'bricks', normalScale: 1.4, normalIntensity: 0.45))
    ->withPatternWorldScale(1.0)                       // the joints in metres: 0.357 x 0.714 m bricks at normalScale 1.4
    ->withSurfaceVariation(SurfaceVariation::forBricks(1.4, 1.0, originX: 1200.0, tint: 0.14, roughness: 0.1, tilt: 0.05, patches: 0.6, patchScale: 4.0, seed: 3.0));
```

- **The grid is the game's statement** (`new SurfaceVariation($tileX, $tileZ, $yaw, $rowOffset, $originX, $originZ, ...)`): tile size
  in metres, turned by `$yaw` about (`$originX`, `$originZ`), every second row shifted by `$rowOffset` of a tile (0.5 = running
  bond). `SurfaceVariation::forBricks($normalScale, $worldAlong, $worldUp, ...)` derives it from the engine's 'bricks' normal
  pattern in world metres: a brick is `0.5 / (normalScale x along)` by `1 / (normalScale x up)` metres, offset by half a brick every
  second row, mortar 6 % of a brick on each side of its edge, so the jitter follows the joints the pattern draws. Put the origin
  near the surface: the cell hash loses precision far from it (a city 1200 m out).
- **Cells of a pattern** (`SurfaceCells`; `VioSurfaceCellsTest`): `forBricks()`, `forHexagons()` and `forCracked()` take the cells of
  the material's normal pattern itself, computed in the shader from the very coordinates the pattern is read at (mesh UV or
  `withPatternWorldScale`, times `normalScale`, after parallax), so tint, roughness and tilt line up with the joints on any mesh,
  also a turned one; the tile size, `$yaw` and row offset are unused there and the origin only places the wear patches. Up to
  v0.163.0 `forBricks()` built a tile grid from the origin instead, which drifted off the joints when the origin was not a
  multiple of a brick (the test measures one tint per cell: spread inside a cell 0.003 against 0.04 between cells; 'cracked'
  has 90 % equal neighbouring pixels). Hexagons are the skewed grid of the pattern; 'cracked' finds the nearest jittered site
  (a fixed 3 x 3 search per pixel).
- **Where it sits:** the vio mesh shader only (the Lite tier leaves it out like the other patterns), after the brick variation
  and before weathering; it adds to the bricks pattern's own per-brick tint, it does not replace it. A program is built with it only
  while a registered material uses it (`ShaderPath::SurfaceVariation`, an automatic omission), so a scene without such a material
  is the old frame byte for byte. It applies to opaque (alpha > 0.95) proc-mode-0 surfaces. A surface that is not axis-aligned
  to the grid (paths at 72 degrees) takes its own material with its own `$yaw`; the row offset is optional there (0).
- **Kill switches:** `GraphicsSettings::$effects['surface_variation'] = false`, or env `PHPOLYGON_SURFACE_VARIATION=0` (read once):
  every such material draws as without it, byte for byte. Register entry `SurfaceVariation::EFFECT` (tier Low, cost not measured,
  `Engine` registers it; a game entry of the same name wins).
- **Measured (2026-12-16, RTX 2080, D3D12, `VioSurfaceVariationTest`, 256 x 256, a 30 m floor of 'bricks' at normalScale 1.4 and
  tint 0.18, roughness 0.12, tilt 0.06, patches 0.8): the brightness spread over the floor (standard deviation of the red channel, 0..255) day 4.4 -> 8.2,
  dusk 7.0 -> 10.0, night 5.4 -> 7.7; effect switched off or material without it: identical frames.** Before / after PNGs
  with `PHPOLYGON_TEST_IMAGE_DIR` set. Not measured: GPU time of the block (a hash trio and one fbm per pixel, only where
  a material asks), Metal and the other backends' frames.

### Emission flicker - lamps and tubes that blink (`Material::withEmissionFlicker()`, `EmissionFlicker`)

A material's emission pulses, blinks or flickers in the vio mesh shader on the engine's animation clock (so no system rewrites
materials each frame); `EmissionFlickerTest`, `VioEmissionFlickerTest`:

```php
$tube = $base->withEmissionFlicker(new EmissionFlicker(hz: 6.0, depth: 0.4, waveform: FlickerWaveform::Noise, seed: 3.0, phaseComponent: 0));
```

- Brightness = emission x `1 - depth x (1 - w(t))`: `Sine` a soft pulse, `Square` on/off with short soft edges, `Noise` a new
  random level `$hz` times a second gliding between. Applied to the emission before the lit-window looks, so they flicker
  with it. `$seed` offsets the material's phase; `$phaseComponent` (0..2) offsets it per object from the instance parameters
  (`MeshRenderer::$shaderParams` / batch parameters) so a row of lamps does not blink in step - that needs
  `ProcModeShaderRegistry::enableInstanceParams()` before the first compile, else every instance shares the phase.
- **Comfort options win** (the renderer, per frame): reduced motion = steady at full brightness (the calm end image); the flash
  limit holds the rate at 2 Hz (`FLASH_SAFE_HZ`) and the depth at 0.5 (`FLASH_SAFE_DEPTH`) of the game's values;
  `GraphicsSettings::$effects['emission_flicker'] = false` switches it off. Register entry `EmissionFlicker::EFFECT` (flash class
  `Flashing`, reduced motion `Off`), registered by the `Engine`.
- A program contains it only while a registered material uses one (`ShaderPath::EmissionFlicker`, automatic omission; the Lite
  tier keeps it, like the emissive looks), so other scenes are unchanged. Vio mesh shader only; the light a lamp throws is its
  own `PointLight` / `SpotLight` and does not flicker with it (drive that from a system if needed).

### Shadowed point lights (`GraphicsSettings::$pointShadowLights`)

`PointLight::$castsShadow` lights draw a depth cube around the light. How many per frame is
`GraphicsSettings::$pointShadowLights` (0..`POINT_SHADOW_LIGHTS_MAX` = 8, default **1**, saved in
graphics.json only when it is not 1). With 1 nothing changed: one `samplerCube`, the best-ranked
light only. A light the budget leaves out is lit without a shadow.

- **Ranking** (`Rendering\Shadow\PointShadowPlanner`, pure PHP): `PointLight::$shadowPriority`
  (higher first), then the nearer influence sphere to the camera (0 inside it), then the nearer
  centre. Lights outside the view frustum never reach the renderer (`Renderer3DSystem` drops them
  before the light slots). `PointShadowPlanner::rank()` is the one ranking: the single cube (budget 1,
  and the fallback without layered targets) takes its first entry, so `shadowPriority` works there too;
  with equal priorities the winner is chosen by sphere distance, no longer by centre distance alone.
  `shadowResolution` only applies with several lights. A light keeps its slot while it stays inside the
  budget (the ranking of the others may change); lights are told apart by position, so a moving light
  is a new light each frame.
- **Storage**: more than one light switches the scene programs (define `PHPOLYGON_POINT_SHADOW_ARRAY`,
  decided when they are built and latched there, so `applySettings()` mid-frame only takes effect at the
  next frame boundary; a change of the budget between 1 and more rebuilds them) from the cube
  to ONE depth 2D array with six layers per light (`+X -X +Y -Y +Z -Z`) on the same sampler unit 5, so
  the sampler budget (12 registers) is unchanged. The shader maps a direction to face and uv itself
  (cube-map convention), the same depth compare, bias and 6-tap rotated PCF as the cube. php-vio has no
  cube-map array; without `VIO_FEATURE_RENDER_TARGET_LAYERED` (or when the target cannot be created) the
  budget is ignored and the single cube remains. Face size: the tier's cube size (shadow resolution / 4,
  at least 128) capped at 512; `PointLight::$shadowResolution` (or `AddPointLight::$shadowResolution`)
  lowers it per light to a power of two, down to 64 (small rooms), rendered into the corner of the layer.
- **Casters**: only the casters whose bounding sphere touches the light's sphere are drawn into a cube
  (`ShadowCasterGrid` over the frame's individual casters, `InstancedBatchCuller` for batches). The
  same light-emitting-surface exclusion as the single cube applies.
- **Persistent buffers and skinned casters**: a batch in a persistent instance buffer is drawn from its buffer
  (from its first instance) and signed by the bytes its command carries (`packedMatrices`; without them the cube
  redraws every frame). A `DrawSkinnedMesh` with `castShadows` whose instance spheres reach the light is drawn into
  the cube and signed by mesh version, cut-out look, models and poses (`PointShadowCasterTokenTest`).
- **Cache**: a cube is redrawn only when its light (position, radius, face size) or the set or matrices of
  the casters inside its sphere changed; the signature is a hash of those. Rooms are static, so a warm
  frame costs the query, the hash and one sampler fetch set, no depth pass; one moved piece of furniture
  redraws only the cubes whose sphere contains it. The matrices of individual casters are compared by
  object identity first (the same `Mat4` objects as last frame keep the grid), instanced batches by the
  CRC of their packed matrices. `VioRenderer3D::pointShadowStats()` = lights / cubes drawn / cubes kept.
  With `PHPOLYGON_PERF_POINT_REACH` (default, see "CPU submit of the 3D renderer") a batch is signed by its
  instances in reach, not whole, and the single-cube path is reused by the same rule.
- **Relative cost** (internal measurement 2026-11-25: synthetic row of 8 rooms with 40 casters each, one
  RTX 2080, D3D12 and Vulkan, three runs per backend, median frame including readback, unshadowed frame =
  100 %; the scene is small, so a fixed per-frame cost dominates and these are not scene-independent):
  the single cube is within a few percent; with the cache warm 4 lights cost about +15 % and 8 lights about
  +15-25 % (the per-pixel lookups and the per-frame planner/caster query, no depth pass); with every cube
  redrawn every frame 4 lights cost about +55-65 % and 8 lights about +75-85 %. The cache is what keeps several
  lights affordable: static rooms should stay warm, and the number of simultaneously MOVING casters inside
  light spheres is what costs.
- **Not done**: spot lights still have one shadow map (`renderSpotShadowPass`); a spot array needs the same
  slot/cache machinery with a perspective map per light and is the follow-up.

### Interior volumes and the sky (`InteriorVolume::$blocksSky`)

An `InteriorVolume` drops the direct sun (by its strength, 0.5 m soft edge inside the box) and three quarters of
the sky reflection; the ambient stays. Surfaces inside still see the sky: the other quarter of the reflection, a
`SetSkyAmbient` ambient, the sun's shadow map dimming their ambient, the clearcoat's sun highlight and the figure
rim - a room with a door to the open sky gets brighter or darker when the outside does. `blocksSky: true` (opt-in,
default false) cuts all of that, scaled by the volume's mask: the sky ambient gives way to the flat
`SetAmbientLight` one (which therefore applies inside even while `SetSkyAmbient` is on), the sky cube / tint in
reflections gives way to the room's ambient at full weight (so metals stay lit), the sun leaves the ambient, the
clearcoat and the rim alone, and the clearcoat's own reflection goes (it exists only while a directional light
does). This holds for whatever environment cube is bound, a baked `reflection_probe` included. Not covered: the baked SDF probe
field and the ray-traced GI (both visibility-aware), and the screen-space GI gather's albedo estimate with
`SetSkyAmbient` on. A game that switches a volume's strength between 0 and 1 still sees that step: keep the
strength constant and let the sky change outside. The flags reach the shader as `u_interior_sky_block` (one
component per slot); without any of them the mesh shader's output is byte-identical to before (checked on D3D12,
RTX 2080, Full and Lite, forward and MRT). Tests: `InteriorVolumeSystemTest`, `VioInteriorSkyBlockTest`.

### Sky colours of the reflection fallback (`SetSkyColors`)

`u_sky_color` and `u_horizon_color` are the sky a reflection shows where no cubemap, probe or `SetSky` cube is bound: the vio mesh
shader's own IBL fallback (`sampleEnvironmentProbe()`), a rim light's sky tint, and every game snippet that mixes them into a water or
glass look. Up to v0.161.0 `VioRenderer3D` never read `SetSkyColors` (`DayNightSystem` emits one every frame) and wrote the fixed
day values `(0.55, 0.70, 0.85)` / `(0.85, 0.88, 0.92)` into both uniforms, so a night scene reflected a bright day sky. Now the latest
`SetSkyColors` of the list (sticky, like `SetSky`) feeds them; without one the renderer writes the old day values, so frames of a game
that never sent the command are unchanged. Only the vio shaders have these uniforms (the OpenGL and Metal mesh shaders do not use
them). `VioSkyColorsTest`: a smooth metal ball without cubemap, mean 218.5 with no command and with the day colours, 33.1 with night
colours, the last command kept in a frame that sends none (RTX 2080, D3D12, 2026-12-16).

### Wave animation of vertex-animated materials (`Renderer3DSystem`)

`SetWaveAnimation` goes out every frame: amplitude `0.1 + wind*0.25 + storm*0.35`, frequency `0.4 + wind*0.15 + storm*0.15`, and a phase that is the system's own update-step clock; the vertex shader waves on `u_time + u_wave_phase`, i.e. two clocks (twice the speed, and a pinned or paused animation clock does not stop the water). All defaults are unchanged; a game opts in: `setWaveState(?amplitude, ?frequency)` (explicit values, null keeps the formula for that one), `setWaveInertia(seconds)` (exponential follow per update step, so gusts do not pulse the wave height), `setWaveClockFollowsAnimation(true)` (phase 0: the waves run on `u_time` alone, so pause, slow motion, reduced motion and `setAnimationTime()` act on them). Test: `Renderer3DSystemWaveStateTest`.

### Wind from rain and snow (`Wind::$rainWind`, `Wind::$snowWind`)

`WindSystem` adds `rainWind * Weather::$rainIntensity + snowWind * Weather::$snowIntensity` to the wind's resting intensity (before the storm boost and the gusts). Both default to 0: rain and snow leave the wind alone, as before. Test: `WindSystemTest::testRainAndSnowCarryWindOnlyWhenTheWindSaysSo`.

### Weather darkness (`Weather::lightDarkness()`)

`Weather::lightDarkness()` (0..1) = max(clamp((cloudCoverage - 0.5) / 0.5) * 0.75, rainIntensity,
snowIntensity, stormIntensity, fogDensity), clamped: how much the weather darkens the day, for gating
artificial light (room lamps that switch on when it gets dark enough) independent of the time of day.

### Anti-patterns

- **Do not** mutate `GraphicsSettings` fields directly - use `with(...)` and
  `$engine->graphics->update(...)` so the immutable round-trip emits events
  and persists deterministically.
- **Do not** call `$renderer3D->applySettings()` from game code. Always go
  through `$engine->graphics` so events, persistence, and texture-manager
  updates stay in sync.
- **Do not** put `TextureQuality` or `MeshLodTier` into the adaptive stack -
  hot-swap cost (re-upload textures, regenerate meshes) dominates any
  frame-time gain.
- **Do not** add `applySettings()` paths that bypass `GraphicsSettings::with()`
  - the immutable round-trip is what makes change events deterministic.
- **Do not** add new procedural normal/surface patterns to the forward mesh shader only:
  `resources/shaders/source/vio/mesh3d.frag.glsl` and whatever mirrors it (G-buffer pass) change together, and
  `NormalPattern::codeFor()` / `SurfacePattern::codeFor()` with them.
- **Do not** ship gamma-only output paths in mesh-shader exits. Every
  exit must call `outputColor()` so colour grading + tone-map + vignette
  stay consistent across paths.
- **Do not** sidestep `AreaLightHelper` by emitting many `AddPointLight`
  commands from game code "to look like an area light". The helper
  preserves total radiance across sample counts; manually-placed grids
  do not.

---

## Build system

The build pipeline (`src/Build/`) compiles a game project into a standalone
executable. CLI entry point: `bin/phpolygon`.

### Usage

```bash
php -d phar.readonly=0 vendor/bin/phpolygon build                # auto-detect platform
php -d phar.readonly=0 vendor/bin/phpolygon build macos-arm64     # specific target
php -d phar.readonly=0 vendor/bin/phpolygon build all              # every platform
php vendor/bin/phpolygon build --dry-run                           # show config only
php -d phar.readonly=0 vendor/bin/phpolygon build all --phar /tmp/game.phar  # reuse one PHAR across targets
```

The optional `--phar PATH` flag enables a cross-target PHAR cache. The staged
PHP code is identical for every desktop target of the same variant/build-type,
so the PHAR only needs to be built once: the first target builds it and persists
it at `PATH`; every later target reuses it, skipping the vendor + stage + PHAR
phases (only micro.sfx + combine + package run). This roughly triples
all-four-target throughput. iOS never participates (it links the staged tree and
has no PHAR). The flag is optional and additive — omitting it preserves the
classic per-target build.

### 7-phase pipeline

1. **Vendor** — `ProductionVendor`: copies composer.json + composer.lock (path
   repositories made absolute, root autoload paths mirrored for the classmap)
   into `<build temp>/composer` and runs `composer install --no-dev
   --optimize-autoloader --no-scripts` there. The project's `vendor/` and
   `composer.lock` are only read, so parallel or failed builds never touch the
   dev install, and a failing Composer fails the build with its output.
   `PHPOLYGON_COMPOSER` overrides the Composer command. The temp dir is unique
   per build call.
2. **Stage** — copy src/, the production vendor/, assets/, resources/ into temp dir, resolve
   symlinks, exclude tests/docs/editor via glob patterns; `resources.external`
   and `resources.exclude` paths stay out (see Configuration). Then 2b build-type
   constants, 2c UI transpile, 2d `assets.meshes = binary` (staged `*.mesh.json`
   → `*.mesh.bin`; `PharBuilder::pruneExcluded()` afterwards holds the compiled
   files to `resources.exclude` too)
3. **PHAR** — create game.phar with a custom stub that handles micro SAPI
   detection, macOS .app bundle paths, resource extraction, and engine bootstrap.
   The PHAR carries a build id (`.phpolygon-build-id`, hash of the staged
   assets/ + resources/), the stub the same id

> Phases 1–3 are PHAR-producing and identical across desktop targets of the same
> variant/build-type. With `--phar PATH`, they run once for the first target and
> are skipped on every later target (the cached PHAR is reused).
4. **micro.sfx** — resolve static PHP binary (explicit `--micro-sfx` path, else
   the asset the runtime release publishes now, see "Runtime cache")
5. **Combine** — concatenate micro.sfx + game.phar into single executable
   (macOS: micro.sfx + a small launcher, see "macOS bundle layout")
6. **Package** — platform-specific: macOS `.app` bundle with Info.plist,
   Linux/Windows flat directory
7. **Report** — PHAR size, binary size, bundle size

### Configuration

`build.json` in game project root (optional, falls back to composer.json):

```json
{
  "name": "MyGame",
  "identifier": "com.studio.mygame",
  "version": "1.0.0",
  "entry": "game.php",
  "run": "\\App\\Game::start();",
  "php": { "extensions": ["vio", "mbstring", "zip", "phar"] },
  "phar": { "exclude": ["**/tests", "**/docs"] },
  "resources": {
    "external": ["assets/audio", "resources/video"],
    "exclude": ["assets/audio/raw-takes", "assets/**/*.wav"]
  },
  "icon": "resources/icon.png",
  "platforms": {
    "macos": { "minimumVersion": "12.0" }
  }
}
```

`phar.exclude` adds per-segment patterns to `BuildConfig::DEFAULT_PHAR_EXCLUDE`
(tests, docs, examples, benchmarks, `*.log`, …) — it never replaces them. The
patterns filter the staged `vendor/` only; `src/` ships in full, `assets/` and
`resources/` minus `resources.external` / `resources.exclude` (below). On top, `PharBuilder::VENDOR_CLEANUP` drops whole vendor paths:
Composer's `vendor/composer/tmp-*` download leftovers, development files in
every package root (dotfiles, `*.md`, `composer.lock`, phpunit/phpstan/psalm
configs — a path-repo checkout carries all of them) and the engine's tooling
directories and `Generated/*.json` sidecars. A package root's LICENSE/COPYING/
NOTICE file always ships.

`resources.external` lists project-relative paths (folders or single files,
under any root: `assets/…`, `resources/…`, `runtimes`, …) that ship loose next
to the executable (macOS: `Contents/Resources/`) and **never** in the PHAR. A
bare name without `/` (`"shaders"`) still means `resources/shaders`. Globs are
rejected here (they belong in `exclude`). Native loaders that cannot read
`phar://` (audio, big textures) need their folders external.

`resources.exclude` lists project-relative glob patterns (`PathGlob`: `*`/`?`
inside one segment, `**` across segments, `[...]` classes; a match on a folder
covers everything below it) that ship **nowhere** - neither in the PHAR nor among
the external files. For raw sources and tool inputs that sit inside a shipped
folder (recording sources, reference takes, `.psd`). It applies to every way a
file ships: PHAR staging, the compiled meshes of phase 2d, the external copy
(and with it what `resources.trimPython` later trims - trimming only removes),
the iOS bundle. Both lists are validated when build.json loads: relative paths
only, no `..`, no absolute/drive paths.

`phar.compression` (`"gzip"` default, or `"none"`) decides how the PHAR stores
its entries. gzip compresses every entry (`Phar::compressFiles(Phar::GZ)`); asset-heavy
archives (mesh JSON, BC7 texture data) shrink to roughly a sixth, while the stub's
start-up extraction costs the same, because inflating is paid back by reading far
fewer bytes. The build PHP needs zlib (the build fails loudly otherwise), and so
does the runtime: the stub refuses to start without `ext-zlib` and says so in
`game.log`, before it reads anything from the archive. The engine's static runtimes
carry zlib (static-php-cli pulls it in for phar/openssl, and for zip/curl on
Windows). Any other runtime must too, or the game sets `"compression": "none"`.

### Application icon

`build.json` `icon` names one square PNG (at least 256 px, 1024 recommended); the build makes every
platform's icon from it in plain PHP (`Icon\Png`, no GD, no Apple or Windows tools), so a Windows or macOS
target gets its icon on any build host, Docker included.

```json
"icon": "resources/icon.png",
"icon": { "source": "resources/icon.png", "small": "resources/icon-16.png" },
"platforms": { "windows": { "icon": "art/app.ico" }, "macos": { "icon": "art/app.icns" }, "linux": { "icon": "art/app.png" } }
```

- `small` (optional): a square PNG drawn for small sizes; it makes every size up to min(32, its size).
- `platforms.<os>.icon` (optional) replaces what `source` would give that platform: a finished `.ico`
  (Windows), `.icns` or `.png` (macOS), `.png` (Linux, shipped as it is). The old `platforms.macos.icon`
  `.icns` works as before; when its file is missing the build warns and uses `source`, or ships no icon
  (and no longer writes a dangling `CFBundleIconFile`). Any other configured file that is missing fails the build.
- Shrinking: area averaging with premultiplied alpha (`Icon\IconResampler`): halves down from the source,
  each size from the smallest step at least four times larger. Deterministic bytes on every host.
- **Windows:** `Build\Icon\PeIconWriter` writes RT_ICON 1..7 + RT_GROUP_ICON 1 (16, 24, 32, 48, 64, 128
  as 32-bit DIB, 256 as PNG) into a copy of the bare micro.sfx before the PHAR is appended (GameBuilder
  phase 4a). The whole resource tree is rewritten, other resources (version info, manifest) are kept,
  the old icons dropped. The new tree goes into a new last section (`.rsrc`; the old one stays unreferenced
  as `.rsrcold`) or replaces the resource section when that is last. micro finds its payload at the end of
  the last section (`php_micro_fileinfo.c`; an RCDATA 12345 size record is rewritten when present), so the
  embedded ini and the PHAR are found as before; checksum and SizeOfImage are recomputed. A file with data
  after its sections is refused, an Authenticode signature removed (sign after the build). Measured
  2026-11-06 on the php 8.5 micro.sfx of the runtime release (59.7 MB): patch 2.1-2.3 s (2 runs) incl.
  decoding the 1024 px source; the exe grows by 116 KiB and runs, ini and PHAR intact; `PrivateExtractIcons`
  returns all seven sizes. Other ways were not taken: rcedit runs only on Windows, static-php-cli
  `--with-micro-logo` needs a self-built runtime per game.
- **macOS:** `Contents/Resources/AppIcon.icns` (`Build\Icon\IcnsFile`: PNG entries icp4, ic11, icp5, ic12,
  ic07, ic13, ic08, ic14, ic09, ic10 and a TOC; entries above the source size are left out),
  `CFBundleIconFile` set. The bundle staged for Steam is a copy of it, so it carries the icon too.
  `iconutil -c iconset` and `sips` on macOS 27.2 read every entry at its size (2026-11-06). No `icp6`:
  iconutil takes it for 48 px. A bundle's icon in Finder/Dock is not yet checked on a Mac.
- **Linux:** `<identifier>.png` (256 px), `.DirIcon` (the same PNG) and `<identifier>.desktop`
  (`Icon=<identifier>`, `Exec=<binary>`, `Categories=Game;`) at the package root - the AppDir layout
  appimagetool takes; the engine builds no AppImage itself.
- **Window:** the build stages `resources/phpolygon-window-icon.bin` (`Icon\WindowIconSet`: 16-256 px RGBA,
  zlib; measured 2026-11-06 on a flat-coloured 1024 px icon: 18.8 KB, read in 6 ms) into the PHAR; `Engine::run()` applies it right after the window opens
  (`Runtime\WindowIcon`, `Window::setIcon()`). `VioMainWindow` uses php-vio >= 2.41 `vio_set_window_icon`
  (gated by `function_exists`; older php-vio keeps the default icon; Wayland has none).
  Needed on Windows: php-vio's window class uses the system's default icon, not the exe's. The php 8.5
  Windows runtime of the release (checked 2026-11-06) still carries php-vio 2.40.3: a built game logs
  "Window icon: not supported" and keeps the default window icon until the runtime has php-vio 2.41.
  `EngineConfig::$windowIcon`: null = the build's set (none in an unbuilt game; none inside a macOS .app,
  whose bundle icon already is the Dock icon), '' = none, a path = a square PNG shrunk at start-up (for
  development; 1.07 s for a 1024 px PNG, measured 2026-11-06) or a prepared set.
- Tests: `tests/Icon/*`, `tests/Build/Icon/*` (ICO/ICNS byte layout, PE edits on a synthetic PE32+, the real
  runtime when `PHPOLYGON_TEST_MICRO_SFX` or the resolver cache has one), `PlatformPackagerTest`, `WindowIconTest`.

### Start-up extraction (stub + `Runtime\BundleExtractor`)

Native loaders cannot read `phar://`, so the stub copies the PHAR's `assets/` and
`resources/` to disk - **once per build id**, not per start. A marker
(`.phpolygon-extracted.json`: build id + file list) is removed first and written
last via temp+rename; every file lands as `*.part-<pid>` and is renamed into
place, so an aborted start just extracts again. Target:

- writable install dir (Windows/Linux, Steam library): in place next to the
  executable; nothing is ever deleted there (a stale name may be a store file);
- signed macOS `.app` or a read-only install: the build pre-extracts into the
  bundle (`PlatformPackager::preExtract`), so the marker already matches and
  nothing is written; otherwise the user cache (`BundleExtractor::userCacheDir`:
  `~/Library/Caches/<identifier>`, `%LOCALAPPDATA%\<identifier>`,
  `$XDG_CACHE_HOME/<identifier>`), with the install's loose (external) entries
  symlinked in, so `PHPOLYGON_PATH_ASSETS` still sees one tree.

`PHPOLYGON_PATH_ASSETS` / `_RESOURCES` are defined after the extraction and point
at wherever the files are. Inside a `.app` the stub never writes to the bundle:
`PHPOLYGON_PATH_LOGS` = `~/Library/Logs/<name>` (game.log; `Engine::log()` and
`Engine::logFilePath()` follow it), `PHPOLYGON_PATH_SAVES` / `_MODS` =
`~/Library/Application Support/<identifier>/{saves,mods}`. `PHPOLYGON_PATH_ROOT`
stays `Contents/Resources` (external resources live there). Outside a bundle all
of these stay next to the executable. The stub locates itself via `__FILE__`
(binary in micro SAPI, the `.phar` otherwise), so a built PHAR also runs with
`php game.phar` - the tests do exactly that.

### macOS bundle layout

```
<Name>.app/Contents/MacOS/<Name>            micro.sfx (signed) + php.ini block + launcher
<Name>.app/Contents/Resources/<name>.phar   the one PHAR (PlatformPackager::macPharFile())
<Name>.app/Contents/Resources/assets|resources|<external>   pre-extracted + external, with marker
```

The launcher (`PharBuilder::generateMacLauncher()`) writes
`~/Library/Logs/<name>/boot.log` before it requires the PHAR, so a start that
dies early is still visible. Because the binaries carry only the launcher, the
macOS bundle staged for Steam (`docker/steam-upload.sh steam_make_universal`) is
Apple Silicon only (Intel Macs are not supported): `<Name>-arm64` behind a shell launcher
(`docker/macos-launcher.sh`, or the game's own via build.json
`platforms.macos.launcher`) that starts arm64 via `sysctl hw.optional.arm64` +
`arch -arm64` (Rosetta-safe), forwards SIGTERM/INT/HUP and logs to
`~/Library/Logs/<name>/launch.log` (binary, stderr, exit status - 137 = SIGKILL,
e.g. a rejected signature; previous start as `.1`). Log files rotate once per
start: `game.log` → `game.log.1`, `boot.log` → `boot.log.1`. The upload stages
all depots on the container's own filesystem (`STEAM_STAGE`, default
`/tmp/phpolygon-steam-content`: chmod on a Windows bind mount may not stick),
sets and verifies the executable bits, and aborts when a binary or `.dylib`
lacks its arm64 slice (a `.dylib` below a folder named for one architecture -
`runtimes/macos-x86_64/…`, `lib-arm64/…` - needs only that one) or when a depot holds two paths
that differ only in case (Steam maps them case-insensitively and fails the depot).
`steam_upload_many <target>...` (used by `build-all.sh`; `steam_upload` is its
one-target case) prepares every target first (builds, staging - each build type
once, side by side -, optional `STEAM_STAGE_HOOK`, file check, VDFs; any failure
uploads nothing), then runs ONE `steamcmd +login … +run_app_build <vdf>… +quit`.
steamcmd's output goes complete to `steam/output/steamcmd-<date>.log`; the terminal
shows a plain-line status block per app (label = `uploads.<t>.label` or the target
name) parsed from this run's `depot_build_*/app_build_*` logs (mtime ≥ start),
upload MB/s from `/proc/net/dev`, then a per-depot summary (manifest, chunks,
files, duration) and the log tail on failure. Tested without Steam by
`docker/tests/steam-upload-test.sh` + `fake-steamcmd.sh`; details in `docker/README.md` §4. Signing (`docker/build-all.sh`): a copy of the bare micro.sfx (outside the cache,
passed as `--micro-sfx`) is ad-hoc signed before the launcher is appended, with JIT/library entitlements
(`allow-jit`, `allow-unsigned-executable-memory`, `disable-library-validation`);
`MAC_HARDENED=1` adds the hardened-runtime flag. **Unverified on hardware** -
run a build once on an Apple Silicon Mac.

### Runtime cache

Everything a build downloads from a GitHub release (micro.sfx, vulkan-1,
d3dcompiler_47, the Steam API library, DXC, a DLSS release) follows one rule
(`Build\ReleaseAssetCache`): **a cached file is used only while the release still
publishes what it was made from.**

- Next to every cached file lies `<file>.asset.json` with the published asset
  (release, name, id, `updated_at`, size, digest). Validity never depends on the
  file existing, on its mtime or on its content - signing or touching it changes
  nothing. The digest decides when known (an identical re-published asset stays
  current), else id + `updated_at` + size. **No sidecar = stale**; a file copied
  into the cache by hand is replaced (use `--micro-sfx`).
- Downloads are checked against the release's size and digest and written via a
  temp file; the sidecar is written last.
- Release index unreadable (offline, rate limit, a tag being re-published) =
  the build **fails**, also for optional libraries. `PHPOLYGON_RUNTIME_OFFLINE=1`
  allows the cached files that have a sidecar of the same release, with a
  `WARNING ... UNVERIFIED` log line; an index that answers is always obeyed.
- An asset the release publishes but that cannot be downloaded fails the build
  (DLSS: warning, built without it). An asset it does not publish is left out
  (micro.sfx: error), even when a cached copy exists.
- `phpolygon runtime:fetch <target> [--variant] [--php-version] [--path-file]` runs
  the same resolution on its own; `docker/build-all.sh` prefetches with it and
  never writes into the cache. It exports `PHPOLYGON_BUILD_HARNESS`; inside a
  build image without it (older script, which signed the cache in place) macOS
  targets are refused until the image is rebuilt.
- The log says per file `downloaded and cached` or `verified current`, and per
  runtime the php-vio version. Only a runtime of the build host can say it (it is
  run, `Build\RuntimeProbe`); for the others the log says `unknown` - the release
  states no version and the binaries carry no marker that holds across compilers.
- Cache dir: `$PHPOLYGON_HOME/build-cache`, else `~/.phpolygon/build-cache`.
  Releases repository: `$SPC_REPO`, else `hmennen90/static-php-cli`. FSR 3 files
  are pinned by SHA-256 instead.

### Build classes

| Class | Purpose |
|---|---|
| `BuildConfig` | Loads build.json + composer.json, provides all settings |
| `ProductionVendor` | `composer install --no-dev` into a working copy of composer.json/lock; the project's vendor/ and lock stay untouched |
| `PharBuilder` | Stages sources (minus external/excluded paths), builds PHAR with custom stub + build id, macOS launcher |
| `PathGlob` | build.json path patterns (`resources.external` / `resources.exclude`): validation + matching |
| `Runtime\BundleExtractor` | Stub-side: extract PHAR assets/resources once per build id (marker, atomic, cache fallback with links) |
| `StaticPhpResolver` | Resolves micro.sfx binary + Windows runtime libs (vulkan-1, d3dcompiler_47, DXC `dxcompiler.dll`/`dxil.dll` from the latest DirectXShaderCompiler release for Shader Model 6, Steam API) through the runtime cache |
| `ReleaseAssetCache` / `ReleaseAsset` | The one rule for cached release files: identity sidecar, verified download, offline opt-in (see "Runtime cache") |
| `RuntimeProbe` | Asks a runtime of the build host for its php-vio version |
| `PlatformPackager` | Creates .app bundle, Linux dir, Windows .exe |
| `Icon\AppIconConfig` / `Icon\AppIconBuilder` | build.json `icon` + `platforms.<os>.icon`; makes the .ico entries, .icns, Linux PNG and window icon set (see "Application icon") |
| `Icon\IcoFile` / `Icon\IcnsFile` / `Icon\PeIconWriter` / `Icon\PeImage` | .ico and .icns writers/readers; icon resources in a PE runtime |
| `GameBuilder` | Orchestrates the 7-phase pipeline |
| `BuildHookRunner` | Runs build.json `hooks.beforeBuild` before staging (see below) |
| `BuildConstants` | Build type constants: rewrite `define()` in the staged bootstrap files, resolve what a set of sources defines |
| `BuildVerifier` / `BuildVerification` | Checks a built PHAR / package against build.json (see "Build verification") |
| `MicroIni` | Encodes build.json `php.ini` as the ini section between micro.sfx and PHAR (see below) |
| `UpscalerConfig` | Parses/validates build.json `upscalers` (see below) |
| `NativeUpscalerResolver` | FSR 3 / DLSS runtimes for a target: FidelityFX SDK tag (checksummed) or folder; DLSS plugin from a folder or a private GitHub release; cached; warnings, except a cached DLSS release that cannot be verified (build fails, see "Runtime cache") |
| `ThirdPartyNotices` | `THIRD-PARTY-NOTICES.txt` next to the binary (AMD MIT text, NVIDIA notices) |
| `HttpClient` / `StreamHttpClient` | GET without auto-redirect (the resolver decides who gets the token); fake it in tests |
| `PrebakeProgress` | Progress lines of a pre-bake hook (see "Pre-bake progress and worker pool") |
| `PrebakePool` / `PrebakeTask` / `PrebakeTaskResult` | Runs a pre-bake's worker processes, logs in files, dead-worker detection |

### Embedded php.ini

The combined executable ignores php.ini files, and startup-only settings (OPcache, its JIT) cannot be changed with `ini_set()`. `build.json` `php.ini` embeds them: `GameBuilder` writes the section `spc micro:combine -I` would (`"\xfd\xf6\x69\xe6"`, big-endian length, `key=value` lines) between micro.sfx and the PHAR. No runtime rebuild is needed; OPcache is compiled into PHP 8.5 runtimes.

```json
"php": { "ini": { "opcache.enable_cli": "1", "opcache.jit": "tracing", "opcache.jit_buffer_size": "128M" } }
```

Once OPcache is on (`opcache.enable_cli` or `opcache.enable` truthy), `MicroIni::settings()` forces `opcache.validate_timestamps=0` and `opcache.file_update_protection=0`, over whatever build.json says: the embedded script has no file behind it, and the timestamp check (`zend_get_file_handle_timestamp`) read script text as a pointer – SIGSEGV before the first line on macOS. The script never changes, so the check is useless on every platform.

### Build hooks

`build.json` `hooks.beforeBuild` lists commands a build runs in the project root before it stages the game (asset pre-bakes, generated data). They run once per build that creates a PHAR; `--phar` reuse targets skip them. A failing hook fails the build; `PHPOLYGON_SKIP_HOOKS=1` skips them.

`hooks.afterPackage` (same form) runs **per target**, also on `--phar` reuse, once the bundle is assembled: `PHPOLYGON_BUILD_OUTPUT` = the `.app` or flat dir, `PHPOLYGON_BUILD_RESOURCES` = where external resources went (`Contents/Resources` or the flat dir), plus the `PHPOLYGON_BUILD_*` target vars. The place for per-target files (platform runtimes) and checks before upload.

```json
"hooks": { "beforeBuild": [
  { "run": ["@php", "-d", "memory_limit=-1", "tools/prebake.php"], "requires": ["imagettftext"], "runtimeVariant": "steam" }
] }
```

`@php` resolves to `PHPOLYGON_HOOK_PHP`, else the PHP running the build when it has every `requires` function, else the game's static runtime (micro.sfx for the host, variant `runtimeVariant`) wrapped as a runner taking `[-d key=value]... script [args]` with the runtime's libraries (Windows DLLs, Steam API) copied next to it - so a hook can use the shipped game's extensions inside a build container whose PHP lacks them. Hooks see `PHPOLYGON_BUILD_PLATFORM/ARCH/VARIANT/TYPE`, and `PHPOLYGON_HOOK_PHP` names the interpreter of an `@php` hook: start further PHP processes with it, because `PHP_BINARY` is empty inside a micro runtime.

The runner's `-d` options are `ini_set()` calls, so startup-only settings (`opcache.enable_cli`, `opcache.jit_buffer_size`) cannot come from them. The runner therefore embeds a startup ini section (`MicroIni`) of `BuildHookRunner::RUNNER_INI` (OPcache on, tracing JIT, 128M buffer) overridden by build.json `php.ini`: hooks and the workers they start run with JIT (`opcache_get_status()['jit']['on']`), and a `-d opcache.jit=...` still switches the mode per process. A `-d` the runner cannot apply prints `runner: <key> is fixed at startup, keeping <key>=<value>` to stderr. php-vio starts its window system at module startup, before any PHP code runs: without a display (a build container) every hook and worker printed two `GLFW` warnings (`error 65544 ... DISPLAY ... missing`, `Failed to initialize GLFW`). On a Linux host with neither `DISPLAY` nor `WAYLAND_DISPLAY`, hooks therefore get `VIO_PLATFORM=null` unless the caller sets `VIO_PLATFORM` (`BuildHookRunner::withoutWindowSystem()`); workers inherit it. The null platform has no windows and no OpenGL context, but `vio_audio_encode` and `vio_text_bitmap` work. Windows and macOS hooks keep the native platform.

### Pre-bake progress and worker pool

A pre-bake hook reports through `PrebakeProgress` (STDERR, one flushed line per message, no ANSI/`\r`, so STDOUT stays the script's own): `plan()` at the start (`voice: 673 to render, 14738 up to date, 8 processes` - the text is the hook's), then at most one line per `stepPercent` step (5 %) at least `minInterval` (10 s) apart, a heartbeat after `heartbeat` (60 s) without one (`voice: 263/673 (39 %) – 52 s, ~1 min 20 s left`), and `finish($detail)` with the duration (`voice: done – 673/673 in 2 min (3 failed)`, `done – nothing to do in 0.4 s`). Clock and output are injectable. `PrebakeProgress::strict($env = 'PHPOLYGON_PREBAKE_STRICT')` says whether failed parts should fail the hook (`1`/`true`/`yes`/`on`); a game passes its own variable name.

`PrebakePool($label, $jobs, $progress, failFast: ...)->run(list<PrebakeTask>)` starts the workers, at most `$jobs` at a time. Each `PrebakeTask` is a command (no shell), a log file that gets STDOUT and STDERR through **one** handle (two handles on one file overwrite each other on Windows), STDIN from the null device, optional `env` over the parent's, and `parts` (default 1). **No pipes:** `stream_select()` on pipes does not work on Windows. A worker that settles many parts reports through `poll` (a closure, typically counting the entries of a result file the worker rewrites after each part; polled every `pollInterval` s, `null` keeps the last count); without one its parts count when it ends. A task fails when it cannot start, exits ≠ 0, dies by a signal (9 hints at the OOM killer) or exits 0 below its `parts`; the pool reports it at once (`ERROR <label>: <name> failed (exit code 255) – 212 of 400 not done, log (<path>):` + the last `logTail` lines), keeps its log and counts its parts as settled. A successful task's log goes to `onFinish` and is deleted. Default: the others go on; `failFast` terminates the running workers (`stopped`) and starts no more. `run()` returns one `PrebakeTaskResult` per task (`failed()`, `reason()`, `exitCode`, `signal`, `done`, `missing()`, `log`); the exit code is the caller's decision. Tests: `tests/Build/PrebakeProgressTest.php`, `tests/Build/PrebakePoolTest.php` (real PHP workers).

### Build types and verification

`buildTypes.<type>.constants` are written into the staged bootstrap files - `bootstrap.php` and every
file of `phar.additionalRequires`, wherever one has `define('NAME', ...)` (`BuildConstants::apply`).
A constant none of them defines fails the build (it used to be skipped silently when the game kept its
flags outside `bootstrap.php`, shipping a demo as the full game).

Every `phpolygon build` then checks the artifact (`BuildVerifier`, phase 6c, also for a reused
`--phar`); a problem fails the target, `PHPOLYGON_SKIP_VERIFY=1` turns it into a warning:

- each constant any build type sets resolves, inside the PHAR, to the requested type's value; the ones
  the type leaves alone keep the project's own value (a full build never carries a demo flag). Only the
  `define()` calls are read, first one in require order wins, values must be constant expressions;
- `verify.versionConstant` equals build.json `version`;
- every path of `verify.files` (`"*"` plus the type) ships non-empty, in the PHAR or among the external
  resources - for git-ignored files a fresh checkout silently lacks (tokens, keys).

```json
"verify": { "versionConstant": "GAME_VERSION", "files": { "*": ["resources/bugreport/token"] } }
```

`phpolygon verify-build [path] [--type T]` checks finished packages: a `.phar`, a macOS `.app`, a package
dir or a combined binary (its PHAR is found by the stub's `PharBuilder::STUB_MARKER`, since the runtime
itself contains `__HALT_COMPILER`); without a path every `build/<platform>-<arch>*` dir, the type taken
from the dir name. `docker/build-all.sh` runs it on every built target before an upload.

**One PHAR for every build type.** Types differ only in their constants, so `phpolygon build --phar NEW
--derive-phar BUILT` makes a missing `NEW` from a PHAR already built for another type
(`PharBuilder::deriveBuildType`: copy, rewrite the bootstrap files with `BuildVerifier::typeConstants()` -
the type's values and the project's for the rest, so deriving from another non-full type is safe). No
hooks, no production install, no staging, no compression of the archive: ~2 s instead of a full PHAR
build; assets and the build id stay the same. `docker/build-all.sh` builds the first type and derives the
others. A type whose hooks produce type-specific files sets `"sharedPhar": false` in its `buildTypes`
entry and is built from scratch.

**Build in a volume (`PHPOLYGON_WORKDIR`).** `docker/sync-workdir.sh` (sourced by `build-all.sh`) mirrors
`/app` into the volume with rsync, minus `build/`, `.git` and `PHPOLYGON_SYNC_EXCLUDE`; then each path in
`PHPOLYGON_SYNC_SEED` gets `rsync -a --update` (host file only when newer, no delete) - for hook outputs that
are excluded so a stale host copy cannot overwrite the container's, but a newer one saves the re-render.
Progress is rsync `--info=progress2` turned into plain log lines (every 5 % / 10 s, then a summary; nothing
changed = one line), no `\r` in the log. Test: `docker/tests/sync-workdir-test.sh`, run in the image.

### Embedded Python runtimes

A game that runs player code in a shipped CPython (python-build-standalone, Windows `Lib/`+`DLLs/`
or Unix `lib/python3.X/`) slims it with `PHPolygon\Build\PythonRuntimeTrimmer::trim($root, $groups,
$remove, $keep, $dryRun)`, or declaratively for external resources in the package (project copy untouched):

```json
"resources": { "external": ["runtimes"],
  "trimPython": [ { "path": "runtimes/*/python", "groups": ["default", "network"], "remove": [], "keep": [] } ] }
```

- `default` = `tooling` (pip, ensurepip, venv, Scripts, bin/pip|idle|pydoc|-config), `gui` (tkinter,
  idlelib, turtle, Tcl/Tk, pythonw, `share/terminfo` - its names differ only in case, which a Steam
  depot refuses), `tests` (stdlib test dirs, `_test*`/`xx*` modules), `devel`
  (include, libs, pkgconfig, config-*, man pages), `bytecode-variants` (`*.opt-1/2.pyc`; plain `.pyc`
  stay, a `-B` run could not rebuild them). Nothing a script run imports.
- Opt-in: `network` (OpenSSL, `_ssl`, `_hashlib` - `hashlib` keeps its built-in md5/sha*/blake2),
  `sqlite`, `docs` (`pydoc_data`, i.e. `help()` topics).
- Patterns: relative to the Python root, `*`/`?` within a segment, `**` across, `{lib}`/`{dynload}` for
  the layout's stdlib/extension dirs, **case-sensitive** (Unix `lib/thread3*` vs Windows
  `Lib/threading.py`); `keep` wins, also inside a directory a removal names.
- Measured (3.14.8, Windows): 61.6 MB -> 36.0 MB `default`, 23.9 MB with `network`+`sqlite`+`docs`;
  Linux/macOS -20.7 / -19.5 MB `default`. Trimmed interpreter passes `-I -S -B` imports of json, re,
  hashlib, random, decimal, unittest, threading, ...
- A step that replaces the runtimes after packaging (e.g. per-target placement in a
  `hooks.afterPackage` hook, which runs after the trim) bypasses `trimPython` and
  `resources.exclude` - such a game calls `trim()` itself where it unpacks the runtime.

### Native upscaler runtimes

`build.json` `upscalers` ships FSR 3 / DLSS runtimes next to the binary. Details: `docs/build-native-upscalers.md`.

```json
"upscalers": {
  "fsr": true,
  "dlss": { "plugin": "github:<owner>/<private-repo>@<tag>", "projectId": "<random GUID>" }
}
```

- `fsr`: `true` = `amd_fidelityfx_dx12.dll` / `_vk.dll` (MIT) from the FidelityFX SDK tag `v1.1.4` (`PrebuiltSignedDLL/`, fetched raw by tag; the release asset is the whole 470 MB SDK), SHA-256 pinned, cached in `~/.phpolygon/build-cache/upscalers/`. A folder string / `{"path"}` = from there. Windows only, unless a folder has `libamd_fidelityfx_vk.so`.
- `dlss.plugin`: a folder with `vio_dlss.dll` + `nvngx_dlss.dll`, or `github:owner/repo@tag`: a release of a private repository (`GITHUB_TOKEN` / `GH_TOKEN` / `gh auth token`; a public repository is refused; the token never goes to the redirect host; cached, and checked against the release on every build). Linux only with `libvio_dlss.so` + `libnvidia-ngx-dlss.so.*`, otherwise "not supported"; never macOS.
- `dlss.projectId` -> embedded ini `vio.dlss_project_id`. `EngineConfig::$dlssProjectId` overrides it when set; it must not contradict `php.ini`.
- Anything missing is a warning, and the game builds without that upscaler.
- `THIRD-PARTY-NOTICES.txt` lands next to the binary: the AMD MIT text, plus for DLSS NVIDIA's copyright and trademark lines, "This software contains source code provided by NVIDIA Corporation." and the RTX SDK restrictions passed on to users.
- At runtime php-vio looks next to the executable first (`GetModuleFileName(NULL)` = the game's exe), so a built game needs no ini.
- **Game duties (licences):** NVIDIA attribution in the splash or credits (RTX UI Developer Guidelines), notify NVIDIA before the commercial release (https://developer.nvidia.com/sw-notification), EULA terms that protect NVIDIA's components (§2c), its own project id. NVIDIA files travel **only inside the game**: never in php-vio, the engine or a public release. Keep the AMD notice.

### PHAR stub constants

The stub defines these at runtime:
- `PHPOLYGON_PATH_ROOT` — resource base directory
- `PHPOLYGON_PATH_ASSETS` — extracted assets
- `PHPOLYGON_PATH_RESOURCES` — extracted resources (shaders, fonts)
- `PHPOLYGON_PATH_SAVES` — user save data
- `PHPOLYGON_PATH_MODS` — mod directory

---

## UIContext — immediate-mode UI

`UIContext` (`src/UI/UIContext.php`) is PHPolygon's immediate-mode UI toolkit.
Games must use it for interactive widgets rather than reimplementing hit-testing.

```php
use PHPolygon\UI\UIContext;
use PHPolygon\UI\UIStyle;

$ui = new UIContext($renderer, $input, new UIStyle(...));

// In render():
$ui->begin($x, $y, $width);              // vertical flow (default)
if ($ui->button('id', 'Label', $w)) { }  // returns true on release
$val = $ui->checkbox('id', 'Label', $val);
$ui->label('Text');
$ui->separator();
$curY = $ui->getCursorY();               // snapshot for chained begin()s
$ui->end();

$ui->begin($x, $curY, $width, 'horizontal');
$ui->button('id', 'Label', $btnW, $disabled);
$ui->end();
```

- Constructor accepts `InputInterface`, not the concrete `Input` class.
- `button()` uses `isMouseButtonReleased` internally — safe on macOS.
- `disabled=true` makes a button non-clickable; styled via `UIStyle::disabledColor` /
  `disabledTextColor` (use a distinct colour to indicate "currently selected").
- `UIContext` must be called from `render()`, not `update()` (input state uses
  `mousePrev` snapshotted by `endFrame()`, which runs between update and render).

### UIContext — dropdown lists without a wheel

An open `dropdown()` longer than `maxVisibleItems` is reachable without a mouse wheel: Up/Down move a
highlighted row, PageUp/PageDown a visible page, Home/End the ends, Enter/KP-Enter picks it, Escape
closes without changing the selection (all through `isKeyTyped`, so a held key repeats). A thin track
and thumb are drawn at the right edge; dragging the thumb or clicking the track (a page per click)
scrolls and never picks an entry or closes the list. The wheel behaves as before. No API change.
Enter and Escape are not consumed: the game that also reads them (a pause menu on Escape, a confirm on
Enter) asks `$ui->hasOpenDropdown()` in its update, which runs before the dropdown closes in `render()`,
and leaves the key alone while it is true.
Tests: `tests/UI/UIContextDropdownScrollTest.php`.

### UIContext — text areas (code editing)

`textArea($id, $value, $rows, $underlay, $indentRules)` edits through
`UI\TextEdit\TextEditModel` (pure: buffer, caret, selection, undo; positions are
code points). Tab / Shift+Tab (also over a line selection), Enter auto-indent
(`IndentRules`: width, tabs, openers / closers; `IndentRules::braces()` /
`offside()` per language), smart Home, Ctrl+Home/End, Shift selection, drag,
double-click word, Ctrl+A/C/X/V, Ctrl+Z / Ctrl+Y / Ctrl+Shift+Z (typing runs are
one undo step; Enter, paste, cut, indent each one), Ctrl word jumps; macOS:
Command for shortcuts, Option for words. Modifiers come from `KeyModifiers`
(key state, AltGr = Ctrl+Alt is never a shortcut). Shortcut letters go through a
`KeyboardLayoutInterface` (`VioKeyboardLayout` = php-vio `vio_key_name`, so Ctrl+Z
follows the keycap on QWERTZ). The clipboard is a `ClipboardInterface`:
`VioClipboard` (system clipboard, php-vio >= 2.33) when the input is `VioInput`,
else `MemoryClipboard` - tests never touch the user's clipboard. The selection is
drawn after the underlay and before the text; `TextAreaView` reports `caret` and
`selectionStart/End`.

### UIContext — wrapping buttons (never truncate)

`button()` draws one line at style height. For labels that must survive long
translations use `wrapButton()`: the label wraps (`TextWrap`, so CJK breaks
between characters), the button grows by `wrapLineHeight()` per extra line
(`UIStyle::$lineHeight`, default 1.3; one line = `rowHeight()`), nothing is cut.

```php
// A row of equal buttons: one shared font size, at most 2 lines, shrink to 16 first.
$fit = $ui->fitButtonLabels($labels, $bw, maxLines: 2, minFontSize: 16.0, keycap: true, leadingSpace: 30.0);
$h = $ui->wrapButtonHeight($fit->lineCount(), $fit->fontSize);
foreach ($labels as $i => $_) {
    $ui->begin($x + $i * ($bw + $gap), $y, $bw);
    $clicked = $ui->wrapButton("opt_$i", $fit->label($i), $bw, height: $h, fontSize: $fit->fontSize,
        keycap: (string) ($i + 1), leadingSpace: 30.0);   // icon goes into $ui->lastButtonLeading()
    $ui->end();
}
// A row sized to its labels (Next / Repeat / Skip ...): widths follow the text,
// font shrinks to $min, then the widest labels go to two lines one by one.
$row = $ui->layoutButtonRow($labels, $totalWidth, gap: 12.0, minFontSize: 16.0);  // ButtonRow: xs, widths, lines, fontSize, height
```

- `$keycap` draws the shortcut in a small key cap left of the label, apart from
  answers that are numbers themselves; `$align` TextAlign::LEFT for code rows;
  `$textColor` overrides the state colour. Click/hover/disabled are `button()`'s.
- Pure building blocks: `TextWrap::linesWithin()` (like `lines()`, but an
  overlong word is split between characters instead of overflowing) and
  `LabelFit::fit()` (shared-size fitting with a measuring callback).

### UIContext — scroll position, disclosure, definition rows

- `scrollOffset($id)` / `setScrollOffset($id, $offset)` read and set a `beginScroll()`
  region from outside: paging keys, a gamepad stick, "jump to". The next `beginScroll()`
  of that id clamps to `[0, max(0, content - height)]`, so `INF` means the end. Set it
  before `beginScroll()` and the jump shows in the same frame. Content height 0 (not
  measured yet) clamps the jump away.
- **Hit clip:** inside `beginScroll()` a widget only hovers and clicks where it is
  visible - `isHovered()` also requires the pointer inside every open scroll region.
  Exception: the option list of a `dropdown()` is an overlay above every clip, so its
  hit-tests go through `isHoveredAnywhere()`. New overlays do the same.
- `beginFrame()` empties the scroll and layout stacks once per rendered frame, so a
  panel that returned between `beginScroll()` and `endScroll()` cannot keep its clip on
  every later hit-test. `UISystem` calls it; a game that creates its own `UIContext`
  calls it before its first widget, never inside a region. It does not pop the
  renderer's scissor: renderers reset it themselves and php-vio warns on underflow.

```php
if ($ui->disclosure('details', $title, $open, $titleColor, 'bold', $dimColor)) {
    $open = !$open;                       // the caller owns the state
}
if ($open) {
    foreach ($rows as $row) {             // DefinitionRow(term, body, note, tag, value, valueLabel, ...)
        $ui->definitionRow($row);
    }
}
$h = $ui->disclosureHeight($title, $w, 'bold') + $ui->getStyle()->itemSpacing;
foreach ($rows as $row) { $h += $ui->definitionRowHeight($row, $w); }
```

- `disclosure()`: full region width, press-then-release like `button()`, true in the
  click frame. No fill at rest, `hoverColor` / `activeColor` otherwise; the chevron is two
  lines and points down while open, up while closed. A long label wraps and the header
  grows, `disclosureHeight()` = `rowHeight()` for one line (without item spacing, like
  `rowHeight()`). A click takes focus from a `textArea()` drawn before it, like any click
  outside - a caller that wants it back restores it.
- `definitionRow()`: term, note and tag from the left, value on the right, body below.
  When that does not fit, by measurement: value moves below the body, then note and tag
  under the term, then a term wider than the row wraps (`DefinitionRowLayout`). Text is
  never cut: `WrappedText` breaks with `TextWrap::linesWithin()`, also a word without a
  break opportunity - between graphemes, so Thai marks and combining accents stay on
  their base character. Every part is its own draw, so keep code and translated text in
  separate parts - BiDi cannot reorder across them. Font and size of a part come from
  the row; use sizes the game already renders, each new one costs a glyph atlas.
- Height: `definitionRowHeight()` is exactly what the cursor moves, `rowGap` included and
  `itemSpacing` not added. Head line = `round(bodySize * 1.4)`, one body line = the
  renderer's line pitch: at 14 px 20 + n × 16.8 + 6.
- Measuring is cached per text, sizes, fonts, width and renderer, so a row costs a lookup
  per frame and `definitionRowHeight()` needs no cache of its own in the game. Only a
  string whose width changes under the same key needs `clearTextLayouts()`: a late font
  load, a changed fallback chain. Colours are not part of the key.
- Test: `tests/UI/UIContextScrollOffsetTest.php`, `UIContextDisclosureTest.php`,
  `UIContextDefinitionRowTest.php`, `WrappedTextTest.php`.

### UIContext — resolution-independent panels (`UIScale`)

A panel laid out for a 1080-line screen (14–16 px text) is tiny on 4K. Instead of a
magnifying transform (stretched glyph atlas), draw it through a scaling pair on one
`UI\UIScale`:

```php
$scale = new UIScale();                                   // shared factor
$renderer = new ScaledRenderer2D($engine->renderer2D, $scale);
$input = new ScaledInput($engine->input, $scale);
// per frame, in render():
$scale->set(UIScale::forScreen($renderer->inner()->getHeight(), userFactor: $playerChoice));
[$r0, $i0] = $ui->useBackends($renderer, $input);
try { drawPanel($renderer, $ui); } finally { $ui->useBackends($r0, $i0); }
```

- `ScaledRenderer2D`: every position, size, radius, line width, font size and scissor
  × factor, measurements ÷ factor, `getWidth()`/`getHeight()` in logical pixels;
  transforms are conjugated (`S·M·S⁻¹`). Text is requested at the larger size (crisp).
  Rect edges snap to whole physical pixels (neighbours share edges, a 1 px hairline
  stays one sharp pixel at 1.375). Factor 1.0 = pass-through.
- `ScaledInput`: the pointer ÷ factor, everything else (keys, edges, text) is the
  wrapped input – same edges, nothing consumed twice.
- `UIScale::forScreen(h, design = 1080, userFactor, minimum = 1, step = 0.125)`:
  `max(minimum, h / design) × userFactor`, snapped to eighths (1440 → 1.375, 2160 → 2).
- `UIContext::useBackends()` swaps renderer + input for a draw run and returns the old
  pair; focus, text fields, clipboard and keyboard layout stay.
- Test: `tests/Rendering/ScaledRenderer2DTest.php`, `tests/UI/UIScaleTest.php`.

### UIContext — dropdown overlays

Dropdown option lists are rendered as deferred overlays via `flushOverlays()`.
Call this once at the end of the frame, after all `begin()`/`end()` pairs:

```php
// After all UI rendering
GameUI::$ctx->flushOverlays();
```

This ensures dropdown lists render on top of all other widgets regardless of
draw order. Without it, widgets drawn after the dropdown occlude its option list.

### UIContext — text fields

Text fields support:
- Blinking cursor (1Hz) at the insertion point
- Character insertion at cursor position (not just append)
- Arrow key navigation, backspace at cursor, delete forward

### UIContext — modal interaction gate

Use `setInteractive(false)` to gate an underlying scene while a modal overlay
draws on top. Hover misses for every widget rendered while interactive=false,
which also blocks click triggers (click requires hover):

```php
$ui->setInteractive(false);
drawPanelsBehindModal();   // visible but unresponsive
$ui->setInteractive(true);
ConfirmDialog::draw($engine, $w, $h);   // own widgets respond again
```

Widgets still render — only input is gated. Defaults to `true` on construction;
restore to `true` before the modal itself draws or its own buttons are dead.
Suppressing via `Input::suppress()` only blocks the click/release edges, not
hover state, so the underlying button still flashes its hover color without
this. `setInteractive()` is the right tool when something is layered on top.

### VioInput — non-consuming events

`isMouseButtonPressed()` and `isMouseButtonReleased()` do **not** consume events.
All callers within the same frame see the same state. This is required for
immediate-mode UI where multiple widgets check the same button per frame.

Scroll values are cached via `snapshotScroll()` before `vio_begin()` resets them.
The Engine calls this automatically. `getScrollX()`/`getScrollY()` return cached values.

### InputMap — rebindable actions

The bindings given to `addAction()` are the action's **defaults**. Rebinding is
built in; the engine never persists it – the game stores the exported array
in its own settings file.

```php
$map->addAction('replay', InputBinding::key(71))      // G
    ->reserve(87, 65, 83, 68)                          // keys the game reads directly
    ->setRebindable('interact', false)                 // locked: its keys count as reserved
    ->setBindableFilter(fn (InputBinding $b) => $b->type === InputBindingType::Key)
    ->setConflictPolicy(RebindConflictPolicy::Reject); // or Swap
$r = $map->rebind('replay', 84);          // RebindResult: status + otherAction
$map->checkRebind('replay', 84);          // same answer, nothing applied
$map->resetBinding('replay'); $map->resetAllBindings();
$settings['keys'] = $map->exportOverrides();          // only non-default actions
$dropped = $map->importOverrides($settings['keys']);  // re-validated on load
```

- `InputMap::poll()` / `InputMapSystem` take any `InputInterface` (also
  `VioInput`) and read only `isKeyDown()` – they never consume press edges.
- Axis bindings, reserved keys and keys of locked actions are refused
  (`RebindStatus::Reserved`). A conflict with another action is `Conflict`
  (with `otherAction`) or, with policy `Swap`, the other action gets the old key.
- `resetBinding()` cascades: an action that took the reset action's default
  is reset as well (defaults are assumed conflict-free).
- `importOverrides()` accepts bare ints as key codes, drops invalid entries and
  resolves clashes by dropping the later action back to its defaults.
- `KeyLabel` names keys for the UI: printable keys through the current layout
  (`vio_key_name`), named keys/mouse buttons via `input.key.<slug>`
  translations (`KeyLabel::slug()`), English fallback.
- `KeyCapture` is the "press a key" prompt: polls `isKeyDown()` only, so it
  never consumes a press edge (`isKeyPressed()` would). Keys held at `start()`
  count only after a release; Escape is excluded by default so the game can
  read it as cancel. Gate gameplay while capturing or call `clearKeyEdges()`
  after a capture, otherwise the captured key also reaches gameplay.

### VioRenderer2D — fallback font chain

Register fallback fonts for locales that need them (e.g. CJK):

```php
$r2d->addFallbackFont('inter-semibold', 'noto-sans-sc');
$r2d->preloadFonts([15.0, 26.0]);  // pre-bake atlas to avoid stutter
$r2d->clearFallbackFonts();         // when switching to a non-CJK locale
```

Games should only register CJK fallbacks when the active locale requires them.
The primary font renders first; fallback fonts only render glyphs the primary
doesn't cover. `measureText()` uses the chain for width calculation.

- **Only the fonts a string needs are opened** (`VioRenderer2DFallbackAtlasTest`): for every character the primary
  lacks, the first fallback that has it, asked of its `VioFontFace` (one per file, no atlas; a php-vio without faces
  opens the font to ask). An opened font costs PHP memory per size (measured 2026-12-29, php-vio 2.53.0, D3D12: a
  Noto CJK face 10-24 MB, Arabic 1.2 MB at 13 px and 4.2 MB at 26 px, Thai 0.3 MB; a face 6-8 MB CJK, 0.1 MB Arabic).
  Up to v0.203.0 any uncovered character opened the whole chain at that size.

- **Glyph size of fallback fonts** (`Text\EmNormalizedFont`, `EmNormalizedFontTest`). php-vio's shaped
  `vio_text` (up to at least 2.40.3) lays a run out with HarfBuzz at `size` px per EM but rasterises with
  stb_truetype's pixel-height scale (hhea ascender - descender = `size`): glyphs come out smaller than their
  advances - Inter 83 %, Noto CJK 69 %, Noto Thai 66 %, Noto Arabic 47 % (tiny letters, gaps where Arabic joins).
  A font named in `addFallbackFont()` therefore loads from a copy whose hhea ascender/descender are rescaled to
  sum to units per EM (`<temp>/phpolygon-font-em/<hash>-<file>`, written once; cache key suffix `#em`): glyphs fill
  their advances, measured widths are unchanged. Primary fonts are loaded as they are (Latin keeps its look) -
  the real fix is php-vio rasterising per EM, which draws the copies exactly like the sources. Until then primary
  Latin text looks letter-spaced: Inter SemiBold caps come out 0.600 of `size` instead of the font's 0.7275 on full
  advances (measured 2026-12-03 at 40 and 100 px, php-vio 2.45.2, RTX 2080; `vio_text_shape.c:193` is unchanged in
  v2.45.4 and origin/main). With `EngineConfig::$fontEmSize` active (below) no copy is made.
- **Right-to-left text** (`Text\BidiOrder`, `VioRenderer2DBidiRunsTest`, `VioRenderer2DArabicTextTest`). A string
  split across the chain is placed in visual order (reduced UAX #9: paragraph direction from the first strong
  character, numbers left to right, both brackets of a pair one direction (N0, `BidiOrderPairedBracketTest`), other
  neutrals by their neighbours, brackets mirrored; a `$`/`#`/`%` glued to a word stays in front of it). Right-to-left runs go to `vio_text` in logical order, so php-vio shapes them; they are
  measured with `vio_text_bitmap`, because `vio_text_measure` shapes every run left to right (other joining
  forms, other widths). Strings without Hebrew/Arabic-range characters take the old path unchanged. The UI
  layout itself stays left to right: alignment and wrapping are the caller's.
  A value that must keep its own direction inside a translated sentence (program output, code, a path) goes through
  `BidiOrder::isolateLtr()` (LRI ... PDI per line; `BidiOrderIsolateTest`). Isolates are ordered on their own, never
  set the paragraph direction, are never drawn, and `stripIsolates()` removes them for renderers without bidi.
  A fallback chain works for any font name, a code font included: only the faces a string needs are opened.

### VioRenderer2D — per-em glyphs (`EngineConfig::$fontEmSize`)

Off by default; off, or on a php-vio without `VIO_HAS_FONT_EM_SIZE === 1`, text and layout are what they were (a widget
panel with Latin, Arabic, Thai and CJK is byte for byte the frame of v0.134.0, D3D12, RTX 2080, 2026-12-03). Tests:
`VioRenderer2DEmSizeTest` (GPU), `FontVerticalMetricsTest`, `TallScriptLayoutTest`.

- **Raster.** `VioRenderer2D` (third constructor argument, `fontEmSizeActive()`) passes `vio_font(..., ['em_size' => true])`,
  SDF or not: glyphs fill their advances (Inter cap height 72.75 px instead of 60 at size 100). Advances, widths and
  wrapping do not change. `EmNormalizedFont` is not applied (fallback glyphs have the same size in both modes). Fonts
  registered with `preloadFontAsync()` and `warmFonts()` load synchronously: `vio_font_load_async()` takes no options.
- **Warm-up changes.** The synchronous atlas fills on demand, so `warmFonts()` only opens the fonts; a game that warms
  against hitches draws the text off screen (`warmRender`). NotoSansSC at 18 and 32 px, 5 runs, medians: off
  `warmFonts` 973 ms, 21942 of 21942 glyphs rasterised, first frame with a CJK paragraph in both sizes 4.4 ms; on
  `warmFonts` 84 ms, 0 of 31036 rasterised, that first frame 32.5 ms, the second 4.1 ms (off: 2.3 ms).
- **Box text.** `drawTextBox()` / `measureTextBox()` put the first baseline at `y + ascent` (off: `y + 0.65 size`) and
  step by ascent + descent + line gap (off: `1.2 size`), from the hhea table (`Text\FontVerticalMetrics`) of the current
  font and of the fallbacks that claim characters of the text, one pitch per box. Inter 1.21, CJK 1.45, Thai 1.51,
  Arabic 2.11. Latin text in a box therefore sits about 0.32 size lower than before.
- **`drawText()` alignment** is unchanged: TOP / MIDDLE / BOTTOM still anchor on the 'Hg' probe, so they scale with the
  glyphs (measured, 'H' at 100 px, rows from y, off -> on: TOP -9..51 -> -11..62, MIDDLE -48..12 -> -59..14, BOTTOM
  -88..-28 -> -106..-33). Caps reach above y with TOP and sit above y with MIDDLE in both modes.
- **Widgets** (`TextLineMetricsRenderer2DInterface::textLineMetrics()`, null while off; `ScaledRenderer2D` forwards it, a
  game's decorator has to as well or the widgets keep their old estimates). Only a line box beyond 1.3 size
  (`TextLineMetrics::TALL`: CJK, Thai, Arabic) changes anything: `Label`, `Button`, `TextArea` and `Callout` take its
  pitch and move the text into the box, so such widgets grow (a `TextArea` also once such text is typed). `measure()` has
  no renderer: `WidgetTree::performLayout()` provides it, a widget measured by hand keeps the old size.
  `UIContext::disclosure()` and `definitionRow()` reserve the pitch of their text.
- **Cost** (a panel of 18 widgets with Latin, Arabic, Thai and CJK, D3D12, RTX 2080, medians of 300 frames, 3 runs):
  `performLayout()` 0.28 ms off, 0.43-0.44 ms on (1.3-1.6 ms without the line box cache in `VioRenderer2D`); tree
  draw 2.5-3.0 ms off, 2.9-3.2 ms on.
- **Not covered:** the other single-line widgets (`TextInput`, `Checkbox`, `Toggle`, `Dropdown`, `Slider`, `ProgressBar`,
  `Panel` title, `MenuButton` rows, `TabView`) and `UIContext::label()` / `button()` / `wrapButton()` (pitch
  `UIStyle::$lineHeight`) / `textArea()` (1.35) keep their size-based heights.

### VioRenderer2D — 2D effects (`Effect2DRegistry`)

A game draws its own fragment effects among its 2D draws: a glow around a panel, scanlines over the screen, a wipe, a
sprite with swapped colours (`Effect2DRegistryTest`, `VioEffect2DTest`).

```php
Effect2DRegistry::register(new Effect2D('panel_glow', $fragPath, padding: 32.0, samplers: ['u_mask'],
    fallback: fn (Renderer2DInterface $r, float $x, float $y, float $w, float $h, array $p) => $r->drawRoundedRectOutline($x, $y, $w, $h, 12, $glowColor, 2.0)));
EffectRegistry::register(new EffectDefinition('panel_glow', EffectTier::Low, null, EffectFallback::Same, EffectFallback::Simplified, ReducedMotion::Frozen, FlashClass::Gentle));
// in render(), at its place in the draw order:
Effect2DRegistry::draw($renderer, 'panel_glow', $x, $y, $w, $h, ['u_glow_color' => [0.2, 0.8, 1.0, 0.8]], ['u_mask' => $texture]);
```

- **How it draws.** php-vio's 2D batch has fixed item types and one shader, and `vio_draw_2d()` flushes the whole batch
  without emptying it, so nothing can be drawn between two 2D items. An effect therefore renders into a target of its own
  and enters the batch as a sprite at its z: `drawEffect()` pushes the sprite at once, `endFrame()` renders every effect of
  the frame into its target right before `vio_draw_2d()` (after the 3D present, while nothing of the 3D frame is bound), then
  binds the 2D target again (swapchain, headless target or the warm-render target). The batch samples the targets when it
  draws, so the order of draws, transform, scissor and global alpha hold as for any sprite.
- **Fragment contract.** `postprocess.vert` hands `v_uv`: 0..1 over the rectangle plus `$padding` on every side, (0, 0) top
  left on every backend. Write `frag_color` in the 2D colour space (the values a 2D colour has, straight alpha; HDR10 output
  encodes it like the rest of the UI); give pixels with alpha 0 a sensible colour, the sprite is filtered bilinearly. From the
  renderer: `u_resolution` (pixels of the padded quad), `u_rect` (the rectangle without padding in `v_uv`), `u_time` (the
  engine's animation clock, `AnimationClockInterface`), `u_motion`; the draw's parameters by uniform name and its textures
  (`Texture` of the texture manager) for the names in `$samplers` (slots 0..7, white when not given).
- **Size.** The target follows the pixels the rectangle covers: framebuffer / window ratio times the scale of the current
  transform; `ScaledRenderer2D` hands rectangle and padding on in physical pixels. Targets grow in 64 px steps (a rectangle
  that changes size keeps its target), one per effect draw and frame, at most 4096; a size no frame used for 120 frames goes.
- **When it does not run** the fallback closure draws in its place (or nothing): renderers without effects (
  GD, Null), a setting that is off (`GraphicsSettings::$effects` by name, `$default`), a feature of `$features` missing, a
  shader that does not compile (logged once), `ShaderQuality::Unlit` with an entry whose `unlitFallback` is not `Same`, and
  reduced motion with `ReducedMotion::Off`. Reduced motion with `Frozen` holds `u_time` at 0, with `Reduced` sets `u_motion`
  to the game's scale. `effectAvailable($name)` for a settings screen.
- **What it cannot do yet:** read the 2D content drawn before it (blur or distort a panel, a text layer, the whole 2D layer)
  or the 3D image behind it. That needs php-vio to flush part of the batch into a target; until then an effect reads
  textures only (a text layer can go through `TextRasterizer` into a texture, the 3D image through a `FullscreenPass`).
- Without an effect drawn in the frame `endFrame()` adds one array test: 2D and 3D+2D frames (direct and FXAA) are byte for
  byte those of v0.93.0 on D3D12 (RTX 2080 and WARP), Vulkan (RTX 2080) and Metal (Apple M5, php-vio 2.39.0), measured
  2026-11-02. No GPU mark of its own: the 3D renderer counts the frame's marks; CPU section `render2d.effects`.
- Measured 2026-11-02, RTX 2080, driver 621.01, php-vio 2.39.0, headless 1920x1080, a HUD of 4 panels (~40 rects, ~36 texts),
  median of 540 frames, 3 runs. D3D12: GPU frame 0.038 ms without effect; one glow (544x334 px with padding) +0.008 ms, a
  glow on all 4 panels +0.024 ms, fullscreen scanlines +0.062 ms; one glow alone on an empty frame 0.018 -> 0.029 ms. CPU:
  draws +0.01 ms for one effect, +0.03 ms for four; `render2d.effects` 0.018 ms (one) / 0.037 ms (four). Vulkan: GPU frame
  0.80 ms with a run-to-run spread of +-0.04 ms, so one glow did not show; four +0.04 ms, scanlines +0.04-0.05 ms;
  `render2d.effects` 0.039 / 0.062 ms.

---

## Retained widgets — `Stepper` and `Callout`

- `UI\Widget\Stepper` (an `HBox`): minus button, value label, plus button. Public `value`, `min`, `max`, `step`,
  `disableAtLimits`; the arithmetic is `Math\SteppedValue::step($current, $steps, $step, $min, $max)` (steps land
  on multiples of the step, `max` below `min` yields `max`). A press emits `step` (±1) and, if the value moved,
  `change`. `less()`, `display()`, `more()` are the parts (set `accessibleId` / `accessibleLabel` on them);
  `setFormatter(fn(int): string)`. Buttons injected through the constructor (a game's own button class) are NOT
  wired: call `nudge(±1)` from them. It implements `SelfComposedWidget`: `WidgetSerializer` stores its
  properties only, never its children.
- `UI\Widget\Callout`: a hint box next to an `anchor` Rect (a point = no size) inside `free`, first line a title.
  `UI\CalloutPlacement::place($anchor, $w, $h, $free, $gapAbove, $gapBelow)` is the pure rule (centred above,
  below when there is no room, clamped into the area). Pin it to a world position by projecting each frame
  (`ScreenProjection::worldToScreen()`). Gaps, padding, line advance, colours, fonts and alignment are public
  properties; `hideWhenAnchorOutside` (default true); too wide lines are set smaller; it takes no pointer input.

**Picking a cell on a ground grid.** `Math\PlaneGrid($origin, $cellSize, $columns, $rows, $columnAxis, $rowAxis)`
is a bounded, turnable grid on a horizontal plane: `cellAt($unprojector, x, y)`, `nearestCell()` (clamped, for a
drag end), `localAt()`, `world($x, $z, $lift)`, `local($world)`. Click versus drag needs no extra helper:
`Camera\CameraPointerControl::update()` already returns a `PointerClick` for a release that did not drag.

## Menu kit — main menu, pause menu, dialogs (`PHPolygon\UI\Menu`)

A small list-menu layer for title and pause screens. It is separate from `WidgetTree` on purpose: a game menu
wants Up/Down that wrap and skip disabled rows, Left/Right on choices, Esc = back and a pad, none of which the
Tab-focus model does. The pieces are headless and drawn on any `Renderer2DInterface`.

- `Menu($id, list<MenuItem> $items, $title = '', $body = '', ?Closure $onBack = null, ?Closure $translate = null)`:
  selection (`moveSelection`, `select`, `setEnabled`), `activate()`, `adjust(±1)`, `back()`; each returns a
  `MenuEvent(kind Activate|Change|Back|Secondary, itemId, value)` and the item/menu callback gets the same event.
  `activate()` on a toggle flips it; Left/Right set it off/on.
  `MenuItem::action / toggle / choice`, and `MenuItem::localeChoice($id, $label, LocaleManager, $names, $then)`
  for a language row (options = `getAvailableLocales()`, change = `setLocale()`).
- **Texts**: with `$translate`, every row label, option label, title, body, On/Off and secondary label is a locale
  key or literal text (a key the translator does not know shows as written). An option without a label shows its
  raw value, untranslated. `actionKey()` remains and behaves like `action()`.
- `MenuStack`: `push / pop / replace / top / back / handle(MenuCommand)`. Only the top screen gets input. Back
  runs the screen's `onBack` and pops it unless it is the root (a main menu ignores Esc, a pause root resumes).
  `ConfirmDialog::push($stack, $title, $body, $confirmLabel, $cancelLabel, $onConfirm, $onCancel, cancelFirst: true)`
  closes itself before running the callback; Esc counts as cancel.
- `MenuInput($input, ?Closure $pad)`: create it **once** and keep it (its first `process()` ignores whatever is
  pressed, so a new instance per frame never reacts); `process($stack, ?MenuLayout)` per frame. Arrows/WASD (held keys repeat),
  Enter/Space confirm, Esc back; the pointer selects a row once it has moved, a left click selects and activates
  (disabled rows are not pickable). **Whatever is held when a screen opens is ignored until released** (keys incl.
  auto-repeat, mouse button, pad): on the first `process()`, after every stack change (`MenuStack::revision()`) and
  after `MenuInput::reset()` (a host that hides a menu without touching the stack). A layout of another screen is
  not used for picking. `InputInterface` has no pad API, so pass `VioMenuPad::reader()` (d-pad, A, B;
  null without php-vio pad functions) - pad presses fire on the edge. Tests inject `Input::handleKeyEvent`.
- **Second action per row** (delete a save slot): `$item->withSecondary($labelOrKey, $onSecondary)`. A button at the
  right end of the row (`MenuLayout::$secondary`, `secondaryAt()`, at least 44 px, colour
  `MenuStyle::$secondaryColor`), Delete (`MenuInput(..., secondaryKeys:)`) and pad X on the selected row, event
  `MenuEventKind::Secondary`. A click on the button does not activate the row; disabled rows offer none.
- **Row roles**: `$item->withRole(MenuRole::Confirm|Danger)`; the label takes `MenuStyle::$confirmColor` /
  `$dangerColor`, a focused row is filled with it (`focusContrast($role)`). `ConfirmDialog::push(...,
  confirmRole:)`. `MenuStyle(strikeDisabled: true)` strikes through the label of disabled rows.
- `MenuStyle(...)`: palette (panel, border, dim, title/text/body/value/disabled, focus fill + focus text, accent),
  `fontId`, `titleFontId`, sizes, `itemHeight`, `panelWidth`, `margin`, `placement` (`MenuPlacement::Left|Center`);
  a `Menu::$placement` overrides it per screen. Defaults are a neutral dark theme; the game supplies its brand.
  Rows are at least `MenuStyle::MIN_HIT_SIZE` (44) logical px high. `focusContrast()` is the WCAG ratio of focus
  text on focus fill (default 10+; check yours >= 4.5). The focused row is a filled bar plus outline and marker
  bar, so focus does not rely on colour alone.
- `MenuRenderer::draw($renderer, $menu, $style, backdrop:, clock:, device:): MenuLayout` draws the screen and
  returns the geometry for `MenuInput::process()`. Scale: draw through `ScaledRenderer2D`/`ScaledInput` on one
  `UIScale` (see above), the layout then works in logical pixels.

### Main-menu options (all optional; a menu that uses none of them draws exactly as before)

`tests/UI/Menu/MenuLegacyRenderTest` pins the draw calls of plain menus, so the options below cannot change them.
The engine has no game look: every colour, size, text and sound comes from the game.

- **Panel anchoring and safe area**: `MenuStyle(anchor: new MenuAnchor(x, y, offsetX, offsetY))` (also
  `MenuAnchor::left($y)`, `right($y)`, `center()`; `$x`/`$y` are 0..1 fractions of the free room inside the margin,
  the offsets are logical px) or `Menu::$anchor` per screen. `MenuStyle(safeInsets: new MenuInsets(top, right,
  bottom, left))` keeps the panel, the header and the footer off the screen edges (the engine has no platform
  query for notches or overscan: the game passes the numbers; default zero). A panel that would run into the
  footer is moved up out of its way as far as the usable screen allows; the kit never scrolls, so a panel plus
  footer taller than the screen overlap. The header strip (top right) is not avoided: anchor the panel away from
  it. `MenuStyle::$footerBackColor` fills the footer strip across the full screen width, also beyond the insets.
- **Row extras**: `$item->withHint($text)` (second line under the label), `withBadge($text)` (plaque at the right
  end, e.g. a localized "soon"), `withDisabledReason($text)` (shown in place of the hint while the row is disabled,
  in `MenuStyle::$hintColor`, so it reads although the row is dimmed; disabled rows are never focusable, so the
  reason is always on screen). Texts are literals or locale keys and wrap (`TextWrap`), nothing is cut: the row
  grows (`MenuLayout::$rows` heights, `$details`, `$badges`). `MenuStyle::$hintColor/$badgeColor/$hintSize/
  $badgeSize`; on a focused row the hint takes the focus text colour, the plaque keeps its panel backing.
  `MenuStyle::readability()` returns the WCAG ratio of every text colour on its background by name (assert >= 4.5
  in the game's tests).
- **Footer**: `$menu->footer = new MenuFooter([new MenuLegendEntry('Enter', 'menu.confirm'), ...], 'v1.2.3',
  padLegend: [...])`. Legend on the left, info on the right; `MenuStyle::$footerSize/$footerColor/$footerKeyColor/
  $footerBackColor/$barMargin/$barGap`. A longer language wraps the legend onto more lines; the info and the footer
  actions move to a line of their own when they do not fit beside it. Pass `device: $menuInput->device()` to
  `MenuRenderer::draw()` to show `padLegend` once the player used the pad.
- **Header / footer actions**: `$menu->setHeaderItems([...])`, `setFooterItems([...])` take ordinary `MenuItem`s (an
  action, a toggle, a choice such as `MenuItem::localeChoice(...)`, drawn as a segmented "DE | EN" with the current
  option underlined). Focus order: header actions, rows, footer actions (`MenuZone`; `$menu->zone()`, `focusedItem()`,
  `cycleZone()`, `moveBar()`). Tab / Shift+Tab and the pad shoulder buttons (`MenuCommand::NextZone` / `PrevZone`;
  `VioMenuPad` maps RB / LB) cycle the zones, Left/Right move inside a strip, Up/Down return to the rows, Enter / A /
  a click activates (a choice cycles). Focus looks like a focused row (fill, 2 px accent outline). The zone commands
  are only polled while the top screen has such actions, so a pad reader written before them is never asked about
  them. Disabled actions are skipped.
- **Backdrop**: `MenuBackdrop::draw($renderer, $time, $reducedMotion)` is drawn first, below dimming, panel and
  footer (`MenuRenderer::draw(..., backdrop: $b, clock: $clock)`). `MenuBackdropClock` (`advance($dt)` per frame,
  `reset()`) follows `EffectRegistry::reducedMotion()` through `MotionTime::reduced()`: its time is 0 under reduced
  motion. `ParallaxBackdrop` is the ready-made one: `addLayer(new BackdropLayer($draw, depth:, driftX:, driftY:,
  wrapX:, wrapY:, swayX:, swayY:, swayPeriod:))`; the callback gets `(renderer, width, height, dx, dy)` and draws its
  picture shifted by the offset; a layer with `wrapX` loops seamlessly (drawn three times); `setPointer()` /
  `setPointerPixels()` shift layers by depth (`$pointerRange` px). Under reduced motion every layer sits at its rest
  position whatever time it gets (still end frame). The sway period is at least 0.5 s (max 2 Hz).
- **Sounds**: `$stack->onSound(fn(MenuSoundEvent $e, Menu $m) => ...)` with `Move` (selection or focus moved, a toggle
  or choice changed), `Confirm` (a row, bar action or secondary action activated), `Back` (a screen was left; a root
  without a back callback ignores Escape and stays silent), `Denied` (confirm with nothing enabled, a click on a
  disabled row). Fired for keyboard, pad and pointer (hover = one Move, a resting pointer is silent). The engine
  ships no sounds: the game maps the events to its own.
- **Text size**: `$style->withTextScale($factorOrTextScale)` returns a copy with type sizes, row height and panel
  width multiplied (padding, gaps and the 44 px minimum stay); factor 1.0 returns the same object. The layout wraps,
  so bigger text gets its room. There is no scrolling: a panel taller than the screen is the game's to avoid.
- **Rounded outlines**: `drawRoundedRectOutline` with radius 0 loses two edges in php-vio's
  `vio_rounded_rect` (php-vio 2.52.1, measured 2026-12-21 on an RTX 2080, headless, with D3D11, D3D12, Vulkan and
  OpenGL; line width 2 fails too at some sub-pixel offsets; Metal and software adapters untested). Not fixed here:
  it is a request to php-vio, the engine does not work around it, and
  `tests/Rendering/VioRoundedOutlineEdgesTest` reports incomplete until it is fixed. Radii 0.5 to 3 drew all four
  edges in that measurement, so a `MenuStyle::$cornerRadius` of 0.5 or more was not affected there.

```php
$stack = new MenuStack();
$main = new Menu('main', [
    MenuItem::action('play', 'menu.play', fn() => $startGame()),
    MenuItem::localeChoice('lang', 'menu.language', $locales, ['en' => 'English', 'de' => 'Deutsch']),
    MenuItem::action('quit', 'menu.quit', fn() => ConfirmDialog::push($stack, 'menu.quit_title', '', 'menu.quit',
        'menu.stay', $exit, translate: fn(string $k) => $locales->t($k), confirmRole: MenuRole::Danger)),
], title: 'menu.title', translate: fn(string $k) => $locales->t($k));
$stack->push($main);
$style = new MenuStyle(textColor: $brandText, focusColor: $brandAccent, fontId: 'ui', placement: MenuPlacement::Left);
$menuInput = new MenuInput($engine->input, VioMenuPad::reader());
// per frame
$layout = MenuRenderer::draw($renderer, $stack->top(), $style);   // draw lower screens first if you want them visible
$menuInput->process($stack, $layout);
```
- The game must: build its menus and callbacks, pass its `MenuStyle`, call `draw` + `process` once per frame
  while the menu is up, and skip its own gameplay systems meanwhile. Do not call `$input->suppress()` on the
  input the menu reads: `MenuInput` would see no presses either.
- Test: `tests/UI/Menu/`.

## Widget button variants and role colours (`PHPolygon\UI\Widget\Button`, `PHPolygon\UI\UIStyle`)

`Button::$variant` (a public string, so it is serialized to `.ui.json` and bindable like any prop) picks the look:
`ghost` (default, the old transparent-until-hover button, drawn exactly as before), `primary` (accent fill, label in
`onAccentColor`), `secondary` (1px `borderColor` outline, hover fills `hoverColor`), `danger` (outline and label in
`dangerColor`, hover fills it at low alpha), `link` (accent text with a 1px underline sized by `Label::textWidth`,
honours `align`). An unknown value draws as ghost. `flat` still suppresses every fill and border. Measure/padding do
not depend on the variant. Borders use `drawRoundedRectOutline`. `UIStyle` gained trailing role colours `dangerColor`,
`successColor`, `warningColor`, `infoColor` and `onAccentColor` (also set in `light()`) so a game can draw status chips
and dangerous actions without hard-coding colours. Tests: `tests/UI/Widget/ButtonVariantTest.php`.

## Widget overflow menu (`PHPolygon\UI\Widget\MenuButton`)

A "..." button that opens a popup list of actions, for the secondary actions of a card or row. (`Dropdown` selects a
value, the menu kit below `UI\Menu` is a full screen list outside `WidgetTree`; neither is an action popup.) It extends
`Button`, so `label` (default `...`), `variant`, sizing and padding work as there.

```json
{ "_widget": "PHPolygon\\UI\\Widget\\Repeater", "$each": "cards", "template": {
    "_widget": "PHPolygon\\UI\\Widget\\HBox", "children": [
      { "_widget": "PHPolygon\\UI\\Widget\\Label", "text": { "$bind": "title" } },
      { "_widget": "PHPolygon\\UI\\Widget\\MenuButton",
        "items": { "$bind": "actions" },
        "menuKey": { "$bind": "id" },
        "accessibleLabel": { "$bind": "actionsName" },
        "$on": { "click": "cardAction", "item:delete": "deleteCard" } } ] } }
```

```php
'actions' => [
    ['id' => 'rename', 'label' => $t('card.rename')],
    ['id' => 'archive', 'label' => $t('card.archive'), 'enabled' => false],
    ['id' => 'delete', 'label' => $t('card.delete'), 'variant' => 'danger'],
],
// handlers: repeater row(s) first, outermost first, then the picked item
'cardAction' => fn (array $card, MenuButtonItem $item) => ...,   // $item->id, ->label, ->variant, ->source
'deleteCard' => fn (array $card, MenuButtonItem $item) => ...,
```

- `items`: arrays or objects with `id`, `label`, `enabled` (default true), `variant` (`default` | `danger`); bindable,
  inside a repeater row against the row first. Literal lists work too. Labels arrive translated.
- Events: picking an enabled item closes the popup, then emits `item:<id>` and `click`. Opening emits no `click`.
  A `cmd:` action (`CommandWidgetContext`) reads its data from the repeater row, never from the picked item, so name
  one command per item with `item:<id>`.
- `menuKey`: bind it to the row's id. A repeater recycles widgets while the row count stays the same; the popup closes
  when `menuKey` or the list of item ids changes, so it cannot act on another row.
- `menuWidth` (0 = longest label, at least 140). The popup sits under the button with right edges flush, above it when
  there is no room below (`UI\PopupPlacement`), inside the tree's viewport, and scrolls when it is too tall.
- Input: the popup is drawn after the whole tree, outside every `ScrollView` clip. While open it owns the tree's input
  and suppresses the game's: a release outside only closes it (another `MenuButton` opens directly), Escape closes it
  with or without keyboard navigation (the key is only read while a popup is open), the wheel outside closes it and
  scrolls. It also closes when the button gets hidden, disabled or scrolled out of its view. One popup per tree.
- Keyboard navigation: Enter, Space or Down open with the first enabled item marked; Up / Down skip disabled items and
  wrap; Home / End; Enter or Space pick; Esc closes and keeps focus; Tab closes and moves on.
- Accessibility: role `button` with expand / collapse, open: a `menu` node with `menu_item` children. A label without
  a letter or digit is no name: set `accessibleLabel` (or a tooltip).
- Rebuilt trees: open state lives on the widget, so a cached root with a new tree every frame works.
- A host must know: the popup belongs to its tree, so anything it draws after `WidgetTree::draw()` covers it, and code
  that reads Escape or clicks *before* the tree processes input asks `$tree->hasOpenMenu()` first. With several trees
  per frame, process the one with the open popup first: a tree processed earlier sees the click before the popup can
  suppress it. Escape closes on the press; a game that acts on the Escape *release* has to ignore the one that follows.
  `openMenu()`, `closeMenus()` and `selectMenuItem()` drive it from code.
- Tests: `tests/UI/Widget/MenuButtonTest.php`, `tests/UI/PopupPlacementTest.php`,
  `tests/UI/Accessibility/MenuButtonAccessibilityTest.php`.

## Widget accessibility — keyboard focus and screen reader (`PHPolygon\UI\Widget`, `PHPolygon\UI\Accessibility`)

Two independent, opt-in layers on the retained `WidgetTree`. Both are off by default: a tree that is never told
otherwise reads no extra keys, draws no extra pixel and sends nothing anywhere.

**Keyboard focus** (`$tree->setKeyboardNavigation(true)`):
- Tab / Shift+Tab walk `getFocusOrder()`: visible, enabled, focusable widgets in document order (Button, Checkbox,
  Toggle, Slider, Dropdown, TextInput/TextArea, TabView tab bar), wrapping at the ends. `Widget::$focusable` (null = by
  type) forces it either way; `Widget::$focusOrder` > 0 moves a widget to the front like HTML tabindex.
  `setFocusScope($subtree)` keeps traversal inside a dialog. Only the shown tab of a `TabView` is reachable.
- Enter / Space activate (`activate()` fires the mouse's events: `press` + `click`, or flip + `change`). Arrows work
  inside a slider (`Slider::$keyStep`, default 1/20 of the range), a tab bar and an open dropdown (`highlightedIndex`
  cursor, Enter commits, Esc cancels). Esc closes an open dropdown, otherwise clears focus. `setArrowsMoveFocus(true)`
  also lets the arrows move between plain controls.
- A focused TextInput/TextArea keeps every key except Tab and Esc; typed text and caret keys are untouched.
- Suppression: a keyboard-focused button does NOT swallow the game's keys (unlike a focused text field); only a key
  the tree actually used is suppressed for that frame.
- Focus ring: drawn after the whole tree, only when focus came from the keyboard (`setFocus($w, true)`; a click never
  shows it), from `FocusStyle` (colour, width, offset, radius); off the widget geometry, clipped to the enclosing
  `ScrollView`. Focus moving into a scroll view scrolls the widget into view.
- A host that builds a new `WidgetTree` (or new row widgets) every frame must keep one `FocusState` and pass it as the
  last constructor argument (one state per tree, never shared between different trees); focus is then re-found by
  `focusKeyOf()` (explicit `accessibleId`, else the child-index path). `onFocusChange(fn(?Widget $now, ?Widget $before))` reports changes.
- The game must adopt it: call `setKeyboardNavigation(true)` (Tab, Enter, Space, Esc and the arrows are common game
  keys, which is why it is not the default) and share a `FocusState` if it rebuilds trees.

**Screen reader** (`AccessibilityBridge` over an `AccessibilitySink`; `VioAccessibilitySink` = php-vio's
`vio_a11y_update` / `vio_on_a11y_action`):
- `new AccessibilityBridge(VioAccessibilitySink::forWindow($window), 'Window title', $boundsTransform)`, then
  `$bridge->sync($tree)` once per frame after layout. `$boundsTransform(Rect): Rect` maps design-space bounds to
  logical window coordinates (letterboxing, UI scale); identity if null. Gated per feature: without
  `vio_a11y_update` or with `vio_platform_info()['accessibility']` false the bridge is a silent no-op.
- `WidgetAccessibilityMapper` ids are the focus keys (stable per position, or `Widget::$accessibleId`); layout
  containers contribute no node; roles button, check_box, switch, slider, combo_box (+ list_box_option when open),
  text_input / multiline_text_input, tab_list/tab, progress_indicator, label, image, group (Panel or any widget with an
  accessibleLabel). Name: `accessibleLabel`, then the widget's own text, then the first tooltip line; description:
  `accessibleDescription`, else the tooltip. Widgets with no text of their own (icon or flat overlay buttons) need an
  `accessibleLabel`.
- Only changed nodes and a changed `focus` are sent (focus rests on `root` when nothing is focused). A rejected update
  (a mapping bug) switches the bridge off and keeps the message in `getLastError()`.
- Requests from assistive technology (click, focus, blur, set_value, increment, decrement, expand, collapse) are queued
  by the `vio_on_a11y_action` callback and applied in the next `sync()` against that frame's tree by node id.
- `announce(string $text, bool $polite = true)`: two permanent children of the window, a `status` node (polite) and an
  `alert` node (assertive), whose label is the message; a repeat flips a trailing zero-width space. vio has no `live`
  property, so whether a platform speaks the change by itself is unverified (see below).
- Tests are headless: `PHPolygon\Testing\RecordingAccessibilitySink` enforces vio's contract (roles, actions,
  unique ids, references). One test runs the mapped tree through the real `vio_a11y_update` of a headless window and
  skips when that is not available; it proves the contract, not what a screen reader says.
- `Widget::$accessibleRole` overrides the role (any role of `WidgetAccessibilityMapper::ROLES`, unknown names are
  ignored). A container marked `list`, `list_box`, `menu`, `tree`, `table` reports its rows as `list_item`,
  `list_box_option`, `menu_item`, `tree_item`, `row` even when a row is a plain layout box (`Repeater` included).
  `accessibleLabel`, `accessibleDescription`, `accessibleRole`, `accessibleId`, `focusable`, `focusOrder` are on every
  widget type and round-trip through `WidgetSerializer` and `WidgetCodeGenerator`.
- A toast like "Research finished" is `$bridge->announce($text)`; it leaves focus alone.

**Several trees per window (layers)** — opt-in, `sync(WidgetTree)` stays the one-tree case with unchanged ids:
- `$bridge->syncLayers([new AccessibilityLayer($tree, 'panel'), new AccessibilityLayer($dialog, 'dialog', modal: true,
  label: 'Settings'), ...])`, lowest layer first. `AccessibilityLayer(WidgetTree $tree, string $name, bool $modal = false,
  ?callable $boundsTransform = null, string $label = '')`; a bare `WidgetTree` in the list is named `layerN` by position
  (not stable when layers come and go: name them).
- One window root, one subtree per layer under a node `layer:<name>` (role `pane`, `dialog` when modal); every widget id
  in it is prefixed `layer:<name>/`. Ids therefore depend on the layer name only, not on position or on the other layers:
  a layer appearing, vanishing or moving in the order resends the root's child list (plus that layer's nodes when new).
  Reuse the same name for the same logical layer every frame, also when the tree object is rebuilt. Two layers with one
  name get `#2`.
- Modal: every layer below the topmost modal layer is left out of the window's children. This is "not referencing" rather
  than `disabled`, because vio's update has no way to hide or disable a subtree and a disabled subtree would still be
  walked by a screen reader. Focus is the focused widget of the topmost visible layer that has one (else the window);
  requests for nodes of a hidden layer are dropped; requests for a visible node go to that layer's own tree.
- `boundsTransform` of a layer maps its tree into the space of the bridge's transform; the bridge's transform is applied
  after it. `announce()` stays global (two children of the window root).
- Limit: php-vio's update adds and replaces nodes but has no removal (src/vio_a11y.c, checked 2026-11). A removed or hidden
  layer is detached from the root's children, so assistive technology cannot reach it, but its nodes stay allocated in
  vio's table for the life of the window (a returning layer reuses them). Layer names should come from a bounded set.
- Verified headlessly with `RecordingAccessibilitySink` only (`tests/UI/Accessibility/AccessibilityLayersTest`).

**Test doubles a game can use** (in `src/Testing`, so they are vendored; the engine's `tests/` are not):
`PHPolygon\Testing\RecordingAccessibilitySink` (records `updates`, keeps the merged `tree`/`root`/`focus`, enforces vio's
contract, `refuse = true` makes `update()` answer false, `request($id, $action, $value)` plays an action from assistive
technology, `sentIds($i)`) and `PHPolygon\Testing\ScriptedInput` (non-final `InputInterface`: `press`, `release`, `hold`,
`repeat`, `type`, `setMouse`, `clickMouse`, `setScroll`, `endFrame()` clears the one-frame state).

**Text size in the immediate-mode `UIContext`** — opt-in, `$ui->setTextScale($settings->textScale)`:
- Clamped 0.75..3.0 (like `AccessibilitySettings`). `getStyle()` then returns the style with the scaled `fontSize`
  (`getBaseStyle()` the unscaled one; `setStyle()` takes the unscaled one and re-applies the scale). Everything the widgets
  derive from `fontSize` scales with it: label/button/checkbox/dropdown/text field/slider/progress/panel heights, auto-sized
  label and horizontal-button widths, text area line height and wheel steps. Paddings, borders and region widths stay.
- Fixed width rule: a button (given a width, or filling a vertical region) and a dropdown keep their width; their text
  shrinks to fit (shrink-to-fit by measuring) but never below the unscaled size, so at the limit it overflows exactly as it
  does at 1.0. Auto-sized horizontal buttons grow instead. Text fields clip as before. Sizes the caller passes explicitly
  (`wrapButton($fontSize)`, `fitButtonLabels($minFontSize)`, hand-drawn text) are used as given.
- `getTextScale(): float` and `textScale(): TextScale` give the game the effective factor for its own text
  (`font()`, `measure()`, `box()`). At 1.0 (default) `getStyle()` is the same object and the draw calls are identical to
  the code before the option existed (md5 of a recorded scene compared on the old code, 2026-11-16).
- A game that lays out on hard-coded rectangles still has to give the grown text room itself (see Text size above).
- RTL: the engine has no mirroring renderer (only `UIContext::$rtlMirrorWidth` for hit-tests); a game's own mirroring
  decorator using `ForwardsEffects` must mirror `drawEffect()` itself by overriding it.

**Text size** (`AccessibilitySettings::$textScale`, 0.75..3.0, default 1.0, saved with the accessibility settings):
- `WidgetTree::setTextScale($settings->textScale)` multiplies the font size of all widget text (`UIStyle::withTextScale`);
  widgets that size from their text, wrapped text and the tooltip grow, fixed-size widgets and widgets with their own
  `styleOverride` do not. At 1.0 the style object is the same and layout and draw calls are identical.
- It composes with `UIScale` (screen size) rather than replacing it: `ScaledRenderer2D` multiplies the font size it is
  asked for, which already includes the text factor.
- A game on a fixed design grid (every rectangle at hard-coded pixel coordinates) cannot reflow: scaling only its text
  overflows its boxes. For those games `PHPolygon\UI\TextScale` is the API: `fromSettings()`, `->factor`, `font()`,
  `box()`, `measure()` / `measureBox()` (measure at the scaled size), `capped($max)` for spots with no room, `apply($style)`.
  Giving the text room is the game's layout work; the engine cannot do it for a fixed grid.

**Rebinding and colour vision**
- `InputBinding` has `MOD_SHIFT/CONTROL/ALT/SUPER` bits (`InputBinding::key(258, MOD_SHIFT)`): the binding fires while
  those modifiers are held; 0 ignores modifiers as before. Saved overrides gain a `modifiers` field only when set.
  `KeyCapture::start(withModifiers: true)` captures them, `KeyLabel` prints `Shift+Tab`. `InputMap::exportOverrides()` /
  `importOverrides()` already carried the player's rebinds as a plain array (game stores it), with reserved keys,
  locked actions, conflict policy and a bindable filter.
- The engine hands colour-vision correction to `$engine->renderer2D` only if it is an `EffectRenderer2DInterface`
  (`GraphicsSettingsManager::applyToRenderer()`). A game decorator that wraps the renderer must implement it; the
  `ForwardsEffects` trait does that by forwarding, and after swapping the renderer call `applyToRenderer()` once.
- Not verified on a real screen reader (Narrator, NVDA, VoiceOver, Orca). Open php-vio wishes: a `live` node property
  (polite / assertive) for `announce()`, `selected` (tabs, list options) and `expanded` (combo box) instead of the
  `checked` stand-in, and node removal (src/vio_a11y.c has none that a grep finds; the bridge only unlinks a gone
  widget from its parent's children, so its node stays unreferenced in vio's table).

---

## Window — mode switching

`Window` (`src/Runtime/Window.php`) is the base class: it keeps the state and opens nothing. `VioMainWindow`
overrides `setFullscreen()`, `setBorderless()`, `setWindowed()`, `toggleFullscreen()` and `setSize()` with the php-vio
calls; the platform specifics of a mode switch live in php-vio.

---

## Headless mode

The engine can run without a GPU, display server, or OpenGL context.
This enables CI testing, scene validation, and visual regression testing.

```php
$engine = new Engine(new EngineConfig(headless: true));
// All subsystems work: ECS, Scenes, Events, Audio, Locale, Saves
```

### How it works

| Windowed (vio) | Headless mode |
|---|---|
| `VioMainWindow` | `NullWindow` (no-op) |
| `VioRenderer2D` | `NullRenderer2D` (no-op) |
| `VioRenderer3D` | `NullRenderer3D` (no-op) |
| `VioTextureManager` | `NullTextureManager` (dummy) |
| `VioAudioBackend` | `null` (no audio) |
| `VioInput` | `Input` (fed by the test or tool) |

The `headless` flag in `EngineConfig` switches all backends automatically.

`EngineConfig::$offscreen` is different: real vio backends, but an invisible
surface (php-vio `headless`) - for screenshot tests and offline rendering. It
renders on the hardware GPU (`headless_hardware`; `$offscreenHardware`, default
true) and falls back to the D3D software adapter (WARP) only when no hardware
context opens. Set `offscreenHardware: false` for images that must match across
machines.

### Null objects

- `NullWindow` — returns configured width/height, `shouldClose()` returns false
  until `requestClose()` is called, all other methods are no-ops
- `NullRenderer2D` — implements `Renderer2DInterface`, every draw method is a no-op
- `NullRenderer3D` — implements `Renderer3DInterface`, accepts `RenderCommandList`,
  executes nothing; command list is readable for test assertions
- `NullTextureManager` — `load()` auto-creates dummy `Texture` objects with
  `glId: 0` and configurable width/height; `register(id, w, h)` pre-registers
  textures for tests that need specific dimensions

---

## Multiplayer — the primitives live here

`PHPolygon\Net` and `PHPolygon\Command` are the engine's answer to "two copies
of this game, talking". They are framework-free like everything else here, and
they are the only place in the PHPolygon stack where sockets, wire framing and
sessions belong. `phpolygon/multiplayer` builds rooms, tick-based ECS
replication and a control plane **on top of them** — it does not carry its own
transports. Nothing may rebuild these:

| Class | What it is |
|---|---|
| `Net\Transport` | The seam: `poll()` returns `NetEvent`s (connected / message / disconnected), `send()`, `disconnect()`, `close()`. Reliable and ordered throughout. |
| `Net\SteamTransport` | Steam's relay network; joining over Rich Presence. |
| `Net\SocketTransport` | TCP via ext-sockets, 4-byte length prefix, non-blocking, an 8-byte account on connect. Two processes, a LAN, two containers. |
| `Net\LoopbackTransport` | In-process pair (`host()` / `connectClient()`) for tests. |
| `Net\Protocol` + `Reassembler` | The wire format: gzip, `MAGIC` + version, chunked up to 32 MB so a whole save game fits. |
| `Net\HostSession` / `ClientSession` | The only end that simulates, and the end that sends commands and takes state. Heartbeats, keepalive, silence timeout. |
| `Net\StateChannel` | The game's side: capture state, restore it, carry news and refusals. |
| `Command\Command` + `CommandBus` + `CommandRegistry` + `Refusal` | Serializable player actions that check their own preconditions. Single-player takes the same path, so there is one code path, not two. |

What deliberately is **not** here: ticks, client prediction, interpolation,
lag compensation, unreliable datagrams, ECS delta replication. A game whose
state is a save file rather than a world of moving entities does not need them;
one that does takes `phpolygon/multiplayer`.

---

## Game clock — in-game calendar (`PHPolygon\Simulation\GameClock`)

Game time as whole ticks of a fixed length in game minutes (`minutesPerTick` must divide a day). A running
game calls `advance($dt)` with real frame time, runs its rules once per tick that became due and calls `step()`
after each; headless runs and tests call `step()` only. `pause()` / `resume()` / `setSpeed()` change how many
ticks become due, never what a tick means, so results do not depend on the speed. `day()` (from 0),
`hourOfDay()`, `minuteOfDay()`, `isFirstTickOfDay()` / `isLastTickOfDay()`; `toArray()` / `restore()` for saves.
`advance()` is capped at `maxTicksPerAdvance` and drops the rest. Not to be confused with `Runtime\Clock`
(wall-clock time).

## Supply circuit — limited capacity that trips (`PHPolygon\Simulation\SupplyCircuit`)

A supply (power, water, cooling …) with `baseCapacity` plus up to `maxModules` modules. Feed one tick of demand
with `draw($demand)`; it returns whether the circuit supplies that tick. Demand above `capacity()` trips it for
`outageTicks` ticks (the tripping tick included). It knows nothing about consumers: which things lose supply and
what that costs belongs to the caller. `fail($ticks)` is a defect from outside (counted by `faults()`, not by
`trips()`). `trips()`, `remainingOutage()`, `toArray()` / `restore()` for saves.

For circuits that back each other up, call `SupplyFailover::draw($circuits, $demands)` once per tick instead of
`draw()` on each: a circuit that is down hands its load to the working one with the most spare capacity, without
checking for room, so a takeover can trip the receiver (a cascade). The circuits involved are then locked out
(`lockOut()`) until their outage ends, so a recovering one does not trip again on the same takeover. The returned
`SupplyOutcome` names the supplying circuit per load and the cascaded circuits.

## Thread scheduler — subsystems in worker threads (`PHPolygon\Thread`)

`ThreadScheduler` runs registered `SubsystemInterface` implementations each in
their own `parallel\Runtime` thread (ZTS + ext-parallel only); `NullThreadScheduler`
is the single-threaded fallback used everywhere else, picked by
`ThreadSchedulerFactory::create()`. `Engine` holds either behind the
`ThreadScheduler|NullThreadScheduler` union (`$engine->scheduler`) and only
pipelines through `sendAll()`/`recvAll()` each tick when it is a real
`ThreadScheduler` with at least one subsystem registered. **The engine itself
registers none** (`AISubsystem` is empty, `PhysicsSubsystem`/`AudioSubsystem`/...
exist but are not wired in) — a game reaches the scheduler through
`$engine->scheduler` or the `Scheduler` facade (`$engine->scheduler->register(...)`)
to use one.

Engine's own tick is still the original lockstep: `sendAll()` then main-thread
systems then `recvAll()`, every tick, no overlap into the next one. A healthy
worker still blocks the main thread for up to `DEFAULT_POLL_TIMEOUT_US` (an
unmeasured, deliberately generous constant, not a benchmarked value) on a
tick where it is in sync; the asynchronous, non-blocking path described below
only starts once a subsystem has missed one deadline. `pollAll(..., 0)` (the
genuinely non-blocking call) has no caller inside the engine yet — it exists
for a caller that wants to check a specific subsystem itself.

Per subsystem, three states instead of a single blocking round trip:
**in sync** (answered within the last poll's bound), **behind** (missed one —
`sendAll()` stops queueing new input onto its `_in` channel while an answer is
still outstanding, and `recvAll()` switches to a non-blocking check for it
every later tick instead of paying the bound again — ticks spent this way
drop their `dt`, nothing accumulates it; a future "far simulation" phase may
need to), **dead** (its worker's kept `parallel\Future` resolved — with or
without an exception, and a clean `return` from `threadEntry()` outside
`shutdown()` counts too — detected by `source`, not `type`: a Future's own
event is also `Read`-typed, measured directly against the installed
extension). A dead subsystem is logged once and skipped by
`sendAll()`/`pollAll()`/`recvAll()` from then on — no restart. None of this
touches `AISubsystem`/`PhysicsSubsystem` themselves; only the scheduler
around them got harder to kill.

```php
$scheduler->register('physics', PhysicsSubsystem::class);
$scheduler->boot();
$scheduler->sendAll($world, $dt);      // skips a dead or still-outstanding subsystem
$scheduler->recvAll($world);           // the game loop's own entry point: bound if in sync, non-blocking if behind
$scheduler->pollAll($world, $timeoutMicros); // explicit: always honours the given bound, even for a behind subsystem (0 = non-blocking)
$scheduler->isSubsystemAlive('physics');
$scheduler->getDeadSubsystems();
```

`parallel\Events::setTimeout()` takes microseconds, not milliseconds,
confirmed by measurement against the installed extension (5 000 µs against a
50 ms worker timed out; 1 000 000 µs against the same worker delivered) — not
documented clearly upstream. `NullThreadScheduler` has no worker to go behind
or die independently of the main thread: a throwing `compute()` there
propagates exactly as before this hardening (deliberately NOT caught — see
its class doc), and `isSubsystemAlive()`/`getDeadSubsystems()` exist only so
code written against the union can call either scheduler without an
`instanceof` check.

**Side channel.** `compute()`'s returned deltas may carry `__log` (a list of
`['text' => string, 'context' => array?, 'level' => 'info'|'warn'|'error'?]`)
and `__timings` (section name → elapsed nanoseconds). Both schedulers strip
them before `applyDeltas()` and forward them — `__log` to `Log` as
`LogCategory::System` with `subsystem` added to the context, `__timings` via
`PerfProfiler::record()` as `thread.<name>.<section>`. Both are optional;
existing subsystems need no change. `thread.<name>.wait` (recorded by the
scheduler itself) is how long the main thread blocked waiting, not how long
the worker worked — use a `__timings` entry for the latter. The scheduler's
own lines in `game.log` (see "Engine log" above): `[error] thread worker
died` (dead-worker detection), `[error] WARN thread worker stalled` (first
missed deadline of a stall episode), both with `subsystem=<name>`; a
subsystem's own `__log` entries go out as `[system]` with the same
`subsystem=<name>` added.

**macOS ARM.** `parallel\Events` itself is not new: `ThreadedLogWriter::flush()`
already waits on it — blocking, with a timeout — and checks the same thread's
Future (`write()`/`close()`/`readResult()`); that pairing has been live on
every ZTS platform, including macOS ARM, since the engine log's own thread
shipped. What IS new, and not exercised by that code, is the non-blocking
variant (`setBlocking(false)`, no timeout) this scheduler uses whenever a
subsystem is "behind" under `recvAll()`, or a caller passes `timeoutMicros: 0`
to `pollAll()`. Since the engine registers no subsystem, this specific path
is not reached by a running game yet. If non-blocking `Events` turns out to
be unsafe on macOS ARM where the blocking variant is not, the fallback is
`NullThreadScheduler`, unaffected either way.

**Known gaps, not fixed by this hardening**: `shutdown()` still calls
`Runtime::close()`, which joins its thread — a worker that is hung rather
than dead (no exception, Future never `done()`, never checking its input
channel) still makes `shutdown()` block. Whether `Engine` shuts the scheduler
down at all on an uncaught exception from the main loop is unchecked.

---

## World streaming — packed hand-off, async jobs, per-cell buffers, collider grid, cell streamer (branch `feat/world-streaming`, 2026-11-14)

Building blocks for a gridded world that is generated and baked in worker threads and streamed in cells around a moving
focus. All of it is generic: cells are names, sizes and budgets are parameters, and nothing here knows what a cell contains.
Numbers below were measured 2026-11-14 on the development machine (Windows, PHP 8.5.5 ZTS, ext-parallel 1.2.13) with
`php -d memory_limit=2G benchmarks/streaming-glue.php [mesh|jobs|latency|instances|colliders|streamer]`; other machines differ.

| Class | One line |
|---|---|
| `Geometry\PackedMeshData` | `MeshData` as byte strings; `pack()` / `unpack()` cross a thread as ONE string |
| `Thread\AsyncJobPool` (+ `AsyncJobResult`, `AsyncJobStatus`, `WorkerCache`) | non-blocking `submit(key, lod, epoch, handler, payload, priority)` / `collect()`, cancellation by epoch, per-worker `memory_limit`, hang and crash recovery |
| `Rendering\CellInstanceBuffers` (+ `InstanceBufferSink`) | packed instance matrices per (cell, mesh, material), edit in place, bounds for culling, per-frame upload budget |
| `Physics\CellColliderGrid` | static collider boxes and triangles per cell, only active cells are queried; collider source of `Physics3DSystem` |
| `Streaming\CellStreamer` (+ `CellStreamerConfig`, `StreamFrame`, `StreamStats`) | which cells to load / evict, prefetch along the movement, time and byte budgets, epochs, run-time control |
| `Streaming\UnitStreamer`, `FrameBudget`, `InstallSteps` | block-level second job kind on the same pool, shared per-frame budget, installs in steps |

### PackedMeshData

Positions, normals, uvs, optional tangents and RGBA colors as float32 strings, indices as u16 (up to 65536 vertices, the width
`vio_mesh` stores) or u32, bounds as f64, one 64-byte header (`PPK1`). `fromMeshData()` / `fromArrays()` / `toMeshData()` /
`pack()` / `unpack()`; `byteSize()` is known without unpacking (what an upload budget charges). Exact means: float32-valued input
survives `MeshData -> Packed -> MeshData` bit for bit, any double is rounded to float32 once and is stable afterwards, and
`Packed -> string -> Packed` is byte identical. It is not `MeshCacheIO` (a disk format: version hash, compression, no colors, no
bounds, decodes straight to arrays); this one stays packed on purpose.

Measured (289 to 40,401 vertices, 0.01 to 1.69 MB packed): `pack()` 0.08 ms and `unpack()` 0.06 ms for 1.69 MB (about 0.03 ms
per MB); `toMeshData()` 2.9 to 5.3 ms per MB; `fromMeshData()` 13.1 ms for 40,401 vertices (7.8 ms per MB, worker side);
`gpuVertexBytes()` (interleaved position/normal/uv for `vio_mesh`) 14.1 ms for 40,401 vertices (worker side).

**Packed meshes in the registry** (`MeshRegistry::registerPacked($id, PackedMeshData, ?$gpuVertexBytes)`, `packed()`, `unregister()`,
`removalGeneration()`; `MeshRegistryPackedTest`, `VioRawMeshTest`). With raw `vio_mesh` strings (php-vio >= 2.48.0; there is no feature
flag, so each renderer probes once with a one-triangle mesh; older extensions keep the array path) `VioRenderer3D::uploadMesh()` uploads straight from the packed
strings: no `toMeshData()`, no PHP float arrays, no PHP-side interleave when the worker handed in `gpuVertexBytes()` (dropped after the
upload). `MeshRegistry::get()` on a packed id still works: it unpacks once, keeps the arrays and forgets the packed form
(`materialisedCount()` counts it). The per-frame consumers never trigger that: `BatchBounds::meshRadius()`, `MeshBounds::localSphere()`
(`PackedMeshData::originRadius()` / `localSphere()`, chunked, cached by registry version) and the renderer's `meshAabb()` (the header's
box) read the packed form. Only the transparent-pass one-sided test and the meshlet path still call `get()`. php-vio measured the raw
form (200k triangles, RTX 2080, 2026-11-14, owner machine loaded): `vio_mesh` 2.4-2.8 ms against about 40 ms through arrays, and 189
bytes of PHP memory per triangle that are not held. **`MeshRegistry::unregister($id)`** drops an id in every form, bumps its version
and the removal generation; the renderer notices once per `render()` and releases its `VioMesh` (php-vio >= 2.47.1 returns
the VRAM when the object dies, a frame or two later; before that Direct3D kept the buffers of a freed mesh), the box, the meshlet buffers and the bound caches. The 6,000-triangle slice
limit of a streamed cell is the game's baker setting (`StreamConfig::$maxMeshTris`), not an engine constant: raw upload removes the
reason for it, raise it there.

**Packed upload with php-vio 2.48** (`benchmarks/packed-upload.php <arrays|packed|packed-interleaved> 100 100`, measured
2026-12-03, PHP 8.5.12 ZTS CLI, RTX 2080, D3D12, 100 static meshes with 1,020,100 vertices / 2,000,000 triangles, 3 runs,
machine at 50-100 % CPU). PHP heap (identical in all runs), registered -> after the first upload, upload peak above it:
arrays 251.6 -> 251.7 MB (+4.8); packed on 2.45.2 43.1 -> 251.7 MB (+213.8, all 100 materialised), on 2.48.0 43.1 -> 43.2 MB
(+2.2, none materialised); packed with `gpuVertexBytes()` 74.3 -> 251.8 MB (+182.5) against 74.3 -> 43.2 MB (+0.1).
Upload of all 100 (noisy, 3 runs): with `gpuVertexBytes()` 668-2156 ms on 2.45.2, 91-263 ms on 2.48.0; without them the PHP
interleave stays (703-1789 ms on 2.48.0). Skinned figures gain no held memory (the old path kept nothing already):
`skinned-figures.php memory packed`, 1.78 M triangles, 2 runs: 58.1 MB held after registration on both, upload peak
+36.9 MB on 2.45.2, +32.1 MB on 2.48.0, +32.0 MB held after the upload on both (not attributed).

### AsyncJobPool

`submit()` queues a job and returns false for a duplicate (same key, lod, epoch) or an epoch below the floor; `collect()` hands
queued jobs to idle workers, notices hung ones and returns finished results without ever waiting; `drain()` busy-waits (tests,
save points); `cancelOlderThan($epoch)` raises the epoch floor and drops pending jobs, cancels running ones that have not
started and discards the rest when they finish; `cancel($key, ?$lod)`; `stats()`.

- **Handlers** are registered by name as callable STRINGS (`'Class::method'` or a function name) and called
  `handler(mixed $payload, WorkerCache $cache): mixed` in the worker, which autoloads the class through
  `ParallelCapability::autoloadBootstrap()` (same bootstrap as `RuntimePool`). A closure cannot cross; a class name can.
  Payload and result are what `parallel` copies: scalars, strings, arrays of those. A payload that cannot cross (an object) comes
  back as an Error result, not an exception.
- **`WorkerCache`** is a class static, one instance per thread: a handler's memo (tables, prototypes). Closure `static`
  variables do NOT persist between `Runtime::run()` calls (measured), which is why it is a class. A handler must stay a pure
  function of its payload; the cache may only change how fast it gets there. A recycled worker starts empty.
- **`memory_limit`**: every worker applies the pool's limit with `ini_set()` at the start of every job (default `512M`).
  Workers start with the php.ini default (128 MB stock), which a baked tile outgrows. `ini_get()` read back inside a worker is
  pinned by `AsyncJobPoolTest::testWorkerAppliesTheMemoryLimitToEveryJob`.
- **Scheduling**: the pending queue lives on the main thread, ordered by (priority, submit order), lower number first. A worker
  holds at most `inFlightPerWorker` jobs (default 2), so a nearer job submitted late overtakes far ones, and dropping a queued
  job is an array unset.
- **Failure**: a handler that throws gives `Status::Error` and the worker lives. A fatal inside a worker (memory limit) makes the
  `Future` throw `Killed`; the pool reports Error, recycles that worker (kill, respawn on demand) and requeues its other jobs once.
  A job running longer than `hungAfterSeconds` (default 30) is reported `TimedOut`, its worker killed (`Runtime::kill()`
  interrupted a spinning PHP loop in 16 ms) and replaced. A hang costs the main thread that kill, once; it is the only path
  that does. A fatal in a worker prints its PHP fatal message to stderr (the test suite shows one on purpose).
- **No `parallel`, 0 workers, or every spawn failing**: jobs run inline inside `collect()` in priority order, at most
  `inlineJobsPerCollect` per call: identical results, deterministic, how the headless streamer tests run.

Deliberate deviation from "on top of the existing transport": `ThreadScheduler` / `ChannelTransport` carry ONE outstanding job
per subsystem and the scheduler waits through `Events::poll()` (documented 15 ms floor when blocking; the non-blocking path is the
flagged macOS risk). The pool uses `Runtime::run()` + `Future::done()` (a boolean read), so several jobs fly at once, priorities
and cancellation work, and a hung worker can be killed. Latency is not the reason: submit to collected for a trivial job, hot
polling, 200 runs, median / p90: pool 0.126 / 0.142 ms (depth 1) and 0.127 / 0.161 ms (depth 2); `ChannelTransport`
`submit()` / `collect()` (40 runs) 0.091 / 0.228 ms. `collect()` with a busy worker and nothing finished: 0.001 ms. Throughput of
cheap jobs is not a win: 64 jobs of about 1.2 ms producing 200 KB each took 76.8 ms inline, 85.2 ms on 1 worker, 56.3 ms on 2
and 63.9 ms on 4 (result copy-back runs on the calling thread). The benefit is overlap with the main thread, so jobs should cost
clearly more than their transfer. `usleep()` rounds up to the ~15 ms timer tick here, which is why `drain()` does not sleep.

### CellInstanceBuffers

One buffer per (cell, mesh, material): `count * 64` bytes of column-major f32 matrices, the `DrawMeshInstanced::packed()` format.
`set()` replaces a buffer from a worker-made string (with worker-measured `BatchBounds::extentsOfPacked()` so the main thread never
walks the matrices), `append()` / `replaceAt()` / `removeAt()` edit by index (`removeAt()` swaps the last instance into the hole and
returns the index that moved), `removeCell()` drops a cell and releases its sink buffers, `commands($cellsNearestFirst, $budget)`
returns `DrawMeshInstanced` commands carrying `BatchBounds`, `fits()` / the `maxInstances` constructor cap guard residency.

- **Bounds**: every command carries a sphere from the buffer's translation box and largest stretch plus the mesh radius
  (`BatchBounds::sphereOfExtents()`, never looser than the renderer's own `sphereOfFlat()`, no second pass over the matrices). An
  unregistered mesh gives no bounds. Without them a non-static batch above `InstancedBatchCuller::DYNAMIC_DERIVE_MAX` (32) is never
  culled. `BatchBounds::extentsOfPacked()` is the new chunked measurement (0.7 microseconds per instance: 7.5 ms for 10,000,
  73 ms for 100,000), so it belongs in the worker. Removals leave the box larger (still correct); a buffer up to 1024 instances is
  re-measured on the main thread once a quarter of it changed, bigger ones keep the loose box until rebuilt.
- **Upload budget**: `commands()` serves the cells in the given order and "admits" each buffer's pending byte range while the byte
  budget lasts; the first change of a frame is always admitted; a deferred buffer keeps drawing its last admitted state, a never
  admitted one is not drawn yet. **What the budget throttles depends on the path, and without a sink it throttles nothing on the
  GPU**: `VioRenderer3D::resolveInstanceDataOnce()` forces `isStatic` off for packed batches and php-vio's `vio_draw_instanced`
  copies the whole string into one shared dynamic buffer on every draw (D3D11: `Map` `WRITE_DISCARD` + `memcpy` per draw), so a
  packed command costs its full byte size every frame it is drawn, changed or not. With 1,000,000 resident instances that is 61 MB
  of strings (measured) and up to that many bytes of GPU traffic per frame if every cell is visible; the visible-cell count bounds
  it, the budget does not. The persistent path is `InstanceBufferSink` (write a byte range into a GPU buffer, release it, build the
  draw command): `ArrayInstanceBufferSink` in the tests proves the accounting (an append costs 64 bytes, not the buffer).
  **`VioInstanceBufferSink`** (`VioRenderer3D::createInstanceBufferSink()`, null without `vio_instance_buffer`; pass it as
  `new CellInstanceBuffers(sink: ...)`) is the php-vio one: `vio_instance_buffer` + `vio_instance_buffer_update`, whose D3D11/D3D12
  update is ordered before the frame being recorded, so frames in flight keep their data (php-vio validated 0 wrong frames while
  the GPU lagged by about a second). It is a `GroupedInstanceBufferSink`: ONE GPU buffer per cell (>= 256 KB by default,
  `$minChunkBytes`), the batches of the cell laid out back to back and drawn with `first_instance` / `instance_count` (a D3D12 buffer
  has a 64 KB placement granularity; thousands of 1-2 KB buffers waste VRAM). A batch that outgrows its slot is written whole by
  `CellInstanceBuffers` (capacity doubles) and the sink moves it to a new slot (the old one is a hole until the cell goes); the plain
  sink contract (grow in place, partial writes) is unchanged for other sinks. `removeCell()` releases the group, the
  `VioInstanceBuffer` objects die and php-vio frees the GPU memory (`VioInstanceBufferSinkTest::testARemovedCellFreesItsGpuBuffer`
  pins that no cache keeps them). The command is `DrawMeshInstanced::fromInstanceBuffer()` (`instanceBuffer`, `firstInstance`) and it
  still carries the batch's packed bytes (the admitted snapshot, a shared string, not a copy) so culling, `TransparentDrawSorter`,
  the meshlet and per-instance-albedo paths and the other backends keep working; only the vio draw sites (opaque, fur shells,
  G-buffer, minimap, shadow cascades) read the buffer, through `VioRenderer3D::drawInstanced()`. A resident cell then costs no
  per-frame instance copy (php-vio measured, RTX 2080, 2026-11-14, owner machine loaded, relative A/B: 4000 instanced shadow draws
  3.60 -> 2.11 ms, 2300 opaque draws 4.13 -> 2.27 ms record time). Culling trade-off: the buffer is drawn whole in every pass; the cell
  bound culls it as one unit, finer culling means smaller batches (sub-ranges of the cell buffer).
  **Per-draw PHP work** (`benchmarks/submit-path.php`, `PHPOLYGON_PROFILE=1` sections `render3d.submit.opaque` / `render3d.shadow.draw`,
  800 instanced draws of 4 instances, D3D12 on WARP, 2026-11-14, owner machine at 50-80 % CPU, so min of 9 frames per run, runs
  alternating): an instrumented opaque draw cost about 1.7 us in `resolveInstanceData()` (a `WeakMap` memo per command), 1.3 us in
  `bindMaterialTextures()`, 1.0 us in `uploadMesh()`'s version check, 0.4 us in the shading-rate check and 2.4 us in the vio call
  (the hrtime probes add about 0.25 us each). Cut: a persistent-buffer command skips the memo, the shading-rate check returns before
  two enum calls when neither the frame nor the material asks for a rate, and the second and later draw of a run of one material skips
  the texture binds (the run ends wherever `lastMaterialId` is reset; per-instance textures and bindless always bind). Opaque submit per
  draw (median over 4 runs of each run's best frame): v0.105 5.1 us, this branch with packed strings 4.2 us, persistent buffers 3.5 us -
  about -17 % and -32 %, inside a noise of +-25 % between single runs (a second series with shadows on, at 49-82 % CPU load,
  was too noisy to read). **Batched submit is NOT the default**: `setBatchedSubmit(true)` sends
  the shadow cascades through one `vio_submit_batch` with records built once per frame and reused by every cascade that draws the whole list (after the merge with the cascade culling a cascade with a culled subset goes out as direct calls); shadow draw
  min of 11 frames, 1500 draws, 4 alternating runs: direct 2.35 ms (median of runs), batched 2.02 ms, ranges overlapping, and php-vio
  measured records rebuilt for a single use as slower (+18..35 %). Opaque records would need the whole material uniform set as record
  deltas; not built.
- **Commands are not static** (`isStatic: false`, explicit bounds): the renderer never caches packed batches, and a static flag would
  make `InstancedBatchCuller` (keyed sphere cache, holds the packed string) and the ray-traced scene key (`rtStaticContent`)
  keep an entry per cell that nothing releases when the cell streams out. The `staticKey` (`cell|mesh|material`) stays as identity.
- **Edit cost**: strings are values. An edit after admission copies the buffer once (the admitted snapshot shares the string):
  100,000 instances (6.1 MB) `append` + `commands()` 1.56 ms, `replaceAt` 1.55 ms, `removeAt` 3.0 ms; 10,000 instances 0.026 / 0.026 /
  0.042 ms. 1000 appends with no `commands()` between cost 3 ms for the lot (the string grows in place). Rebuild through `set()` when
  many instances change. `commands()` with nothing changed: 0.049 ms for 25 visible cells, 0.163 ms for 100 (1,000,000 instances).

### CellColliderGrid

Static collider boxes keyed by cell. `CellColliderGrid::packBoxes()` (worker side) makes `n * 24` bytes of f32 boxes plus `n * 4`
bytes of u32 ids; `add($cell, $packed)` stores it (cheap), `setActive($cells)` says which cells take part and returns what changed,
`query(min, max)` returns ids of overlapping boxes of ACTIVE cells (touching faces do not overlap), `prepare($cell)` builds the index
ahead, `remove($cell)` drops a cell. It needs no cell size: each cell measures its own AABB, and inside a cell a lazily built XZ
bucket grid narrows the candidates (boxes over 16 buckets go on a per-cell list). Measured: index build 0.34 ms for 500 boxes,
1.4 ms for 2000, 3.2 ms for 5000 (about 0.65 microseconds per box: `prepare()` a big cell inside the streaming budget); a 1 x 2 x 1 m
query over 9 active cells of 2000 boxes 0.004 ms against 1.26 ms for a linear scan of the same 18,000 boxes in a PHP list;
`setActive()` 0.001 ms. `RigidBody3DSystem::resolveStaticCollisions()` does NOT use it (it still scans every static `BoxCollider3D`
of the world per body); the character controller does, see "Streamed worlds in the character controller" below. `SpatialIndex`
(visibility spheres by handle) and `SpatialHash3D` (per-frame pairs) do not fit this job, see the class doc.

**Triangles (2026-11-14)**: a cell can also hold collider triangles, packed `n * 36` bytes (nine f32 per triangle, no ids,
`packTriangles()` / `addTriangles($cell, $packed)`), sharing the cell's name and active flag with its boxes (`remove()` drops both).
`queryTriangles(aabb)` (coarse: bounding boxes), `queryTriangleObjects()` (`Triangle` objects for a `BVH`), `triangleHeight(x, z, maxY)`
(highest surface at or below, triangles read as height fields), `raycast()` (nearest of boxes and two-sided triangles),
`sweepCapsule(from, to, radius, height)` (the candidate boxes and triangles of the swept volume, 1 cm skin below the feet),
`queryBoxes()` (the boxes themselves, not only ids), `revision()` (changes with every add, remove and activation change).

### CellStreamer

`new CellStreamer($config, $pool, $handlerName, $payload, $apply, $evict)`, then `update($x, $z)` every frame returns a
`StreamFrame` (requested, applied, evicted, droppedStale, failed, appliedBytes, elapsedNs, outstanding). The game supplies three
closures: `payload(cx, cz, lod, epoch)` builds the job input, `apply(cx, cz, lod, value, epoch)` installs a result on the main
thread (register meshes, `CellInstanceBuffers::set()`, `CellColliderGrid::add()`), `evict(cx, cz)` releases a cell. Optional
`sizeOf` (bytes a result costs the upload budget, default `CellStreamer::defaultSize()`: the summed string lengths of the value
at ANY nesting depth, so a bake package of arrays of arrays of strings is charged), `clock` (tests inject a fake one) and a shared
`FrameBudget`. **Pool sharing (2026-11-14)**: the lane of a job is its handler NAME. A streamer collects, cancels and floors only
its own handler's jobs (`AsyncJobPool::collect($max, $handler)`, `cancel($key, $lod, $handler)`, `cancelOlderThan($epoch, $handler)`),
so a second streamer, a `UnitStreamer` or a game's own jobs can share the pool under other handler names; calls without a handler
keep the old pool-wide meaning. A streamer starts above the lane's floor (`epochFloor($handler)`), so a second streamer made on a
pool whose floor was raised by the first one does not have every submit refused.

- **Wanted set**: every cell within `loadRadius` rings (Chebyshev) of the focus cell plus `prefetchRadius` rings around the cell
  `prefetchDistance` cells ahead along the smoothed movement direction; LOD per ring (`lodByRing`, 0 = finest); priority = distance
  in cells (look-ahead cells plus `prefetchPenalty`), fixed when the set is recomputed (nearest first at cell granularity). Cells
  outside `gridWidth` x `gridHeight` are never wanted. Recomputed only when the focus cell or the look-ahead cell changes.
- **Per frame**: collect results, drop the unwanted, evict resident cells beyond `unloadRadius` (default `loadRadius + 1`, hysteresis),
  install nearest-first until `uploadBudgetBytes` or `frameBudgetMs` is used up (the first install of a frame always goes through, so
  nothing starves; one install is not interruptible and can overshoot), then submit missing cells nearest-first up to
  `maxRequestsPerFrame` and `maxInFlight`.
- **Guarantees** (pinned by `CellStreamerTest`, deterministic: inline pool with a fixed jobs-per-frame, fake clock): a (cell, lod,
  epoch) is not requested again while it is resident or in flight; on a walk that does not return to a cell it is requested once per LOD
  level, and levels only go from coarse to fine; a cell is requested again only after an eviction, after `invalidate()`, after a
  result that was dropped before it was installed, or after a failure (`maxRetries`, then given up until the next `invalidate()`);
  installed bytes per frame stay within the budget (except the first install); nothing of an older epoch is installed after
  `invalidate()`; a focus jittering over a cell border evicts and re-requests nothing.
- **Epochs** change when cell CONTENT changed (a quality setting, an edited world), not when the focus moves: a teleport needs no
  `invalidate()`, cells that are no longer wanted simply never install. `invalidate()` cancels the pool's older jobs, drops finished
  but uninstalled results and re-requests every wanted cell at the new epoch; resident cells keep drawing their old content until
  the replacement installs (`invalidate(true)` evicts them at once). Resident cells are only ever upgraded to a finer LOD, never
  downgraded; they leave through eviction.
- **Run-time control (2026-11-14, `CellStreamerRuntimeTest`)**: `reconfigure($config->with(loadRadius: 1, ...))` swaps the tuning
  without reloading (returns the names of the settings that changed; cell size, origin and grid extent cannot change): the wanted set
  is recomputed, cells beyond the new unload ring leave as the focus moves, jobs that fell out are cancelled, a finer LOD upgrades in
  place, a coarser one leaves resident cells alone. `degrade($rings)` / `restoreRadius()` are the one-ring convenience (the hysteresis
  gap is kept). `forget($cx, $cz)` evicts a cell the game removed behind the streamer's back and lets it be requested again;
  `invalidateCell($cx, $cz, $drop)` replaces one cell at the CURRENT epoch (the old content draws until the new one installs);
  `resetTracking()` after a teleport so the jump is not read as a movement direction (no look-ahead cell across the map).
- **Installs in steps**: `apply` may return a `\Generator`; every `yield` is a point the frame budget may stop at (a yielded int is
  charged as bytes). The cell is resident only when the generator ends; a half-installed cell that is evicted, forgotten, cleared,
  invalidated or leaves the kept rings is aborted: the generator is destroyed (its `finally` runs) and `evict` is called for it, so
  `evict` must cope with a half-installed cell. The first step of a frame always runs; later ones while the budget has time.
- **Budget and stats**: `FrameBudget(ms, bytes)` is the per-frame install budget; give one to several streamers (`CellStreamer`,
  `UnitStreamer`), call `begin()` once per frame, and each sees what the others used (`allows($bytes)`: always for the first install
  of the frame, else within bytes and time; `usedBytes()`, `remainingBytes()`, `remainingNs()`). A streamer without one owns a private
  budget made from the config. `stats()` returns a `StreamStats` (wanted, resident, residentBytes, inFlight, ready, installing, totals,
  last frame ns and bytes, `line()` for a HUD); `residentBytes` is an ESTIMATE: what `sizeOf` charged at install, not process memory.
- **`UnitStreamer`** is the second job kind next to the cell jobs: the game says which finer units it wants now
  (`setWanted(key => priority | [priority, variant], $kept)`), `update()` submits, collects ITS lane only (`resultsPerFrame`), installs,
  releases units outside wanted and kept, replaces a resident unit when another variant (a kit LOD) is wanted, denies failed units for
  `denyFrames`, vetoes a result through `accept($key)` (its cell is gone), and supports `forget`, `invalidate`, stepped installs and a
  shared `FrameBudget`. It holds no game names; a game's block streamer is a thin wrapper that computes the wanted set.
- Measured glue (trivial handler and install, inline pool, 100 u cells, 1500 frames at 10 u per frame): `update()` median
  0.023 ms and worst 0.75 ms with `loadRadius` 2, median 0.051 ms and worst 0.41 ms with `loadRadius` 4; settled and standing still
  0.007 ms and 0.017 ms. That is the streamer's own bookkeeping; the real cost of a frame is whatever `apply` does. Re-measured
  2026-11-14 late (owner's machine busy, so noisy; release v0.105.0 measured back to back: 0.024 to 0.029 / 0.059 to 0.064 walking,
  0.007 to 0.015 / 0.018 standing) with this branch: 0.028 to 0.043 / 0.066 to 0.069 ms walking at radius 2 / 4, 0.015 to 0.017 /
  0.035 ms settled and standing still. Walking is within the noise; the settled radius-4 figure is about twice as high as v0.105.0's and
  was not chased.

### What a game must adapt

- Heavy work (bake, packing, `PackedMeshData::fromMeshData()`, `gpuVertexBytes()`, `BatchBounds::extentsOfPacked()`,
  `CellColliderGrid::packBoxes()`) belongs in the handler. Return one packed string, or an array of strings, per job.
- Count installs against time: mesh install is 3 to 5 ms per MB (see above), collider index build 0.65 microseconds per box,
  `set()` without worker extents 0.7 microseconds per instance.
- Put `Streaming` / `Thread` classes it needs in handlers as static methods of autoloadable classes; set `memory_limit` on the pool.
- Hand the grid to the character controller (`Physics3DSystem::setColliderSource()`) instead of a private walker; the rigid-body
  system still ignores it.

### Streamed worlds in the character controller (2026-11-14)

`Physics3DSystem::setColliderSource($grid, $margin = 6.0, $verticalMargin = 12.0)` lets `CharacterController3D` characters collide
with the boxes and triangles of a `CellColliderGrid` next to the ECS colliders, with everything the controller does for entities
(step-up on boxes and triangle edges, ramps, stairs, snap-down, swept landing). Each tick the grid is queried for one region around the
physics-driven characters (boxes as AABBs, triangles as one `BVH`), reused until a character leaves it or `revision()` changes; several
characters share the union of their boxes, so it is for the player(s) of one area. Triangles must be wound with the normal toward the
free side (like a mesh collider). Grid colliders are ground under negative entity ids (`GRID_BOX_ENTITY_BASE - boxId`,
`GRID_TRIANGLES_ENTITY`), so `GroundProbe` answers null for them. Without a source nothing changes.

- **Void guard** `setVoidGuard(true)`: a character with nothing below it (no box, triangle, mesh or heightmap within 600 m under the
  feet: its cell has not streamed in) is held instead of falling out of the world; `CharacterController3D::$voidTicks` counts, it
  resumes when a support appears, a jump is never held. The ground plane (`groundPlaneY`) does NOT count as support for the check
  (the guard wins over a plane that lies above the void). Off by default.
- **Push-out after a teleport**: `$controller->teleportTo($transform, $pos, $ticks = 240)` places the character (velocity, step debt,
  grounded and settled position reset) and arms `requestPushOut($ticks)`. For that many ticks, BEFORE the regular resolution, a
  character whose body overlaps a solid box (a box it could step onto does not count) is moved to the nearest free standing spot (rings
  of 0.5 m, 16 directions, up to 24 m, support = the highest surface at or below the feet plus the step height). The overlap is judged
  at `settledPosition` (where the physics last left the character; the transform right after a teleport), NOT at the transform:
  game code has already added the frame's wanted move to it, and a walk into a wall would otherwise read as "trapped" and pop the
  character 0.5 m or more sideways (28 pops in 2 s before this was fixed, `testWalkingIntoAWallDuringThePushOutWindow...`). It runs every
  tick because the regular box resolution would shove a character a building appears around DOWN into the floor (measured while
  writing the tests). New fields on the component: `pushOutTicks`, `pushedOut`, `voidTicks` (all `#[Hidden]`). Boxes only: a character
  inside a mesh wall is not detected.
- **Differences from a private walker that moves at full speed**: the controller's collision against triangles takes part of a
  horizontal move on a slope. Measured 2026-11-14 (`dbg`: 5 m/s wanted for 2 s on a grid triangle ramp): 100 % of the wanted distance
  on flat ground, 99 % at 10 degrees, 94 % at 20, 81 % at 30, 56 % at 40. A held (void) character skips the resolution entirely, so the
  game's horizontal move of that frame still goes through walls while it is held; zero the move while `voidTicks > 0` if that matters.
- **Cost** (`benchmarks/physics-grid-source.php`, 2026-11-14, 3 runs, owner's machine in use so noisy): nine active cells of 256 m, each
  5,400 terrain triangles and 138 boxes (the largest package measured in a real city), a player walking 5 m/s at 60 Hz. `update()`:
  ECS only 19 to 28 us median; grid source with the region cached 274 to 311 us median (p99 5.5 to 6.6 ms, max 8 to 9 ms: the index of
  a cell built lazily on the first query that reaches it, about 3.5 ms for a 5,400-triangle cell); the same with every cell
  `prepare()`d up front 207 to 230 us median, p99 1.9 to 2.2 ms; with a grid revision bump EVERY tick (region and BVH rebuilt each tick)
  818 to 845 us median, i.e. a rebuild costs about 0.55 ms. `prepare()` each cell in the streaming budget after `add()` / `addTriangles()`.
- `Physics\GroundQuery` is the stateless question set behind both (`highest()`, `overlapsSolid()`, `pushOut()`), usable on its own.
- Pinned by `Physics3DColliderSourceTest` (box ledges, box and triangle stairs, ramps, a 13.9 m climb across three cells, steep ramp as
  a wall, snap-down, no tunnelling at 33 to 125 ms frames, void guard, push-out) and `GroundQueryTest`.

### ext-parallel returns worker strings by pointer (2026-11-14)

ext-parallel 1.2.13 (PHP 8.5.5 ZTS, Windows) hands a worker's request-interned strings (compile-time literals of every file the
worker loaded: array keys such as `'mat'`, ids, class constants) to the receiving thread BY POINTER into the worker's own interned
table, which is freed with the worker. After `Runtime::close()`, a kill or a recycle the receiver holds dangling strings: they read as
whatever reuses the page (measured: a `'mat_glass_blue_literal'` read back as `zzzz...33599`), and a static cache keyed by one crashed
the process at exit with 0xC0000005 inside `zend_array_destroy` (the headless smoke run with `Camera3DSystem` + `Renderer3DSystem` +
workers, where `ProcModeRegistry::$cache` kept a material id; every run crashed before, 3 of 3 exited 0 after, and a unit test fails
before the fix). `AsyncJobPool` now rebuilds every handler result in the worker with `Thread\WorkerValue::own()` (every string and string key
copied unless it is 64 KB or longer; a list of numbers is returned as it is) before it crosses. The channel path has the same hazard
(a toy that sends literals through a `Channel` and reads them after `Runtime::close()` read garbage and then crashed at exit), so
every `$out->send(...)` of `Thread\Subsystem\*` and `Simulation\FarSimulationSubsystem` goes through `WorkerValue::own()` too, and
`RuntimePool::map()` copies each `Future::value()` on the calling thread (the worker is still alive there). Any new code that
returns data from a `parallel` worker must do the same. Cost, measured in the workers of a headless run of a real city (tier
`high`, 77 cell packages, 2026-11-14): `own()` median 0.28 ms, worst 6.7 ms, against a bake of 379 ms median (worst 4.75 s); the
largest packages held 138 boxes, 5,392 terrain triangles, 115 meshes, 101 instance batches.

### Requests for php-vio

1. Raw `vio_mesh()` strings (`'vertices'` float32 interleaved, `'indices'` u16/u32, `'index_type'`): released with php-vio
   2.48.0, used by `VioRenderer3D::uploadMesh()` / `uploadSkinMesh()` for packed meshes (see above; measured under
   "Packed upload with php-vio 2.48"). Older builds refuse strings; there a static packed mesh is materialised through
   `MeshRegistry::get()` and the registry keeps the arrays.
2. A persistent instance buffer with safe range updates (`vio_instance_buffer`, `_update`, `_info`, `vio_draw_instanced_buffer`),
   used by `VioInstanceBufferSink`: **not released** (2.48.0 has none of these functions; the code is on the unmerged php-vio
   branch `feat/submit-and-raw-mesh`). `createInstanceBufferSink()` is null there and cells stay packed strings.

## Content packs and DLC ownership

Add-ons ship apart from the game: `Content\ContentPacks::discover($root)` reads every `<root>/<id>/pack.json`
(`{"id": "<folder name>", "steamAppId": <int, optional>, ...}`) into `ContentPack` objects; a broken pack is reported
to the callback and left out. `ContentPacks::directory($projectRoot)` is `dlc/` next to the binary in a packaged game
and under the project root otherwise. `ContentPack::path()` refuses paths that leave the pack. The build never stages
`dlc/` into the PHAR.

Having a pack on disk is not owning it: `Platform\SteamSession::isDlcInstalled($appId)` answers false without Steam.
Take the app id from the game's own code, not from the manifest on the player's disk.

## Start language — Steam, then the system

A game's first start should speak the player's language without asking. The
engine resolves it; the game only passes the locales it ships and a fallback.
No ext-intl needed.

```php
SteamSession::start();                                  // no-op without php-steamworks / Steam
$start = (new LanguageResolver($shippedCodes, 'en'))->resolve($savedChoiceOrNull);
$engine->locale->setLocale($start->locale);
// Persist only a choice the player made in the options – never $start when
// !$start->wasChosen(), or a later Steam/OS language change is never followed.
```

| Class | What it is |
|---|---|
| `Locale\LocaleMatcher` | `normalize()` any tag (`de_DE.UTF-8@euro` → `de-DE`, C/POSIX → null) and `match()`/`matchFirst()` it against a catalogue: exact → regional rules → language → any region of that language. es outside Spain → `es-419`, bare es → `es-ES`; pt outside Brazil → `pt-PT`; zh by script (Hans: CN/SG, Hant: TW/HK/MO; other script last); `no`/`nb`/`nn` interchangeable. Returns the catalogue's own spelling. Catalogue codes that are not tags take part through `$aliases` (`['latam' => 'es-419']`; also on `LanguageResolver`). |
| `Platform\SteamSession` | Idempotent `start()` (memoised, warning-free, false without extension/client/app id; `SteamAPI_InitFlat` returns at once there), `runCallbacks()` per frame, `shutdown()` (also registered at exit). |
| `Platform\SteamLanguage` | `API_CODES` (all 31 Steam API language codes → tags, `latam` → `es-419`, `brazilian` → `pt-BR`, `schinese` → `zh-CN` …), `detect()` = per-game language, then client UI language. Empty before `steam_init()`. |
| `Platform\SystemLanguage` | Windows: CRT user locale (`German_Germany.1252`, LC_CTYPE restored) then env; Unix: `LANGUAGE`/`LC_ALL`/`LC_MESSAGES`/`LANG` (C wins = nothing); macOS: env then `defaults read -g AppleLanguages` (child process, 1 s cap). |
| `Platform\LanguageResolver` + `ResolvedLanguage` | saved > Steam > system > fallback, lazily; throwing sources count as silent. `source` says which won, `wasChosen()` whether to persist. |

Never: hardcode a game's locale list here, persist a detected language as the
player's choice, or call `steam_*` language functions unguarded (they warn
before `steam_init()`).

---

## Audio channels — volume, master, ducking

`AudioManager` computes each voice as
`voice × channel × master × duck(channel) × duck(master)`; mute on the channel
or Master forces 0. Master is folded in here exactly once (never forwarded to
the backend's output gain), and every voice keeps its own volume, so a channel,
master, mute or duck change recomputes it without losing it.

Ducking is a separate gain stage – the player's channel volume
(`getChannelVolume()`) is never overwritten:

```php
$audio->setChannelDuck(AudioChannel::Music, -12.0, 0.3, 'speech'); // dB, fade s, reason
$audio->setChannelDuck(AudioChannel::Music, -20.0, 0.5, 'focus');  // strongest wins
$audio->releaseChannelDuck(AudioChannel::Music, 'speech', 0.6);    // ramps to the next one
$audio->clearChannelDucks();                                       // all channels
$audio->getChannelDuck(AudioChannel::Music);   // current dB incl. ramp
```

- Several reasons per channel; the most negative one is effective. Positive
  values clamp to 0 dB, `DUCK_FLOOR_DB` (-80) or below silences.
- Ramps are linear in dB and advance in `AudioManager::update($dt)`, which the
  engine calls every update tick. Code driving an `AudioManager` outside the
  engine loop (tools, tests) calls it itself; fade 0 applies immediately.
- Ducking Master lowers every channel.

## Spatial audio — 3D sources, listener, pitch, pan, pause

Two paths, chosen once per `AudioManager` (`hasNativeSpatial()`):

- **Native** – php-vio **≥ 2.36** (`VioAudioBackend::nativeSpatialAvailable()`:
  `vio_audio_spatial` & co. exist) or any `NativeSpatialAudioBackendInterface`
  whose `hasNativeSpatial()` is true. The native listener follows the camera
  (position, facing, up, velocity), a 3D voice is handed over with its world
  `Spatial\SpatialSource` (position, velocity, roll-off, Doppler factor,
  facing, cone) and miniaudio attenuates, pans, cones and Doppler-shifts it;
  2D voices play with `spatial => false`, so the moving listener never touches
  them. Pitch and pan change live. Volume: `voice × channel × master × ducks`
  (× 0 out of range).
- **Fallback** – older php-vio, `NullAudioBackend`, a game's own
  backend: unchanged behaviour of v0.77 – the manager computes distance (and
  now cone) gain itself and passes a listener-space unit direction; volume
  `voice × channel × master × ducks × distance gain × cone gain`. Pitch/pan
  are start-only (`setPlaybackPitch/Pan` remember the value but the voice keeps
  its start value), no Doppler. Nothing breaks: php-vio stays `ext-vio: *`.

```php
$id = $audio->playAt('pump', $pos, AudioChannel::SFX, 0.8, loop: true,
    attenuation: new Attenuation(2.0, 40.0, AttenuationCurve::Inverse), pitch: 0.9);
$audio->playWith('blip', AudioChannel::UI, new PlaybackOptions(0.5, pitch: 1.2, pan: -0.3));
$audio->playWith('horn', AudioChannel::SFX, new PlaybackOptions(position: $p, velocity: $v,
    doppler: 0.5, direction: $facing, cone: SoundCone::degrees(60.0, 150.0, 0.3)));
$audio->setPlaybackPosition($id, $movedPos);       // moving source – call when it moves (velocity derived)
$audio->setPlaybackPosition($id, $pos, $velocity); // or explicit velocity; setPlaybackVelocity($id, null) = derive again
$audio->setPlaybackPitch($id, 1.3); $audio->setPlaybackPan($blip, 0.5); // live (native)
$audio->setPlaybackDirection($id, $facing, $cone); $audio->setPlaybackCone($id, null);
$audio->setPlaybackDoppler($id, 0.0);              // per voice; setDopplerEnabled(false) = all
$audio->setSpeedOfSound(343.3);                    // world units/s (default: metres)
$audio->setListener(AudioListener::fromActiveCamera($world)); // or add AudioListenerSystem
$audio->setDefaultAttenuation(new Attenuation(1.0, 60.0));
$audio->pause($id); $audio->pauseChannel(AudioChannel::Music);
$audio->pauseAll(AudioChannel::UI);                // pause menu: everything but UI
$audio->resumeAll();                               // own pause() survives
```

- `Spatial\Attenuation(min, max, curve, rolloff)`: 1 up to `min`, 0 from `max`;
  `Linear`, `Inverse`, `Exponential` (both tapered to reach exactly 0 at `max`),
  `None` (pan only). `gain($d)` is pure arithmetic (fallback path).
  Native path: `toNative()` → miniaudio's OpenAL clamped model (Linear exact;
  Inverse/Exponential **untapered**, a little louder in between; None = linear
  with rolloff 0 so it still pans; min ≥ 0.001); `nativeGain($d)` is that curve
  with the manager's cut to 0 from `max` – what `getPlaybackDistanceGain()`
  reports there.
- `Spatial\SoundCone(inner, outer, outerGain)` (full angles in radians,
  `degrees()`): 1 inside, `outerGain` outside, linear in the cosine between –
  miniaudio's model, so both paths sound alike. Facing without a cone = no effect.
- Doppler velocities: explicit (`PlaybackOptions::$velocity`,
  `setPlaybackPosition(..., $velocity)`, `new AudioListener(..., velocity:)`)
  or derived from the position change between two calls over the time
  `AudioManager::update()` advanced (the engine ticks it). Derived velocities
  fall back to 0 when the thing was not moved during a tick, after a gap over
  `MAX_VELOCITY_GAP` (0.25 s) and on a jump ≥ `TELEPORT_SPEED_FRACTION` (0.5)
  × speed of sound. OpenAL formula `(c − f·v_l) / (c − f·v_s)`;
  `SimulatedAudioBackend::dopplerPitch()` reproduces it.
- `Spatial\AudioListener(position, forward, up, ?velocity)` (null velocity =
  derived by the manager; `withVelocity()`) or `fromRotation($pos, $quat)`
  (camera convention: forward = rot·(0,0,−1)); `fromActiveCamera($world)` = first
  active `Camera3DComponent` + `eyeOffset`, no render interpolation.
  `System\AudioListenerSystem($engine->audio)` does that every tick (opt-in).
  Listener space: +X right, +Y up, −Z forward.
- `setListener()` and `setPlaybackPosition()` re-attenuate and re-pan at once;
  out of range = volume 0, the voice keeps running. `setPlaybackPosition()` on a
  2D voice makes it 3D with the default roll-off.
- Pitch is a rate factor (> 0; other values are ignored). Pan (−1…+1) is for
  unpositioned voices; positioned voices pan by direction and ignore it. Both
  live on the native path, start-only on the fallback path.
- Pause reasons stack: own, channel, Master. A voice plays only when none
  holds it; voices started on a paused channel start paused (silently).
  `isPlaying()` stays true while paused – a paused voice is never swept.
- Backends: `SpatialAudioBackendInterface` (`playVoice`, `setDirection`, `pause`,
  `resume`, `isPaused`) – implemented by `VioAudioBackend`, `NullAudioBackend`
  and `SimulatedAudioBackend`. `NativeSpatialAudioBackendInterface` extends it
  (`hasNativeSpatial`, `playSource`, `updateSource`, `setListenerPose`,
  `setSpeedOfSound`, `setPitch`, `setPan`) – `VioAudioBackend` and
  `SimulatedAudioBackend`. Other backends (a game's own) still
  get distance attenuation through `setVolume()`; pitch/pan are dropped and
  pause is emulated by muting (the voice runs on).
- `SimulatedAudioBackend` is the test backend: voices stay alive, `voice($id)`
  shows volume, pitch, pan, direction, paused, spatial, source; `setClipDuration()` +
  `advance($dt)` end one-shots (time × pitch, paused voices stand still);
  `finish($id)`, `failPlays`. `new SimulatedAudioBackend(nativeSpatial: true)`
  plays the native path (`listener()`, `getSpeedOfSound()`, `dopplerPitch($id)`);
  the default is the fallback path.
- php-vio (miniaudio) specifics, handled in `VioAudioBackend`
  (`new VioAudioBackend(false)` forces the fallback): native path – listener
  calls wait until the engine runs (first `vio_audio_load`), 3D voices get
  `spatial/position/velocity/doppler/attenuation/min_distance/max_distance/rolloff`
  at `vio_audio_play` plus `vio_audio_cone`, later changes go through the live
  setters. Fallback path – every sound is spatialised and old php-vio exposes
  neither min/max distance nor the attenuation model, so the native listener
  is **never moved** (`vio_audio_listener` would attenuate every 2D sound by
  its distance to the origin); a 3D voice is put on the unit sphere around the
  origin in listener space – miniaudio's gain is 1 there, only its direction
  panning acts. Both paths: for stereo miniaudio pans onto SIDE_LEFT/RIGHT
  (±1, 0, 0) – 0.5 per channel straight ahead, the far one floored at 0.2
  (measured; up to v0.77 the engine assumed FRONT channels at ±45° and
  under-compensated ahead/behind); `directionCompensation()` lifts the louder
  channel back to the voice's level.
- Measured, not assumed: `tests/Audio/VioSpatialRenderTest.php` starts php-vio's
  offline engine (`vio_audio_init(['device' => false])`, own process) and reads
  levels and pitch from `vio_audio_render()`; it skips without php-vio ≥ 2.36.

## Stem player — layered music against run-time marks

`StemPlayer` plays pre-rendered stems (ids → file paths) that come and go as
the game reaches marks (a cutscene's beats, a fight's phases). The arrangement
is a `StemSchedule` – pure arithmetic, shared by the live player and an offline
mix (`gainAt()`), so a game and its rendered video use one arrangement:

```php
$player = new StemPlayer($audio, AudioChannel::Music, new GainFollower(0.3, 0.6, -8.0), $log);
$player->addStem('calm', $pathOrNull);            // null / failed load or play = silent stem, reported once
$player->preload();
$s = $player->schedule();
$s->start('calm', $t, fadeIn: 1.0, gain: 0.3);    // a stem starts once
$s->crossfade('calm', 'tense', $t, 1.0, gain: 0.3, fadeIn: 1.5);
$s->fadeOut('tense', $t, 2.0);
$s->cut($t);                                      // StemSchedule::CUT_SECONDS (60 ms); only stems started before $t
$player->duck(-8.0); $player->duck(0.0);          // all stems, or duck($db, 'stem') per stem
$player->update($now);                            // every frame, monotonic seconds; steps capped at MAX_STEP
$handoffs = $player->release(2.0);                // list<StemHandoff>: playback, volume, fade, channel
$menuPlayer->adopt($handoffs[0]);                 // the new owner fades it out on its clock
```

- Gain at t = `gain × fade-in × Π fade-outs` – a cut also shortens a running
  fade; once any fade-out reaches 0 the stem stops for good.
- Volumes go through `setPlaybackVolume()`, so channel/Master volume, mute and
  `setChannelDuck()` stack on top. The player's own duck is a `GainFollower`
  on the player's clock (amplitude-linear, separate down/up times) – for code
  that runs where `AudioManager::update()` does not tick yet, or per stem.
  Never duck the same reason in both places.
- `preload()` loads every stem and, on a backend that opens at the first play (php-vio), warms it:
  `AudioManager::warm(...$clipIds)` (no ids = does nothing, so a spread empty list opens nothing;
  `warmAll()` = every loaded clip) calls
  `WarmableAudioBackendInterface::warm()`; `VioAudioBackend` then keeps ready `VioSound` instances that the
  next play consumes (re-loading a clip id drops them; `warm($id, $copies)` for overlapping plays). Before this
  `load()` only noted the path and every play ran `vio_audio_load` inside the frame (2.1-2.4 ms for a 3 MB,
  60 s stereo Vorbis file, 2026-11-23, offline engine, warm disk cache). `loadClip()` keeps its signature.
- `release()` stops silent stems and stops driving the rest; `reset()` starts
  a new run (loaded clips stay). Marks, gains and the composition belong to
  the game.

## Audio DSP — offline signal processing

`PHPolygon\Audio\Dsp` and `PHPolygon\Audio\Codec` are plain-PHP tools for audio a
game renders **ahead of time** (build hooks, prebake scripts): read and write WAV
and FLAC, read any source (`AudioReader`), encode Opus and Vorbis, resample, measure loudness, reshape recorded voices. Nothing
here runs per frame – playback stays with `AudioManager`; only the Opus/Vorbis writers
and `AudioReader`'s compressed path call php-vio (its codecs), everything else is plain PHP. Every class works
on `list<float>` mono (or two lists for stereo) at a sample rate that defaults to
`Pcm::SAMPLE_RATE` (44.1 kHz) and is a parameter everywhere. All of it is
deterministic: same input, same bytes.

| Class | What it is |
|---|---|
| `Dsp\Pcm` | Shared conventions: `SAMPLE_RATE`, `BITS_PER_SAMPLE`, `toInt16()` (rounded, ±32767), `packSample()` (truncated), `lpCoeff()`, `belowNyquist()`, `hz()` (MIDI → Hz), `db()` |
| `Dsp\Fft` | In-place radix-2 FFT with cached twiddles |
| `Dsp\Resampler` | Band-limited Kaiser-sinc `convert()` (rate change) and `stretch()` (length and pitch by a factor) |
| `Dsp\Loudness` | ITU-R BS.1770 integrated loudness (LUFS), stereo and mono |
| `Dsp\Limiter` | Offline look-ahead peak limiter: `new Limiter(ceilingDb, lookaheadMs, releaseMs, sampleRate, truePeak)`, `processMono()` / `processStereo()` / `process(list<list<float>>)` (linked channels), `gains()` for the curve. Linear ramps: a full gain swing takes `lookaheadMs` down (complete when the peak arrives) and `releaseMs` back up. No sample ends above the ceiling; a buffer that never exceeds it comes back bit-identical. `truePeak` adds a 4× Catmull-Rom inter-sample estimate (an approximation, ~0.1 %) |
| `Dsp\GainFollower` | Stateful gain that follows a dB target on a linear (amplitude) ramp with separate down/up speeds: `new GainFollower(downSeconds, upSeconds, swingDb)` – the times are for a full 0 dB ↔ `swingDb` swing, so they are rates; a target change mid-ramp continues from the current gain. `step(dt, ?targetDb)` per frame, `envelope(frames, sampleRate, Closure(t): targetDb, block)` → control gains at every block boundary (value before the step, as live), `expand()` → per sample. `FLOOR_DB` (−80) silences. The one class here that is also meant for per-frame use (pure state, no audio) |
| `Dsp\Biquad` | RBJ cookbook biquad: `lowPass`/`highPass(hz, q)`, `bandPass(hz, q)` (0 dB peak), `notch`, `peaking(hz, db, q)`, `lowShelf`/`highShelf(hz, db, slope)`; stateful `process()` (blocks join bit-identically), `processSample()`, `reset()`, analytic `responseDb(hz)` |
| `Dsp\CombFilter` | Delay-line comb: feedback (with optional damping low-pass in the loop, Freeverb style) or feed-forward; `fromSeconds()`, `feedbackForDecay(delay, rt60)`; `processDelayed()` is the Freeverb comb step |
| `Dsp\AllpassFilter` | True Schroeder all-pass (flat magnitude, energy-preserving) diffuser |
| `Dsp\Reverb` | Freeverb-style: 8 damped combs ∥ → 4 all-passes per channel, stereo spread; `roomSize`, `damping`, `wet`, `dry`, `width`, `preDelaySeconds`; `processMono()`/`processStereo()` with `tailSeconds` of ring-out, fresh state per call |
| `Dsp\Envelope` | ADSR (`ar()` for attack/release) → per-sample gains: `render(gateSeconds)`, `apply(pcm, gate)`; `curve` > 1 bends segments exponentially; a short gate releases from the current level (no jump) |
| `Dsp\BubbleGenerator` | Granular bubbles: Poisson-scattered short sine glissandi (log-uniform start Hz, glide up, exponential decay, click-free edges); density constant or `Closure(t)`; seeded (`Xoshiro256StarStar`), deterministic; `wrap` folds overflowing bubbles to the start for loops; `schedule()` lists the bubbles. Not normalised |
| `Dsp\ImpactSynth` + `ImpactNoise` | One-shot impact: `new ImpactSynth(thumpHz, thumpGain, thumpDecaySeconds, modes, noise, strikes, detune, attackSeconds, seed)`, `render(seconds, sampleRate)`. Decaying sine thump + decaying sine modes (`[Hz, gain, decay]`, decay = time constant) + `ImpactNoise` bursts (gain, decay, delay, attack, optional band-pass / low-pass / high-pass, held below Nyquist at render time); `strikes` (`[start, gain]`) repeats thump and modes (heel, toe); `detune` moves every partial by up to ± that fraction, from the seed, without touching the noise stream, so seeds are variants of one recipe. Starts and ends at exactly 0. Not normalised |
| `Dsp\GrainBurst` | Granular friction noise (crunch, rustle, scrape): `new GrainBurst(minHz, maxHz, minSeconds, maxSeconds, q, minGain, maxGain, decayDb, seed)`, `render(seconds, density, sampleRate)`, density constant or `Closure(t)`. Grain times, band centres, lengths and gains come from `BubbleGenerator::schedule()`; the grain itself is noise through a band-pass of bandwidth centre / q, scaled so its own peak is its gain. One grain is about ten times wider than a sine bubble (4 ms at 3 kHz, q 1: spread 2900 Hz against 270 Hz); dense textures differ less. Starts and ends at exactly 0. Not normalised |
| `Dsp\LoopCrossfade` | Seamless loops: `make(pcm, crossfade, equalPower)` folds the last c samples over the first (loop is n − c long), `makeSeconds()`, `makeStereo()`, `seamRoughness()` (seam step ÷ largest inner step) |
| `Codec\WavReader` | RIFF/WAVE → mono floats at a target rate: 16/24-bit PCM, 32-bit float, any channel count, `WAVE_FORMAT_EXTENSIBLE` |
| `Codec\WavWriter` | 16-bit PCM RIFF header, stereo interleave |
| `Codec\FlacWriter` | Lossless FLAC (fixed predictors, Rice coding, stereo decorrelation), stereo and mono, STREAMINFO MD5; php-vio decodes it |
| `Codec\FlacReader` + `FlacInfo` | Complete RFC 9639 decoder in plain PHP: fixed and variable block sizes, every block size / rate / sample size code, 4–32 bit, 1–8 channels, all stereo modes, CONSTANT / VERBATIM / FIXED / LPC 1–32, wasted bits, Rice/Rice2 incl. escapes, leading ID3v2 skipped; CRC-8/CRC-16 always checked, STREAMINFO MD5 on request (`verifyMd5`). `read()`/`decode()` → mono floats at a target rate with `WavReader`'s arithmetic (FLAC and WAV of the same PCM read identically); `readSamples()`/`decodeSamples()` → exact ints per channel + `FlacInfo`; `readInfo()` reads only the head. Errors name source, frame and byte. ≈ 1.5–2.4 M samples/s without JIT, 3.5–6 M with tracing JIT |
| `Codec\AudioReader` | "Any source" → mono floats at a target rate: sniffs the bytes (`RIFF…WAVE`, `fLaC`, ID3 + `fLaC`), else the extension (`format(path)`); WAV/FLAC in plain PHP, Opus/Vorbis/MP3 through php-vio's `vio_audio_decode()` – `RuntimeException` without it |
| `Codec\OpusWriter` + `OpusSettings` | Ogg Opus through php-vio's libopus (`vio_audio_encode`); input off the encode rate (8/12/16/24/48 kHz) is resampled with `Resampler` first – slow for long material, so render at the encode rate. Sample-exact length (pre-skip, end trim), decodes at 48 kHz |
| `Codec\VorbisWriter` + `VorbisSettings` | Ogg Vorbis through php-vio's libvorbis: quality −0.1…1.0 (0.5 = `oggenc -q5`) or ABR, any rate, gapless |
| `Codec\AudioFormats` | What this process decodes/encodes (`detect()`: php-vio's `vio_audio_formats()`, else WAV/FLAC/MP3 decode + WAV/FLAC encode), `choose(preferred, player)` → first format encodable here and decodable by the player, else FLAC; `resolve(path)` → the smallest decodable sibling (`line.opus` before `line.flac`); `extension()`/`forPath()` |
| `Codec\AudioEncoder` | Preference list + settings → picks via `choose()` and writes Opus/Vorbis/FLAC/WAV; `extension()`, `isFallback()`, `fingerprint()` for cache keys |
| `Dsp\Voice\PitchDetector` / `PitchTrack` | YIN f0 tracker, ≈ 10 ms hop, voiced/unvoiced per frame |
| `Dsp\Voice\VoiceShaper` | TD-PSOLA pitch + resample formant shift + WSOLA tempo, RBJ tilt shelves, envelope-following breath noise |
| `Dsp\Voice\VoiceReference` / `VoiceMatcher` | A voice's measurable fingerprint (f0 stats, LPC formants, 1/6-octave LTAS; JSON round trip) and the matcher that steers a recording toward it (pitch, range, formants, 13-band EQ) |
| `Dsp\Voice\Crusher` | Sample-and-hold, bit reduction and faded dropouts ("broken machine") |
| `Dsp\Voice\Vocoder` + `VocoderCarrier` | Channel vocoder; the carrier is pluggable (`SawChordCarrier` default) so a game can let speech play its own synthesiser |
| `Dsp\Voice\VoiceProfile` | Value object: pitch, formant, tempo, tilt, breath, vocoder, crush; `withOverrides()`, `fingerprint()` |
| `Dsp\Voice\TailBreathTrimmer` + `TailAnalysis` / `TailEvent` | Cuts the breath a speech synthesiser leaves behind the last word: `trim()` (nothing to cut = the same array, else the kept start with a 12 ms fade), `analyse()` for the measurements. Finds the last voiced speech, splits what follows at quiet gaps and cuts before the earliest breath; sounds attached to the voice stay. Levels relative to the speech level, times in ms, deterministic. Unsure = no cut: a loud or dark or suddenly starting sound behind the voice may be a devoiced last syllable or the s of ts/ks. Measured 2026-11-01 on 21,510 synthesised lines in 30 languages: 2,476 cut (15 % of one synthesiser's lines, none of two others), median 577 ms, longest 2.6 s; a breath with no gap to the voice stays |
| `Dsp\Voice\VoiceChain` | trim the tail breath → match → shape → crush → vocode → −16 LUFS (peak ≤ −1 dBFS); `render(..., trimTailBreath: false)` keeps the tail, `render(..., tailCutSeconds: s)` cuts there instead of searching (`TailBreathTrimmer::cutAt()`, same fade; a position checked per line outside the engine, e.g. against a transcription; the prebake's cache key must then hold it too) |

Compressed formats (Opus/Vorbis):
- php-vio decodes and encodes them from the release that has `vio_audio_formats()`; `AudioFormats::detect()` is the feature test. Older php-vio: WAV/FLAC/MP3 only.
- A build step picks with `new AudioEncoder(preferred, settings)`; when the process cannot encode the codec, or the `player` formats it is given cannot decode it, it writes FLAC. A hook that runs on the shipped runtime needs no `player`.
- `VioAudioBackend::load()` resolves the path through `AudioFormats::resolve()`, so a game may ship `x.opus` next to an `x.flac` fallback and keep asking for either name.
- Recommended starting points (a game's choice, not engine presets): speech Opus 24 kHz mono 24–48 kbit/s `voip`; music Vorbis q0.5 or Opus 48 kHz 96–128 kbit/s. Both loop gaplessly.
- Ogg files and `phar://` paths are decoded from memory by php-vio, so compressed audio also plays from inside the PHAR.

Rules:
- **Presets belong to the game.** The engine ships the parameter object, not named
  voices; a game keeps its own factory of profiles.
- **Cache keys:** `VoiceChain::CHAIN_VERSION` is bumped whenever the chain's output
  for the same input, profile and carrier changes; `VoiceProfile::fingerprint()`
  hashes the fields in declared order, so fields are never reordered. A game that
  prebakes audio also hashes everything else that shapes the sound (its carrier,
  the engine version or the DSP sources).
- **Output stability is a contract.** A refactor here must leave rendered samples
  bit-identical (or bump `CHAIN_VERSION`); tests pin behaviour, not bytes, so compare
  renders before and after.

### Footsteps – the generic pieces

A game gets surface-dependent steps from four independent parts and keeps everything
about its own world: recipes (`ImpactSynth` / `GrainBurst` parameters, usually with a filter
or `Reverb` behind them), which material sounds like what, clip ids, levels. Render the
clips ahead of time like any other sound.

- **Which surface:** `GroundProbe::under()` (see "Physics queries"), mapped by the game. Keep
  the last known surface for a moment: `isGrounded` can drop for single ticks. On a
  heightmap it alternates every tick at rest (only sinking below the surface grounds there).
- **When:** `Audio\StepCadence`, one per character, fed once a frame:
  `update(dt, speed, grounded, verticalVelocity, enabled): ?StepEvent`. Interval
  `referenceInterval * (referenceSpeed / v) ^ exponent`, clamped to `minInterval..maxInterval`,
  v smoothed over `smoothingSeconds`. Below `minSpeed` for `stopGraceSeconds` it stands, the
  next start steps after 1 − `startPhase` of an interval; slow frames inside the grace keep the
  rhythm but fire nothing. `speed` from a frame's position change is only exact while the
  position changes every frame: with physics slower than the render loop the frames read 0 and
  a whole tick. The rhythm survives that (tests at 60/144/240 fps), but a single-frame spike
  above `teleportSpeed` is a teleport, so divide by the time since the position last changed.
  Gaps in `grounded` shorter than `minAirSeconds` keep the
  rhythm running, a step due in the gap fires on the next grounded frame; a longer flight
  holds it. A landing needs `minAirSeconds` and `minFallSpeed`, strength reaches 1 at
  `fullFallSpeed`, and the next step waits `landingHoldoff` of an interval. Landings arm on a
  grounded frame (a spawn drop is silent). `speed > teleportSpeed` or `enabled: false`
  (swimming, riding, flying, scripted) resets everything silently. `StepEvent`: `kind`
  (`StepEventKind::Step | Landing`), `side` (alternating ±1, 0 for a landing; use it for the
  pan), `speed` (smoothed), `strength`. It plays nothing; dust or a camera bob can use it too.
- **Which variant:** `Audio\VariantBag(variants, seed, pitchJitter, gainJitterDb)`, `next():
  VariantPick(id, pitch, gain)`. Never the same variant twice in a row, jitter on every play,
  also with one variant; the same seed gives the same sequence. Pitch and pan only sound on a
  `SpatialAudioBackendInterface` backend.
- **Play:** `playWith($pick->id, AudioChannel::SFX, new PlaybackOptions($volume * $pick->gain,
  pitch: $tempoPitch * $pick->pitch, pan: $event->side * $width))`.

### Speech synthesis — spoken lines from the translation files

`PHPolygon\Audio\Speech` generates voice lines offline: every key of the
`{locale}.json` translation files that matches build.json `speech.keys` is spoken
in each locale with a cloned voice and written as `{output}/{locale}/{key}.flac`
(44.1 kHz mono, `VoiceChain`, −16 LUFS). The generated files are local build
inputs, not Git content: list `output` in `.gitignore` and in `resources.external`.
Three models: **Chatterbox Multilingual 0.1.7** (default), **VoxCPM2** (voxcpm 2.0.3,
`speech.synthesizer: "voxcpm"`, also Voice Design – a voice from a description) and
**MOSS-TTS v1.5** (`speech.synthesizer: "moss"`, 8B, cloning only – among others cs, hu, ro).

```json
"speech": {
  "keys": ["dialog.*"],
  "voices": {
    "narrator": { "reference": "resources/voice-ref/narrator.wav" },
    "guide": { "reference": null, "profile": { "pitch": 0.8 } },
    "robot": { "reference": "resources/voice-ref/robot.wav", "keys": ["dialog.robot.*"], "seed": 7, "profile": { "crush": 0.2 },
               "params": { "temperature": 0.6, "cfmSteps": 16, "referenceStart": 2.5, "referenceLength": 8 } }
  },
  "build": "generate", "runner": "auto", "gpu": false,
  "workers": ["cuda", "cuda", "cpu", "ssh://me@mac.local?device=mps"], "device": "auto", "cpuThreads": null,
  "remoteRetries": 5, "synthesizer": "chatterbox",
  "text": { "flatten": true, "close": true, "replacements": { "*": { "&": "and" }, "en": { "AI": "A-I" } } },
  "lines": { "de": { "dialog.robot.beep": { "seed": 11, "params": { "temperature": 0.5, "cfmSteps": null } } } }
}
```

```bash
vendor/bin/phpolygon speech:setup [--synth=voxcpm|moss]  # Python env in ~/.phpolygon/speech/{chatterbox|voxcpm|moss}-{version} (uv or Python 3.10–3.12)
vendor/bin/phpolygon speech:setup [--synth=voxcpm|moss] --docker [--gpu] # or the Docker image phpolygon-speech:{name}-{version}[-cuda]
vendor/bin/phpolygon speech:setup [--synth=voxcpm|moss] --remote=ssh://me@mac.local  # environment on a worker host (uv over SSH)
vendor/bin/phpolygon speech:status                 # per locale: current / missing / stale / unsupported / unspeakable
vendor/bin/phpolygon speech:sync [--locale=de,en] [--key=dialog.*] [--check]
vendor/bin/phpolygon speech:design --lang=th --description="warm female voice, about 30, calm, clear" \
    --text="<two or three sentences in the language>" --out=voice-ref/th-female.wav [--seed=7] [--takes=4] \
    [--cfg=2.0] [--steps=10] [--docker|--native] [--gpu] [--workers=ssh://…] [--compile]   # VoxCPM2 Voice Design
```

| Class | What it is |
|---|---|
| `SpeechConfig` / `SpeechVoice` | build.json `speech`; the first voice whose `keys` match speaks a line, else a voice without `keys`. `reference` null or absent = the synthesizer's built-in voice (Chatterbox ships exactly one, `conds.pt`); voices on it differ only by seed, exaggeration, cfg weight, the sampling/decoder `params` and `profile`. `synthesizer` (chatterbox \| voxcpm \| moss) picks the model and the table the voices' `params` are checked against; VoxCPM2 and MOSS-TTS voices take no `exaggeration`/`cfgWeight`; VoxCPM2 needs a `reference` or `params.description`, MOSS-TTS a `reference` (neither has a built-in voice) |
| `SynthesizerParams` | base of the per-model parameter tables: `FIELDS` is the one table of types (float, int, bool, string), defaults, ranges, groups and worker keys – validation, build.json parsing (`fromArray()`) and `schema()` read it. Every field null = the model's default. `toWorker()` = the set fields in snake_case |
| `SpeechParams` | Chatterbox's fine controls (`speech.voices.<v>.params`, camelCase; unknown keys, wrong types and values out of range are errors) |
| `VoxCpmParams` | VoxCPM2's fine controls (table below) |
| `SpeechSynthesizers` | name → class (`class()`), → params table (`paramsClass()`); `fromConfig()` = the synthesizer of build.json `speech` |
| `PythonSynthesizer` | what both models share: runners (native env, Docker, SSH host), `workerPlan()`, the job encoding (inline references for remote hosts), `setup()` / `setupRemote()` / `buildCommand()` (one `tools/speech/Dockerfile`, worker and requirements as build args), `fromOptions()` / `fromConfig()` with the env overrides, `workerPath()` (Docker: separators, `.`/`..`, realpath of the existing part; paths with a drive letter compare without case). A model adds `name()`, `version()`, `language()`, its job fields and RAM budget. Python side: every worker imports `tools/speech/speech_worker.py` (protocol, inline references, OOM exit 75, recycling) |
| `SpeechSync` | `plan()` compares every line with `speech.lock.json`, `sync()` generates missing/stale lines and saves the manifest after each one (an interrupted run keeps its progress) |
| `SpeechSynthesizerInterface` | `id()` (part of the cache key), `language()` (locale → model language or null), `synthesize()` reporting each job as it finishes |
| `ChatterboxSynthesizer` | Chatterbox Multilingual 0.1.7 (MIT) via `tools/speech/chatterbox_worker.py` (a job without reference restores the built-in voice). `fromOptions($root, $runner, $gpu, $workers, $device, $cpuThreads, $freeMemory, $remoteRetries)` serves tools without build.json `speech`, with the same env overrides as `fromConfig()`. Native env or Docker (`phpolygon-speech:chatterbox-*`, models in volume `phpolygon-speech-models`, `--gpus all` with `gpu`; the CUDA image when `gpu` or a worker is on `cuda`). `workerPlan()` = the workers a run starts (device, CPU threads, remote). `parameterSchema()` = every parameter for editor UIs. 23 of the 31 Steam languages; not bg, cs, hu, id, ro, th, uk, vi. zh-TW/zh-HK/zh-Hant map to `zh`: the model reads traditional characters as Mandarin (Whisper check: 9 of 10 zh-TW lines right, the misses the same kind as in zh-CN) |
| `VoxCpmSynthesizer` | VoxCPM2 (OpenBMB, voxcpm 2.0.3, checkpoint `openbmb/VoxCPM2` pinned to a revision, 48 kHz) via `tools/speech/voxcpm_worker.py`; same runners, workers and remotes. Clones from a reference WAV (with `referenceText` = its transcript: "ultimate" cloning, closest timbre) or speaks a described voice (`description`). No language id – the model reads it from the text; `language()` gates the locales. `design()` = Voice Design (below). Env: `PHPOLYGON_SPEECH_DTYPE` (auto \| bfloat16 \| float16 \| float32; part of `id()`), `PHPOLYGON_SPEECH_COMPILE=0` (no torch.compile). Docker image `phpolygon-speech:voxcpm-2.0.3[-cuda]` (adds gcc for triton) |
| `VoiceDesign` | description, text, locale, optional `VoxCpmParams` of one designed voice; `takePath()` names the takes |
| `MossTtsSynthesizer` / `MossParams` | MOSS-TTS v1.5 (OpenMOSS; 8B `MossTTSDelay` on Qwen3 + the 1.6B MOSS-Audio-Tokenizer, 24 kHz mono) via `tools/speech/moss_worker.py`; same runners, workers and remotes. Checkpoints `OpenMOSS-Team/MOSS-TTS-v1.5` and `OpenMOSS-Team/MOSS-Audio-Tokenizer` at pinned revisions with their own model code (`trust_remote_code`) under transformers 5.0.0 (`TRANSFORMERS_VERSION`; `--require 1.5.0` checks the worker version and transformers). Clones from a reference WAV (no built-in voice: build.json refuses a voice without `reference`); `referenceText` = its transcript: the reference also opens the answer (continuation, closest timbre). Language tag per line from `language()` (the 31 of the model card). Env: `PHPOLYGON_SPEECH_DTYPE` (auto \| bfloat16 \| float16 \| float32), `PHPOLYGON_SPEECH_QUANT` (auto \| none \| nf4 \| int8, bitsandbytes, CUDA only) – both part of `id()` – and `PHPOLYGON_SPEECH_CODEC_DEVICE` (auto \| model \| cpu; not in `id()`). Table and measurements below |
| `SpeechWorkerPool` | N worker processes at once, one job in flight each, from a shared queue: a worker keeps its reference voice while the queue has more of it (prepare_conditionals is expensive), else takes the largest reference nobody is on; near the end a worker is left idle when the others, at their measured pace, finish the queue first (a CPU worker never holds the tail). stdout of all workers via `stream_select`, `$onResult` per finished job, stderr line-wise as `[wN]` / `[wN user@host]`. A `requeue` worker (remote) that ends while lines are queued is started again after `BACKOFF` (5, 15, 45, then 120 s), up to `$remoteRetries` times in a row without a finished line, without blocking the others; `run(…, $onRestart)` tells the caller (worker index) |
| `SpeechRemote` | a worker host `ssh://user@host[:port][?device=mps&python=/path&workers=2]`: `ssh -o BatchMode=yes -o ServerAliveInterval=15 -o ServerAliveCountMax=8` (a network gap up to ~2 min keeps the connection) runs the engine's own worker script and `speech_worker.py` (zlib + base64 in the command – a Windows command line ends at 32 767 characters – so host and engine never differ) in `~/.phpolygon/speech/{name}-{version}` with `--inline --require {version}` and `PYTORCH_ENABLE_MPS_FALLBACK=1` |
| `SpeechText` | build.json `speech.text` and voice `replacements`: what the model reads (`prepare()`), see "Text rules and line overrides" |
| `SpeechFiles` | `path()` / `find()` – the game locates a line the way the generator wrote it |

- **Voice parameters** (`ChatterboxSynthesizer::parameterSchema()` / `SpeechParams::schema()`: `{name, type float|int|bool, default, min, max, step, group, description}`):

  | Group | Parameter (build.json → worker job) | Default | Range |
  |---|---|---|---|
  | voice | `seed` (on the voice) | 0 | 0 – 4294967295 |
  | voice | `exaggeration` (on the voice) | 0.5 | 0 – 2 |
  | voice | `cfgWeight` (on the voice) → `cfg_weight` | 0.5 | 0 – 1 |
  | sampling | `temperature` | 0.8 | 0.05 – 2 |
  | sampling | `topP` → `top_p` | 1.0 | 0.01 – 1 |
  | sampling | `minP` → `min_p` | 0.05 | 0 – 1 |
  | sampling | `repetitionPenalty` → `repetition_penalty` | 2.0 | 1 – 3 |
  | sampling | `maxNewTokens` → `max_new_tokens` (25 tokens/s; longer lines are cut) | 1000 | 1 – 4096 |
  | decoder | `cfmSteps` → `cfm_steps` (S3Gen flow-matching steps) | 10 | 1 – 50 |
  | reference | `referenceStart` / `referenceLength` → `reference_start` / `reference_length` (excerpt of the WAV in seconds, cut before conditioning; the speaker embedding hears all of it) | 0 / whole file | 0 – 3600 / 0.5 – 3600 |
  | reference | `promptSeconds` → `prompt_seconds` (T3 speech prompt, `ENC_COND_LEN`; capped at 150 tokens = 6 s) | 6 | 0.5 – 6 |
  | reference | `voiceSeconds` → `voice_seconds` (S3Gen timbre reference, `DEC_COND_LEN`; trained on ≤ 10 s) | 10 | 0.5 – 10 |
  | output | `watermark` | true | bool |

  The reference group needs a `reference` WAV (an error on the built-in voice). Only set fields go into the job line (local and inline/remote alike). **No `speed`:** Chatterbox 0.1.7 has no speaking-rate control (an unimplemented TODO in the model) – use `profile.tempo`. The worker re-implements `ChatterboxMultilingualTTS.generate` of 0.1.7 step by step to reach the hidden knobs (`max_new_tokens` is hard-coded there, `n_cfm_timesteps` is not passed, the watermark is always applied); with no field set the output is bit-identical to `model.generate()` (same seed, verified on CPU). It is pinned to 0.1.7: on another installed version a job that sets one of these fields fails with a clear message, jobs without them run through `model.generate()`. Reference excerpt and windows are part of the worker's conditioning cache key; exaggeration is applied per job onto the cached conditionals, as the model itself does.
- **VoxCPM2 parameters** (`VoxCpmSynthesizer::parameterSchema()` / `VoxCpmParams::schema()`, same shape; type also `string`):

  | Group | Parameter (build.json → worker job) | Default | Range |
  |---|---|---|---|
  | voice | `seed` (on the voice) | 0 | 0 – 4294967295 |
  | voice | `description` (Voice Design / style instruction, "(description)text" for the model) | – | string |
  | sampling | `cfgValue` → `cfg_value` (guidance of the diffusion head) | 2.0 | 0.5 – 10 |
  | decoder | `inferenceTimesteps` → `inference_timesteps` | 10 | 1 – 100 |
  | sampling | `maxLen` / `minLen` → `max_len` / `min_len` (audio tokens, 6.25 per second) | 4096 / 2 | 1 – 8192 / 0 – 4096 |
  | sampling | `retryBadcase`, `retryBadcaseMaxTimes`, `retryBadcaseRatioThreshold` (retry a run-on take) | true, 3, 6.0 | bool, 1 – 20, 1 – 50 |
  | sampling | `normalize` (the model's normaliser for numbers etc.; Chinese and English) | false | bool |
  | reference | `referenceText` → `reference_text` (exact transcript of the reference or its excerpt) | – | string |
  | reference | `referenceStart` / `referenceLength` (excerpt in seconds) | 0 / whole file | 0 – 3600 / 0.5 – 3600 |
  | output | `trimSilence` → `trim_silence` (cut leading/trailing silence; Voice Design sets it) | false | bool |

  The worker calls the model's own generation with a cached prompt per voice (`build_prompt_cache` + `_generate_with_prompt_cache` of voxcpm 2.0.3; `--require` pins it). Output is 48 kHz 16-bit PCM; `SpeechSync` resamples to 44.1 kHz like every line. No `speed` (a description like "speaking slowly" steers it, `profile.tempo` changes it afterwards). No watermark: voxcpm embeds none (there is no Perth equivalent) and the worker adds none – disclose AI voices yourself (Steam's content survey asks).
- **VoxCPM2 dtype:** the checkpoint is bfloat16; the worker picks bfloat16 from compute capability 8.0 (Ampere) on, **float16 below** (Turing/Volta have no native bfloat16 – measured clean on an RTX 2080, Whisper CER 0–2 %), float32 on CPU and MPS (voxcpm's own MPS rule: lower precision glitches there). torch.compile (CUDA with triton, i.e. Linux/Docker – the image ships gcc for it; it falls back to eager when compiling fails) costs ~2.5 min warm-up per worker start and saves ~35–50 % per line: on for `speech:sync` (long runs), off for `speech:design` unless `--compile`.
- **VoxCPM2 measured** (RTX 2080 8 GB, Docker WSL2, float16): model load ~30 s; eager ~6 GB VRAM, Thai line of 10 s audio 18–24 s, English 7 s audio 12 s, a cloned 5–6 s line 9–12 s; torch.compile ~7 GB VRAM, Thai 12 s, English 8 s. One CUDA worker per 8 GB card (no room for a second, nor for a Chatterbox worker beside it). The model alone holds ~62 % of an 8 GB card, so recycling uses RECYCLE_AT or the loaded share + 20 %, whichever is higher.
- **VoxCPM2 languages:** the 30 of the model card (ar da de el en es fi fr he hi id it ja km ko lo ms my nl no pl pt ru sv sw th tl tr vi zh) plus `UNLISTED_LANGUAGES` = uk (Whisper CER ~2–3 %, a Russian-leaning "и"). Measured and refused: cs (CER 14 %, Polish-sounding), ro (19 %), bg (20 %), hu (the take ran on). zh = simplified script only (zh-TW not measured yet). Of the 31 Steam languages: all but bg, cs, hu, ro, zh-TW – every Chatterbox language is covered too, so Voice Design works for those as well.
- **MOSS-TTS parameters** (`MossTtsSynthesizer::parameterSchema()` / `MossParams::schema()`, same shape; defaults = the model's `generate()` and demo app):

  | Group | Parameter (build.json → worker job) | Default | Range |
  |---|---|---|---|
  | voice | `seed` (on the voice) | 0 | 0 – 4294967295 |
  | sampling | `audioTemperature` / `audioTopP` / `audioTopK` → `audio_temperature` / `audio_top_p` / `audio_top_k` | 1.7 / 0.8 / 25 | 0.1 – 3 / 0.1 – 1 / 1 – 200 |
  | sampling | `audioRepetitionPenalty` → `audio_repetition_penalty` | 1.0 | 0.8 – 2 |
  | sampling | `textTemperature` / `textTopP` / `textTopK` (text channel: where the audio starts and ends; temperature 0 = greedy) | 1.5 / 1.0 / 50 | 0 – 3 / 0.1 – 1 / 1 – 200 |
  | sampling | `maxNewTokens` → `max_new_tokens` (audio frames, 12.5 per second; a run-on take stops here) | 4096 | 64 – 8192 |
  | sampling | `durationTokens` → `duration_tokens` (duration control: expected length in frames; not with `referenceText`) | – | 1 – 8192 |
  | reference | `referenceText` → `reference_text` (exact transcript: the reference also opens the answer, the line continues it – "Continuation + Clone" of the model) | – | string |
  | reference | `referenceStart` / `referenceLength` (excerpt in seconds, cut before encoding) | 0 / whole file | 0 – 3600 / 0.5 – 3600 |
  | output | `trimSilence` → `trim_silence` | false | bool |

  The worker builds the model's own chat messages (`build_user_message(text, reference, language, tokens)`, with `referenceText` also `build_assistant_message` in continuation mode) and calls its `generate()`; the reference is encoded once per voice (codes cached while lines of the same voice follow). WAVs are read with soundfile (no ffmpeg/torchcodec needed). Pauses: `[pause 1.5s]` in the text. No speaking-rate control (`profile.tempo`). Output 24 kHz 16-bit PCM; `SpeechSync` resamples to 44.1 kHz. No watermark. The model code ships with the checkpoint (`trust_remote_code`): the worker loads the processor before the model, because transformers 5.0.0 walks every relative import in the module directory when it loads the model and the text normaliser only comes with the processor (otherwise a fresh cache fails with `FileNotFoundError … tts_robust_normalizer_single_script.py`).
- **MOSS-TTS memory and devices:** 8B in 16 bit is ~16.4 GB of weights plus the audio tokenizer (float32, ~7.1 GB). dtype auto = bfloat16 on Ampere+ and MPS, float16 below Ampere, float32 on CPU (~42 GB RAM). On CUDA cards under 20 GB `quant` auto = nf4 (bitsandbytes 4-bit backbone; the 33 output heads and the audio embeddings stay 16 bit, ~6.8 GB) and the tokenizer moves to the CPU when the card has no room left for it (`codecDevice` auto). bitsandbytes has no Metal build: MPS runs unquantised.
- **MOSS-TTS measured** (Mac M5, 32 GB, MPS, bfloat16, worker over SSH): model load ~37 s with warm weights (~100 s cold); the model and tokenizer hold ~24 GB (90 % of `recommended_max_memory`, so recycling sits at 110 %: one worker per 32 GB Mac, nothing else large beside it); a cloned line of 5–7 s audio takes 19–25 s (~3.5 s per second of audio). The same seed gave the same length on a second run. RTX 2080 8 GB (nf4, tokenizer on the CPU) not measured yet.
- **MOSS-TTS languages:** the 31 of the model card (ar cs da de el en es fa fi fr he hi hu it ja ko mk ms nl pl pt ro ru sv sw th tl tr vi yue zh); the worker sends the tag by name ("Czech"). zh = simplified script only. Whisper check (large-v3-turbo, cloned from a neutral synthetic female voice, two sentences each, CER after lower-casing and stripping punctuation): cs 0 %, hu 0 %, ro 0.6 %. bg (not on the card, sent without tag) is refused: 0.7 % on the first two sentences, but 7.8 % on four more with Russian forms ("воведи", "сообщението") and a garbled time of day – overall ~5 %. With `referenceText` from a reference in another language (Indonesian transcript) the lines got worse (cs 2.4 %, hu 2.8 %, ro 1.9 %): use the transcript only for a reference in the line's own language. Of the 31 Steam languages MOSS speaks all but bg, id, no, uk, zh-TW; together with VoxCPM2 every Steam language except bg and zh-TW has a model.
- **Voice Design** (`VoxCpmSynthesizer::design(VoiceDesign, $out, $seeds, $onTake)`, `speech:design`): speaks the text once per seed with the described voice, trims leading/trailing silence and writes a 48 kHz WAV – `$out` for one seed, `name-s{seed}.wav` for several (`--takes=K` = seeds N … N+K−1, pick the best). The result is a **reference to clone** (VoxCPM2 or Chatterbox): a description alone gives a slightly different voice on every line, a reference keeps it. Aim for 10–15 s (`VoiceDesign::MIN_SECONDS`/`MAX_SECONDS`, the CLI warns outside): about 25–40 words, Thai/CJK 60–90 characters, natural varied sentences; with Thai, mind the gendered particles (ค่ะ / ครับ). Describe the voice in English: gender, age, timbre, pace, mood ("calm male voice, about 40 years old, warm, clear"). **Reproducible:** the same description, text, seed, params, model version (pinned package and checkpoint revision), device and dtype give the same voice (measured: identical length, correlation 1.0000, differences at rounding level); keep these next to the WAV. The takes are generated in a scratch directory inside the project (Docker sees only the project) and moved to `$out`.
- **Text rules and line overrides** (off unless configured):
  - `speech.text.flatten` flattens typography (quotes and brackets go, dashes become commas, `…` becomes `...`); `close` ends every line with `.` (`。` for zh/ja) unless it already ends a sentence, after dropping trailing `,;:-`. Either one also collapses whitespace.
  - `replacements` (`speech.text.replacements` and `speech.voices.<v>.replacements`, by locale, synthesizer language or `*`; the voice's win): a key starting with a letter or digit matches at a word start, one ending in a capital or digit only up to a word end, Han/kana/Hangul bound words, symbol keys match anywhere; values are literal, rules apply in the order written (longer first).
  - `speech.lines.<locale>.<key>`: `seed`, `exaggeration`, `cfgWeight`, `params` merged over the voice's (null drops one), validated like a voice for the chosen synthesizer. A key that is not spoken or has no voice is an error.
  - `SpeechLine::$spokenText` is what the model is given, `SpeechLine::$voice` the voice with the override. There are no inline tags (pauses, emotions) in the text rules.
- **Cache key** = `SpeechSync::VERSION`, `VoiceChain::CHAIN_VERSION`, synthesizer id, language, spoken text (not the rules: a new rule makes only the lines it changes stale), reference WAV hash (`builtin` for the built-in voice), seed, exaggeration, cfg weight, profile fingerprint, and the set `params` – only when one is set, so voices without params keep their cached lines. Bump `VERSION` when the written files change for the same synthesizer output.
- **Not spoken:** texts with `:placeholders` or plural forms (`a|b`) – only known at runtime –, texts that the `speech.text` rules leave empty, and locales the synthesizer cannot speak. `speech:status` lists them; they never fail a build.
- **Build:** `phpolygon build` runs the sync before the targets: `build: generate` (default) generates what is missing, `check` fails on missing/stale lines, `off` skips. `PHPOLYGON_SPEECH=generate|check|off` overrides; `PHPOLYGON_SPEECH_RUNNER`, `PHPOLYGON_SPEECH_GPU`, `PHPOLYGON_SPEECH_PYTHON`, `PHPOLYGON_SPEECH_WORKERS` (`2` or `cuda,cuda,cpu,ssh://…`), `PHPOLYGON_SPEECH_DEVICE` (auto|cuda|cpu|mps), `PHPOLYGON_SPEECH_CPU_THREADS`, `PHPOLYGON_SPEECH_REMOTE_RETRIES` override the runner. Inside the cross-build container (no Python, no Docker) generate on the host first; the bind-mounted files then pass.
- The worker is a batch process, not a server: `--jobs -` (what the engine uses) reads one JSON job per line from stdin and answers each with one JSON result line until EOF; `--jobs FILE` still runs a whole JSONL file. `--device auto|cuda|cpu|mps` (the native runner passes it too), `--threads N` for CPU workers. Off CUDA every `torch.load` maps to the CPU, so `--device cpu` works without a visible GPU. Seeds are fixed, but CPU, MPS and CUDA still sound slightly different.
- **Parallel workers** (`workers`): Chatterbox generates token by token with batch 1, so one instance leaves a GPU mostly idle; several processes, each with its own model, fill it. An int = that many on `device` (`auto` with `gpu` = cuda), a list = one device per worker. Budget: Chatterbox ~3.3 GiB VRAM per CUDA worker (not checked – an 8 GiB card fits two), VoxCPM2 ~6–7 GiB (one per 8 GiB card), MOSS-TTS ~24 GB unquantised (one per 32 GB Mac); system RAM per CPU / GPU worker `cpuWorkerRam()` / `gpuWorkerRam()` (Chatterbox ~4.5 / ~2 GB, VoxCPM2 ~10 / ~3 GB, MOSS-TTS ~42 / ~14 GB) – checked before the start, workers are dropped (CPU first, at least one stays) with a warning when the free RAM is short. `cpuThreads` null = CPU workers share half the logical cores next to GPU workers (those need CPU for their step loop), all cores without them; one worker alone keeps torch's default. No more workers start than there are lines.
- **Docker with workers:** one container per worker (`docker run -i --rm`, own stdin, device and exit code; `--gpus all` except for `cpu` workers) – simpler and as correct as one container with several processes; every container loads its own model. The container sees only the project (`/work`): job paths are normalised first (`\` → `/`, `.`/`..`, realpath of the existing part; a path with a drive letter compares without case, so `D:\Game\…` and `d:/game/…` are the same), anything outside the project is an error.
- **The tail of a run:** an idle worker skips the next line when the *busy* workers, at their measured pace, finish the queue before it would finish one line (a slow CPU worker never holds the last line). Only busy workers count – counting idle ones let every idle worker wait for the others and the run never ended (seen with three equal workers and one line left).
- **Remote workers** (`ssh://…` in `workers`): SSH must log in without a prompt (key/agent). Reference WAVs travel inline (base64, once per reference and worker, cached on the host by SHA-1 in its temp dir), generated WAVs come back base64 in the result line and are written to the job's path – the rest of the pipeline sees no difference. A remote worker that drops (network, SSH end) puts its line back into the queue for the others (once per line, while another worker can take it) and, while lines are queued, reconnects: new SSH connection, the model loads anew, references go inline again. Backoff 5, 15, 45, then 120 s per attempt (the others work on meanwhile; a pending reconnect is dropped when the queue empties), at most `remoteRetries` (build.json, default 5, env `PHPOLYGON_SPEECH_REMOTE_RETRIES`; 0 = no reconnect) attempts in a row without a finished line – a finished line resets the count; exit 127 (no environment on the host) is not retried. Log: `speech: worker w2 user@host lost (exit 255) – reconnecting in 5 s (attempt 1/5)`, `… reconnected`, `… gave up after 5 attempts`. A local worker that dies fails its line (it may be the line that killed it) and is not restarted (a crash there is a bug, not a network gap). **Out of device memory** is the exception: the worker frees its cache and retries the line once, then exits with code 75 (`SpeechWorkerPool::EXIT_OUT_OF_MEMORY`) without reporting it; it also recycles itself between lines once more than 60 % of the device memory is in tensors (`RECYCLE_AT`; MPS crept to 28 GB over ~500 lines) – or, when the loaded model alone holds more, its share + 20 % (`RECYCLE_HEADROOM`; logged at start: `model holds 62% of cuda memory, recycling above 82%`). Exit 75 restarts any worker, local or remote, like a dropped remote one (backoff, `remoteRetries`), and its line goes back to the queue – before, a worker out of MPS memory failed every line it took and drained the queue. Remote errors carry `user@host`. `speech:setup [--synth=voxcpm] --remote=ssh://user@host` installs the environment on the host (uv, else Python 3.10–3.12; PyPI torch = MPS on macOS, CUDA on Linux) and prints the versions; safe to repeat.
- Chatterbox embeds an inaudible Perth watermark in every file (`params.watermark: false` skips it – only where your own licence and AI-disclosure policy allow it). VoxCPM2 and MOSS-TTS output carries no watermark. Steam's content survey asks about AI-generated content.
- **Licences:** Chatterbox Multilingual – MIT (Resemble AI). VoxCPM2 – code and weights Apache-2.0 (OpenBMB, commercial use allowed); its training data is not disclosed, so the provenance of what the model learned cannot be checked – clear that with the project owner before shipping its output. MOSS-TTS v1.5 and MOSS-Audio-Tokenizer – code and weights Apache-2.0 (OpenMOSS); the training data is not disclosed either, the same caveat applies. Voices from Voice Design are synthetic; describe them in neutral terms (gender, age, timbre), never as an imitation of a real person.

---

## Frame-budgeted background work (`FrameBudgetRunner` + `FrameBudgetSystem`)

For expensive work that can be prepared ahead during play (not start-up work, see Warm-up tasks):
`Runtime\FrameBudgetRunner(budgetNs = 3_000_000, ?resume, ?clock)` drives a plain `Fiber` that suspends itself at
checkpoints anywhere in its call stack; the job needs no engine type. `sync($signature, $factory)` restarts on a
changed signature (`!==`; an array compares its objects by identity) and runs nothing in that call; `advance()`
runs at least one slice and until the budget is spent (the last may overrun); `stop()` / `pending()`. Checkpoints
that only suspend while their driver says so need the `resume` closure, else the whole job runs in one slice.
Abandoning drops the fiber (its `finally` blocks run; they must not suspend). A job exception drops the job and
propagates; the same signature is not retried. `System\FrameBudgetSystem($signature, $job, $runner, $perTick)`
runs it in `render()` (once per rendered frame) or, with `perTick`, in `update()` (once per fixed tick, so several
budgets in a slow frame); it stops on removal and `World::clear()`.

**Fixed scatter values and instance batches.** `Math\KeyedRandom::int($key, $below)` / `between($key, $from, $to)`
(xxh64 of the key, stable across runs, never a game's RNG). `Rendering\InstanceBatcher::add($mesh, $material, x, y,
z, yaw, pitch)` + `commands(?$staticKey, $castShadows, ?$bounds)` collects flat matrices into one
`DrawMeshInstanced` per mesh and material without an object per instance.

---

## Splash screen

The engine displays a branded splash screen before `onInit` runs. It shows
"Developed with" above the PHPolygon logo on a black background with fade-in/out.
The active renderer backends are displayed below the logo in grey text
(e.g. "Vio 2D (Metal) · Vio 3D (Metal)").

### Configuration

```php
// Default: splash enabled, 2.5 seconds
$engine = new Engine(new EngineConfig());

// Skip splash (development)
$engine = new Engine(new EngineConfig(skipSplash: true));

// Custom duration
$engine = new Engine(new EngineConfig(splashDuration: 1.5));
```

### Behaviour

- Runs after renderer/font init, before `onInit` callback
- Skipped in headless mode and when `skipSplash: true`
- Logo loaded from `resources/branding/logo.png` (filesystem and PHAR)
- Falls back to text-only rendering if logo file is missing
- Splash texture is unloaded after display
- Closing the window during splash exits cleanly
- `buildRendererInfo()` returns the active backends as a human-readable string

### Shader compile progress

While `VioRenderer3D::warmShaders()` compiles the built-in programs behind the splash, the label counts them:
`Compiling shaders 17 / 52 (33 %)`, and the bar runs from 0.4 to 0.5 (`Engine::SPLASH_SHADERS_FROM/TO`; "Init Engine"
stands at 0.4 before it, "Init Game" goes on from 0.5). The label is plain English like the other engine splash
labels: there is no translation for them.

- `warmShaders(?callable $onProgress = null)`: `$onProgress(int $done, int $total, string $program)` once per
  program, `$done` 1..`$total`, the total fixed before the first compile. Without a callback, and on a renderer that
  is warm already (lazy call from `render()`, rebuild after a settings change), nothing is counted or reported.
- The total comes from `ShaderWarmPlan::programs($outline, $mrt, $variants)`, a list next to the compile sequence
  of `initShaders()`, which stays as it is. `ShaderWarmProgress` counts the plan off from `compileShader()`: a
  planned program that is skipped or fails (optional program, a group that gives up, MRT lost on the way) is reported
  as finished with the next one or at the end, a retry counts once, a program outside the plan (tessellation twins
  `#tess`) is not counted. So calls = total on every backend. A callback that throws is not called again and its
  exception is rethrown after the last program, not read as a compile failure of an optional program.
- **A new program in `initShaders()` goes into `ShaderWarmPlan` too.** `ShaderWarmPlanTest` reads the sequence
  from the source and fails when the two differ.
- The engine presents a splash frame per step, at most one per `SPLASH_SHADER_FRAME_INTERVAL` (0.1 s, a chosen
  value, not measured) and always the last: from a warm shader cache the programs arrive faster than frames can be
  presented. No frames once the window is closing.
- Tests: `ShaderWarmProgressTest`, `ShaderWarmPlanTest` (no GPU), `VioShaderWarmProgressTest` (`native-gpu`).

#### Material programs, stepped (`warmMaterialPrograms()`)

Materials registered **after** `warmShaders()` (a game's `onInit`) change the automatic omission set, and the next
`beginFrame()` then drops the mesh programs and builds them again: base, MRT, motion, every non-lazy and used variant
(`+cutout`, profiles), tessellation twins. One blocking frame, with no events pumped ("not responding" on Windows).

- `VioRenderer3D::warmMaterialPrograms(): \Generator<int, MaterialWarmStep, mixed, int>` does exactly that work, one
  program per step (`MaterialWarmStep`: `done`, `total`, `program`, `ms`, `label()`, `fraction($from, $to)`), same order,
  total fixed before the first compile (rebuild: default, default_mrt, default_mrt_mv, each variant's programs,
  tess twins of tessellated materials, with `depthPrepass` the `#pz` twins of the base programs). Afterwards the first
  frame finds nothing to build. Nothing to do = no steps. Runs `warmShaders()` first when that has not happened
  (synchronous, not stepped). Returns the step count.
- **GPU skinning programs** (`feat/warm-all-programs`): with `skinningAvailable()` and skinned meshes registered
  (`SkinnedMeshRegistry::any()`), the warm also builds `default_skin`, `default_skin_mrt`, `shadow_skin` (one step
  `default_skin`), the motion twin `default_skin_mrt_mv` (when the motion mesh program exists) and the skin twins of the frame
  base variants (`default_skin@tier:nogrid`, Lite). Before, the first frame that drew a figure compiled them (measured
  2026-12-22, cold private shader cache, D3D12 WARP: 5 compiles, 0.33 + 0.15 + 0.03 + 0.15 + 0.16 s, cache 57 -> 59 files; now 0
  late compiles). `setWarmSkinnedPrograms(true)` for a game that registers figures after the loading screen, `false` to
  keep them out (null = automatic). Programs of the temporal path (`default_mrt_mv` and its twins) are still built at the first
  temporal frame, not by the warm. Test: `VioSkinnedWarmTest`.
- **Abandoning the generator midway is safe:** a stepped rebuild sets `pendingRebuild`; the next `beginFrame()` /
  `render()` finishes it synchronously (with the slow-build warning), the next `warmMaterialPrograms()` plans it again.
  Nothing runs in a `finally`.
- `Engine::warmMaterialPrograms()` wraps it and pumps window events after each step; a game drives it from its own
  boot, once per frame: `foreach ($engine->warmMaterialPrograms() as $step) { paint($step->label(), $step->fraction()); }`.
  The engine splash does it after `onInit` (label "Compiling materials", bar from the current position to 0.98, to 0.90 while warm-up tasks are still to run). A game
  that skips the splash calls it itself, after `warmShaders()` (otherwise `warmShaders()` runs unstepped inside the first step).
- **Limit:** events are pumped between programs, never inside one `vio_shader()` call. The stepped API gives
  progress, pumping between programs and no second compile, not an interruptible compile.
- **Scene first frame** (`feat/warm-shadow-first-frame`): `Engine::warmFirstFrame(): bool` runs the first frame of the scene that is loaded
  now once, unseen, so a loading screen pays for it: the visibility structure (`VisibilityService` index of every entity,
  first `syncFromWorld()`/classification) and the 3D renderer's first shadow pass (shadow map targets, caster uploads,
  pipelines). Call it AFTER the scene is built and after `warmMaterialPrograms()` is done, from the update step or a loading
  step, never inside a render callback. How: every system's `render()` runs once inside `warmRender()` (2D redirected into
  a private target), `Renderer3DSystem::beginDryRun()` makes the 3D system keep its built command list instead of submitting
  it, and `finishDryRun()` hands it to `VioRenderer3D::warmScene($list, ?$w, ?$h)`, a `renderToImage()`-style frame into a private
  target with no read-back: no temporal path (no TAA history), animation clock and frame timer put back, and nothing
  presented (the frame is opened with `vio_begin($ctx, ['present' => false])`; without `VIO_FEATURE_EXPLICIT_PRESENT` the
  target stays bound at `vio_end`, which php-vio's legacy rule treats as no present; `vio_end` of an unbound frame would
  put the cleared back buffer on the screen, covered by `testTheDryRunPresentsNothingToTheSwapchain`). A `Camera3DSystem`
  keeps its `CameraCutDetector` state across the dry run (`beginDryRun()`/`endDryRun()`), so the first real frame still
  reports its camera cut for the temporal passes (`Camera3DSystemDryRunTest`). Returns false (does nothing, and runs no
  `render()`) headless, without the Vio 3D renderer or a `Renderer3DSystem`, while `deferProgramRefresh(true)` is set (the
  renderer draws nothing then), or with an empty list. Caveat: all systems' `render()` run one extra time, so a render
  system with effects beyond drawing sees it. Engine-free use: `$sys->beginDryRun(); $world->render(); $sys->finishDryRun();`
  (the camera system must be in the world or the list has no `SetCamera` and the shadow pass is skipped; also call the
  camera system's `beginDryRun()`/`endDryRun()`). What it does NOT warm: the colour path of the real window (offscreen scene
  target, MRT, post chain, TAA/temporal programs and targets) - the dry run is a `renderToImage()`-style frame. Tests:
  `VioSceneWarmTest` (pixel identity of a warmed vs a cold first frame, shadow stats, clock restored, not presented,
  deferral refusal, system dry run with a Vio renderer), `Renderer3DSystemDryRunTest` (spy renderer, runs in CI),
  `Camera3DSystemDryRunTest`, `EngineWarmFirstFrameTest` (headless no-op, no system rendered).
- **Measured 2026-12-22**, RTX 2080 (D3D12, `headless_hardware` / the engine's default device; the unit tests above ran on the
  adapter `VioTestContext` picks), warm disk shader cache, first run of each pair discarded, 4 interleaved runs, medians; scene: 3000
  mesh entities, 40 skinned figures (half cut-out), one sun, Medium shadows. Engine-free World probe at 1280x720: first frame 420 ms
  before (`visibility.begin_frame` 55 ms, `render3d.shadow.draw` 14.4 ms, `vio_submit` 317 ms of first-use work); with
  `shadow_skin_cutout` warm: shadow draw 4.7 ms; with the dry run before the frame: frame 0 = 47.6 ms (visibility 1.6, shadow draw 0.3,
  submit 16.3), steady 21.6-23 ms, the dry run itself 379-391 ms. **Through the real Engine loop** (offscreen, TAA on, same scene
  without cut-out): `visibility.begin_frame` of frame 0 51-55 ms -> 1.7 ms, `render3d.shadow.draw` 3.5-4.4 ms -> 0.25-0.3 ms, the dry run
  124-129 ms; `render3d.vio_submit` of the first real frame stays 750-810 ms with and without the warm (first use of the offscreen
  scene target, TAA and post chain, not warmed) and `render3d.flush` of frame 1 stays 31-39 ms. The 15.7 ms (warm cache) / 45 ms (cold) of
  `shadow_skin_cutout` were measured by a game in its first mission frame the same day; the probe's 14.4 -> 4.7 ms is the same effect.
  Cold shader cache was not measured here.
- **`shadow_skin_cutout`** is part of the skinning warm above (no grid-less or Lite twin exists). The colour programs of a
  skinned cut-out material (`default_skin@<variant>+cutout`, `default_skin_mrt@...`) are still built by the first frame that draws one.
- `beginFrame()` behaves as before for a game that never calls it, but when the refresh it does takes over 0.5 s
  (`SLOW_PROGRAM_BUILD_MS`) it writes a warning with the time to STDERR and the engine log.
- `shaderCompileTimings()`: every `compileShader()` / tessellation compile as `[program id, ms]` in compile order
  (cap 2000), for finding the programs that dominate a boot.
- **Order matters for cost:** materials registered *before* `warmShaders()` are in the omission set from the first
  compile, so each mesh program is built once. Registered after it, the mesh `default`/`default_mrt` with every path is
  compiled first and thrown away by the rebuild: about 35 s of 562 s cold on D3D11/FXC, about 3 s on D3D12/DXC.
- **Measured 2026-11-14** (a consuming game's materials: 3 variants base, `+cutout`, one game-registered variant; i9-9900K, not idle: ~46 %
  CPU load from other work before the runs; cold = empty `shaderCachePath`):
  - D3D12, SM6/DXC: cold, 6 variant programs 3.7-5.1 s each (about 26 s), `warmShaders()` 4.3 s; one blocking first
    frame (without the API) 26.5 s, warm cache 3.3-3.6 s. Stepped: same total, in 0.4 s steps when warm.
  - D3D11/FXC: cold, each of the 6 mesh programs 81-94 s (562 s for the whole boot: 47 s `warmShaders` + 6 steps),
    mostly one core (0.95 cores by process CPU over 20 s). Warm cache 0.3-0.4 s per program.
  - Parallel child processes filling one shared cache dir (shard `i` of `N` of the program list, then the main
    process reads the cache; experiment only, not shipped): D3D12 N=3 total 26 s vs 31.7 s, N=6 about 24 s (-24 %
    best case, below the 25 % bar, so no warmer was built); D3D11 N=3 315 s vs 562 s (-44 %, with three cold
    `warmShaders()` racing on the same cache keys). Peak working set about 370 MB per D3D12 worker.
- Tests: `MaterialWarmStepTest` (no GPU), `VioMaterialWarmTest` (`native-gpu`; adapter in CI/this host: WARP).

### Game hooks round (branch `feat/game-hooks`, 2026-11-14)

Hooks a game needs to run its own weather, sky, boot and calibration without fighting engine systems. All opt-in; with
none of them used, behaviour is as before. Tests are listed per item; no GPU benchmark was run for any of it.

- **Forced weather** (`Weather::$forced`, `Weather::$wallWetness`): while `forced`, `WeatherSystem` leaves rain, snow,
  clouds, humidity, fog, storm, sandstorm and temperature alone (it still advances `stateTimer`, decays the lightning
  flash and sets the state label) and `Renderer3DSystem` neither dries `groundWetness` nor melts `snowCover`: it passes
  the game's `groundWetness` (not the rain-derived minimum), `snowCover` and `wallWetness` on. `wallWetness` always goes
  into `SetGroundWetness::$wallWetness`. Test `WeatherForcedTest`.
- **Late render-command hooks** (`RenderCommandList::addLateHook($hook, $order)`, `Engine::onLateRenderCommands()`): hooks
  `fn(RenderCommandList, World)` run at the end of `Renderer3DSystem::render()`, after everything the engine emitted and
  before the transparent sort and the hand-over, ordered by `$order` then registration. What they add comes last. The
  renderer takes the LAST command of `SetSky`, `SetFog`, `SetSkybox`, `SetImageLook`, `SetAmbientLight`, `SetGroundWetness`,
  `SetSnowCover`, `SetSandstorm`, `SetWind`, `SetWaveAnimation`, `SetSeasonGrade`, `SetFieldtracing`, `SetShaderParameter`
  (per name); lights (`SetDirectionalLight`, `Add*Light`) accumulate, so a hook cannot replace those by adding. Limit:
  `VisibilityService` has read camera, fog and sun before the hooks run, so a late `SetFog` does not change that frame's
  culling. Test `Renderer3DSystemLateHookTest`.
- **`Material::$windowVaryId`** (`withWindowVaryId($component = 2)`): the lit-window cells are seeded by an id the draw
  carries in `v_instance_params` (x / y / z = component 0 / 1 / 2) instead of the world position of the cell, which assumes
  one UV unit is one metre and flips per pixel on a scaled flat card with 0..1 UVs. The id comes from
  `DrawMesh::$params`, `MeshRenderer::$shaderParams` or `InstanceParams` (batch). Needs
  `ProcModeShaderRegistry::enableInstanceParams()` before the first compile, else the material uses the world seed. Uniform
  `u_window_vary`: 0 off, 1 world, 2/3/4 id in x/y/z. Tests `MaterialWindowVaryIdTest`, `WindowVaryIdShaderTest` (GL
  harness: same id = same cells, 8 ids give differing cells, fallback without instance params).
- **`SetSky::$cityGlowColor` / `$cityGlowIntensity` / `$cityGlowHeight`**: scattered ground light added to the sky gradient,
  strongest at the horizon, falling as `exp(-sin(elevation) / height)`, fading out below the horizon; intensity 0 (default)
  skips the shader branch. Part of `VioEnvironmentCubemap::skyHash()`. `SetSkyAmbient`'s three-colour mode reads only the
  gradient colours, so it does not see the glow (only the cube-based SH mode does). Tests `SkyCityGlowTest`,
  `SkyCityGlowShaderTest`.
- **`SetSky::$starSize` / `$starDensity` / `$starVariation`** (opt-in; 1 / 1 / 0 = the look without them, the old
  branch of `sky_stars.frag`): a default star is a whole cell of `floor(dir * 200)` (about 0.29 degrees, several
  pixels, one square-ish flake). The shaped field instead draws round point stars on a cube-face grid of its own (so they stand elsewhere than the default ones); it is not the default field thinned out (at 0.999 / 1 / 0 it already has other places, brighter peaks and larger blobs than a smaller setting suggests). `starSize` scales the radius of a point (1 = 0.0015 rad, a Gaussian with a gain of 1.8), never
  thinner than about a pixel and dimmed by the area it gained (so it does not flicker, and fades in the low-resolution
  sky cube); `starDensity` scales the share of lit cells; `starVariation` bends the even brightness towards a steep curve
  (many faint, few bright). The faint stars of the milky way follow all three. Any value off its default draws the stars with a second program (`sky_stars.frag` with `PHPOLYGON_STAR_POINTS`, compiled on first use; the default program compiles to the same code, its frames are byte identical), uniform `u_star_shape`; part of
  `VioEnvironmentCubemap::skyHash()`. The programs compile on first use unless the game calls
  `VioRenderer3D::setWarmPointStarPrograms(true)` before `Engine::warmMaterialPrograms()`, which then builds them in the
  loading screen (forward and MRT). `DayNightSystem` builds its own `SetSky` and passes none of them;
  `ProceduralSky` (CPU cubemap) has its own `starDensity` and is not affected; `atmosphere.frag` is not
  compiled by any renderer. Tests `SkyStarShapeTest`, `VioStarShapeTest`.
- **`Engine::onPausedFrame($cb)`**: `fn(Engine, float $realDt)` once per RENDERED frame while `isPaused()`, at the start of
  the frame (before frame open and before the input edges are cleared, also while minimised). `onUpdate` still does not run
  while paused. Once per frame, not per tick: a fixed timestep can deliver 0 or several ticks per frame. Call `resume()`
  from it. Tests `PausedFrameHookTest`, `EngineMaterialHookTest`.
- **Graphics calibration** (cause of the missing `graphics.json`: `recalibrate()` wrote through `update()`, which returns
  early when the settings are equal, so a first tier that met the target never saved and the calibration ran at every
  start). Now: the tuner only previews its tiers (`GraphicsSettingsManager::previewSettings()`), `recalibrate()` settles and
  saves ONCE; the settings path is made absolute at construction; `QualityMode::Off` needs no calibration
  (`needsCalibration()`); a failed run is rolled back and saved.
  - `EngineConfig::$calibrationFloor` (`Quality\CalibrationFloor(minRenderScale, allowUnlit, allowLite)`; `allowLite` null
    follows `allowUnlit`, so a floor that rules out Unlit keeps the Full shader tier unless it allows Lite): `AdaptiveTierStack::downgrade($s, $floor)`
    skips the steps that would cross it and goes on with the next cost item. Only the automatic choice is limited; user
    `update()` calls are never clamped. Default null = the whole stack.
  - `EngineConfig::$calibrationMaxLoad` (default 0.6, a chosen value) with `$calibrationLoadProbe` (`SystemLoadProbe`,
    default `HostLoadProbe`: Windows CPU via PowerShell/WMI about 2 s, elsewhere load average per core, GPU via `nvidia-smi`
    when present, AMD / Intel not read; the POSIX average has this process's own core taken off; the tuner waits
    `SystemLoadProbe::settleSeconds()` (1.1 s for the host probe: nvidia-smi's sample period is 1/6 to 1 s) before the
    after-read so the benchmark's own GPU frames are not counted; a one-minute load average still lags; the Windows
    probe spawns PowerShell, which may flash a console in a packaged windowless build - untested): read before and
    after the measurement; above the limit the run is discarded
    (`BenchmarkResult::$discardedForLoad`), the settings stay as they were, `graphics.json` gets
    `calibration: {status: discarded, discarded: n}` and the engine tries again at the next start, at most
    `GraphicsSettingsManager::MAX_DISCARDED_CALIBRATIONS` (3) times. 0 disables; a headless engine gets no probe.
  - `EngineConfig::$deferCalibration` + `Engine::isCalibrationPending()` / `runPendingCalibration()`: the game starts the
    calibration when it chooses (between frames, e.g. from `onUpdate`). `firstLaunchCalibration: false` still skips it.
  - Not done: a `graphics.json` written before the calibration (the throttle ceiling, `applyInitialCeiling()`) still counts
    as "calibrated". Tests `CalibrationPersistenceTest` (reproduced before the fix), `CalibrationPolicyTest`.
- **No program refresh / materials before the warm**: `VioRenderer3D::deferProgramRefresh(bool)` /
  `Engine::deferProgramRefresh()`: `beginFrame()` skips `refreshAutoOmissions(true)` (nothing is consumed: registry changes
  stay pending for `warmMaterialPrograms()` or the first normal frame). While set, frames must not draw 3D meshes.
  `Engine::onRegisterMaterials($cb)` runs once after the renderer exists and before the first `warmShaders()` (splash and
  no-splash path), before `onInit`; materials registered there are in the omission set from the first compile, which avoids
  the discarded double warm (about 3 s D3D12/DXC, measured 2026-11-14, see above; not re-measured here). Tests
  `VioDeferProgramRefreshTest` (`native-gpu`, WARP: 2 passed, 290 s), `EngineMaterialHookTest`.
  - **Settings compiled into the programs** (bindless materials, occlusion culling, ray tracing, shadowed point lights > 1,
    effect switches): `applySettings()` flags a rebuild that used to run in the next `beginFrame()` in ONE frame (every program
    dropped and compiled again: seconds with a warm shader cache, minutes with a cold one, the window stops answering). While
    `deferProgramRefresh(true)` is set that rebuild stays pending and `warmMaterialPrograms()` does it one program per step
    (`dropAllPrograms()`, then the stepped warm, then the post programs); a game calls
    `deferProgramRefresh(true)` before it changes such settings, steps `warmMaterialPrograms()` once per update with a
    progress screen, and sets the flag back. Without the flag nothing changed. Measured 2026-12-19 (WARP, cold cache): the
    in-frame rebuild took 45.9 s (`VioDeferProgramRefreshTest`).
- **`Rendering\ShaderCacheWarmer`**: the game-agnostic shader cache warm-up child process.
  - Child script of the game: `exit(ShaderCacheWarmer::runChild($argv, fn(): EngineConfig => Game::engineConfig(worker: true), fn(Engine $e) => GameSystems::bootMaterials()));`.
    The config must set `skipSplash`, `offscreen` and no `firstLaunchCalibration` (checked). The child registers the
    materials in `onRegisterMaterials`, warms with per-program progress, writes the marker and the progress file.
  - Parent (boot): `$marker = ShaderCacheWarmer::markerFile($cacheDir, ShaderCacheWarmer::key($backend, $sm, $gamePaths, $graphicsJson), 'mygame-warm')`;
    `if (!ShaderCacheWarmer::isWarm($marker)) { $w = new ShaderCacheWarmer($workerScript, $dir, $marker); if ($w->start()) { ... $w->poll() once per boot frame: state running|done|failed, done/total/program; $w->kill() on timeout } }`.
    Killed on shutdown; the child exits when the parent's heartbeat (microtime in a file) is older than `$heartbeatStale`
    (20 s default). Exactly one worker per cache directory.
  - The cache only helps when the main process compiles the same programs: register the same materials in
    `Engine::onRegisterMaterials()`, then `warmShaders()` / `warmMaterialPrograms()` read the cache. `key()` hashes the
    graphics settings by CONTENT (not the file's mtime, fingerprint, thermal hint or calibration record), plus backend, shader
    model, PHP and php-vio version, engine renderer and shader sources, and the game paths (name, size, mtime).
  - Progress writes retry the rename (Windows refuses it while the parent reads the file). Test `ShaderCacheWarmerTest`
    (stand-in child + the real `runChild` on a headless engine; no GPU).
  - **Order trap for a game that adopts `onRegisterMaterials`:** the splash compiles `warmShaders()` right after the hook,
    in-process. If the worker only starts later (a boot state after the splash), the game's material programs are compiled
    cold in the main process, which the worker exists to avoid. Either keep today's order (worker after the splash, materials
    registered afterwards, double warm stays), or start the worker INSIDE the hook: register the materials, and if
    `!isWarm($marker)` `start()` the warmer and loop `poll()` + `$engine->setSplashProgress()` until done or timeout, then
    return, so the splash warm reads a warm cache. The child's `$materialBoot` must be plain registration, never the hook that
    starts a worker.
  - `Material::$windowVaryId` needs `ProcModeShaderRegistry::enableInstanceParams()`, which changes every mesh program: one
    cache miss. `key()` notices only when the file that calls it is in `$gamePaths`.
  - `GraphicsSettingsChanged` listeners (vsync, fps cap, texture settings, fieldtracing) do not read anything the tier stack
    changes, so the calibration's preview tiers (no event) are fully applied; the one event per run is sent at the end.

### Studio splash (optional)

Pass a `StudioSplashInterface` implementation via `EngineConfig::$studioSplash`
to play a studio-branding splash **before** the engine's own splash. The engine
drives frame lifecycle (begin/clear/swap/poll) and skip-input (ESC / Enter /
Space / left-click); the implementation only paints into the active frame and
reports its own `getDuration()` + `isSkippable(elapsed)`. Skipped together with
the engine splash in headless mode or when `skipSplash: true`.

```php
$engine = new Engine(new EngineConfig(
    studioSplash: new MyStudioSplash(),  // implements StudioSplashInterface
));
```

Contract (see `src/Branding/StudioSplashInterface.php`):
- `getDuration(): float` — hard cap, engine ends the splash unconditionally
  once this many seconds have elapsed
- `render(Renderer2DInterface $r, float $elapsed): void` — paint one frame.
  Must NOT call `beginFrame`/`endFrame`/`swapBuffers` — engine owns those.
- `isSkippable(float $elapsed): bool` — guards a short opening "sting" from
  being killed by a stray keystroke; once `true`, engine ends on next
  ESC/Enter/Space/left-click.

Engine fonts (`regular`, `semibold`) are loaded **before** the studio splash
starts, so implementations can `setFont('semibold')` without warmup concerns.

**Ready-made implementation: `CodeStreamStudioSplash`** (`src/Branding/`). Horizontal
code stream over the whole viewport, the studio name types itself out with a
blinking caret, holds, fades out (3.8 s by default, skippable after 0.4 s). It is
a pure function of `$elapsed` (per-row config from an inline LCG, no clock, no
global random), so a frame is reproducible headless. Look comes from an immutable
`StudioSplashStyle` (studio name, background, foreground, accent, stream tint,
title-specific `streamTokens`, optional `attribution` line, font ids). The engine
ships no studio or game values; palette presets only:

- `StudioSplashStyle::mint($name, $streamTokens = [], $attribution = '')`: Signal Mint accent
- `StudioSplashStyle::gold($name, ...)`: Gold accent
- `StudioSplashStyle::withAccent($name, Color $accent, ...)`: custom accent

Presets use a constant core (Deep Petrol `#0A1217`, Warm Off-White `#F2F2EB`) and
exactly one accent: it colours the first letter of each word of the name and,
dimmed (alpha 0.45), the code stream. Never mix accents.

```php
use PHPolygon\Branding\CodeStreamStudioSplash;
use PHPolygon\Branding\StudioSplashStyle;

$engine = new Engine(new EngineConfig(
    studioSplash: new CodeStreamStudioSplash(
        StudioSplashStyle::mint('Mennen Games', streamTokens: ['hack()', 'breach()'])
    ),
));
// Timings are constructor arguments: fadeInSeconds, animationSeconds, holdSeconds,
// fadeOutSeconds, skipGuardSeconds, wordmarkFontSize, rowCount.
```

### Init progress: single label vs. task checklist

Two compatible ways to surface progress during `onInit`:

```php
// (1) Single progress bar + label - simple linear init
$engine->setSplashProgress(0.4, 'Loading fonts...');
$engine->setSplashProgress(0.8, 'Compiling shaders...');

// (2) Task checklist - granular multi-step init
$engine->setSplashTasks([
    'Loading fonts',
    'Compiling shaders',
    'Building scene graph',
    'Spawning entities',
]);
$engine->advanceSplashTask();                  // marks first done, second active
$engine->advanceSplashTask('Loading PHP');      // override next label dynamically
$engine->completeSplashTasks();                 // mark every remaining task done
```

When `setSplashTasks()` has been called, the renderer draws a left-aligned
checklist between the logo/renderer-info and the progress bar (green square =
done, pulsing white = active, dim grey = pending). The single label below the
bar is suppressed in that mode to avoid duplication. Aufrufer, die ausschließlich
`setSplashProgress()` nutzen, sehen unverändert nur Bar + Label.

`advanceSplashTask()` is safe to call past the end of the list (no-op). The
progress bar auto-fills based on how many tasks are `done`.

### Cooperative init (generators)

`onInit` callbacks may be **generator functions**. Each `yield` is a chunk
boundary — the engine renders one splash frame and pumps window events on
each yield. This keeps `_NET_WM_PING` answered when a single init chunk
would otherwise block the main thread for >5 s, so Linux compositors
(Mutter/KWin) don't flag the window as "not responding" during heavy
startup work (font atlas pre-warming, large content generation, Steam
runtime handshake, etc.) on slow GPUs (e.g. Intel HD 3000 + Mesa).

### Work during the splash screens (`Engine::splashWork()`, `SlicedWarmupTask`)

Warm-up tasks start after `onInit`. Work registered in `Engine::splashWork()` (a `WarmupRunner` of its own) is
stepped from the first splash frame on: every frame of the studio splash and of the engine splash runs
`EngineConfig::$splashWorkBudget` (8 ms, one slice) of it; `PHPOLYGON_SPLASH_WORK=0` turns the stepping off. Nothing drains
what is left. The game steps it further from light screens of its own (`stepSplashWork()`) and calls
`splashWork()->finish($id)` where it needs a result; it must build the thing itself when that returns false or the
task was never added. Tasks may be added at any time.

`SlicedWarmupTask` makes ordinary code sliceable: it runs in a fiber and is left for the next frame at a
`Slice::point()` once its slice is used up. `SceneBuilder::entity()`, `MeshRegistry::register()` and `registerPacked()` are points. Work that waits calls `Slice::pause()`; `Slice::uninterrupted()` guards a stretch that must not be left, as `SceneManager::loadSceneProgressive()` does from materialize to activation.

```php
$engine->splashWork()->add(new SlicedWarmupTask('forest', function () use (&$forest): void {
    $forest = new SceneBuilder();
    Forest::build($forest);                 // unchanged code; pauses between entities
}));
$engine->run();
// later, where the world is built:
if (!$engine->splashWork()->finish('forest')) { /* build it here */ }
```

**A whole scene load** goes through `SlicedLoad`: `SlicedLoad::start($engine->splashWork(), $engine->scenes->loadSceneProgressive($name), $onPhase)`, then `step($seconds)` every frame until false (it also rethrows what broke the load). `SlicedLoad::holdWhile()` plus `SlicedLoad::gate()` after the build's last yield keep the unsplittable fill of the world away from a screen that must stay live.

Limits: the longest stretch without a point is the longest frame; the work runs on the main thread beside the
splash, so no GPU work and no shared state that the screens change; before `onInit` whatever `onInit` sets up
(translations, settings) is not there.

### Warm-up tasks (`Runtime\Warmup`)

Start-up work that only makes the game faster later (bake a cache, open audio, warm a pipeline) is registered as
tasks. The engine runs them **after `onInit`, before `Scheduler::boot()` / the first update**, behind the splash and in
slices of a time budget, so the splash keeps moving. Nothing here knows a game: ids and label keys are opaque.

```php
$engine->onInit(function (Engine $e) {
    $e->addWarmupTask(new CallbackWarmupTask(
        'paths',
        static function (): \Generator {          // a generator = work in slices
            foreach ($regions as $r) { bakePaths($r); yield; }   // yield 0.5; = "half done"
        },
        labelKey: 'loading.warm.paths',           // game-side key, null = "Warming up"
        weight: 3.0,                              // share of the bar, relative to the others
    ));
    $e->addWarmupTask(new CallbackWarmupTask('audio', fn() => $e->audio->warm(...$ids), 'loading.warm.audio', 1.0, ['paths']));
});
```

- **Contract (`WarmupTask`):** `id()`, `labelKey()`, `weight()` (> 0), `dependsOn()`, `run(): ?\Generator`. A task is a
  **pure acceleration**: the game must work unchanged when it never runs (opt-out, failure, window closed), so it must not
  be the only place something is initialised. `CallbackWarmupTask` wraps a closure; a returned generator is sliced, any
  other return value means done.
- **`WarmupRunner`** (pull-based like `LoadingSequence`; `Engine::warmup()` is the engine's own instance):
  `step($budgetSeconds): bool` runs units until the budget is used and **always at least one** (a unit = one atomic task or
  one slice of a generator; a unit cannot be interrupted, so a longer one overruns the budget and `results()` keeps the
  longest unit of every task). `fraction()` (0..1, weighted, never backwards, 1.0 only when the work ran to its end),
  `currentTask()` / `labelKey()` (running or next), `onProgress(fn(float, ?string, ?string))` (once per `step()`),
  `results()` (status, seconds, longest unit, error/skip reason), `drain()` (to the end, no budget), `cancel()` (destroys
  the running generator so its `finally` runs, skips the rest). The clock is a `\Closure(): float` for tests.
  A generator that yields a float reports its own fraction (clamped to [last, 1]); a generator needs one more slice after its
  last `yield` to end.
- **Order and failure:** registration order, dependencies first (stable). An exception from `run()` or from a slice is
  logged (`warmup: task 'x' failed: ...`) and ends that task only; dependents, unknown dependencies and cycles are skipped
  and logged. Failed and skipped weight counts as passed so the bar reaches its end. A progress listener that throws is
  dropped. One summary line per run (`warmup: 3 done, 0 failed, 0 skipped in 0.412 s (longest unit 6.1 ms)`). Tasks cannot
  be added once the first `step()` ran.
- **Engine drive:** splash path = one `step(EngineConfig::$warmupFrameBudget)` plus one splash frame per loop, the bar
  runs from where `onInit` left it up to 0.98, the label is `warmupLabelResolver(labelKey)` or "Warming up". The frame
  budget (default 8 ms) is a chosen value, not measured; the splash draw comes on top. skipSplash / no onInit: `pollEvents()`
  between slices, no frame; headless: `drain()`. The window closing cancels what is left.
  The engine always runs what is pending right after `onInit`: a game whose own screen should show the progress drives
  `Engine::warmup()` from an **`onInit` generator** (one `step()` per `yield`); a screen that is drawn in the game loop
  finds nothing left. What was finished is not run again, and with no tasks registered (or all done) the engine touches
  neither splash, log nor clock.
- **Opt-out:** `EngineConfig::$warmupEnabled = false` or env `PHPOLYGON_WARMUP=0|off|false|no`: no task runs (logged,
  tasks report `skipped`).
- **Limits:**
  - The engine splash loads no CJK font, so a resolved label in CJK shows `.notdef` boxes; such a game draws the label on
    its own screen from `Engine::warmup()->labelKey()`.
  - With `setSplashTasks()` the label under the bar is suppressed, so the warm-up label does not show; if
    `completeSplashTasks()` already filled the bar, it does not move during the warm-up (and "Starting..." sets it to 0.98, as before).
  - One splash present per `step()`: with vsync that is about one frame of work per frame time, so the warm-up takes
    roughly twice its raw work time (estimate, not measured).
  - `addWarmupTask()` after the first step throws `LogicException`: a programming error, deliberately not isolated.
  - `warmRender()` inside a task warms the 2D side (glyph atlases, textures) only; there is no engine call that warms a
    game's lazily compiled 3D programs (`$lazy`, proc modes) behind the splash.
- Tests: `WarmupRunnerTest` (fake clock: budget, isolation, order, monotone bar, cancel), `EngineWarmupTest` (headless
  engine: no tasks = unchanged, after `onInit`, opt-outs), `SplashWarmupTest` (`native-gpu`: offscreen vio window, the
  splash drive, one slice per frame, before the first update; vio offscreen window with `offscreenHardware` false, so the
  software adapter by that setting (adapter name not logged, 2026-11-23). It proves the drive order, not GPU behaviour).

### Loading screens of a game (`Runtime\LoadingSequence`)

The splash above belongs to `onInit`. For a loading screen of the game's own (entering a level, loading a
save) `LoadingSequence` is the course of it without the drawing, testable without a GPU: lines of
`['step' => …, 'label' => …, 'ticks' => n]`, `next()` once per frame shown (`{step, tick}`, null when the
work is done), `fraction()` for the bar (every line weighs the same, the running one by its ticks; only moves
forward), `labels()` / `currentLine()` for the list, `finished()` = work done and `minSeconds` over (an early
end leaves the screen standing, long work is never stretched or cut). `setTicks($step, $n)` fits a line not
begun to what the work before it found, 0 drops it. `doneLabels` keeps lines of work that ran on the same
screen before. The clock is a `\Closure(): float` of seconds (hrtime by default). Steps and labels are opaque:
what a step does, the drawing and the texts are the game's. Do one piece of `next()` per frame shown, so the
frame between is part of the work and the cold first frames are paid behind the screen.

```php
$loading = new LoadingSequence([
    ['step' => 'restore', 'label' => 'loading.restore', 'ticks' => 1],
    ['step' => 'grass', 'label' => 'loading.surroundings', 'ticks' => 4],
], minSeconds: 0.8);
$radii = $grass->prewarmRadii(4);
$loading->setTicks('grass', count($radii));   // 0 with grass off: the line goes
```

Tests: `LoadingSequenceTest`.

### Warm rendering — off-screen pre-rasterisation

`Engine::warmRender(callable $renderFn): void` runs a render callback whose
draws are routed into a **private off-screen target that is never presented**.
Used during splash to pre-warm font atlases, sprite textures, and panel
layouts so the first real frame doesn't stutter while glyph rasterisation
catches up.

```php
$engine->warmRender(function () use ($engine, $state) {
    // Inside this block, beginFrame()/endFrame() route into a private
    // VioRenderTarget instead of the swapchain. Glyph atlas + texture
    // uploads survive into the next real frame; the warmed pixels never
    // appear on screen.
    GameApp::renderScene($engine, 1280, 720, $state);
});
```

Contract:
- Target is sized to the current framebuffer (falls back to the renderer's
  logical size if the window isn't initialised yet).
- The `VioRenderTarget` is released (PHP GC) before `warmRender()` returns,
  so the next real frame is unaffected.
- Safe to call repeatedly — every call allocates and releases its own target.
- Safe to call from inside generator-based `onInit` chunks. No `yield` is
  required during warm-render itself.
- Backend behaviour:
  - **vio (primary):** redirects via `vio_bind_render_target`. Genuinely
    off-screen, no flash.
  - **NullRenderer2D / GdRenderer2D:** no-op redirect; the callback still
    runs so glyph and texture book-keeping paths execute.

Underlying primitives on the renderer interface:
- `Renderer2DInterface::beginOffscreenFrame(int $w, int $h): void`
- `Renderer2DInterface::endOffscreenFrame(): void`

The interface methods are stateful: between `beginOffscreenFrame()` and
`endOffscreenFrame()`, every `beginFrame()` rebinds the warm target and
every `endFrame()` unbinds it. Mixing the two pairs in the same frame is
undefined; always run `warmRender()` outside of the main game loop's
render call.

```php
$engine->onInit(function (Engine $engine) {
    $engine->setSplashTasks(['Loading fonts', 'Building world']);

    $engine->advanceSplashTask();
    loadFonts();
    yield;                          // splash redraws, events pump

    $engine->advanceSplashTask();
    foreach ($chunkedWork as $chunk) {
        process($chunk);
        yield;                      // pump between chunks
    }

    $engine->completeSplashTasks();
});
```

Backward-compatible: void-returning callbacks bypass the generator branch
entirely and run synchronously as before. The same generator-driving
contract holds on the headless / `skipSplash` path — chunks are iterated
to completion (without rendering between yields).

---

## Character engine work E-A (hair, VAT, instance data) - 2026-11-12

- `Geometry\HairMesh` draws from a local `Random\Randomizer(Mt19937($seed))`, no global `mt_srand`: thread-safe, and
  byte-identical to the old output for every seed (`nextInt()` on Mt19937 is the `mt_rand()` sequence; pinned in `HairMeshTest`).
- Hair cards: `Geometry\HairGuides::grow(MeshData $scalp, int $count, float $length, int $points = 6, float $gravity = 0.6,
  float $combing = 0.6, ?callable $flow = null, float $lengthJitter = 0.2, float $waves = 0.0, float $waviness = 0.0, int $seed = 1)`
  returns `list<HairGuide>` (root-to-tip polyline + root normal). `$flow` is `fn(px,py,pz,nx,ny,nz): [x,y,z]` (combing direction);
  `HairGuides::partingFlow($origin, $lineDir)` and `whorlFlow($center, $outward)` are ready-made. `Geometry\HairCardMesh::generate(
  array $guides, float $width, int $segments = 0, float $tipWidth = 0.25, float $taper = 1.0, float $twist = 0.0, int $atlasColumns = 1)`
  builds one strip per guide: u across (0..1, or the card's atlas column), v root 0 to tip 1, normal = card face, tangents = strand
  direction; `generateLod(..., int $level, ...)` keeps every 2^level-th guide, widens by sqrt(2^level), halves the segments. Draw
  with a two-sided Material with `alphaCutoff`. Pure and deterministic.
- VAT texture units: a texture unit is `min(SRV slots, sampler states)` in php-vio. Measured 2026-11-12, RTX 2080 / driver of this
  host, `vio_texture_units()`: D3D11 16 (128 SRVs, 16 sampler states); D3D12 with FXC (no `shader_model`) 16; D3D12 with
  `shader_model => 6` (the `EngineConfig::$vioShaderModel` default) 768; WARP with SM6 128. `VAT_SLOT = 17` therefore works on
  D3D12 with DXC (`VioVatTest` green on D3D12 hardware) and stays off on D3D11 / FXC. A slot <= 15 is not possible: on 16-unit
  backends every unit 0..15 is used by mesh3d.frag (albedo, SSAO, SDF AO, probe, spot, point, cascades, cloud, env, scene depth,
  snippets, normal map) and D3D11 mirrors each unit into the vertex stage at the same register. A sampler-less path needs php-vio
  (SRV-only binding above the sampler limit) or a vertex storage-buffer path (not built).
- `VatBaker::bake($frames, bool $normals = false)`: with `$normals` a third texel per vertex holds the octahedral normal
  (`octEncode` / `octDecode`); `texelsPerVertex` reports 2 or 3. Default output unchanged. The vertex stage does not read the
  normals yet.
- Per-instance parameters already exist (`InstanceParams`, `enableInstanceParams()`, `v_instance_params`, see the parameters
  section above); no second mechanism was added.
- `GpuPartAnimator` compute works on D3D11 and D3D12 (hardware RTX 2080: kernel matches the CPU math to 4e-6).

### E-B / E-C / E-D data layer (skinning, morphs, face blocks) - 2026-11-12

Pure PHP, deterministic, no renderer change; works on every backend and needs no texture unit.
- `Geometry\SkinnedMeshData(MeshData $mesh, list<int> $joints, list<float> $weights, list<string> $jointNames, list<list<float>> $inverseBind)`:
  4 influences per vertex (unused weight 0, weights sum 1), column-major 4x4. `fromInfluences($mesh, list<array<jointName,weight>>, PoseRig)`
  keeps the 4 strongest, renormalises, takes inverse bind from the rig's rest pose. `palette(PoseRig, rawPose): list<float>` (16 per joint,
  `jointWorld * inverseBind`), `skin(palette): MeshData` (CPU reference: positions, normals, tangents), `bakeClip($rig, PoseClip, $fps):
  list<MeshData>` (feed `VatBaker::bake($frames, true)`), `boundsOver(list<palette>)` (culling box of an animation).
- `Geometry\MorphTargets(int $vertexCount, array $targets)` sparse deltas; `fromShapes($base, array<name,MeshData>)`, `apply($base, array<name,float>)`
  (apply before skinning). `Animation\Face\ExpressionSet` (state => channel weights: `weights(mix)`, `blend`, static `layer`), `Face\Blink`
  (stateless seeded lid curve), `Face\LookAt` (`angles`, `rotation` clamped to limits). The set holds no state names: the game defines them.
- Working path today for every pass (shadows, prepass, bounds): pose on the CPU, `MeshRegistry::register($id, $skinned->skin($palette))`
  each frame (version bump re-uploads). Crowds: bake clips to a VAT; that path needs a texture unit above 15 (see above), so it is
  D3D12 SM6 only until php-vio's sampler-less SRV binding lands.
### GPU skinning (`DrawSkinnedMesh`, trait `Rendering\VioSkinnedDraws`) - 2026-11-12

- API: `Geometry\SkinnedMeshRegistry::register(string $id, SkinnedMeshData)`; command `Rendering\Command\DrawSkinnedMesh(string $meshId,
  string $materialId, list<Mat4> $models, list<list<float>|string> $palettes, list<int> $paletteIndex = [], bool $castShadows = true)`
  (`::single($meshId, $materialId, Mat4, $palette)`); `SkinnedMeshData::packPalette(list<float>): string` (float32 bytes, cache per
  pose); `VioRenderer3D::skinningAvailable(): bool` (= `VIO_FEATURE_VERTEX_STORAGE`; without it the draw is skipped, pose on the CPU
  as above). Instances share palettes (`$paletteIndex[i]` picks the palette of instance i): a crowd plays a few poses/clip frames.
- OpenGL compiles the engine's GLSL raw, which does not know the Vulkan built-in `gl_InstanceIndex`:
  `BackendConventions::shaderSource()` writes `gl_InstanceID` there. Until 2026-12-08 skinned draws and storage-buffer instancing
  were silently unavailable on OpenGL ("Failed to compile shader 'default_skin'"). The two built-ins differ by the base instance,
  so a storage-instance draw must keep `firstInstance` at 0 (also in `indirectArgs`; the engine's argument kernels write 0).
- Data path, no texture unit (works on 16-unit backends: D3D11, D3D12 with FXC): ONE vertex storage buffer (binding 0, mat4 units) holds
  the frame's palettes followed by two mat4 records per instance (the model matrix - its unused `w` of columns 0..2 may carry
  `InstanceParams` - and a record whose column 0 `x` is the palette base). D3D11 keeps ONE vertex storage SRV, so palettes and instance
  matrices live in the same buffer; a skinned draw therefore cannot use the matrix buffer of storage instancing (it IS storage instancing
  with palettes added). Each draw selects its slice with the `u_skin_inst` uniform; per-draw palette offset = the record. Per-instance
  clip index and phase = the caller picks the palette (baked or evaluated) per instance, `paletteIndex` + palette cache.
- Mesh layout: location 0 position, 1 normal, 2 uv, 7 joints (vec4 of float indices), 8 weights. Programs `default_skin`, `default_skin_mrt`,
  `default_skin_mrt_mv`, `default_skin@<variant>` and `shadow_skin` are text-derived from mesh3d.vert / shadow.vert
  (`VioRenderer3D::skinVertexSource()` / `skinShadowVertexSource()`, anchors pinned by `VioSkinSourceTest`); the fragment stage is mesh3d.frag:
  lit, shadowed, writes the MRT G-buffer (so SSAO sees it in MRT frames), cut-out materials (hair cards, `alphaCutoff`) take the cut-out variant.
- Passes: opaque pass (after the regular draws, `drawSkinnedOpaque()`), cascade / spot / point shadow passes (`drawSkinnedShadows()`).
  NOT covered: depth prepass (skinned draws are simply not prepassed; LEQUAL keeps the result right), the non-MRT forward G-buffer SSAO
  pre-pass, minimap, planar reflection, ray-traced scene, meshlets/tessellation, transparent skinned materials (alpha < 1 is skipped),
  ShaderProfiles. Motion vectors use the current pose for the previous frame (skinned parts show no own motion). The shadow of a
  cut-out hair card is solid (shadow.frag does not sample the cut-out).
- Touched renderer code (for merges): `VioRenderer3D` gains `use VioSkinnedDraws;`, `meshVertexSource(bool $storage, bool $skin = false)`,
  `bindPipeline(..., bool $skinned = false)` (+ the `default_skin_mrt` name), `render()` (`prepareSkinFrame()` before the shadow pass,
  `drawSkinnedOpaque()` after the meshlet run) and one `drawSkinnedShadows()` line after each `drawShadowList()` in `renderShadowPass`,
  `renderSpotShadowPass`, `renderPointShadowPass`. Everything else is in the trait.
- D3D11 quirk (measured): a changed `u_skin_inst` between two instanced-from-buffer draws is only picked up when the storage buffer is bound
  again, so on D3D11 the buffer is re-bound per draw (D3D12 does not need it).
- Tests: `VioSkinningTest` (GPU pose = CPU-posed mesh, image and shadow; instance palette selection; passes on D3D11 and D3D12
  hardware, RTX 2080, 2026-11-12), `VioSkinSourceTest` (no GPU). Frame cost (RTX 2080 hardware, 960x540 `renderToImage` incl. readback,
  one directional light with 3 cascades, 51,200-triangle character, 22 joints, median of 9 frames after 3 warm-up): D3D12 1 / 50 / 500
  characters = 10.1 / 11.1 / 64.7 ms instanced with a shared palette, 9.5 / 11.7 / 85.6 ms as one command per character; D3D11 14.1 /
  17.5 / 71.8 ms instanced, 15.9 / 20.1 / 86.8 ms one command each. 500 characters = 25.6 M triangles per camera pass plus the shadow
  cascades. One character posed on the CPU in PHP (25,921 vertices): 67-81 ms.
- Look-at/Blink conventions: root space of the character builders: +Y up, +Z forward, +X = the character's LEFT;
  `LookAt` yaw is positive toward +X (left), pitch positive up.

### Skinning round 2, baked crowds, window variation - 2026-11-12

- Culling: `DrawSkinnedMesh` instances outside the camera frustum leave the camera's passes (shadow passes still draw all of them).
  Sphere from `SkinnedMeshRegistry::register($id, $skin, ?array $bounds)`: pass `SkinnedMeshData::boundsOver(...)` of the clips' palettes;
  without it the bind-pose box grown by 50 % (a guess). `VioRenderer3D::skinInstancesCulled()` reports the last frame. `PHPOLYGON_NO_CULL=1` off.
- Upload: a ring of three storage buffers filled with `vio_update_buffer` (works on D3D11 and D3D12 hardware), no allocation per frame.
- Baked crowds (VAT): the vertex stage reads baked normals (`VatBaker::bake($frames, true)`, 3 texels per vertex, `u_vat.w`) and can play a
  clip per instance: `Material::$vatInfo` entries 8 (texels per vertex) and 9 (1 = per-instance clip mode); the instance params are
  (first row, frame count, time offset in seconds) - `DrawMesh::$params` or `InstanceParams::matrix()`; needs
  `ProcModeShaderRegistry::enableInstanceParams()`. Helper `Animation\BakedClipSet::bake($skin, $rig, array<name,PoseClip>, $fps, $normals = true)`
  -> `->image` (for `vio_texture`), `->vatInfo()`, `->params($clip, $phase)`, `->duration($clip)`. A VAT row is at most 16384 texels: 5461
  vertices with normals, so bake crowd-level meshes. Default VAT behaviour (two texels, one clip) is unchanged.
  Cost (RTX 2080, D3D12 SM6, 960x540 incl. readback, 4,941-vertex / 9,600-triangle figure, 2 clips, 3 normals, no shadows): 1,000 figures
  16.5 ms median, 5,000 figures 43.8 ms (48 M triangles); bake of 2 clips x 24 fps in PHP 1.3 s once. VAT materials do not cast their own shadow.
- Sampler-less textures on 16-unit backends (D3D11, D3D12 with FXC), feature-detected by php-vio `vio_texture_units()['fetch_units']`
  (`ProcModeShaderRegistry::fetchUnits()`; absent = old behaviour, nothing changes): (a) the VAT is a separate `texture2D` on slot 17 read by
  `texelFetch` (`VioRenderer3D::vatMode()` 2; `PHPOLYGON_VAT_FETCH=0` switches it off), (b) the refraction / frost scene copy is a separate
  texture on slot 16 (`sceneColorFetch()`, `sceneColorAt()` does the bilinear taps by hand; `PHPOLYGON_SCENE_COLOR_FETCH=0` off), so frost blurs on
  those backends; without fetch_units the cloud fallback stays. Both need php-vio with layout(binding) honoured for separate textures in every stage
  (local build commit 8d4286f, 2026-11-12). Verified on RTX 2080 hardware with that build: D3D11 and D3D12-FXC (`PHPOLYGON_TEST_VIO_FXC=1` in the
  tests) pass `VioVatCrowdTest` and `VioRefractionTest`; D3D12 SM6 is unchanged (combined samplers, units 768). The 16-unit crowd and frost
  tests skip on a php-vio without fetch_units; `VioFrostFallbackTest` then runs the cloud fallback.
- Skinned draws, round 3: cut-out shadows (`alphaCutoff` on an albedo texture: `shadow_skin_cutout`, `PHPOLYGON_SHADOW_CUTOUT` in shadow.vert/frag;
  skinned casters only - static meshes still cast solid shadows), the depth prepass (eligible materials), transparent skinned materials (back then
  front faces, instances sorted far to near in the buffer, commands by distance, drawn after the regular transparents - not interleaved with
  them), and previous-frame palettes for motion vectors (`DrawSkinnedMesh::$prevPalettes`; object motion of the instance is not tracked, only
  the pose). Not covered: the non-MRT forward G-buffer SSAO pre-pass (MRT frames are covered). Touched renderer places added: `drawSkinnedPrepass()`
  after the prepass meshlet run, `drawSkinnedTransparent()` after the transparent loop; `sceneColorAvailable()` / `sceneColorFetch()`, the
  fragment defines for the scene copy and `vatMode()` / `withVat()`.
- Skinned bodies and planar mirrors (integration of `feat/planar-mirror`, see "Planar mirrors and the hidden body"): `DrawSkinnedMesh` has
  `$shadowOnly` (hidden from the main camera's opaque / prepass / transparent passes, still cast into the shadow maps and drawn by mirrors) and
  `$layers` (`RenderLayers`, default WORLD; a mirror draws only the layers of its mask). The mirror pass calls `drawSkinnedInMirror()` after its
  `DrawMesh` loop (mirrored view bound, forward shading, opaque, commands whose bounds touch the mirrored frustum, all instances). Touched mirror code:
  one line in `renderPlanarMirrorPass()`. Tests `VioSkinnedMirrorTest` (forward and MRT path: hidden skinned body in the mirror and not in the view,
  layer mask, hidden body shadow), D3D12 SM6 and D3D11 hardware. Default frames (no skinning, mirror, VAT): hashes of 3 frames x 2 settings
  (shadows Medium; TAA with shadows off) equal between v0.105.0-kit base (613d976) and this branch on D3D12 and D3D11.
- `Rendering\ShaderModelCheck::detect($ctx): ?int` / `::require($ctx)`: opt-in; throws when a D3D12 context compiled with FXC (shader model 5,
  16 units) instead of 6. The engine never calls it; a program that needs SM 6 does.
- `Material::$windowVary` (opt-in, `withWindowGrid(..., ?bool $vary)`): with `windowUv` the cell choice mixes the world position of the cell centre
  (10 cm grid), so identical quads show different lit windows (D3D12: halves of two identical quads differ 4.0 without, 47.0 with).

### Skinned renderer component, skinned LODs, packed skinned meshes (branch `feat/skinned-renderer`, 2026-12-03)

- **`Component\SkinnedMeshRenderer`** + **`System\SkinnedMeshRendererSystem($commandList)`**: a figure is ONE entity with a `Transform3D` and a
  list of parts (`['mesh', 'material', 'castShadows'?]`, `addPart()`; the constructor takes the first one). `castShadows`, `visible`,
  `hiddenFromMainCamera`, `renderLayers` as on `MeshRenderer`. Register the system after `Camera3DSystem` and before `Renderer3DSystem` (and
  `PosePlayerSystem` as documented there). With no component in the world it returns before it touches the command list or the visibility service.
  The renderer draws the commands only with `skinningAvailable()`; a game checks that and poses on the CPU otherwise.
- **Pose**: `setPalette(floats|packed|null)` (the game's own palette; packed once per call, not serialised) wins; else the `PosePlayer` of
  `$poseEntityId` (null = own entity); else the bind pose. `PosePlayerSystem` now keeps the blended raw pose on the player (`$rawPose`,
  `$poseRevision`) and solves no rig for a player without bound parts. The palette is built once per (rig object, skeleton, pose CONTENT): figures
  in the same pose of the same rig share it, parts of one skeleton share it, a figure whose pose did not change keeps it. There is no time
  quantisation: figures share only when their poses are identical.
- **Commands**: one instanced `DrawSkinnedMesh` per (mesh, material, castShadows, shadowOnly, layers, figure sphere) with `paletteIndex`; last
  frame's palettes go along only when a pose in the command changed.
- **Culling** as for `MeshRenderer`: dormancy, frustum, fog far and `OcclusionSource` (`VisibilityService::seesSphere()`), the screen-size drop
  (`PHPOLYGON_LOD_NEAR` / `_RATIO`), the sun's caster volume for a figure outside the view (`VisibilityService::castsShadowSphere()`, honours
  `setMinShadowCasterRadius()`; emitted `shadowOnly`), a planar mirror's frustum (shadow-only, no shadow). `PHPOLYGON_NO_CULL=1` off. A figure is
  one sphere around the registered spheres of its parts' base meshes, sent as `DrawSkinnedMesh::$sphere` (new; replaces the mesh's own sphere for
  the renderer's per-instance culls, so a part never vanishes alone). Register the base meshes with bounds that hold every pose. Local-light
  casters outside the view are not emitted (neither are `MeshRenderer`'s).
- **LODs**: `SkinnedMeshRegistry::registerLods($id, [[$distance, $meshId|null], ...])` (ascending distances in metres, same joint names, null =
  the part is dropped from there). The system picks per part by the distance from the camera to the figure sphere's centre times
  `$lodDistanceScale`; a step back to a finer level needs `$lodHysteresis` (0.05, a design value). `$shadowLodOffset` (default 0) lets the shadow
  maps draw that many levels coarser through a `shadowOnly`, `layers: 0` command. There is no skin-aware mesh simplifier: the game generates the
  levels.
- **Packed meshes**: `Geometry\PackedSkinnedMeshData(PackedMeshData, jointBytes, weightFloats, jointNames, inverseBind)` (at most 256 joints;
  `fromSkinnedMeshData()`, `toSkinnedMeshData()`, `gpuVertexBytes()` = 64 bytes per vertex), `SkinnedMeshRegistry::registerPacked($id, $packed,
  ?$bounds, ?$gpuVertices)`. `jointNames()`, `inverseBind()`, `skeletonKey()` and the renderer need no arrays; `get()` builds them on demand and
  keeps them. With raw `vio_mesh` strings (php-vio >= 2.48.0, probed, `rawMeshesSupported()`) the bytes go straight in. Older builds take only
  arrays (2.45.2 answers raw strings with "vio_mesh requires 'vertices' array"): the renderer then unpacks each mesh into temporary arrays for
  the upload and keeps none.
- **Renderer**: `prepareSkinFrame()` uploads an identical palette list once per frame (the parts of one figure group), see the numbers below.
- **Measured** (2026-12-03, PHP 8.5.12 ZTS CLI without OPcache, php-vio 2.45.2, D3D12; synthetic figure of 100 parts on 33 joints,
  1,500,000 triangles plus LOD levels of 240,000 and 38,400, `benchmarks/skinned-figures.php`):
  - Memory of all three levels: heap held after registration 399.1 MB as arrays, 58.1 MB packed (2 runs, identical). First upload of the
    300 meshes (RTX 2080, both through arrays on this php-vio, machine under load): 1.39 / 1.57 s arrays, 1.62 / 1.94 s packed; peak above
    registration +32.1 vs +36.9 MB; +32 MB stayed after the upload in both (not attributed). The bench builds its packed meshes from
    temporary arrays.
  - Shared palette upload (`prepareSkinFrame()` alone, 100 commands x 16 instances, 16 poses of 33 joints plus last frame's, quiet machine,
    3 runs each): 6.26-6.28 ms and 6.64 MB before (`1b5f111`) -> 1.38-1.39 ms and 0.26 MB.
  - Command building, 16 figures x 100 parts with two LOD steps (`SkinnedMeshRendererBench`, quiet machine): 3.2 ms standing still, 5.9 ms
    with every figure moving (`PosePlayerSystem` included).
  - 16 figures, 1280x720 `renderToImage` (a new render target and a readback every frame), three cascades, RTX 2080, CPU load 1-16 %,
    medians of 40 frames, 3 runs, GPU time / whole frame. Full density (24 M camera triangles): hand-built commands and the system,
    alternating, 15.4 ms GPU in all six runs; frame 29.0-29.4 ms hand-built, 31.7-33.5 ms through the system (command build 2.5 against
    5.0-5.3 ms). System, shared pose: 15.5-15.6 / 29.1-29.9 ms. LODs (7.3 M), distinct poses: 8.7-16.9 / 31.6-38.9 ms; shared pose:
    7.3-7.6 / 25.6-26.0 ms; `shadowLodOffset` 1, distinct: 12.7 / 38.4-39.9 ms (one later run 3.4 / 28.3 ms). **The LOD GPU times on this
    card are not comparable with the full-density ones**: the frame is bounded by the CPU and the readback and the card clocks down
    (sampled with nvidia-smi: 1995 MHz at full density, 915-975 MHz in a LOD run that reported 12.0 ms).
  - Intel UHD 630 (GPU bound; machine under 32-59 % CPU load, 12 frames, 2 runs), whole frame / GPU: full density 396 and 428 ms
    (374 / 402), LODs 140 and 141 ms (116), LODs + shadow offset 114 and 172 ms (84 / 98).
- Not done: time quantisation for crowd sharing, per-instance motion of the figure itself (as before), a skin-aware simplifier, a cross-thread
  container for `PackedSkinnedMeshData`, unregistering skinned meshes, pre-upload of LOD meshes (the first switch to a level uploads it inside that
  frame; `FrameSpikeRecorder` names it).
- Tests: `SkinnedMeshRendererSystemTest`, `PackedSkinnedMeshDataTest` (headless), `VioSkinnedRendererTest` (`native-gpu`). Benches:
  `benchmarks/skinned-figures.php`, `benchmarks/micro/System/SkinnedMeshRendererBench.php`.

### Realism round (branch `feat/photoreal-engine`, 2026-11-13) - from the photoreal gap analysis

All procedural (no texture files), backend-agnostic, tests on D3D12 SM6 and D3D11 hardware (RTX 2080). Default frames are unchanged: hashes of 3 frames x
2 settings equal between the v0.105.0-kit base and this branch on D3D12 and D3D11 (`defhash.php` scene); every new behaviour below is opt-in or only
acts where its feature was already switched on.

- **Screen-space GI noise** (`GraphicsSettings::$screenSpaceGi`): the sparkle on smooth surfaces came from the per-pixel rotated 12-tap gather inside
  `composite.frag`, un-denoised, with unclamped sun/local radiance of the neighbours (a highlight became a speckle). Now: a half-resolution gather
  (`ssgi.frag.glsl`, per-sample clamp 10) plus two bilateral blur passes over depth and normal (`ssgi_blur.frag.glsl`), the composite reads the result
  (`u_gi_map`, unit 6). Measured on a smooth wall at 960x540: high-frequency pixels 15.1 % (old) -> 0.5 % (new), 0.6 % with GI off; median frame 12.2 ms
  -> 8.9 ms (GI off 8.4). `PHPOLYGON_SSGI_DENOISE=0` restores the inline gather; it is also the fallback when the shaders fail to compile. Test `VioSsgiDenoiseTest`.
- **Screen-space SSS** (`screenSpaceSss`): the blur now carries the sun, the LOCAL lights and the ambient (it ignored local light), uses a per-channel
  diffusion profile (weights exp(-r^2 k), k = 0.8 / 3 / 14 for R / G / B, so red travels furthest) and reaches 2 cm (`SSS_WIDTH` 0.012 -> 0.02, the radius no
  longer halved). Why the measured effect was ~0: a smooth diffuse face has no edges for a blur to soften; the visible effect is at shadow and terminator
  edges. `VioScreenSpaceSssTest` (cube edge): red bleed 14 of a 23 jump, blue 15 of 60 (before: 13 / 12).
- **Skin specular** has two lobes (`cookTorranceSpecular` for subsurface, closed-surface materials): 70 % a tight lobe (roughness x 0.8), 30 % a broad one
  (x 1.9). On a black sphere the highlight covers 26 % more pixels at a comparable total (`VioSkinSpecularTest`).
- `Command\SetLightFalloff(bool $physical = true)`: opt-in inverse-square point and spot lights with a smooth window at the radius, so intensity is the radiance at
  1 m (D3D12/D3D11: wall at 1.5 m -> 3 m: legacy 222 -> 218, inverse square 141 -> 56). `VioLightFalloffTest`.
- `Command\SetSkyAmbient(float $gain = 1.0, float $groundBounce = 0.4)`: opt-in diffuse ambient that follows the frame's `SetSky` zenith / horizon / ground colours
  (up / side / down blended by the normal's elevation, a first-order SH-like irradiance) instead of the flat `SetAmbientLight`. A grey sphere is blue on top and warm
  below (top r/b 202/230, bottom 224/214). The GI gather's albedo recovery uses the mean of the three colours. It reads SetSky's colours, not the cubemap pixels (no
  readback). `VioSkyAmbientTest`.
- `Rendering\EmissiveLights::fromDraws($commands, $gain, $reach, $threshold, $minRadius, $max)`: point lights at the centres of emissive `DrawMesh` (neon tubes, signs),
  colour of the emission, sized by the bounding sphere, strongest first; the caller adds them to the frame. An approximation of an area light.
  Emissive `DrawMeshInstanced` batches (lit windows, signs, lamps in a kit batch) can light too: up to `$maxPerBatch` instances
  per batch, evenly spread (not the first N), each moved and scaled by its matrix; OFF by default (`$maxPerBatch = 0`, so existing callers get the lights they always got), opt in with e.g. 16; a packed batch with a `staticKey` (what
  `CellInstanceBuffers` emits) is remembered by the sampled matrices, so a resident cell re-measures nothing
  (`EmissiveLights::clearCache()`; the memo holds lights, never batch bytes). `$max` still caps the total.
  More than 8 point lights work (24 lights light their own patches on D3D12 and D3D11: `VioManyLightsTest`; the Light Grid path).
- **Eyes**: `Rendering\EyeShading::glsl()` is a surface-hook library (`resources/shaders/lib/eye.glsl`): `eye_surface(localPos, worldPos, cameraPos, irisColor, p, seed)`
  gives albedo, roughness and a little emission for a sphere-mesh eye (pupil axis local +Z): the iris is seen through the cornea (the view ray refracts, n 1.336, to an
  iris plane behind the apex: depth, shifts with the view angle), radial fibres, collarette, limbal ring, a pupil of controllable size, an off-white veined sclera, a
  smooth wet cornea (roughness 0.035) so a light leaves a small sharp highlight. The local view comes from screen derivatives, so no model matrix and instancing works. Opaque
  single surface (no transparent cornea shell). Test `VioEyeShadingTest` (pupil dark, iris blue, sclera light, 2 near-white pixels of 18,288).
- **Pattern filtering** (opt-in, `VioRenderer3D::setPatternFiltering(true)`): procedural surface patterns and normal patterns fade to their neutral value where a cycle
  covers less than about a pixel (derivatives of the pattern UV against a per-pattern finest cycle): a grazing ground with orange peel + brushed metal had 80.8 % noisy
  pixels in the far rows without it, 13.0 % with, near rows unchanged (6.1 %). The cavity term is filtered too: brick joints are
  integrated over the pixel's footprint (`filteredBricksHeight()`, they keep their share of the area instead of vanishing), other
  height fields fade like their normals. `VioPatternFilteringTest`. The pattern list of `engine-requests.md` (pattern rotation,
  weave/knit/twill/leather) is NOT done.
- **Hair**: the two Kajiya-Kay lobes of `Material::$hairShine` now answer point and spot lights too (peak 203 -> 250 on a brown sphere under one point light);
  `Material::$alphaHash` (`withAlphaHash()`) dithers the cut-out threshold (+-0.25 around `alphaCutoff`, per-frame noise) so cards and lashes get soft coverage under TAA
  (alpha to coverage itself needs a php-vio pipeline switch, which does not exist). `VioHairShadingTest`. Hair is still lit by strand direction = up-projected tangent,
  not the mesh tangent; transmission and card self-shadow are not done.
- NOT done: banding in the point-light glow (not isolated), glass reflection / interior cards, SH ambient read from the sky cubemap, mesh-tangent hair, the
  physical-sky preset beyond `SetSkyAmbient`.
- Touched renderer places: `composite.frag.glsl` (`u_gi_map`, SSS), `renderSsgiPass()` (+ call after `renderAoFromMrt`), `compositeMrt()` (unit 6),
  `uploadFrameUniforms()` (`u_light_falloff`, `u_sky_amb_*`, `u_pattern_filter`), the command scan of `render()`, `applyMaterialUniforms` (`u_alpha_hash`).

### Realism round 2 (branch `feat/photoreal-engine-2`, 2026-11-13): glass, rain, banding, sky SH, grime

Same rules as round 1: procedural, backend-agnostic, D3D12 SM6 + D3D11 hardware tests, default frames byte-identical (hashes of 3 frames x 2 settings equal
to the v0.105.0-kit base on both backends), everything opt-in.
(a manual look script: facade with window cells, two glass panes, ledges, wet street; "after" turns the options below on).

- **Glow banding (the rings round point lights)**: cause = 8-bit quantisation of the slow halo gradient; the finish pass dithered by only `deband` steps and the games asked for 0.5
  (measured on a bloomed lamp in the dark, 512 px: 67 px bands without dither, 0.5 left runs of 5-7 px, 1.0 left one, 2.0 none). `VioImageChain::debandAmplitude()` now raises any
  `ImageLook::$deband >= 0.05` to at least 1.5 steps (TPDF); below 0.05 the value is kept (0.0001 = chain without dither). With 0.5 the longest run is now 3 px. `VioGlowBandingTest`.
  The halo needs the FP16 scene target (`VioRenderer3D::hdrSceneActive()`); without it (OpenGL, `hdr` off) the tonemapped lamp stays
  below the bloom threshold, so the test is skipped there.
  This changes frames only where a game had set a deband between 0.05 and 1.5.
- **Glass**: `Material::$glassReflection` / `withGlassReflection($amount)`: the environment (sky, horizon, the sky cube) reflected in a pane with `$glass` set, by Fresnel, added at full
  strength (divided by the pane's alpha so the blend does not thin it). Pane region brightness over a dark back wall: 125k -> 306k at a grazing angle. It reflects the sky/environment
  only, not the street (no SSR on transparents, no probes). `Material::$windowRoom` / `withWindowRoom()`: interior mapping for the lit-window look: the view ray enters a box the size
  of the cell (depth max(2.6 m, 1.15 x cell height)) and takes the colour of back wall, side walls, floor or ceiling, shaded from per-cell seeds (paint, picture, furniture block, curtains,
  ceiling lamp); lit cells glow warm or cool by the cell's lit variation, dark ones show a faint night blue; parallax follows the view; `windowVary` makes identical quads differ.
  Spread of brightness inside a cell 42 vs 19 for the flat look; 10 of 16 cells lit, 5 dark. Dirt/fresnel tint of `$glass`/`$glassDirt` is unchanged. `VioGlassRoomTest`.
- **Rain on walls and props**: `SetGroundWetness(..., float $wallWetness = 0.0)`: vertical surfaces soak with the same wetness - paint darkens, the film smooths, and the wet runs
  in vertical streaks (two noise bands, long in Y, darker and glossier). Ground puddles and ripples are the ones that were already there (`rainSoak`, `rainRipples`). 0 = walls stay dry as
  before. Wall mean 204 -> 191.6, column spread 0.41 -> 3.22 on a plaster wall. `VioWallWetnessTest`.
- **Sky SH**: `SetSkyAmbient(gain, groundBounce, bool $fromCubemap = false)`: with `fromCubemap` the six faces of the environment cube the renderer draws for `SetSky` are read back once per
  sky change (`vio_read_render_target`, 128 px, every 8th texel) and projected to second-order spherical harmonics (`Rendering\SphericalHarmonics::fromCubeFaces`, nine colours, cosine
  convolution and gain folded in, uploaded as `u_sky_sh0..8`, mode 2 of `flatOrSkyAmbient`). So clouds, haze and sun glow tint the ambient, not only the three gradient colours. The cube is
  an 8-bit LDR image (the sun disc is clipped; the sun stays the directional light's). Face orientation verified on D3D12 and D3D11 (grey sphere: top r/b 202/222, bottom 222/193). Needs
  backend render-target cubemaps, else the three-colour ambient. `SphericalHarmonicsTest`, `VioSkyShAmbientTest`.
- **Grime**: `Material::$grime` / `withGrime($amount)` (opt-in, default 0) times `Command\SetGrime($amount)` of the frame: dirt gathers in creases (curvature from screen derivatives of the normal),
  dark brownish streaks run down walls (world-position noise, so any UVs), and edges that turn sharply wear lighter and rougher. A material that did not opt in, or a frame without SetGrime, is
  bit-identical to before; aged plaster mean 184.8 -> 174.3 with streaks. `VioGrimeTest`.
- Touched renderer places: command scan of `render()` (`SetGrime`, `SetSkyAmbient`), `updateEnvironmentCubemap()` (+ `readSkySh()`), `uploadFrameUniforms()` (`u_sky_sh*`, `u_grime_amount`, `u_rain_walls`),
  `applyMaterialUniforms` (`u_window_room`, `u_glass_reflect`, `u_grime`), `VioImageChain::debandAmplitude()`.
- NOT done: reflection of the street/buildings on glass (needs SSR or probes on transparents), a wall-wetness splash zone near the ground, edge wear from true convexity (the curvature test is sign-less),
  interior rooms with their own window light spilling onto the street.

Merged with the persistent instance buffers (
elease/v0.105.0-rc): every shadow draw tuple carries the first instance in slot 5, so cascade culling, the VAT shadow draws and the static cache draw buffer-backed batches too. Not covered yet: DrawMeshInstanced::fromInstanceBuffer() and InstanceBufferSink::drawCommand() take no shadowOnly/shadowStatic/shadowMaxDistance/shadowClass (set them via 
ew DrawMeshInstanced(...) named arguments), and static cache or multiview together with persistent buffers has no test of its own.

### Sun shadow cascades (branch `feat/shadow-cascades`, 2026-11-14): layout, per-cascade culling, caster flags, VAT, static cache, multiview

`GraphicsSettings::$shadowCascades` (`Quality\ShadowCascades`, one value object, saved in `graphics.json` only when it differs from the default).
`VioRenderer3D` only; GD ignores it. Defaults render exactly as before: 6 frames (Low and Medium, WARP D3D12) hash-identical to the
commit before the branch (`ddeb302`). A change rebuilds the targets at the next frame boundary, never mid-frame.

- **Layout:** `halfExtents` (default `[15, 50, 150]`, normalised: positive, ascending, at most **3** - the mesh and froxel shaders sample three
  depth maps on units 6/8/9; a fourth would need array sampling, not done), `resolutions` per cascade (0 = the shadow tier; an own resolution also
  snaps the cascade centre to its own texel grid, the rest keeps the historic 2048 grid), `honourShadowDistance`. `GraphicsSettings::$shadowDistance`
  has always been 50 in every saved file and was never read: it caps the cascades only when `honourShadowDistance` is on (the first cascade that
  reaches it shrinks to it, larger ones go; a larger distance changes nothing). Spare shader samplers (fewer than 3 cascades) get the dummy depth map.
  `VisibilityService` still classifies shadow casters with the default 150 m volume (`SunCasterVolume::DEFAULT_ORTHO_SIZE`) - not wired to the layout.
- **Per-cascade culling** (`perCascadeCulling`, default on, image unchanged): `InstancedBatchCuller::cascadeMask()` tests a batch against each
  cascade's own light volume (`SunCasterVolume::planes()` with that cascade's snapped centre) and `collectShadowDraws()` hands each cascade only
  its batches. `minCasterTexels` (per cascade, default off): a batch whose first instance spans fewer texels of that cascade is not drawn there.
  Counters: `VioRenderer3D::shadowCascadeDrawStats()` (draws / instances per cascade of the last sun pass), `InstancedBatchCuller::cascadeCullStats()`.
- **Caster flags:** `DrawMeshInstanced::$shadowOnly` - a massing proxy that only the shadow passes see; camera, G-buffer, prepass, mirrors, minimap and
  the ray-traced scene skip it (unlike `DrawMesh::$shadowOnly`, which a mirror still draws: hidden body). `$shadowMaxDistance` (both commands, metres
  from the shadow camera, 0 = none; whole-batch, nearest point of its sphere counts) and `$shadowClass` (int; `ShadowCascades::$classMaxDistance`
  maps class -> metres; the stricter limit wins) replace twin commands. Sun cascades only. `$castShadows` is untouched.
- **VAT casters** (`vatCasters`, default off): baked-crowd materials cast the shadow of the pose they are drawn in, through `shadow_vat`
  (`shadow.vert` with `PHPOLYGON_VAT`: the frame fetch of `mesh3d.vert`, instance params from the matrix's w components, sampler-less texture on
  `VAT_SLOT` where `vatMode()` says so). Off = old behaviour: an instanced VAT batch casts its REST-pose mesh (not "no shadow"), a single VAT
  `DrawMesh` casts nothing. Sun cascades only (local lights keep the old behaviour).
- **Static cache** (`staticCache`, default off; `staticCacheAngle` 1 deg, `staticCacheCell` per cascade, default a quarter of the half extent;
  `staticCacheStagger` max cascades rendered again per frame): `DrawMesh::$shadowStatic` / `DrawMeshInstanced::$shadowStatic` casters go into a cached
  depth map per cascade. Every frame the cascade is cleared, the cache is copied in (`shadow_copy`: fullscreen quad, `texelFetch` + `gl_FragDepth`,
  depth test LEQUAL on a target cleared to 1.0 - php-vio has neither a depth copy nor an ALWAYS depth function, and needs neither) and only the other
  casters, skinned and baked casters are drawn on top. While the cache is valid the cascade keeps its snapped cell centre and the sun direction it was
  rendered for (shadows lag the sun by at most `staticCacheAngle`; the cascade covers up to half a cell less around the camera). Re-rendered when:
  the static set changed (same arrays / same Mat4 objects / same command = unchanged; a new Mat4 object counts as a change), the camera left the cell,
  the sun turned past the angle, `invalidateStaticShadows()`. `staticShadowCacheStats()` says what was rendered. A caster that is edited in place
  (same objects, other values) is not seen: call `invalidateStaticShadows()`.
- **Multiview** (`multiview`, default off, not with `staticCache`): all cascades in ONE pass per caster (`shadow_mv`: `view_count` = cascades,
  `gl_ViewIndex` picks the matrix, layered depth target bound with `VIO_RT_ALL_LAYERS`), then each cascade copies its layer (`shadow_copy_layer`).
  Needs `VIO_FEATURE_MULTIVIEW`, layered render targets, depth sampling, equal cascade resolutions; any failure falls back to the loop for good.
  Every caster goes through every view on the GPU (no per-cascade culling there). `multiviewShadowActive()`.
- **Measured** (2026-11-14, WARP D3D12 software adapter, php-vio 2.44.1 and 2.45.0-dev DLL; the machine was at ~97 % CPU load from other work, and the
  same configuration varied about 3x between runs, so only the draw counts are robust and the times are alternating-run medians to read as ratios;
  script outside the repo, 600 static batches x 20 instances, 78 % of them 50-150 m out, `PHPOLYGON_PROFILE=1` sections):
  - per-cascade culling: shadow draw calls per cascade `[601,601,601]` -> `[151,297,601]` (-42 %); `shadow.draw` 5.36 -> 2.31 ms (first run) and
    1.63 -> 0.98 ms (second run, other load), `collect` +0.8 ms (7.35 -> 8.14), `submit.shadow` 14.26 -> 11.75 ms. `minCasterTexels` 12/12/12
    dropped nothing in that scene (every instance is larger): no benefit shown, the limit needs a scene with small props.
  - static cache: draws `[151,297,601]` -> `[1,1,1]` (only the mover), `shadow.draw` 1.61 -> 0.20 ms, `submit.shadow` 9.58 -> 5.74 ms, `collect` 7.38 -> 4.86 ms.
  - multiview vs the culled loop: draws 1049 -> 601 in one pass, `shadow.draw` 0.98 -> 0.64 ms but `submit.shadow` 5.85 -> 6.08 ms on 2.44.1 (no
    win) and 5.64 -> 5.24 ms on 2.45.0; against the unculled loop 1.63 -> 0.69 ms. Nothing here says it beats culling on a CPU-bound hardware frame.
  - VAT casters (500 / 1000 instances x 25 / 50 batches): `shadow.draw` +0.10 ms, whole `renderToImage` +6 % / +8 % (53.5 -> 56.9 ms, 91.6 -> 99.3 ms);
    hence default off.
  GPU time is NOT measured: WARP is a CPU rasteriser and the owner's GPU was in use.
- **Image tests:** cache-on / multiview against the plain loop differ by 0 pixels (threshold 40 per channel) on WARP, against shadow areas of 487-700 pixels;
  `assertSameShadows()` allows 5 % of the area and demands the area be above 300 pixels. With the copy pass disabled (`copyStaticShadow()` /
  `copyShadowLayer()` returning at once) the same tests fail with 237-342 differing pixels: they do see a missing or misplaced copy.
- **Default render:** a manual capture (`shadow_capture.php`, 3 frames each at Low and Medium, 160x96, WARP D3D12), hash-identical to `ddeb302` after items 1, 2, 4 and 6 - not a repo test, no spot/point light in it.
- Tests: `ShadowCascadesTest`, `InstancedBatchCullerCascadeTest` (no GPU); `VioShadowCascadeConfigTest`, `VioShadowCascadeCullTest`,
  `VioShadowCasterFlagsTest`, `VioShadowVatTest`, `VioShadowStaticCacheTest`, `VioShadowMultiviewTest` (`native-gpu`, shared harness
  `ShadowRenderHarness`: one renderer per class, shader cache on disk so a run takes seconds instead of minutes on WARP).

### Body template building blocks (branch `feat/body-template`, 2026-11-13): subdivision, adjacency, landmark warp

Pure CPU, deterministic, no static state (thread-safe: share the immutable objects, call from workers), game-agnostic. For a quad-dominant template body mesh
that is warped per spec and smoothed by subdivision. Tests `CatmullClarkTest`, `LandmarkWarpTest`.

- `Geometry\PolyMesh(array $positions, list<list<int>> $faces, ?array $uvs, ?list<list<int>> $faceUvs, array<string,float> $creases)`: polygon faces (3+ vertices), UVs on their own
  vertex list with their own face indices (a UV seam = two faces sharing a position but not a UV vertex), crease sharpness per edge (`PolyMesh::edgeKey($a, $b)`; 1 = sharp for one
  level, `INF` = always: lid margins, nails, fingertips). `withCreases()`, `withPositions()` (same topology, e.g. a warped template), `toTriangles(): MeshData`.
- `Geometry\CatmullClark::subdivide(PolyMesh, int $levels = 2 (0..3), bool $stencils = true): SubdivisionResult`. Pixar semi-sharp rules (dart / crease / corner vertices,
  fractional sharpness blends, sharpness minus one per level), boundary and non-manifold edges are always sharp. UVs are subdivided as a mesh of their own over the same faces (the seam is
  its boundary, so it stays a line) and the output mesh is split along it; positions stay watertight (`MeshCleanup::topology` of the result: 0 open, 0 non-manifold, 0 flipped on
  the test cube and a 3000-quad torus with seams). Normals are smooth over the surface and split at edges that are still sharp after the last level; tangents (xyz + handedness w) from the UV
  derivatives. A boundary vertex with exactly two boundary edges follows the cubic boundary curve (a rim); pin a corner with three creases or accept it moving inward.
- `SubdivisionResult`: `$mesh` (MeshData), `$levels`, `$baseVertexCount`, `$vertexCount` (position vertices), `$stencilIndex` / `$stencilWeight` (every subdivided position vertex as a combination
  of base vertices, weights sum to 1), `$outputToVertex` (mesh vertex -> position vertex; UV seams and hard creases duplicate vertices). Base vertex i is subdivided vertex i at every level.
  `interpolate(array $baseValues, int $components = 1)` carries any per-base-vertex attribute (skin weights, region labels, landmarks) to the subdivided vertices;
  `interpolateOutput()` per mesh vertex; `positions($basePositions)` / `outputPositions()` re-smooth DEFORMED base positions without subdividing again (the stencils depend on topology and
  creases only).
- `Geometry\MeshAdjacency::of(PolyMesh)` / `new MeshAdjacency($faces)`: `edgeFaces()`, `facesOfEdge($a,$b)`, `facesOfVertex()`, `valence()`, `neighbours()`, `boundaryEdges()`, `boundaryLoops()`,
  `nonManifoldEdges()`, `isClosedManifold()`, `quadRatio()`; `MeshAdjacency::quadsFromTriangles(MeshData, float $maxAngleDegrees = 25): PolyMesh` pairs triangles that share an edge into quads
  (nearly coplanar, most regular first, winding kept) for meshes that arrive triangulated.
- `Geometry\LandmarkWarp::fit(array $source, array $target, string $kernel = 'tps' | 'cubic', float $regularization = 0.0)`: radial-basis warp (biharmonic thin-plate kernel phi(r) = r, or r^3) with an
  affine part; solves the dense (N + 4) system once (LU with pivoting), `apply(array $positions)` / `point(x,y,z)`; `regularization > 0` relaxes the interpolation for noisy targets; throws on fewer
  than 4 or degenerate (coplanar, coincident) landmarks. Warp the BASE template, then subdivide or use the stencils: applying it to the subdivided surface costs 16x more vertices.
- `Geometry\TemplateDeformer($template, ?MorphTargets $shapes)->deform(array $shapeWeights, ?LandmarkWarp $warp): PolyMesh`: linear blend of sparse shape deltas (`MorphTargets`), then the warp.
- Measured (2026-11-13, PHP 8.5.5 without JIT, this host, 3 runs): a closed 3000-quad torus with UV seams: 2 levels with stencils, UVs and tangents 1.23 s median (1.06 s without stencils) ->
  48,000 position vertices, 48,441 mesh vertices, 96,000 triangles, peak 310 MB; 1 level 0.26 s; 3 levels (no stencils) 4.8 s, 192,000 vertices, 631 MB; `MeshCleanup::topology` of the 2-level
  result 0.70 s; re-smoothing new base positions through the stencils 0.10 s. RBF with 300 landmarks: fit 0.38 s (thin-plate) / 0.39 s (cubic), apply to 20,000 vertices 1.21 s / 1.25 s.
  Subdivide on a worker (`RuntimePool`) and cache per spec hash; re-smooth with the stencils per variation.

---

## Humanoid figures — one shared part kit (`PHPolygon\Character`)

Figures are built from shared part meshes `<prefix>_<part>` (default `char_*`), placed as FLAT parts (no skinning, no bone
hierarchy), so every figure batches into one instanced draw per part and material. The engine holds the body, the rig, the
motion and a NEUTRAL head; a game passes its look as a spec and ALWAYS its own material ids.

```php
$spec = new HumanoidSpec(head: new HeadSpec(...), face: new FaceSpec(...));   // BodyDimensions, BodyProfiles, HairSpec, Stance
$kit = (new HumanoidKit($spec))->withPart('backpack', fn (HumanoidSpec $s) => $mesh);   // extra or replaced parts
$layout = new HumanoidLayout($kit, $contactShadow);        // optional ground FigurePart (name 'Shadow'), listed first
$parts = $layout->parts(['chest' => 'a', 'shirt' => 'b', 'skin' => 'c', /* ... */]);     // role => material id; no entry = not worn
(new FigureStance($layout))->standingTransforms($anchor, $yaw, $soles, $headYaw);       // world poses, footing on uneven ground
(new FirstPersonBodyBuilder($kit, $materials, height: 1.8, attachments: [...]))->build($builder);
exit(KitBaker::run($argv, $kit, $assetDir));               // editable <id>.mesh.json (--force, --only=, --list, --check, --out=)
```

- **Frames:** the kit faces +Z; yaw 0 = facing -Z (`FigureStance::YAW_UNROTATED` = pi). The first-person body faces -Z, so
  its asymmetric parts carry `restYaw` pi. `_l` / `_r` are the figure's OWN sides: its left is +X, so **side -1 (kit -X, part
  index `_0`) is the figure's right**. A left mesh is the mirror of the right one.
- **Socket contract:** limb meshes have the origin at the top joint and hang to -length; masses are centred; head-frame parts
  share the head's origin. Placement uses `BodyDimensions`, never the mesh. `SocketContract::violations()` checks an authored
  asset. `HumanoidKit::id()` never overwrites a registered mesh, so assets registered before the build win.
- **One prefix = one spec.** `MeshRegistry` is global and first registration wins; a second look needs its own prefix.
- **Walking:** `HumanoidWalker` + `HumanoidWalkSystem` (after NavigationSystem, before Transform3DSystem) with an optional
  floor sampler; `HumanoidGait::pose()` is the pose alone. `isFrozen()` is the hook for inactive figures.
- **Planted feet (opt-in):** `new HumanoidGait($spec, plantedFeet: true)` / `HumanoidWalkSystem(..., plantedFeet: true)`:
  `PlantedGait` rolls the stance foot (heel, flat, ball) so its contact edge never moves, swing forward-only with lift, IK
  for the legs. Phase must be tied to distance: `phase += metres * $gait->strideRate()` (the system does it; short legs get a
  higher rate); `rootLift()` is the hip dip (the system's floor sampler gives it by itself); `$move` < 0.25 fades to rest.
- **Hauling — push, pull, carry (`Component\HumanoidHaul` + `HaulRig`):** component on the figure root; both hands go
  to two grip sockets (the hand CENTRE lands on the grip) by two-bone IK, the upper body leans about the hips, the head
  stays level. Legs, feet and root height are the gait's, unchanged (`HumanoidHaulWalkTest` compares them frame by
  frame). Only transforms move: same parts and meshes, so instancing is unaffected.
  - Frame: figure root (+Z forward, +X = the figure's own left); `rightGrip` is `Hand_0` (-X). `worldSpace: true` =
    world positions, updated by the game before the walk system runs.
  - `HumanoidHaul::push($gripWidth, $gripHeight, $gripForward)`, `pull($gripWidth, $gripHeight, $gripBehind)` (walking
    forward, load behind; walking backward against the velocity is not supported), `carry($boxSize, $boxCentre, $body)`
    (grips on the box's side faces). Lean, `elbowPole` and every number are the caller's to change.
  - `groundRelative` (push, pull): grip height is above the floor, so it does not dip with the hips. A child
    `<figure>_Load` (system parameter `loadPart`) is moved against the same bob: hang the cart under it, in the same
    frame as the grips. Without it the game places the load itself; a box carried in front is a plain child of the root.
  - `weight` 0..1 eases from the gait's arms to the grips; 0 or removing the component puts every part back.
  - Extra parts the game put on the upper body lean via `extraUpperBodyParts: ['backpack']`.
  - Out of reach the arm stretches toward the grip; `HumanoidLayout::armReach($side, $grip)['reach'] > 1` tells.
  - Standing figures: `FigureStance::standingTransforms(..., haul: $haul)`; `FigureFacingSystem` passes the
    component through when it turns a figure. A figure built from `HumanoidLayout::parts()` without either shows
    hanging arms until one of them runs. The first-person body has no haul pose.
  - **The walk system owns these transforms while a haul is active** and rewrites them every frame: the arm parts,
    Torso, Neck, Deltoids (they follow the upper arm half way), Head and the head-frame parts (rotation = rest, so a
    head turn written by another system is lost), `<figure>_Load` (animate wheels or a tilt on its CHILDREN) and the
    extra upper body parts.
  - Drawing: `Renderer3DSystem` re-reads world matrices every frame, so batched part entities stay one instanced draw
    per mesh + material (`HumanoidHaulDrawTest`). A game collector that caches the matrices of static figures must keep
    the upper body parts live too, not only the limbs.
  - Limits: no wrist joint (the hand takes the forearm's twist); `groundRelative` measures from the floor under the
    root, not under the grip, so it is off on slopes; the round shoulder of the kit still shows when an arm reaches far
    back.
- **First person:** `FigureBodyPart` + `FirstPersonBodySystem($driverClass)`; the game's look component implements
  `BodyDriverInterface`. `showHiddenParts` for views from outside. Its gait is not the walker's gait.
- **Facing:** `FigureFacing` + `FigureFacingSystem($stance, $activeFigureClosure, $viewerComponentClass)`; hooks
  `lookRange()`, `onWake()`, `onSleep()`, `onPosed()`. The system queries exactly `FigureFacing` and `FigureBodyPart`
  (a game's old class name needs a `class_alias`, not a subclass).
- **Preview:** `Testing\FigurePreview` gives fixed studio views (`shots()`, `eyeShots()`, `declareStudio()`, `aim()`); the
  caller captures.
- `PHPolygon\Animation` (`PoseRig`, `PosePlayer`) is the keyframe player for work and idle clips; the gait and first-person
  kinematics here do not use it.
- **Merged rest pose (`HumanoidLayout::merged()`):** for a figure that stands still, the 25 parts fuse into one mesh per
  material and shadow flag (11 groups with the usual role palette, 8 naked) and the figure is as many entities as there are
  groups. `$layout->merged($materials, $armPitch, $elbowBend): MergedFigure`; roles that share a material id share a mesh,
  roles without an entry and the ground part are left out; parts that cast no shadow (the face) never share a mesh with
  casters. Per group: `MergedFigureGroup::$meshId` (content-addressed `<idPrefix>_fig_<hash>`, so another pose, spec or
  asset is another id and `register()` never leaves stale geometry), `$materialId`, `$castShadows`, `$parts`, `mesh()`.
  Draw each group as one entity at the figure's root transform (`MeshRenderer`, `batchable: true`: figures of one look still
  share one instanced draw per group). `MergedFigure::anchor('Hand_0')` gives the rest frame (position, rotation) of any
  layout part: the sockets for a weapon or a garment. A merged figure cannot walk, haul or turn its parts: those systems
  address parts by name, so animated figures stay on `parts()`, or are merged skinned (next bullets but one). One mesh holds ONE material (`MeshRenderer` has one
  `materialId`, `MeshData` no vertex colours or sub-meshes), hence a group per material unless a surface palette is used (next bullet).
- **Surface palette (one entity per figure):** `SurfacePalette::of([$key => new PaletteEntry($albedo, $roughness, $metallic, $emission)])`
  or `SurfacePalette::fromMaterials([$materialIds])` (reads albedo, roughness, metallic, emission of registered materials; refuses
  what `canCarry()` refuses: transparent, cut-out, textured, non-default shader). `$palette->install($textureManager, 'id')` loads
  an albedo (sRGB where the backend has it), an ORM and, when an entry glows, an emission texture (4x4-texel cells, `id_albedo`,
  `id_orm`, `id_emission`) and registers the material `id`; do it before the renderer warms its shaders. `$layout->merged($materials,
  palette: new PaletteBinding($palette, 'id', unifyShadows: true))`: parts whose material id is a palette key join ONE mesh whose
  vertices carry the UV of their cell centre (constant per part); other parts keep their group. `unifyShadows` lets the face parts
  (no shadow) join the casters; the mesh then casts as a whole. No vertex attribute, no renderer change: the shader multiplies the
  albedo texture, the ORM G / B and the emission map at the mesh UV; the material reads mip 0 (`mipBias` -16), so a cell never
  bleeds. The material keeps roughness 1 / metallic 0 (metallic 1 only with a metallic entry), so a program that leaves the ORM
  map out draws the figure matte, not as a mirror. Not per entry: SSS, clearcoat, sheen, normal patterns (they read the UV); the
  forward-path `gbuffer.frag` and ray-traced hits read the constants (see "Material maps"). Without a palette `merged()` is
  unchanged (`PaletteMergeTest::testWithoutAPaletteTheMergeIsUnchanged` pins the mesh ids). Measured (box kit, 25 parts per
  figure, 5 figures, `Renderer3DSystem` + `NullRenderer3D`, 2026-12-21): per material 55 entities / 55 draws, palette 5 / 5.
  GPU: `VioSurfacePaletteTest` max byte difference to one material per entry 2 near and far (headless vio, hardware adapter).
  Real figure (25 parts, 15,296 triangles, 11 groups against 1) in the real renderer, D3D12 on the NVIDIA adapter, 512x512, sun with
  High shadows, near and far, forward path and SSAO + SSR G-buffer path (2026-12-21): max 1 level, 0 pixels over 8 levels. Ray-traced
  shadows and reflections were not testable (no ray queries on that run) and the ORM-map-left-out fallback was not rendered; both
  stay as documented above.
- **Merging off the main thread:** `$layout->mergeRequest(...)` resolves the kit meshes on the calling thread (authored
  assets win) and packs them into plain data; `FigureMerger::merge($request->payload())` is a pure function of that
  payload (no registry, no kit), `FigureMerger::job` is the `AsyncJobPool` handler (`'PHPolygon\Character\FigureMerger::job'`),
  `$request->finish($packedMeshes)` reads the answer. Same bytes for any number of workers (`MergedFigureTest`); without
  `parallel` run `$request->run()`. Merging took 11-23 ms per full figure (median of 9, three runs on a busy machine, 2026-12-21; `benchmarks/humanoid-merge.php`); building the
  kit meshes (about 4 s, nearly all of it the hand) is what costs, so build them once and merge per look.
- **Skinned figure (one entity that walks, aims and idles):** `$layout->merged($materials, palette: $binding, skinned: true)`
  gives the SAME meshes (same vertices, same order: the mesh bytes are equal, `SkinnedFigureTest::testTheSkinnedMeshIsTheUnskinnedMeshWithWeights`) with joint weights on the
  skeleton of `Character\HumanoidRig::forSpec($spec)`. The groups live in the `SkinnedMeshRegistry` (`$figure->register()`, ids
  `<prefix>_skin_<hash>`, bounds that hold every pose from `HumanoidRig::bounds()`), and ONE `$figure->skinnedRenderer()`
  (`SkinnedMeshRenderer`, a part per group) on the root entity draws all of it: one entity with a palette (one `DrawSkinnedMesh`), one
  entity and one command per material without. The pose comes from a `PosePlayer` on the rig id (no bindings: `PosePlayerSystem` keeps
  `rawPose`, `SkinnedMeshRendererSystem` builds and shares the palette) or from `SkinnedMeshRenderer::setPalette()`. Default `merged()`
  is untouched (`SkinnedFigureTest::testTheUnskinnedMergeIsUnchanged` pins the ids of plain, palette, naked and low-detail merges).
  ```php
  $spec = new HumanoidSpec();                                   // or ->asNaked(), ->withDetail(...): the rig and its bind are the same
  HumanoidMotion::document($spec)->register();                  // rig 'humanoid' + clips 'humanoid/idle', '/walk', '/walk_planted', '/aim'
  $figure = $layout->merged($materials, palette: $binding, skinned: true)->register();
  $e->attach($figure->skinnedRenderer());
  $e->attach(new PosePlayer('humanoid', [], 'humanoid/walk'));  // speed: HumanoidMotion::walkSpeed($spec, true, $metresPerSecond)
  ```
  - **Rig** (17 joints, FK order): `pelvis` > `spine` > `chest` > `neck` > `head`; `chest` > `shoulder_r|l` > `elbow_*` > `wrist_*`;
    `pelvis` > `hip_*` > `knee_*` > `ankle_*` (`_r` = the figure's right = layout index 0). Derived from the spec's `BodyDimensions` and
    `Stance` only, never from the parts worn: naked, dressed and every detail level share names and inverse bind, so one palette fits
    all of them and `registerLods` between detail levels works. The rest rotations are the layout's (shoulder = arm abduction, elbow =
    relaxed bend), so the figure must be skinned at the spec's rest pose: `merged(skinned: true)` throws for `armPitch` / `elbowBend`
    (pose arms with the rig). Fingers are opt-in (below); by default the rig has no finger joints and the hand is one mesh.
  - **Weights: rigid (default) or soft.** `merged(..., skinned: true, weights: HumanoidSoftWeights::SOFT)` (also on `mergeRequest`,
    `mergeRequestPacked` and `FigureSkin::forSpec($spec, $weights, $fingers)`: a caller that builds `FigureMergeRequest::of()` itself passes the
    mode there). Rigid stays the default; its payload, ids and bytes are the old ones (pinned on the real kit: payload, mesh ids and
    packed/joint/weight hashes of full, naked, medium and low). The id of a soft or fingered figure is content-addressed, so the bake cache
    key changes by itself. Soft weights come from the vertex's REST POSITION against the rig (`HumanoidSoftWeights`), not from the part's
    name: a part starts on one joint and a list of links moves a smoothstep share of its weight to the next joint across a plane at the
    joint (waist, neck, hip, shoulder, elbow, wrist, knee, ankle). The same place gets the same weights on every part that covers it (Deltoid
    and Arm, Hip and Leg), so overlapping parts stay together. Garment parts (`Torso:jacket`) follow their base part; face parts, hair and
    cap stay rigid. At most 4 influences, normalised, heaviest first. The zones are narrow (a few cm): a linear blend shrinks what lies
    between two joints (the distance from the rotation axis scales with sqrt(1 - 2w(1-w)(1-cos a)), 0.5 at w = 0.5 and 120 degrees), which
    is why a 50/50 blend is out. Measured on the default kit (2026-12-21), mean radius about the joint, posed/rest: deltoid 0.91 (arm
    forward 90), 0.82 (arm raised 150); arm at a 120 degree elbow 0.83, forearm 0.91; hip 90 degrees leg 0.96; knee 120 degrees shin 0.92.
    Deltoid VOLUME 0.73 at 150 degrees, 0.86 at 90 (the 50/50 cap lost 65 % of its radius). Seams between touching parts open up to 16 cm
    rigid (Deltoid-Arm at 150, Hip-Leg at hip 90, Leg-Shin at knee 120, Torso-Hip at a twist) and stay within 1.5 cm soft, except Hip-Leg at
    hip 90 (3.6 cm max, p95 1 cm). Known limits: a small crease at a bent elbow (no twist or half-angle joint: that needs derived joints in
    `PoseRig`), and the deltoid still narrows with the arm fully raised. The weights are computed inside `FigureMerger` from the payload
    (float32 rest positions and the placement matrix), so the worker path gives the same bytes (`SoftWeightsTest`). A soft payload carries
    `softSkin` (placement => start joint and links) and an empty `skin` entry for that placement; a rigid payload has no `softSkin` key.
  - **Fingers (opt-in):** `FigureSkin::forSpec($spec, $weights, true)` / `merged(..., fingers: true)` appends 30 joints AFTER the 17 (47 in
    all; the first 17 names and indices never move): per hand five digits x three joints, `<thumb|index|middle|ring|little>_<1..3>_<r|l>`,
    parent `wrist_*`, rest rotation identity, offsets from `HandShape::relaxed()` (the rig follows the hand's length and thickness). A
    fingered figure needs the fingered rig (`HumanoidRig::forSpec($spec, true)`, `HumanoidMotion::document($spec, 'humanoid', true)`):
    `paletteFor` of the 17-joint rig throws for it. `HandMesh` is ONE seamless skin, so the hand is weighted by position: each digit's links
    limit their influence to a cylinder around the digit's own polyline (a curled fingertip is far from the first segment's line; limiting by
    that line alone shredded the fingers on the first render), the web between fingers is shared. Rigid weights + fingers: the hand starts
    on the wrist and the fingers follow with hard steps. `HumanoidHands::grip($spec, $side, $radius)` / `open()` / `relaxed()` are pure
    functions returning finger rotations (joint name => `Quaternion`): the segments follow chords of a circle of the cylinder's radius plus a
    pad, the thumb swings in first; `gripCenter()` / `gripAxis()` give the cylinder's axis point and direction in the wrist frame.
    `HandGrip::cylinder($radius, ?$axis)` / `open()` / `relaxed()` wraps that for `aimPose($spec, $rig, $pitch, $rightGrip, $leftGrip,
    ?HandGrip $rightHand = null, ?HandGrip $leftHand = null)`: with a cylinder the grip target is the cylinder's AXIS, the wrist turns the
    hand onto the axis and sits where the closed fingers lie on the surface (half-step passes, at most 60, stops at 10 microns; both hands of the aim test end within
    2 mm of the axis point and 2.5 degrees of its direction; about 2.6 ms per aimPose with two cylinder hands, PHP 8.5.12, 2026-12-21, so
    quantise the pitch). The hand takes the cylinder's direction with either sign, decided in the first passes. Without the new arguments the pose is
    the old one (`testAimPoseWithoutHandsIsTheOldAimPose`); on the 17-joint rig the wrist turns and no fingers move. `document($spec, $id,
    true)` adds the clips `hands_open` and `hands_grip`. Seen on renders (2026-12-21, RTX 2080, D3D12, 1100x760, no shadows): the four fingers
    wrap cylinders of radius 0.02, 0.025 and 0.03 m without tears, the open hand shows five separate fingers, and both hands of the aim
    scene close on their cylinders. Not good: the thumb does not reach the cylinder (it hangs beside the palm, at 0.02 m under it), there
    are no fingertip pads, and in a close-up of the aim scene the jacket sleeve shows a jagged light line where Deltoid and Arm overlap
    (probably coplanar surfaces of one material; not investigated).
  - **Cost** (`benchmarks/humanoid-soft-weights.php 5 120`, PHP 8.5.12, 2026-12-21, kit meshes built, medians, machine not idle): bake of one
    palette figure, rigid / soft / soft+fingers: full clothed 14.0 / 37.5 / 63.1 ms, medium 10.3 / 28.1 / 53.1, low 5.6 / 16.3 / 26.5, full
    naked 12.8 / 38.0 / 58.5 (the vertex counts do not change). Per frame, update + render CPU: squad of 4 0.475 ms (17 joints, rigid),
    0.454 soft, 0.985 with 47 joints; 200 figures on 8 shared poses 6.0 / 6.1 / 7.4 ms; 200 figures on 200 own poses 23.7 / 23.4 / 50.4 ms.
    Soft costs once at bake time and nothing per frame; fingers cost per distinct pose per frame (palette size), so bring them for near or
    few figures and keep crowds on the 17-joint rig.
  - **Weights, as they were (fully rigid):** Every `FigurePart` is bound 100 % to one joint (`HumanoidRig::influences()`: Hip > pelvis, Torso and
    Deltoid > chest, Neck > neck, head parts > head, Leg/Shin/Foot > hip/knee/ankle, Arm/Forearm/Hand > shoulder/elbow/wrist; the shoulder
    cap stays on the chest as the flat walker's does). No seam is blended: the kit's limb meshes overlap with round ends at the joints
    for exactly this, so a rigid bend looks like the flat-part walker's (a skinned walk is within 2e-4 m of the flat parts,
    `testAWalkingSkinnedFigureMatchesTheFlatParts`). A shoulder cap shared half and half between chest and upper arm was built first
    and thrown out after looking at renders: the linear blend of two rotations that far apart collapses the cap (mean radius about the
    shoulder joint -3 % at the rest aim, -65 % with the arm raised 0.6 rad or more, -1.7 % in a walk; measured on the default kit).
    Seen in the renders of the walk, idle and aim poses (D3D12, RTX 2080): no visible tear at the elbows or knees; with the arm
    raised high the cap stays behind on the chest, as it does on the flat parts. Soft seams would need per-vertex weights by height
    along the limb: not built.
  - **Motion** (`Character\HumanoidMotion`): `walkPose()` = `HumanoidGait::pose()` carried onto the rig by `HumanoidRig::poseFromParts()`
    (rotation `rest^-1 * parentWorld^-1 * partWorld`, a joint translation where the forward chain misses the part, e.g. the planted
    gait's explicit ankles; the hip dip is the pelvis offset); `walkClip()` bakes it to a looping keyframe clip (24 keys; stick or
    planted gait; planted feet only hold when `PosePlayer::$speed` = `walkSpeed()`); `idleClip()` (breathing); `aimPose($spec, $rig,
    $pitch, $rightGrip, $leftGrip)`: both hands on grips in front of the chest by the two-bone IK, pitched about the shoulder line
    (positive = up), head follows by half. Usable range about +-0.6 rad: rendered on the default kit (2026-12-21, RTX 2080, D3D12), +0.6 has the forearms crossing in front of the face, +1.2 puts the hands through the face and head, so the pitch is clamped to `AIM_MAX_PITCH` = +-0.8 rad. `HumanoidRig::layer($walk, $aim)` takes arms and head from the aim
    and legs and pelvis from the walk. Poses from `HaulRig` convert the same way (`poseFromParts`). `document($spec)` returns rig and
    clips (`idle`, `walk`, `walk_planted`, `aim` at pitch 0) as a `PoseDocument`: all keyframes in degrees, so `toJson()` saves a
    `*.pose.json` the editor can load (`testTheBaseClipsAreDataAndRoundTrip`). An aim at a free pitch is a pure function, not a clip:
    set the palette yourself: `$renderer->setPalette(SkinnedMeshData::paletteFor($rig, $raw, $skin->jointNames, $skin->inverseBind))`
    with `$skin = $figure->skin()` (the figure's meshes are packed, they have no `SkinnedMeshData::palette()`); the renderer then ignores
    the `PosePlayer`, so layer the walk's `rawPose` (`$player->rawPose`) with the aim yourself each frame
    (`testAimOverAWalkingPlayerKeepsTheLegsOfTheWalk`). Every distinct pitch is a distinct palette: quantise it when many figures aim.
  - **Anchors in joint space:** `HumanoidRig::jointMatrix($rig, $rawPose, 'wrist_r')` is a joint's root-space matrix under a pose;
    `$figure->jointAnchor($rig, 'Hand_0')` is a rest frame (`MergedFigure::anchor()`) in the joint's space; their product is that frame
    under the pose (`testAnAnchorFollowsItsJoint`: equals `anchor()` at rest and the flat walker's hand under a gait pose). Named
    anchors: `HumanoidRig::anchor($spec, 'hand_grip_r' | 'hand_grip_l' | 'head_top')` (hand centre, top of the skull), `anchorMatrix()` under
    a pose; any other point: the rest frame of a layout part.
    A weapon entity takes `figureWorld * anchorMatrix(...)` each frame.
  - **Worker path:** `FigureMerger::mergeSkinned($payload)` / `FigureMerger::job` (a payload with a `skin` key answers per group
    `[mesh, joint bytes, weight bytes]`, an unskinned one stays a list of strings), bytes identical inline and on any number of workers,
    no registry read (`testTheWorkerPathGivesTheSameBytesWithoutARegistry`). The merge itself never touched a registry; the request
    BUILD did: `mergeRequest()` runs `HumanoidKit::id()`, which builds and registers the kit meshes in the calling thread's registry
    (the hand takes seconds), and `FigureMergeRequest::of()` reads it. For a worker that builds requests: `$kit->packedMeshes()` once
    on the main thread, then `$layout->mergeRequestPacked($materials, $packed, ...)` (`FigureMergeRequest::ofPacked`,
    `HumanoidLayout::geometry($pitch, $bend, registerMeshes: false)`) touches no registry and gives the same payload bit for bit
    (`testARequestFromPackedMeshesNeverTouchesTheRegistry`). `HumanoidSpec` is plain data, a kit with `withPart()` closures is not:
    build those requests on the main thread.
  - **Renderer limits for a figure** (read from the calls in `VioRenderer3D` / `VioSkinnedDraws`, and the rows of the skinned-renderer
    notes above): skinned draws are emitted in the depth prepass, the opaque pass, the transparent pass, the cascade, spot and point
    shadow passes and planar mirrors, and carry previous-frame palettes for motion vectors. Not covered, per those notes and no call in
    the code: the minimap, the ray-traced scene (RT shadows and reflections would not see the figure; not run), meshlets and
    tessellation, `ShaderProfiles`, the non-MRT forward G-buffer SSAO pre-pass. A palette material is opaque by construction
    (`SurfacePalette::canCarry()` refuses transparent), so the transparent-skinned limit does not touch a palette figure.
  - **Measured** (2026-12-21, PHP 8.5.12 CLI, `benchmarks/humanoid-skinned.php 9 150`, two runs of the final weights, dev machine, other work running; the unskinned full bake alone moved 13.4-14.1 ms between the runs):
    full clothed 15,296 triangles / 8,687 vertices, medium 11,104 / 6,509, low 5,780 / 3,458, full naked 14,224 / 8,019. Bake
    (`mergeRequest()->run()`, kit meshes built, palette figure): skinned 14.6 / 14.6 ms against unskinned 14.1 / 13.4 ms (full), 10.4-11.5 / 10.0-10.4
    (medium), 5.7-6.7 / 5.8-6.2 (low), naked full 12.5-13.7 / 12.2-13.1: about 0-1 ms (up to 8 %) for the weights; the rig and its bind take 0.07 ms. GPU vertex data 543 kB per
    full mesh (64 bytes per vertex). Per frame on the CPU, `PosePlayerSystem` + `SkinnedMeshRendererSystem` (no GPU, all poses moving):
    squad of 4 in 4 poses 0.47 ms; 200 figures in 8 shared poses 6.5-7.1 ms (8 palettes solved per frame); 200 figures all in one pose
    3.6-3.9 ms; 200 figures each in their own pose 23.7-25.1 ms (about 0.1 ms per palette solved). The `palettes` stat counts current and
    previous palettes, so twice the poses.
  - **GPU** (`VioSkinnedFigureTest`, D3D12 on the NVIDIA GeForce RTX 2080, headless hardware, 192x192, 2026-12-21): the low-detail naked
    figure with a palette material, rest pose skinned against the unskinned palette mesh: max byte difference 0, forward path and
    G-buffer path with SSAO; walking pose against the CPU-posed mesh: 0; with sun shadows on a floor: 0 (the figure covers about 3,000
    pixels, the walk moves 655 of them). Only that adapter and backend were run.
- **Naked body (base for clothes):** `new HumanoidKit((new HumanoidSpec())->asNaked())` (or `new HumanoidSpec(profiles:
  BodyProfiles::nude(), naked: true)` to keep your own tables). Same part names, order and joints; the garment roles (chest,
  shirt, pants, shoe) become `FigurePart::SKIN`, so a skin material alone dresses the whole body; the shoe is a bare foot in
  the shoe's frame; `BodyProfiles::nude($base)` takes every ring table of `$base` a few percent smaller (never larger, so
  clothes cut for the clothed tables fit over it) and drops shirt and trouser hems. The default stays the clothed look,
  byte for byte. A naked kit has its own mesh ids (`HumanoidKit::idPrefix()` = `char_nude`), so both look kits live in the
  one registry; any OTHER difference in the spec still needs its own prefix.
- **Detail levels (`HumanoidDetail`, `HumanoidSpec::withDetail()`):** `full()` (default, unchanged), `medium()` (75 % of the
  segments, hand 700 + nails), `low()` (50 %, hand 200 + nails, no laces, no face parts in the layout). A level carries its own
  mesh ids (`char_d50_200_0_*`). Measured triangles per figure (`benchmarks/humanoid-merge.php`, 2026-12-21): full 15,296
  (without the cap), medium 11,104, low 5,780; a figure is built once per level. The engine
  does NOT pick a level by distance: `Renderer3DSystem` only drops a mesh below a screen-size ratio, and only skinned meshes
  (`SkinnedMeshRegistry::registerLods`), foliage and grass have distance LODs. The game swaps the mesh ids per figure; a
  `MeshRenderer` LOD list would be an engine addition (see the Gaps line in `src/Character/CLAUDE.md`).
- **Building a look from specs (what a character creator needs):**
  - Skin tone, hair colour, clothes and shoes are material ids per `FigurePart` role (`skin`, `hair`, `shirt`, `chest`,
    `pants`, `shoe`, `eye_white`, `pupil`, `glint`, `mouth`, `hat`): another colour is another `$materials` map in
    `HumanoidLayout::parts()`, no new mesh.
  - Body shape (height, build, proportions, head, face, hair shell) is a `HumanoidSpec`. Every number of
    `BodyDimensions`, `BodyProfiles` (cross-section tables), `HeadSpec`, `FaceSpec`, `HairSpec` is a constructor
    argument. One spec = one mesh prefix, so each body type of a game gets its own `HumanoidKit` prefix.
  - Extra or replaced part meshes: `HumanoidKit::withPart()` (returns a new kit); the game places an extra part itself,
    and `extraUpperBodyParts` leans it with a haul.
  - Not in the engine (build it here, not in a game): named body-type presets (the engine ships one neutral adult
    default, a game keeps its presets as spec factories), a hairstyle library (`HairSpec` is one shell; the strand and
    card hair of `Geometry\HairMesh` / `HairCardMesh` is not wired into the kit), a creator UI (compose `UI\UIContext`
    or `UI\Menu`; `Testing\FigurePreview` gives the studio views).
  - Source of truth for the class list and tests: `src/Character/CLAUDE.md`.

---

## Testing and visual regression testing (VRT)

Three layers: PHPUnit unit tests, headless integration tests
(`Engine(headless: true)` → `Null*` backends), and Playwright-style VRT
against committed snapshots. Test infrastructure lives in `src/Testing/`
(`GdRenderer2D`, `ScreenshotComparer`, `VisualTestCase`,
`NullTextureManager`). Full guide in **`docs/testing.md`**.

```php
class MyGameTest extends TestCase {
    use VisualTestCase;
    public function testMainMenu(): void {
        $renderer = new GdRenderer2D(800, 600);
        $renderer->beginFrame(); /* ... draw ... */ $renderer->endFrame();
        $this->assertScreenshot($renderer, 'main-menu');
    }
}
```

3D scene tests inspect the `RenderCommandList` from `NullRenderer3D` rather
than pixel-comparing (no GPU in CI). Update snapshots with
`PHPOLYGON_UPDATE_SNAPSHOTS=1 vendor/bin/pest`.

### Running the tests

`scripts/test.ps1` (Windows; run it with `pwsh -ExecutionPolicy Bypass -File` where scripts are
restricted) / `scripts/test.sh` (POSIX) run the whole suite in three parts and return one exit code:
1. everything except the groups `gpu` and `timing` in parallel with Pest 5 (`pest --parallel`, `-Processes`, default 6),
2. the `gpu` group (without `timing`) in parallel on the hardware GPU (`-GpuProcesses`, default 6), the
   GPU lock `D:\PhpstormProjects\.gpu.lock` (`PHPOLYGON_GPU_LOCK`) taken once around the whole part,
3. the `timing` group alone in one process.

```
scripts/test.ps1                              # full run
scripts/test.ps1 -GpuProcesses 2 -Filter Geometry
scripts/test.ps1 -Adapter all                 # gpu part on the RTX, then on the Intel iGPU
scripts/test.ps1 -NoGpu                       # without the gpu part
scripts/test.ps1 -RequireGpu                  # fail instead of skipping when there is no hardware adapter
PROCESSES=4 GPU_PROCESSES=2 FILTER=Geometry scripts/test.sh   # POSIX
```

- **Render tests never run on a software adapter locally** (WARP, 'Microsoft Basic Render Driver',
  llvmpipe). `tests/bootstrap.php` sets `VIO_D3D_HEADLESS_HARDWARE=1` (every headless D3D context, also the
  ones tests open with `vio_create()` themselves, stays off WARP); `VioTestContext::create()` skips when it
  nevertheless got a software context; the scripts probe the adapter first and skip the gpu part with a
  message (`-RequireGpu` / `REQUIRE_GPU=1`: fail). With `CI` / `GITHUB_ACTIONS` set the software adapter is used
  as before (`-SoftwareGpu` is only honoured there). `PHPOLYGON_TEST_SOFTWARE=1` lifts the rule for a
  deliberate local run. `PHPOLYGON_TEST_VIO_ADAPTER=<name part or index>` picks the adapter for EVERY
  `vio_create()` call of the run, the tests' own included: `tests/bootstrap.php` loads
  `tests/vio_adapter_shim.php`, which defines a `vio_create()` per test namespace (and the src namespaces that
  open contexts) that adds the `adapter` option when a call sets none (php-vio has no environment variable for
  it). A new namespace that calls `vio_create()` unqualified has to be added to the shim.
- **Adapter option.** `scripts/test.ps1 -Adapter nvidia|intel|all` (`ADAPTER=` in `test.sh`; default `nvidia` =
  the machine's preferred discrete adapter): `intel` runs the gpu part on the Intel iGPU, `all` runs it once per
  hardware adapter, one after the other under one GPU lock each, and reports per adapter. The timing group
  always runs once, on the default adapter.
- **Intel UHD 630** (measured 2026-11-25, php-vio 2.45.0, D3D12, 511 tests, all green, 52 skipped): 2 workers
  8:00, 4 workers 5:58 twice, 6 workers 2:53 and 2:40, 8 workers 2:46 (the first runs also filled the shader
  cache; `VioAutomaticOmissionTest` alone took 267 s cold, `VioNativeUpscalerTest` ~110 s warm). What the iGPU
  lacks, each skipped by a capability probe with a message: mesh shaders (`VioMeshShaderPathTest`,
  `VioBindlessMaterialsTest` mesh path), inline ray tracing (`VioRayTraced*`, `VioRt*`), DLSS (NVIDIA only),
  work graphs (`GpuParticleBurstTest`). The layered point-shadow target (`VioMultiPointShadowTest`) runs and
  passes. Its frame of `VioEngineFrameOrderTest` differs from the RTX one in 2432 of 57600 pixels by at most 15
  per channel (checked by eye, same image) and has its own md5 in the adapter table.
- **References per adapter class.** The GPU tests hold no reference images: they assert measured numbers
  (columns, jump counts, brightness) with margins, and these hold on the RTX 2080 and on the CI software
  adapter alike. A number that differs by adapter goes into a table keyed by `GpuPolicy::adapterClass()`
  (`software`, `hardware-nvidia`, `hardware-amd`, `hardware-intel`, `hardware-apple`, `hardware-other`) and is
  read with `GpuPolicy::reference($table)` (`default` entry as fallback; no entry = no reference: skip or mark
  incomplete, never create one blindly). Tests that assert software-adapter behaviour
  (`VioNativeUpscalerTest` WARP note, `VioRendererUpscalerFallbackTest`,
  `OffscreenWindowTest::testTheSoftwareAdapterStaysAvailable`) skip locally and run in CI.
- GPU part measured 2026-11-25 (RTX 2080, php-vio 2.45.0, D3D12 hardware, 507 tests): 1 process 16:49, 6 processes
  5:03 and 5:06; 8 processes 5:04 (no gain, one timing assertion failed). The longest class
  (`VioNativeUpscalerTest`, ~210-256 s) bounds the part. Runs with 2 and 4 processes landed at 9-11 min only
  because other jobs were using the machine at the same time: take the GPU lock for timing runs.
  Full `scripts/test.ps1`: 8:45-9:06 (against ~48 min serial on the software adapter).
- `#[Group('gpu')]` – every test class that opens a vio context or a window. Each ParaTest worker opens its
  own headless contexts. New render tests get the group; plain `vendor/bin/pest` still runs everything.
- `#[Group('timing')]` – tests with wall-clock limits or child-process liveness; they fail under full
  CPU load (16 processes broke them). A class in both groups runs in the serial part. Tag a new test of that
  kind the same way.
- `native-gpu` and `font-vrt` keep their meaning (pixel baselines of the target GPU, FreeType snapshots).
- Parallel safety: no fixed file, port or temp path shared between tests (use `sys_get_temp_dir()` plus a
  random suffix, as `LogTest` does) and no helper class that lives in another test's file (autoload it
  from its own file under `tests/`). A test that cannot follow that goes into a serial group.
- CI runs `vendor/bin/pest`; the main job runs in parallel, then the `timing` group alone.
- Pest 5 runs on PHPUnit 13: test metadata only as attributes (`#[Group]`, `#[DataProvider]`, `#[Requires…]`),
  no docblock annotations, and no data set with more values than the test takes.

### Anti-patterns

- **Do not** add VRT tests for legitimately animated content. Mask the
  dynamic region or freeze the time source.
- **Do not** commit `*.actual.png` / `*.diff.png` artefacts - they exist
  only on failure and should be regenerated locally.
- **Do not** mix 3D pixel VRT into headless CI - inspect the
  `RenderCommandList` from `NullRenderer3D` instead.
- **Do not** rely on identical pixel output between `GdRenderer2D` and the
  GPU `Renderer2D`. GD is a structural approximation for layout regression,
  not a reference renderer.

---

## Performance profiling

Dev-only profiling: SPX (`SPX_ENABLED=1`), Excimer (`PHPOLYGON_EXCIMER=1`),
PHPBench micro-benchmarks, and a custom frame-loop runner under `benchmarks/`
with CI gating on > 15% p95 regression. Full guide in **`docs/profiling.md`**.

`src/Runtime/PerfProfiler.php` is the engine-wide section facade. With no
extension active, every call collapses to a single bool check, so markers
are safe to leave in shipping code.

```php
PerfProfiler::section('mesh.generate.box', fn() => BoxMesh::generate(1, 1, 1));
PerfProfiler::begin('render3d.flush');
$this->renderer3d->endFrame();
PerfProfiler::end();
```

Standard section names (use the same when adding new markers):
`engine.update`, `engine.render`, `ecs.update`, `ecs.system.<class>`,
`render3d.build_commands`, `render3d.flush`, `render2d.frame`,
`mesh.generate.<id>`, `texture.upload`, `physics.tick`,
`thread.scheduler.send`, `thread.scheduler.poll`, `thread.<name>.wait` (main
thread's own book-keeping — see "Thread scheduler" below for the `thread.*`
family, including the `thread.<name>.<custom>` a subsystem can add itself),
`grass.<part>` (inside `ecs.system.grass`: `visibility`, `benders`, `field_state`, `plan`, `generate`,
`emit` with `emit.cull` / `emit.rebuild` / `emit.resend`, `at_rest`), `visibility.<part>` (inside
`visibility.begin_frame`: `sync`, `classify_view` with `view.planes` / `view.cells` / `view.inside` /
`view.intersected`, `classify_casters`).

`EngineConfig::$devMode` enables the F3 performance overlay
(`src/UI/PerfOverlay.php`). Independent from SPX/Excimer.

**GPU time per pass.** `render3d.gpu` is the whole frame; with an active
profiler `VioRenderer3D` also sets `vio_gpu_timestamp` marks at its pass
boundaries and records `vio_gpu_timings` per frame as `render3d.gpu.<pass>`
(`frame_start`, `shadow`, `envcube`, `gbuffer`, `ssao`, `sdfao`, `sky`, `opaque`,
`transparent`, `contact`, `composite`, `ssr`, `outline`, `taa` | `upscale`, `bloom`, `post`),
also readable through `gpuPassTimesMs()`. A mark ends the section that began at
the previous one, so a pass only marks when it really ran; `frame_start` holds
what ran before the first pass (compute dispatches of particle systems). UI and
present follow the last mark and are the rest of `render3d.gpu`. Without
`PerfProfiler::isActive()` there is no mark at all: on Metal each one ends the
command buffer of its section. Gate: `VIO_FEATURE_GPU_TIMESTAMP` plus the two
functions (php-vio >= 2.31), at most 32 marks per frame. Like
`vio_gpu_frame_time` the values follow the last completed frame.
`VioRendererGpuPassTimingTest` pins it. The mid-pass marks (`sky`, `opaque`,
`transparent`) inside one render target are untested on Metal.

### Frame spike recorder — hitches from shipped games

`Runtime\FrameSpikeRecorder` needs no environment variable: `$engine->frameSpikes`
runs in every game with a visible window and writes to `game.log`. `EngineConfig::$frameSpikes`:
`null` = that default (off in headless and offscreen runs), `false` = off, an instance =
own thresholds or sink, in any mode (no sink given = `game.log`).

```php
$config = new EngineConfig(frameSpikes: new FrameSpikeRecorder(
    sink: $myLog->write(...), floorMs: 33.0, medianFactor: 2.5, ringSize: 240,
    warmupFrames: 30, minLineIntervalSeconds: 1.0, maxLines: 1000,
    alwaysMs: 100.0,   // hard floor, 0 = off (default): judged in warm-up and right after resume()
));
$engine->frameSpikes?->addContext(fn () => ['area' => $area, 'dialog' => $open]); // only runs for a written line
FrameSpikeRecorder::note('save', 1, $elapsedNs);       // from anywhere; with time it can become the cause
$engine->frameSpikes?->suspend(); /* load */ $engine->frameSpikes?->resume();    // nests
```

- A frame = loop start to loop start (`GameLoop` calls `frame()`), so update ticks, render,
  present, events and the FPS cap all count. `Engine::$frameTimesMs` stays render-only (the thermal
  and adaptive controllers read it; `renderTimesMs()` is its explicit name). The whole interval is
  `Engine::frameIntervalsMs()` (last 60, oldest first) / `lastFrameIntervalMs()`, from `GameLoop`: one raw
  sample per loop top (time since the previous top = the whole previous frame); the first sample is the loop's
  start-up (about zero), work before `run()` is in none, a blocking load inside a frame is one long interval
  (the dt clamps do not touch it), and inside onUpdate/onRender "last" is the previous frame.
- `alwaysMs` (off by default, 0.0): a frame at or over it is judged even during warm-up, and `resume()`
  (with it set) starts the first frame after a suspend at the resume call instead of dropping it; that
  partial frame counts only when it reaches `alwaysMs`, its sections/notes restart at the resume call.
- Spike: ≥ max(`floorMs`, `medianFactor` × median of the ring). The median is computed only
  for frames ≥ the floor and at most every 30 frames. Below `warmupFrames` nothing is judged
  (the summary's `max` still shows it). Above the rate limit spikes only count (`suppressed=` on
  the next line, totals in the summary).
- Per frame: ~2 µs and no allocation except `gc_status()`'s array; a frame without a spike
  writes nothing. Measured (2026-10-30, PHP 8.5.5, `benchmarks/frame-spike-onoff.php`, headless
  `Engine::run()`, 10 × 100 000 frames, median delta on/off): 3.2 µs without OPcache, 1.6 µs with
  tracing JIT; phpbench 2.08 µs against 0.12 µs for the empty call sites. D3D12, hardware
  adapter, offscreen, empty scene, 3 × 2 900 frames each: 365-380 against 366-375 µs/frame, inside the noise.
  A written line into a file: 0.25 ms median, up to 5 ms on Windows.

```
[frame-spike] #1 t=2.2s frame=64.66ms limit=33.00ms median=0.26ms cause=update update=63.98ms ticks=1 render=0.30ms present=0.33ms wait=0.00ms other=0.05ms gc=0/0.00ms collected=0 mem=+0.00MB region_change=1 gpu_ms=0.06
[frame-session] frames=8999 played=3.6s p50=0.50ms p95=0.50ms p99=1.00ms max=273.82ms spikes=1 written=1 suppressed=0 causes=update:1 pipeline=2/1.72ms region_change=1
```

- Sections: `update` (ticks, thread send/receive in the pipelined loop), `render`, `present`
  (`renderer2D->endFrame()` + `swapBuffers()`; on php-vio `vio_draw_2d` + `vio_end`, whose submit, GPU
  wait and vsync wait are one call and cannot be told apart), `wait` (FPS cap), `other` (events,
  thermal and adaptive ticks, the recorder itself, including last frame's line).
- `cause`: GC or the largest timed note when it explains at least half of the excess over the
  median, else the largest section. A count-only note appears in the line, never as the cause.
- Engine notes: `shader` (`VioRenderer3D`), `pipeline` (lazy PSO in `VioRenderer3D`, every
  opaque/transparent pipeline goes through `createPipeline()`; the post-process passes create theirs outside it
  and are not counted), `upload` (a lazy mesh or texture upload in `VioRenderer3D`, also the CPU interleave),
  `audio` (`vio_audio_load` in `VioAudioBackend`), `grass` (cells built in `GrassSystem`). `gpu_ms` trails by 1-2 frames.
- Percentiles come from a fixed histogram of every judged frame (0.25 ms to 50 ms, 5 ms to 1 s;
  upper bucket edge). The summary is written by `finish()`, from `Engine::shutdown()` and a
  shutdown function; a killed process leaves none. Sink and context exceptions are swallowed.
- Test: `tests/Runtime/FrameSpikeRecorderTest.php` (real GC and `usleep` spikes, FPS cap, headless
  `Engine::run()`). Bench: `benchmarks/micro/Runtime/`.

### Engine log — every system, every interaction

`PHPolygon\Log\Log` is the game log (`game.log`): one line per thing that happened, written by
every game automatically. `Engine::log()`/`logError()` redirect here (`[engine]`/`[error]` lines);
existing callers are unaffected. A game adds its own lines with `Log::game($text, $context)`.

```
2026-11-09 14:03:12.481 f=18233 [ui] click opt_benchmark_start "Benchmark starten"
```

Time with milliseconds, the frame number (`Log::$frame`, counted by `GameLoop` calling
`Log::frame()`), the category (`engine|system|event|input|ui|scene|settings|window|save|error|game`),
the text, then the context: values under integer keys follow bare, values under string keys as
`key=value`. A level other than info is named after the category (`WARN`, `ERROR`, `TRACE`); a
multi-line text (a stack trace) is indented so every line that starts with a date starts an entry.

- **Writer**: `Engine::startLog()` (private, called from `run()`) starts `Log` with a writer of its
  own thread (`ThreadedLogWriter`, a bootstrap-less `parallel\Runtime`, channel `phpolygon_log`) for
  a windowed or offscreen game on a ZTS PHP with `ext-parallel`; otherwise (headless, non-ZTS, or
  `EngineConfig::$logThread = false`) `FrameBatchedLogWriter` writes synchronously on the main
  thread. Outside a running game loop (start-up, tools, tests) every line is appended at once; once
  `Log::frame()` is ticking, a frame's lines are collected and handed to the writer as ONE string at
  the frame boundary (a frame that takes over 0.25 s hands over early). A thread that dies falls
  back to the main-thread writer with whatever it had not written yet; `Log::isThreaded()` says
  which is active. Rotation at 10 MB, 5 files (`game.log`, `game.1.log`, ...; `Log::setLimits()`).
- **Crash safety**: the last 500 lines stay in memory (`Log::recent()`, for a crash dialog or a bug
  report); a shutdown function writes whatever is still pending plus the last fatal error
  (`error_get_last()`); `Log::installErrorHandler()` (on for a windowed game) chains to whatever
  handler was there and logs PHP warnings/notices/deprecations as `[error]` (3 times, then every
  10th occurrence with a count; a message silenced with `@` is not logged).
- **Automatic hooks** (`Log::$hooks`, on once `Log::start()`/`startWithWriter()` ran): `World` logs a
  system added/removed (class + `SystemPhase`), its first run (update and render share one "seen"
  flag - not logged twice), an exception (logged as `[system] exception`, then rethrown), a call
  over `Log::$slowSystemNs` (4 ms default) as `[system] WARN slow`. Trace mode (`--trace`,
  `PHPOLYGON_LOG_TRACE=1`, or dev mode; `Log::$trace`) adds one `[system] TRACE frame times` line per
  `render()` with every system's accumulated update/render time, as JSON. `EventDispatcher::dispatch`
  logs the event's class and its public scalar/enum fields (reflected once per class; a non-scalar
  field or an uninitialized typed property is skipped, never a crash). `UIContext` logs a
  button/wrapButton click, a checkbox toggle, a slider only on release (not every dragged frame), a
  dropdown selection, and a text field/area's full content on commit/blur plus at most one
  throttled "typing" line per second per field while it is focused (full text is the owner's
  explicit decision, for bug reports and replays). `SceneManager` logs scene load/unload with
  duration. `GraphicsSettingsManager` logs changed fields via `TourBenchmark::describe()`.
  `VioInput` logs key and mouse button edges (not the auto-repeat of a held key).
  `VioMainWindow` logs fullscreen/borderless/windowed and focus gained/lost (`vio_on_focus`).
  `SaveManager` logs save/load/delete per slot. Not yet hooked: window resize, audio device (no
  existing single choke point without new plumbing).
- **Cost**: hooks add roughly 36 µs/frame on the main thread for 100 no-op systems (update+render),
  measured 2026-11-11 on a Windows dev box, PHP 8.5.5 ZTS, `WorldLoggingCostTest` (hooks-on vs
  hooks-off median, writer kept in memory - no disk/thread involved in the measurement), against the
  plan's 0.1 ms cap.
- `EngineConfig::$logThread` (null = thread for windowed/offscreen, off in headless),
  `$logTrace` (null = `Log::traceRequested()` or dev mode), `$logGamepads` (off by default;
  `GamepadEdgeLog` polls `vio_gamepad_*` once per frame when on - the engine has no gamepad edge
  layer of its own to hook instead).
- Tests: `tests/Log/` (format, batching, rotation, the real thread incl. fault injection and
  rotation parity with the main-thread writer, the dead-writer fallback, the crash/shutdown path,
  PHP-error throttling), `tests/ECS/WorldLoggingTest.php` + `WorldLoggingCostTest.php`,
  `tests/Event/EventDispatcherLoggingTest.php`, `tests/UI/UIContextLoggingTest.php`.

### Static chunks - groups of static mesh entities culled and drawn as one unit (`Rendering\StaticChunks`, branch `perf/cpu-entity-cost`, 2026-11-16)

Where the per-entity CPU time of a frame goes (`benchmarks/entity-cost.php`, headless, WARP adapter, PHP 8.5.12 ZTS without
OPcache, 6000 static mesh entities in 300 chunks, 3843 of them in view, 20 frames, medians, 2026-11-16; CPU sections only,
WARP says nothing of GPU time): visibility pass 2.7 ms, `visibleEntities()` 1.2 ms, the per-entity loop of `Renderer3DSystem`
8.7 ms (sphere lookup, LOD test, material lookup, batch key, `DrawMesh` allocation), opaque sort 3.2 ms, opaque submit of
single draws about 5 us per draw (about 19 ms; `setUniforms` + `vio_draw`, nothing PHP-side left to cut), shadow collect
6.6 ms. Together about 11 us per visible entity.

- **Default path** (no API used): the loop reads the world sphere from the entity's visibility entry instead of deriving it
  again (same numbers: `MeshBounds::worldSphere` made both), `SpatialIndex::classify()` keeps its cell coordinates instead of
  splitting every key on every pass, `visibleEntries()` skips the dormancy check while nothing is dormant. `build_commands`
  13.7-14.2 -> 9.2-9.3 ms and visibility 2.6 -> 2.3 ms for the scene above (3 alternating runs of base and branch, 2026-11-16,
  machine shared with other work), same command list (the culling, batching and oracle tests pin it).
- **`StaticChunks::forWorld($world)->define($key, $entityIds, $shadowStatic = false, $groupInstancing = false)`**,
  `release($key)`, `invalidate($key)`: the entities leave the per-entity path; the chunk has ONE visibility entry (bounding
  sphere of its members, `EntryKind::Chunk`, negative handle) tested against the frustum, the fog cap, the sun's caster volume
  and a planar mirror's frustum. A visible chunk appends its cached command objects (`DrawMesh`, reused every frame; batchable
  members join the frame's batching across all entities and chunks, or with `$groupInstancing` become per-chunk
  `DrawMeshInstanced` with packed matrices and a bound, built once). A chunk outside the view but inside the sun volume emits
  shadow-only records (single `DrawMesh(shadowOnly)` like the per-entity path, which the ray-traced scene reads; with
  `$groupInstancing` grouped `DrawMeshInstanced` instead). Screen-size LOD runs per chunk (dropped when even its largest member is below the ratio from the
  chunk's nearest point): it keeps at least what the per-entity test keeps.
- Rebuild triggers, automatic: `MeshRenderer::$visible`, `$meshId`, `$materialId`, `$castShadows` (set hooks; the last two are
  hooked now and only tell a chunk through `MeshRendererChangeQueue::markRecord()`; the visibility entry of an ordinary entity is
  untouched, as before), detach of Transform3D / MeshRenderer, destroy. A member whose world
  matrix is replaced (Transform3DSystem's moved list, whose single consumer is `VisibilityService`) leaves the chunk for good;
  its first frame as an entity has no previous matrix. Not reported, call `invalidate()`: `batchable`, `excludeFromGbuffer`,
  `renderLayers`, `shaderParams`, `hiddenFromMainCamera`, dormancy, a material re-registered under the same id. `define()` needs
  computed world matrices (a Transform3DSystem update ran): called right after spawning, the first matrix computation counts as a
  move and evicts the member (`evictions($key)`, one `[engine]` log line per chunk). Dormancy: keep activity-tier entities out of
  chunks or `invalidate()` on every tier change.
- Measured (same scene; `benchmarks/micro/Rendering/StaticChunksBench.php`: 2000 entities in 100 chunks, build 2.71 ms per
  entity -> 0.48 ms chunked): `build_commands` 13.7-14.2 -> 2.6-3.0 ms, visibility 2.6 -> 1.0 ms, shadow collect 5.8-6.0 -> 2.0-2.7 ms
  (3 alternating runs). The opaque submit stays tied to the draw count (17.5-19.4 ms for the 3843 single draws, about 5 us per
  draw; 0.45 ms when the same entities batch): chunks cut the entity work, only batching cuts draws. Tests:
  `tests/System/StaticChunksTest.php` (chunked drawn set against the entity path, rebuild triggers, mover, shadow-only, mirror, LOD).
- **Fade** (`VioRenderer3D`): `setFadePrepass(true)` draws distance-faded opaque materials (`withFadeDistance` /
  `withFadeInDistance` / `withFadeBand`, no texture, no cutoff) into the depth prepass with a depth-only fade twin (`#pzf`,
  `PHPOLYGON_DEPTH_FADE`: the same dither on the same inputs as the shading pass), so base geometry behind the kept pixels is
  rejected by the shading pass's LEQUAL test. Off by default; needs `GraphicsSettings::$depthPrepass`, which a frame with
  proc-mode shader variants (any registered) does not run (`variantsThisFrame`), nor does one with `depthPrepass` left at its
  default false. `setWarmCutoutTwins(true)`: `warmMaterialPrograms()` and the
  first frame also build the `+cutout` twin of every program the registered materials use, so a faded material that arrives
  later compiles nothing inside a frame; also the `#pzf` twins when the fade prepass is wanted. Test: `VioFadeTwinsTest`.
  **Depth-only twins carry no ray query** (`VioDepthTwinRayQueryTest`): `mesh3d.frag` undefines `PHPOLYGON_RAY_QUERY` under
  `PHPOLYGON_DEPTH_ONLY` (`#pz`, `#pzf`, `#ms#pz`). The twin returns at once, DXC drops the dead query but keeps
  a ray tracing module flag (33554432), and the DXIL validator then refused every twin on D3D12 Shader Model 6 with ray-traced shadows,
  reflections or GI on ("Flags must match usage"). A twin that does not compile is logged once and not retried until the
  programs are rebuilt; without its `#pzf` twin a faded draw stays out of the prepass (the full program discards nothing, so
  standing in for the twin it left holes), without its `#pz` twin the full program stands in as before.
  Not done: a per-draw / per-instance fade value instead of per-material ranges, and the meshlet path for faded batches
  (`meshletEligible()` still refuses `needsCutout()`).

### Distance fades of a material - fade out, fade in, band (`Rendering\Material`)

A screen-space dither over the camera distance of each fragment, in the vio mesh shader (`mesh3d.frag`, `distanceFadeKeeps()`,
the same function in the shading pass and the `#pzf` twin of the fade prepass).

| Method | Shows | Stored |
|---|---|---|
| `withFadeDistance(a, b)` | up to `a`, dissolves towards `b` | `fadeDistance = [a, b]` |
| `withFadeInDistance(c, d)` | appears over `c..d` | `fadeDistance = [-c, -d]` |
| `withFadeBand(a, b, c, d)` | appears over `a..b`, dissolves over `c..d` | `fadeDistance = [-a, -b]`, `fadeFarDistance = [c, d]` |

- **Level chains.** Level 1 `withFadeDistance(a, b)`, level 2 `withFadeBand(a, b, c, d)`, level 3 `withFadeInDistance(c, d)` (or
  the next band, starting with `c, d`). With the SAME numbers each screen pixel of a surface belongs to exactly one level.
  `withFadeBand()` allows `c < b` (overlapping hand-overs) but throws `InvalidArgumentException` when a range is empty,
  reversed, or the second one starts or ends before the first - it never moves a bound, which would open holes at a neighbour.
- The three methods replace each other: a single-range fade drops a band's second range. Every other `with*()` keeps it.
- **Exactness** holds for surfaces at the same place. Two meshes of different shape reach a pixel at slightly different
  distances, so inside a hand-over single pixels can be drawn by both levels or by none (the same as for the pair of
  single-range fades).
- The game still decides which levels it submits: each level has to be drawn over its whole range, `a..d` for a band.
- **Not covered**, as for the single-range fades: shadow and G-buffer passes ignore the fade.
- Tests: `MaterialFadeBandTest` (data), `VioFadeBandTest` (three levels share out the pixels of a floor: forward, MRT, Lite,
  instanced, overlapping ranges, fade prepass).

### Decal depth offset (`Material::$depthBias`, `withDepthBias()`)

A surface that lies a few centimetres over another one (paving over ground, inlay over paving, marking over road) stops
being separable with distance: one step of the 24-bit depth grows with z^2 (`z^2 / (near * 2^24)`: about 0.5 mm at 50 m,
2 mm at 100 m, 18 mm at 300 m, 50 mm at 500 m for near = 0.3), so a fixed lift of 2.5 cm fights from about 300 m on (viewed
from high up, or far, the paving shows hatching). `depthBias` is an offset in depth STEPS, negative = nearer: invisible
close up (a fraction of a millimetre), growing with the distance exactly as the problem does.

- **How:** the vertex stage of `mesh3d.vert` adds `u_depth_bias * w` to the clip z (`u_depth_bias = steps * 2^-23`, one
  24-bit step of the -1..1 range). The prepass twin compiles from the same vertex source and the uniform comes with the
  material's other static uniforms, so prepass, opaque pass and MRT agree (a prepass with a bias on one side only would
  break the LEQUAL ordering). Shadow passes are untouched; php-vio's pipeline `depth_bias` is not used (it would need a
  pipeline variant per bias and the same value in the prepass pipeline).
- **Clamped** to +-64 steps. A material with a non-zero bias is not eligible for the mesh-shader path (it takes the classic
  vertex path). Leave it 0 on anything that must keep its true depth (water, glass, volumes, soft particles).
- **Layering:** give each decal layer a few steps more than the one below (ground 0, paving -3, inlay -6 ...), so layers
  separate from each other too; an offset does not change which surface is geometrically on top, only breaks ties.
- Tests: `MaterialDepthBiasTest` (data), `VioDepthBiasTest` (coplanar decal and ground over 10 .. 810 m, from eye height and
  from 60 m up; plain, prepass, instanced; a control without the offset).

### CPU submit of the 3D renderer - kill switches and sections (`VioRenderer3D`, branch `perf/renderer-submit`)

Each is on unless the variable is `0` (read once per frame); `0` restores the earlier behaviour. Pixel output is
meant to be identical either way - an A/B capture is the check.

| Variable | On (default) |
|---|---|
| `PHPOLYGON_PERF_UNIFORM_CACHE` | The point-light sort, the light-grid list and its key once per frame and view; a program that holds this view's frame uniforms only gets its texture / buffer binds and the per-draw defaults back. |
| `PHPOLYGON_PERF_PROGRAM_CACHE` | The same for storage-buffer and skinned draws and for the shadow, SSAO, SDF-AO, snippet and motion blocks of a variant switch (the scene depth / colour inputs are always handed over); a transparent draw's variant switch binds its cull mode right away. |
| `PHPOLYGON_PERF_TEXTURE_SKIP` | Single meshes keep the textures bound by the first draw of a run of one material (the instanced path always did). |
| `PHPOLYGON_PERF_POINT_REACH` | A point-shadow cube is signed by the batch instances and skinned instances in reach (`Shadow\PointShadowReach`, mesh radius and sway included; draw lists stay whole); the single cube is reused while its signature holds and nothing in reach moves on its own (sway, dapple, instance motion). |
| `PHPOLYGON_PERF_RUN_HOIST` | In the main opaque loop, a single mesh or batch that continues a run of one material and mesh (after its first draw went through the full path) skips what the run decided: variant switch, tessellation, shading rate, mesh upload, material uniforms, textures. Only while the sticky state the first draw left still holds (`lastMaterialId`, `boundTexturesFor`, `lastUseInstancing`, the previous-matrix flag, the cloth / foliage AABB, the shading rate - every pipeline bind or reset nulls them and ends the run); fur, tessellation, a material shading rate, per-draw parameters, per-instance textures and storage buffers keep the full path (bindless keeps it too with `PHPOLYGON_PERF_BINDLESS_RUNS=0`). The prepass, mirror, planar and transparent loops are untouched (`OpaqueRuns`). |
| `PHPOLYGON_PERF_LEAN_DRAW` | The short body of a single mesh in such a run (`u_model`, `u_normal_matrix`, the G-buffer flag, the draw) rewrites one uniform array in place instead of building one per draw; same uniforms, same order. Needs the hoist to matter. |
| `PHPOLYGON_PERF_VARIANT_MEMO` | The program a material draws with is decided once per material in the main opaque loop (`variantOf()`); the compare with the bound program, the compile fallback and the bind stay live. |
| `PHPOLYGON_PERF_NORMAL_MATRIX` | `u_normal_matrix` of a single draw from `Math\NormalMatrix::fromFloats()`: `Mat4::inverse()` written for the nine entries used (same terms, same order, same near-singular fallback, so the same bits - `NormalMatrixTest` compares the bytes), without the inverse Mat4. Memoised per matrix object as before. |
| `PHPOLYGON_PERF_SHADOW_MEMO` | The sun, local and point shadow collectors read each material once per frame (`Shadow\ShadowMaterialMemo`: material, may cast, emits) instead of per draw. |
| `PHPOLYGON_PERF_POINT_FRAME` | Multi-cube point shadows: a light's tokens are kept across frames (`Shadow\PointShadowTokenCache`) while a frame key holds - rebuild counter of the individual casters' records, the versions of their meshes and `MeshRegistry::removalGeneration()`, instance-motion flag, switches, and for every batch reaching a light its mesh and version, count, instance bytes and sway / dapple look, plus the wind when one of them sways; no skinned caster, no batch whose bytes cannot be read - and the light's exact position and radius are the same; the walk of all records for sway / dapple is skipped (the multi path never read its result, so cubes of swaying casters still do not refresh by themselves) and the single-cube scan only walks the records that can move; batch reach keys are reused by static key while the bytes are `===` (`PointShadowReach::batchKeyed()`). |
| `PHPOLYGON_PERF_BINDLESS_RUNS` | With `bindlessMaterials` on, `bindMaterialTextures()` used to null `boundTexturesFor` on every draw, so no run could ever skip its textures and `singleRunHolds()` / `instancedRunHolds()` never passed (`mesh_lean` = `instanced_lean` = 0 in the game, measured 2026-12-09). It now keeps the material there (the albedo is a slot uniform deduped by `lastAlbedoSlot`; the normal map and material maps are sticky as without the table); a batch with per-instance textures nulls it again (`drawTexturedInstances`). `=0` restores the old behaviour. |
| `PHPOLYGON_PERF_MESHLET_HOIST` | Mesh-shader path (`drawMeshletInstances`, `meshletEligible`): eligibility answered once per command and opaque pass (the depth prepass and the shading loop asked twice); the textures of a run of one material are kept (`PHPOLYGON_PERF_TEXTURE_SKIP`, needs the bindless fix above); a static batch's bytes are hashed once (`staticKey` memo, compare by `===`, dropped every 128 frames with the instance buffers); the mesh's three buffers and the instance buffer are bound once per run (reset at every `drawMeshletRun` pipeline bind); the vertex-animation flag is looked up once per material and run. `chunks` / `perDispatch` of a mesh are worked out with its meshlet buffers (always). Profiling: `render3d.submit.opaque.part.{setup,prepass,main_loop,meshlet_prepass,meshlet_opaque,skinned}`, `render3d.submit.opaque.step.meshlet.{eligible,material,texture,instance,bind,dispatch}`, `render3d.count.opaque.meshlet_{draws,eligible_hit,key_hit,key_miss,texture_skip,bind_skip,buffer_new}`, `render3d.count.opaque.run_guard_fail` (a draw continued a run by key but a guard of the short body failed), `render3d.submit.opaque.unaccounted` (total - sort - step accumulators - native draws) and `unaccounted_parts` (what the parts miss: clock reads). `=0` restores the old path. |
| `PHPOLYGON_PERF_ORDER_CACHE` | The sort of the main opaque pass keeps what it asks the registries per material between frames (`OpaqueDrawOrderCache`, same tuples as `OpaqueDrawOrder::sort()`, holding THIS frame's commands): opaque or not, reactive, the program run (variant, profile, cut-out twin) and whether the id is numeric, until `MaterialRegistry`, `ShaderProfiles`, `ProcModeRegistry` or the shader variants change (their `version()` / `variantsVersion()` counters). The ORDER is not kept: `benchmarks/order-cache-walk.php` (a camera walking through 3000 entities, pure PHP, 480 frames, 3 runs, 2026-12-23) found a stored permutation hit in 0 to 28 % of the frames and a miss then cost about 25 % MORE than the plain sort, because a walking camera changes the visible set nearly every frame; the memo alone is 8-10 % faster than the plain sort (median 480-490 us against 527-544 us at 850 draws, 822-913 us against 902-1009 us at 1310 draws). `OpaqueDrawOrderCacheTest` is the oracle (random frame sequences, motion on / off, numeric ids, replaced materials, variants, profiles). |
| `PHPOLYGON_PERF_BATCH_GATE` | `setBatchedSubmit(true)` only takes effect when `vio_backend_info()['caps']['submit_batch_instances']` is true. php-vio 2.49.0 reads only `pipeline`, `textures`, `uniforms` and `mesh` of a `vio_submit_batch` record (`instances`, `instance_count`, `first_instance` are ignored: a batch would draw each record once, uninstanced), and reports no such cap, so it stays off there. `0` trusts the existence of `vio_instance_buffer` and `vio_submit_batch` as before. Read when `setBatchedSubmit()` is called. |

- **Runs start only where the next sorted draw continues them** (`PHPOLYGON_PERF_RUN_HOIST`): the first draw of a run
  used to pay `uploadMesh()` and the guards for every draw, though in a mixed scene most draws are alone in their
  (material, mesh) key (`VioSubmitHoistTest::testARunStartsOnlyWhereTheNextSortedDrawContinuesIt`). Headless, 180 single
  meshes + 100 batches (60 meshes x 12 materials), d3d12 on the WARP adapter, 7 alternating runs, median, 2026-12-23: the
  main loop took 1.54 ms before the change and 1.49 ms after it, and 1.37 ms with `PHPOLYGON_PERF_RUN_HOIST=0`: on a
  scene with runs of about two draws the hoist still does not pay for itself (a run of L draws saves L-1 short bodies
  and costs one set-up); with 700 batches (long runs) it wins (3.26 vs 3.58 ms). Worth an A/B in the real game.
- Rule behind the caches: php-vio keeps uniforms (sampler units too) per shader object and texture / storage binds
  per context. Cached are uniform writes only, per program and "epoch" (new frame, entering and leaving a mirror
  pass). A new uniform that changes within a view must be written outside the cached blocks.
- `writesMotionVectors(): bool` says whether the frame being built needs the previous model matrices (TAA or a
  temporal upscaler the backend can run).
- **Timeline spans of `render()`** (begin/end pairs, so `PerfTimeline` shows them as children of `render3d.vio_submit`;
  `record()` entries such as `opaque.part.*` and `opaque.step.*` are in `snapshot()` only and leave "self" time
  in the timeline): `render3d.submit.head` (shader warm check, mesh sweep), `frame_begin` (`beginSubmitFrame()`),
  `state` (the command walk that reads lights, camera, fog, sky, ...; a draw costs one or two tests and sets the
  "any shadow-only draw?" flags, so the two filters that drop shadow-only draws scan the list only when there is one),
  `frame_setup` (auto omissions,
  grid skip, base variant, batch culler begin, skin frame), `shadow`, `cloud_shadow`, `planar`, `mirror`, `mrt_setup`
  (MRT / temporal decision), `froxel`, `batch_cull` (the instanced-batch frustum test and the shadow-only filter),
  `ssao`, `sdfao`, `sky`, `opaque` with `opaque_sort`, `opaque_setup`, `opaque_prepass`, `opaque_loop`, `opaque_extras`
  (meshlet run, skinned), `froxel_apply`, `transparent` with `transparent_draws`, `post_scene` (SSR and outlines),
  `composite`, and in `Renderer3DSystem` `render3d.submit.clear`. A stretch with no span is the remainder of
  `render3d.vio_submit` self time. Pinned by `VioSubmitSectionsTest`; `benchmarks/submit-sections.php` prints the
  split headless (moving or still camera, adapter and load noted).
- Profiler sections (only with the profiler on; no clock is read per draw otherwise): `render3d.submit.`
  `opaque_sort`, `frame_uniforms`, `light_prep`, `variant_switch`, `scene_copy`, `storage_draw`,
  `opaque.native_draw`, `transparent.native_draw`. Counts sit in the same table: `render3d.count.bind.<pass>`,
  `render3d.count.transparent_draw.<kind>` and `render3d.count.frame_uniforms_reused` are call counts;
  `render3d.count.point_lights` / `point_cubes_drawn` / `point_cubes_reused` record 1 ms per item.
- Step accounting of the main opaque loop (profiler on only; the clock reads cost a little, so the steps do not add up to
  the loop's time): `render3d.submit.opaque.step.<name>` with `variant` (wantsVariantSwitch + selectVariant), `matrix` (memo
  lookup, `toArray`, normal matrix), `perdraw` (uniform array + `setUniforms` + G-buffer flag), `material`
  (`applyMaterialUniforms`), `texture` (`bindMaterialTextures`), `mesh` (`uploadMesh`). Counts, 1 ms per item:
  `render3d.count.opaque.<name>` with `matrix_hit` / `matrix_miss` (the `drawMatrixMemo`: a miss is a Mat4 inverse),
  `runs`, `mesh_full` / `mesh_lean`, `instanced_full` / `instanced_lean`, `meshlet`. `render3d.count.point_tokens_cached`
  counts the lights of the multi-cube pass whose tokens came from the cache.
- The old section `render3d.shadow.collect` is split into `render3d.shadow.collect.sun`, `.local` (spot light and the
  single point cube) and `.point` (the multi-cube casters, `collectPointCasters()`); `benchmarks/entity-cost.php` reads
  the three names.
- The sun and local collections split into `render3d.shadow.collect.sun.classify` (per-command filter, material memo,
  distance and cascade-mask tests), `.group` (`groupedCasterDraws`: DrawMesh casters packed per mesh) and `.resolve`
  (instanced batches' instance data). `.local.*` exists the same way when a spot light casts.
- **Why the sun collection is NOT on a worker (measured 2026-12-23, headless D3D12/WARP 320x180, 6000 entities, 30 frames,
  `benchmarks/entity-cost.php`, not Code Rescue)**: `plain` (3799 DrawMesh casters, camera turning): collect.sun 6.2 ms =
  classify 1.4 + group 4.7. With the camera still `.group` falls to 0.6 ms: the packed-matrix reuse in `groupedCasterDraws`
  is all-or-nothing (one caster entering or leaving the visible set repacks every group). `batchable`: collect.sun 2.6 ms is
  almost all `.resolve`, but that is `resolveInstanceData`'s per-frame memo: with shadows off `render3d.submit.opaque` rises
  0.62 -> 3.34 ms, so the cost only moves to the colour pass. The pure-math part a worker could take (cascade masks from
  cached sphere bounds) is 0.2 ms. Sending the matrices to a worker costs what packing them costs: 3800 `Mat4::toArray()`
  arrays, 20 groups, `AsyncJobPool` 1 worker, submit + collect on the main thread 1.5-1.9 ms against 2.1 ms packing inline
  (8 runs). A worker only wins when the payload is held in `WorkerCache` and sent incrementally, and the thing to hold is
  the per-caster pack, which the main thread can cache itself. The lever is an incremental repack (per group or per chunk
  cache keyed by Mat4 identity), not a thread.
- Tests: `NormalMatrixTest`, `OpaqueRunsTest`, `ShadowMaterialMemoTest`, `PointShadowTokenCacheTest` (a light moving, a
  caster moving, a material look change, a mesh version bump or clear, an unkeyable frame), `PointShadowReachKeyedTest` (pure PHP); `VioSubmitHoistTest` (GPU: the same
  six frames with every switch at 0 and with all on give the same bytes, counters show the short bodies, the token cache
  and the gate).

### Performance contract for pull requests

Every PR that touches a hot-path (`src/Math`, `src/Rendering`,
`src/System`, `src/Component/Particle*`) is benchmarked twice by CI -
once on `main`, once on the PR HEAD - and the deltas are surfaced in
the workflow output. Two pipelines run:

1. **Scenario benches** (`.github/workflows/perf-bench.yml::bench`):
   six end-to-end frame-loop scenarios (`empty-scene`, `boxes-1000`,
   `boxes-1000-instanced`, `mixed-scene`, `mesh-gen-stress`,
   `physics-stack`). > 15% p95 regression breaks the build. The
   gated metrics are p50/p95/mean; p99/min/max are reported but
   informational only - p99 is the worst 3 frames of 300, so on
   sub-millisecond scenarios it is dominated by a single GC/scheduler
   hiccup (especially across a runtime bump) and swings 40-60% while
   the real signals stay flat. CI raises the threshold to 30% and
   adds a 0.5ms absolute-delta floor on shared runners.

2. **Micro benches** (`.github/workflows/perf-bench.yml::micro-bench`):
   PHPBench suite under `benchmarks/micro/`, scope-filtered against the
   PR diff. Math changes run `Math/`, Particle changes run `System/`,
   Rendering changes run `Rendering/`. Soft-fail by default (warnings,
   not errors) until the runner-side variance is tight enough to gate.

**The contract**:

- **If you change a hot-path file and no micro-bench covers it, write
  one.** Add a `*Bench.php` under `benchmarks/micro/<area>/` following
  the pattern in `benchmarks/micro/Math/Mat4Bench.php` and
  `benchmarks/micro/System/ParticleStorageBench.php`. The latter
  shows the side-by-side legacy-vs-new pattern for refactor PRs:
  reproduce the old implementation inline so the comparison is on
  the same machine in the same run.

- **Don't claim a perf win without a benchmark.** "Should be faster"
  is wrong as often as it is right - the SoA particle refactor in
  this repo's history was 5x *slower* than the legacy nested-array
  path at small N, despite looking like an obvious win on paper. The
  bench caught it; the PR landed only after the storage was reverted
  and only the render-buffer optimisation kept.

- **Add the path filter.** When you wire up a new bench area, add a
  `src_prefix:bench_subdir` line to the `mapping=()` array in the
  `Detect changed micro-bench scopes` step of `perf-bench.yml`.
  Otherwise the new bench only runs on workflow-file changes, which
  is too coarse to be useful.

### Anti-patterns

- **Do not** ship a build with SPX or Excimer enabled - they are dev-only.
- **Do not** add `PerfProfiler` markers inside per-vertex / per-pixel loops or
  per-component System inner loops - marker overhead distorts measurements
  and pollutes flamegraphs. Mark the calling System instead.
- **Do not** add markers in Components or game-side logic unless explicitly
  profiling that path - prefer instrumenting the calling System.
- **Do not** compare benchmarks across mesh count / scene complexity changes
  without updating the baseline scenario.
- **Do not** profile on battery or under thermal throttle - pin macOS to
  High Performance, otherwise numbers are meaningless.
- **Do not** run benchmarks without warm-up frames - the runner discards
  the first 30-60 frames by default; do not turn that off.

---

## GitHub Sponsors - obligations

The `phpolygon` org has a live GitHub Sponsors profile
(https://github.com/sponsors/phpolygon). The tiers promise concrete rewards;
the repos must keep those promises. The public tier overview lives on the
website at `docs/sponsors.md` in `phpolygon/phpolygon.github.io`.

| Tier | Monthly | Promise | Where it has to show up |
|---|---|---|---|
| Supporter | $3 | Sponsor badge | Automatic (GitHub) - nothing to do |
| Backer | $10 | Name in the README | `## Backers` section in this repo's `README.md` |
| Insider | $25 | Early dev logs and roadmap notes | Sponsor-only updates (Sponsors dashboard -> Newsletters) before public release |
| Studio | $100 | Logo + link in README and on the Showcase page; priority on their issues | `## Sponsors` section in `README.md`, footer of `docs/showcase.md` and the Studio list in `docs/sponsors.md` (website repo); label their issues `sponsor` and triage first |

Rules:

- **Before the first Backer or Studio sponsor arrives**, the README sections
  above do not exist yet. Create them when the first sponsor in that tier
  signs up - not later. An unkept tier promise is a bug.
- **When a sponsor joins or leaves**, update every location in the table for
  their tier in the same change (README here, both pages in the website repo).
- **Insider updates are not optional.** If there are Insider sponsors, every
  dev log or roadmap note goes to them first.
- **Never promise more than one person can deliver.** Do not add calls,
  office hours, guaranteed response times or private-repo access to a tier
  without the maintainer explicitly deciding to.
- The goal on the profile is **10 monthly sponsors** (time for php-vio's next
  major version and SDF-based GI). When it is reached, set the next goal.
- The sponsors sections are the one place this repo's README may list
  companies. The "never reference a specific game" rule above still applies:
  list sponsors by their own name, not by the game they make.
