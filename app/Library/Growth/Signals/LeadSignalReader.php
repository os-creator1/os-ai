<?php

declare(strict_types=1);

namespace App\Library\Growth\Signals;

use App\Enums\Entitlement\PlatformFeature;
use App\Models\Business;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Lead hygiene from canonical CRM, contact and appointment rows. */
final class LeadSignalReader extends SignalReader
{
    public function domain(): string
    {
        return 'leads';
    }

    public function feature(): ?PlatformFeature
    {
        return PlatformFeature::Crm;
    }

    protected function collect(Business $business, CarbonImmutable $now, SignalFacts $facts): void
    {
        $olderThan = $now->subDays($this->limits->get('next_action_after_days'));
        $eventBy = $now->addDays($this->limits->get('event_approaching_days'))->toDateString();

        $next = DB::table('appointments as a')
            ->whereColumn('a.crm_opportunity_id', 'o.id')
            ->where('a.status', 'scheduled')
            ->where('a.start_at', '>', $now)
            ->selectRaw('COUNT(*)');

        // Name and email are the Contact's tagged custom fields (FIRST_NAME, EMAIL).
        $field = fn (string $tag) => DB::table('contacts_custom_field as v')
            ->join('contact_group_fields as f', 'f.id', '=', 'v.field_id')
            ->whereColumn('v.contact_id', 'o.contact_id')
            ->where('f.tag', $tag)
            ->where('v.value', '!=', '')
            ->selectRaw('COUNT(*)');

        $deals = DB::table('crm_opportunities as o')
            ->where('o.business_id', $business->id)
            ->where('o.status', 'open')
            ->orderByDesc('o.id')
            ->limit(self::ROW_CAP)
            ->select(['o.uid', 'o.location_id', 'o.value_minor', 'o.currency_code', 'o.contact_status', 'o.created_at', 'o.event_date', 'o.contact_id'])
            ->selectSub($field('FIRST_NAME'), 'has_name')
            ->selectSub($field('EMAIL'), 'has_email')
            ->selectSub($next, 'upcoming')
            ->get();

        $facts->population('no_next_action', $deals->count());
        $facts->population('missing_information', $deals->count());
        $facts->population('event_approaching', $deals->whereNotNull('event_date')->count());

        foreach ($deals as $deal) {
            // "No contact" deals are already the unanswered-leads rule's finding.
            if ($deal->contact_status !== 'no_contact' && (int) $deal->upcoming === 0 && CarbonImmutable::parse($deal->created_at)->lte($olderThan)) {
                $facts->hit('no_next_action', $deal->location_id, $deal->uid, $this->money($deal), $deal->currency_code);
            }

            if ($deal->contact_id === null || (int) $deal->has_name === 0 || (int) $deal->has_email === 0) {
                $facts->hit('missing_information', $deal->location_id, $deal->uid);
            }

            if ($deal->event_date !== null && $deal->event_date >= $now->toDateString() && $deal->event_date <= $eventBy) {
                $facts->hit('event_approaching', $deal->location_id, $deal->uid, $this->money($deal), $deal->currency_code);
            }
        }

        // The same person on several contact lists is normal; the same email
        // under different phone numbers is the honest "possible duplicate".
        $emails = fn () => DB::table('contacts as c')
            ->join('contacts_custom_field as v', 'v.contact_id', '=', 'c.id')
            ->join('contact_group_fields as f', 'f.id', '=', 'v.field_id')
            ->where('c.business_id', $business->id)
            ->where('f.tag', 'EMAIL')
            ->where('v.value', '!=', '');

        $duplicates = $emails()
            ->groupBy('v.value')
            ->havingRaw('COUNT(DISTINCT c.phone) > 1')
            ->orderBy('v.value')
            ->limit(self::ROW_CAP)
            ->selectRaw('MIN(c.uid) AS uid')
            ->get();

        foreach ($duplicates as $row) {
            $facts->hit('duplicate_contacts', null, (string) $row->uid);
        }

        $facts->population('duplicate_contacts', $emails()->count());
    }

    private function money(object $deal): ?int
    {
        return $deal->value_minor === null ? null : (int) $deal->value_minor;
    }
}
