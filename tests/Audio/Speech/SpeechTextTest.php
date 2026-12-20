<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Audio\Speech;

use PHPolygon\Audio\Speech\ChatterboxSynthesizer;
use PHPolygon\Audio\Speech\MossTtsSynthesizer;
use PHPolygon\Audio\Speech\SpeechConfig;
use PHPolygon\Audio\Speech\SpeechLine;
use PHPolygon\Audio\Speech\SpeechParams;
use PHPolygon\Audio\Speech\SpeechStatus;
use PHPolygon\Audio\Speech\SpeechSync;
use PHPolygon\Audio\Speech\SpeechText;
use PHPolygon\Audio\Speech\VoxCpmSynthesizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SpeechTextTest extends TestCase
{
    /**
     * Cache keys of the fixture, computed by the code before text rules and line
     * overrides existed. They change only with SpeechSync::VERSION or
     * VoiceChain::CHAIN_VERSION.
     */
    private const array PINNED = [
        'dialog.plain' => 'a65fad77aae482c2277ebb1bb9f3caa6427636c7baea3ae26237e7fbc48e4deb',
        'dialog.tuned' => '7cf8e049d97b627c0b358c3f1b5acc6ea66da4179b3ccebd668d1c38f9a1dcc5',
        'dialog.params' => '6ea1c2dfbc36f1926cb00491e3a5aa64d54aba0424405e6417d15b12b2b3c81d',
    ];

    private const array TEXTS = [
        'plain' => 'Hallo, ich bin dein Begleiter.',
        'tuned' => 'Warte – „jetzt“ (sofort)',
        'params' => 'Piep, piep:',
    ];

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phpolygon-speech-text-' . getmypid() . '-' . bin2hex(random_bytes(3));
        mkdir($this->dir . '/lang', 0755, true);
        mkdir($this->dir . '/ref', 0755, true);
        file_put_contents($this->dir . '/ref/a.wav', 'pinned reference');
        file_put_contents($this->dir . '/lang/de.json', json_encode(['dialog' => self::TEXTS], JSON_UNESCAPED_UNICODE));
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            /** @var \SplFileInfo $entry */
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->dir);
    }

    public function testLinesNoSettingTouchesKeepTheirCacheKey(): void
    {
        self::assertSame(self::PINNED, $this->keys($this->plan()));

        // Everything configured, nothing of it changes a line.
        $configured = $this->plan(
            [
                'text' => ['replacements' => ['fr' => ['Hallo' => 'Salut'], 'de' => ['Zebra' => 'Tsebra']]],
                'lines' => [
                    'en' => ['dialog.plain' => ['seed' => 5]],
                    'de' => [
                        'dialog.tuned' => ['seed' => 7, 'exaggeration' => 0.6, 'params' => ['temperature' => null]],
                        'dialog.params' => ['params' => ['cfmSteps' => 16]],
                    ],
                ],
            ],
            ['replacements' => ['de' => ['Giraffe' => 'Schiraffe']]],
        );
        self::assertSame(self::PINNED, $this->keys($configured));

        // Preparation leaves a finished sentence alone and changes the others.
        $prepared = $this->keys($this->plan(['text' => ['flatten' => true, 'close' => true]]));
        self::assertSame(self::PINNED['dialog.plain'], $prepared['dialog.plain']);
        self::assertNotSame(self::PINNED['dialog.tuned'], $prepared['dialog.tuned']);
        self::assertNotSame(self::PINNED['dialog.params'], $prepared['dialog.params']);
    }

    public function testOnlyRulesThatChangeALineMakeItStale(): void
    {
        $sync = $this->sync();
        $sync->sync($sync->plan());

        $statuses = [];
        foreach ($this->plan(['text' => ['replacements' => ['*' => ['Begleiter' => 'Beglaiter']]]]) as $line) {
            $statuses[$line->key] = $line->status;
        }
        self::assertSame(['dialog.plain' => SpeechStatus::Stale, 'dialog.tuned' => SpeechStatus::Current, 'dialog.params' => SpeechStatus::Current], $statuses);
    }

    public function testSynthesizerReadsTheSpokenTextWithTheLinesOverride(): void
    {
        $synthesizer = new FakeSynthesizer();
        $sync = $this->sync([
            'text' => ['flatten' => true, 'close' => true, 'replacements' => ['de' => ['jetzt' => 'nu']]],
            'lines' => ['de' => ['dialog.params' => ['seed' => 11, 'exaggeration' => 1, 'params' => ['temperature' => null, 'topP' => 0.9]]]],
        ], [], $synthesizer);
        $lines = $sync->plan();
        $sync->sync($lines);

        self::assertSame(self::TEXTS['tuned'], $lines[1]->text);
        self::assertSame('Warte, nu sofort.', $lines[1]->spokenText);
        self::assertSame('Warte, nu sofort.', $synthesizer->jobs[1]->text);

        $job = $synthesizer->jobs[2];
        self::assertSame(['Piep, piep.', 11, 1.0], [$job->text, $job->seed, $job->exaggeration]);
        self::assertInstanceOf(SpeechParams::class, $job->params);
        self::assertSame(['topP' => 0.9, 'cfmSteps' => 16], $job->params->toArray());
        self::assertNotSame(self::PINNED['dialog.params'], $lines[2]->cacheKey);
        self::assertSame(0, $synthesizer->jobs[0]->seed);
    }

    public function testDroppingEveryParamEqualsAVoiceWithoutParams(): void
    {
        $dropped = $this->plan(['lines' => ['de' => ['dialog.params' => ['params' => ['temperature' => null, 'cfmSteps' => null]]]]]);
        self::assertNotNull($dropped[2]->voice);
        self::assertTrue($dropped[2]->voice->params?->isDefault() ?? true);
        self::assertNotSame(self::PINNED['dialog.params'], $dropped[2]->cacheKey);
    }

    public function testALineThatPreparesToNothingIsUnspeakable(): void
    {
        file_put_contents($this->dir . '/lang/de.json', json_encode(['dialog' => ['plain' => '„“']], JSON_UNESCAPED_UNICODE));

        self::assertSame(SpeechStatus::Unspeakable, $this->plan(['text' => ['flatten' => true]])[0]->status);
    }

    /** @return iterable<string, array{array<array-key, string>, string, string}> */
    public static function replacementCases(): iterable
    {
        yield 'word start' => [['Guide' => 'Gide'], 'Guides, MisGuide', 'Gides, MisGuide'];
        yield 'capital ends a word' => [['E' => 'Eh'], 'E, Erster', 'Eh, Erster'];
        yield 'digit ends a word' => [['F1' => 'Eff one'], 'F1 F12', 'Eff one F12'];
        yield 'numeric key' => [[1947 => 'nineteen'], '1947 19470', 'nineteen 19470'];
        yield 'han, kana and hangul bound words' => [['AR' => 'A R'], '中AR文 でARへ AR로', '中A R文 でA Rへ A R로'];
        yield 'symbol anywhere' => [['===' => ' equals '], 'a===b', 'a equals b'];
        yield 'literal value' => [['X' => '$1 \\0'], 'X', '$1 \\0'];
        yield 'in order' => [['C plus' => 'see plus', 'C' => 'sea'], 'C plus C', 'see plus sea'];
    }

    /** @param array<array-key, string> $rules */
    #[DataProvider('replacementCases')]
    public function testReplacements(array $rules, string $text, string $spoken): void
    {
        self::assertSame($spoken, (new SpeechText(replacements: ['*' => $rules]))->prepare($text, 'en', 'en'));
    }

    public function testVoiceAndLocaleRulesComeFirst(): void
    {
        $text = new SpeechText(replacements: ['*' => ['a' => 'any', 'b' => 'any'], 'zh' => ['a' => 'language'], 'zh-TW' => ['a' => 'locale']]);

        self::assertSame('locale any', $text->prepare('a b', 'zh-TW', 'zh'));
        self::assertSame('voice any', $text->prepare('a b', 'zh-TW', 'zh', ['*' => ['a' => 'voice']]));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function closingCases(): iterable
    {
        yield 'open' => ['en', 'Go', 'Go.'];
        yield 'closed' => ['en', 'Go?', 'Go?'];
        yield 'ellipsis' => ['en', 'Wait…', 'Wait...'];
        yield 'trailing colon' => ['en', 'Note: ', 'Note.'];
        yield 'chinese' => ['zh', '你好', '你好。'];
        yield 'japanese comma' => ['ja', 'はい、', 'はい。'];
        yield 'japanese closed' => ['ja', 'はい。', 'はい。'];
        yield 'final mark inside brackets' => ['ja', '「はい。」', '「はい。」'];
    }

    #[DataProvider('closingCases')]
    public function testPreparation(string $language, string $text, string $spoken): void
    {
        self::assertSame($spoken, (new SpeechText(true, true))->prepare($text, $language, $language));
    }

    public function testWithoutSettingsTheTextIsUntouched(): void
    {
        self::assertSame(" a  „b“ …,\n", (new SpeechText())->prepare(" a  „b“ …,\n", 'en', 'en'));
    }

    public function testNumericKeysFromJsonAreRules(): void
    {
        $json = '{"replacements": {"de": {"0": "null"}, "en": {"1947": "nineteen forty-seven"}}}';
        $text = SpeechText::fromArray(json_decode($json, true));

        self::assertSame('null', $text->prepare('0', 'de', 'de'));
        self::assertSame('nineteen forty-seven', $text->prepare('1947', 'en', 'en'));
    }

    public function testEverySynthesizerClosesChineseAndJapaneseWithTheirMark(): void
    {
        $text = new SpeechText(close: true);
        foreach ([new ChatterboxSynthesizer(''), new VoxCpmSynthesizer(''), new MossTtsSynthesizer('')] as $synthesizer) {
            foreach (['zh_CN', 'schinese', 'zh-TW', 'ja', 'yue'] as $locale) {
                $language = $synthesizer->language($locale);
                if ($language !== null) {
                    self::assertSame('x。', $text->prepare('x', $locale, $language), $synthesizer::class . " {$locale}");
                }
            }
        }
    }

    public function testLineOverrideDropsTheReferenceTranscript(): void
    {
        $config = SpeechConfig::fromBuildJson([
            'keys' => ['dialog.*'], 'synthesizer' => 'moss',
            'voices' => ['one' => ['reference' => 'ref/a.wav', 'params' => ['referenceText' => 'Transcript.', 'audioTopK' => 20]]],
            'lines' => ['de' => ['dialog.plain' => ['params' => ['referenceText' => null]]]],
        ]);

        self::assertSame(['audioTopK' => 20], $config?->voiceFor('dialog.plain', 'de')?->params?->toArray());
        self::assertSame(['audioTopK' => 20, 'referenceText' => 'Transcript.'], $config->voiceFor('dialog.plain', 'en')?->params?->toArray());
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidSettings(): iterable
    {
        yield 'text field' => [['text' => ['upper' => true]], 'speech.text.upper is unknown'];
        yield 'text flag' => [['text' => ['close' => 1]], 'speech.text.close must be true or false'];
        yield 'rule value' => [['text' => ['replacements' => ['de' => ['a' => 1]]]], 'speech.text.replacements.de'];
        yield 'line field' => [['lines' => ['de' => ['dialog.plain' => ['reference' => 'x.wav']]]], 'speech.lines.de.dialog.plain.reference is unknown'];
        yield 'line seed' => [['lines' => ['de' => ['dialog.plain' => ['seed' => -1]]]], 'speech.lines.de.dialog.plain.seed must be a number between'];
        yield 'line null' => [['lines' => ['de' => ['dialog.plain' => ['seed' => null]]]], 'must not be null'];
        yield 'line exaggeration' => [['lines' => ['de' => ['dialog.plain' => ['exaggeration' => 9]]]], 'speech.lines.de.dialog.plain.exaggeration must be a number between'];
        yield 'line param' => [['lines' => ['de' => ['dialog.plain' => ['params' => ['speed' => 1]]]]], 'speech.lines.de.dialog.plain.params.speed is unknown'];
        yield 'dropped unknown param' => [['lines' => ['de' => ['dialog.plain' => ['params' => ['speed' => null]]]]], 'params.speed is unknown'];
        yield 'reference param without reference' => [['lines' => ['de' => ['dialog.plain' => ['params' => ['referenceStart' => 1]]]]], 'speech.lines.de.dialog.plain.params'];
        yield 'unspoken key' => [['lines' => ['de' => ['menu.start' => ['seed' => 1]]]], 'not spoken'];
        yield 'other synthesizer' => [['synthesizer' => 'moss', 'lines' => ['de' => ['dialog.plain' => ['cfgWeight' => 0.2]]]], 'speech.lines.de.dialog.plain.cfgWeight is a Chatterbox setting'];
    }

    /** @param array<string, mixed> $settings */
    #[DataProvider('invalidSettings')]
    public function testInvalidSettingsAreRejected(array $settings, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        // Chatterbox voices without a reference (the built-in voice); MOSS needs one.
        $voice = ['reference' => isset($settings['synthesizer']) ? 'ref/a.wav' : null];
        SpeechConfig::fromBuildJson($settings + ['keys' => ['dialog.*'], 'voices' => ['one' => $voice]]);
    }

    /**
     * The pinned fixture: three voices, one plain, one tuned, one with params.
     *
     * @param array<string, mixed> $speech more build.json speech settings
     * @param array<string, mixed> $plainVoice more settings of the plain voice
     */
    private function sync(array $speech = [], array $plainVoice = [], ?FakeSynthesizer $synthesizer = null): SpeechSync
    {
        $config = SpeechConfig::fromBuildJson($speech + [
            'locales' => 'lang', 'output' => 'voice', 'keys' => ['dialog.*'],
            'voices' => [
                'plain' => ['reference' => null] + $plainVoice,
                'tuned' => ['reference' => 'ref/a.wav', 'keys' => ['dialog.tuned'], 'seed' => 7, 'exaggeration' => 0.6, 'profile' => ['pitch' => 0.8]],
                'params' => ['reference' => 'ref/a.wav', 'keys' => ['dialog.params'], 'params' => ['temperature' => 0.6, 'cfmSteps' => 16]],
            ],
        ]);
        self::assertNotNull($config);
        return new SpeechSync($config, $this->dir, $synthesizer ?? new FakeSynthesizer());
    }

    /**
     * @param array<string, mixed> $speech
     * @param array<string, mixed> $plainVoice
     * @return list<SpeechLine>
     */
    private function plan(array $speech = [], array $plainVoice = []): array
    {
        return $this->sync($speech, $plainVoice)->plan();
    }

    /**
     * @param list<SpeechLine> $lines
     * @return array<string, string>
     */
    private function keys(array $lines): array
    {
        return array_column(array_map(static fn (SpeechLine $l): array => [$l->key, $l->cacheKey], $lines), 1, 0);
    }
}
