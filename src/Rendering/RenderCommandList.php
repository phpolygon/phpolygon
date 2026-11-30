<?php

declare(strict_types=1);

namespace PHPolygon\Rendering;

class RenderCommandList
{
    /** @var list<object> */
    private array $commands = [];

    public function add(object $command): void
    {
        $this->commands[] = $command;
    }

    /**
     * Empty the list for the next frame. A standing shader override (see setStandingShader()) is put back
     * as the first command, so it reaches every draw of every frame.
     */
    public function clear(): void
    {
        $this->commands = $this->standingShader === null ? [] : [$this->standingShader];
    }

    /** @var list<array{0: int, 1: int, 2: callable(RenderCommandList, \PHPolygon\ECS\World): void}> order, sequence, hook */
    private array $lateHooks = [];
    private int $lateHookSequence = 0;

    /**
     * Register a late hook: a callable run by {@see \PHPolygon\System\Renderer3DSystem::render()} after the engine
     * has appended everything it emits for the frame (lights, wind, snow, wetness, sandstorm, wave animation,
     * fieldtracing, draws) and before the transparent sort and the hand-over to the renderer. What it adds
     * therefore comes LAST in the list.
     *
     * Use it for the commands a game must have the final say over (sky, fog, image look / exposure, ground
     * wetness, ambient light) without fighting the engine systems over registration order. The renderer reads
     * the list in order: for `SetSky`, `SetFog`, `SetSkybox`, `SetImageLook`, `SetAmbientLight`,
     * `SetGroundWetness`, `SetSnowCover`, `SetSandstorm`, `SetWind`, `SetWaveAnimation`, `SetSeasonGrade`,
     * `SetFieldtracing` and `SetShaderParameter` the LAST command of a frame wins, so a hook that adds one
     * replaces the engine's. Lights accumulate (`SetDirectionalLight`, `AddPointLight`, `AddSpotLight`,
     * `AddRectLight`): a hook cannot replace those by adding, it has to rewrite the list
     * ({@see replaceCommands()}). The hook sees the finished list ({@see lastOfType()} reads the engine's own
     * `SetSky` etc.) and the world.
     *
     * Limit: the visibility pass has read camera, fog and sun before the hook runs, so a late `SetFog` changes the
     * picture but not that frame's culling.
     *
     * Hooks run in ascending $order, equal orders in registration order, every frame, until removed with
     * {@see removeLateHook()}. A hook that throws propagates (the frame fails, as for any system).
     *
     * @param callable(RenderCommandList, \PHPolygon\ECS\World): void $hook
     * @return int id for {@see removeLateHook()}
     */
    public function addLateHook(callable $hook, int $order = 0): int
    {
        $id = $this->lateHookSequence++;
        $this->lateHooks[] = [$order, $id, $hook];
        usort($this->lateHooks, static fn(array $a, array $b): int => $a[0] <=> $b[0] ?: $a[1] <=> $b[1]);

        return $id;
    }

    public function removeLateHook(int $id): void
    {
        $this->lateHooks = array_values(array_filter($this->lateHooks, static fn(array $h): bool => $h[1] !== $id));
    }

    /** Run the late hooks in order. Called by Renderer3DSystem; a custom render system that submits the list calls it too. */
    public function runLateHooks(\PHPolygon\ECS\World $world): void
    {
        foreach ($this->lateHooks as [, , $hook]) {
            $hook($this, $world);
        }
    }

    /**
     * A shader override that holds until it is replaced or reset, not for one frame. The renderer drops
     * its override at the start of each frame and the frame loop clears the list after submitting it, so
     * a SetShader added once reached exactly one frame. The ShaderManager sets this; a command that is
     * null (or SetShader with a null id) ends the repeat.
     */
    public function setStandingShader(?Command\SetShader $command): void
    {
        $this->standingShader = $command !== null && $command->shaderId !== null ? $command : null;
    }

    public function standingShader(): ?Command\SetShader
    {
        return $this->standingShader;
    }

    private ?Command\SetShader $standingShader = null;

    /**
     * Replace the whole list (e.g. after reordering it). The caller keeps
     * every command it does not mean to drop.
     *
     * @param list<object> $commands
     */
    public function replaceCommands(array $commands): void
    {
        $this->commands = $commands;
    }

    /** @return list<object> */
    public function getCommands(): array
    {
        return $this->commands;
    }

    /**
     * @template T of object
     * @param class-string<T> $type
     * @return list<T>
     */
    public function ofType(string $type): array
    {
        $result = [];
        foreach ($this->commands as $command) {
            if ($command instanceof $type) {
                $result[] = $command;
            }
        }
        return $result;
    }

    public function count(): int
    {
        return count($this->commands);
    }

    public function isEmpty(): bool
    {
        return $this->commands === [];
    }

    /**
     * Return the most recent command of the given type, or null when no
     * such command has been pushed this frame.
     *
     * Use this when a system needs to peek at frame-level state another
     * system has already published (e.g. ParticleSystem reading the
     * camera matrix produced by Camera3DSystem) - avoids open-coding a
     * scan of getCommands() at every call site.
     *
     * @template T of object
     * @param class-string<T> $type
     * @return T|null
     */
    public function lastOfType(string $type): ?object
    {
        for ($i = count($this->commands) - 1; $i >= 0; $i--) {
            if ($this->commands[$i] instanceof $type) {
                return $this->commands[$i];
            }
        }
        return null;
    }
}
