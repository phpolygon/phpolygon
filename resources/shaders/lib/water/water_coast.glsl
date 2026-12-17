
// ================================================================
//  Water library: coast field (PHPolygon\Rendering\Water\WaterShading)
//  u_water_coast holds a Terrain\CoastTexture: R = signed shoreline
//  distance, G = water depth, B = coverage. u_water_coast_map maps
//  world xz to its uv, u_water_coast_range decodes R and G.
// ================================================================

// x = signed distance to the shoreline in metres (> 0 open water, < 0 land),
// y = water depth in metres, z = coverage (0 = no coast raster speaks here:
// far, deep water). Without a coast set: open water 10 km from any shore.
vec3 waterCoast(vec2 xz) {
    vec4 range = u_water_coast_range;
    if (range.y <= 0.0) {
        return vec3(1.0e4, 1.0e4, 0.0);
    }
    vec2 uv = clamp((xz - u_water_coast_map.xy) * u_water_coast_map.zw, 0.0, 1.0);
    vec3 t = textureLod(u_water_coast, uv, 0.0).rgb;
    float d = t.r * (range.x + range.y) - range.x;
    return vec3(mix(range.y, d, t.b), mix(range.z, t.g * range.z, t.b), t.b);
}

// Wet band on land above a shoreline, 0..1: 1 at the water's edge, 0 beyond
// `reach` metres inland. `runup` metres move the edge with the swash: it climbs
// and falls back once per `period` seconds, offset along the coast so the line
// is not one straight front (runup 0 = a still band). `landDistance` is the
// distance inland (the coast field's distance, negated).
float waterShoreWetness(vec2 xz, float landDistance, float t, float reach, float runup, float period) {
    if (landDistance > reach + runup) {
        return 0.0;
    }
    float swash = 0.0;
    if (runup > 0.0 && period > 0.0) {
        float phase = t / period + noise(mod(xz, 512.0) * 0.06) * 2.0;
        // A quick climb, a slower retreat.
        float f = fract(phase);
        swash = f < 0.3 ? smoothstep(0.0, 0.3, f) : 1.0 - smoothstep(0.3, 1.0, f);
    }
    float edge = reach + runup * swash;
    float jitter = (noise(mod(xz, 512.0) * 0.9) - 0.5) * 0.25 * reach;
    return 1.0 - smoothstep(edge * 0.35, edge, landDistance + jitter);
}

// Foam along a shoreline, 0..1, from the signed distance d (metres, > 0 water):
// a broken line at the water's edge plus bands that run shoreward and break.
// look: x = width of the edge line, y = spacing of the bands, z = their speed
// (m/s), w = how far out the bands reach (metres). Grain is wrapped every
// 256 m so value noise keeps its precision far from the origin.
//
// The bands hang on the water: their grain is sampled at a position carried
// shoreward along the coast normal by the distance the bands have travelled, and
// their break-up follows the band they belong to (its index, along the coast), so
// a bright patch moves with its band instead of standing at a world position.
// The edge line stays at the shore; it pulses with a swash offset along the coast,
// so the whole line does not flash at once.
//
// tune (waterShoreFoamTuned): x = swash period in seconds (default 7, > 0),
// y = scale of the grain (default 1: 2 = twice as fine, 0.5 = twice as coarse),
// z = scale of the break-up along the coast (default 1), w = strength of the edge
// line (default 1, 0 = no line). waterShoreFoam() is the defaults.
const vec4 WATER_SHORE_FOAM_TUNE = vec4(7.0, 1.0, 1.0, 1.0);

// `travelled` = metres the bands have run shoreward so far, `swashCycles` = the
// swash's phase in periods. With constant settings they are t * look.z and t /
// period; a game whose wave state changes the speed or the period integrates them
// itself and hands them in, so nothing jumps when a setting changes.
float waterShoreFoamPhased(vec2 xz, float d, vec4 look, vec4 tune, float travelled, float swashCycles) {
    if (d > max(look.x, look.w)) {
        return 0.0;
    }
    // Coast normal (towards the sea) from the distance field, 1 m apart.
    vec2 n = vec2(waterCoast(xz + vec2(1.0, 0.0)).x - waterCoast(xz - vec2(1.0, 0.0)).x,
                  waterCoast(xz + vec2(0.0, 1.0)).x - waterCoast(xz - vec2(0.0, 1.0)).x);
    float nl = length(n);
    n = nl > 1.0e-3 ? n / nl : vec2(1.0, 0.0);
    float along = dot(xz, vec2(-n.y, n.x));
    float gs = max(tune.y, 0.01);

    vec2 g = mod(xz, 256.0);
    float edgeGrain = noise(g * (15.0 * gs)) * 0.5 + noise(g * (30.0 * gs)) * 0.3 + noise(g * (60.0 * gs)) * 0.2;
    float swash = 0.55 + 0.45 * sin(6.2831853 * swashCycles + along * 0.08 + noise(vec2(along * 0.05, 3.0)) * 6.2831853);
    float line = (1.0 - smoothstep(0.0, look.x, max(d, 0.0))) * smoothstep(0.25, 0.55, edgeGrain) * swash * max(tune.w, 0.0);

    // Bands: a constant phase moves toward smaller d as the bands travel.
    float bandPos = (d + travelled) / look.y;
    float phase = fract(bandPos);
    float band = smoothstep(0.78, 0.92, phase) * (1.0 - smoothstep(0.92, 1.0, phase));
    vec2 carried = mod(xz + n * mod(travelled, 256.0), 256.0);
    float grain = noise(carried * (15.0 * gs)) * 0.5 + noise(carried * (30.0 * gs)) * 0.3 + noise(carried * (60.0 * gs)) * 0.2;
    float breakUp = smoothstep(0.35, 0.7, noise(vec2(mod(along, 256.0) * (0.35 * max(tune.z, 0.01)), mod(floor(bandPos), 64.0) * 7.31)));
    float bands = band * breakUp * (1.0 - smoothstep(0.0, look.w, d)) * smoothstep(0.2, 0.5, grain);
    return clamp(max(line, bands), 0.0, 1.0);
}

float waterShoreFoamTuned(vec2 xz, float d, float t, vec4 look, vec4 tune) {
    return waterShoreFoamPhased(xz, d, look, tune, t * look.z, t / max(tune.x, 1.0e-3));
}

float waterShoreFoam(vec2 xz, float d, float t, vec4 look) {
    return waterShoreFoamTuned(xz, d, t, look, WATER_SHORE_FOAM_TUNE);
}
