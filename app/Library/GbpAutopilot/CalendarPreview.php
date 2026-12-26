<?php

namespace App\Library\GbpAutopilot;

use App\Library\AgencySeo\ClientFacts;
use App\Library\AgencySeo\Content\ContentCalendar;
use App\Library\AgencySeo\Presets;
use App\Library\AgencySeo\TaskStatus;
use App\Library\GbpPublishing\GbpPublishDrafter;
use App\Library\GbpPublishing\GbpPublisher;
use App\Models\AgencySeoContent;
use App\Models\AgencySeoTask;
use App\Models\Business;
use App\Models\BusinessGoogleLocation;
use App\Models\GbpPublishItem;
use App\Models\Workspace;
use Illuminate\Support\Carbon;

/**
 * What the next 30 days would look like, before anything is switched on. Read-only: it saves no draft, queues nothing
 * and writes nothing to Google. The one call it can make, on request, reads current reviews to show reply wording.
 */
final class CalendarPreview
{
    public function __construct(private readonly ClientFacts $facts) {}

    /** @return array{posts: list<array<string, mixed>>, changes: list<array<string, mixed>>, replies: list<array<string, mixed>>, costs: list<array{0: string, 1: string}>} */
    public function build(Workspace $agency, Business $business): array
    {
        return [
            'posts' => $this->posts($agency, $business),
            'changes' => AgencySeoTask::query()->where('agency_workspace_id', $agency->id)->where('business_id', $business->id)
                ->where('action_type', 'gbp_profile')->where('status', TaskStatus::AwaitingApproval->value)->orderBy('id')->limit(20)->get()
                ->map(fn (AgencySeoTask $t): array => ['title' => $t->title, 'now' => $t->current_value['v'] ?? null, 'proposed' => $t->proposed_value['v'] ?? null])->all(),
            'replies' => GbpPublishItem::query()->where('business_id', $business->id)->where('kind', GbpPublishItem::KIND_REVIEW_REPLY)
                ->where('status', GbpPublishItem::STATUS_DRAFT)->latest('id')->limit(20)->get()
                ->map(fn (GbpPublishItem $i): array => ['rating' => (int) $i->review_rating, 'body' => (string) $i->body,
                    'review' => $i->review_excerpt, 'person' => ReviewTriage::reasons((int) $i->review_rating, (string) $i->review_excerpt) !== [], 'saved' => true])->all(),
            'costs' => $this->costs($agency, $business),
        ];
    }

    /**
     * Reply wording for reviews unanswered on Google right now. One read call; nothing is saved or sent.
     *
     * @return list<array<string, mixed>>
     */
    public function replyExamples(Workspace $agency, Business $business): array
    {
        $binding = BusinessGoogleLocation::query()->where('business_id', $business->id)->where('has_voice_of_merchant', true)->orderBy('id')->first();
        if ($binding === null) {
            return [];
        }
        $options = GbpSettings::options((int) $agency->id, (int) $business->id);
        $out = [];
        foreach (app(GbpPublisher::class)->recentReviews($binding) as $review) {
            if ($review->hasReply || $review->rating < 1) {
                continue;
            }
            $person = ReviewTriage::reasons($review->rating, $review->comment) !== [];
            $out[] = ['rating' => $review->rating, 'review' => mb_substr($review->comment, 0, 280), 'person' => $person, 'saved' => false,
                'body' => ReplyComposer::write((string) $business->name, $review->rating, GbpPublishDrafter::mentioned($business, $review->comment),
                    (string) $options['tone'], $options['signoff'], $person)];
        }

        return array_slice($out, 0, 10);
    }

