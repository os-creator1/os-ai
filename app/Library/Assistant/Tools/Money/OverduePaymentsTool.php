<?php

namespace App\Library\Assistant\Tools\Money;

use App\Library\Assistant\Blocks\Blocks;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\ToolResult;
use App\Library\Assistant\Tools\Support\BaseRead;
use App\Library\Assistant\Tools\Support\SelectsLocations;
use App\Library\Catalog\CatalogMoney;
use App\Models\BusinessDocumentPaymentScheduleItem;

final class OverduePaymentsTool extends BaseRead
{
    use SelectsLocations;

    protected const KEY = 'overdue_payments';

    protected const TITLE = 'Overdue payments';

    protected const MODULE = 'money';

    protected const PERMISSIONS = ['payments_contracts'];

    protected const FEATURES = ['payments_contracts'];

    public function description(): string
    {
        return 'Payments past their due date and not yet paid, with the document, amount and days overdue.';
    }

    public function read(AssistantContext $context, array $args): ToolResult
    {
        $locations = $this->reachableLocations($context)->pluck('id');
        $query = BusinessDocumentPaymentScheduleItem::query()
            ->from('business_document_payment_schedule_items as s')
            ->join('business_documents as d', 'd.current_version_id', '=', 's.business_document_version_id')
            ->where('d.business_id', $context->business->id)
            ->whereIn('d.business_location_id', $locations)
            // Only documents that can still be paid: an expired offer keeps its pending rows but owes nothing.
            ->whereIn('d.status', ['sent', 'signed'])
            ->where('s.status', 'pending')
            ->whereNotNull('s.due_at')
            ->where('s.due_at', '<', now());

        $count = (clone $query)->count();
        $totals = (clone $query)->selectRaw('s.currency_code as currency, sum(s.amount_minor) as total')->groupBy('s.currency_code')->pluck('total', 'currency');
        $rows = (clone $query)->orderBy('s.due_at')->limit(10)->get(['s.amount_minor', 's.currency_code', 's.due_at', 'd.title', 'd.uid']);
        $money = fn ($minor, string $currency): string => CatalogMoney::toInput((int) $minor, $currency) . ' ' . $currency;
        $owed = $totals->map(fn ($total, $currency): string => $money($total, (string) $currency))->values()->implode(', ');
        $items = [];
        $links = [];

        foreach ($rows as $row) {
            $items[] = ['document' => (string) $row->title, 'amount' => $money($row->amount_minor, (string) $row->currency_code), 'days_overdue' => (int) $row->due_at->diffInDays(now(), true)];

            if (count($links) < 5 && ($url = $this->url($context, 'customer.workspaces.businesses.documents.show', [$row->uid]))) {
                $links[] = ['label' => (string) $row->title, 'url' => $url];
            }
        }

        return new ToolResult(
            $this->key(),
            ['overdue_count' => $count, 'overdue_total' => $owed === '' ? '0' : $owed, 'items' => $items],
            [['label' => 'Overdue payments', 'value' => (string) $count], ['label' => 'Amount overdue', 'value' => $owed === '' ? '0' : $owed]],
            $links,
            blocks: $count === 0 ? [] : [Blocks::financials(
                [['label' => 'Amount overdue', 'value' => $owed]],
                array_map(fn (array $i): array => ['name' => $i['document'], 'amount' => $i['amount'], 'due' => $i['days_overdue'] . ' days overdue'], $items),
                'Overdue payments',
            )],
        );
    }
}
