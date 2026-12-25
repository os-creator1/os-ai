<?php

namespace App\Library\GbpAutopilot;

use App\Enums\GoogleBusinessProfile\GoogleConnectionProduct;
use App\Enums\GoogleBusinessProfile\GoogleConnectionState;
use App\Jobs\GoogleBusinessProfile\SweepGoogleBusinessProfileRefreshes;
use App\Library\AgencySeo\AgencySeoContext;
use App\Library\AgencySeo\ClientFacts;
use App\Library\AgencySeo\Gbp\ProfileAudit;
use App\Library\AgencySeo\Permissions;
use App\Library\GbpPublishing\GbpPublisher;
use App\Library\GbpPublishing\GbpPublishingEligibility;
use App\Models\AgencySeoContent;
use App\Models\Business;
use App\Models\BusinessGoogleConnection;
use App\Models\BusinessGoogleLocation;
use App\Models\GbpPublishItem;
use App\Models\Workspace;
use Illuminate\Support\Carbon;

/**
 * The one-client setup list: what is in place, what is missing, and what happens next. Read from stored records only.
 */
final class Readiness
{
    public function __construct(private readonly ClientFacts $facts, private readonly Authorizations $authorizations, private readonly Blockers $blockers) {}

    /** @return array{steps: list<array{label: string, ok: bool, note: string}>, blocking: list<string>, next: string, automatic: bool} */
    public function for(Workspace $agency, Business $business): array
    {
        $connection = BusinessGoogleConnection::query()->where('business_id', $business->id)->where('product', GoogleConnectionProduct::BusinessProfile->value)->latest('id')->first();
        $binding = BusinessGoogleLocation::query()->where('business_id', $business->id)->orderByDesc('has_voice_of_merchant')->orderBy('id')->first();
        $title = (string) (ProfileAudit::latest((int) $business->id)['profile']['title'] ?? '');
        $facts = $this->facts->gather($business);
        $mode = GbpSettings::mode((int) $agency->id, (int) $business->id);
        // Only authorizations that would hold at the moment of sending, and are not switched off by a permission.
        $context = app(AgencySeoContext::class);
        $granted = array_values(array_filter(array_keys(Authorizations::OPERATIONS), function (string $op) use ($agency, $business, $context): bool {
            $grant = $this->authorizations->active($agency, $business, $op);

            // The server switch is left to `automatic`: with it off, a good authorization must not look missing.
            return $grant !== null && $context->hasAuthority((int) $grant->granted_by_user_id, $agency)
                && $context->decision((int) $agency->id, (int) $business->id, $op === 'review_reply' ? 'review_reply' : 'gbp_post') !== Permissions::DISABLED;
        }));
        $photos = MediaRights::photos($business)->filter(fn ($a): bool => MediaRights::decision((int) $business->id, (int) $a->id)?->decision === 'approved')->count();
        $options = GbpSettings::options((int) $agency->id, (int) $business->id);
        $address = ChangeNotices::address((int) $agency->id, $business);
        $site = (string) PostLink::site($business);
        $city = (string) ($facts['locations'][0]['city'] ?? '');

        $step = fn (string $label, bool $ok, string $note): array => compact('label', 'ok', 'note');
        $steps = [
            $step('Google account connected', (bool) $connection?->isActive(), $connection?->isActive() ? 'Signed in.' : 'The business owner signs in with Google.'),
            $step('Business selected', $binding !== null, $binding === null ? 'Choose the matching Google location.' : ($title !== '' ? 'Google shows "'.$title.'".' : 'Location chosen; not read yet.')),
            $step('Profile verified', (bool) $binding?->has_voice_of_merchant, $binding?->has_voice_of_merchant ? 'Google accepts changes.' : 'Finish verification on Google.'),
            $step('Authorization', $mode !== GbpSettings::AUTOPILOT || $granted !== [], match (true) {
                $mode === GbpSettings::MANUAL => 'Manual mode: advice only, nothing is sent to Google.',
                $mode !== GbpSettings::AUTOPILOT => 'Assisted mode: you approve each item, so no standing authorization is needed.',
                $granted === [] => 'Authorize posts, photos or review replies.',
                default => 'Authorized: '.implode(', ', str_replace('_', ' ', $granted)).'.',
            }),
            $step('Service information', $facts['services'] !== [], $facts['services'] === [] ? 'Add at least one service.' : count($facts['services']).' recorded.'),
            $step('Business location', $city !== '', $city !== '' ? $city.($business->timezone ? ' ('.$business->timezone.')' : '') : 'Add the town or city.'),
            $step('Website', str_starts_with($site, 'https://'), str_starts_with($site, 'https://') ? $site : 'No https website: posts offer "Call now" instead.'),
            $step('Notification recipient', $address !== null, $address !== null ? $address : 'Add the business\'s own email for change notices.'),
            $step('Approved media', $photos > 0, $photos > 0 ? $photos.' '.($photos === 1 ? 'photo' : 'photos').' with recorded rights.' : 'Approve at least one photo.'),
            $step('Content schedule', true, $this->schedule($options)),
        ];
        $blocking = array_values(array_map(fn (array $b): string => $b['problem'], array_filter($this->blockers->for($agency, $business), fn (array $b): bool => $b['severity'] === 'blocking')));

        return ['steps' => $steps, 'blocking' => $blocking, 'next' => $this->next($agency, $business),
            'automatic' => $mode === GbpSettings::AUTOPILOT && $blocking === [] && $granted !== [] && Authorizations::enabled()];
    }

