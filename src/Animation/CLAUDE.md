# Animation - poses, clips, baked clips, face blocks

Purpose: forward-kinematics figure animation as data (rig, key poses, clips, `*.pose.json` documents), baked clip sets for crowds, stateless face building blocks.
Classes: `PoseRig`, `PoseClip`, `Pose`, `PoseLibrary`, `PoseDocument`, `PoseFigure`, `PoseAssetLoader`, `SkinDocument`, `SkinAssetLoader`, `BakedClipSet`, `QuatMath`
Entry: `PoseLibrary` holds rigs and clips by id; `Component\PosePlayer` plays one clip, `System\PosePlayerSystem` advances it. Eyes, blinks and expressions: `Face\Blink`, `Face\LookAt`, `Face\ExpressionSet`.
Tests: `PoseClipTest`, `PoseDocumentTest`, `SkinDocumentTest`, `SkinningTest`
Docs: "Pose clips"; "E-B / E-C / E-D data layer"
Not here: the procedural walk and hauling poses of humanoids (see `src/Character`); skinned drawing (see `src/Geometry` and `Rendering\VioSkinnedDraws`).
Before building anew: check this directory and the index in the root CLAUDE.md ("Index: what the engine already does").
