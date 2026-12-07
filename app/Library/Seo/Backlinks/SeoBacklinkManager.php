<?php

namespace App\Library\Seo\Backlinks;

use App\DTO\BusinessEmail\BusinessEmailSendRequest;
use App\Enums\BusinessEmail\BusinessEmailMessageStatus;
use App\Enums\BusinessEmail\BusinessEmailSource;
use App\Exceptions\BusinessEmail\BusinessEmailSendRefusedException;
use App\Exceptions\Seo\SeoBacklinkException;
use App\Enums\Seo\SeoBacklinkStatus;
use App\Library\BusinessEmail\BusinessEmailContactResolver;
use App\Library\BusinessEmail\BusinessEmailSender;
use App\Library\BusinessEmail\BusinessEmailSenderResolver;
use App\Library\Contacts\ContactEmailIdentity;
use App\Library\Newsletters\EmailSuppression;
use App\Models\Business;
use App\Models\BusinessEmailMessage;
use App\Models\BusinessLocation;
use App\Models\ContactGroups;
use App\Models\Contacts;
use App\Models\ContactsCustomField;
use App\Models\SeoBacklinkOpportunity;
use App\Models\SeoBacklinkPage;
use App\Models\SeoBacklinkRequest;
use App\Models\SeoBacklinkVenue;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Every owner-facing Backlinks action and read. One record, one drawer, one ledger.
 *
 * SENDING. Nothing is sent without an explicit approve, and it goes ONLY through the Business's authorised email sender
 * (BusinessEmailSender: its default connected account, its idempotency ledger, its send limits). Duplicates are prevented
 * three ways: (1) the approve runs under a row lock and moves open -> sending before any provider call, so a second click,
 * a retry or a teammate arriving at the same moment finds "sending/sent" and returns the recorded request; (2)
 * seo_backlink_requests is UNIQUE per opportunity; (3) the sender operation key is derived from that row, so even a replay of
 * the call reaches the provider at most once. A failure is recorded on the row, stays visible and is retryable; an
 * ambiguous outcome is never re-sent.
 */
final class SeoBacklinkManager
{
    public function __construct(
        private readonly BacklinkAccess $access,
        private readonly BacklinkConfig $config,
        private readonly BusinessEmailSender $sender,
        private readonly BusinessEmailSenderResolver $senders,
        private readonly BusinessEmailContactResolver $emails,
        private readonly ContactEmailIdentity $emailIdentity,
        private readonly BacklinkScanner $scanner,
    ) {
    }

    // ───────────────────────────────────────────── reads

    /**
     * @return array{opportunities: \Illuminate\Support\Collection, requests: \Illuminate\Support\Collection, verified: \Illuminate\Support\Collection, dismissed: \Illuminate\Support\Collection, venues: \Illuminate\Support\Collection}
     */
    public function overview(Business $business, User $actor): array
    {
        $base = $this->visible($business, $actor)->with(['venue', 'page', 'request.approvedBy', 'sentBy']);

        $ids = $this->access->accessibleLocationIds((int) $actor->id, $business);
        $all = $base->get()->filter(fn ($o) => BacklinkAccess::opportunityVisible($ids, $o))->each(fn ($o) => $this->forReader($o, $ids))->values();

        return [
            'opportunities' => $all->filter(fn ($o) => in_array($o->status->value, [SeoBacklinkStatus::Open->value, SeoBacklinkStatus::SendFailed->value, SeoBacklinkStatus::Sending->value], true) && $o->lost_at === null)
                ->sortByDesc(fn ($o) => $this->rank($o))->values(),
            'requests' => $all->filter(fn ($o) => $o->status === SeoBacklinkStatus::Sent && $o->lost_at === null)->sortByDesc('sent_at')->values(),
            'verified' => $all->filter(fn ($o) => $o->status === SeoBacklinkStatus::Verified && $o->lost_at === null)->sortByDesc('verified_at')->values(),
            'dismissed' => $all->filter(fn ($o) => in_array($o->status->value, [SeoBacklinkStatus::Dismissed->value, SeoBacklinkStatus::Blocked->value], true))->sortByDesc('updated_at')->values(),
            'venues' => SeoBacklinkVenue::query()->where('business_id', $business->id)->whereNull('suppressed_at')
                ->orderBy('name')->get()->filter(fn ($v) => BacklinkAccess::venueVisible($ids, $v))->map(fn ($v) => $v->only(['id', 'uid', 'name', 'website_url']))->values(),
        ];
    }

