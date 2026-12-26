<?php

namespace App\Library\Contacts;

use App\Models\Contacts;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Folds one contact of a Business into another: every record that points at the second is moved to the first, then the
 * second is removed. All or nothing. Opting out always wins, so a merge can never re-subscribe anyone.
 */
final class ContactMerger
{
    /** Every column that holds a contact id. A schema test keeps this complete. */
    public const REFERENCES = [
        'agency_prospect_campaign_members' => 'source_contact_id',
        'agency_prospect_group_links' => 'contact_id',
        'agency_prospect_import_rows' => 'contact_id',
        'appointment_notifications' => 'contact_id',
        'appointments' => 'contact_id',
        'automation_call_attempts' => 'contact_id',
        'automation_enrollments' => 'contact_id',
        'automation_executions' => 'contact_id',
        'business_documents' => 'contact_id',
        'business_email_messages' => 'contact_id',
        'business_event_followups' => 'contact_id',
        'business_voice_calls' => 'contact_id',
        'chat_boxes' => 'contact_id',
        'contact_edit_events' => 'contact_id',
        'contact_tasks' => 'contact_id',
        'crm_opportunities' => 'contact_id',
        'customers' => 'contact_id',
        'demo_booking_responses' => 'contact_id',
        'form_submissions' => 'contact_id',
        'free_tool_requests' => 'contact_id',
        'imported_timeline_items' => 'contact_id',
        'lead_attribution_touches' => 'contact_id',
        'newsletter_recipients' => 'contact_id',
        'seo_backlink_opportunities' => 'recipient_contact_id',
        'seo_backlink_requests' => 'contact_id',
        'seo_backlink_venues' => 'contact_id',
        'seo_review_requests' => 'contact_id',
        'tracking_logs' => 'contact_id',
        'website_form_submissions' => 'contact_id',
    ];

    /** Handled field by field below. */
    public const VALUE_TABLES = ['contact_tags', 'contacts_custom_field', 'custom_field_values'];

    /** @return array<string, int> table => records that would move */
    public function linked(Contacts $other): array
    {
        $counts = [];

        foreach (self::REFERENCES as $table => $column) {
            if (($n = DB::table($table)->where($column, $other->id)->count()) > 0) {
                $counts[$table] = $n;
            }
        }

        return $counts;
    }

    /** @return array<string, string> legacy field tag => value, without the phone */
    public function values(Contacts $contact): array
    {
        return DB::table('contacts_custom_field as v')->join('contact_group_fields as f', 'f.id', '=', 'v.field_id')
            ->where('v.contact_id', $contact->id)->whereRaw('UPPER(f.tag) <> ?', ['PHONE'])->whereNotNull('v.value')->where('v.value', '<>', '')
            ->orderBy('v.id')->get(['f.tag', 'v.value'])->mapWithKeys(fn ($r): array => [strtoupper((string) $r->tag) => (string) $r->value])->all();
    }

    /** @return array<int, string> custom field definition id => value */
    public function customValues(Contacts $contact): array
    {
        return DB::table('custom_field_values')->where('contact_id', $contact->id)->get()
            ->mapWithKeys(fn ($r): array => [(int) $r->definition_id => (string) ($r->value_text ?? $r->value_number ?? $r->value_date ?? $r->value_datetime ?? '')])->all();
    }

    /**
     * @param  array<int, string>  $preferOther  legacy tags where the second contact's value replaces the first's
     * @throws MergeRefused
     */
    public function merge(Contacts $keep, Contacts $other, array $preferOther = []): void
    {
        try {
            DB::transaction(function () use ($keep, $other, $preferOther): void {
                $keep = Contacts::query()->whereKey($keep->id)->lockForUpdate()->firstOrFail();
                $other = Contacts::query()->whereKey($other->id)->lockForUpdate()->firstOrFail();

                if ((int) $keep->business_id !== (int) $other->business_id || $keep->id === $other->id) {
                    throw new MergeRefused('Those two contacts cannot be merged.');
                }

                $this->mergeValues($keep, $other, $preferOther);
                $have = DB::table('custom_field_values')->where('contact_id', $keep->id)->pluck('definition_id');
                DB::table('custom_field_values')->where('contact_id', $other->id)->whereNotIn('definition_id', $have)->update(['contact_id' => $keep->id]);
                $tags = DB::table('contact_tags')->where('contact_id', $keep->id)->pluck('tag_id');
                DB::table('contact_tags')->where('contact_id', $other->id)->whereNotIn('tag_id', $tags)->update(['contact_id' => $keep->id]);

                foreach (self::REFERENCES as $table => $column) {
                    DB::table($table)->where($column, $other->id)->update([$column => $keep->id]);
                }

                if ($other->status !== 'subscribe' && $keep->status === 'subscribe') {
                    $keep->forceFill(['status' => $other->status])->save();
                }

                $groups = [$keep->contactGroup, $other->contactGroup];
                $other->delete();

                foreach (array_filter($groups) as $group) {
                    $group->updateCache();
                }
            });
        } catch (QueryException $e) {
            // Two records that may not both belong to one contact (for example both mid-way through the same automation).
            throw new MergeRefused('These two are both part of something that allows only one of them, such as the same running automation. Nothing was merged.');
        }
    }

    private function mergeValues(Contacts $keep, Contacts $other, array $preferOther): void
    {
        $mine = $this->values($keep);

        foreach ($this->values($other) as $tag => $value) {
            if (isset($mine[$tag]) && ! in_array($tag, $preferOther, true)) {
                continue;
            }

            $fieldId = DB::table('contact_group_fields')->where('contact_group_id', $keep->group_id)->whereRaw('UPPER(tag) = ?', [$tag])->value('id');

            if ($fieldId === null) {
                try {
                    $fieldId = app(ContactEmailIdentity::class)->ensureField($keep->contactGroup, $tag);
                } catch (\InvalidArgumentException) {
                    throw new MergeRefused("The kept contact's group has no \"{$tag}\" field, so its value would be lost. Move both into one group first.");
                }
            }

            DB::table('contacts_custom_field')->updateOrInsert(['contact_id' => $keep->id, 'field_id' => $fieldId], ['value' => $value]);
        }
    }
}
