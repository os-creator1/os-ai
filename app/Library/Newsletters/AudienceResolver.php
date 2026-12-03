<?php

namespace App\Library\Newsletters;

use App\Library\BusinessEmail\BusinessEmailContactResolver;
use App\Models\Business;
use App\Models\ContactGroups;
use Illuminate\Support\Facades\DB;

/**
 * Who an issue can go to. The audience is an existing Contact list of THIS Business
 * (Segments are not offered: the segment engine here is the legacy per-account one and
 * is not Business-scoped, so it is not a safe audience source).
 *
 * Eligibility, in order: the Contact is in the list and Business; it has exactly one valid
 * email address (ambiguous or missing addresses are never guessed); one copy per address
 * (the lowest Contact id wins); the address is not suppressed. Suppression is re-read by
 * the dispatcher for every recipient, so this count is the confirm-time picture and
 * dispatch is the authority.
 */
final class AudienceResolver
{
    /** @return list<array{id: int, uid: string, name: string}> */
    public function lists(Business $business): array
    {
        return ContactGroups::query()
            ->where('business_id', $business->id)
            ->orderBy('name')
            ->get(['id', 'uid', 'name'])
            ->map(fn ($g) => ['id' => (int) $g->id, 'uid' => (string) $g->uid, 'name' => (string) $g->name])
            ->all();
    }

    public function ownedList(Business $business, int $groupId): ?ContactGroups
    {
        return ContactGroups::query()->where('business_id', $business->id)->whereKey($groupId)->first();
    }

    /**
     * @return array{recipients: list<array{contact_id: int, email: string, suppressed?: bool}>, stats: array<string, int>}
     */
    public function resolve(Business $business, int $groupId, bool $includeSuppressed = false): array
    {
        $stats = ['contacts' => 0, 'eligible' => 0, 'no_email' => 0, 'duplicates' => 0, 'suppressed' => 0];

        if ($this->ownedList($business, $groupId) === null) {
            return ['recipients' => [], 'stats' => $stats];
        }

        $contactIds = DB::table('contacts')
            ->where('business_id', $business->id)
            ->where('group_id', $groupId)
            ->orderBy('id')
            ->pluck('id')
            ->all();

        $stats['contacts'] = count($contactIds);

        $byContact = [];
        foreach (array_chunk($contactIds, 1000) as $chunk) {
            DB::table('contacts_custom_field as v')
                ->join('contact_group_fields as f', 'f.id', '=', 'v.field_id')
                ->whereIn('v.contact_id', $chunk)
                ->where('f.tag', 'EMAIL')
                ->select('v.contact_id', 'v.value')
                ->get()
                ->each(function ($row) use (&$byContact): void {
                    $address = BusinessEmailContactResolver::normalize((string) $row->value);
                    if ($address !== null) {
                        $byContact[(int) $row->contact_id][$address] = true;
                    }
                });
        }

        $suppressed = DB::table('business_email_suppressions')
            ->where('business_id', $business->id)
            ->pluck('email')
            ->flip()
            ->all();

        $seen = [];
        $recipients = [];

        foreach ($contactIds as $id) {
            $addresses = array_keys($byContact[(int) $id] ?? []);

            if (count($addresses) !== 1) {
                $stats['no_email']++;
                continue;
            }

            $email = $addresses[0];

            if (isset($seen[$email])) {
                $stats['duplicates']++;
                continue;
            }
            $seen[$email] = true;

            if (isset($suppressed[$email])) {
                $stats['suppressed']++;

                if ($includeSuppressed) {
                    $recipients[] = ['contact_id' => (int) $id, 'email' => $email, 'suppressed' => true];
                }

                continue;
            }

            $recipients[] = ['contact_id' => (int) $id, 'email' => $email];
        }

        $stats['eligible'] = count($recipients) - ($includeSuppressed ? $stats['suppressed'] : 0);

        return ['recipients' => $recipients, 'stats' => $stats];
    }
}
