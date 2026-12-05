<?php

namespace App\Library\Website;

use App\Enums\Website\WebsiteSectionType;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\ValidationException;

/**
 * Website Generation + Hosting Slice A contract §7/§16/§19. The single
 * source of truth for validating a page's `sections` JSON array against
 * the bounded Website Component Library. An unknown `type`, or a `data`
 * shape that fails validation, is rejected outright — never partially
 * persisted (contract §7). Used by both WebsiteDraftPageService (draft
 * save) and the AI output contract (§16, with asset references
 * forbidden entirely per that section's v1 simplification).
 */
final class WebsiteSectionValidator
{
    public const MAX_SECTIONS_PER_PAGE = 40;

    /**
     * @param array $sections the raw, decoded sections array
     * @param array $validAssetUids uids of assets belonging to this Website
     * @param bool $allowAssetReferences false for AI-generated output (§16) —
     *        any non-empty asset reference is itself a validation failure
     * @param array $validFormUids uids of WebsiteForm rows belonging to this
     *        Website — a `form` section's form_uid must match one of these
     * @param array $validFormsModuleUids the Forms-module Website references (FormDeployment uids) of THIS
     *        Website's Business — a `forms_module_form` section's reference must be one of them
     * @param bool $requireImageOnImageText false ONLY for the guided-generation
     *        pre-binding pass (acceptance-correction round 2, Blocker 1):
     *        AI is forbidden from ever supplying an asset reference
     *        ($allowAssetReferences=false already enforces that), so an
     *        `image_text` section it writes can never legally carry a
     *        non-empty `image` value either — this section's own image
     *        is filled afterward by MediaBindingService, from a real
     *        asset the AI never chose. The ordinary draft/editor path
     *        (WebsiteDraftPageService::createPage(), unchanged) always
     *        leaves this true: a customer-edited `image_text` section
     *        still requires a real, chosen photo.
     * @return array the validated (structurally unchanged) sections array
     * @throws ValidationException
     */
    public function validate(array $sections, array $validAssetUids, bool $allowAssetReferences = true, array $validFormUids = [], bool $requireImageOnImageText = true, array $validFormsModuleUids = []): array
    {
        $errors = [];

        if (count($sections) > self::MAX_SECTIONS_PER_PAGE) {
            $errors['sections'][] = 'A page may have at most ' . self::MAX_SECTIONS_PER_PAGE . ' sections.';
            throw ValidationException::withMessages($errors);
        }

        foreach ($sections as $index => $section) {
            if (! is_array($section) || ! isset($section['type'], $section['data']) || ! is_array($section['data'])) {
                $errors["sections.{$index}"][] = 'Each section must have a type and a data object.';

                continue;
            }

            $type = WebsiteSectionType::tryFrom((string) $section['type']);

            if ($type === null) {
                $errors["sections.{$index}.type"][] = 'Unknown section type.';

                continue;
            }

            try {
                $this->validateData($type, $section['data'], $validAssetUids, $allowAssetReferences, $validFormUids, $requireImageOnImageText, $validFormsModuleUids);
            } catch (ValidationException $e) {
                foreach ($e->errors() as $field => $messages) {
                    $errors["sections.{$index}.{$field}"] = $messages;
                }
            }
        }

        if (! empty($errors)) {
            throw ValidationException::withMessages($errors);
        }

        return $sections;
    }

