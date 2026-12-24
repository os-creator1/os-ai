<?php

namespace App\Library\GbpAutopilot\Grove;

use App\Library\AgencySeo\AgencySeoContext;
use App\Library\AgencySeo\ClientRefresher;
use App\Library\AgencySeo\Content\ContentCalendar;
use App\Library\AgencySeo\Permissions;
use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantMissingInformation;
use App\Library\GbpAutopilot\Actions\PreparePosts;
use App\Library\GbpAutopilot\GbpSettings;
use App\Models\Business;
use App\Models\Workspace;
use Illuminate\Support\Carbon;

/** "Prepare a Google post for all eligible agency clients." and "Schedule posts for the next month." */
class PreparePostsAction extends GbpQueueAction
{
    protected const KEY = 'gbp_prepare_posts';

    protected const TITLE = 'Prepare Google posts';

    protected const OUTPUTS = ['google_post_draft'];

    public function description(): string
    {
        return 'Write one Google post for a date, for one business or every eligible one, into the approval queue. args: client (business name; omit for all), date (YYYY-MM-DD, default tomorrow, within 30 days).';
    }

    public function rules(): array
    {
        return ['client' => ['nullable', 'string', 'max:120'], 'date' => ['nullable', 'date_format:Y-m-d']];
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $manager = $this->manager($context);
        $date = isset($args['date']) ? Carbon::parse($args['date'])->startOfDay() : today()->addDay();
        if ($date->lt(today()) || $date->gt(today()->addDays(30))) {
            throw new AssistantMissingInformation(['Which date? It must be between today and 30 days ahead.']);
        }
        [$targets, $skipped] = $this->split($context, $manager, $args['client'] ?? null);

        return new ActionPreview(
            'Prepare a Google post for '.$date->format('D j M'),
            [$this->line('Businesses', $this->names($targets)), $this->line('Skipped', $skipped === [] ? 'None' : implode('; ', array_slice($skipped, 0, 10))),
                $this->line('Date', $date->format('l j F Y'))],
            ['Writes a draft for each business from its recorded facts.', 'Each draft waits for your approval; nothing is sent to Google by confirming this.'],
            [], null,
            ['targets' => array_map(fn (Business $b) => $b->uid, $targets), 'date' => $date->toDateString()],
            'Prepare drafts',
        );
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        $manager = $this->manager($context);
        $prepared = $this->guard(function () use ($context, $manager, $resolved): int {
            $n = 0;
            foreach ($resolved['targets'] as $uid) {
                $result = app(PreparePosts::class)->run($context->user, $manager, ['client' => $uid, 'date' => $resolved['date']]);
                $n += count(array_filter($result['clients'], fn (array $c): bool => $c['prepared']));
            }

            return $n;
        });

        return new ActionOutcome($prepared.' '.($prepared === 1 ? 'post is' : 'posts are').' waiting for your approval. Nothing has been sent to Google.',
            $this->approvalsUrl($manager, count($resolved['targets']) === 1 ? $resolved['targets'][0] : null), ['prepared' => $prepared]);
    }

    /** Skip reasons and eligibility are part of what was approved. */
    protected function state(AssistantContext $context, array $resolved): array
    {
        $manager = $this->manager($context);
        [$targets] = $this->split($context, $manager, null);
        $eligible = array_map(fn (Business $b) => $b->uid, $targets);
        $gone = array_diff($resolved['targets'], $eligible);
        if ($gone !== []) {
            throw new AssistantActionRefused('changed', 'One of these businesses can no longer receive a post. Ask again.');
        }

        return ['targets' => $resolved['targets']];
    }

    /** @return array{0: list<Business>, 1: list<string>} */
    protected function split(AssistantContext $context, Workspace $manager, ?string $name): array
    {
        $all = $name === null || trim($name) === '' || in_array(mb_strtolower(trim($name)), ['all', 'all clients', 'every client'], true)
            ? $this->scope->businesses($manager) : [$this->scope->one($context, $manager, $name)];
        $seo = app(AgencySeoContext::class);
        $targets = $skipped = [];
        foreach ($all as $business) {
            $link = $seo->relationship((int) $manager->id, $business);
            $why = match (true) {
                $link === null => 'not linked',
                GbpSettings::mode((int) $manager->id, (int) $business->id) === GbpSettings::MANUAL => 'in Manual mode',
                $seo->paused((int) $manager->id, (int) $business->id) => 'paused',
                $seo->decision((int) $manager->id, (int) $business->id, 'gbp_post') === Permissions::DISABLED => 'Google posts are switched off',
                default => null,
            };
            $why === null ? $targets[] = $business : $skipped[] = $business->name.' ('.$why.')';
        }
        if ($targets === []) {
            throw new AssistantActionRefused('nothing_eligible', 'No business can receive a post right now: '.implode('; ', array_slice($skipped, 0, 5)).'.');
        }

        return [$targets, $skipped];
    }

    /** @param list<Business> $businesses */
    protected function names(array $businesses): string
    {
        $names = array_map(fn (Business $b) => (string) $b->name, $businesses);

        return implode(', ', array_slice($names, 0, 10)).(count($names) > 10 ? ' and '.(count($names) - 10).' more' : '');
    }
}
