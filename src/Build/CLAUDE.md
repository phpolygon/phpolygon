# Build - packaging a game into a PHAR and platform bundles

Purpose: the build pipeline of a game (PHAR, static PHP runtime, native libraries, icons, per-platform bundles) and its verification.
Classes: `GameBuilder`, `PharBuilder`, `PlatformPackager`, `BuildConfig`, `BuildHookRunner`, `BuildVerifier`, `StaticPhpResolver`, `NativeUpscalerResolver`, `ProductionVendor`, `Icon\AppIconBuilder`
Entry: `GameBuilder` runs the phases from a `BuildConfig` (build.json); `PlatformPackager` makes the bundle per target.
Tests: `BuildConfigTest`, `PharBuilderTest`, `PlatformPackagerTest`, `BuildVerifierTest`, `StaticPhpResolverTest`
Docs: "Build system"
Before building anew: check this directory and the index in the root CLAUDE.md ("Index: what the engine already does").
