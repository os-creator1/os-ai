<?php

declare(strict_types=1);

namespace App\Library\Insights\Assistant;

use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\Capability\Risk;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\Assistant\Tools\Support\SelectsLocations;
use App\Library\Growth\GrowthMoney;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Shows the review replies the Google publishing queue has already drafted,
 * flags complaints and sensitive ones, and hands the person to the queue.
 * Approving and publishing stay there, under Google's own authorization; this
 * tool changes nothing and calls no provider.
 */
final class PrepareReviewRepliesTool extends BaseAction
{
    use SelectsLocations;

    protected const KEY = 'prepare_review_replies';

    protected const TITLE = 'Review drafted Google replies';

    protected const MODULE = 'business';

    protected const RISK = Risk::Low;

    protected const PERMISSIONS = ['view_google_business_profile'];

    protected const FEATURES = ['google_business_profile_module'];

    private const LIMIT = 10;

    public function description(): string
    {
        return 'Show the drafted replies to Google reviews, flagging complaints. Nothing is published. No args.';
    }

    public function rules(): array
    {
        return [];
    }

    public function available(AssistantContext $context): bool
    {
        return (bool) config('business_insights.enabled', false) && parent::available($context);
    }

    public function mode(): string
    {
        return self::MODE_HANDOFF;
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $drafts = $this->drafts($context);

        if ($drafts === []) {
            throw new AssistantActionRefused('nothing_waiting', 'No review reply you can see is waiting.');
        }

        $flagged = 0;
        $lines = [];

        foreach ($drafts as $draft) {
            $reasons = $this->reasons($draft);
            $flagged += (int) ($reasons !== []);
            $head = ($reasons === [] ? '' : 'Needs your attention (' . implode(', ', $reasons) . '). ') . (int) $draft->review_rating . '★ review';
            $lines[] = $this->line($head, ($draft->review_excerpt === null ? '' : '"' . Str::limit((string) $draft->review_excerpt, 120) . '" → ') . Str::limit((string) $draft->body, 300));
        }

        return new ActionPreview(
            title: GrowthMoney::plural(count($drafts), 'drafted reply', 'drafted replies'),
            lines: $lines,
            effects: array_values(array_filter([
                $flagged > 0 ? GrowthMoney::plural($flagged, 'reply needs', 'replies need') . ' careful reading before approval.' : null,
                'Nothing is published. Confirming opens the publishing queue, where you edit and approve each reply.',
            ])),
            recipients: [],
            cost: null,
            resolved: ['items' => array_map(fn (object $d): string => (string) $d->uid, $drafts)],
            confirmLabel: 'Open the publishing queue',
        );
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        return new ActionOutcome(
            'Nothing has been published. Approve each reply in the queue.',
            $this->url($context, 'customer.workspaces.businesses.gbp-queue.index'),
            ['handoff' => 'google_publishing'],
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        $now = array_map(fn (object $d): array => [(string) $d->uid, (string) $d->body], $this->drafts($context));

        return ['drafts' => array_values(array_filter($now, fn (array $d): bool => in_array($d[0], (array) $resolved['items'], true)))];
    }

    /** @return array<int, object> waiting drafts for listings at Locations this person can reach, worst rating first */
    private function drafts(AssistantContext $context): array
    {
        return DB::table('gbp_publish_items as i')
            ->join('business_google_locations as g', 'g.id', '=', 'i.business_google_location_id')
            ->where('i.business_id', $context->business->id)
            ->whereIn('g.business_location_id', $this->reachableLocations($context)->pluck('id')->all())
            ->where('i.kind', 'review_reply')
            ->where('i.status', 'draft')
            ->orderBy('i.review_rating')
            ->orderBy('i.id')
            ->limit(self::LIMIT)
            ->get(['i.uid', 'i.review_rating', 'i.review_excerpt', 'i.body', 'i.failure_reason'])
            ->all();
    }

    /** @return array<int, string> */
    private function reasons(object $draft): array
    {
        $triage = 'App\\Library\\GbpAutopilot\\ReviewTriage';
        $reasons = class_exists($triage)
            ? $triage::reasons((int) $draft->review_rating, (string) $draft->review_excerpt)
            : ((int) $draft->review_rating <= 3 ? ['low rating'] : []);

        if ($draft->failure_reason === 'possible_duplicate') {
            $reasons[] = 'same wording as another review';
        }

        return $reasons;
    }
}
