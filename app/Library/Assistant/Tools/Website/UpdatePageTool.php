<?php

namespace App\Library\Assistant\Tools\Website;

use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantMissingInformation;
use App\Library\Assistant\Capability\Risk;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\Website\WebsiteDraftPageService;
use App\Models\WebsitePage;

/** Draft-only edits to one page: SEO title and description, page title, or one exact piece of wording. Never publishes. */
final class UpdatePageTool extends BaseAction
{
    use SelectsWebsite;

    protected const KEY = 'update_website_page';

    protected const TITLE = 'Edit a website page (draft)';

    protected const MODULE = 'website';

    protected const RISK = Risk::Medium;

    protected const PERMISSIONS = ['website'];

    protected const FEATURES = ['website_generation'];

    public function __construct(private readonly WebsiteDraftPageService $pages)
    {
    }

    public function description(): string
    {
        return 'Edit a website page draft. args: page (title or "home"), and any of title, seo_title (max 70), meta_description (max 160), find + replace (exact wording already on the page). The live site changes only when published.';
    }

    public function rules(): array
    {
        return [
            'page' => ['nullable', 'string', 'max:150'],
            'title' => ['nullable', 'string', 'min:1', 'max:150'],
            'seo_title' => ['nullable', 'string', 'max:70'],
            'meta_description' => ['nullable', 'string', 'max:160'],
            'find' => ['nullable', 'string', 'min:3', 'max:500'],
            'replace' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $page = $this->onePage($context, $args['page'] ?? null);
        $changes = [];
        $lines = [$this->line('Page', (string) $page->title)];

        foreach (['title' => 'Title', 'seo_title' => 'SEO title', 'meta_description' => 'Search description'] as $field => $label) {
            if (isset($args[$field]) && trim((string) $args[$field]) !== (string) $page->{$field}) {
                $changes[$field] = trim((string) $args[$field]);
                $lines[] = $this->line($label, ((string) $page->{$field} === '' ? '(empty)' : (string) $page->{$field}) . ' → ' . $changes[$field]);
            }
        }

        $wording = null;

        if (isset($args['find'])) {
            if (! isset($args['replace'])) {
                throw new AssistantMissingInformation(['What should that wording be replaced with?']);
            }

            [, $matches] = $this->replaceIn($page->sections ?? [], (string) $args['find'], (string) $args['replace']);

            if ($matches === 0) {
                throw new AssistantMissingInformation(["I couldn't find that exact wording on the page. Paste the current wording as it appears."]);
            }

            $wording = ['find' => (string) $args['find'], 'replace' => (string) $args['replace']];
            $lines[] = $this->line('Wording (' . $matches . '×)', $args['find'] . ' → ' . $args['replace']);
        }

        if ($changes === [] && $wording === null) {
            throw new AssistantMissingInformation(['What should change on that page?']);
        }

        return new ActionPreview(
            title: 'Edit page draft',
            lines: $lines,
            effects: ['Only the draft changes. Your live website is not touched until you publish.'],
            recipients: [],
            cost: null,
            resolved: ['page_uid' => (string) $page->uid, 'changes' => $changes, 'wording' => $wording],
            confirmLabel: 'Save draft',
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        $page = $this->pageByUid($context, (string) $resolved['page_uid']);

        return [$page->title, $page->seo_title, $page->meta_description, $page->sections];
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        return $this->exclusively($context, fn (): ActionOutcome => $this->save($context, $resolved));
    }

    private function save(AssistantContext $context, array $resolved): ActionOutcome
    {
        $page = $this->pageByUid($context, (string) $resolved['page_uid']);
        $attributes = [
            'title' => $page->title, 'slug' => $page->slug, 'is_home' => (bool) $page->is_home, 'sections' => $page->sections ?? [],
            'seo_title' => $page->seo_title, 'meta_description' => $page->meta_description, 'noindex' => (bool) $page->noindex,
        ];
        $attributes = array_merge($attributes, $resolved['changes']);

        if ($resolved['wording'] !== null) {
            [$attributes['sections']] = $this->replaceIn($attributes['sections'], $resolved['wording']['find'], $resolved['wording']['replace']);
        }

        try {
            $this->pages->updatePage($this->website($context), $page, $attributes);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw new AssistantActionRefused('page_refused', (string) collect($e->errors())->flatten()->first());
        }

        return new ActionOutcome('The page draft was saved.', $this->url($context, 'customer.workspaces.businesses.website.preview', [$page->uid]));
    }

    /** Replace exact wording in every text value of the sections. Returns [sections, number of replacements]. */
    private function replaceIn(array $sections, string $find, string $replace): array
    {
        $total = 0;
        $walk = function (mixed $value) use (&$walk, &$total, $find, $replace): mixed {
            if (is_array($value)) {
                return array_map($walk, $value);
            }

            if (is_string($value) && str_contains($value, $find)) {
                $total += substr_count($value, $find);

                return str_replace($find, $replace, $value);
            }

            return $value;
        };

        return [$walk($sections), $total];
    }
}
