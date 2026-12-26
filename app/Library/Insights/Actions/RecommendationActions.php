<?php

declare(strict_types=1);

namespace App\Library\Insights\Actions;

use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantHandles;
use App\Library\Contacts\ContactDirectory;
use App\Library\Contacts\ContactEmailIdentity;
use App\Library\Conversations\BusinessConversationReadModel;
use App\Library\Crm\CrmLocationScope;
use App\Library\Growth\GrowthMoney;
use App\Library\Growth\GrowthViewer;
use App\Library\Insights\InsightActions;
use App\Library\Insights\MissedCalls;
use App\Library\Insights\SectionAccess;
use App\Library\Workspace\LocationAccessGuard;
use App\Models\Business;
use App\Models\ChatBox;
use App\Models\Contacts;
use App\Models\CrmOpportunity;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Turns one recommendation into the individual records it is about, each with
 * the engine capabilities that can PREPARE something for it. This class only
 * reads. The engine builds every preview, checks permission again and waits for
 * a confirmation; nothing here writes or sends.
 *
 * Every record is narrowed to what this person may see (module permission and
 * Location access) before it appears, and people who opted out are listed as
 * ineligible with no send action.
 */
class RecommendationActions
{
    private const LIMIT = 15;

    /** kind => what confirming does */
    public const KINDS = [
        'draft' => 'Saves or pre-fills a draft. Nothing is sent or published.',
        'send' => 'Shows the exact message. It is sent only if you confirm.',
        'change' => 'Shows the change. It is made only if you confirm.',
        'preview' => 'Shows what is waiting and opens the screen where you approve it.',
    ];

    private const REPLY = ['conversations.inbound_awaiting_reply:v1', 'responses.slow_first_response:v1', 'crm.unanswered_new_leads:v1'];

    private const DEALS = ['crm.stale_opportunities:v1', 'crm.high_value_stale_opportunities:v1', 'leads.no_next_action:v1', 'leads.event_approaching:v1'];

    private const PAYMENTS = ['payments.overdue_balance:v1', 'documents.signed_unpaid:v1', 'payments.failed_payment:v1', 'events.without_payment:v1'];

    private const WEBSITE = ['seo.technical_findings:v1', 'seo.keywords_not_covered:v1', 'website.pages_hidden_from_search:v1', 'website.page_decline:v1', 'website.traffic_drop:v1'];

    private const AUTOMATIONS = ['automations.repeated_failures:v1', 'automations.duplicate_sends:v1', 'automations.inactive_workflows:v1'];

    public function __construct(
        private readonly InsightActions $actions,
        private readonly SectionAccess $sections,
        private readonly BusinessConversationReadModel $conversations,
        private readonly ContactDirectory $contacts,
        private readonly ContactEmailIdentity $emails,
        private readonly CrmLocationScope $locations,
        private readonly LocationAccessGuard $guard,
    ) {
    }

    public function supports(string $type): bool
    {
        return in_array($type, [
            ...self::REPLY, ...self::DEALS, ...self::PAYMENTS, ...self::WEBSITE, ...self::AUTOMATIONS,
            'responses.missed_calls:v1', 'leads.duplicate_contacts:v1', 'reviews.awaiting_reply:v1',
            'automations.missing_followup:v1', 'schedule.availability_gaps:v1', 'schedule.open_high_demand_dates:v1',
            'events.open_saturdays:v1', 'events.rebook_last_year:v1', 'events.missing_venue:v1',
        ], true);
    }

    /**
     * @param  array<string, mixed>  $evidence
     * @return array{items: array<int, array<string, mixed>>, notes: array<int, string>, selectable: bool}
     */
    public function plan(Business $business, User $user, string $workspaceUid, string $type, array $evidence): array
    {
        $run = new PlanRequest(
            $business, $user, $workspaceUid, $this->sections->allowed($business, $user), $this->actions->context($business, (int) $user->id, $workspaceUid),
            GrowthViewer::resolve($this->guard, (int) $user->id, $business)->fullAccess,
        );
        $uids = array_values(array_filter((array) ($evidence['uids'] ?? []), 'is_string'));

        $plan = match (true) {
            in_array($type, self::REPLY, true) => $this->replies($run, $type),
            $type === 'responses.missed_calls:v1' => $this->missedCalls($run),
            in_array($type, self::DEALS, true) => $this->deals($run, $uids),
            in_array($type, self::PAYMENTS, true) => $this->payments($run, $type, $uids),
            $type === 'reviews.awaiting_reply:v1' => $this->reviews($run),
            $type === 'leads.duplicate_contacts:v1' => $this->duplicates($run),
            in_array($type, self::WEBSITE, true) => $this->website($run, $type),
            in_array($type, self::AUTOMATIONS, true) => $this->automations($run, $type, $uids),
            $type === 'automations.missing_followup:v1' => $this->followUpAutomation($run),
            $type === 'events.rebook_last_year:v1' => $this->rebook($run, $uids),
            $type === 'events.missing_venue:v1' => $this->missingVenue($run, $uids),
            default => $this->single($run, $type, $evidence),
        };

        return $plan + ['items' => [], 'notes' => [], 'selectable' => count($plan['items'] ?? []) > 1];
    }

