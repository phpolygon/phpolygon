<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\Attribute\Category;
use PHPolygon\ECS\Attribute\Hidden;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Serializable;

/**
 * Weather state driven by temperature, humidity, and atmospheric conditions.
 * Attach to a single entity per scene (usually the same as DayNightCycle).
 */
#[Serializable]
#[Category('Environment')]
class Weather extends AbstractComponent
{
    // --- Atmosphere ---

    /** Cloud coverage 0–1 (0 = clear, 1 = overcast) */
    #[Property]
    public float $cloudCoverage;

    /** Humidity 0–1 (affects precipitation probability) */
    #[Property]
    public float $humidity;

    /** Current temperature in °C (determines rain vs. snow) */
    #[Hidden]
    public float $temperature;

    // --- Precipitation (mutually exclusive based on temperature) ---

    /** Rain intensity 0–1 (only when temperature > 2°C) */
    #[Hidden]
    public float $rainIntensity = 0.0;

    /** Snow intensity 0–1 (only when temperature <= 2°C) */
    #[Hidden]
    public float $snowIntensity = 0.0;

    // --- Storm ---

    /** Storm intensity 0–1 (requires clouds + high temp + humidity) */
    #[Hidden]
    public float $stormIntensity = 0.0;

    /** Lightning flash 0–1 (brief impulse during storms) */
    #[Hidden]
    public float $lightningFlash = 0.0;

    #[Hidden]
    public float $lightningTimer = 0.0;

    /**
     * How wet the ground is 0..1: soaks at once with the rain, dries over
     * Renderer3DSystem::DRY_SECONDS after it (single writer: Renderer3DSystem, unless {@see self::$forced}).
     */
    #[Hidden]
    public float $groundWetness = 0.0;

    /** Snow lying on the ground 0..1, built up and melted by Renderer3DSystem (single writer, unless {@see self::$forced}). */
    #[Hidden]
    public float $snowCover = 0.0;

    /**
     * Below this world height no rain arrives (the sea level of a world with
     * underwater areas): no wet ground, no drops. Null = everywhere.
     */
    #[Property]
    public ?float $dryBelowY = null;

    /** Colour of the sand or dust a sandstorm carries (linear). */
    #[Property(editorHint: 'color')]
    public ?\PHPolygon\Rendering\Color $sandstormColor = null;

    /** Direction of the last strike about the world Y axis (radians, 0 = +Z), for the sky. */
    #[Hidden]
    public float $lightningAzimuth = 0.0;

    // --- Visibility ---

    /** Fog density 0–1 */
    #[Hidden]
    public float $fogDensity = 0.0;

    /** Sandstorm intensity 0–1 (wind + dry conditions) */
    #[Hidden]
    public float $sandstormIntensity = 0.0;

    // --- State machine ---

    #[Hidden]
    public WeatherState $state;

    /** Weather time in seconds (real seconds × $timeScale) – drives the humidity drift. */
    #[Hidden]
    public float $stateTimer = 0.0;

    /** Seconds for smooth transitions between weather states */
    #[Property]
    public float $transitionDuration;

    /**
     * Day length (real seconds) the WeatherSystem rates are tuned for – the
     * DayNightCycle default. At this day length the humidity drift swings
     * with periods of ~5 and ~15 minutes, i.e. the weather turns a few times
     * per day.
     */
    public const float TUNED_DAY_SECONDS = 600.0;

    /**
     * How fast the weather evolves (humidity drift, cloud build-up and
     * break-up, rain / snow / storm / fog / sandstorm ramps). 1 = the engine
     * tuning for a {@see self::TUNED_DAY_SECONDS} day. A scene with a longer
     * day passes {@see self::timeScaleForDay()} so the weather keeps pace
     * with its clock instead of turning every few minutes. Lightning flashes
     * stay in real time.
     */
    #[Property]
    public float $timeScale = 1.0;

    /**
     * How much of the rain wets walls and props 0..1 ({@see \PHPolygon\Rendering\Command\SetGroundWetness::$wallWetness}),
     * passed through by Renderer3DSystem. 0 = only the ground, as before.
     */
    #[Property]
    public float $wallWetness = 0.0;

    /**
     * Scripted weather: the game writes the values (rain, clouds, humidity, fog, storm, snow, ground wetness,
     * snow cover) itself, from its own clock or a script. While true {@see \PHPolygon\System\WeatherSystem} does not
     * evolve them (it still advances the timer, the lightning flash decay and the state label) and
     * {@see \PHPolygon\System\Renderer3DSystem} neither dries the ground nor melts the snow: it passes
     * $groundWetness, $snowCover and $wallWetness on as they are. Off = the physical model, as before.
     */
    #[Property]
    public bool $forced = false;

    public function __construct(
        float $cloudCoverage = 0.3,
        float $humidity = 0.5,
        float $temperature = 22.0,
        float $transitionDuration = 30.0,
        float $timeScale = 1.0,
        ?float $dryBelowY = null,
        bool $forced = false,
        float $wallWetness = 0.0,
    ) {
        $this->forced = $forced;
        $this->wallWetness = $wallWetness;
        $this->dryBelowY = $dryBelowY;
        $this->cloudCoverage = $cloudCoverage;
        $this->humidity = $humidity;
        $this->temperature = $temperature;
        $this->transitionDuration = $transitionDuration;
        $this->timeScale = max(0.0, $timeScale);
        $this->state = WeatherState::Clear;
    }

    /**
     * Time scale that keeps the weather at the same pace relative to the day
     * for a day of $daySeconds real seconds (e.g. 3600 → 1/6).
     */
    public static function timeScaleForDay(float $daySeconds): float
    {
        return self::TUNED_DAY_SECONDS / max(1.0, $daySeconds);
    }

    /** Whether precipitation is active (rain or snow) */
    public function isPrecipitating(): bool
    {
        return $this->rainIntensity > 0.05 || $this->snowIntensity > 0.05;
    }

    /**
     * How much the weather darkens the day, 0 (clear) .. 1 (storm): the strongest of
     * overcast cloud (0.5 coverage and below counts for nothing, full cover for 0.75),
     * rain, snow, storm and fog. For gating artificial light (room lamps that switch on
     * when it gets dark enough) independent of the time of day.
     */
    public function lightDarkness(): float
    {
        $cloud = max(0.0, min(1.0, ($this->cloudCoverage - 0.5) / 0.5)) * 0.75;

        return max(0.0, min(1.0, max($cloud, $this->rainIntensity, $this->snowIntensity, $this->stormIntensity, $this->fogDensity)));
    }

    /** Whether it's snowing (temperature-dependent) */
    public function isSnowing(): bool
    {
        return $this->temperature <= 2.0 && $this->snowIntensity > 0.05;
    }
}
