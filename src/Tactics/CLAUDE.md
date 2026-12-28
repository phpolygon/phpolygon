# Tactics - noises, sight copies, squad planner

Purpose: tactical AI building blocks: what can be heard, and where a squad should go (cover, flank, ambush, search), planned on worker threads.
Classes: `Noise`, `NoiseBoard`, `SightBoxes`, `TacticalPlanner`, `TacticalWorker`, `TacticalSearch`, `TacticalQuery`, `TacticalMember`, `TacticalSpot`, `TacticalRole`, `TacticalLimits`
Entry: `TacticalPlanner` (request / tick, fixed delay); senses are `Component\Awareness` with `System\AwarenessSystem`, patrols `Component\WaypointPatrol` with `System\WaypointPatrolSystem`.
Tests: `TacticalPlannerTest`, `SightBoxesTest`, `AwarenessSystemTest`, `WaypointPatrolSystemTest`
Docs: "Tactical AI"
Before building anew: check this directory and the index in the root CLAUDE.md ("Index: what the engine already does").