    /* ---------------------------------------------------------------- */

    private function replies(PlanRequest $run, string $type): array
    {
        $items = [];

        if ($run->may('conversations')) {
            $waiting = $this->conversations->awaitingReplyConversations($run->business, (int) $run->user->id, self::LIMIT);
            $people = $this->contactsByPhone($run, array_column($waiting, 'to'));

            foreach ($waiting as $row) {
                $contact = $people[$this->digits($row['to'])] ?? null;
                $name = $contact['name'] ?? $row['to'];
                $blocked = $this->textBlocked($run, $row['to'], $contact);

                $items[] = $this->item('conversation:' . $row['uid'], (string) $name, [
                    'Waiting since' => $this->local($run, $row['at']),
                    'They wrote' => Str::limit(trim($row['body']), 200),
                ], $blocked, $blocked !== null ? [] : [$this->action($run, 'draft_reply', 'Prepare follow-up', 'draft', [
                    'conversation_ref' => $row['uid'],
                    'message' => $this->greeting($contact['name'] ?? null) . ' thanks for getting in touch, and sorry for the wait. Are you still looking for help? Happy to answer any questions.',
                ])], $this->history($row['id']));
            }
        }

        // New leads that never had a text conversation can only be reached by email.
        if ($type === 'crm.unanswered_new_leads:v1' && $run->may('crm')) {
            $deals = $this->openDeals($run)->where('contact_status', 'no_contact')->whereNotNull('contact_id')->orderBy('id')->limit(self::LIMIT)->get();
            $phones = array_map(fn (array $i) => $this->digits($i['title']), $items);

            foreach ($deals as $deal) {
                $contact = $this->contact($run, (int) $deal->contact_id);

                if ($contact === null || in_array($this->digits($contact->phone), $phones, true) || $this->boxFor($run, (string) $contact->phone) !== null) {
                    continue;
                }

                $items[] = $this->emailItem($run, 'deal:' . $deal->uid, $contact, (string) $deal->title,
                    ['Lead received' => $this->local($run, $deal->created_at)],
                    'Following up on your enquiry',
                    'thanks for your enquiry. We would love to help. When is your date, and what are you looking for?');
            }
        }

        return ['items' => $items, 'notes' => ['Each message is a draft you can change before sending. People who opted out are not offered a message.']];
    }

    private function missedCalls(PlanRequest $run): array
    {
        if (! $run->may('conversations')) {
            return ['items' => [], 'notes' => ['Calls belong to Conversations, which you do not have access to.']];
        }

        [, $calls] = MissedCalls::unfollowed($run->business, CarbonImmutable::now()->subDays(14));
        $items = [];

        foreach ($calls->take(self::LIMIT) as $call) {
            $contact = $call->contact_id === null ? null : $this->contact($run, (int) $call->contact_id);

            if ($call->contact_id === null && ! $run->everyLocation) {
                continue; // an unknown caller belongs to no Location
            }

            if ($call->contact_id !== null && $contact === null) {
                continue; // at a Location this person cannot see
            }

            $number = (string) ($call->caller_number ?: $contact?->phone);
            $name = $contact === null ? null : $this->name($run, $contact);
            $box = $number === '' ? null : $this->boxFor($run, $number);
            $lines = ['Missed' => $this->local($run, $call->created_at), 'Call back on' => $number ?: 'Number not recorded'];
            $message = $this->greeting($name) . ' sorry we missed your call. How can we help? Reply here or tell us a good time to ring you.';
            $blocked = $contact === null ? null : $this->textBlocked($run, $number, ['status' => (string) $contact->status, 'name' => $name]);

            if ($contact !== null && $box !== null) {
                $items[] = $this->item('call:' . $call->id, $name ?? $number, $lines, $blocked,
                    $blocked !== null ? [] : [$this->action($run, 'send_reply', 'Review text message', 'send', [
                        'contact' => $this->ref($run, $contact), 'message' => $message,
                    ])], $this->history((int) $box->id));
            } elseif ($contact !== null) {
                $items[] = $this->emailItem($run, 'call:' . $call->id, $contact, $name ?? $number, $lines, 'Sorry we missed your call',
                    'sorry we missed your call. How can we help? Reply to this email or tell us a good time to ring you.');
            } else {
                $items[] = $this->item('call:' . $call->id, $number ?: 'Unknown caller', $lines, 'No contact record, so there is no way to check consent. Call back by phone.', []);
            }
        }

        return ['items' => $items, 'notes' => [
            'MotionGrove has no task list, so callbacks are listed here rather than created as tasks. Mark the recommendation resolved when you have called.',
            'Anyone already called, answered or texted since is left out.',
        ]];
    }

