<?php

namespace App\Library\Website\Preview;

use App\Library\Website\Forms\WebsiteFormsModuleReferences;
use App\Library\Website\Media\WebsiteMediaPayload;
use App\Library\Website\WebsiteCatalogReferences;
use App\Models\Website;
use App\Models\WebsitePage;
use Closure;

/**
 * The view data for ONE page of a Website's CURRENT DRAFT (never the published revision), in the exact shape `public.website.page` takes.
 * Shared by the signed-in customer preview and the public `/preview{code}` address, so the two can never drift apart. The caller supplies
 * how a page's own address is built (`$urlFor`), because that is the only thing that differs between them.
 *
 * Contract §19: preview shows live Business state exactly as it will be resolved at the NEXT publish (§7.3 contact details are not pre-resolved).
 */
final class WebsiteDraftView
{
    public function __construct(
        private readonly WebsiteCatalogReferences $catalogReferences,
        private readonly WebsiteMediaPayload $media,
        private readonly WebsiteFormsModuleReferences $formsModule,
    ) {
    }

    /**
     * @param  Closure(WebsitePage): string  $urlFor
     * @return array<string, mixed>
     */
    public function data(Website $website, WebsitePage $page, Closure $urlFor): array
    {
        $assetsByUid = $website->assets()->get()->keyBy('uid')->map(fn ($asset) => $this->media->forAsset($asset))->all();

        $formsByUid = $website->forms()->get()->keyBy('uid')->map(fn ($form) => [
            'uid' => $form->uid,
            'name' => $form->name,
            'fields' => $form->fields,
            'submit_label' => $form->submit_label,
        ])->all();

        return [
            'website' => $website,
            'websiteMeta' => ['name' => $website->name, 'theme' => $website->theme ?? []],
            'page' => (object) [
                'uid' => $page->uid,
                'slug' => $page->slug,
                'title' => $page->title,
                'seo' => (object) [
                    'seo_title' => $page->seo_title,
                    'meta_description' => $page->meta_description,
                    'noindex' => $page->noindex,
                ],
            ],
            'sections' => $this->media->enrichSections($this->catalogReferences->resolveSections($page->sections ?? [], (int) $website->business_id)),
            'assetsByUid' => $assetsByUid,
            'formsByUid' => $formsByUid,
            'isPreview' => true,
            'navigationPages' => $website->pages()->orderBy('sort_order')->orderBy('id')->get()->map(fn ($candidate) => [
                'uid' => $candidate->uid,
                'title' => $candidate->title,
                'is_home' => $candidate->is_home,
                'slug' => $candidate->slug,
                'has_form' => collect($candidate->sections ?? [])->contains(fn ($section) => ($section['type'] ?? null) === 'form'
                    || (($section['type'] ?? null) === 'forms_module_form'
                        && $this->formsModule->renderable((array) ($section['data'] ?? []), $website, true) !== null)),
                'service_uid' => ($candidate->page_intent['service_uid'] ?? null)
                    ?: (str_starts_with((string) $candidate->slug, 'service-')
                        ? collect($candidate->sections ?? [])->map(fn ($section) => $section['data']['service_uid'] ?? null)->filter()->first()
                        : null),
                'role' => $candidate->page_role,
                'place' => $candidate->page_role === 'location' ? ($candidate->page_intent['place'] ?? null) : null,
                'url' => $urlFor($candidate),
            ])->all(),
        ];
    }
}
