# Character - humanoid figures from specs

Purpose: body, head, hair, face, rig, gait, first-person arms and carry poses of flat-part humanoid figures. A game
passes a look as a spec and its own material ids per part role.
Classes: `HumanoidSpec`, `BodyDimensions`, `BodyProfiles`, `HeadSpec`, `HairSpec`, `FaceSpec`, `Stance`, `HumanoidKit`, `HumanoidLayout`, `FigurePart`, `KitBaker`, `SocketContract`, `HumanoidGait`, `PlantedGait`, `FigureStance`, `HaulRig`, `SocialRig`, `FirstPersonBodyBuilder`, `FirstPersonTuning`
Entry: build `HumanoidSpec`, wrap it in `HumanoidKit`, place parts with `HumanoidLayout`; walking and facing live in `System\HumanoidWalkSystem` and `System\FigureFacingSystem`.
Tests: `HumanoidKitTest`, `HumanoidLayoutTest`, `KitBakerTest`, `PlantedGaitTest`, `HaulRigTest`, `HumanoidWalkSystemTest`
Docs: "Humanoid figures"
Gaps: no named body-type presets, no hairstyle library, no creator UI (see the last bullet of the root section).
Before building anew: a second figure kit in a game is the thing to avoid. Check this directory and the index in the root CLAUDE.md ("Index: what the engine already does"); extend the spec or `HumanoidKit::withPart()` instead.