    private function schedule(array $options): string
    {
        $names = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
        $days = (array) $options['post_days'] !== [] ? array_map(fn ($d): string => $names[(int) $d], (array) $options['post_days']) : [$names[(int) $options['post_weekday']]];
        $every = (int) $options['post_every_weeks'];

        return ((array) $options['post_days'] !== [] ? '' : (int) $options['posts_per_week'].' a week from ').implode(', ', $days)
            .($every > 1 ? ', every '.$every.' weeks' : ', every week').'.';
    }

    private function next(Workspace $agency, Business $business): string
    {
        $context = app(AgencySeoContext::class);
        $binding = BusinessGoogleLocation::query()->where('business_id', $business->id)->where('has_voice_of_merchant', true)
            ->whereHas('connection', fn ($q) => $q->where('state', GoogleConnectionState::Active->value))->exists();
        $why = match (true) {
            $context->paused((int) $agency->id, (int) $business->id) => 'automation is paused.',
            GbpSettings::mode((int) $agency->id, (int) $business->id) === GbpSettings::MANUAL => 'Manual mode sends nothing to Google.',
            ! GbpPublisher::enabled() => 'publishing is switched off on this server.',
            ! $binding => 'there is no connected, verified Google location.',
            ! app(GbpPublishingEligibility::class)->allows($business) => 'the plan does not include Google Business Profile.',
            (new SweepGoogleBusinessProfileRefreshes)->breakerTripped() => 'Google calls are paused after repeated errors.',
            default => null,
        };
        if ($why !== null) {
            return 'Nothing: '.$why;
        }
        $waiting = GbpPublishItem::query()->where('business_id', $business->id)->where('status', GbpPublishItem::STATUS_APPROVED)->get()
            ->filter(fn (GbpPublishItem $item): bool => $context->maySend($item, $business))->count();
        if ($waiting > 0) {
            return $waiting.' approved '.($waiting === 1 ? 'item goes' : 'items go').' out on the next publishing run (every 10 minutes).';
        }
        $post = AgencySeoContent::query()->where('agency_workspace_id', $agency->id)->where('business_id', $business->id)->where('type', 'gbp_post')
            ->whereNull('published_at')->where('scheduled_for', '>=', now((string) ($business->timezone ?: 'UTC'))->toDateString())->orderBy('scheduled_for')->value('scheduled_for');

        return $post === null ? 'Nothing scheduled yet. The daily run drafts the next 30 days.'
            : 'Post dated '.Carbon::parse($post)->format('D j M').', once it is approved.';
    }
}
