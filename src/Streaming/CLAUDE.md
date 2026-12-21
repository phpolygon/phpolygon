# Streaming - which cells and units of a big world are resident

Purpose: decide which cells of a gridded world (and which finer units inside them) are loaded around a moving point, and spread the installs over frames within a time and byte budget.
Classes: `CellStreamer`, `CellStreamerConfig`, `UnitStreamer`, `FrameBudget`, `InstallSteps`, `StreamFrame`, `StreamStats`
Entry: configure a `CellStreamer`, call `update($x, $z)` once per frame with the focus position; loading work goes to `Thread\AsyncJobPool`, per-cell draw data to `Rendering\CellInstanceBuffers`, collision to `Physics\CellColliderGrid`.
Tests: `CellStreamerTest`, `CellStreamerRuntimeTest`, `UnitStreamerTest`
Docs: "World streaming"
Before building anew: check this directory and the index in the root CLAUDE.md ("Index: what the engine already does").