    private function deals(PlanRequest $run, array $uids): array
    {
        if (! $run->may('crm')) {
            return ['items' => [], 'notes' => ['Deals belong to CRM, which you do not have access to.']];
        }

        // Only OPEN deals: a won or lost customer is never offered a chase.
        $deals = $this->openDeals($run)->when($uids !== [], fn ($q) => $q->whereIn('uid', $uids))->orderBy('stage_entered_at')->limit(self::LIMIT)->get();
        $items = [];

        foreach ($deals as $deal) {
            $contact = $deal->contact_id === null ? null : $this->contact($run, (int) $deal->contact_id);
            $days = $deal->stage_entered_at === null ? null : (int) $deal->stage_entered_at->diffInDays(now());
            $stage = DB::table('crm_pipeline_stages')->where('id', $deal->stage_id)->first(['name', 'position', 'pipeline_id']);
            $next = $stage === null ? null : DB::table('crm_pipeline_stages')->where('pipeline_id', $stage->pipeline_id)->whereNull('archived_at')
                ->where('position', '>', $stage->position)->orderBy('position')->value('name');

            // Closing a deal is the person's call, never a suggested "next step".
            if ($next !== null && preg_match('/\b(lost|closed|cancel|dead|won|declined)/i', $next) === 1) {
                $next = null;
            }
            $lines = array_filter([
                'Stage' => $stage?->name,
                'In this stage' => $days === null ? null : GrowthMoney::plural($days, 'day'),
                'Value' => $deal->value_minor === null ? null : GrowthMoney::format((int) $deal->value_minor, (string) $deal->currency_code),
                'Event date' => $deal->event_date === null ? null : substr((string) $deal->event_date, 0, 10),
                'Suggested next step' => $deal->event_date !== null && $deal->event_date <= now()->addDays(30)
                    ? 'Confirm or close: the date is close.'
                    : ($days !== null && $days > 30 ? 'Ask plainly whether they are still interested, then close it if not.' : 'Follow up, then move it on if they are ready.'),
            ]);

            $actions = [];
            $history = [];

            if ($contact !== null) {
                $box = $this->boxFor($run, (string) $contact->phone);
                $name = $this->name($run, $contact);
                $message = $this->greeting($name) . ' just checking in about ' . $deal->title . '. Would you like to go ahead, or can I answer anything first?';

                if ($box !== null && $run->may('conversations') && $this->textBlocked($run, (string) $contact->phone, ['status' => (string) $contact->status]) === null) {
                    $history = $this->history((int) $box->id);
                    $actions[] = $this->action($run, 'send_reply', 'Review text follow-up', 'send', ['contact' => $this->ref($run, $contact), 'message' => $message]);
                }

                if ($run->user->can('view_contact') && $this->email($run, $contact) !== null) {
                    $actions[] = $this->action($run, 'send_email', 'Review email follow-up', 'send', [
                        'contact' => $this->ref($run, $contact), 'subject' => mb_substr('About ' . $deal->title, 0, 150), 'body' => $message,
                    ]);
                }
            }

            if ($next !== null) {
                $actions[] = $this->action($run, 'move_opportunity', 'Move to ' . $next, 'change', ['opportunity' => $this->opportunityRef($run, $deal), 'stage' => (string) $next]);
            }

            $items[] = $this->item('deal:' . $deal->uid, (string) $deal->title, $lines, null, $actions, $history);
        }

        return ['items' => $items, 'notes' => ['Stage moves are suggestions: move a deal only if it has really progressed. Automations watching the stage will run.']];
    }

