<?php

namespace App\Library\Forms\Embed;

/**
 * The HTML an owner pastes into their own website to show ONE form deployment.
 *
 * `?embed=1` marks the frame as an external embed: the public form then resolves the deployment's saved
 * EmbedAppearance server-side (so changing the appearance needs no re-copy) and reports its content height to the
 * page. The script is MotionGrove's existing frame-height listener (public/js/website-form-frame.js): it sizes ONLY
 * this iframe, only for a message from its own window and origin. A website builder that strips the script keeps the
 * fixed 720px height, so the form is still fully usable (scrolling inside the frame) — just not auto-sized.
 * A snippet copied before this change has no `embed=1` and keeps the current look and a fixed height.
 */
final class FormEmbedSnippet
{
    public const FALLBACK_HEIGHT = 720;

    public static function url(string $deploymentUid): string
    {
        return route('public.forms.show', ['deploymentUid' => $deploymentUid, 'embed' => 1]);
    }

    public static function html(string $deploymentUid, string $title): string
    {
        return '<iframe src="'.e(self::url($deploymentUid)).'" data-deployment-uid="'.e($deploymentUid).'" title="'.e($title).'"'
            .' width="100%" height="'.self::FALLBACK_HEIGHT.'" style="border:0;width:100%;display:block" loading="lazy"></iframe>'."\n"
            .'<script src="'.e(url('js/website-form-frame.js')).'" async></script>';
    }
}
