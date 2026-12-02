<?php

namespace App\Library\FreeTools;

use App\Enums\Business\BusinessStatus;
use App\Library\Calendar\DemoBooking\DemoBookingContactResolver;
use App\Models\Business;
use App\Models\BusinessLocation;
use App\Models\BookingType;
use App\Models\ContactGroups;
use App\Models\Contacts;
use App\Models\ContactsCustomField;
use App\Models\FreeToolRequest;
use App\Models\Workspace;
use App\Notifications\FreeToolReviewRequested;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Validator;

/**
 * The two free reviews a photo booth owner can ask for: Google Ads and Local search.
 *
 * It is the existing MotionGrove lead-intake path, not a new one. The destination is the internal Business that already owns
 * the /book-demo calendar: it is resolved server-side from config('demo_booking.booking_type_uuid') and never from the request.
 * The person becomes a Contact there (DemoBookingContactResolver, so a repeat email is the same Contact), and the request
 * itself is stored as one FreeToolRequest row with the review type, everything they typed and where they came from. Both are
 * written in one transaction: if either fails nothing is saved and the visitor is told so, never shown a confirmation.
 *
 * These are requests for a person to prepare a review. Nothing here audits, scores or invents a finding.
 */
final class ReviewRequests
{
    /** Per review type: label, CRM field tag, and the validation of what the visitor typed. */
    public const TYPES = [
        FreeToolRequest::TYPE_GOOGLE_ADS => [
            'slug' => 'google-ads-review', 'label' => 'Google Ads review', 'tag' => 'FREE_REVIEW_GOOGLE_ADS',
            'rules' => [
                'name' => ['required', 'string', 'max:120'],
                'email' => ['required', 'email:rfc', 'max:190'],
                'site' => ['required', 'string', 'max:300'],
                'spend' => ['nullable', 'string', 'max:60'],
            ],
        ],
        FreeToolRequest::TYPE_LOCAL_SEARCH => [
            'slug' => 'local-search-review', 'label' => 'Local search review', 'tag' => 'FREE_REVIEW_LOCAL_SEARCH',
            'rules' => [
                'name' => ['required', 'string', 'max:120'],
                'email' => ['required', 'email:rfc', 'max:190'],
                'city' => ['required', 'string', 'max:120'],
                'event' => ['required', 'string', 'max:160'],
                'page' => ['required', 'string', 'max:300'],
            ],
        ],
    ];

    public const HONEYPOT = 'review_hp';

    public function __construct(private readonly DemoBookingContactResolver $contacts) {}

    public static function typeForSlug(string $slug): ?string
    {
        foreach (self::TYPES as $type => $config) {
            if ($config['slug'] === $slug) {
                return $type;
            }
        }

        return null;
    }

    /** Whether the internal account can take requests: the same designation /book-demo uses must resolve to a live Business. */
    public function available(): bool
    {
        return $this->destination() !== null;
    }