    private function payments(PlanRequest $run, string $type, array $uids): array
    {
        if (! $run->may('documents')) {
            return ['items' => [], 'notes' => ['Payments belong to Payments & Contracts, which you do not have access to.']];
        }

        $query = DB::table('business_documents as d')
            ->join('business_document_payment_schedule_items as s', 's.business_document_version_id', '=', 'd.current_version_id')
            ->where('d.business_id', $run->business->id)
            // Void, expired, draft and fully paid documents are never chased.
            ->where(fn ($q) => $q->where('d.status', 'signed')->orWhere(fn ($s) => $s->where('d.status', 'sent')->where('d.requires_signature', false)))
            ->where('s.status', 'pending')
            // A payment already under way is not chased again.
            ->whereNotExists(fn ($q) => $q->from('business_document_payments as p')->whereColumn('p.schedule_item_id', 's.id')
                ->whereIn('p.status', ['processing', 'succeeded']));
        $this->locations->restrict($query, $run->business, (int) $run->user->id, 'd.business_location_id');

        // Each finding is about its own slice of what is outstanding.
        match ($type) {
            'payments.overdue_balance:v1' => $query->where('s.due_at', '<', now()),
            'documents.signed_unpaid:v1' => $query->where('d.status', 'signed')->where(fn ($q) => $q->whereNull('s.due_at')->orWhere('s.due_at', '>=', now())),
            'payments.failed_payment:v1' => $query->whereExists(fn ($q) => $q->from('business_document_payments as f')->whereColumn('f.schedule_item_id', 's.id')
                ->where('f.status', 'failed')->where('f.created_at', '>=', now()->subDays(30))),
            // Booked events with nothing paid: the evidence names the deals.
            default => $query->whereIn('d.crm_opportunity_id', DB::table('crm_opportunities')->where('business_id', $run->business->id)->whereIn('uid', $uids ?: [''])->select('id')),
        };

        $rows = $query->orderBy('s.due_at')->limit(self::LIMIT)
            ->get(['s.uid as item', 's.amount_minor', 's.currency_code', 's.due_at', 'd.title', 'd.contact_id', 'd.recipient_name_snapshot']);
        $items = [];

        foreach ($rows as $row) {
            $contact = $this->contact($run, (int) $row->contact_id);
            $amount = GrowthMoney::format((int) $row->amount_minor, (string) $row->currency_code);
            $due = $row->due_at === null ? null : substr((string) $row->due_at, 0, 10);
            $late = $row->due_at !== null && CarbonImmutable::parse($row->due_at)->isPast();
            $lines = ['Outstanding' => $amount, 'For' => (string) $row->title] + ($due === null ? [] : [$late ? 'Was due' : 'Due' => $due]);
            $title = (string) ($row->recipient_name_snapshot ?: $row->title);

            $items[] = $contact === null
                ? $this->item('payment:' . $row->item, $title, $lines, 'No contact you can see, so no reminder is offered.', [])
                : $this->emailItem($run, 'payment:' . $row->item, $contact, $title, $lines,
                    mb_substr('Payment reminder: ' . $row->title, 0, 150),
                    'a friendly reminder that ' . $amount . ' for "' . $row->title . '" ' . match (true) {
                        $due === null => 'is still outstanding',
                        $late => 'was due on ' . $due,
                        default => 'is due on ' . $due,
                    } . '. If you have already paid, please ignore this. Any questions, just reply.');
        }

        return ['items' => $items, 'notes' => ['Only unpaid amounts on live documents are listed; paid, void and expired ones and payments already processing are left out. MotionGrove does not record disputes, so check for one before sending. Nothing is ever charged from here.']];
    }

    private function reviews(PlanRequest $run): array
    {
        if (! $run->user->can('view_google_business_profile')) {
            return ['items' => [], 'notes' => ['You do not have access to the Google Business Profile.']];
        }

        $query = DB::table('gbp_publish_items as i')->join('business_google_locations as g', 'g.id', '=', 'i.business_google_location_id')
            ->where('i.business_id', $run->business->id)->where('i.kind', 'review_reply')->where('i.status', 'draft');
        $this->locations->restrict($query, $run->business, (int) $run->user->id, 'g.business_location_id');
        $count = $query->count();

        if ($count === 0) {
            return ['items' => [], 'notes' => ['No review reply is waiting.']];
        }

        return ['items' => [$this->item('reviews', GrowthMoney::plural($count, 'review reply', 'review replies') . ' waiting', [], null, [
            $this->action($run, 'prepare_review_replies', 'Review drafted replies', 'preview', []),
        ])], 'notes' => ['Complaints and sensitive reviews are flagged. Replies reach Google only after you approve them on the publishing screen.']];
    }

