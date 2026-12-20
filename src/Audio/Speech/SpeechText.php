<?php

declare(strict_types=1);

namespace PHPolygon\Audio\Speech;

/**
 * What the synthesizer is given to read, derived from a translated line:
 * build.json `speech.text` plus the voice's own `replacements`. With nothing
 * configured (or no rule matching) a line is spoken exactly as written.
 *
 * Order: {@see self::PUNCTUATION} flattening (`flatten`), pronunciation
 * replacements, whitespace collapse (`flatten` or `close`), closing mark
 * (`close`).
 *
 * A replacement key that starts with a letter, digit or `_` only matches at a
 * word start ("Guide" also matches "Guides"); one that ends in a capital or a
 * digit ("E", "F5") only up to a word end. Han, kana and Hangul bound a word
 * like a space. A symbol key matches anywhere. Values are taken literally.
 */
final readonly class SpeechText
{
    /** The replacement table of every locale. */
    public const string ANY_LOCALE = '*';

    /** Typography the models stumble over, turned into plain punctuation. */
    public const array PUNCTUATION = [
        ' – ' => ', ',
        '–' => ', ',
        '—' => ', ',
        '…' => '...',
        '’' => "'",
        '█' => '',
        '„' => '',
        '“' => '',
        '”' => '',
        '"' => '',
        '«' => '',
        '»' => '',
        // A space, not nothing: "f(5)" must not read as "f5".
        '(' => ' ',
        ')' => ' ',
    ];

    /**
     * Sentence-final marks. A line without one lets the model keep talking past
     * the text, so `close` appends one.
     */
    private const string FINAL_MARKS = '.!?…。！？؟։।॥။።۔';

    /** A character that continues a word next to a replacement key. */
    private const string WORD_CHAR = '(?![\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}])[\p{L}\p{N}_]';

    /**
     * @param bool $flatten flatten typography (quotes, brackets, dashes, ellipsis)
     * @param bool $close end every line with `.` (`。` for Chinese, Cantonese included, and Japanese) unless it already ends a sentence
     * @param array<string, array<array-key, string>> $replacements locale, language or `*` => written => spoken, applied in order
     */
    public function __construct(
        public bool $flatten = false,
        public bool $close = false,
        public array $replacements = [],
    ) {}

    /**
     * build.json `speech.text`.
     *
     * @throws \InvalidArgumentException
     */
    public static function fromArray(mixed $data): self
    {
        if ($data === null) {
            return new self();
        }
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            throw new \InvalidArgumentException('build.json speech.text must be an object like {"flatten": true, "close": true, "replacements": {"en": {"AI": "A-I"}}}');
        }
        $known = ['flatten', 'close', 'replacements'];
        foreach (array_keys($data) as $key) {
            if (!in_array($key, $known, true)) {
                throw new \InvalidArgumentException("build.json speech.text.{$key} is unknown (supported: " . implode(', ', $known) . ')');
            }
        }
        $flatten = $data['flatten'] ?? false;
        if (!is_bool($flatten)) {
            throw new \InvalidArgumentException('build.json speech.text.flatten must be true or false');
        }
        $close = $data['close'] ?? false;
        if (!is_bool($close)) {
            throw new \InvalidArgumentException('build.json speech.text.close must be true or false');
        }
        return new self(
            $flatten,
            $close,
            self::parseReplacements($data['replacements'] ?? null, 'build.json speech.text.replacements'),
        );
    }

    /**
     * Replacement tables by locale: {"de": {"written": "spoken"}, "*": {...}}.
     *
     * @return array<string, array<array-key, string>> keys that are numbers become int keys in PHP
     * @throws \InvalidArgumentException
     */
    public static function parseReplacements(mixed $data, string $field): array
    {
        if ($data === null) {
            return [];
        }
        $shape = "{$field} must map a locale (or \"*\") to {\"written\": \"spoken\"}";
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            throw new \InvalidArgumentException($shape);
        }
        $tables = [];
        foreach ($data as $locale => $table) {
            // No list check here: {"0": "zero"} decodes to a PHP list.
            if (!is_array($table)) {
                throw new \InvalidArgumentException($shape);
            }
            $rules = [];
            foreach ($table as $from => $to) {
                if ((string) $from === '' || !is_string($to)) {
                    throw new \InvalidArgumentException("{$field}.{$locale}: every entry needs a non-empty key and a string value");
                }
                $rules[$from] = $to;
            }
            $tables[(string) $locale] = $rules;
        }
        return $tables;
    }

    /**
     * The text as the model reads it. The voice's tables come before the shared
     * ones, each in the order locale, language, `*`; of two rules with the same
     * key the first wins.
     *
     * @param string $locale the translation locale, e.g. "zh-TW"
     * @param string $language the synthesizer's language id, e.g. "zh"
     * @param array<string, array<array-key, string>> $voiceReplacements
     */
    public function prepare(string $text, string $locale, string $language, array $voiceReplacements = []): string
    {
        if ($this->flatten) {
            $text = strtr($text, self::PUNCTUATION);
        }

        $rules = [];
        foreach ([$voiceReplacements, $this->replacements] as $tables) {
            foreach ([$locale, $language, self::ANY_LOCALE] as $name) {
                $rules += $tables[$name] ?? [];
            }
        }
        foreach ($rules as $from => $to) {
            $from = (string) $from;
            $start = preg_match('/^[\p{L}\p{N}_]/u', $from) === 1 ? '(?<!' . self::WORD_CHAR . ')' : '';
            $end = preg_match('/[\p{Lu}\p{N}]$/u', $from) === 1 ? '(?!' . self::WORD_CHAR . ')' : '';
            // null = not valid UTF-8: leave the text as it is.
            $text = preg_replace_callback('/' . $start . preg_quote($from, '/') . $end . '/u', static fn (): string => $to, $text) ?? $text;
        }

        if (!$this->flatten && !$this->close) {
            return $text;
        }
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);

        return $this->close ? self::closeSentence($text, $language) : $text;
    }

    private static function closeSentence(string $text, string $language): string
    {
        // Trailing commas, colons and dashes would still read as "more to come".
        $text = preg_replace('/[\s,;:\-，、；：]+$/u', '', $text) ?? $text;
        // A final mark may sit inside closing quotes or brackets.
        $core = preg_replace('/[\p{Pe}\p{Pf}\p{Pi}"\']+$/u', '', $text) ?? $text;
        if ($core === '') {
            return '';
        }
        if (str_contains(self::FINAL_MARKS, mb_substr($core, -1))) {
            return $text;
        }
        return $text . (in_array($language, ['zh', 'yue', 'ja'], true) ? '。' : '.');
    }
}