    /**
     * @throws ValidationException
     */
    private function validateData(WebsiteSectionType $type, array $data, array $validAssetUids, bool $allowAssetReferences, array $validFormUids = [], bool $requireImageOnImageText = true, array $validFormsModuleUids = []): void
    {
        $rules = match ($type) {
            WebsiteSectionType::Hero => [
                'heading' => 'required|string|max:120',
                'subheading' => 'nullable|string|max:240',
                'background_image' => 'nullable|string',
                'image_focus' => 'nullable|in:center,top,bottom,left,right',
                'primary_cta' => 'nullable|array',
                'primary_cta.label' => 'required_with:primary_cta|string|max:40',
                'primary_cta.url' => 'required_with:primary_cta|string',
                'secondary_cta' => 'nullable|array',
                'secondary_cta.label' => 'required_with:secondary_cta|string|max:40',
                'secondary_cta.url' => 'required_with:secondary_cta|string',
            ],
            WebsiteSectionType::Text => [
                'heading' => 'nullable|string|max:120',
                'body' => 'required|string|max:12000',
                // An owner-written document or content band, kept as structured blocks (heading / paragraph / list). The body above is
                // the plain-text equivalent. Links inside are validated and rendered by PageContent::inline(); there is no HTML here.
                'icon' => 'nullable|string',
                'blocks' => 'nullable|array|max:400',
                'blocks.*.type' => 'required_with:blocks|in:heading,paragraph,list',
                'blocks.*.level' => 'nullable|integer|min:2|max:4',
                'blocks.*.text' => 'nullable|string|max:6000',
                'blocks.*.items' => 'nullable|array|max:80',
                'blocks.*.items.*.text' => 'nullable|string|max:1000',
                'blocks.*.items.*.name' => 'nullable|string|max:200',
                'blocks.*.items.*.description' => 'nullable|string|max:1500',
                'blocks.*.items.*.url' => 'nullable|string|max:500',
            ],
            WebsiteSectionType::ImageText => [
                'heading' => 'nullable|string|max:120',
                'body' => 'required|string|max:3000',
                'image' => $requireImageOnImageText ? 'required|string' : 'nullable|string',
                'image_position' => 'required|in:left,right',
                // Reference "Event Spotlight" intro collage: an optional second photo and a derived hashtag accent.
                'image_secondary' => 'nullable|string',
                'collage' => 'nullable|boolean',
                'accent_tag' => 'nullable|string|max:60',
            ],
            WebsiteSectionType::Services => [
                'heading' => 'nullable|string|max:120',
                'items' => 'required|array|max:12',
                'items.*.name' => 'required|string|max:120',
                'items.*.description' => 'nullable|string|max:1200',
                'items.*.price_label' => 'nullable|string|max:40',
                'items.*.image' => 'nullable|string',
                // A booth's own additional photos (bound from that booth only, never from the gallery); at most two.
                'items.*.extra_images' => 'nullable|array|max:2',
                'items.*.extra_images.*' => 'string',
                'editorial' => 'nullable|boolean',
                'eyebrow' => 'nullable|string|max:80',
                'intro' => 'nullable|string|max:800',
                'item_label' => 'nullable|string|max:40',
                // Luxury Photo Booth link lists (events / areas) and the button under the areas list.
                'link_list' => 'nullable|boolean',
                'fill_areas' => 'nullable|boolean',
                'name_suffix' => 'nullable|string|max:60',
                'button_label' => 'nullable|string|max:40',
            ],
            WebsiteSectionType::Testimonials => [
                'heading' => 'nullable|string|max:120',
                'intro' => 'nullable|string|max:300',
                'badge_image' => 'nullable|string',
                'items' => 'required|array|max:10',
                'items.*.quote' => 'required|string|max:400',
                'items.*.author_name' => 'required|string|max:80',
                'items.*.author_title' => 'nullable|string|max:80',
            ],
            WebsiteSectionType::Faq => [
                'heading' => 'nullable|string|max:120',
                'open_first' => 'nullable|boolean',
                'hide_more' => 'nullable|boolean',
                'items' => 'required|array|max:20',
                'items.*.question' => 'required|string|max:200',
                'items.*.answer' => 'required|string|max:1000',
            ],
            WebsiteSectionType::Cta => [
                'heading' => 'required|string|max:120',
                'body' => 'nullable|string|max:1500',
                'body_size' => 'nullable|in:compact',
                // Optional photo tile (Greenbelt's "popular dates" strip) and the small icon above a heading (Luxury Photo Booth bands).
                'image' => 'nullable|string',
                'icon' => 'nullable|string',
                // The strip of the owner's own photos under the heading (at most four).
                'eyebrow' => 'nullable|string|max:80',
                'note' => 'nullable|string|max:60',
                'strip_images' => 'nullable|array|max:4',
                'strip_images.*' => 'string',
                'buttons' => 'required|array|min:1|max:2',
                'buttons.*.label' => 'required|string|max:40',
                'buttons.*.url' => 'required|string',
            ],
            WebsiteSectionType::ContactDetails => [
                'show_phone' => 'required|boolean',
                'show_email' => 'required|boolean',
                'show_address' => 'required|boolean',
                // The owner's footer wording (Luxury Photo Booth design).
                'footer_taglines' => 'nullable|string|max:90',
                'footer_service_line' => 'nullable|string|max:160',
                'footer_copyright' => 'nullable|string|max:160',
                'menu_labels' => 'nullable|string|max:600',
            ],
            WebsiteSectionType::TrustStrip => [
                'facts' => 'required|array|min:1|max:4',
                'facts.*' => 'nullable|string|max:70',
            ],
            WebsiteSectionType::InquiryPanel => [
                'heading' => 'required|string|max:120',
                'body' => 'nullable|string|max:300',
                'cta' => 'required|array',
                'cta.label' => 'required|string|max:40',
                'cta.url' => 'required|string',
                'show_phone' => 'required|boolean',
                'facts' => 'nullable|array|max:4',
                'facts.*' => 'string|max:120',
            ],
            WebsiteSectionType::Gallery => [
                'heading' => 'nullable|string|max:120',
                'items' => 'required|array|min:1|max:100',
                'items.*.image' => 'required|string',
                // An award or press logo may link to the owner's own https address.
                'items.*.link_url' => 'nullable|string|max:500',
                // A gallery tile the owner marked wide (16:9) or square: shown cropped to that shape.
                'items.*.shape' => 'nullable|in:wide,square',
            ],
            // Customer-uploaded MP4s (WebsiteAssetUploadService::storeVideo), referenced by asset uid like images are.
            WebsiteSectionType::Video => [
                'heading' => 'nullable|string|max:120',
                'items' => 'required|array|min:1|max:6',
                'items.*.video' => 'required|string',
                'items.*.poster' => 'nullable|string',
                'items.*.title' => 'nullable|string|max:120',
                'items.*.caption' => 'nullable|string|max:300',
            ],
            WebsiteSectionType::Form => [
                'heading' => 'nullable|string|max:120',
                'form_uid' => 'required|string',
            ],
            // A Forms-module form: only a reference (the uid of a Website-source FormDeployment), never a URL or markup.
            WebsiteSectionType::FormsModuleForm => [
                'heading' => 'nullable|string|max:120',
                'forms_module_deployment_uid' => 'required|string|max:64',
            ],
            // Built entirely by MediaBindingService::bindBackdrops() from
            // real BusinessBackdropImage rows, never AI-authored — image
            // references are resolved URLs (BusinessBackdropImage::url()),
            // not Website-asset uids, since a backdrop's photos are
            // Business-owned, not Website-owned (see
            // create_business_backdrops_table migration).
            WebsiteSectionType::Backdrops => [
                'heading' => 'nullable|string|max:120',
                // Optional paragraph under the heading (the owner's own wording for a destination page).
                'intro' => 'nullable|string|max:1500',
                'intro_size' => 'nullable|in:small,medium,large',
                'items' => 'required|array|min:1|max:20',
                'items.*.name' => 'required|string|max:160',
                'items.*.description' => 'nullable|string|max:800',
                'items.*.availability' => 'required|boolean',
                'items.*.images' => 'required|array|min:1|max:10',
                'items.*.images.*.url' => 'required|string',
                'items.*.images.*.alt_text' => 'nullable|string|max:160',
                // An owner-chosen website photo for the row, and a different one shown on phones (asset references).
                'items.*.image' => 'nullable|string',
                'items.*.mobile_image' => 'nullable|string',
                'items.*.link_label' => 'nullable|string|max:40',
                'items.*.link_to' => 'nullable|in:gallery,backdrops,availability',
                'items.*.link_style' => 'nullable|in:link,button',
            ],
            // The wizard's single optional editorial/story section —
            // images ARE ordinary WebsiteAsset uids (this content is
            // website-presentation-specific, not a reusable canonical
            // business fact), so it is asset-reference-checked exactly
            // like Gallery/Services below.
            WebsiteSectionType::CustomSection => [
                'heading' => 'required|string|max:120',
                'body' => 'required|string|max:5000',
                'layout' => 'required|in:image_left,image_right,stacked,grid',
                'images' => 'nullable|array|max:12',
                'images.*' => 'string',
            ],
        };

        // Reference-design presentation hooks (all optional, bounded vocabularies; escaped on output).
        $rules['ref'] = 'nullable|string|regex:/^[a-z0-9-]{1,32}$/';
        $rules['space_above'] = 'nullable|in:half,none';
        if ($type === WebsiteSectionType::TrustStrip && ($data['ref'] ?? null) === 'marquee') {
            // The event-category ticker lists the owner's real event types; the plain facts strip stays capped at four.
            $rules['facts'] = 'required|array|min:1|max:12';
        }
        if ($type === WebsiteSectionType::Hero) {
            $rules['eyebrow'] = 'nullable|string|max:80';
            $rules['compact'] = 'nullable|boolean';
            $rules['icon'] = 'nullable|string';
            $rules['announcement'] = 'nullable|string|max:160';
            $rules['review_badge'] = 'nullable|array';
            $rules['review_badge.rating'] = 'required_with:review_badge|string|regex:/^[1-5](\.\d)?$/';
            $rules['review_badge.count'] = 'required_with:review_badge|integer|min:1|max:99999';
            $rules['review_badge.source'] = 'required_with:review_badge|in:Google';
        }
        if ($type === WebsiteSectionType::Testimonials) {
            $rules['badge'] = 'nullable|array';
            $rules['badge.rating'] = 'required_with:badge|string|regex:/^[1-5](\.\d)?$/';
            $rules['badge.count'] = 'required_with:badge|integer|min:1|max:99999';
            $rules['badge.source'] = 'required_with:badge|in:Google';
        }

        $validator = ValidatorFacade::make($data, $rules);
        $validator->validate();

        $this->validateUrls($type, $data);
        $this->validateAssetReferences($type, $data, $validAssetUids, $allowAssetReferences);

        if ($type === WebsiteSectionType::Form && ! in_array($data['form_uid'], $validFormUids, true)) {
            throw ValidationException::withMessages(['form_uid' => ['Unknown or foreign form reference.']]);
        }

        if ($type === WebsiteSectionType::FormsModuleForm && ! in_array($data['forms_module_deployment_uid'], $validFormsModuleUids, true)) {
            throw ValidationException::withMessages(['forms_module_deployment_uid' => ['Unknown or foreign Forms reference.']]);
        }
    }

