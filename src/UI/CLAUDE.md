# UI - immediate-mode UI, menu kit, retained widgets

Purpose: `UIContext` immediate-mode drawing and interaction (buttons, fields, dropdowns, scroll, text areas), a menu kit, retained widgets, accessibility and text editing.
Classes: `UIContext`, `UIStyle`, `UIScale`, `UISystem`, `SubtitleBox`, `PanelLayout`, `PerfOverlay`, `GraphicsOptionsPanel`, `Menu\Menu`, `Menu\MenuFooter`, `Menu\ParallaxBackdrop`, `Widget\Button`, `Widget\Dropdown`, `Widget\WidgetTree`, `Accessibility\AccessibilityBridge`, `TextEdit\TextEditModel`
Entry: call `UIContext` methods each frame for simple panels; use `Menu\Menu` for main, pause and settings screens; `Widget\*` for retained trees.
Tests: `UIContextTest`, `UIScaleTest`, `MenuTest`, `MenuFooterTest`, `MenuBackdropTest`, `ButtonVariantTest`, `AccessibilityBridgeTest`, `TextEditModelTest`, `SubtitleBoxTest`
Docs: "UIContext"; "Menu kit"; "Widget accessibility"; "Subtitles"
Before building anew: check this directory and the index in the root CLAUDE.md ("Index: what the engine already does").