    /**
     * @param  array<string, mixed>  $input  what the visitor typed
     * @param  array<string, mixed>  $source  where it came from (tags, entry point, host); see FreeToolsController
     * @return array{errors: array<string, list<string>>}|array{request: FreeToolRequest}
     */
    public function submit(string $type, array $input, array $source): array
    {
        $config = self::TYPES[$type];
        $validator = Validator::make($input, $config['rules'], [], [
            'site' => 'website', 'page' => 'booking page', 'event' => 'event type', 'city' => 'city',
        ]);
        $validator->after(function ($validator) use ($input): void {
            foreach (['site', 'page'] as $field) {
                if (array_key_exists($field, $input) && ! $validator->errors()->has($field) && self::website($input[$field]) === null) {
                    $validator->errors()->add($field, 'Enter a valid website address.');
                }
            }
        });
        if ($validator->fails()) {
            return ['errors' => $validator->errors()->toArray()];
        }

        $data = $validator->validated();
        foreach (['site', 'page'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = self::website($data[$field]);
            }
        }

        $destination = $this->destination();
        if ($destination === null) {
            throw new ReviewIntakeUnavailable('The internal account for free review requests is not available.');
        }
        [$location, $business] = $destination;

        $name = trim(preg_replace('/\s+/', ' ', (string) $data['name']) ?? '');
        $details = array_diff_key($data, ['name' => 1, 'email' => 1]);
        $details = array_filter($details, fn ($v) => $v !== null && $v !== '');

        $request = DB::transaction(function () use ($type, $config, $location, $business, $data, $name, $details, $source): FreeToolRequest {
            [$first, $last] = array_pad(explode(' ', $name, 2), 2, '');
            $contactId = $this->contacts->resolve($location, $business, [
                'first_name' => $first,
                'last_name' => $last,
                'email' => mb_strtolower((string) $data['email']),
                'website' => $data['site'] ?? $data['page'] ?? null,
            ]);

            $request = FreeToolRequest::query()->create([
                'uid' => (string) Str::uuid(),
                'review_type' => $type,
                'business_id' => (int) $business->id,
                'business_location_id' => (int) $location->id,
                'contact_id' => $contactId,
                'name' => $name,
                'email' => mb_strtolower((string) $data['email']),
                'details' => $details,
                'source' => $source,
                'status' => 'received',
            ]);

            $this->mirror($business, $location, $contactId, $config, $request);

            return $request;
        });

        // After commit and never able to lose the request: the owner's heads-up is best effort.
        try {
            $owner = $business->customer?->user;
            if ($owner !== null) {
                Notification::send($owner, new FreeToolReviewRequested($request, $config['label']));
            }
        } catch (\Throwable $exception) {
            report($exception);
        }

        return ['request' => $request];
    }

    /** The CRM copy a person sees on the Contact: one field per review type, rewritten by the newest request. */
    private function mirror(Business $business, BusinessLocation $location, int $contactId, array $config, FreeToolRequest $request): void
    {
        $group = ContactGroups::query()->where('business_id', $business->id)->orderBy('id')->lockForUpdate()->firstOrFail();
        if ($group->getFieldByTag($config['tag']) === null) {
            $group->contactGroupFields()->create([
                'contact_group_id' => $group->id, 'type' => 'text', 'label' => $config['label'].' request',
                'tag' => $config['tag'], 'required' => false, 'visible' => true,
            ]);
            $group = $group->fresh();
        }
        $field = $group->getFieldByTag($config['tag']);

        $contact = Contacts::query()->where('business_id', $business->id)->where('location_id', $location->id)->findOrFail($contactId);
        $parts = [$request->created_at?->toDateString() ?? now()->toDateString()];
        foreach ($request->details as $key => $value) {
            $parts[] = $key.': '.$value;
        }
        $source = (array) $request->source;
        $parts[] = 'source: '.($source['entry'] ?? 'direct').(isset($source['utm_content']) ? ' / '.$source['utm_content'] : '');

        ContactsCustomField::updateOrCreate(
            ['contact_id' => $contact->id, 'field_id' => $field->id],
            ['value' => mb_substr(implode(' · ', $parts), 0, 1000)]
        );
    }

    /** @return array{0: BusinessLocation, 1: Business}|null */
    private function destination(): ?array
    {
        $uuid = config('demo_booking.booking_type_uuid');
        if (! is_string($uuid) || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $uuid) !== 1) {
            return null;
        }

        $type = BookingType::query()->where('public_booking_uuid', strtolower($uuid))->first();
        $location = $type ? BusinessLocation::query()->find($type->business_location_id) : null;
        $business = $location && $location->isActive() ? Business::query()->find($location->business_id) : null;
        $workspace = $business ? Workspace::query()->find($business->workspace_id) : null;

        if ($business === null || $workspace === null || $business->status !== BusinessStatus::Active || ! $workspace->is_active) {
            return null;
        }

        return [$location, $business];
    }

    /** A normalised http(s) URL, or null when it is not a plain web address. */
    private static function website(mixed $raw): ?string
    {
        $value = trim((string) $raw);
        if ($value === '') {
            return null;
        }
        if (! preg_match('#^https?://#i', $value)) {
            $value = 'https://'.$value;
        }
        $parts = parse_url($value);
        $host = is_array($parts) ? ($parts['host'] ?? '') : '';
        if ($host === '' || ! str_contains($host, '.') || ! preg_match('/^[a-z0-9.-]+$/i', $host)
            || isset($parts['user']) || isset($parts['pass']) || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            return null;
        }

        return $value;
    }
}
