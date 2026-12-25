<?php

namespace App\Library\Assistant\Tools\Contacts;

use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\ToolResult;
use App\Library\Assistant\Tools\Support\BaseRead;
use App\Library\Contacts\ContactDirectory;
use Illuminate\Support\Facades\DB;

/** The same phone number held by more than one contact. Detection only: merging is not supported by the product. */
final class DuplicateContactsTool extends BaseRead
{
    protected const KEY = 'find_duplicate_contacts';

    protected const TITLE = 'Find duplicate contacts';

    protected const MODULE = 'contacts';

    protected const PERMISSIONS = ['view_contact'];

    public function __construct(private readonly ContactDirectory $directory)
    {
    }

    public function description(): string
    {
        return 'Find phone numbers that appear on more than one contact. No args. Returns counts; the customer sees the numbers. Merging is not supported.';
    }

    public function read(AssistantContext $context, array $args): ToolResult
    {
        $duplicates = DB::table('contacts')
            ->whereIn('id', $this->directory->matchingContactIds($context->business, '', (int) $context->user->id))
            ->selectRaw('phone, count(*) as total')
            ->groupBy('phone')
            ->havingRaw('count(*) > 1');
        // Totals cover every duplicated number; only the example links are limited.
        $totals = DB::query()->fromSub(clone $duplicates, 'd')->selectRaw('count(*) as numbers, coalesce(sum(total - 1), 0) as extra')->first();
        $rows = $duplicates->orderByDesc('total')->limit(5)->get();
        $links = [];

        foreach ($rows as $row) {
            foreach ($this->directory->search($context->business, (string) $row->phone, 2, (int) $context->user->id) as $contact) {
                if ($url = $this->url($context, 'customer.workspaces.businesses.people.show', [$contact['uid']])) {
                    $links[] = ['label' => trim(($contact['name'] ?? '') . ' ' . $contact['phone']), 'url' => $url];
                }
            }
        }

        return new ToolResult(
            $this->key(),
            ['duplicate_numbers' => (int) $totals->numbers, 'extra_records' => (int) $totals->extra],
            [['label' => 'Numbers on more than one contact', 'value' => (string) (int) $totals->numbers]],
            array_slice($links, 0, 8),
            ['Contacts cannot be merged automatically; open them to decide which to keep.'],
        );
    }
}
