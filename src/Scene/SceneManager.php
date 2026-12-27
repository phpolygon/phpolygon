<?php

declare(strict_types=1);

namespace PHPolygon\Scene;

use PHPolygon\Runtime\Warmup\Slice;
use PHPolygon\ECS\SystemInterface;
use PHPolygon\ECS\World;
use PHPolygon\Engine;
use PHPolygon\Event\SceneActivated;
use PHPolygon\Event\SceneDeactivated;
use PHPolygon\Event\SceneLoaded;
use PHPolygon\Event\SceneLoading;
use PHPolygon\Event\SceneUnloaded;
use PHPolygon\Event\SceneUnloading;
use PHPolygon\Log\Log;
use RuntimeException;

class SceneManager implements SceneManagerInterface
{
    /** @var array<string, class-string<Scene>> */
    private array $registry = [];

    /** @var array<string, Scene> */
    private array $loaded = [];

    private ?string $activeScene = null;

    /** @var array<int, bool> */
    private array $persistentEntities = [];

    /** @var array<string, array<string, int>> Maps scene name => declaration name => entity ID */
    private array $sceneEntities = [];

    /** @var array<string, list<SystemInterface>> Maps scene name => systems */
    private array $sceneSystems = [];

    public function __construct(
        private readonly Engine $engine,
    ) {}

    /**
     * @param class-string<Scene> $sceneClass
     */
    public function register(string $name, string $sceneClass): void
    {
        $this->registry[$name] = $sceneClass;
    }

    public function loadScene(string $name, LoadMode $mode = LoadMode::Single): void
    {
        if (!isset($this->registry[$name])) {
            throw new RuntimeException("Scene '{$name}' is not registered");
        }

        $started = hrtime(true);
        $events = $this->engine->events;
        $world = $this->engine->world;

        $events->dispatch(new SceneLoading($name));

        if ($mode === LoadMode::Single) {
            $this->unloadAllScenes();
        }

        // Instantiate scene
        $sceneClass = $this->registry[$name];
        $scene = new $sceneClass();

        // Register scene systems
        $systems = [];
        foreach ($scene->getSystems() as $systemClass) {
            $system = new $systemClass();
            $world->addSystem($system);
            $systems[] = $system;
        }
        $this->sceneSystems[$name] = $systems;

        // Build and materialize entities. A failure in build()/materialize()
        // must not leave the world with the scene's systems registered but no
        // entities — roll back and rethrow with context instead of silently
        // continuing with a half-built scene.
        $builder = new SceneBuilder();
        try {
            $scene->build($builder);
            $persistentNames = [];
            $entityMap = $builder->materializeAndRelease($world, $persistentNames);
        } catch (\Throwable $e) {
            $this->rollbackFailedLoad($name);
            Engine::logError((new SceneBuildException($name, $e))->getMessage());
            throw new SceneBuildException($name, $e);
        }
        $this->sceneEntities[$name] = $entityMap;
        unset($builder);

        // Track persistent entities
        foreach ($persistentNames as $declName => $_) {
            if (isset($entityMap[$declName])) {
                $this->persistentEntities[$entityMap[$declName]] = true;
            }
        }

        $this->loaded[$name] = $scene;
        $scene->onLoad($this->engine);

        // Activate if single mode or first scene
        if ($mode === LoadMode::Single || $this->activeScene === null) {
            $this->setActiveScene($name);
        }

        $events->dispatch(new SceneLoaded($name, $scene));
        if (Log::$hooks) {
            Log::scene('loaded', [$name, 'ms' => round((hrtime(true) - $started) / 1_000_000, 2)]);
        }
    }

