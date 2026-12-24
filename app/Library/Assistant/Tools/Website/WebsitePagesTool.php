<?php

namespace App\Library\Assistant\Tools\Website;

use App\Library\Assistant\Blocks\Blocks;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\ToolResult;
use App\Library\Assistant\Tools\Support\BaseRead;

final class WebsitePagesTool extends BaseRead
{
    use SelectsWebsite;

    protected const KEY = 'website_pages';

    protected const TITLE = 'Website pages';

    protected const MODULE = 'website';

    protected const PERMISSIONS = ['website'];

    protected const FEATURES = ['website_generation'];

    public function description(): string
    {
        return 'The website draft pages with their SEO title and description, and which are missing them.';
    }

    public function read(AssistantContext $context, array $args): ToolResult
    {
        $website = $this->website($context);
        $pages = $website->pages()->orderByDesc('is_home')->orderBy('id')->limit(20)->get();
        $data = $pages->map(fn ($p): array => [
            'title' => (string) $p->title,
            'home' => (bool) $p->is_home,
            'seo_title' => (string) $p->seo_title,
            'meta_description' => (string) $p->meta_description,
            'hidden_from_search' => (bool) $p->noindex,
        ])->all();
        $missing = $pages->filter(fn ($p): bool => trim((string) $p->meta_description) === '')->count();
        $links = [];

        if ($url = $this->url($context, 'customer.workspaces.businesses.website.preview')) {
            $links[] = ['label' => 'Preview website', 'url' => $url];
        }

        return new ToolResult(
            $this->key(),
            ['published' => $website->published_revision_id !== null, 'pages' => $data],
            [['label' => 'Pages', 'value' => (string) $pages->count()], ['label' => 'Missing descriptions', 'value' => (string) $missing]],
            $links,
            ['This is the draft. Publishing happens on the Website screen.'],
            blocks: $data === [] ? [] : [Blocks::websitePreview(
                array_map(fn (array $p): array => ['heading' => $p['title'], 'text' => $p['meta_description'] !== '' ? $p['meta_description'] : 'No description yet.'], $data),
                'Website draft',
                $links[0]['url'] ?? null,
            )],
        );
    }
}