    public function find(Business $business, User $actor, string $uid): ?SeoBacklinkOpportunity
    {
        $found = $this->visible($business, $actor)->where('uid', $uid)->with(['venue', 'page', 'request.approvedBy', 'sentBy'])->first();
        $ids = $this->access->accessibleLocationIds((int) $actor->id, $business);

        return $found === null || ! BacklinkAccess::opportunityVisible($ids, $found) ? null : $this->forReader($found, $ids);
    }

    /**
     * What this reader may see of the record: the venue's relationship history is business-wide data, so it is rebuilt here
     * from only the entries at Locations the reader can reach (never stored on the opportunity). In memory only.
     *
     * @param  list<int>  $locationIds
     */
    private function forReader(SeoBacklinkOpportunity $o, array $locationIds): SeoBacklinkOpportunity
    {
        $evidence = (array) $o->evidence;
        unset($evidence['relationship']);
        $labels = $o->venue === null ? [] : BacklinkEvidence::labels($o->venue, $locationIds);

        if ($labels !== []) {
            $evidence['relationship'] = $labels;
        }

        $o->setAttribute('evidence', $evidence);

        // Defence in depth: a recipient whose contact is bound to a Location this reader cannot reach is never shown.
        if ($o->recipient_contact_id !== null) {
            $bound = Contacts::query()->whereKey($o->recipient_contact_id)->value('location_id');

            if ($bound !== null && ! in_array((int) $bound, $locationIds, true)) {
                foreach (['recipient_email', 'recipient_contact_id', 'recipient_source', 'recipient_label'] as $field) {
                    $o->setAttribute($field, null);
                }
            }
        }

        return $o;
    }

    /** The one strongest item the owner can act on right now: the same record the Backlinks drawer opens. */
    public function strongest(Business $business, User $actor): ?SeoBacklinkOpportunity
    {
        // One cheap read first: Business Home pays for the Location lookup below only when something is actionable.
        if (! SeoBacklinkOpportunity::query()->where('business_id', $business->id)->whereIn('status', SeoBacklinkStatus::actionableValues())->whereNull('lost_at')->exists()) {
            return null;
        }

        $found = $this->visible($business, $actor)
            ->whereIn('status', SeoBacklinkStatus::actionableValues())
            ->whereNull('lost_at')
            ->whereHas('venue', fn ($q) => $q->whereNull('suppressed_at'))
            ->orderByRaw("priority + CASE WHEN status = 'send_failed' THEN 15 ELSE 0 END DESC")
            ->orderBy('id')
            ->with(['venue', 'page'])
            ->get();
        $ids = $this->access->accessibleLocationIds((int) $actor->id, $business);
        $found = $found->first(fn ($o) => BacklinkAccess::opportunityVisible($ids, $o));

        return $found === null ? null : $this->forReader($found, $ids);
    }

    private function rank(SeoBacklinkOpportunity $o): int
    {
        return ((int) $o->priority + ($o->status === SeoBacklinkStatus::SendFailed ? 15 : 0)) * 1000000 - (int) $o->id;
    }

    private function visible(Business $business, User $actor)
    {
        $locationIds = $this->access->accessibleLocationIds((int) $actor->id, $business);

        return SeoBacklinkOpportunity::query()
            ->where('business_id', $business->id)
            ->where(fn ($q) => $q->whereNull('location_id')->orWhereIn('location_id', $locationIds === [] ? [0] : $locationIds));
    }

    // ───────────────────────────────────────────── drafts, recipient

    public function saveDraft(User $actor, Business $business, string $uid, string $subject, string $body): SeoBacklinkOpportunity
    {
        return DB::transaction(function () use ($actor, $business, $uid, $subject, $body): SeoBacklinkOpportunity {
            [$opportunity] = $this->lockedActionable($actor, $business, $uid);
            [$subject, $body] = $this->cleanContent($subject, $body);
            $opportunity->forceFill(['draft_subject' => $subject, 'draft_body' => $body])->save();

            return $opportunity;
        });
    }

