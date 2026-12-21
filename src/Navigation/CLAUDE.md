# Navigation - navmesh, grid paths, steering

Purpose: path finding on a navigation mesh or grid, path smoothing, a threaded path service, local avoidance.
Classes: `NavMesh`, `NavMeshGenerator`, `NavMeshQuery`, `TiledNavMesh`, `NavGrid`, `AStarPathfinder`, `FunnelSmoother`, `NavPathService`, `NavPathWorker`, `Steering\LocalAvoidance`, `Steering\SteeringPipeline`
Entry: `Component\NavMeshAgent` plus `System\NavigationSystem`; `NavPathService` runs `NavGrid` path searches on worker threads; an answer arrives a fixed number of ticks after its request.
Tests: `NavMeshTest`, `NavigationSystemTest`, `NavPathServiceTest`, `AStarPathfinderTest`, `LocalAvoidanceTest`
Docs: "Navigation agents"
Gaps: `TiledNavMesh` and the steering classes have no root section; read their docblocks.
Before building anew: check this directory and the index in the root CLAUDE.md ("Index: what the engine already does").
