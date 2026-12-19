<?php

namespace App\Library\Crm;

use App\Enums\Crm\CrmContactStatus;
use App\Enums\Crm\CrmOpportunityHistoryEvent;
use App\Enums\Crm\CrmOpportunityStatus;
use App\Enums\Entitlement\PlatformFeature;
use App\Enums\Catalog\CatalogItemLifecycleState;
use App\Library\Calendar\CalendarScheduleService;
use App\Library\Contacts\ContactDirectory;
use App\Library\Contacts\ContactEmailIdentity;
use App\Library\Entitlement\EntitlementManager;
use App\Library\Forms\FormAnswerPresenter;
use App\Library\Workspace\LocationAccessGuard;
use App\Models\Appointment;
use App\Models\Business;
use App\Models\BusinessDocument;
use App\Models\CatalogItem;
use App\Models\ChatBox;
use App\Models\Contacts;
use App\Models\CrmOpportunity;
use App\Models\CrmOpportunityNote;
use App\Models\CrmPipeline;
use App\Models\CrmPipelineStage;
use App\Models\FormSubmission;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * Everything the CRM opportunity detail page shows besides the deal row itself,
 * derived from existing records only: the stage strip, the deterministic
 * "next step", the originating form submission, the activity timeline and the
 * contact action links. Nothing here writes, and nothing is invented: an event
 * appears only when a history row, note, submission, document or appointment exists.
 */
class CrmOpportunityDetail
{
    public function __construct(
        private readonly ContactDirectory $contacts,
        private readonly CrmOpportunityService $service,
        private readonly EntitlementManager $entitlements,
    ) {
    }

    /** @return array<string, mixed> */
    public function build(Business $business, string $workspaceUid, string $businessUid, CrmOpportunity $opportunity, CrmPipeline $pipeline, CrmPipelineStage $stage, bool $canManage): array
    {
        $userId = (int) Auth::id();
        $scope = [$workspaceUid, $businessUid];

        $contactModel = $opportunity->contact_id === null ? null : $this->contacts->findForBusiness($business, (string) Contacts::query()->where('business_id', $business->id)->whereKey($opportunity->contact_id)->value('uid'), $userId);
        $contact = $contactModel === null ? null : ($this->contacts->summaries($business, [(int) $contactModel->id], $userId)[(int) $contactModel->id] ?? null);

        $name = $contact === null ? $opportunity->title : (string) ($contact['name'] ?? $contact['phone']);
        $submission = $this->submission($business, $opportunity);
        [$packages, $packagesTruncated] = $this->packageChoices($business, $opportunity);

        return [
            'name' => $name,
            'initials' => self::initials($name),
            'contact' => $contact,
            'contactModel' => $contactModel,
            'contactTags' => $contactModel === null ? [] : (app(TagManager::class)->tagsByContact($business, [(int) $contactModel->id])[(int) $contactModel->id] ?? []),
            'links' => $this->links($business, $scope, $opportunity, $contactModel, $contact, $canManage),
            'stageStrip' => $this->stageStrip($opportunity, $stage, $pipeline),
            'nextStep' => $this->nextStep($opportunity, $stage, $contact !== null, $submission !== null),
            'form' => $submission === null ? null : $this->formCard($business, $scope, $submission, $contactModel, $contact),
            'owners' => $this->service->eligibleOwners((int) $business->id),
            'packages' => $packages,
            'packagesTruncated' => $packagesTruncated,
            'timeline' => $this->timeline($business, $opportunity, $submission),
            'currencySymbol' => self::symbol($opportunity->currency_code ?: $business->currency_code),
        ];
    }