    /** "Add contact": an email the owner types, stored as a real Contact of the Business so the authorised sender can use it. */
    public function setRecipient(User $actor, Business $business, string $uid, string $email, ?string $firstName): SeoBacklinkOpportunity
    {
        $normalized = BusinessEmailContactResolver::normalize($email);

        if ($normalized === null) {
            throw SeoBacklinkException::because(SeoBacklinkException::INVALID_INPUT, 'Enter a valid email address.');
        }

        return DB::transaction(function () use ($actor, $business, $uid, $normalized, $firstName): SeoBacklinkOpportunity {
            [$opportunity, $locked] = $this->lockedActionable($actor, $business, $uid);

            $contactId = $this->emails->contactIdByAddress($locked, $normalized);
            $contact = $contactId === null ? $this->createContact($locked, $opportunity->location_id, $normalized, $firstName) : Contacts::query()->where('business_id', $locked->id)->find($contactId);

            // A contact bound to a Location the actor cannot reach is indistinguishable from an unusable one.
            try {
                $this->access->assertCanReachLocation((int) $actor->id, $locked, $contact?->location_id === null ? null : (int) $contact->location_id);
            } catch (SeoBacklinkException) {
                $contact = null;
            }

            if ($contact === null) {
                throw SeoBacklinkException::because(SeoBacklinkException::INVALID_INPUT, 'That contact could not be used.');
            }

            $name = trim((string) $firstName);
            $opportunity->forceFill([
                'recipient_email' => $normalized,
                'recipient_contact_id' => $contact->id,
                'recipient_source' => 'owner',
                'recipient_label' => ($name !== '' ? $name . ' · ' : '') . $normalized . ' · contact you added',
            ])->save();

            $venue = $opportunity->venue;

            if ($venue->contact_id === null) {
                $venue->forceFill(['contact_id' => $contact->id, 'contact_email' => $normalized])->save();
            }

            // Rewrite a greeting that has no name yet only when the draft is still the generated one.
            return $opportunity;
        });
    }

