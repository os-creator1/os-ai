<?php

namespace App\Library\Assistant\Tools\Crm;

use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantMissingInformation;
use App\Library\Assistant\Capability\Risk;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\Assistant\Tools\Support\SelectsOpportunities;
use App\Library\Crm\CrmOpportunityService;
use App\Library\Crm\Exceptions\CrmRuleException;

/** Mark up to 50 named opportunities won or lost, or reopen them. */
final class SetOpportunityStatusTool extends BaseAction
{
    use SelectsOpportunities;

    protected const KEY = 'set_opportunity_status';

    protected const TITLE = 'Mark opportunities won, lost or open';

    protected const MODULE = 'crm';

    protected const RISK = Risk::Medium;

    protected const PERMISSIONS = ['update_contact'];

    protected const FEATURES = ['crm'];

    public function __construct(private readonly CrmOpportunityService $service)
    {
    }

    public function description(): string
    {
        return 'Close or reopen opportunities. args: opportunities (list of titles, max 50), status (won|lost|open), reason (for lost, optional).';
    }

    public function rules(): array
    {
        return [
            'opportunities' => ['required', 'array', 'min:1', 'max:50'],
            'opportunities.*' => ['required', 'string', 'min:2', 'max:150'],
            'status' => ['required', 'in:won,lost,open'],
            'reason' => ['nullable', 'string', 'max:200'],
        ];
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $from = $args['status'] === 'open' ? ['won', 'lost'] : ['open'];
        $found = [];

        foreach ($args['opportunities'] as $reference) {
            $matches = $this->opportunities($context)->whereIn('status', $from)->whereRaw('LOWER(title) = ?', [mb_strtolower(trim($reference))])->limit(3)->get();

            if ($matches->count() !== 1) {
                throw new AssistantMissingInformation(["\"{$reference}\" matched " . ($matches->isEmpty() ? 'no' : 'more than one') . ' opportunity that can change. Give the exact title.']);
            }

            $found[$matches->first()->uid] = (string) $matches->first()->title;
        }

        return new ActionPreview(
            title: $args['status'] === 'open' ? 'Reopen opportunities' : 'Mark as ' . $args['status'],
            lines: [$this->line('Opportunities', (string) count($found)), $this->line('Titles', implode(', ', array_slice(array_values($found), 0, 10)) . (count($found) > 10 ? '…' : ''))],
            effects: ['Automations that watch these changes will run.'],
            recipients: [],
            cost: null,
            resolved: ['uids' => array_keys($found), 'status' => $args['status'], 'reason' => $args['reason'] ?? null],
            confirmLabel: 'Apply',
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        return array_map(function (string $uid) use ($context): array {
            $o = $this->opportunityByUid($context, $uid);

            return [$uid, $o->status instanceof \BackedEnum ? $o->status->value : (string) $o->status];
        }, $resolved['uids']);
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        $actor = (int) $context->user->id;

        foreach ($resolved['uids'] as $uid) {
            $opportunity = $this->opportunityByUid($context, $uid);

            try {
                match ($resolved['status']) {
                    'won' => $this->service->markWon($opportunity, $actor),
                    'lost' => $this->service->markLost($opportunity, $resolved['reason'], $actor),
                    default => $this->service->reopen($opportunity, $actor),
                };
            } catch (CrmRuleException $e) {
                // One refusal undoes the whole set: the preview promised exactly these changes.
                throw new AssistantActionRefused('crm_refused', $e->getMessage());
            }
        }

        $count = count($resolved['uids']);

        return new ActionOutcome($count . ' ' . ($count === 1 ? 'opportunity' : 'opportunities') . ' updated.', $this->boardUrl($context));
    }
}
