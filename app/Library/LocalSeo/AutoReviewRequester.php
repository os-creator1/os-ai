<?php

namespace App\Library\LocalSeo;

use App\Enums\Seo\SeoReviewRequestChannel;
use App\Enums\Seo\SeoReviewRequestStatus;
use App\Library\Automation\Workflow\Runtime\BusinessSendWindow;
use App\Library\Messaging\BusinessSmsSendingPath;
use App\Library\Messaging\DTO\LocationSendContext;
use App\Library\Seo\SeoConfig;
use App\Models\Business;
use App\Models\BusinessEventFollowUp;
use App\Models\BusinessLocalSeoSetting;
use App\Models\BusinessLocation;
use App\Models\Campaigns;
use App\Models\Contacts;
use App\Models\SeoReviewRequest;
use App\Models\User;
use App\Repositories\Contracts\CampaignRepository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Local SEO — the automatic review request after every finished event.
 *
 * WHO IS ASKED. Every Contact of every finished event, the same way: no rating, sentiment or "happy customer" filter
 * exists anywhere in this path (Google's review policy forbids review gating), no incentive is offered, and no quota is
 * kept. The only reasons not to ask are objective: automation off, no review link, no Contact, no consent, no usable phone,
 * no sending number, or the Contact was already asked at this Location inside the review cooldown (default 90 days).
 *
 * HOW IT IS SENT. Through the same door Calendar booking texts use — BusinessSmsSendingPath for the Location-aware sender,
 * then CampaignRepository::checkQuickSendValidation()/quickSend() — so wallet metering, managed/BYO routing and opt-out
 * handling are the core's and are written once. Quiet hours: the send time is moved to the Business's next allowed
 * moment (BusinessSendWindow). Consent is re-checked at the moment of sending.
 *
 * EXACTLY ONCE. A follow-up is claimed by a conditional update (scheduled -> sending) before the provider call, and the
 * managed dispatcher gets a deterministic operation key. A row interrupted mid-send stays "sending" and is never re-sent.
 *
 * RECORDED. A successful send writes the Reviews ledger row (SeoReviewRequest, channel sms, status requested) so the
 * owner sees it on the Reviews page and the cooldown applies to every later request, manual or automatic.
 */
class AutoReviewRequester
{
    public const STATE_SENDING = 'sending';

    public function __construct(
        private readonly BusinessSmsSendingPath $paths,
        private readonly CampaignRepository $campaigns,
        private readonly SeoConfig $config,
    ) {
    }

    /** Decide, for every follow-up not yet decided, whether and when to ask. @return int rows scheduled */
    public function schedule(Business $business, ?Carbon $now = null): int
    {
        $now ??= now();
        $settings = BusinessLocalSeoSetting::for($business);

        if (! $settings->auto_review_requests) {
            return 0;
        }

        $scheduled = 0;
        $window = BusinessSendWindow::forBusiness($business);

        BusinessEventFollowUp::query()
            ->where('business_id', $business->id)
            ->whereNull('review_state')
            ->where('status', '!=', BusinessEventFollowUp::STATUS_SKIPPED)
            ->orderBy('id')
            ->limit(200)
            ->get()
            ->each(function (BusinessEventFollowUp $followUp) use ($business, $settings, $window, $now, &$scheduled) {
                $reason = $this->ineligibility($business, $followUp, $now);

                if ($reason !== null) {
                    $followUp->update(['review_state' => BusinessEventFollowUp::REVIEW_SKIPPED, 'review_reason' => $reason]);

                    return;
                }

                // From the END of the event day, in the Business's own timezone, plus the configured delay.
                $earliest = Carbon::parse($followUp->event_date->toDateString(), $window->timezone())->endOfDay()->addHours($settings->delayHours());
                $at = $window->nextAllowed($earliest->greaterThan($now) ? $earliest : $now->copy());

                $followUp->update(['review_state' => BusinessEventFollowUp::REVIEW_SCHEDULED, 'review_send_at' => $at->copy()->utc()]);
                $scheduled++;
            });

        return $scheduled;
    }

    /** Send every scheduled request that is due. @return int messages sent */
    public function sendDue(?Carbon $now = null): int
    {
        $now ??= now();
        $sent = 0;

        $agencySeo = app(\App\Library\AgencySeo\AgencySeoContext::class);
        $held = [];
        $isHeld = function (int $businessId) use ($agencySeo, &$held): bool {
            return $held[$businessId] ??= ($owner = Business::query()->find($businessId)) !== null
                && ($agencySeo->businessPaused($owner) || $agencySeo->reviewRequestsHeld($owner));
        };

        // Paused or switched off by the managing agency: those stay scheduled, and are left out before the batch is cut
        // so they cannot keep other businesses' turns.
        $due = BusinessEventFollowUp::query()
            ->where('review_state', BusinessEventFollowUp::REVIEW_SCHEDULED)
            ->where('review_send_at', '<=', $now)
            ->orderBy('review_send_at')
            ->get(['id', 'business_id'])
            ->lazy()
            ->reject(fn (BusinessEventFollowUp $f): bool => $isHeld((int) $f->business_id))
            ->take(200)
            ->pluck('id')
            ->collect();

        foreach ($due as $id) {
            $claimed = BusinessEventFollowUp::query()
                ->whereKey($id)
                ->where('review_state', BusinessEventFollowUp::REVIEW_SCHEDULED)
                ->update(['review_state' => self::STATE_SENDING, 'updated_at' => now()]);

            if ($claimed !== 1) {
                continue;
            }

            $followUp = BusinessEventFollowUp::query()->find($id);
            $business = $followUp === null ? null : Business::query()->find($followUp->business_id);

            if ($followUp === null || $business === null) {
                continue;
            }

            try {
                [$state, $reason, $request] = $this->sendOne($business, $followUp, $now);
            } catch (Throwable $e) {
                // Unknown outcome: never retried (the provider may have sent it).
                Log::warning('local_seo_review_request_exception', ['follow_up' => $followUp->id, 'exception' => $e::class]);
                [$state, $reason, $request] = [BusinessEventFollowUp::REVIEW_FAILED, 'send_exception', null];
            }

            $followUp->update([
                'review_state' => $state,
                'review_reason' => $reason,
                'seo_review_request_id' => $request?->id,
            ]);

            if ($state === BusinessEventFollowUp::REVIEW_SENT) {
                $sent++;
            }
        }

        return $sent;
    }

    /** The objective reason this follow-up cannot be asked now, or null when it can. */
    public function ineligibility(Business $business, BusinessEventFollowUp $followUp, Carbon $now): ?string
    {
        if (! BusinessLocalSeoSetting::for($business)->auto_review_requests) {
            return 'automation_off';
        }

        $contact = $this->contact($business, $followUp);

        if ($contact === null) {
            return 'no_contact';
        }

        if ($contact->status !== Contacts::STATUS_SUBSCRIBE) {
            return 'contact_unsubscribed';
        }

        if ($this->paths->parsePhone((string) $contact->phone) === null) {
            return 'no_phone';
        }

        $location = $this->location($business, $followUp, $contact);

        if ($location === null) {
            return 'no_location';
        }

        if ($this->reviewLink($business, $location) === null) {
            return 'no_review_link';
        }

        if ($this->insideCooldown($business, $location, $contact, $now)) {
            return 'asked_recently';
        }

        return null;
    }

    /** @return array{0: string, 1: ?string, 2: ?SeoReviewRequest} */
    private function sendOne(Business $business, BusinessEventFollowUp $followUp, Carbon $now): array
    {
        $reason = $this->ineligibility($business, $followUp, $now);

        if ($reason !== null) {
            return [BusinessEventFollowUp::REVIEW_SKIPPED, $reason, null];
        }

        $contact = $this->contact($business, $followUp);
        $location = $this->location($business, $followUp, $contact);
        $phone = $this->paths->parsePhone((string) $contact->phone);
        $context = new LocationSendContext((int) $location->id, false);
        $path = $this->paths->resolveForLocation($business, $context);

        if (is_string($path)) {
            return [BusinessEventFollowUp::REVIEW_SKIPPED, mb_substr($path, 0, 64), null];
        }

        $sendData = [
            'business_id' => (int) $business->id,
            'user_id' => (int) $business->customer_id,
            'message' => self::message($business, $contact, (string) $this->reviewLink($business, $location)),
            'sms_type' => 'plain',
            'originator' => 'sender_id',
            'sender_id' => $path['originator'],
            'location_send_context' => $context,
            'managed_operation_key' => 'local-seo:review:'.$followUp->id,
        ];

        if ($path['sending_server'] !== null) {
            $sendData['sending_server'] = $path['sending_server'];
        }

        $validation = $this->campaigns->checkQuickSendValidation($sendData)->getData();

        if (($validation->status ?? 'error') !== 'success') {
            return [BusinessEventFollowUp::REVIEW_SKIPPED, 'sender_rejected', null];
        }

        $sendData['sender_id'] = $validation->sender_id;
        $sendData['sms_type'] = $validation->sms_type;
        $sendData['user'] = User::query()->find($validation->user_id);
        $sendData['country_code'] = $phone['country_code'];
        $sendData['recipient'] = $phone['recipient'];
        $sendData['region_code'] = $phone['region_code'];

        $campaign = new Campaigns();
        $campaign->business_id = (int) $business->id;

        $response = $this->campaigns->quickSend($campaign, $sendData)->getData();

        if (! in_array($response->status ?? 'error', ['success', 'info'], true)) {
            return [BusinessEventFollowUp::REVIEW_FAILED, 'send_failed', null];
        }

        $request = SeoReviewRequest::query()->create([
            'business_id' => $business->id,
            'business_location_id' => $location->id,
            'contact_id' => $contact->id,
            'crm_opportunity_id' => $followUp->source_type === BusinessEventFollowUp::SOURCE_OPPORTUNITY ? $followUp->source_id : null,
            'channel' => SeoReviewRequestChannel::Sms->value,
            'status' => SeoReviewRequestStatus::Requested->value,
            'requested_at' => now(),
            'created_by_user_id' => (int) $business->customer_id,
        ]);

        return [BusinessEventFollowUp::REVIEW_SENT, null, $request];
    }

    /** The one fixed wording: thanks, one plain ask, the link. No incentive, no rating prompt, no "only if you loved it". */
    public static function message(Business $business, Contacts $contact, string $link): string
    {
        $first = trim((string) $contact->getValueByTag('FIRST_NAME'));
        $greeting = $first === '' ? 'Hi' : 'Hi '.mb_substr($first, 0, 40);
        $name = trim((string) $business->name);

        return $greeting.', thank you for choosing '.($name === '' ? 'us' : $name).' for your event! '
            .'If you have a minute, we would really appreciate a Google review: '.$link;
    }

    private function contact(Business $business, BusinessEventFollowUp $followUp): ?Contacts
    {
        return $followUp->contact_id === null ? null : Contacts::query()
            ->whereKey($followUp->contact_id)->where('business_id', $business->id)->first();
    }

    private function location(Business $business, BusinessEventFollowUp $followUp, ?Contacts $contact): ?BusinessLocation
    {
        $id = $followUp->business_location_id ?? $contact?->location_id;

        $location = $id === null ? null : BusinessLocation::query()->where('business_id', $business->id)->find($id);

        return $location ?? $business->primaryLocation()->first();
    }

    private function reviewLink(Business $business, BusinessLocation $location): ?string
    {
        $url = DB::table('seo_location_review_links')
            ->where('business_id', $business->id)
            ->where('business_location_id', $location->id)
            ->value('review_url');

        $url = is_string($url) && trim($url) !== '' ? trim($url) : \App\Library\Business\BusinessLinks::reviewLink($business);

        return $url !== null && str_starts_with($url, 'https://') ? $url : null;
    }

    private function insideCooldown(Business $business, BusinessLocation $location, Contacts $contact, Carbon $now): bool
    {
        return SeoReviewRequest::query()
            ->where('business_id', $business->id)
            ->where('business_location_id', $location->id)
            ->where('contact_id', $contact->id)
            ->where('status', '!=', SeoReviewRequestStatus::Declined->value)
            ->where('requested_at', '>', $now->copy()->subDays($this->config->reviewRequestCooldownDays()))
            ->exists();
    }
}
