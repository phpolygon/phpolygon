# Character - humanoid figures from specs

Purpose: body, head, hair, face, rig, gait, first-person arms and carry poses of flat-part humanoid figures. A game
passes a look as a spec and its own material ids per part role.
Classes: `HumanoidSpec`, `BodyDimensions`, `BodyProfiles`, `HeadSpec`, `HairSpec`, `FaceSpec`, `Stance`, `HumanoidDetail`, `HumanoidKit`, `HumanoidLayout`, `FigurePart`, `MergedFigure`, `MergedFigureGroup`, `FigureMergeRequest`, `FigureMerger`, `KitBaker`, `SocketContract`, `HumanoidGait`, `PlantedGait`, `FigureStance`, `HaulRig`, `SocialRig`, `FirstPersonBodyBuilder`, `FirstPersonTuning`
Entry: build `HumanoidSpec`, wrap it in `HumanoidKit`, place parts with `HumanoidLayout`; walking and facing live in `System\HumanoidWalkSystem` and `System\FigureFacingSystem`. A figure that stands still: `HumanoidLayout::merged()` (one mesh per material). A body to dress: `HumanoidSpec::asNaked()`. Coarser meshes: `HumanoidSpec::withDetail(HumanoidDetail::low())`.
Tests: `HumanoidKitTest`, `HumanoidLayoutTest`, `KitBakerTest`, `PlantedGaitTest`, `HaulRigTest`, `HumanoidWalkSystemTest`, `MergedFigureTest`, `NakedBodyTest`, `MergedFigureDrawTest`
Docs: "Humanoid figures"
Gaps: no named body-type presets (incl. a female build), no hairstyle library beyond the shell, no named landmarks or anchors on the body (only the rest frames of `MergedFigure::anchor()`), no asymmetry or ears, no creator UI (see the last bullets of the root section). A mesh holds one material, so a merged figure is one entity per material; vertex colours or sub-meshes would be an engine change. No distance LOD for `MeshRenderer`: the levels of `HumanoidDetail` exist, the switch does not.
Before building anew: a second figure kit in a game is the thing to avoid. Check this directory and the index in the root CLAUDE.md ("Index: what the engine already does"); extend the spec or `HumanoidKit::withPart()` instead.
