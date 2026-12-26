<?php

namespace App\Library\GuidedSetup\Activation;

use App\Enums\Forms\FormLifecycleState;
use App\Library\Calendar\BookingTypeManager;
use App\Library\Forms\FormManager;
use App\Library\GuidedSetup\Configure\AccountBuilder;
use App\Library\GuidedSetup\Configure\Ledger;
use App\Library\GuidedSetup\Configure\StepResult;
use App\Library\GuidedSetup\Connections\ConnectionGuide;
use App\Library\GuidedSetup\EventLog;
use App\Library\GuidedSetup\SessionManager;
use App\Models\AutomationWorkflow;
use App\Models\BookingType;
use App\Models\Form;
use App\Models\GuidedSetupArtifact;
use App\Models\GuidedSetupSession;
use App\Models\User;
use App\Models\Website;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Route;

/**
 * The last screen: what was prepared, what is ready, what is missing, what needs a sign-in, what costs money and
 * what could send messages. Only two things can be switched on from here, each by an explicit tick: the quote form
 * and appointment types. Everything that sends or publishes is switched on in its own screen.
 */
final class ActivationChecklist
{
    public function __construct(
        private readonly SessionManager $sessions,
        private readonly Ledger $ledger,
        private readonly ConnectionGuide $connections,
        private readonly FormManager $forms,
        private readonly BookingTypeManager $bookingTypes,
        private readonly EventLog $events,
    ) {
    }

    /** @return array{prepared: list<array>, missing: list<array>, approvals: list<array>, review: list<array>, connections: list<array>} */
    public function build(User $actor, GuidedSetupSession $session): array
    {
        $list = ['prepared' => [], 'missing' => [], 'approvals' => [], 'review' => [], 'connections' => $this->connections->cards($actor, $session)];
        $business = $session->business;

        if ($business === null || $business->workspace === null) {
            $list['missing'][] = $this->item('account', 'Your account has not been built yet.', null);

            return $list;
        }

        $params = ['workspaceUid' => $business->workspace->uid, 'businessUid' => $business->uid];
        $url = fn (?string $route) => $route !== null && Route::has($route) ? route($route, $params) : null;

        foreach (AccountBuilder::PARTS as $part => [$title, , $route]) {
            $result = ($session->results ?? [])[$part] ?? null;

            if ($result === null) {
                continue;
            }

            $row = $this->item($part, $title, $url($route), $result['detail']);

            if (in_array($result['status'], [StepResult::CREATED, StepResult::KEPT], true)) {
                $list['prepared'][] = $row;
            } elseif ($result['status'] !== StepResult::SKIPPED) {
                $list['missing'][] = $row + ['status' => $result['status']];
            }
        }

        if ($business->status->value !== 'active') {
            $list['missing'][] = $this->item('business_status', 'Your business is still a draft', $url('customer.workspaces.businesses.settings.show'), 'It becomes active once your plan is active and setup is complete.');
        }

        $form = Form::query()->where('business_id', $business->id)->find($this->ledger->recordId($business, 'form', 'quote'));

        if ($form !== null) {
            $list['approvals'][] = $this->item('form', 'Switch on your "'.$form->name.'" form', $url('customer.workspaces.businesses.forms.index'),
                'Anyone with its link or your website can send you an inquiry.') + ['done' => $form->lifecycle_state === FormLifecycleState::Active, 'public' => true, 'sends' => false];
        }

        foreach ($this->appointmentTypes($business->id) as $type) {
            $list['approvals'][] = $this->item('booking:'.$type->uid, 'Offer "'.$type->name.'" for booking', $url('customer.workspaces.businesses.calendar.index'),
                $type->duration_minutes.' minutes. People with your booking link can book it, and they receive booking confirmations.') + ['done' => (bool) $type->is_active, 'public' => true, 'sends' => true];
        }

        $drafts = AutomationWorkflow::query()->where('business_id', $business->id)
            ->whereIn('id', GuidedSetupArtifact::query()->where('business_id', $business->id)->where('artifact_type', 'workflow')->pluck('record_id'))
            ->whereNull('published_version_id')->count();

        if ($drafts > 0) {
            $list['review'][] = $this->item('workflows', 'Review and publish your follow-up workflows', $url('customer.workspaces.businesses.automations.workflows.index'),
                $drafts.' draft'.($drafts === 1 ? '' : 's').'. Publishing one lets it email or text customers; texts use your usage balance.') + ['sends' => true];
        }

        if ($this->ledger->has($business, 'contract', 'agreement')) {
            $list['review'][] = $this->item('contract', 'Finish your contract draft', $url('customer.workspaces.businesses.documents.index'),
                'Fill in anything in [brackets] and have it checked before sending it to anyone.') + ['sends' => false];
        }

        $website = Website::query()->where('business_id', $business->id)->first();

        if ($website !== null && $this->ledger->has($business, 'website', 'draft')) {
            $list['review'][] = $this->item('website', 'Review and publish your website draft', $url('customer.workspaces.businesses.website.show'),
                'Nothing is public until you publish it.') + ['sends' => false, 'public' => true];
        }

        return $list;
    }

    /**
     * Switch on exactly the ticked items.
     *
     * @param  list<string>  $keys
     * @return int how many were switched on
     */
    public function approve(User $actor, GuidedSetupSession $session, array $keys): int
    {
        if (! $this->sessions->canAccess($actor, $session) || $session->business === null) {
            throw new AuthorizationException('That setup is not available.');
        }

        $business = $session->business;
        $allowed = collect($this->build($actor, $session)['approvals'])->where('done', false)->pluck('key')->all();
        $done = 0;

        foreach (array_intersect($keys, $allowed) as $key) {
            if ($key === 'form') {
                $form = Form::query()->where('business_id', $business->id)->findOrFail($this->ledger->recordId($business, 'form', 'quote'));
                $this->forms->activate($business, $form);
            } else {
                $type = $this->appointmentTypes($business->id)->firstWhere('uid', substr($key, strlen('booking:')));
                $this->bookingTypes->setActive($type, true);
            }

            $this->events->record($session, 'approved', ['item' => explode(':', $key)[0]], (int) $actor->id);
            $done++;
        }

        if ($done > 0 && $session->first_action_at === null) {
            $session->forceFill(['first_action_at' => now()])->save();
        }

        return $done;
    }

    public function finish(User $actor, GuidedSetupSession $session): void
    {
        if (! $this->sessions->canAccess($actor, $session) || $session->configured_at === null) {
            throw new AuthorizationException('Build your account before finishing.');
        }

        if ($session->status !== GuidedSetupSession::ACTIVATED) {
            $session->forceFill(['status' => GuidedSetupSession::ACTIVATED, 'step' => 'activate', 'activated_at' => now()])->save();
            $this->events->once($session, 'activated');
        }
    }

    private function appointmentTypes(int $businessId)
    {
        $ids = GuidedSetupArtifact::query()->where('business_id', $businessId)->where('artifact_type', 'booking_type')->pluck('record_id');

        return BookingType::query()->whereIn('id', $ids)
            ->whereIn('business_location_id', \App\Models\BusinessLocation::query()->where('business_id', $businessId)->select('id'))
            ->orderBy('id')->get();
    }

    private function item(string $key, string $title, ?string $url, string $detail = ''): array
    {
        return ['key' => $key, 'title' => $title, 'url' => $url, 'detail' => $detail];
    }
}