    private function createContact(Business $business, ?int $locationId, string $email, ?string $firstName): Contacts
    {
        $group = ContactGroups::query()->where('business_id', $business->id)->orderBy('id')->first();

        if ($group === null) {
            $groupId = DB::table('contact_groups')->insertGetId([
                'uid' => (string) \Illuminate\Support\Str::uuid(),
                'customer_id' => $business->customer_id,
                'business_id' => $business->id,
                'name' => 'Contacts',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $group = ContactGroups::query()->findOrFail($groupId);
        }

        $contact = new Contacts(['phone' => '']);
        $contact->group_id = $group->id;
        $contact->customer_id = $group->customer_id;
        $contact->business_id = $business->id;
        $contact->location_id = $locationId;
        $contact->status = Contacts::STATUS_SUBSCRIBE;
        $contact->save();
        $contact->load('contactGroup');

        $this->emailIdentity->save($contact, $email);

        $first = trim((string) $firstName);

        if ($first !== '') {
            $fieldId = $this->emailIdentity->ensureField($group, 'FIRST_NAME');
            $value = new ContactsCustomField();
            $value->contact_id = $contact->id;
            $value->field_id = $fieldId;
            $value->value = mb_substr($first, 0, 100);
            $value->save();
        }

        return $contact;
    }

    // ───────────────────────────────────────────── approve and send

    /**
     * @return array{opportunity: SeoBacklinkOpportunity, outcome: string}  outcome: sent | already | failed | unconfirmed
     */
    public function approveAndSend(User $actor, Business $business, string $uid, ?string $subject = null, ?string $body = null): array
    {
        $prepared = DB::transaction(function () use ($actor, $business, $uid, $subject, $body): array {
            $opportunity = $this->lockOpportunity($actor, $business, $uid);
            $locked = Business::query()->findOrFail($business->id);

            // Someone already approved this (a double click, a retry, a teammate): return what is recorded. Never a second send.
            if (in_array($opportunity->status, [SeoBacklinkStatus::Sent, SeoBacklinkStatus::Verified], true)) {
                return ['opportunity' => $opportunity, 'already' => true, 'request' => null];
            }

            $existing = SeoBacklinkRequest::query()->where('opportunity_id', $opportunity->id)->lockForUpdate()->first();

            if ($opportunity->status === SeoBacklinkStatus::Sending) {
                $lease = now()->subMinutes($this->config->sendingLeaseMinutes());

                if ($existing !== null && $existing->updated_at !== null && $existing->updated_at->gt($lease)) {
                    return ['opportunity' => $opportunity, 'already' => true, 'request' => null];
                }
            } elseif (! $opportunity->status->isActionable()) {
                throw SeoBacklinkException::because(SeoBacklinkException::NOT_ACTIONABLE, 'This request can no longer be sent.');
            }

            if ($existing?->state === SeoBacklinkRequest::STATE_UNCONFIRMED) {
                throw SeoBacklinkException::because(SeoBacklinkException::UNCONFIRMED, 'We could not confirm whether the earlier email was delivered. Check your sent mail before sending again.');
            }

            if ($opportunity->venue->isSuppressed()) {
                throw SeoBacklinkException::because(SeoBacklinkException::VENUE_BLOCKED, 'You asked us not to suggest this venue again. Undo that first.');
            }

            if ($opportunity->recipient_email === null || $opportunity->recipient_contact_id === null) {
                throw SeoBacklinkException::because(SeoBacklinkException::NO_RECIPIENT, 'Add a contact first. We do not know who to send this to.');
            }

            $contact = Contacts::query()->where('business_id', $locked->id)->find($opportunity->recipient_contact_id);
            // A contact bound to a Location the actor cannot reach is not a recipient they may send to.
            $this->access->assertCanReachLocation((int) $actor->id, $locked, $contact?->location_id === null ? null : (int) $contact->location_id);
            $to = $contact === null ? null : $this->emails->singleAddressFor($contact);

            if ($to === null) {
                throw SeoBacklinkException::because(SeoBacklinkException::NO_RECIPIENT, 'That contact has no single valid email address. Add a contact.');
            }

            if (EmailSuppression::isSuppressed((int) $locked->id, $to)) {
                throw SeoBacklinkException::because(SeoBacklinkException::SUPPRESSED, 'This person has opted out of email from your business, so nothing was sent.');
            }

            if ($this->senders->defaultFor($locked) === null) {
                throw SeoBacklinkException::because(SeoBacklinkException::NO_SENDER, 'Connect your business email in Settings first. Nothing was sent.');
            }

            [$cleanSubject, $cleanBody] = $this->cleanContent($subject ?? $opportunity->draft_subject, $body ?? $opportunity->draft_body);

            $attempt = 1;

            if ($existing !== null) {
                $attempt = (int) $existing->attempt;
                $previous = BusinessEmailMessage::query()->where('business_id', $locked->id)->where('operation_key', $existing->operationKey())->first();

                // A provider-rejected attempt never reached the recipient, so a retry uses a fresh key (and may carry edited text).
                // A still-queued/sending one is resumed under the same key, which the sender answers from its own ledger.
                if ($previous !== null && $previous->status === BusinessEmailMessageStatus::Failed) {
                    $attempt++;
                } elseif ($previous !== null) {
                    // Resuming the same logical send: the text is the one already handed to the sender, never an edited copy.
                    [$cleanSubject, $cleanBody] = [(string) $existing->subject, (string) $existing->body];
                }
            }

            $request = $existing ?? new SeoBacklinkRequest(['business_id' => $locked->id, 'opportunity_id' => $opportunity->id]);
            $request->fill([
                'contact_id' => $contact->id,
                'to_email' => $to,
                'subject' => $cleanSubject,
                'body' => $cleanBody,
                'approved_by_user_id' => $actor->id,
                'approved_at' => now(),
                'state' => SeoBacklinkRequest::STATE_SENDING,
                'failure_reason' => null,
                'attempt' => $attempt,
            ])->save();

            $opportunity->forceFill([
                'status' => SeoBacklinkStatus::Sending->value,
                'draft_subject' => $cleanSubject,
                'draft_body' => $cleanBody,
                'sent_by_user_id' => $actor->id,
            ])->save();

            return ['opportunity' => $opportunity, 'already' => false, 'request' => $request, 'contact' => $contact];
        });

        if ($prepared['already']) {
            return ['opportunity' => $prepared['opportunity']->fresh(['request.approvedBy', 'sentBy', 'venue', 'page']), 'outcome' => 'already'];
        }

        /** @var SeoBacklinkRequest $request */
        $request = $prepared['request'];
        $opportunity = $prepared['opportunity'];
        $location = $opportunity->location_id === null ? null : BusinessLocation::query()->where('business_id', $business->id)->find($opportunity->location_id);

        // The provider call is made OUTSIDE any transaction. Its idempotency key is derived from the request row.
        try {
            $message = $this->sender->send(new BusinessEmailSendRequest(
                business: $business,
                contact: $prepared['contact'],
                subject: (string) $request->subject,
                bodyText: (string) $request->body,
                operationKey: $request->operationKey(),
                source: BusinessEmailSource::Manual,
                location: $location,
                sentByUserId: (int) $actor->id,
            ));
        } catch (BusinessEmailSendRefusedException $e) {
            return $this->settle($opportunity, $request, SeoBacklinkRequest::STATE_FAILED, $e->category->value, null, 'failed');
        }

        return match ($message->status) {
            BusinessEmailMessageStatus::Accepted => $this->settle($opportunity, $request, SeoBacklinkRequest::STATE_SENT, null, $message, 'sent'),
            BusinessEmailMessageStatus::Unconfirmed => $this->settle($opportunity, $request, SeoBacklinkRequest::STATE_UNCONFIRMED, 'unconfirmed', $message, 'unconfirmed'),
            BusinessEmailMessageStatus::Failed => $this->settle($opportunity, $request, SeoBacklinkRequest::STATE_FAILED, $message->failure_category?->value ?? 'send_failed', $message, 'failed'),
            default => ['opportunity' => $opportunity->fresh(['request.approvedBy', 'sentBy', 'venue', 'page']), 'outcome' => 'already'],
        };
    }

    /** @return array{opportunity: SeoBacklinkOpportunity, outcome: string} */
    private function settle(SeoBacklinkOpportunity $opportunity, SeoBacklinkRequest $request, string $state, ?string $reason, ?BusinessEmailMessage $message, string $outcome): array
    {
        DB::transaction(function () use ($opportunity, $request, $state, $reason, $message): void {
            $request = SeoBacklinkRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            $opportunity = SeoBacklinkOpportunity::query()->whereKey($opportunity->id)->lockForUpdate()->firstOrFail();

            $request->forceFill([
                'state' => $state,
                'failure_reason' => $reason,
                'business_email_message_id' => $message?->id,
                'sent_at' => in_array($state, [SeoBacklinkRequest::STATE_SENT, SeoBacklinkRequest::STATE_UNCONFIRMED], true) ? now() : null,
            ])->save();

            // Failed stays in Opportunities, visibly, and is retryable. Sent and unconfirmed (it may have gone) both move to
            // "Requests sent", where the owner sees who approved it and when.
            $failed = $state === SeoBacklinkRequest::STATE_FAILED;

            if ($opportunity->status === SeoBacklinkStatus::Verified) {
                return; // a later page check already verified the link; a late settle never moves it back to "sent"
            }

            $opportunity->forceFill([
                'status' => ($failed ? SeoBacklinkStatus::SendFailed : SeoBacklinkStatus::Sent)->value,
                'sent_at' => $failed ? null : now(),
            ])->save();

            // A request is waiting for a link: check that page on the (shorter) verification cadence, not the weekly one.
            if (! $failed && $opportunity->page_id !== null) {
                SeoBacklinkPage::query()->whereKey($opportunity->page_id)
                    ->update(['next_check_at' => now()->addDays($this->config->verifyRecheckDays())]);
            }
        });

        return ['opportunity' => $opportunity->fresh(['request.approvedBy', 'sentBy', 'venue', 'page']), 'outcome' => $outcome];
    }

    // ───────────────────────────────────────────── dismiss / block

    public function dismiss(User $actor, Business $business, string $uid): SeoBacklinkOpportunity
    {
        return DB::transaction(function () use ($actor, $business, $uid): SeoBacklinkOpportunity {
            [$opportunity] = $this->lockedActionable($actor, $business, $uid);
            $opportunity->forceFill(['status' => SeoBacklinkStatus::Dismissed->value, 'dismissed_at' => now(), 'dismissed_by_user_id' => $actor->id])->save();

            return $opportunity;
        });
    }

    public function restore(User $actor, Business $business, string $uid): SeoBacklinkOpportunity
    {
        return DB::transaction(function () use ($actor, $business, $uid): SeoBacklinkOpportunity {
            $opportunity = $this->lockOpportunity($actor, $business, $uid);

            if (! in_array($opportunity->status, [SeoBacklinkStatus::Dismissed, SeoBacklinkStatus::Blocked], true)) {
                return $opportunity;
            }

            if ($opportunity->venue->isSuppressed()) {
                $this->assertCoversVenue($actor, $business, $opportunity->venue);
                $opportunity->venue->forceFill(['suppressed_at' => null, 'suppressed_by_user_id' => null, 'next_check_at' => now()])->save();
                SeoBacklinkOpportunity::query()->where('venue_id', $opportunity->venue_id)->where('status', SeoBacklinkStatus::Blocked->value)->update(['status' => SeoBacklinkStatus::Open->value, 'updated_at' => now()]);
            }

            $opportunity->forceFill(['status' => SeoBacklinkStatus::Open->value, 'dismissed_at' => null, 'dismissed_by_user_id' => null])->save();

            return $opportunity;
        });
    }

    /** "Don't suggest this venue again": no new check, no new suggestion, and every open item of the venue is closed. Sent requests stay as they are. */
    public function blockVenue(User $actor, Business $business, string $uid): SeoBacklinkOpportunity
    {
        return DB::transaction(function () use ($actor, $business, $uid): SeoBacklinkOpportunity {
            [$opportunity] = $this->lockedActionable($actor, $business, $uid);
            $venue = SeoBacklinkVenue::query()->whereKey($opportunity->venue_id)->lockForUpdate()->firstOrFail();
            $this->assertCoversVenue($actor, $business, $venue);

            $venue->forceFill(['suppressed_at' => now(), 'suppressed_by_user_id' => $actor->id, 'next_check_at' => null])->save();

            SeoBacklinkOpportunity::query()->where('venue_id', $venue->id)->whereIn('status', SeoBacklinkStatus::actionableValues())
                ->update(['status' => SeoBacklinkStatus::Blocked->value, 'dismissed_at' => now(), 'dismissed_by_user_id' => $actor->id, 'updated_at' => now()]);

            return $opportunity->fresh();
        });
    }

    /**
     * Hiding (or un-hiding) a venue changes every Location's items for it, so only an actor who can reach every Location
     * the venue touches may do it. A restricted teammate can still dismiss their own Location's item.
     */
    private function assertCoversVenue(User $actor, Business $business, SeoBacklinkVenue $venue): void
    {
        $reach = $this->access->accessibleLocationIds((int) $actor->id, $business);

        foreach (BacklinkEvidence::footprint($venue) as $locationId) {
            if (! in_array($locationId, $reach, true)) {
                throw SeoBacklinkException::because(SeoBacklinkException::NOT_ACTIONABLE, 'You cannot hide this venue with your current access. Ask an owner, or dismiss just this item.');
            }
        }
    }

    // ───────────────────────────────────────────── owner-added source

    /**
     * "Add a venue website or source page" when MotionGrove has no usable address. The address is stored, never fetched
     * here: the scheduled safe check reads it (and the owner may ask for a check now through the queue).
     */
    public function addSource(User $actor, Business $business, string $venueName, string $url): SeoBacklinkVenue
    {
        $name = trim(preg_replace('/\s+/u', ' ', $venueName) ?? '');
        $normalized = BacklinkUrl::normalize($url);
        $host = $normalized === null ? null : BacklinkUrl::hostOf($normalized);

        if ($name === '' || mb_strlen($name) > 191 || BacklinkUrl::nameKey($name) === '') {
            throw SeoBacklinkException::because(SeoBacklinkException::INVALID_INPUT, 'Enter the venue name.');
        }

        if ($normalized === null || $host === null) {
            throw SeoBacklinkException::because(SeoBacklinkException::INVALID_INPUT, 'Enter a public web address that starts with http or https.');
        }

        $own = new BacklinkSelf();

        if (BacklinkUrl::isOwnHost($host, $own->hosts($business))) {
            throw SeoBacklinkException::because(SeoBacklinkException::INVALID_INPUT, 'That is your own website. Enter the venue\'s website or the page that mentions you.');
        }

        return DB::transaction(function () use ($actor, $business, $name, $normalized, $host): SeoBacklinkVenue {
            $locked = $this->access->lockBusiness((int) $actor->id, $business);
            $key = BacklinkUrl::nameKey($name);

            $venue = SeoBacklinkVenue::query()->where('business_id', $locked->id)->where('name_key', $key)->lockForUpdate()->first();

            if ($venue === null) {
                if (SeoBacklinkVenue::query()->where('business_id', $locked->id)->count() >= $this->config->maxVenuesPerBusiness()) {
                    throw SeoBacklinkException::because(SeoBacklinkException::INVALID_INPUT, 'You have reached the venue limit.');
                }

                $venue = SeoBacklinkVenue::query()->create([
                    'business_id' => $locked->id,
                    'name' => $name,
                    'name_key' => $key,
                    'created_by_user_id' => $actor->id,
                    'relationship_evidence' => [['kind' => 'owner_added', 'label' => 'You added this venue', 'at' => now()->toIso8601String(), 'ref' => 'owner:' . $actor->id]],
                ]);
            } else {
                $this->access->assertCanReach((int) $actor->id, $locked, $venue);
            }

            $path = (string) (parse_url($normalized, PHP_URL_PATH) ?: '/');
            $isRoot = ($path === '/' || $path === '') && ! str_contains($normalized, '?');

            if ($venue->website_url === null || $venue->url_origin === 'owner') {
                $venue->website_url ??= (string) parse_url($normalized, PHP_URL_SCHEME) . '://' . (string) parse_url($normalized, PHP_URL_HOST) . '/';
                $venue->website_host = BacklinkUrl::hostOf($venue->website_url);
                $venue->url_origin = 'owner';
            }

            if ($venue->suppressed_at !== null) {
                $this->assertCoversVenue($actor, $locked, $venue);
                $venue->suppressed_at = null;
                $venue->suppressed_by_user_id = null;
            }

            $venue->next_check_at = now();
            $venue->save();

            if ($venue->pages()->where('origin', 'owner')->count() >= $this->config->maxOwnerPagesPerVenue()) {
                throw SeoBacklinkException::because(SeoBacklinkException::INVALID_INPUT, 'That venue already has the maximum number of pages.');
            }

            $this->scanner->ensurePage($venue, $normalized, 'owner', $isRoot ? 'home' : 'page')
                ?->forceFill(['next_check_at' => now()])->save();

            return $venue;
        });
    }

    // ───────────────────────────────────────────── internals

    /** @return array{0: SeoBacklinkOpportunity, 1: Business} */
    private function lockedActionable(User $actor, Business $business, string $uid): array
    {
        $opportunity = $this->lockOpportunity($actor, $business, $uid);

        if (! $opportunity->status->isActionable()) {
            throw SeoBacklinkException::because(SeoBacklinkException::NOT_ACTIONABLE, 'This request has already been handled.');
        }

        return [$opportunity, Business::query()->findOrFail($business->id)];
    }

    private function lockOpportunity(User $actor, Business $business, string $uid): SeoBacklinkOpportunity
    {
        $this->access->lockBusiness((int) $actor->id, $business);

        $opportunity = SeoBacklinkOpportunity::query()->where('business_id', $business->id)->where('uid', $uid)->lockForUpdate()->with('venue')->first();

        if ($opportunity === null) {
            throw SeoBacklinkException::accessDenied();
        }

        $this->access->assertCanReach((int) $actor->id, $business, $opportunity);

        return $opportunity;
    }

    /** @return array{0: string, 1: string} */
    private function cleanContent(string $subject, string $body): array
    {
        $subject = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $subject));
        $body = trim(str_replace("\0", '', $body));

        if ($subject === '' || $body === '' || mb_strlen($subject) > 200 || mb_strlen($body) > 5000) {
            throw SeoBacklinkException::because(SeoBacklinkException::INVALID_INPUT, 'Write a subject (up to 200 characters) and a message (up to 5,000 characters).');
        }

        return [$subject, $body];
    }
}