    /**
     * @throws ValidationException
     */
    private function validateUrls(WebsiteSectionType $type, array $data): void
    {
        $urlFields = match ($type) {
            WebsiteSectionType::Hero => ['primary_cta.url', 'secondary_cta.url'],
            WebsiteSectionType::InquiryPanel => ['cta.url'],
            WebsiteSectionType::Cta => ['buttons.*.url'],
            default => [],
        };

        $errors = [];

        if ($type === WebsiteSectionType::Gallery) {
            foreach ((array) ($data['items'] ?? []) as $i => $item) {
                if (isset($item['link_url']) && \App\Library\Website\Design\WebsiteLegalLinks::clean($item['link_url']) === null) {
                    $errors["items.{$i}.link_url"][] = 'The link must be an https address.';
                }
            }
        }

        if ($type === WebsiteSectionType::Text) {
            foreach ((array) ($data['blocks'] ?? []) as $b => $block) {
                foreach ((array) ($block['items'] ?? []) as $i => $item) {
                    if (isset($item['url']) && ! WebsiteUrlRules::isValid((string) $item['url'])) {
                        $errors["blocks.{$b}.items.{$i}.url"][] = 'The URL must be https, tel: or mailto: only.';
                    }
                }
            }
        }

        foreach ($urlFields as $field) {
            if (str_contains($field, '*')) {
                $buttons = $data['buttons'] ?? [];
                foreach ($buttons as $i => $button) {
                    // A `cta` button is the one place the internal-link
                    // engine (Website Generator + Local SEO Completion)
                    // points a visitor at another page on the SAME
                    // Website — e.g. a service page's "See all services"
                    // button — so it alone accepts a root-relative path
                    // alongside https/tel/mailto (WebsiteUrlRules::
                    // isValid()'s bounded $allowInternalPath extension).
                    if (isset($button['url']) && ! WebsiteUrlRules::isValid((string) $button['url'], allowInternalPath: true)) {
                        $errors["buttons.{$i}.url"][] = 'The URL must be https, tel:, mailto:, or a same-site path only.';
                    }
                }

                continue;
            }

            [$group, $key] = explode('.', $field);

            // A hero button is the most common "go to my contact page" link an owner edits, and the designed
            // templates already resolve a same-site path to the real page address (WebsiteCtaResolver::sectionCta),
            // so it accepts the same bounded root-relative path a `cta` button does - never a raw internal URL.
            if (isset($data[$group][$key]) && ! WebsiteUrlRules::isValid((string) $data[$group][$key], allowInternalPath: true)) {
                $errors[$field][] = 'The URL must be https, tel:, mailto:, or a same-site path only.';
            }
        }

        if (! empty($errors)) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @throws ValidationException
     */
    private function validateAssetReferences(WebsiteSectionType $type, array $data, array $validAssetUids, bool $allowAssetReferences): void
    {
        $assetFields = match ($type) {
            WebsiteSectionType::Hero => ['background_image', 'icon'],
            WebsiteSectionType::ImageText => ['image', 'image_secondary'],
            WebsiteSectionType::Cta => ['image', 'icon'],
            WebsiteSectionType::Text => ['icon'],
            WebsiteSectionType::Testimonials => ['badge_image'],
            default => [],
        };

        $errors = [];

        foreach ($assetFields as $field) {
            $this->checkAssetValue($data[$field] ?? null, $field, $validAssetUids, $allowAssetReferences, $errors);
        }

        if ($type === WebsiteSectionType::Cta) {
            foreach ((array) ($data['strip_images'] ?? []) as $j => $stripUid) {
                $this->checkAssetValue(is_string($stripUid) ? $stripUid : null, "strip_images.{$j}", $validAssetUids, $allowAssetReferences, $errors);
            }
        }

        if ($type === WebsiteSectionType::Services || $type === WebsiteSectionType::Gallery) {
            foreach (($data['items'] ?? []) as $i => $item) {
                $this->checkAssetValue($item['image'] ?? null, "items.{$i}.image", $validAssetUids, $allowAssetReferences, $errors);

                foreach ((array) ($item['extra_images'] ?? []) as $j => $extra) {
                    $this->checkAssetValue(is_string($extra) ? $extra : null, "items.{$i}.extra_images.{$j}", $validAssetUids, $allowAssetReferences, $errors);
                }
            }
        }

        if ($type === WebsiteSectionType::Backdrops) {
            foreach (($data['items'] ?? []) as $i => $item) {
                $this->checkAssetValue($item['image'] ?? null, "items.{$i}.image", $validAssetUids, $allowAssetReferences, $errors);
                $this->checkAssetValue($item['mobile_image'] ?? null, "items.{$i}.mobile_image", $validAssetUids, $allowAssetReferences, $errors);
            }
        }

        if ($type === WebsiteSectionType::Video) {
            foreach (($data['items'] ?? []) as $i => $item) {
                $this->checkAssetValue($item['video'] ?? null, "items.{$i}.video", $validAssetUids, $allowAssetReferences, $errors);
                $this->checkAssetValue($item['poster'] ?? null, "items.{$i}.poster", $validAssetUids, $allowAssetReferences, $errors);
            }
        }

        if ($type === WebsiteSectionType::CustomSection) {
            foreach (($data['images'] ?? []) as $i => $imageUid) {
                $this->checkAssetValue($imageUid ?? null, "images.{$i}", $validAssetUids, $allowAssetReferences, $errors);
            }
        }

        if (! empty($errors)) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function checkAssetValue(?string $value, string $field, array $validAssetUids, bool $allowAssetReferences, array &$errors): void
    {
        if (empty($value)) {
            return;
        }

        if (! $allowAssetReferences) {
            $errors[$field][] = 'Asset references are not permitted in AI-generated content.';

            return;
        }

        if (! in_array($value, $validAssetUids, true)) {
            $errors[$field][] = 'Unknown or foreign asset reference.';
        }
    }
}