    /** @return list<array<string, mixed>> planned posts, then the dates the calendar would still fill */
    private function posts(Workspace $agency, Business $business): array
    {
        $f = $this->facts->gather($business);
        $options = GbpSettings::options((int) $agency->id, (int) $business->id);
        $f['gbp_options'] = $options;
        $f['timezone'] = $business->timezone;
        $today = now((string) ($business->timezone ?: 'UTC'))->toDateString();
        $until = Carbon::parse($today)->addDays(30)->toDateString();
        $autopilot = GbpSettings::mode((int) $agency->id, (int) $business->id) === GbpSettings::AUTOPILOT && Authorizations::availableFor($agency);
        $link = PostLink::callToAction(PostLink::site($business), $business->phone, $options['tracking']);
        $row = function (string $date, string $body, ?int $preferred, string $state) use ($business, $autopilot, $link): array {
            $photo = MediaRights::forPost($business, $preferred, $autopilot);

            return ['date' => $date, 'body' => $body, 'state' => $state, 'cta' => $link[0], 'url' => $link[1],
                'photo' => $photo?->url(), 'photo_alt' => (string) $photo?->alt_text, 'problems' => PostGuard::problems($body)];
        };

        $planned = AgencySeoContent::query()->where('agency_workspace_id', $agency->id)->where('business_id', $business->id)
            ->where('type', 'gbp_post')->whereBetween('scheduled_for', [$today, $until])->orderBy('scheduled_for')->get();
        $queued = GbpPublishItem::query()->where('business_id', $business->id)
            ->whereIn('uid', $planned->pluck('published_ref')->filter()->map(fn ($ref): string => substr((string) $ref, 4)))->pluck('status', 'uid');
        $state = fn (AgencySeoContent $c): string => match ($queued[substr((string) $c->published_ref, 4)] ?? null) {
            GbpPublishItem::STATUS_PUBLISHED => 'Published',
            GbpPublishItem::STATUS_APPROVED, GbpPublishItem::STATUS_SENDING => 'Approved, waiting to go out',
            GbpPublishItem::STATUS_FAILED => 'Failed',
            default => 'Drafted',
        };
        $rows = $planned->map(fn (AgencySeoContent $c): array => $row(Carbon::parse($c->scheduled_for)->toDateString(), (string) $c->body,
            isset($c->meta['asset_id']) ? (int) $c->meta['asset_id'] : null, $state($c)))->all();

        $recent = AgencySeoContent::query()->where('business_id', $business->id)->where('type', 'gbp_post')
            ->where('scheduled_for', '>=', now()->subDays(ContentCalendar::NO_REPEAT_DAYS)->toDateString())->pluck('body')->all();
        $taken = $planned->pluck('slot_key')->flip();
        foreach (ContentCalendar::slots($f) as $spec) {
            if ($spec['type'] !== 'gbp_post' || isset($taken[$spec['key']])) {
                continue;
            }
            [$spec, $text] = ContentCalendar::post($f, $spec, $recent);
            if ($text === null) {
                continue;
            }
            $recent[] = $text['body'];
            $rows[] = $row($spec['date'], $text['body'], isset($spec['photo']['id']) ? (int) $spec['photo']['id'] : null, 'Would be drafted');
        }
        usort($rows, fn (array $a, array $b): int => $a['date'] <=> $b['date']);

        return $rows;
    }

    /** @return list<array{0: string, 1: string}> */
    private function costs(Workspace $agency, Business $business): array
    {
        $money = fn (int $micros): string => '$'.number_format($micros / 1_000_000, 2);
        $client = app(\App\Library\AgencySeo\AgencySeoContext::class)->clientSettings((int) $agency->id, (int) $business->id);
        $rows = [
            ['Google Business Profile API', '$0 (limited by quota)'],
            ['Posts and review replies from templates', '$0'],
            ['AI rewriting of drafts', config('agency_seo.ai_content.enabled') ? 'Switched on: paid, within the client\'s cap' : 'Off: $0'],
        ];
        if ($client->preset !== null && isset(Presets::all()[$client->preset])) {
            $estimate = app(Presets::class)->estimate($client->preset, (bool) $client->preset_ai);
            $rows[] = ['SEO preset "'.$client->preset.'" (rank checks, map scans, research), a month', $money((int) $estimate['total'])];
        } else {
            $rows[] = ['Rank checks and map scans', 'None chosen for this client: $0'];
        }

        return $rows;
    }
}
