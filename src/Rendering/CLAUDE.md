# Rendering - renderers, materials, shaders, quality, effects

Purpose: everything between the ECS and the GPU: render command lists, the 2D and 3D renderers over php-vio, materials and textures, shaders, lights and shadows, post processing, graphics quality and auto-tuning.
Classes: `Renderer3DInterface`, `VioRenderer3D`, `VioRenderer2D`, `RenderCommandList`, `Material`, `MaterialRegistry`, `ShaderManager`, `ProcModeShaderRegistry`, `GraphicsSettings`, `InstanceBatcher`, `StaticChunks`, `Quality\GraphicsAutoTuner`, `PostProcess\ImageLook`, `Lighting\LightGrid`, `Shadow\PointShadowPlanner`, `Reflection\PlanarMirrors`, `Text\FontChain`
Entry: games emit commands (`Command\*`) through `System\Renderer3DSystem`; materials come from `MaterialRegistry`; quality is `GraphicsSettings`. Shaders are in `resources/shaders`.
Tests: `MaterialTest`, `InstanceBatcherTest`, `LightGridTest`, `AdaptiveQualityControllerTest`, `Effect2DRegistryTest`
Docs: "Render interface: Layered"; "RenderCommandList"; "VioRenderer3D scene passes"; "Shader management"; "Graphics Quality Settings"
Backend rule: native code belongs to php-vio; gate per feature (`function_exists`, `vio_supports_feature`), see "Boundary to php-vio" in the root CLAUDE.md.
Before building anew: this directory has about 250 files; check it and the index in the root CLAUDE.md ("Index: what the engine already does").
