# Audio - playback, 3D sound, stems, DSP, codecs, speech

Purpose: channels and volumes, spatial sources and listener, layered music, step sounds, offline signal processing, audio file codecs, speech synthesis from translation files.
Classes: `AudioManager`, `AudioChannel`, `AudioClip`, `VioAudioBackend`, `NullAudioBackend`, `StemPlayer`, `StemSchedule`, `StepCadence`, `VariantBag`, `Spatial\AudioListener`, `Spatial\SpatialSource`, `Dsp\Resampler`, `Dsp\Fft`, `Dsp\Loudness`, `Codec\AudioFormats`, `Speech\SpeechConfig`, `Speech\SpeechSynthesizers`
Entry: `AudioManager` over a backend; `Component\AudioSource` and `System\AudioSystem` in scenes. `Dsp\` (signal processing), `Codec\` (WAV, FLAC, Opus, Vorbis files) and `Speech\` (synthesis) are plain PHP; see their sections.
Tests: `AudioManagerTest`, `SpatialAudioManagerTest`, `StemPlayerTest`, `StepCadenceTest`, `ResamplerTest`, `SpeechConfigTest`
Docs: "Audio channels"; "Spatial audio"; "Stem player"; "Audio DSP"; "Footsteps"; "Speech synthesis"
Before building anew: check this directory and the index in the root CLAUDE.md ("Index: what the engine already does").
