# src - where to look before building

The engine is large (about 40 directories). Before writing a class a second game could also use, search the feature
index at the top of the root `CLAUDE.md` ("Index: what the engine already does", grep a keyword in English or German).
Features that stand alone carry a short `CLAUDE.md` in their directory (purpose, main classes, entry point, tests, the
root section): Animation, Audio, Camera, Character, Geometry, Navigation, Net, Physics, Rendering, SaveGame, Streaming,
Terrain, Thread, Vegetation, Build, Locale, Runtime, UI, Testing, ECS/Serializer. For the rest (Component, System, Event,
Scene, Rendering sub-features) use the index.
A gap is built here as an engine extension (spec and presets in, no game names or values), then used by the game.
