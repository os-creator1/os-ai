<?php

namespace App\Library\Assistant\Tools\Website;

use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\Capability\Risk;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\Website\WebsiteDraftPageService;
use Illuminate\Support\Str;

final class CreatePageTool extends BaseAction
{
    use SelectsWebsite;

    protected const KEY = 'create_website_page';

    protected const TITLE = 'Add a website page (draft)';

    protected const MODULE = 'website';

    protected const RISK = Risk::Medium;

    protected const PERMISSIONS = ['website'];

    protected const FEATURES = ['website_generation'];

    public function __construct(private readonly WebsiteDraftPageService $pages)
    {
    }

    public function description(): string
    {
        return 'Add an empty draft page to the website. args: title, seo_title (optional), meta_description (optional). Sections are then added in the Website editor.';
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'min:2', 'max:150'],
            'seo_title' => ['nullable', 'string', 'max:70'],
            'meta_description' => ['nullable', 'string', 'max:160'],
        ];
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $website = $this->website($context);
        $title = trim((string) $args['title']);
        $slug = Str::slug($title);

        if ($slug === '' || $website->pages()->where('slug', $slug)->exists()) {
            throw new AssistantActionRefused('page_exists', 'There is already a page with that address.');
        }

        return new ActionPreview(
            title: 'Add page draft',
            lines: [$this->line('Title', $title), $this->line('Address', '/' . $slug)],
            effects: ['Adds a draft page. Your live website is not touched until you publish.'],
            recipients: [],
            cost: null,
            resolved: ['title' => $title, 'slug' => $slug, 'seo_title' => $args['seo_title'] ?? null, 'meta_description' => $args['meta_description'] ?? null],
            confirmLabel: 'Add page',
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        return ['slug_taken' => $this->website($context)->pages()->where('slug', $resolved['slug'])->exists()];
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        return $this->exclusively($context, fn (): ActionOutcome => $this->add($context, $resolved));
    }

    private function add(AssistantContext $context, array $resolved): ActionOutcome
    {
        try {
            $page = $this->pages->createPage($this->website($context), $resolved + ['is_home' => ! $this->website($context)->pages()->where('is_home', true)->exists(), 'sections' => []]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw new AssistantActionRefused('page_refused', (string) collect($e->errors())->flatten()->first());
        }

        return new ActionOutcome('The draft page was added.', $this->url($context, 'customer.workspaces.businesses.website.pages.edit', [$page->uid]));
    }
}
