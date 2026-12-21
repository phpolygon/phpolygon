# Runtime - game loop, window, input, profiling, loading

Purpose: the loop and window of a running game, crash handling, hardware and frame profiling, loading sequences and warm-up.
Classes: `GameLoop`, `VioWindow`, `NullWindow`, `Clock`, `CrashGuard`, `Heartbeat`, `Input`, `VioInput`, `PerfProfiler`, `FrameSpikeRecorder`, `HardwareProfiler`, `LoadingSequence`, `FrameBudgetRunner`, `Warmup\WarmupRunner`
Entry: `Engine` (in `src`) builds the window and loop; `NullWindow` and `NullRenderer*` give the headless mode used by tests.
Tests: `GameLoopPipelinedTest`, `WindowTest`, `InputTest`, `PerfProfilerTest`, `FrameSpikeRecorderTest`, `LoadingSequenceTest`, `WarmupRunnerTest`
Docs: "Window"; "Headless mode"; "Performance profiling"; "Loading screens of a game"; "Warm-up tasks"
Before building anew: check this directory and the index in the root CLAUDE.md ("Index: what the engine already does").
