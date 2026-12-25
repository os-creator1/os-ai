<?php

namespace App\Library\Assistant\Modules;

final class WebsiteTools implements AssistantToolProvider
{
    public function module(): string
    {
        return 'website';
    }

    public function reads(): array
    {
        return [
            \App\Library\Assistant\Tools\WebsiteAndListingsTool::class,
            \App\Library\Assistant\Tools\Website\WebsitePagesTool::class,
            \App\Library\Assistant\Tools\Website\WebsiteHealthTool::class,
        ];
    }

    public function actions(): array
    {
        return [
            \App\Library\Assistant\Tools\Website\UpdatePageTool::class,
            \App\Library\Assistant\Tools\Website\CreatePageTool::class,
            \App\Library\Assistant\Tools\Website\PublishWebsiteTool::class,
            \App\Library\Assistant\Tools\Website\ManageWebsiteTool::class,
        ];
    }

    public function keywords(): array
    {
        return ['website', 'page', 'pages', 'seo', 'meta', 'site', 'listing', 'publish', 'domain', 'dns', 'broken', 'colour', 'color', 'brand', 'menu', 'navigation', 'section', 'google'];
    }
}
