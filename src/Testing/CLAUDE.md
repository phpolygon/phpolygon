# Testing - test base classes and visual regression helpers

Purpose: headless game tests, scripted input, screenshot comparison, figure studio views.
Classes: `GameTestCase`, `VisualTestCase`, `ScreenshotComparer`, `ScriptedInput`, `GdRenderer2D`, `FigurePreview`, `NullTextureManager`
Entry: extend `GameTestCase` for logic tests, `VisualTestCase` for reference-image tests.
Tests: `GameTestCaseSelfTest`, `ScreenshotComparerTest`, `ScriptedInputTest`, `FigurePreviewTest`
Docs: "Testing and visual regression testing"
Before building anew: check this directory and the index in the root CLAUDE.md ("Index: what the engine already does").
