<?php

namespace App\Library\Assistant\Tools\Website;

use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\Capability\Risk;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\Assistant\Tools\Support\RefusesInDemo;
use App\Library\Website\WebsitePublisher;
use App\Library\Website\WebsiteSnapshotBuilder;
use Illuminate\Support\Arr;

/** Publish the current website draft, with the same publisher (and checks) as the Publish button. */
final class PublishWebsiteTool extends BaseAction
{
    use SelectsWebsite;
    use RefusesInDemo;

    protected const KEY = 'publish_website';

    protected const TITLE = 'Publish the website';

    protected const MODULE = 'website';

    protected const RISK = Risk::High;

    protected const PERMISSIONS = ['website'];

    protected const FEATURES = ['website_generation'];

    public function __construct(private readonly WebsitePublisher $publisher)
    {
    }

    public function description(): string
    {
        return 'PUBLISH the website draft to the live site. No args.';
    }

    public function rules(): array
    {
        return [];
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $this->refuseInDemo();
        $website = $this->website($context);
        $pages = $website->pages()->orderByDesc('is_home')->orderBy('id')->get(['title']);

        if ($pages->isEmpty()) {
            throw new AssistantActionRefused('no_pages', 'The website has no pages yet, so there is nothing to publish.');
        }

        return new ActionPreview(
            title: 'Publish website',
            lines: [$this->line('Pages', (string) $pages->count()), $this->line('Including', $pages->take(8)->pluck('title')->implode(', '))],
            effects: ['Every unpublished change in the draft becomes public.', 'An earlier version can be restored from the Website screen.'],
            recipients: [],
            cost: null,
            resolved: ['website_uid' => (string) $website->uid],
            confirmLabel: 'Publish',
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        $website = $this->website($context);

        // Exactly what would go public (pages, theme, media, forms, prices, business facts), minus the build time.
        try {
            $snapshot = app(WebsiteSnapshotBuilder::class)->build($website);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw new AssistantActionRefused('publish_refused', (string) collect($e->errors())->flatten()->first());
        }

        return [(string) $website->uid, hash('sha256', (string) json_encode(Arr::except(Arr::dot($snapshot), ['generated_at'])))];
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        return $this->exclusively($context, fn (): ActionOutcome => $this->publish($context));
    }

    private function publish(AssistantContext $context): ActionOutcome
    {
        $website = $this->website($context);

        try {
            $this->publisher->publish($website, (int) $context->user->id);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw new AssistantActionRefused('publish_refused', (string) collect($e->errors())->flatten()->first());
        }

        return new ActionOutcome('Your website is published.', $this->url($context, 'customer.workspaces.businesses.website.show'));
    }
}
