<?php

declare(strict_types=1);

namespace PHPolygon\Audio\Speech;

use PHPolygon\Audio\Dsp\Voice\VoiceProfile;

/**
 * build.json `speech`: spoken lines generated from the translation files.
 *
 * ```json
 * "speech": {
 *   "locales": "resources/lang",
 *   "output": "resources/voice",
 *   "keys": ["dialog.*"],
 *   "voices": {
 *     "narrator": { "reference": "resources/voice-ref/narrator.wav" },
 *     "guide": { "reference": null, "profile": { "pitch": 0.8 } },
 *     "robot": { "reference": "resources/voice-ref/robot.wav", "keys": ["dialog.robot.*"],
 *                "seed": 7, "exaggeration": 0.6, "profile": { "crush": 0.2 },
 *                "params": { "temperature": 0.6, "cfmSteps": 16, "referenceStart": 2.5 } }
 *   },
 *   "build": "generate",
 *   "runner": "auto",
 *   "gpu": false,
 *   "workers": ["cuda", "cuda", "cpu"],
 *   "device": "auto",
 *   "cpuThreads": null,
 *   "remoteRetries": 5,
 *   "synthesizer": "chatterbox",
 *   "text": {
 *     "flatten": true, "close": true,
 *     "replacements": { "*": { "&": "and" }, "en": { "AI": "A-I" }, "de": { "KI": "Ka I" } }
 *   },
 *   "lines": {
 *     "de": { "dialog.robot.beep": { "seed": 11, "params": { "temperature": 0.5, "cfmSteps": null } } }
 *   }
 * }
 * ```
 *
 *   locales  directory of `{locale}.json` translation files (as LocaleManager reads them)
 *   output   where `{locale}/{key}.flac` and `speech.lock.json` are written; keep it out
 *            of Git and list it in `resources.external`
 *   keys     fnmatch patterns of the spoken keys; the text of each locale is spoken
 *   only     locales to generate; empty = every translation file
 *   voices   the first voice whose `keys` match a line speaks it, else a voice without `keys`;
 *            `reference` is the WAV the voice is cloned from, null or absent = the
 *            synthesizer's built-in voice; `params` = the fine controls of
 *            {@see SpeechParams} (camelCase, unknown keys are an error)
 *   build    what `phpolygon build` does: generate missing lines, only check, or nothing
 *   runner   auto (native Python environment, else Docker), native or docker
 *   gpu      CUDA: the default device (for `device: auto`), the CUDA torch on Windows,
 *            Docker `--gpus all` with the CUDA image
 *   workers  parallel worker processes, one model each: an int (that many on `device`)
 *            or one device per worker, e.g. ["cuda", "cuda", "cpu"]; ~3.3 GiB VRAM per
 *            CUDA worker, ~4.5 GB RAM per CPU worker, ~2 GB RAM per GPU worker
 *            A worker may run on another machine over SSH:
 *            "ssh://user@host[:port]?device=mps&workers=2" (see SpeechRemote)
 *   device   default device of the workers: auto, cuda, cpu, mps
 *   cpuThreads  torch threads per CPU worker; null = CPU workers share half the
 *            logical cores next to GPU workers, else all of them
 *   remoteRetries  reconnects of a remote worker that drops while lines are queued,
 *            in a row without a finished line (backoff 5, 15, 45, then 120 s);
 *            0 = a dropped remote worker stays gone
 *   synthesizer  chatterbox (default), voxcpm or moss ({@see SpeechSynthesizers}); the
 *            voices' `params` follow its table ({@see SpeechParams} / {@see VoxCpmParams}
 *            / {@see MossParams}). VoxCPM2 and MOSS-TTS voices take no
 *            exaggeration/cfgWeight; VoxCPM2 needs a reference or `params.description`,
 *            MOSS-TTS a reference (neither has a built-in voice)
 *   text     how lines are read ({@see SpeechText}), all off by default: `flatten` typography,
 *            `close` sentences, `replacements` for pronunciation by locale, language or "*".
 *            A voice may add its own `replacements` (same shape); they win over the shared ones
 *   lines    per-line overrides by translation locale and key: `seed`, `exaggeration`,
 *            `cfgWeight` (Chatterbox only) and `params` merged over the voice's, where null
 *            drops a voice param. The key must be spoken and have a voice
 *
 * Only what changes a line's spoken text or voice settings makes it stale.
 */
