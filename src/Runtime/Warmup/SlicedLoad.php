<?php

declare(strict_types=1);

namespace PHPolygon\Runtime\Warmup;

/**
 * A progressive load (typically {@see \PHPolygon\Scene\SceneManager::loadSceneProgressive()}) in time slices: the same
 * generator as ever, run a piece per frame while light screens are shown. It pauses at {@see Slice::point()}; a scene
 * load never pauses while the world is being filled.
 *
 * ```php
 * SlicedLoad::holdWhile(fn () => $notice->isOpen());           // the unsplittable last step waits for this
 * $load = SlicedLoad::start($engine->splashWork(), $engine->scenes->loadSceneProgressive('world'), $onPhase);
 * // every frame from then on (the engine steps it during both splashes on its own):
 * if (!$load->step(0.008)) { // loaded
 * }
 * ```
 *
 * The scene's build calls {@see gate()} after its last phase. Start it only when everything the build reads
 * (language, settings, materials) is set up and no longer changes.
 */
final class SlicedLoad
{
    /** @var (\Closure(): bool)|null whether a screen is up that must not get the heavy last step */
    private static ?\Closure $holds = null;

    private ?\Throwable $error = null;

    private function __construct(private readonly WarmupRunner $work, private readonly string $id) {}

    /** False with the env var PHPOLYGON_SPLASH_WORK=0: nothing is stepped during the splashes, load in one go. */
    public static function enabled(): bool
    {
        $env = getenv('PHPOLYGON_SPLASH_WORK');

        return !(is_string($env) && in_array(strtolower(trim($env)), ['0', 'off', 'false', 'no'], true));
    }

    /**
     * @param \Generator<mixed> $load primed or not; its own work happens between the yields
     * @param \Closure(mixed): void $onPhase told what the load yields, before that phase runs
     * @param string $id the task id in $work, unique there
     */
    public static function start(
        WarmupRunner $work,
        \Generator $load,
        \Closure $onPhase,
        float $sliceSeconds = 0.008,
        string $id = 'load',
    ): self {
        $sliced = new self($work, $id);
        $work->add(new SlicedWarmupTask($id, static function () use ($sliced, $load, $onPhase): void {
            try {
                while ($load->valid()) {
                    $load->next();
                    if ($load->valid()) {
                        $onPhase($load->current());
                    }
                }
            } catch (\Throwable $e) {
                $sliced->error = $e;
            }
        }, sliceSeconds: $sliceSeconds));

        return $sliced;
    }

    /**
     * Go on for about this long. Also rethrows what broke the load, whoever ran the slice it broke in.
     *
     * @return bool whether work is left
     * @phpstan-impure
     */
    public function step(float $budgetSeconds): bool
    {
        $this->work->step($budgetSeconds);
        if ($this->error !== null) {
            throw $this->error;
        }

        return !$this->done();
    }

    public function done(): bool
    {
        // The engine steps the same runner: the task's own state counts, not only what this class saw.
        $status = $this->work->results()[$this->id]['status'] ?? null;

        return $this->error === null && $status === WarmupRunner::DONE;
    }

    /** @param (\Closure(): bool)|null $holds */
    public static function holdWhile(?\Closure $holds): void
    {
        self::$holds = $holds;
    }

    /**
     * Called by a scene build right before the world gets filled: that step cannot be split, so a sliced load waits
     * here while a screen holds it. Outside a slice it passes.
     */
    public static function gate(): void
    {
        while (self::$holds !== null && (self::$holds)() && Slice::pause()) {
            usleep(1000);
        }
    }
}
