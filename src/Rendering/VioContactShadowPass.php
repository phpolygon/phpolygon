<?php

declare(strict_types=1);

namespace PHPolygon\Rendering;

/**
 * Screen-space contact shadows for {@see VioRenderer3D}'s MRT frames: a short march
 * toward the sun through the G-buffer (contact_shadow.frag) into a target of the
 * G-buffer's size, which composite.frag averages over 3x3 pixels and multiplies onto
 * the sun term. The march needs the average: whether it meets a thin occluder depends
 * on where its samples fall.
 *
 * They run where real ambient occlusion is on (the same quality decision) while the
 * sun is up. PHPOLYGON_CONTACT_SHADOWS=0 turns them off. Kept in a trait so the
 * renderer's own code only gains hooks.
 */
trait VioContactShadowPass
{
    /** Strength of the screen-space contact shadows on the sun term. */
    public const float CONTACT_SHADOW_STRENGTH = 0.85;
    /** Length of the march toward the sun and assumed thickness of what it meets, metres. */
    private const float CONTACT_SHADOW_LENGTH = 0.6;
    private const float CONTACT_SHADOW_THICKNESS = 0.25;
    /** Texture unit of the march result in the composite. */
    private const int CONTACT_SHADOW_SLOT = 7;

    private ?\VioRenderTarget $contactShadowTarget = null;
    private int $contactShadowWidth = 0;
    private int $contactShadowHeight = 0;
    private bool $contactShadowThisFrame = false;

    /** March into the contact shadow target. Runs between the MRT geometry passes and the composite. */
    private function renderContactShadowPass(): void
    {
        $this->contactShadowThisFrame = false;
        $gbuffer = $this->mrtGbufferTexture();
        $quad = $this->screenQuad;
        $view = $this->currentViewMatrix;
        $projection = $this->currentProjectionMatrix;
        $sun = $this->frameSunDirection;
        if ($gbuffer === null || $quad === null || $view === null || $projection === null || $sun === null || $sun->y <= 0.02
            || !isset($this->shaderCache['contact_shadow']) || !$this->ssaoEnabledThisFrame()
            || getenv('PHPOLYGON_CONTACT_SHADOWS') === '0') {
            return;
        }
        $w = max(1, $this->mrtWidth);
        $h = max(1, $this->mrtHeight);
        if ($this->contactShadowTarget === null || $this->contactShadowWidth !== $w || $this->contactShadowHeight !== $h) {
            // FP16: alpha carries the linear view depth for the composite's average.
            $this->contactShadowTarget = vio_render_target($this->ctx, ['width' => $w, 'height' => $h, 'hdr' => true]) ?: null;
            $this->contactShadowWidth = $w;
            $this->contactShadowHeight = $h;
        }
        $target = $this->contactShadowTarget;
        if ($target === null) {
            return;
        }
        $l = $view->transformDirection($sun)->normalize();
        $p = $projection->toArray();

        vio_bind_render_target($this->ctx, $target);
        vio_viewport($this->ctx, 0, 0, $w, $h);
        vio_clear($this->ctx, 1, 0, 0, 0);
        $this->bindPostProcessPipeline('contact_shadow', true);
        vio_bind_texture($this->ctx, $gbuffer, 0);
        vio_set_uniform($this->ctx, 'u_gbuffer', 0);
        vio_set_uniform($this->ctx, 'u_contact', [$l->x, $l->y, $l->z, self::CONTACT_SHADOW_STRENGTH]);
        vio_set_uniform($this->ctx, 'u_contact_ray', [self::CONTACT_SHADOW_LENGTH, self::CONTACT_SHADOW_THICKNESS, 0.0, 0.0]);
        vio_set_uniform($this->ctx, 'u_proj00', $p[0]);
        vio_set_uniform($this->ctx, 'u_proj11', $p[5]);
        vio_set_uniform($this->ctx, 'u_uv_flip_y', $this->conventions()->flipRenderTargetClipY() ? -1.0 : 1.0);
        vio_draw($this->ctx, $quad);
        vio_unbind_render_target($this->ctx);
        $this->contactShadowThisFrame = true;
        $this->gpuMark('contact');
    }

    /** Hand the march result to the bound composite program, or switch its read off. */
    private function bindContactShadow(): void
    {
        $on = $this->contactShadowThisFrame && $this->contactShadowTarget !== null;
        $texture = $on ? vio_render_target_texture($this->contactShadowTarget) : $this->whiteTexture;
        if ($texture !== null) {
            vio_bind_texture($this->ctx, $texture, self::CONTACT_SHADOW_SLOT);
            vio_set_uniform($this->ctx, 'u_contact_map', self::CONTACT_SHADOW_SLOT);
        }
        vio_set_uniform($this->ctx, 'u_contact_on', $on ? 1.0 : 0.0);
    }
}
