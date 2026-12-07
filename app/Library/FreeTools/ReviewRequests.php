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
        FreeToolRequest::TYPE_WEBSITE_PREVIEW => [
            // Not reachable through the review routes (their slug list does not include it): the free website preview page owns it.
            'slug' => 'free-website-preview', 'label' => 'Free website preview', 'tag' => 'FREE_WEBSITE_PREVIEW',
            'rules' => [],
        ],
    ];

    /** The event types the free website preview form offers, in the order it shows them. */
    public const WEBSITE_EVENTS = ['Weddings', 'Corporate events', 'Private parties', 'Other'];

    /** A second request from the same email inside this window is the same request (a retry), not a new lead. */
    private const RETRY_WINDOW_MINUTES = 30;

    public const HONEYPOT = 'review_hp';

    public function __construct(private readonly DemoBookingContactResolver $contacts) {}

    public static function typeForSlug(string $slug): ?string
    {
        foreach (self::TYPES as $type => $config) {
            if ($type !== FreeToolRequest::TYPE_WEBSITE_PREVIEW && $config['slug'] === $slug) {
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

    /**
     * Saves one free website preview request, once per form session.
     *
     * The same destination, Contact and CRM copy as the two reviews. $key identifies the visitor's form session, so a double
     * tap, a network retry or "Edit my details" and send again are ONE request (updated in place); the same email inside
     * RETRY_WINDOW_MINUTES with a new key is also the same request. Nothing is saved unless the whole transaction commits.
     *
     * @param  array<string, mixed>  $input  contact_name, email, phone (required), name = business (optional)
     * @param  array<string, mixed>  $source  where it came from (tags, page, host)
     * @return array{errors: array<string, list<string>>}|array{request: FreeToolRequest, created: bool}
     */
    public function submitWebsitePreview(array $input, array $source, string $key): array
    {
        $validator = Validator::make($input, [
            'contact_name' => ['required', 'string', 'max:120'],
            'name' => ['nullable', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:190'],
            'phone' => ['required', 'string', 'max:30', 'regex:/\A[0-9+().\s-]+\z/'],
        ], [
            'contact_name.required' => 'Please add your name.',
            'email.required' => 'Please add your email address.',
            'email.email' => 'That email doesn’t look right. Please check it.',
            'phone.required' => 'Please add a phone number we can reach you on.',
            'phone.regex' => 'That phone number doesn’t look right. Please check it.',
        ], ['name' => 'business name', 'contact_name' => 'name']);
        $validator->after(function ($validator) use ($input): void {
            if (! $validator->errors()->has('phone') && strlen((string) preg_replace('/\D/', '', (string) ($input['phone'] ?? ''))) < 7) {
                $validator->errors()->add('phone', 'That phone number doesn’t look right. Please check it.');
            }
        });
        if ($validator->fails()) {
            return ['errors' => $validator->errors()->toArray()];
        }

        $data = $validator->validated();
        $person = trim(preg_replace('/\s+/', ' ', (string) $data['contact_name']) ?? '');
        $company = trim(preg_replace('/\s+/', ' ', (string) ($data['name'] ?? '')) ?? '');
        // The request is shown under the business when given, otherwise under the person.
        $name = $company !== '' ? $company : $person;
        [$first, $last] = array_pad(explode(' ', $person, 2), 2, '');
        $email = mb_strtolower((string) $data['email']);
        $phone = trim((string) $data['phone']);
        $details = array_filter(['contact' => $person, 'phone' => $phone, 'business' => $company === '' ? null : $company], fn ($v) => $v !== null);

        $destination = $this->destination();
        if ($destination === null) {
            throw new ReviewIntakeUnavailable('The internal account for free review requests is not available.');
        }
        [$location, $business] = $destination;
        $config = self::TYPES[FreeToolRequest::TYPE_WEBSITE_PREVIEW];

        try {
            [$request, $created] = DB::transaction(function () use ($key, $config, $location, $business, $name, $first, $last, $company, $email, $phone, $details, $source): array {
                $existing = FreeToolRequest::query()->where('business_id', $business->id)->where('review_type', FreeToolRequest::TYPE_WEBSITE_PREVIEW)
                    ->where(function ($q) use ($key, $email) {
                        $q->where('submission_key', $key)->orWhere(fn ($q) => $q->where('email', $email)
                            ->where('created_at', '>=', now()->subMinutes(self::RETRY_WINDOW_MINUTES)));
                    })->orderByRaw('submission_key = ? desc', [$key])->orderByDesc('id')->lockForUpdate()->first();

                $contactId = $this->contacts->resolve($location, $business, [
                    'first_name' => $first, 'last_name' => $last, 'business_name' => $company, 'email' => $email, 'phone' => $phone,
                ]);

                if ($existing !== null) {
                    // A retry or an edit: the saved request is updated, never duplicated, and what the visitor already chose is kept.
                    $existing->update(['name' => $name, 'email' => $email, 'details' => $details, 'contact_id' => $contactId]);
                    $this->mirror($business, $location, $contactId, $config, $existing);

                    return [$existing, false];
                }

                $request = FreeToolRequest::query()->create([
                    'uid' => (string) Str::uuid(), 'submission_key' => $key, 'review_type' => FreeToolRequest::TYPE_WEBSITE_PREVIEW,
                    'business_id' => (int) $business->id, 'business_location_id' => (int) $location->id, 'contact_id' => $contactId,
                    'name' => $name, 'email' => $email, 'details' => $details, 'source' => $source, 'status' => 'received',
                ]);
                $this->mirror($business, $location, $contactId, $config, $request);

                return [$request, true];
            });
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            // Two taps landed at the same instant: the other one saved it. Return that request.
            $request = FreeToolRequest::query()->where('submission_key', $key)->firstOrFail();

            return ['request' => $request, 'created' => false];
        }

        if ($created) {
            $this->notifyOwner($business, $request, 'New free website preview request');
        }

        return ['request' => $request, 'created' => $created];
    }

    /**
     * Records what the visitor chose after the request was saved: 'calendar' (they opened the booking calendar; this is not a
     * booking, which exists only as an appointment on the Contact) or 'email' (they asked for the preview by email).
     */
    public function recordWebsitePreviewChoice(string $uid, string $choice): ?FreeToolRequest
    {
        $request = FreeToolRequest::query()->where('uid', $uid)->where('review_type', FreeToolRequest::TYPE_WEBSITE_PREVIEW)->first();
        $destination = $request ? $this->destination() : null;
        if ($request === null || $destination === null || (int) $request->business_id !== (int) $destination[1]->id) {
            return null;
        }
        [$location, $business] = $destination;
        $firstEmail = false;

        DB::transaction(function () use ($request, $choice, $location, $business, &$firstEmail): void {
            $request = FreeToolRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($choice === 'email') {
                $firstEmail = $request->email_requested_at === null;
                $request->email_requested_at ??= now();
                $request->status = 'email_requested';
            } else {
                $request->calendar_opened_at ??= now();
                $request->status = 'calendar_opened';
            }
            $request->save();
            if ($request->contact_id) {
                $this->mirror($business, $location, (int) $request->contact_id, self::TYPES[FreeToolRequest::TYPE_WEBSITE_PREVIEW], $request);
            }
        });

        $request = $request->fresh();
        if ($firstEmail) {
            $this->notifyOwner($business, $request, 'Free website preview: email requested');
        }

        return $request;
    }

    private function notifyOwner(Business $business, FreeToolRequest $request, string $subject): void
    {
        // After commit and never able to lose the request: the owner's heads-up is best effort.
        try {
            $owner = $business->customer?->user;
            if ($owner !== null) {
                Notification::send($owner, new FreeToolReviewRequested($request, self::TYPES[$request->review_type]['label'], $subject));
            }
        } catch (\Throwable $exception) {
            report($exception);
        }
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
        if ($request->review_type === FreeToolRequest::TYPE_WEBSITE_PREVIEW) {
            // The choice leads: the CRM value is short, and this is what Matt acts on.
            $parts[] = match (true) {
                $request->email_requested_at !== null && ($request->calendar_opened_at === null || $request->status === 'email_requested') => 'EMAIL THE PREVIEW (asked '.$request->email_requested_at->toDateString().')',
                $request->calendar_opened_at !== null => 'calendar opened, NOT booked yet',
                default => 'no choice yet: follow up',
            };
        }
        foreach ($request->details as $key => $value) {
            $parts[] = $key.': '.$value;
        }
        $source = (array) $request->source;
        $parts[] = 'source: '.($source['entry'] ?? 'direct').(isset($source['utm_content']) ? ' / '.$source['utm_content'] : '');

        ContactsCustomField::updateOrCreate(
            ['contact_id' => $contact->id, 'field_id' => $field->id],
            ['value' => mb_substr(implode(' · ', $parts), 0, 191)]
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