    /**
     * Progressive variant of loadScene(): identical events, unload,
     * instantiation, system registration, persistent tracking, onLoad and
     * activation — but it drives the scene's buildProgressive() generator and
     * re-yields each value it produces, so the caller can render a frame
     * between build phases. materialize() (and everything after) runs once the
     * scene generator completes. The whole load is finished when this
     * generator is exhausted (no longer valid).
     *
     * @return \Generator<int, mixed, mixed, void>
     */
    public function loadSceneProgressive(string $name, LoadMode $mode = LoadMode::Single): \Generator
    {
        if (!isset($this->registry[$name])) {
            throw new RuntimeException("Scene '{$name}' is not registered");
        }

        $started = hrtime(true);
        $events = $this->engine->events;
        $world = $this->engine->world;

        $events->dispatch(new SceneLoading($name));

        if ($mode === LoadMode::Single) {
            $this->unloadAllScenes();
        }

        // Instantiate scene
        $sceneClass = $this->registry[$name];
        $scene = new $sceneClass();

        // Register scene systems
        $systems = [];
        foreach ($scene->getSystems() as $systemClass) {
            $system = new $systemClass();
            $world->addSystem($system);
            $systems[] = $system;
        }
        $this->sceneSystems[$name] = $systems;

        // Build entities phase by phase, re-yielding each phase to the caller.
        // As in loadScene(), any failure during the generator or materialize()
        // rolls back the partially registered scene and rethrows with context.
        $builder = new SceneBuilder();
        try {
            foreach ($scene->buildProgressive($builder) as $phase) {
                yield $phase;
            }
        } catch (\Throwable $e) {
            $this->rollbackFailedLoad($name);
            Engine::logError((new SceneBuildException($name, $e))->getMessage());
            throw new SceneBuildException($name, $e);
        }

        // A load driven in time slices pauses in the build above, never from here on: the world is updated between
        // two slices and must not see a scene that is half in it or not yet loaded.
        Slice::uninterrupted(function () use ($builder, $world, $name, $scene, $mode, $events, $started): void {
            try {
                // Materialize entities (single heavy step) once the build completes.
                $persistentNames = [];
                $entityMap = $builder->materializeAndRelease($world, $persistentNames);
            } catch (\Throwable $e) {
                $this->rollbackFailedLoad($name);
                Engine::logError((new SceneBuildException($name, $e))->getMessage());
                throw new SceneBuildException($name, $e);
            }
            $this->sceneEntities[$name] = $entityMap;

            // Track persistent entities
            foreach ($persistentNames as $declName => $_) {
                if (isset($entityMap[$declName])) {
                    $this->persistentEntities[$entityMap[$declName]] = true;
                }
            }

            $this->loaded[$name] = $scene;
            $scene->onLoad($this->engine);

            // Activate if single mode or first scene
            if ($mode === LoadMode::Single || $this->activeScene === null) {
                $this->setActiveScene($name);
            }

            $events->dispatch(new SceneLoaded($name, $scene));
            if (Log::$hooks) {
                Log::scene('loaded', [$name, 'ms' => round((hrtime(true) - $started) / 1_000_000, 2)]);
            }
        });
    }
    public function unloadScene(string $name): void
    {
        if (!isset($this->loaded[$name])) {
            return;
        }

        $started = hrtime(true);
        $scene = $this->loaded[$name];
        $events = $this->engine->events;
        $world = $this->engine->world;

        $events->dispatch(new SceneUnloading($name, $scene));

        if ($this->activeScene === $name) {
            $scene->onDeactivate($this->engine);
            $events->dispatch(new SceneDeactivated($name, $scene));
            $this->activeScene = null;
        }

        $scene->onUnload($this->engine);

        // Destroy non-persistent entities belonging to this scene
        foreach ($this->sceneEntities[$name] ?? [] as $entityId) {
            if (!isset($this->persistentEntities[$entityId]) && $world->isAlive($entityId)) {
                $world->destroyEntity($entityId);
            }
        }
        unset($this->sceneEntities[$name]);

        // Remove scene systems
        foreach ($this->sceneSystems[$name] ?? [] as $system) {
            $world->removeSystem($system);
        }
        unset($this->sceneSystems[$name]);

        unset($this->loaded[$name]);

        $events->dispatch(new SceneUnloaded($name));
        if (Log::$hooks) {
            Log::scene('unloaded', [$name, 'ms' => round((hrtime(true) - $started) / 1_000_000, 2)]);
        }

        // Activate next loaded scene if we had the active one
        if ($this->activeScene === null && !empty($this->loaded)) {
            $this->setActiveScene(array_key_first($this->loaded));
        }
    }

    public function getActiveScene(): ?Scene
    {
        if ($this->activeScene === null) {
            return null;
        }
        return $this->loaded[$this->activeScene] ?? null;
    }

    public function getActiveSceneName(): ?string
    {
        return $this->activeScene;
    }

    /** @return array<string, Scene> */
    public function getLoadedScenes(): array
    {
        return $this->loaded;
    }

    public function isLoaded(string $name): bool
    {
        return isset($this->loaded[$name]);
    }

    public function isRegistered(string $name): bool
    {
        return isset($this->registry[$name]);
    }

    public function markPersistent(int $entityId): void
    {
        $this->persistentEntities[$entityId] = true;
    }

    public function isPersistent(int $entityId): bool
    {
        return isset($this->persistentEntities[$entityId]);
    }

    public function addGlobalSystem(SystemInterface $system): void
    {
        $this->engine->world->addSystem($system);
    }

    /**
     * @return array<string, int>|null Entity map for given scene
     */
    public function getSceneEntities(string $sceneName): ?array
    {
        return $this->sceneEntities[$sceneName] ?? null;
    }

    private function setActiveScene(string $name): void
    {
        $events = $this->engine->events;

        // Deactivate current
        if ($this->activeScene !== null && isset($this->loaded[$this->activeScene])) {
            $current = $this->loaded[$this->activeScene];
            $current->onDeactivate($this->engine);
            $events->dispatch(new SceneDeactivated($this->activeScene, $current));
        }

        $this->activeScene = $name;
        $scene = $this->loaded[$name];
        $scene->onActivate($this->engine);
        $events->dispatch(new SceneActivated($name, $scene));
    }

    /**
     * Undo the side effects a loadScene()/loadSceneProgressive() call made
     * before build()/materialize() failed: the scene's systems were already
     * registered on the world (and would otherwise keep ticking against a
     * non-existent scene). The scene itself was never added to $this->loaded,
     * so there is nothing else to unwind.
     */
    private function rollbackFailedLoad(string $name): void
    {
        $world = $this->engine->world;
        foreach ($this->sceneSystems[$name] ?? [] as $system) {
            $world->removeSystem($system);
        }
        unset($this->sceneSystems[$name], $this->sceneEntities[$name]);
    }

    private function unloadAllScenes(): void
    {
        foreach (array_keys($this->loaded) as $name) {
            $this->unloadScene($name);
        }
    }
}