    private function duplicates(PlanRequest $run): array
    {
        if (! $run->user->can('view_contact')) {
            return ['items' => [], 'notes' => ['You do not have access to contacts.']];
        }

        $visible = fn () => $this->contacts->matchingContactIds($run->business, '', (int) $run->user->id);
        $emails = DB::table('contacts as c')->join('contacts_custom_field as v', 'v.contact_id', '=', 'c.id')
            ->join('contact_group_fields as f', 'f.id', '=', 'v.field_id')
            ->where('c.business_id', $run->business->id)->whereIn('c.id', $visible())->where('f.tag', 'EMAIL')->where('v.value', '!=', '')
            ->groupBy('v.value')->havingRaw('COUNT(DISTINCT c.phone) > 1')->orderBy('v.value')->limit(self::LIMIT)
            ->selectRaw('v.value AS email, MIN(c.id) AS first_id, MAX(c.id) AS last_id')->get();
        $items = [];

        foreach ($emails as $row) {
            $keep = $this->contact($run, (int) $row->first_id);
            $other = $this->contact($run, (int) $row->last_id);

            if ($keep === null || $other === null) {
                continue;
            }

            $describe = fn (Contacts $c): string => trim(($this->name($run, $c) ?? 'No name') . ' · ' . $c->phone . ' · added ' . $this->local($run, $c->created_at));

            $items[] = $this->item('duplicate:' . $keep->uid . ':' . $other->uid, (string) $row->email, [
                'Keep' => $describe($keep),
                'Merge in' => $describe($other),
            ], null, [$this->action($run, 'merge_contacts', 'Preview merge', 'change', ['keep' => $this->ref($run, $keep), 'merge' => $this->ref($run, $other)])]);
        }

        return ['items' => $items, 'notes' => ['The preview shows both records field by field. Nothing is combined until you confirm, and a merge cannot be undone.']];
    }

    private function website(PlanRequest $run, string $type): array
    {
        if (! $run->may('website')) {
            return ['items' => [], 'notes' => ['You do not have access to the website.']];
        }

        $website = DB::table('websites')->where('business_id', $run->business->id)->orderByDesc('id')->value('id');
        $pages = $website === null ? collect() : DB::table('website_pages')->where('website_id', $website)
            ->where(fn ($q) => $q->whereNull('seo_title')->orWhere('seo_title', '')->orWhereNull('meta_description')->orWhere('meta_description', ''))
            ->orderByDesc('is_home')->orderBy('id')->limit(self::LIMIT)->get(['title', 'slug', 'seo_title', 'meta_description', 'noindex']);
        $name = trim((string) $run->business->name);
        $city = trim((string) DB::table('business_locations')->where('business_id', $run->business->id)->whereNotNull('city')->orderByDesc('is_primary')->value('city'));
        $items = [];

        foreach ($pages as $page) {
            $title = mb_substr($page->title . ' | ' . $name, 0, 70);
            $description = mb_substr($page->title . ' from ' . $name . ($city === '' ? '' : ' in ' . $city) . '. See the details and get in touch to check your date.', 0, 160);
            $args = ['page' => (string) ($page->slug ?: 'home')]; // unambiguous, unlike titles
            $lines = [];

            if (trim((string) $page->seo_title) === '') {
                $args['seo_title'] = $title;
                $lines['Missing SEO title'] = 'Suggested: ' . $title;
            }

            if (trim((string) $page->meta_description) === '') {
                $args['meta_description'] = $description;
                $lines['Missing search description'] = 'Suggested: ' . $description;
            }

            $items[] = $this->item('page:' . $page->slug, (string) $page->title, $lines, null, [
                $this->action($run, 'update_website_page', 'Prepare metadata', 'draft', $args),
            ]);
        }

        $manual = match ($type) {
            'website.pages_hidden_from_search:v1' => 'Whether a page is hidden from search is set in the website editor; it cannot be changed from here.',
            'seo.keywords_not_covered:v1' => 'Mentioning a keyword needs wording you are happy with: edit the page or write an article.',
            'website.page_decline:v1', 'website.traffic_drop:v1' => 'Traffic falls have several causes. Missing metadata can be prepared here; content changes need your review in the editor.',
            default => 'Broken links, images and page speed findings need fixing in the website editor.',
        };

        return ['items' => $items, 'notes' => array_values(array_filter([
            $items === [] ? 'Every page already has a title and search description.' : 'Only the website draft changes. The live site changes when you publish.',
            $manual,
        ]))];
    }

