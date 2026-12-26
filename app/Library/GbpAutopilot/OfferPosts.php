<?php

namespace App\Library\GbpAutopilot;

use App\Library\AgencySeo\AgencySeoContext;
use App\Library\AgencySeo\ClientRefresher;
use App\Library\AgencySeo\ExecutionRefused;
use App\Models\Business;
use App\Models\BusinessGoogleLocation;
use App\Models\GbpPublishItem;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Carbon;

/**
 * An offer or event post, typed in by a person: MotionGrove never makes one up. It becomes a draft in the publishing
 * queue and a task in the approval queue, and is never approved by Autopilot.
 */
final class OfferPosts
{
    public const TOPICS = ['OFFER' => 'Offer', 'EVENT' => 'Event'];

    public function __construct(private readonly AgencySeoContext $context) {}

    /**
     * @param  array{topic?: string, title?: string, body?: string, start?: string, end?: string, coupon?: ?string, terms?: ?string}  $input
     *
     * @throws ExecutionRefused
     */
    public function create(User $actor, Workspace $agency, Business $business, array $input): GbpPublishItem
    {
        $link = $this->context->relationship((int) $agency->id, $business);
        if ($link === null || ! $this->context->hasAuthority((int) $actor->id, $agency)) {
            throw new ExecutionRefused('This client is not managed by your agency.');
        }
        $binding = BusinessGoogleLocation::query()->where('business_id', $business->id)->where('has_voice_of_merchant', true)->orderBy('id')->first();
        if ($binding === null) {
            throw new ExecutionRefused('Connect and verify this business\'s Google profile first.');
        }
        $topic = (string) ($input['topic'] ?? '');
        $title = trim((string) ($input['title'] ?? ''));
        $body = trim((string) ($input['body'] ?? ''));
        if (! isset(self::TOPICS[$topic]) || $title === '' || mb_strlen($title) > 58) {
            throw new ExecutionRefused('Choose offer or event and give a title of up to 58 characters.');
        }
        try {
            $start = Carbon::createFromFormat('!Y-m-d', (string) ($input['start'] ?? ''));
            $end = Carbon::createFromFormat('!Y-m-d', (string) ($input['end'] ?? ''));
        } catch (\Throwable) {
            throw new ExecutionRefused('Give the start and end dates.');
        }
        if ($end->lt($start) || $end->lt(today()) || $end->gt(today()->addYear())) {
            throw new ExecutionRefused('The end date must be after the start, not in the past and within a year.');
        }
        $problems = array_merge(PostGuard::problems($body), mb_strlen($body) > GbpPublishItem::POST_MAX_CHARS ? ['Keep the text within 1500 characters.'] : []);
        if ($problems !== []) {
            throw new ExecutionRefused(implode(' ', $problems));
        }
        [$cta, $url] = PostLink::callToAction(PostLink::site($business), $business->phone, GbpSettings::options((int) $agency->id, (int) $business->id)['tracking']);

        $item = GbpPublishItem::create([
            'business_id' => $business->id, 'business_google_location_id' => $binding->id, 'kind' => GbpPublishItem::KIND_POST,
            'status' => GbpPublishItem::STATUS_DRAFT, 'source' => GbpPublishItem::SOURCE_MANUAL, 'body' => $body,
            'cta_type' => $topic === 'OFFER' ? null : $cta, 'cta_url' => $topic === 'OFFER' ? null : $url, 'topic_type' => $topic,
            'event' => ['title' => $title, 'start' => $start->toDateString(), 'end' => $end->toDateString(),
                'coupon' => mb_substr(trim((string) ($input['coupon'] ?? '')), 0, 58) ?: null,
                'terms' => mb_substr(trim((string) ($input['terms'] ?? '')), 0, 500) ?: null,
                'redeem_url' => $topic === 'OFFER' && str_starts_with((string) PostLink::site($business), 'https://') ? PostLink::tracked((string) PostLink::site($business), GbpSettings::options((int) $agency->id, (int) $business->id)['tracking']) : null],
        ]);
        $refresher = app(ClientRefresher::class);
        $refresher->sync($link, $business, $refresher->drafts($link, $business));

        return $item;
    }
}
