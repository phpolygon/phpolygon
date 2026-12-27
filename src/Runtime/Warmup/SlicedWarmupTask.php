<?php

declare(strict_types=1);

namespace PHPolygon\Runtime\Warmup;

/**
 * A warm-up task whose work is ordinary code, not a generator: it runs in a fiber and is left for the next frame at
 * a {@see Slice::point()} once its slice is used up. So a long build becomes sliceable without being rewritten.
 *
 * The longest stretch without a pause point is the longest the task can hold a frame.
 */
final class SlicedWarmupTask implements WarmupTask
{
    /**
     * @param list<string> $dependsOn
     * @param (\Closure(): float)|null $clock seconds, for tests; null = hrtime
     */
    public function __construct(
        private readonly string $id,
        private readonly \Closure $work,
        private readonly ?string $labelKey = null,
        private readonly float $weight = 1.0,
        private readonly array $dependsOn = [],
        private readonly float $sliceSeconds = 0.008,
        private readonly ?\Closure $clock = null,
    ) {}

    public function id(): string
    {
        return $this->id;
    }

    public function labelKey(): ?string
    {
        return $this->labelKey;
    }

    public function weight(): float
    {
        return $this->weight;
    }

    public function dependsOn(): array
    {
        return $this->dependsOn;
    }

    public function run(): \Generator
    {
        $work = $this->work;
        /** @var \Fiber<void, void, void, void> $fiber */
        $fiber = new \Fiber(static function () use ($work): void {
            $work();
        });
        while (true) {
            Slice::run($fiber, $this->sliceSeconds, $this->clock);
            if ($fiber->isTerminated()) {
                return;
            }
            yield;
        }
    }
}