final readonly class SpeechConfig
{
    public const string BUILD_GENERATE = 'generate';
    public const string BUILD_CHECK = 'check';
    public const string BUILD_OFF = 'off';

    public const string RUNNER_AUTO = 'auto';
    public const string RUNNER_NATIVE = 'native';
    public const string RUNNER_DOCKER = 'docker';

    public const string DEVICE_AUTO = 'auto';

    /** @var list<string> */
    public const array DEVICES = [self::DEVICE_AUTO, 'cuda', 'cpu', 'mps'];

    /** A worker on the default `device` (the int shorthand of `workers`). */
    public const string WORKER_DEFAULT = 'default';

    /** Reconnects of a dropped remote worker in a row without a finished line. */
    public const int REMOTE_RETRIES = 5;

    /**
     * @param list<string> $keys
     * @param list<SpeechVoice> $voices
     * @param list<string> $only
     * @param list<string> $workers one device (or WORKER_DEFAULT) per worker
     * @param array<string, array<string, SpeechVoice>> $lineVoices locale => key => the voice with the line's override
     */
    public function __construct(
        public string $localesDir,
        public string $outputDir,
        public array $keys,
        public array $voices,
        public array $only = [],
        public string $build = self::BUILD_GENERATE,
        public string $runner = self::RUNNER_AUTO,
        public bool $gpu = false,
        public array $workers = [self::WORKER_DEFAULT],
        public string $device = self::DEVICE_AUTO,
        public ?int $cpuThreads = null,
        public int $remoteRetries = self::REMOTE_RETRIES,
        public string $synthesizer = SpeechSynthesizers::CHATTERBOX,
        public SpeechText $text = new SpeechText(),
        public array $lineVoices = [],
    ) {}

    /**
     * Workers from build.json, an option or PHPOLYGON_SPEECH_WORKERS: an int ≥ 1
     * (that many on the default device), a list of devices, or a string "2" /
     * "cuda,cuda,cpu".
     *
     * @return list<string> one device or WORKER_DEFAULT per worker
     * @throws \InvalidArgumentException
     */
    public static function parseWorkers(mixed $value, string $source): array
    {
        if (is_string($value)) {
            $value = trim($value);
            $value = ctype_digit($value) ? (int) $value : array_map('trim', explode(',', $value));
        }
        if (is_int($value)) {
            if ($value < 1) {
                throw new \InvalidArgumentException("{$source} must be at least 1");
            }
            return array_fill(0, $value, self::WORKER_DEFAULT);
        }
        $devices = [self::WORKER_DEFAULT, ...self::DEVICES];
        if (!is_array($value) || $value === [] || !array_is_list($value)) {
            throw new \InvalidArgumentException("{$source} must be a worker count or a list of devices like [\"cuda\", \"cuda\", \"cpu\"]");
        }
        $list = [];
        foreach ($value as $device) {
            if (is_string($device) && SpeechRemote::isRemote($device)) {
                [$remote, $count] = SpeechRemote::parse($device, $source);
                array_push($list, ...array_fill(0, $count, $remote->url()));
                continue;
            }
            if (!is_string($device) || !in_array($device, $devices, true)) {
                throw new \InvalidArgumentException("{$source}: unknown device " . json_encode($device) . ' (' . implode(', ', self::DEVICES) . ')');
            }
            $list[] = $device;
        }
        return $list;
    }

    /**
     * @throws \InvalidArgumentException on anything malformed
     */
    public static function fromBuildJson(mixed $data): ?self
    {
        if ($data === null) {
            return null;
        }
        if (!is_array($data) || array_is_list($data)) {
            throw new \InvalidArgumentException('build.json speech must be an object like {"locales": "resources/lang", "keys": ["dialog.*"], "voices": {...}}');
        }
        $known = ['locales', 'output', 'keys', 'only', 'voices', 'build', 'runner', 'gpu', 'workers', 'device', 'cpuThreads', 'remoteRetries', 'synthesizer', 'text', 'lines'];
        foreach (array_keys($data) as $key) {
            if (!in_array($key, $known, true)) {
                throw new \InvalidArgumentException("build.json speech.{$key} is unknown (supported: " . implode(', ', $known) . ')');
            }
        }

        $keys = self::stringList($data['keys'] ?? null, 'keys');
        if ($keys === []) {
            throw new \InvalidArgumentException('build.json speech.keys must list the spoken keys, e.g. ["dialog.*"]');
        }

        $voicesData = $data['voices'] ?? null;
        if (!is_array($voicesData) || $voicesData === [] || array_is_list($voicesData)) {
            throw new \InvalidArgumentException('build.json speech.voices must be an object of named voices, e.g. {"narrator": {"reference": "resources/voice-ref/narrator.wav"}}');
        }
        $synthesizer = self::choice($data['synthesizer'] ?? SpeechSynthesizers::CHATTERBOX, 'synthesizer', SpeechSynthesizers::NAMES);
        $voices = [];
        foreach ($voicesData as $name => $voice) {
            $voices[] = self::parseVoice((string) $name, $voice, $synthesizer, "build.json speech.voices.{$name}");
        }
        $lineVoices = self::parseLines($data['lines'] ?? null, $keys, $voices, $voicesData, $synthesizer);

        $build = self::choice($data['build'] ?? self::BUILD_GENERATE, 'build', [self::BUILD_GENERATE, self::BUILD_CHECK, self::BUILD_OFF]);
        $runner = self::choice($data['runner'] ?? self::RUNNER_AUTO, 'runner', [self::RUNNER_AUTO, self::RUNNER_NATIVE, self::RUNNER_DOCKER]);
        $gpu = $data['gpu'] ?? false;
        if (!is_bool($gpu)) {
            throw new \InvalidArgumentException('build.json speech.gpu must be true or false');
        }
        $workers = $data['workers'] ?? 1;
        if (is_string($workers)) {
            throw new \InvalidArgumentException('build.json speech.workers must be a worker count or a list of devices like ["cuda", "cuda", "cpu"]');
        }
        $workers = self::parseWorkers($workers, 'build.json speech.workers');
        $device = self::choice($data['device'] ?? self::DEVICE_AUTO, 'device', self::DEVICES);
        $cpuThreads = $data['cpuThreads'] ?? null;
        if ($cpuThreads !== null && (!is_int($cpuThreads) || $cpuThreads < 1)) {
            throw new \InvalidArgumentException('build.json speech.cpuThreads must be a positive integer or null');
        }
        $remoteRetries = $data['remoteRetries'] ?? self::REMOTE_RETRIES;
        if (!is_int($remoteRetries) || $remoteRetries < 0) {
            throw new \InvalidArgumentException('build.json speech.remoteRetries must be a non-negative integer');
        }

        return new self(
            self::path($data['locales'] ?? 'resources/lang', 'locales'),
            self::path($data['output'] ?? 'resources/voice', 'output'),
            $keys,
            $voices,
            self::stringList($data['only'] ?? null, 'only'),
            $build,
            $runner,
            $gpu,
            $workers,
            $device,
            $cpuThreads,
            $remoteRetries,
            $synthesizer,
            SpeechText::fromArray($data['text'] ?? null),
            $lineVoices,
        );
    }

    /** True when the line key is one the game speaks. */
    public function isSpoken(string $key): bool
    {
        foreach ($this->keys as $pattern) {
            if (fnmatch($pattern, $key)) {
                return true;
            }
        }
        return false;
    }

    /** The voice that speaks a key; with a locale, including that line's `lines` override. */
    public function voiceFor(string $key, ?string $locale = null): ?SpeechVoice
    {
        return ($locale !== null ? $this->lineVoices[$locale][$key] ?? null : null) ?? self::claimant($this->voices, $key);
    }

    /** @param list<SpeechVoice> $voices */
    private static function claimant(array $voices, string $key): ?SpeechVoice
    {
        $fallback = null;
        foreach ($voices as $voice) {
            if ($voice->claims($key)) {
                return $voice;
            }
            if ($voice->keys === [] && $fallback === null) {
                $fallback = $voice;
            }
        }
        return $fallback;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'locales' => $this->localesDir,
            'output' => $this->outputDir,
            'keys' => $this->keys,
            'only' => $this->only,
            'voices' => array_map(static fn (SpeechVoice $v): string => $v->name, $this->voices),
            'build' => $this->build,
            'runner' => $this->runner,
            'gpu' => $this->gpu,
            'workers' => $this->workers,
            'device' => $this->device,
            'cpuThreads' => $this->cpuThreads,
            'remoteRetries' => $this->remoteRetries,
            'synthesizer' => $this->synthesizer,
        ];
    }

    /**
     * build.json `speech.lines`: each override is laid over its voice's settings
     * and parsed like a voice, so it follows the same rules.
     *
     * @param list<string> $keys
     * @param list<SpeechVoice> $voices
     * @param array<mixed> $voicesData the voices as written
     * @return array<string, array<string, SpeechVoice>>
     */
    private static function parseLines(mixed $data, array $keys, array $voices, array $voicesData, string $synthesizer): array
    {
        if ($data === null) {
            return [];
        }
        $shape = 'build.json speech.lines must map a locale to {"<key>": {"seed": 11, ...}}';
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            throw new \InvalidArgumentException($shape);
        }
        $paramsClass = SpeechSynthesizers::paramsClass($synthesizer);
        $known = ['seed', 'exaggeration', 'cfgWeight', 'params'];
        $lines = [];
        foreach ($data as $locale => $entries) {
            if (!is_array($entries) || ($entries !== [] && array_is_list($entries))) {
                throw new \InvalidArgumentException($shape);
            }
            foreach ($entries as $key => $override) {
                $key = (string) $key;
                $at = "build.json speech.lines.{$locale}.{$key}";
                if (!is_array($override) || ($override !== [] && array_is_list($override))) {
                    throw new \InvalidArgumentException("{$at} must be an object (" . implode(', ', $known) . ')');
                }
                if (array_filter($keys, static fn (string $pattern): bool => fnmatch($pattern, $key)) === []) {
                    throw new \InvalidArgumentException("{$at}: the key is not spoken (speech.keys)");
                }
                $voice = self::claimant($voices, $key) ?? throw new \InvalidArgumentException("{$at}: no voice speaks this key");
                /** @var array<string, mixed> $merged the voice parsed above */
                $merged = $voicesData[$voice->name];
                foreach ($override as $field => $value) {
                    if (!in_array($field, $known, true)) {
                        throw new \InvalidArgumentException("{$at}.{$field} is unknown (supported: " . implode(', ', $known) . ')');
                    }
                    if ($value === null) {
                        throw new \InvalidArgumentException("{$at}.{$field} must not be null (null only drops a voice param, inside params)");
                    }
                    if ($field !== 'params') {
                        $merged[$field] = $value;
                        continue;
                    }
                    if (!is_array($value) || ($value !== [] && array_is_list($value))) {
                        throw new \InvalidArgumentException("{$at}.params must be an object of speech parameters");
                    }
                    $params = is_array($merged['params'] ?? null) ? $merged['params'] : [];
                    foreach ($value as $param => $setting) {
                        if ($setting !== null) {
                            $params[$param] = $setting;
                        } elseif (in_array($param, $paramsClass::names(), true)) {
                            unset($params[$param]);
                        } else {
                            throw new \InvalidArgumentException("{$at}.params.{$param} is unknown (supported: " . implode(', ', $paramsClass::names()) . ')');
                        }
                    }
                    $merged['params'] = $params;
                }
                $lines[(string) $locale][$key] = self::parseVoice($voice->name, $merged, $synthesizer, $at);
            }
        }
        return $lines;
    }

    private static function parseVoice(string $name, mixed $voice, string $synthesizer, string $at): SpeechVoice
    {
        if (!is_array($voice) || array_is_list($voice)) {
            throw new \InvalidArgumentException("{$at} must be an object (\"reference\": a WAV to clone, or null for the built-in voice)");
        }
        $known = ['reference', 'keys', 'seed', 'exaggeration', 'cfgWeight', 'profile', 'params', 'replacements'];
        foreach (array_keys($voice) as $key) {
            if (!in_array($key, $known, true)) {
                throw new \InvalidArgumentException("{$at}.{$key} is unknown (supported: " . implode(', ', $known) . ')');
            }
        }
        $path = substr($at, strlen('build.json speech.'));
        $paramsClass = SpeechSynthesizers::paramsClass($synthesizer);
        foreach (array_diff(SpeechParams::VOICE_FIELDS, $paramsClass::VOICE_FIELDS) as $field) {
            if (array_key_exists($field, $voice)) {
                throw new \InvalidArgumentException("{$at}.{$field} is a Chatterbox setting; synthesizer \"{$synthesizer}\" has none");
            }
        }
        $seed = $voice['seed'] ?? SpeechParams::FIELDS['seed']['default'];
        if (!is_int($seed)) {
            throw new \InvalidArgumentException("{$at}.seed must be an integer");
        }
        SpeechParams::check('seed', $seed, "{$at}.seed");
        $params = null;
        if (isset($voice['params'])) {
            if (!is_array($voice['params']) || ($voice['params'] !== [] && array_is_list($voice['params']))) {
                throw new \InvalidArgumentException("{$at}.params must be an object of speech parameters");
            }
            $params = $paramsClass::fromArray($voice['params'], "{$at}.params");
            if (!isset($voice['reference']) && $params->usesReference()) {
                throw new \InvalidArgumentException("{$at}.params: " . implode(', ', $paramsClass::REFERENCE_FIELDS) . ' need a reference WAV; the built-in voice has none');
            }
        }
        if ($synthesizer === SpeechSynthesizers::VOXCPM && !isset($voice['reference']) && !($params instanceof VoxCpmParams && $params->description !== null)) {
            throw new \InvalidArgumentException("{$at}: VoxCPM2 has no built-in voice - give it a reference WAV (designed once with speech:design) or params.description");
        }
        if ($synthesizer === SpeechSynthesizers::MOSS && !isset($voice['reference'])) {
            throw new \InvalidArgumentException("{$at}: MOSS-TTS has no built-in voice - give it a reference WAV (e.g. designed once with speech:design)");
        }
        $profile = null;
        if (isset($voice['profile'])) {
            if (!is_array($voice['profile']) || array_is_list($voice['profile'])) {
                throw new \InvalidArgumentException("{$at}.profile must be an object of VoiceProfile fields");
            }
            $overrides = [];
            foreach ($voice['profile'] as $field => $value) {
                if ($value !== null && !is_int($value) && !is_float($value)) {
                    throw new \InvalidArgumentException("{$at}.profile.{$field} must be a number");
                }
                $overrides[(string) $field] = $value;
            }
            $profile = (new VoiceProfile())->withOverrides($overrides);
        }

        return new SpeechVoice(
            $name,
            isset($voice['reference']) ? self::path($voice['reference'], "{$path}.reference") : null,
            self::stringList($voice['keys'] ?? null, "{$path}.keys"),
            $seed,
            self::number($voice['exaggeration'] ?? SpeechParams::FIELDS['exaggeration']['default'], 'exaggeration', "{$path}.exaggeration"),
            self::number($voice['cfgWeight'] ?? SpeechParams::FIELDS['cfgWeight']['default'], 'cfgWeight', "{$path}.cfgWeight"),
            $profile,
            $params,
            SpeechText::parseReplacements($voice['replacements'] ?? null, "{$at}.replacements"),
        );
    }

    private static function path(mixed $value, string $field): string
    {
        if (!is_string($value) || trim($value, '/\\ ') === '') {
            throw new \InvalidArgumentException("build.json speech.{$field} must be a project-relative path");
        }
        return rtrim($value, '/\\');
    }

    /** @return list<string> */
    private static function stringList(mixed $value, string $field): array
    {
        if ($value === null) {
            return [];
        }
        if (!is_array($value) || !array_is_list($value)) {
            throw new \InvalidArgumentException("build.json speech.{$field} must be a list of strings");
        }
        $list = [];
        foreach ($value as $item) {
            if (!is_string($item) || $item === '') {
                throw new \InvalidArgumentException("build.json speech.{$field} must be a list of strings");
            }
            $list[] = $item;
        }
        return $list;
    }

    /** @param list<string> $allowed */
    private static function choice(mixed $value, string $field, array $allowed): string
    {
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            throw new \InvalidArgumentException("build.json speech.{$field} must be one of: " . implode(', ', $allowed));
        }
        return $value;
    }

    /** A float voice field, in the range of {@see SpeechParams::FIELDS}. */
    private static function number(mixed $value, string $parameter, string $field): float
    {
        if (!is_int($value) && !is_float($value)) {
            $spec = SpeechParams::FIELDS[$parameter];
            throw new \InvalidArgumentException("build.json speech.{$field} must be a number between {$spec['min']} and {$spec['max']}");
        }
        return (float) SpeechParams::check($parameter, $value, "build.json speech.{$field}");
    }
}