    private function automations(PlanRequest $run, string $type, array $uids): array
    {
        if (! $run->user->can('automations')) {
            return ['items' => [], 'notes' => ['You do not have access to automations.']];
        }

        $workflows = DB::table('automation_workflows')->where('business_id', $run->business->id)
            ->when($uids !== [], fn ($q) => $q->whereIn('uid', $uids))->orderByDesc('id')->limit(self::LIMIT)->get(['id', 'uid', 'name', 'status']);
        $items = [];

        foreach ($workflows as $workflow) {
            $lines = ['Status' => ucfirst((string) $workflow->status)];

            if ($type === 'automations.repeated_failures:v1') {
                $reasons = DB::table('automation_enrollments')->where('workflow_id', $workflow->id)->where('status', 'failed')
                    ->where('enrolled_at', '>=', now()->subDays(30))->selectRaw('COALESCE(exit_reason, \'unknown\') AS reason, COUNT(*) AS c')
                    ->groupBy('reason')->orderByDesc('c')->limit(3)->get();

                if ($reasons->isEmpty() && $uids === []) {
                    continue;
                }

                foreach ($reasons as $reason) {
                    $lines['Failed ' . GrowthMoney::plural((int) $reason->c, 'time')] = Str::headline((string) $reason->reason);
                }
            }

            $items[] = $this->item('workflow:' . $workflow->uid, (string) $workflow->name, $lines, null,
                // Pausing is the only state change offered: nothing is ever switched on from a recommendation.
                $workflow->status === 'published' && $type !== 'automations.inactive_workflows:v1'
                    ? [$this->action($run, 'set_automation_state', 'Pause', 'change', ['name' => (string) $workflow->name, 'state' => 'paused'])]
                    : []);
        }

        return ['items' => $items, 'notes' => [match ($type) {
            'automations.inactive_workflows:v1' => 'Nothing has started these recently. Check the trigger and the audience in the builder.',
            'automations.duplicate_sends:v1' => 'These share a trigger and both send messages. Pause the one you do not want.',
            default => 'Fix the cause shown in the builder, or pause the automation while you do.',
        }]];
    }

    private function rebook(PlanRequest $run, array $uids): array
    {
        if (! $run->may('crm')) {
            return ['items' => []];
        }

        $query = CrmOpportunity::query()->where('business_id', $run->business->id)->where('status', 'won')->whereIn('uid', $uids ?: ['']);
        $this->locations->restrict($query, $run->business, (int) $run->user->id, 'location_id');
        $items = [];

        foreach ($query->orderBy('event_date')->limit(self::LIMIT)->get() as $deal) {
            $contact = $deal->contact_id === null ? null : $this->contact($run, (int) $deal->contact_id);
            $lines = ['Last year' => (string) $deal->title, 'Event date' => substr((string) $deal->event_date, 0, 10)];

            $items[] = $contact === null
                ? $this->item('deal:' . $deal->uid, (string) $deal->title, $lines, 'No contact you can see.', [])
                : $this->emailItem($run, 'deal:' . $deal->uid, $contact, $this->name($run, $contact) ?? (string) $deal->title, $lines,
                    'Planning this year\'s event?',
                    'it was a pleasure working with you on ' . $deal->title . ' last year. If you are planning it again, we would love to hold your date.');
        }

        return ['items' => $items, 'notes' => ['Only past corporate bookings with nothing open or booked since are listed.']];
    }

    private function missingVenue(PlanRequest $run, array $uids): array
    {
        if (! $run->may('crm')) {
            return ['items' => []];
        }

        $items = [];

        foreach ($this->dealsByUid($run, $uids) as $deal) {
            $contact = $deal->contact_id === null ? null : $this->contact($run, (int) $deal->contact_id);
            $lines = ['Event date' => substr((string) $deal->event_date, 0, 10)];

            $items[] = $contact === null
                ? $this->item('deal:' . $deal->uid, (string) $deal->title, $lines, 'No contact you can see.', [])
                : $this->emailItem($run, 'deal:' . $deal->uid, $contact, (string) $deal->title, $lines, 'Venue details for your event',
                    'could you send us the venue name and address for your event on ' . substr((string) $deal->event_date, 0, 10)
                        . '? Please include parking and load-in details if you have them.');
        }

        return ['items' => $items, 'notes' => ['Asking the customer is prepared here; record the answer on the deal.']];
    }

