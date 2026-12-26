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

/** "Prepare a Google post for Snap Booth this Friday." */
class PreparePostsAction extends GbpQueueAction
{
    protected const KEY = 'gbp_prepare_posts';

    protected const TITLE = 'Prepare Google posts';

    protected const OUTPUTS = ['google_post_draft'];

    public function description(): string
    {
        return 'Write one Google post for a date for one business into the approval queue (every client at once is the agency assistant). args: client (business name, optional), date (YYYY-MM-DD, default tomorrow, within 30 days).';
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
        [$targets] = $this->split($context, $manager, $args['client'] ?? null);

        return new ActionPreview(
            'Prepare a Google post for '.$date->format('D j M'),
            [$this->line('Business', $this->names($targets)), $this->line('Date', $date->format('l j F Y'))],
            ['Writes a draft from the business\'s recorded facts.', 'The draft waits for your approval; nothing is sent to Google by confirming this.'],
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
        $eligible = [];
        foreach ($this->scope->businesses($manager) as $business) {
            if (in_array($business->uid, $resolved['targets'], true)) {
                [$targets] = $this->split($context, $manager, (string) $business->name);
                $eligible[] = $targets[0]->uid;
            }
        }
        if (array_diff($resolved['targets'], $eligible) !== []) {
            throw new AssistantActionRefused('changed', 'One of these businesses can no longer receive a post. Ask again.');
        }

        return ['targets' => $resolved['targets']];
    }

    /**
     * One business, the named one. Every client at once is the agency assistant's job (its operations call the same
     * catalogue), so this tool never fans out.
     *
     * @return array{0: list<Business>, 1: list<string>}
     */
    protected function split(AssistantContext $context, Workspace $manager, ?string $name): array
    {
        if (in_array(mb_strtolower(trim((string) $name)), ['all', 'all clients', 'every client'], true)) {
            throw new AssistantActionRefused('agency_wide', 'For every client at once, ask the agency assistant. Here I work on one business at a time.');
        }
        $business = $this->scope->one($context, $manager, $name);
        $seo = app(AgencySeoContext::class);
        $why = match (true) {
            $seo->relationship((int) $manager->id, $business) === null => 'it is not linked',
            GbpSettings::mode((int) $manager->id, (int) $business->id) === GbpSettings::MANUAL => 'it is in Manual mode',
            $seo->paused((int) $manager->id, (int) $business->id) => 'it is paused',
            $seo->decision((int) $manager->id, (int) $business->id, 'gbp_post') === Permissions::DISABLED => 'Google posts are switched off for it',
            default => null,
        };
        if ($why !== null) {
            throw new AssistantActionRefused('nothing_eligible', $business->name.' cannot receive a post right now: '.$why.'.');
        }

        return [[$business], []];
    }

    /** @param list<Business> $businesses */
    protected function names(array $businesses): string
    {
        return implode(', ', array_map(fn (Business $b) => (string) $b->name, $businesses));
    }
}
