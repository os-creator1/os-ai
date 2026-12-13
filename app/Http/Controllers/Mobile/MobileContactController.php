<?php

namespace App\Http\Controllers\Mobile;

use App\Library\Mobile\MobileBusinessAccess;
use App\Library\Workspace\LocationAccessGuard;
use App\Models\Contacts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Read-only Contact profile. Business scope + `view_contact` + `crm` entitlement + the Contact's Location rule. */
class MobileContactController extends MobileController
{
    public function show(Request $request, string $workspaceUid, string $businessUid, string $uid): JsonResponse
    {
        $resolved = $this->tenant($request, $workspaceUid, $businessUid, MobileBusinessAccess::FEATURE_CRM, 'view_contact');

        if ($resolved === null) {
            return $this->notFound();
        }

        [, $business] = $resolved;
        $contact = Contacts::query()->where('uid', $uid)->where('business_id', $business->id)->first();

        if ($contact !== null && $contact->location_id !== null) {
            $location = $contact->location;

            if ($location === null || ! app(LocationAccessGuard::class)->userCanAccessLocation((int) $this->actor($request)->id, $location)) {
                $contact = null;
            }
        }

        if ($contact === null) {
            return $this->notFound();
        }

        $fields = DB::table('contacts_custom_field as value')
            ->join('contact_group_fields as field', 'field.id', '=', 'value.field_id')
            ->where('value.contact_id', $contact->id)->where('field.visible', true)
            ->orderBy('field.id')->orderBy('value.id')
            ->get(['field.tag', 'field.label', 'value.value']);

        $byTag = [];
        foreach ($fields as $f) {
            $byTag[$f->tag] ??= (string) $f->value;
        }

        // Everything else we know about them (e.g. what was scraped from Google Maps): typed Custom Field values.
        $custom = DB::table('custom_field_values as v')
            ->join('custom_field_definitions as d', 'd.id', '=', 'v.definition_id')
            ->where('v.contact_id', $contact->id)->where('d.business_id', $business->id)->whereNull('d.archived_at')
            ->orderBy('d.position')->orderBy('d.id')
            ->get(['d.key', 'd.label', 'd.type', 'v.value_text', 'v.value_number', 'v.value_date', 'v.value_datetime', 'v.value_bool', 'v.value_json'])
            ->map(function ($r) {
                $value = match (true) {
                    $r->value_text !== null && $r->value_text !== '' => (string) $r->value_text,
                    $r->value_number !== null => rtrim(rtrim(number_format((float) $r->value_number, 4, '.', ''), '0'), '.'),
                    $r->value_bool !== null => $r->value_bool ? 'Yes' : 'No',
                    $r->value_date !== null => (string) $r->value_date,
                    $r->value_datetime !== null => (string) $r->value_datetime,
                    $r->value_json !== null => is_array($j = json_decode((string) $r->value_json, true)) ? implode(', ', array_map('strval', array_filter($j, 'is_scalar'))) : (string) $j,
                    default => null,
                };

                return ['key' => $r->key, 'label' => $r->label, 'type' => $r->type, 'value' => $value];
            })->filter(fn ($r) => $r['value'] !== null && $r['value'] !== '')->values();

        $name = trim(($byTag['FIRST_NAME'] ?? '') . ' ' . ($byTag['LAST_NAME'] ?? ''));

        return response()->json(['data' => [
            'uid' => $contact->uid,
            'display_name' => trim((string) ($byTag['COMPANY'] ?? '')) ?: ($name !== '' ? $name : null),
            'phone' => '+' . $contact->phone,
            'email' => $byTag['EMAIL'] ?? null,
            'subscribed' => $contact->status !== Contacts::STATUS_UNSUBSCRIBE,
            'fields' => $fields->map(fn ($f) => ['tag' => $f->tag, 'label' => $f->label, 'value' => $f->value])->values(),
            'custom' => $custom,
            'created_at' => $contact->created_at?->toIso8601String(),
        ]])->header('Cache-Control', 'no-store');
    }
}