    /** A new-lead follow-up, built as a draft with its steps written out. It is never switched on from here. */
    private function followUpAutomation(PlanRequest $run): array
    {
        $name = trim((string) $run->business->name);

        return ['items' => [$this->item('new-lead-follow-up', 'New lead follow-up', [
            'Starts when' => 'A new opportunity is created',
            'Steps' => 'Wait 5 minutes, send a text, wait 2 days, send one more text',
        ], null, [$this->action($run, 'build_automation', 'Prepare draft automation', 'draft', [
            'name' => 'New lead follow-up',
            'trigger' => 'opportunity_created',
            'steps' => [
                ['type' => 'wait', 'minutes' => 5],
                ['type' => 'send_sms', 'message' => 'Hi, thanks for your enquiry to ' . $name . '. When is your date, and what are you looking for?'],
                ['type' => 'wait', 'days' => 2],
                ['type' => 'send_sms', 'message' => 'Just checking you got our last message. Would you like us to check your date?'],
            ],
        ])])], 'notes' => ['The draft stays switched off until you publish it in the automation builder.']];
    }

    /** Recommendations with one action for the whole finding (promotions). */
    private function single(PlanRequest $run, string $type, array $evidence): array
    {
        $proposal = $this->actions->for($run->business, (int) $run->user->id, $type, $evidence);

        if ($proposal === null) {
            return ['items' => []];
        }

        return ['items' => [$this->item('all', $proposal['label'], [], null, [
            $this->action($run, $proposal['tool'], $proposal['label'], 'draft', $proposal['args']),
        ])]];
    }

    /* ---------------------------------------------------------------- */

    private function emailItem(PlanRequest $run, string $key, Contacts $contact, string $title, array $lines, string $subject, string $sentence): array
    {
        if (! $run->user->can('view_contact')) {
            return $this->item($key, $title, $lines, 'You do not have access to contact details.', []);
        }

        $email = $this->email($run, $contact);

        if ($email === null) {
            return $this->item($key, $title, $lines, 'No email address that can be written to (none recorded, or they opted out).', []);
        }

        return $this->item($key, $title, $lines + ['To' => $email], null, [$this->action($run, 'send_email', 'Review email', 'send', [
            'contact' => $this->ref($run, $contact), 'subject' => $subject, 'body' => $this->greeting($this->name($run, $contact)) . ' ' . $sentence,
        ])]);
    }

    /** @return array<string, mixed> */
    private function item(string $key, string $title, array $lines, ?string $reason, array $actions, array $history = []): array
    {
        return [
            'key' => $key,
            'title' => $title,
            'detail' => array_map(fn ($label, $value) => ['label' => (string) $label, 'value' => (string) $value], array_keys($lines), $lines),
            'history' => $history,
            'eligible' => $reason === null,
            'reason' => $reason,
            'actions' => $actions,
        ];
    }

    /** @return array<string, mixed> */
    private function action(PlanRequest $run, string $tool, string $label, string $kind, array $args): array
    {
        $status = $this->actions->status($run->business, (int) $run->user->id, $run->workspaceUid, $tool);

        return [
            'tool' => $tool,
            'label' => $label,
            'kind' => $kind,
            'effect' => self::KINDS[$kind],
            'args' => (object) $args,
            'available' => $status['available'],
            'disabled_reason' => $status['reason'],
            'required_permissions' => $status['permissions'],
        ];
    }

    private function openDeals(PlanRequest $run)
    {
        $query = CrmOpportunity::query()->where('business_id', $run->business->id)->where('status', 'open');
        $this->locations->restrict($query, $run->business, (int) $run->user->id, 'location_id');

        return $query;
    }

    private function dealsByUid(PlanRequest $run, array $uids): Collection
    {
        $query = CrmOpportunity::query()->where('business_id', $run->business->id)->whereIn('uid', $uids ?: ['']);
        $this->locations->restrict($query, $run->business, (int) $run->user->id, 'location_id');

        return $query->orderBy('event_date')->limit(self::LIMIT)->get();
    }

    private function contact(PlanRequest $run, int $id): ?Contacts
    {
        $query = Contacts::query()->where('business_id', $run->business->id)->whereKey($id);
        $this->locations->restrict($query, $run->business, (int) $run->user->id, 'contacts.location_id');

        return $query->first();
    }

