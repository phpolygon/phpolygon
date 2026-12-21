# Thread - worker threads, jobs, subsystems

Purpose: run heavy logic (AI, path finding, simulation, asset loading) in parallel threads; the same code runs inline without ext-parallel.
Classes: `ThreadScheduler`, `ThreadSchedulerFactory`, `NullThreadScheduler`, `AsyncJobPool`, `AsyncJob`, `AsyncWorker`, `WorkerValue`, `WorkerCache`, `ParallelCapability`, `RuntimePool`, `Subsystem\AISubsystem`, `Subsystem\WorkerPoolSubsystem`
Entry: jobs over plain copied data, never the `World`; answers should arrive after a fixed number of ticks (`Navigation\NavPathService` is the reference). `AsyncJobPool` is the non-blocking pool for streaming work (jobs tagged key, lod, epoch); `SubsystemInterface` runs a subsystem in a worker.
Tests: `ThreadSchedulerTest`, `AsyncJobPoolTest`, `WorkerValueTest`, `AISubsystemTest`, `WorkerPoolSubsystemTest`
Docs: "Parallel threads for heavy logic"; "Thread scheduler"
Before building anew: check this directory and the index in the root CLAUDE.md ("Index: what the engine already does").
