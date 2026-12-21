# Camera - flights, orbit, ground view

Purpose: camera behaviour that does not belong to a component: cinematic flights, an orbit camera, a draggable ground camera.
Classes: `CameraFlight`, `CameraFlightChain`, `CameraFlightPlayer`, `CameraPose`, `CameraEasing`, `OrbitCamera`, `OrbitCameraConfig`, `OrbitSubject`, `GroundCamera`, `SmoothGroundView`, `CameraPointerControl`
Entry: a flight is waypoints on a spline played by `CameraFlightPlayer`; chains of flights are a shot list. The ECS cameras are `Component\Camera3DComponent`, `Component\FollowCamera`, `Component\IsometricCamera` with their systems in `src/System`.
Tests: `CameraFlightTest`, `CameraFlightChainTest`, `OrbitCameraTest`, `SmoothGroundViewTest`, `CameraPointerControlTest`
Docs: "Camera flights"; "Orbit camera"
Before building anew: check this directory and the index in the root CLAUDE.md ("Index: what the engine already does").
