# Locale - translations and language matching

Purpose: load translation catalogues, look up keys, match a requested language to the available ones.
Classes: `LocaleManager`, `LocaleMatcher`
Entry: `LocaleManager` holds the active language; the start language comes from `Platform\LanguageResolver` (Steam, then the system).
Tests: `LocaleManagerTest`, `LocaleMatcherTest`, `LanguageResolverTest`
Docs: "Start language"
Before building anew: check this directory and the index in the root CLAUDE.md ("Index: what the engine already does").
