<?php

namespace App\Http\Controllers\Customer\Concerns;

use App\Library\AgencySeo\ActivityLog;
use App\Library\AgencySeo\AgencySeoContext;
use App\Library\AgencySeo\AgencyView;
use App\Library\AgencySeo\ExecutionRefused;
use App\Library\AgencySeo\Gbp\ProfileAudit;
use App\Library\AgencySeo\Gbp\ProfileWriter;
use App\Library\AgencySeo\TaskStatus;
use App\Library\GbpAutopilot\Authorizations;
use App\Library\GbpAutopilot\Blockers;
use App\Library\GbpAutopilot\ChangeRequests;
use App\Library\GbpAutopilot\GbpSettings;
use App\Library\GbpAutopilot\Insights;
use App\Library\GbpAutopilot\MediaRights;
use App\Library\GbpAutopilot\OfferPosts;
use App\Library\GbpAutopilot\Readiness;
use App\Library\GbpAutopilot\ProfileHistory;
use App\Library\GbpPublishing\GbpPublisher;
use App\Models\AgencySeoContent;
use App\Models\AgencySeoTask;
use App\Models\Business;
use App\Models\GbpAutopilotAuthorization;
use App\Models\GbpMediaApproval;
use App\Models\GbpProfileChange;
use App\Models\GbpPublishItem;
use App\Models\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * One business's Google profile screen and its actions, for a managing workspace: an agency for a client, or a business
 * for itself. The caller has already checked that the actor may manage this business from that workspace.
 */
trait ManagesGbpProfile
{
    /** @return array<string, mixed> what customer.gbp._profile shows */
    protected function profileData(Workspace $agency, Business $business): array
    {
        $insights = app(Insights::class);
        $audit = ProfileAudit::latest((int) $business->id);

        return [
            'business' => $business,
            'mode' => GbpSettings::mode((int) $agency->id, (int) $business->id),
            'options' => GbpSettings::options((int) $agency->id, (int) $business->id),
            'grants' => collect(array_keys(Authorizations::OPERATIONS))->mapWithKeys(fn (string $op) => [$op => app(Authorizations::class)->active($agency, $business, $op)]),
            'paused' => app(AgencySeoContext::class)->paused((int) $agency->id, (int) $business->id),
            'isOwner' => app(AgencySeoContext::class)->maySpend(Auth::user(), $agency),
            'autopilotAvailable' => Authorizations::availableFor($agency),
            'readiness' => app(Readiness::class)->for($agency, $business),
            'audit' => $audit,
            'completeness' => $insights->completeness($business),
            'missingPhotos' => $insights->missingPhotoCategories($business),
            'attributes' => $insights->unsetAttributes($business),
            'compare' => $insights->competitors($agency, $business),
            'changes' => GbpProfileChange::query()->where('business_id', $business->id)
                ->where('detected_at', '>=', now()->subDays(ProfileHistory::days()))->latest('detected_at')->latest('id')->limit(40)->get(),
            'items' => GbpPublishItem::query()->where('business_id', $business->id)->whereIn('status', ['approved', 'sending', 'published', 'failed'])
                ->latest('updated_at')->limit(15)->get(),
            'photos' => MediaRights::photos($business),
            'media' => GbpMediaApproval::query()->where('business_id', $business->id)->get()->keyBy('website_asset_id'),
                    'blockers' => app(Blockers::class)->for($agency, $business),
            'guided' => $insights->guided($business),
        ];
    }

    protected function saveSettings(Request $request, Workspace $agency, Business $business): RedirectResponse
    {
        $mode = $request->validate(['mode' => ['required', 'in:manual,assisted,autopilot']])['mode'];
        $options = $this->options($request);

        return $this->attempt(function () use ($agency, $business, $mode, $options) {
            if ($mode === GbpSettings::AUTOPILOT && ! Authorizations::availableFor($agency)) {
                throw new ExecutionRefused(Authorizations::NOT_AVAILABLE);
            }
            if ($mode === GbpSettings::AUTOPILOT && ! app(AgencySeoContext::class)->maySpend(Auth::user(), $agency)) {
                throw new ExecutionRefused('Only the agency owner can turn Autopilot on.');
            }
            $this->setMode($agency, $business, $mode, $options);

            return 'Saved.';
        });
    }

