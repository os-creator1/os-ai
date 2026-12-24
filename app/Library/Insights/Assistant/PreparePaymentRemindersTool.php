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

/**
 * Lists the overdue payments a reminder is due for and hands the person to
 * Payments & Contracts, where each reminder is sent with that module's own
 * controls. Nothing is sent, charged or changed here.
 */
final class PreparePaymentRemindersTool extends BaseAction
{
    use SelectsLocations;

    protected const KEY = 'prepare_payment_reminders';

    protected const TITLE = 'Prepare payment reminders';

    protected const MODULE = 'money';

    protected const RISK = Risk::Low;

    protected const PERMISSIONS = ['payments_contracts'];

    protected const FEATURES = ['payments_contracts'];

    private const LIMIT = 20;

    public function description(): string
    {
        return 'List overdue payments and prepare reminders for the customer to send themselves. Nothing is sent. No args.';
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
        $rows = $this->overdue($context);

        if ($rows === []) {
            throw new AssistantActionRefused('nothing_overdue', 'There is no overdue payment you can see, so there is nothing to remind anyone about.');
        }

        return new ActionPreview(
            title: GrowthMoney::plural(count($rows), 'payment reminder'),
            lines: array_map(fn (object $r): array => $this->line(
                (string) ($r->recipient_name_snapshot ?: $r->title),
                GrowthMoney::format((int) $r->amount_minor, $r->currency_code) . ' for "' . $r->title . '", due ' . substr((string) $r->due_at, 0, 10),
            ), $rows),
            effects: ['Nothing is sent or charged. Confirming opens Payments & Contracts, where you send each reminder yourself.'],
            recipients: [],
            cost: null,
            resolved: ['items' => array_map(fn (object $r): string => (string) $r->item_uid, $rows)],
            confirmLabel: 'Open Payments & Contracts',
        );
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        return new ActionOutcome(
            'Nothing has been sent. Open each document to send its reminder.',
            $this->url($context, 'customer.workspaces.businesses.documents.index'),
            ['handoff' => 'documents'],
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        // Stale when any listed payment was made, moved or removed since the preview.
        $still = array_map(fn (object $r): string => (string) $r->item_uid, $this->overdue($context));

        return ['unpaid' => array_values(array_intersect((array) $resolved['items'], $still))];
    }

    /** @return array<int, object> overdue payments at Locations this person can reach */
    private function overdue(AssistantContext $context): array
    {
        $locations = $this->reachableLocations($context)->pluck('id')->all();

        return DB::table('business_documents as d')
            ->join('business_document_payment_schedule_items as s', 's.business_document_version_id', '=', 'd.current_version_id')
            ->where('d.business_id', $context->business->id)
            ->whereIn('d.business_location_id', $locations)
            // Owed only once signed, or sent where no signature is needed.
            ->where(fn ($q) => $q->where('d.status', 'signed')->orWhere(fn ($s) => $s->where('d.status', 'sent')->where('d.requires_signature', false)))
            ->where('s.status', 'pending')
            ->where('s.due_at', '<', now())
            ->orderBy('s.due_at')
            ->limit(self::LIMIT)
            ->get(['s.uid as item_uid', 's.amount_minor', 's.currency_code', 's.due_at', 'd.title', 'd.recipient_name_snapshot'])
            ->all();
    }
}