    public static function initials(string $name): string
    {
        $words = preg_split('/\s+/u', trim((string) preg_replace('/[^\p{L}\p{N}\s]/u', '', $name)), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return $words === [] ? '#' : mb_strtoupper(mb_substr($words[0], 0, 1) . (count($words) > 1 ? mb_substr(end($words), 0, 1) : ''));
    }

    public static function symbol(?string $currency): string
    {
        return match (strtoupper((string) $currency)) {
            'USD', 'CAD', 'AUD', 'NZD', 'MXN' => '$',
            'EUR' => '€',
            'GBP' => '£',
            'JPY', 'CNY' => '¥',
            default => $currency ? strtoupper($currency) : '$',
        };
    }

    /** "just now", "5 min", "3 hr", "2 d" — the real time since the deal entered its stage. */
    public static function duration(?CarbonInterface $since): ?string
    {
        if ($since === null) {
            return null;
        }

        $minutes = max(0, (int) $since->diffInMinutes(now(), true));

        return match (true) {
            $minutes < 1 => 'just now',
            $minutes < 60 => $minutes . ' min here',
            $minutes < 1440 => intdiv($minutes, 60) . ' hr here',
            default => intdiv($minutes, 1440) . ' d here',
        };
    }

    /** @return array{stages: Collection<int, CrmPipelineStage>, archivedCurrent: bool, durationLabel: ?string} */
    private function stageStrip(CrmOpportunity $opportunity, CrmPipelineStage $stage, CrmPipeline $pipeline): array
    {
        return [
            'stages' => $pipeline->activeStages()->get(),
            'archivedCurrent' => $stage->isArchived(),
            'durationLabel' => self::duration($opportunity->stage_entered_at),
        ];
    }

    /**
     * One deterministic recommendation from the deal's own state. No scoring, no AI.
     *
     * @return array{badge: string, tone: string}
     */
    private function nextStep(CrmOpportunity $opportunity, CrmPipelineStage $stage, bool $hasContact, bool $fromForm): array
    {
        if ($opportunity->status === CrmOpportunityStatus::Won) {
            return ['badge' => 'Won · nothing left to do', 'tone' => 'g'];
        }

        if ($opportunity->status === CrmOpportunityStatus::Lost) {
            return ['badge' => 'Closed as lost', 'tone' => 'nn'];
        }

        if (! $hasContact) {
            return ['badge' => 'No contact linked', 'tone' => 'nn'];
        }

        if ($opportunity->contact_status === CrmContactStatus::NoContact) {
            return ['badge' => 'New lead · reply fast', 'tone' => 'a'];
        }

        if ($opportunity->value_minor === null) {
            return ['badge' => 'In contact · send a quote', 'tone' => 'bl'];
        }

        return ['badge' => 'In ' . $stage->name . ' · keep it moving', 'tone' => 'bl'];
    }

    /** @return array<string, mixed> */
    private function links(Business $business, array $scope, CrmOpportunity $opportunity, ?Contacts $contactModel, ?array $contact, bool $canManage): array
    {
        $links = ['profile' => null, 'text' => null, 'textSnippets' => null, 'email' => null, 'emailTitle' => null, 'call' => null, 'tel' => null, 'quote' => null, 'book' => null, 'browserCalling' => null];

        if ($contactModel === null || $contact === null) {
            return $links;
        }

        $userId = (int) Auth::id();
        $workspace = $business->workspace;
        $links['profile'] = route('customer.workspaces.businesses.people.show', [...$scope, $contact['uid']]);
        $links['tel'] = $contact['phone'] ? 'tel:' . preg_replace('/[^\d+]/', '', (string) $contact['phone']) : null;

        $canConverse = Gate::allows('chat_box') && $this->allowed($workspace, $business, PlatformFeature::Conversations);

        if ($canConverse) {
            $box = $this->conversationFor($business, $contactModel);
            $links['text'] = $box !== null
                ? route('customer.workspaces.businesses.conversations.index', [...$scope, 'open' => (string) $box->uid])
                : route('customer.workspaces.businesses.conversations.new', $scope);
            $links['textSnippets'] = $box !== null
                ? route('customer.workspaces.businesses.conversations.index', [...$scope, 'open' => (string) $box->uid, 'snippets' => 1])
                : null;

            $status = app(ContactEmailIdentity::class)->status($contactModel);
            $connected = app(\App\Library\BusinessEmail\BusinessEmailAccountManager::class)->findForBusiness($business)?->isActive() === true;
            $mayCompose = Gate::allows('view_contact');

            if ($status['state'] === ContactEmailIdentity::STATE_VALID && $mayCompose && $connected) {
                $links['email'] = route('customer.workspaces.businesses.conversations.index', [...$scope, 'channel' => 'email', 'compose' => (string) $contact['uid']]);
            } elseif ($status['state'] === ContactEmailIdentity::STATE_VALID && $mayCompose) {
                $links['email'] = route('customer.workspaces.businesses.email.show', $scope);
                $links['emailTitle'] = 'Connect your business email to send';
            } else {
                $links['email'] = $links['profile'];
                $links['emailTitle'] = $status['state'] === 'none' ? 'Add an email address first' : 'Fix the stored email first';
            }
        }

        $links['browserCalling'] = $this->browserCalling($business, $scope);

        if ($canManage && $this->allowed($workspace, $business, PlatformFeature::Calendar)) {
            $locations = app(CalendarScheduleService::class)->accessibleLocations($business, $userId);
            $location = $contactModel->location_id !== null
                ? $locations->firstWhere('id', (int) $contactModel->location_id)
                : ($locations->count() === 1 ? $locations->first() : null);

            if ($location !== null) {
                $links['book'] = route('customer.workspaces.businesses.calendar.appointments.create', [...$scope, $location->uid]) . '?contact=' . urlencode((string) $contact['uid'])
                    . '&opportunity=' . urlencode((string) $opportunity->uid);
            }
        }

        if ($canManage && $opportunity->location_id !== null && $contactModel->location_id !== null
            && (int) $contactModel->location_id === (int) $opportunity->location_id
            && Gate::allows('payments_contracts') && $this->allowed($workspace, $business, PlatformFeature::PaymentsContracts)) {
            $links['quote'] = route('customer.workspaces.businesses.documents.store', $scope);
        }

        return $links;
    }

    /** Same availability rules as the Contacts page: live voice only, for a user who may place calls. */
    private function browserCalling(Business $business, array $scope): ?array
    {
        if (! (bool) config('messaging.voice.customer_calls.enabled')
            || ! (bool) config('messaging.voice.browser.enabled')
            || config('services.telnyx.mode') !== 'live'
            || ! app(\App\Library\Voice\CallingAuthority::class)->mayCall(Auth::user(), $business)) {
            return null;
        }

        return [
            'inbound' => app(\App\Library\Voice\Inbound\InboundCallingSurface::class)->inboundUrls($scope[0], $business, Auth::user()),
            'sessionUrl' => route('customer.workspaces.businesses.calls.browser-session', $scope),
            'placeUrl' => route('customer.workspaces.businesses.calls.store', $scope),
            'statusUrl' => route('customer.workspaces.businesses.calls.show', [...$scope, '__CALL__']),
            'hangupUrl' => route('customer.workspaces.businesses.calls.hangup', [...$scope, '__CALL__']),
            'wrapupUrl' => route('customer.workspaces.businesses.calls.wrapup', [...$scope, '__CALL__']),
            'numbersUrl' => route('customer.workspaces.businesses.calls.numbers', $scope),
        ];
    }

    private function allowed(?\App\Models\Workspace $workspace, Business $business, PlatformFeature $feature): bool
    {
        if ($workspace === null) {
            return false;
        }

        try {
            return $this->entitlements->decide($workspace, $business, $feature->value, (int) Auth::id())->allowed;
        } catch (Throwable) {
            return false;
        }
    }

    private function conversationFor(Business $business, Contacts $contact): ?ChatBox
    {
        $phone = \App\Library\Business\Migration\ChatBoxBusinessBackfillV1::normalizeCounterparty((string) $contact->phone);

        if ($phone === '') {
            return null;
        }

        $query = ChatBox::query()
            ->where('business_id', $business->id)
            ->where('to', 'like', '%' . $phone);

        // Only conversations at Locations this viewer may reach: the same scope the Conversations list applies.
        app(CrmLocationScope::class)->restrict($query, $business, (int) Auth::id(), 'location_id');

        return $query
            ->orderByDesc('updated_at')
            ->get()
            ->first(fn (ChatBox $box) => \App\Library\Business\Migration\ChatBoxBusinessBackfillV1::normalizeCounterparty((string) $box->to) === $phone);
    }

    private function submission(Business $business, CrmOpportunity $opportunity): ?FormSubmission
    {
        $submission = FormSubmission::query()
            ->where('business_id', $business->id)
            ->where('crm_opportunity_id', $opportunity->id)
            ->with(['version', 'form:id,uid,name', 'location'])
            ->orderBy('id')
            ->first();

        if ($submission === null) {
            return null;
        }

        $location = $submission->location;

        return $location !== null && (int) $location->business_id === (int) $business->id
            && app(LocationAccessGuard::class)->userCanAccessLocation((int) Auth::id(), $location) ? $submission : null;
    }

    /** @return array<string, mixed> */
    private function formCard(Business $business, array $scope, FormSubmission $submission, ?Contacts $contactModel, ?array $contact): array
    {
        $fields = collect($submission->version?->fields ?? [])->filter(fn ($f) => is_array($f) && isset($f['key'], $f['type']) && (\App\Enums\Forms\FormFieldType::tryFrom((string) $f['type'])?->isInput() ?? false));
        $rows = [];
        $phone = ($contact['phone'] ?? null) ? \App\Library\Contacts\ContactPhone::pretty((string) $contact['phone']) : null;
        $email = $contactModel === null ? null : app(ContactEmailIdentity::class)->status($contactModel)['email'];
        $longRows = [];

        foreach ($fields as $field) {
            // The contact's name is already the page heading.
            if (! empty($field['contact_name']) || ! empty($field['contact_part'])) {
                continue;
            }

            $value = FormAnswerPresenter::display($field, $submission->values[$field['key']] ?? null);

            if ($value === '') {
                continue;
            }

            if ($field['type'] === 'phone') {
                $phone ??= $value;
            } elseif ($field['type'] === 'email') {
                $email ??= $value;
            } elseif ($field['type'] === 'textarea') {
                $longRows[] = ['label' => (string) ($field['label'] ?? 'Message'), 'value' => $value, 'long' => true];
            } else {
                $rows[] = ['label' => (string) ($field['label'] ?? $field['key']), 'value' => $value, 'long' => false];
            }
        }

        $head = [];
        if ($phone) {
            $head[] = ['label' => 'Phone', 'value' => (string) $phone, 'long' => false];
        }
        if ($email) {
            $head[] = ['label' => 'Email', 'value' => (string) $email, 'long' => false];
        }

        $canView = Gate::allows('forms') && $this->allowed($business->workspace, $business, PlatformFeature::Forms);

        return [
            'title' => (string) ($submission->form?->name ?? 'form'),
            'rows' => array_slice([...$head, ...$rows, ...$longRows], 0, 14),
            'url' => $canView ? route('customer.workspaces.businesses.forms.submissions.show', [...$scope, $submission->uid]) : null,
        ];
    }

    public const PACKAGE_PICKER_LIMIT = 200;

    private function activePackages(Business $business): \Illuminate\Database\Eloquent\Builder
    {
        return CatalogItem::query()
            ->where('business_id', $business->id)
            ->where('type', 'package')
            ->where('lifecycle_state', CatalogItemLifecycleState::Active->value);
    }

    /**
     * The picker's options: the first PACKAGE_PICKER_LIMIT active packages plus, always, the deal's own package
     * (fetched on its own, so it is shown and selected however many packages the Business has). The flag says
     * whether more active packages exist than are listed, so the page offers a search.
     *
     * @return array{0: Collection<int, CatalogItem>, 1: bool}
     */
    private function packageChoices(Business $business, CrmOpportunity $opportunity): array
    {
        $list = $this->activePackages($business)->orderBy('position')->orderBy('name')->limit(self::PACKAGE_PICKER_LIMIT + 1)->get();
        $truncated = $list->count() > self::PACKAGE_PICKER_LIMIT;
        $list = $list->take(self::PACKAGE_PICKER_LIMIT);

        if ($opportunity->catalog_item_id !== null && ! $list->contains('id', $opportunity->catalog_item_id)) {
            $current = CatalogItem::query()->where('business_id', $business->id)->where('type', 'package')->whereKey($opportunity->catalog_item_id)->first();

            if ($current !== null) {
                $list->prepend($current);
            }
        }

        return [$list->values(), $truncated];
    }

    /**
     * @return array<int, array<string, mixed>> newest first
     */
    private function timeline(Business $business, CrmOpportunity $opportunity, ?FormSubmission $submission): array
    {
        $entries = [];

        $history = $opportunity->history()->with('actor:id,first_name,last_name')->limit(200)->get();

        foreach ($history as $h) {
            $entries[] = $this->historyEntry($h);
        }

        $changes = \App\Models\CrmOpportunityFieldChange::query()
            ->where('business_id', $business->id)
            ->where('opportunity_id', $opportunity->id)
            ->with('actor:id,first_name,last_name')
            ->orderByDesc('id')
            ->limit(200)
            ->get();

        foreach ($changes as $change) {
            $entries[] = self::fieldChangeEntry($change);
        }

        $notes = $opportunity->notes()->with('author:id,first_name,last_name')->limit(200)->get();

        foreach ($notes as $note) {
            $entries[] = self::noteEntry($note);
        }

        if ($submission !== null) {
            $entries[] = self::entry('form', [['Submitted '], [(string) ($submission->form?->name ?? 'a form'), true]], null, $submission->created_at, 'f' . $submission->id);
        }

        // "Replied" is derived, never stored: the first genuine inbound text from this deal's contact
        // after the deal was created, in a conversation at a Location this viewer may reach.
        // contact_status stays the two-value stored fact other features (board filters, Growth, mobile) rely on.
        if ($opportunity->contact_id !== null && $opportunity->created_at !== null) {
            $phone = \App\Library\Business\Migration\ChatBoxBusinessBackfillV1::normalizeCounterparty((string) Contacts::query()->where('business_id', $business->id)->whereKey($opportunity->contact_id)->value('phone'));
            $query = \App\Models\ChatBoxMessage::query()
                ->join('chat_boxes', 'chat_boxes.id', '=', 'chat_box_messages.box_id')
                ->where('chat_boxes.business_id', $business->id)
                ->where(function ($q) use ($opportunity, $phone): void {
                    $q->where('chat_boxes.contact_id', $opportunity->contact_id);

                    // chat_boxes.contact_id is back-filled lazily; the same phone is the same conversation.
                    if ($phone !== '') {
                        $q->orWhere('chat_boxes.to', 'like', '%' . $phone);
                    }
                })
                ->whereIn('chat_box_messages.direction', ['incoming', 'inbound'])
                // Second-resolution timestamps: tolerate the rounding between the deal's and a message's created_at.
                ->where('chat_box_messages.created_at', '>=', $opportunity->created_at->copy()->subSeconds(2))
                ->orderBy('chat_box_messages.id');
            app(CrmLocationScope::class)->restrict($query, $business, (int) Auth::id(), 'chat_boxes.location_id');
            $reply = $query->first(['chat_box_messages.id', 'chat_box_messages.created_at']);

            if ($reply !== null) {
                $entries[] = self::entry('reply', [['Customer replied by text']], null, \Illuminate\Support\Carbon::parse($reply->created_at), 'r' . $reply->id);
            }
        }

        // A Business-wide deal can collect documents and appointments at several Locations:
        // show only those at Locations this viewer may access (as the form card does).
        $reachable = app(LocationAccessGuard::class)->accessibleLocationIdsForBusiness((int) Auth::id(), $business);

        $documents = BusinessDocument::query()->where('business_id', $business->id)->where('crm_opportunity_id', $opportunity->id)
            ->whereIn('business_location_id', $reachable)->whereNotNull('sent_at')->limit(50)->get();

        foreach ($documents as $document) {
            $entries[] = self::entry('quote', [[ucfirst($document->kind->value) . ' sent: '], [(string) $document->title, true]], null, $document->sent_at, 'd' . $document->id);
        }

        $appointments = Appointment::query()->where('crm_opportunity_id', $opportunity->id)
            ->whereIn('business_location_id', $reachable)
            ->limit(50)->get();

        $zone = self::zone((string) $business->timezone);

        foreach ($appointments as $appointment) {
            $entries[] = self::entry('appointment', [['Appointment booked for '], [(string) $appointment->start_at?->copy()->setTimezone($zone)->format('M j · g:i A'), true]], null, $appointment->created_at, 'a' . $appointment->id);
        }

        usort($entries, fn ($a, $b) => [$b['at'], $b['seq']] <=> [$a['at'], $a['seq']]);

        return $entries;
    }

    private static function zone(string $timezone): \DateTimeZone
    {
        try {
            return new \DateTimeZone($timezone !== '' ? $timezone : (string) config('app.timezone', 'UTC'));
        } catch (\Throwable) {
            return new \DateTimeZone((string) config('app.timezone', 'UTC'));
        }
    }

    /** @return array<string, mixed> */
    public function historyEntry(\App\Models\CrmOpportunityHistory $h): array
    {
        $actor = $h->actor ? trim($h->actor->first_name . ' ' . $h->actor->last_name) : null;
        $key = 'h' . $h->id;
        $at = $h->created_at;

        return match ($h->event) {
            CrmOpportunityHistoryEvent::Created => self::entry('created', [['Added to '], [(string) $h->to_stage_name, true]], $actor, $at, $key),
            CrmOpportunityHistoryEvent::StageChanged => self::entry('stage', [['Moved from '], [(string) $h->from_stage_name, true], [' to '], [(string) $h->to_stage_name, true]], $actor, $at, $key),
            CrmOpportunityHistoryEvent::Won => self::entry('won', [['Marked '], ['won', true]], $actor, $at, $key),
            CrmOpportunityHistoryEvent::Lost => self::entry('lost', [['Marked '], ['lost', true]], $actor, $at, $key),
            CrmOpportunityHistoryEvent::Reopened => self::entry('reopened', $h->to_stage_name ? [['Reopened in '], [(string) $h->to_stage_name, true], [' (its stage was archived)']] : [['Reopened']], $actor, $at, $key),
            CrmOpportunityHistoryEvent::PipelineChanged => self::entry('stage', [['Moved to the '], [(string) $h->to_value, true], [' pipeline, in '], [(string) $h->to_stage_name, true]], $actor, $at, $key),
            CrmOpportunityHistoryEvent::ContactStatusChanged => self::entry('contact', [['Contact status set to '], [CrmContactStatus::tryFrom((string) $h->to_value)?->label() ?? (string) $h->to_value, true]], $actor, $at, $key),
        };
    }

    /**
     * "Value changed from $1,500.00 to $2,000.00", "Event date set to …", "Owner cleared (was Mae P.)".
     *
     * @return array<string, mixed>
     */
    public static function fieldChangeEntry(\App\Models\CrmOpportunityFieldChange $change): array
    {
        $actor = $change->actor ? trim($change->actor->first_name . ' ' . $change->actor->last_name) : null;
        $name = ['value' => 'Value', 'event_date' => 'Event date', 'package' => 'Package', 'owner' => 'Owner'][$change->field] ?? ucfirst(str_replace('_', ' ', $change->field));
        $from = $change->from_label;
        $to = $change->to_label;

        $segments = match (true) {
            $from === null => [[$name . ' set to '], [(string) $to, true]],
            $to === null => [[$name . ' cleared (was '], [$from, true], [')']],
            default => [[$name . ' changed from '], [$from, true], [' to '], [$to, true]],
        };

        return self::entry('edit', $segments, $actor, $change->created_at, 'c' . $change->id);
    }

    /** @return array<string, mixed> */
    public static function noteEntry(CrmOpportunityNote $note): array
    {
        $author = $note->author ? trim($note->author->first_name . ' ' . $note->author->last_name) : null;

        return self::entry('note', [['Note added']], $author, $note->created_at, 'n' . $note->id, $note->body);
    }

    /**
     * @param  array<int, array{0: string, 1?: bool}>  $segments
     * @return array<string, mixed>
     */
    public static function entry(string $kind, array $segments, ?string $actor, ?CarbonInterface $at, string $key, ?string $body = null): array
    {
        return ['kind' => $kind, 'segments' => $segments, 'actor' => $actor, 'at' => $at?->getTimestamp() ?? 0, 'iso' => $at?->toIso8601String(), 'when' => $at?->format('M j · g:i A'), 'key' => $key, 'seq' => (int) substr($key, 1), 'body' => $body];
    }
}
