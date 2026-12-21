# ECS Serializer - components to plain arrays

Purpose: turn components into JSON-encodable arrays and back, driven by the property attributes in `src/ECS/Attribute`.
Classes: `AttributeSerializer`, `SerializerInterface`
Entry: mark component properties with the attributes `Property`, `Hidden`, `Range`, `Category` or `EntityRef`; the serializer reads them by reflection.
Tests: `AttributeSerializerTest`, `EntityRefMarkerTest`
Docs: "Entity references"
Before building anew: check this directory and the index in the root CLAUDE.md ("Index: what the engine already does").