    protected function grantOperation(Request $request, Workspace $agency, Business $business): RedirectResponse
    {
        $input = $request->validate(['operation' => ['required', 'in:'.implode(',', array_keys(Authorizations::OPERATIONS))],
            'limit' => ['required', 'integer', 'min:1', 'max:30'], 'consent_note' => ['required', 'string', 'max:300'], 'confirmed' => ['accepted']]);

        return $this->attempt(function () use ($agency, $business, $input) {
            app(Authorizations::class)->grant(Auth::user(), $agency, $business, $input['operation'], (int) $input['limit'], $input['consent_note']);

            return 'Authorized. It runs only while this client is in Autopilot mode.';
        });
    }

    protected function revokeOperation(Request $request, Workspace $agency, Business $business): RedirectResponse
    {
        $operation = $request->validate(['operation' => ['nullable', 'in:'.implode(',', array_keys(Authorizations::OPERATIONS))]])['operation'] ?? null;
        app(Authorizations::class)->revoke(Auth::user(), $agency, $business, $operation, 'Removed by the agency.');

        return back()->with(['status' => 'success', 'message' => 'Stopped. Anything not yet sent is back in the approval queue.']);
    }

    protected function requestChange(Request $request, Workspace $agency, Business $business): RedirectResponse
    {
        $changes = app(ChangeRequests::class);
        $input = $request->validate([
            'field' => ['required', 'in:hours,special_hours,gbp_description,websiteUri,phone,category,primary_category,appointment,attributes,service_area'],
            'value' => ['nullable', 'string', 'max:2000'],
            'confirmed' => ['exclude_unless:field,primary_category', 'accepted'],
            'attributes' => ['array', 'max:60'], 'attributes.*' => ['nullable', 'in:0,1'],
            'places' => ['array', 'max:25'], 'places.*.name' => ['nullable', 'string', 'max:120'], 'places.*.place_id' => ['nullable', 'string', 'max:200'],
            'days' => ['array'], 'days.*' => ['string', 'in:monday,tuesday,wednesday,thursday,friday,saturday,sunday'],
            'date' => ['nullable', 'date_format:Y-m-d'], 'closed' => ['nullable', 'boolean'],
            'open' => ['nullable', 'date_format:H:i'], 'close' => ['nullable', 'date_format:H:i'],
        ]);

        return $this->attempt(function () use ($request, $agency, $business, $changes, $input) {
            $period = $request->boolean('closed') ? [] : [['open' => $input['open'] ?? null, 'close' => $input['close'] ?? null]];
            $value = match ($input['field']) {
                'hours' => array_fill_keys($input['days'] ?? [], $period),
                'special_hours' => [['date' => $input['date'] ?? '', 'closed' => $request->boolean('closed'), 'open' => $input['open'] ?? null, 'close' => $input['close'] ?? null]],
                // Only the attributes someone actually chose; the rest stay as they are.
                'attributes' => array_map('boolval', array_filter((array) ($input['attributes'] ?? []), fn ($v) => $v !== null && $v !== '')),
                'service_area' => array_values((array) ($input['places'] ?? [])),
                default => (string) ($input['value'] ?? ''),
            };
            $changes->request(Auth::user(), $agency, $business, $input['field'], $value);

            return 'Prepared. Check the before and after in Approvals; Google has not been changed.';
        });
    }

    protected function restoreChange(Workspace $agency, Business $business, string $changeUid): RedirectResponse
    {

        return $this->attempt(function () use ($agency, $business, $changeUid) {
            app(ChangeRequests::class)->restore(Auth::user(), $agency, $business, $changeUid);

            return 'The earlier value is waiting in Approvals. Google has not been changed.';
        });
    }

    protected function acknowledgeChange(Business $business, string $changeUid): RedirectResponse
    {
        GbpProfileChange::query()->where('business_id', $business->id)->where('uid', $changeUid)->update(['status' => 'acknowledged']);

        return back()->with(['status' => 'success', 'message' => 'Marked as checked.']);
    }

