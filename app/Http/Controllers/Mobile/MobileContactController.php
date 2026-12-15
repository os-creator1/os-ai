<?php

namespace App\Http\Controllers\Mobile;

use App\Library\Mobile\MobileBusinessAccess;
use App\Library\Workspace\LocationAccessGuard;
use App\Library\Contacts\ContactPhone;
use App\Models\Blacklists;
use App\Models\ContactGroups;
use App\Models\Contacts;
use Illuminate\Support\Facades\Validator;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Contact profile, and creating a contact from a number the person already has on screen. Business scope + `view_contact` + `crm` entitlement + the Contact's Location rule. */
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

    /**
     * Saves a number as a CRM contact of THIS Business (never the phone's address book). The number is the identity: a number that is
     * already a contact returns THAT contact and nothing is overwritten. This is a manual, one-off save: it does not run automations,
     * enroll the contact anywhere, or send a welcome message.
     */
    public function store(Request $request, string $workspaceUid, string $businessUid): JsonResponse
    {
        $resolved = $this->tenant($request, $workspaceUid, $businessUid, MobileBusinessAccess::FEATURE_CRM, 'create_contact');

        if ($resolved === null) {
            return $this->notFound();
        }

        [, $business] = $resolved;
        $v = Validator::make($request->all(), [
            'phone' => ['required', 'string', 'max:32'],
            'first_name' => ['nullable', 'string', 'max:80'],
            'last_name' => ['nullable', 'string', 'max:80'],
            'email' => ['nullable', 'string', 'email', 'max:190'],
        ]);

        if ($v->fails()) {
            return $this->fail('validation_failed', (string) $v->errors()->first(), 422);
        }

        $util = PhoneNumberUtil::getInstance();
        try {
            $parsed = $util->parse(trim((string) $request->input('phone')), null);
        } catch (NumberParseException) {
            $parsed = null;
        }

        if ($parsed === null || ! str_starts_with(trim((string) $request->input('phone')), '+') || ! $util->isValidNumber($parsed)) {
            return $this->fail('validation_failed', 'Enter a valid phone number including the country code, for example +14155552671.', 422);
        }

        $e164 = $util->format($parsed, PhoneNumberFormat::E164);
        $userId = (int) $this->actor($request)->id;
        $forms = ContactPhone::candidates($e164, ContactPhone::regionFor($business));
        $existing = Contacts::query()->where('business_id', $business->id)->whereIn('phone', $forms)->orderBy('id')->get();

        foreach ($existing as $candidate) {
            if ($candidate->location_id !== null) {
                $location = $candidate->location;

                // Never reveal (or bypass) a contact this person may not see: it is "not found", exactly like the profile.
                if ($location === null || ! app(LocationAccessGuard::class)->userCanAccessLocation($userId, $location)) {
                    return $this->notFound();
                }
            }
        }

        if (($found = $existing->first()) !== null) {
            return $this->created($found, true);
        }

        if (Blacklists::query()->where('business_id', $business->id)->whereIn('number', $forms)->exists()) {
            return $this->fail('validation_failed', 'That number is on the do-not-contact list.', 422);
        }

        $group = ContactGroups::query()->where('business_id', $business->id)->orderBy('id')->first();

        if ($group === null) {
            return $this->fail('validation_failed', 'This business has no contact list yet. Add a contact on the web first.', 422);
        }

        $contact = DB::transaction(function () use ($business, $group, $e164, $request) {
            $contact = Contacts::create([
                'customer_id' => $group->customer_id,
                'business_id' => $business->id,
                'location_id' => Contacts::singleActiveLocationIdFor($business->id),
                'group_id' => $group->id,
                'phone' => ltrim($e164, '+'),
                'status' => 'subscribe',
            ]);
            $contact->updateFields(array_filter([
                'FIRST_NAME' => trim((string) $request->input('first_name', '')),
                'LAST_NAME' => trim((string) $request->input('last_name', '')),
                'EMAIL' => trim((string) $request->input('email', '')),
            ], fn ($x) => $x !== ''));

            return $contact;
        });

        return $this->created($contact, false);
    }

    private function created(Contacts $contact, bool $duplicate): JsonResponse
    {
        $row = array_values(app(\App\Library\Contacts\ContactDirectory::class)->summaries($contact->business, [(int) $contact->id]))[0] ?? null;

        return response()->json(['data' => ['uid' => $contact->uid, 'name' => $row['name'] ?? null, 'phone' => '+' . ltrim((string) $contact->phone, '+')], 'duplicate' => $duplicate], $duplicate ? 200 : 201)
            ->header('Cache-Control', 'no-store');
    }
}
