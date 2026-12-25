<?php

namespace App\Library\Assistant\Tools\Website;

use App\Library\Website\GuidedGeneration\WebsiteGenerationCoordinator;
use App\Library\Website\Setup\Exceptions\GenerationInProgressException;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantMissingInformation;
use App\Models\Website;
use App\Models\WebsitePage;

trait SelectsWebsite
{
    protected function website(AssistantContext $context): Website
    {
        return Website::query()->where('business_id', $context->business->id)->orderByDesc('id')->first()
            ?? throw new AssistantActionRefused('no_website', 'There is no website yet. Open Website to build one first.');
    }

    protected function onePage(AssistantContext $context, ?string $reference): WebsitePage
    {
        $pages = $this->website($context)->pages()->orderByDesc('is_home')->orderBy('id')->get();
        $reference = mb_strtolower(trim((string) $reference, " /"));

        if (in_array($reference, ['', 'home', 'homepage', 'home page'], true)) {
            $home = $pages->firstWhere('is_home', true);

            if ($home !== null) {
                return $home;
            }
        }

        return $pages->first(fn ($p): bool => mb_strtolower((string) $p->title) === $reference || mb_strtolower((string) $p->slug) === $reference)
            ?? throw new AssistantMissingInformation(['Which page?'], $pages->pluck('title')->take(10)->all());
    }

    protected function pageByUid(AssistantContext $context, string $uid): WebsitePage
    {
        return $this->website($context)->pages()->where('uid', $uid)->first()
            ?? throw new AssistantActionRefused('page_changed', 'That page no longer exists, so nothing was changed.');
    }

    /** Draft writes wait their turn with site generation, exactly as the website editor's do. */
    protected function exclusively(AssistantContext $context, \Closure $write): mixed
    {
        try {
            return app(WebsiteGenerationCoordinator::class)->runExclusive($this->website($context), $write);
        } catch (GenerationInProgressException $e) {
            throw new AssistantActionRefused('generation_running', $e->getMessage());
        }
    }
}