    protected function createOffer(Request $request, Workspace $agency, Business $business): RedirectResponse
    {
        $input = $request->validate(['topic' => ['required', 'string'], 'title' => ['required', 'string', 'max:58'], 'body' => ['required', 'string', 'max:1500'],
            'start' => ['required', 'date_format:Y-m-d'], 'end' => ['required', 'date_format:Y-m-d'],
            'coupon' => ['nullable', 'string', 'max:58'], 'terms' => ['nullable', 'string', 'max:500']]);

        return $this->attempt(function () use ($agency, $business, $input) {
            app(OfferPosts::class)->create(Auth::user(), $agency, $business, $input);

            return 'Saved. It is waiting in Approvals.';
        });
    }

    protected function decideMedia(Request $request, Business $business): RedirectResponse
    {
        $input = $request->validate(['asset' => ['required', 'integer'], 'decision' => ['required', 'in:approved,excluded'],
            'category' => ['required', 'in:'.implode(',', array_keys(MediaRights::CATEGORIES))]]);

        return $this->attempt(function () use ($business, $input) {
            app(MediaRights::class)->decide(Auth::user(), $business, (int) $input['asset'], $input['decision'], $input['category']);

            return 'Saved.';
        });
    }

    private function setMode(Workspace $agency, Business $business, string $mode, ?array $options = null): void
    {
        $before = GbpSettings::mode((int) $agency->id, (int) $business->id);
        GbpSettings::save((int) $agency->id, (int) $business->id, $mode, $options, (int) Auth::id());
        // Leaving Autopilot takes back what it approved and has not sent.
        if ($before === GbpSettings::AUTOPILOT && $mode !== GbpSettings::AUTOPILOT) {
            app(Authorizations::class)->revoke(Auth::user(), $agency, $business, null, 'Mode changed to '.$mode.'.');
        }
        if ($before !== $mode) {
            ActivityLog::record((int) $agency->id, (int) $business->id, 'settings', $business->name.' is now in '.GbpSettings::MODES[$mode].' mode.',
                ['actor_user_id' => Auth::id(), 'trigger' => 'manual']);
        }
    }

    /** @return array<string, mixed> validated post and reply preferences */
    private function options(Request $request): array
    {
        $input = $request->validate([
            'tone' => ['required', 'in:'.implode(',', array_keys(GbpSettings::TONES))], 'signoff' => ['nullable', 'string', 'max:60'],
            'posts_per_week' => ['required', 'integer', 'min:1', 'max:3'], 'post_weekday' => ['required', 'integer', 'min:0', 'max:6'],
            'post_templates' => ['nullable', 'string', 'max:6000'], 'post_every_weeks' => ['nullable', 'in:1,2,4'],
            'post_days' => ['nullable', 'array', 'max:3'], 'post_days.*' => ['integer', 'min:0', 'max:6'], 'notice_email' => ['nullable', 'email', 'max:190'],
            'utm_source' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9_.-]*$/'], 'utm_medium' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9_.-]*$/'],
            'utm_campaign' => ['nullable', 'string', 'max:60', 'regex:/^[A-Za-z0-9_.-]*$/'],
        ]);

        // Only a client's own form carries the notice address; an agency-wide default never does.
        return ($request->has('notice_email') ? ['notice_email' => trim((string) ($input['notice_email'] ?? '')) ?: null] : []) + [
            'post_every_weeks' => (int) ($input['post_every_weeks'] ?? 1),
            'post_days' => array_values(array_unique(array_map('intval', (array) ($input['post_days'] ?? [])))),
            'tone' => $input['tone'], 'signoff' => trim((string) ($input['signoff'] ?? '')) ?: null,
            'posts_per_week' => (int) $input['posts_per_week'], 'post_weekday' => (int) $input['post_weekday'],
            // One approved template per line.
            'post_templates' => array_values(array_slice(array_filter(array_map('trim', preg_split('/\R/', (string) ($input['post_templates'] ?? '')) ?: [])), 0, 12)),
            'tracking' => array_filter(['utm_source' => $input['utm_source'] ?? '', 'utm_medium' => $input['utm_medium'] ?? '', 'utm_campaign' => $input['utm_campaign'] ?? '']),
        ];
    }

    private function attempt(\Closure $action): RedirectResponse
    {
        try {
            return back()->with(['status' => 'success', 'message' => $action()]);
        } catch (ExecutionRefused $e) {
            return back()->withInput()->with(['status' => 'error', 'message' => $e->getMessage()]);
        }
    }
}
