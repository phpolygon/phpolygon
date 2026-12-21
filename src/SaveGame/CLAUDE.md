# SaveGame - slots and autosave

Purpose: save game data into numbered slots, list slot summaries without loading them, save periodically.
Classes: `SaveManager`, `SaveSlot`, `SaveSlotInfo`, `Autosave`
Entry: `SaveManager` writes and reads a slot; `Autosave` calls it on an interval; `Support\Facades\Saves` is the facade.
Tests: `SaveManagerTest`, `SaveSlotInfoTest`, `AutosaveTest`
Docs: no section
Gaps: no root section; the game decides what its data array holds. Scene state is separate (see `src/Scene`, `Scene\Transpiler\WorldExporter`).
Before building anew: check this directory and the index in the root CLAUDE.md ("Index: what the engine already does").