    /** @return array<string, array{name: ?string, status: string}> keyed by digits */
    private function contactsByPhone(PlanRequest $run, array $phones): array
    {
        if ($phones === []) {
            return [];
        }

        $query = Contacts::query()->where('business_id', $run->business->id)->whereIn('phone', array_map(fn ($p) => $this->digits($p), $phones));
        $this->locations->restrict($query, $run->business, (int) $run->user->id, 'contacts.location_id');
        $rows = $query->get(['id', 'uid', 'phone', 'status']);
        $names = $this->contacts->summaries($run->business, $rows->pluck('id')->all(), (int) $run->user->id);
        $out = [];

        foreach ($rows as $row) {
            $key = $this->digits($row->phone);

            // Any opted-out record for a number wins over a subscribed one.
            if (! isset($out[$key]) || $row->status !== 'subscribe') {
                $out[$key] = ['name' => $names[$row->id]['name'] ?? null, 'status' => (string) $row->status];
            }
        }

        return $out;
    }

    private function name(PlanRequest $run, Contacts $contact): ?string
    {
        $summary = $this->contacts->summaries($run->business, [(int) $contact->id], (int) $run->user->id);

        return $summary[$contact->id]['name'] ?? null;
    }

    /** Why this number must not be texted, or null. */
    private function textBlocked(PlanRequest $run, string $phone, ?array $contact): ?string
    {
        if ($contact !== null && ($contact['status'] ?? 'subscribe') !== 'subscribe') {
            return 'They opted out of texts.';
        }

        $blacklisted = DB::table('blacklists')->where('number', $this->digits($phone))
            ->where(fn ($q) => $q->where('business_id', $run->business->id)->orWhere('user_id', $run->business->customer_id))->exists();

        return $blacklisted ? 'This number is on your blacklist.' : null;
    }

    private function email(PlanRequest $run, Contacts $contact): ?string
    {
        // An unsubscribed contact asked not to hear from the Business, by any channel offered here.
        if ($contact->status !== Contacts::STATUS_SUBSCRIBE) {
            return null;
        }

        $email = $this->emails->status($contact)['email'] ?? null;

        if ($email === null) {
            return null;
        }

        $suppressed = DB::table('business_email_suppressions')->where('business_id', $run->business->id)->where('email', mb_strtolower($email))->exists();

        return $suppressed ? null : $email;
    }

    private function boxFor(PlanRequest $run, string $phone): ?ChatBox
    {
        $query = ChatBox::query()->where('business_id', $run->business->id)->where('to', $this->digits($phone));
        $this->locations->restrict($query, $run->business, (int) $run->user->id, 'location_id');

        return $query->orderByDesc('updated_at')->first();
    }

    /** @return array<int, array{from: string, text: string, at: string}> the last few messages, oldest first */
    private function history(int $boxId): array
    {
        return DB::table('chat_box_messages')->where('box_id', $boxId)->orderByDesc('id')->limit(5)->get(['direction', 'message', 'created_at', 'send_status'])
            ->reverse()->map(fn ($m) => [
                'from' => $m->direction === 'incoming' ? 'Them' : (in_array($m->send_status, ['failed', 'delivery_failed'], true) ? 'You (not delivered)' : 'You'),
                'text' => Str::limit(trim((string) $m->message), 200),
                'at' => substr((string) $m->created_at, 0, 16),
            ])->values()->all();
    }

    /** The engine's opaque handle for a record; without the engine there is nothing to resolve it. */
    private function ref(PlanRequest $run, Contacts $contact): string
    {
        return $run->context === null ? (string) $contact->uid : AssistantHandles::for($run->context, 'contact', (string) $contact->uid);
    }

    private function opportunityRef(PlanRequest $run, CrmOpportunity $deal): string
    {
        return $run->context === null ? (string) $deal->title : AssistantHandles::for($run->context, 'opportunity', (string) $deal->uid);
    }

    private function greeting(?string $name): string
    {
        $first = preg_split('/\s+/', trim((string) $name))[0] ?? '';

        return $first === '' || preg_match('/^[\d+()\-]+$/', $first) === 1 ? 'Hi,' : 'Hi ' . mb_substr($first, 0, 30) . ',';
    }

    private function digits(mixed $value): string
    {
        return (string) preg_replace('/\D+/', '', (string) $value);
    }

    private function local(PlanRequest $run, mixed $at): string
    {
        return $at === null ? '' : CarbonImmutable::parse($at)->setTimezone($run->business->timezone ?: config('app.timezone'))->format('M j, Y');
    }
}
