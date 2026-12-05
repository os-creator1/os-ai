<?php

namespace App\Http\Controllers\Customer\Business;

use App\Http\Controllers\Customer\Business\Concerns\ResolvesBusinessTenancy;
use App\Http\Controllers\Customer\CustomerBaseController;
use App\Jobs\Newsletters\ProcessNewsletter;
use App\Library\BusinessEmail\BusinessEmailContactResolver;
use App\Library\BusinessEmail\BusinessEmailProviderRegistry;
use App\Library\BusinessEmail\BusinessEmailSenderResolver;
use App\Library\Automation\Workflow\WorkflowLocationAuthority;
use App\Library\Newsletters\AudienceResolver;
use App\Library\Newsletters\EmailAssets;
use App\Library\Newsletters\EmailContent;
use App\Library\Newsletters\EmailRenderer;
use App\Library\Newsletters\EmailSuppression;
use App\Library\Newsletters\ModeConverter;
use App\Library\Newsletters\NewsletterService;
use App\Models\Business;
use App\Models\BusinessEmailDesign;
use App\Models\Contacts;
use App\Models\Newsletter;
use App\Models\NewsletterRecipient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;

/**
 * Newsletters. Gated exactly like Automations (the `automations` permission and
 * entitlement, then the canonical Workspace → Business chain); every record is looked up
 * THROUGH the resolved Business, so a foreign issue, design, list or asset is a 404 / is
 * refused, never revealed.
 */
class NewslettersController extends CustomerBaseController
{
    use ResolvesBusinessTenancy;

    private const FEATURE = 'automations';

    public function __construct(
        private readonly NewsletterService $service,
        private readonly AudienceResolver $audience,
        private readonly EmailRenderer $renderer,
        private readonly EmailAssets $assets,
        private readonly BusinessEmailSenderResolver $senders,
        private readonly BusinessEmailProviderRegistry $providers,
    ) {
    }

    /**
     * @param bool $wholeBusiness true for anything that speaks for the whole Business (newsletters themselves).
     *        The SHARED editor helpers used inside Automations (preview, convert, image and design pickers) pass
     *        false: they only need the Automations permission, and Location-scoped workflows stay usable.
     */
    private function business(string $workspaceUid, string $businessUid, bool $wholeBusiness = true): Business
    {
        $this->authorize(self::FEATURE);

        $business = $this->resolveEntitledBusinessTenancy($workspaceUid, $businessUid, self::FEATURE)[1];

        // A newsletter speaks for the WHOLE Business (its list spans every Location). A member whose Location
        // access is narrowed may not send business-wide — the same "full reach" rule business-wide Automations use.
        abort_unless(
            ! $wholeBusiness || app(WorkflowLocationAuthority::class)->hasFullReach((int) Auth::id(), $business),
            403,
            'Newsletters go to your whole business, so they need access to every location. Ask the account owner to widen your location access.',
        );

        return $business;
    }

    /** Oversized editor content is refused with a reason; it is never silently cut short and reported as saved. */
    private function oversized(?array $content): ?JsonResponse
    {
        $problem = $content === null ? null : EmailContent::overflow($content);

        return $problem === null ? null : response()->json(['message' => $problem, 'errors' => ['content' => [$problem]]], 422);
    }

    private function issue(Business $business, string $uid): Newsletter
    {
        return Newsletter::query()->where('business_id', $business->id)->where('uid', $uid)->firstOrFail();
    }

    private function base(string $workspaceUid, string $businessUid): string
    {
        return url('/workspaces/' . $workspaceUid . '/businesses/' . $businessUid . '/newsletters');
    }

    private function timezone(Business $business): string
    {
        $tz = (string) ($business->timezone ?: config('app.timezone', 'UTC'));

        return in_array($tz, \DateTimeZone::listIdentifiers(), true) ? $tz : 'UTC';
    }

    public function listing(string $workspaceUid, string $businessUid)
    {
        $business = $this->business($workspaceUid, $businessUid);
        $status = in_array(request('status'), ['draft', 'scheduled', 'sending', 'sent', 'failed'], true) ? request('status') : null;
        $term = trim((string) request('q', ''));

        $query = Newsletter::query()->where('business_id', $business->id);
        $counts = (clone $query)->selectRaw('status, COUNT(*) n')->groupBy('status')->pluck('n', 'status')->all();
        $counts['total'] = array_sum($counts);

        if ($status !== null) {
            $query->where('status', $status);
        }

        if ($term !== '') {
            $query->where('name', 'like', '%' . addcslashes(mb_substr($term, 0, 100), '%_\\') . '%');
        }

        $rows = $query->orderByDesc('updated_at')->orderByDesc('id')->paginate(25)->withQueryString();
        $lists = collect($this->audience->lists($business))->keyBy('id');

        // Per-row send results for the list (one grouped query for the whole page, never one per row).
        $outcomes = [];
        $finished = $rows->getCollection()->whereIn('status', ['sent', 'sending', 'failed'])->pluck('id')->all();

        if ($finished !== []) {
            foreach (NewsletterRecipient::query()->whereIn('newsletter_id', $finished)->selectRaw('newsletter_id, status, COUNT(*) as n')->groupBy('newsletter_id', 'status')->get() as $r) {
                $outcomes[(int) $r->newsletter_id][(string) $r->status] = (int) $r->n;
            }

            foreach ($finished as $id) {
                $outcomes[$id] = [
                    'accepted' => (int) ($outcomes[$id][NewsletterRecipient::ACCEPTED] ?? 0),
                    'failed' => (int) (($outcomes[$id][NewsletterRecipient::FAILED] ?? 0) + ($outcomes[$id][NewsletterRecipient::UNCONFIRMED] ?? 0)),
                ];
            }
        }

        return view('customer.Newsletters.index', [
            'workspaceUid' => $workspaceUid,
            'businessUid' => $businessUid,
            'basePath' => $this->base($workspaceUid, $businessUid),
            'newsletters' => $rows,
            'lists' => $lists,
            'counts' => $counts,
            'activeFilter' => $status,
            'searchTerm' => $term,
            'timezone' => $this->timezone($business),
            'outcomes' => $outcomes,
            'hasSender' => $this->senders->defaultFor($business) !== null,
            'emailUrl' => url('/workspaces/' . $workspaceUid . '/businesses/' . $businessUid . '/email'),
            'designs' => BusinessEmailDesign::query()->where('business_id', $business->id)->orderByDesc('id')->limit(50)->get(['uid', 'name', 'mode']),
            'previous' => Newsletter::query()->where('business_id', $business->id)->orderByDesc('id')->limit(20)->get(['uid', 'name', 'status']),
        ]);
    }

    public function create(string $workspaceUid, string $businessUid)
    {
        $business = $this->business($workspaceUid, $businessUid);

        return view('customer.Newsletters.new', [
            'workspaceUid' => $workspaceUid,
            'businessUid' => $businessUid,
            'basePath' => $this->base($workspaceUid, $businessUid),
            'designs' => BusinessEmailDesign::query()->where('business_id', $business->id)->orderByDesc('id')->limit(50)->get(),
            'previous' => Newsletter::query()->where('business_id', $business->id)->orderByDesc('id')->limit(20)->get(['uid', 'name', 'status']),
        ]);
    }

    public function store(Request $request, string $workspaceUid, string $businessUid)
    {
        $business = $this->business($workspaceUid, $businessUid);
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:160'],
            'mode' => ['nullable', 'in:simple,designed'],
            'design_uid' => ['nullable', 'string', 'max:64'],
        ]);

        $content = ['mode' => $data['mode'] ?? 'simple', 'body' => '', 'blocks' => [], 'theme' => []];
        $subject = '';
        $preview = null;
        $designId = null;

        if (! empty($data['design_uid'])) {
            // The design is COPIED. Later edits to the design never reach this issue.
            $design = BusinessEmailDesign::query()->where('business_id', $business->id)->where('uid', $data['design_uid'])->firstOrFail();
            $content = (array) $design->content;
            $subject = (string) $design->subject;
            $preview = $design->preview_text;
            $designId = $design->id;
        }

        $newsletter = Newsletter::query()->create([
            'business_id' => $business->id,
            'name' => trim((string) ($data['name'] ?? '')) !== '' ? trim($data['name']) : 'Untitled newsletter',
            'subject' => $subject,
            'preview_text' => $preview,
            'mode' => EmailContent::normalize($content)['mode'],
            'content' => $this->assets->enforceOwnership($business, EmailContent::normalize($content)),
            'status' => Newsletter::STATUS_DRAFT,
            'timezone' => $this->timezone($business),
            'source_design_id' => $designId,
            'created_by_user_id' => Auth::id(),
        ]);

        return redirect($this->base($workspaceUid, $businessUid) . '/' . $newsletter->uid);
    }

    public function show(string $workspaceUid, string $businessUid, string $uid)
    {
        $business = $this->business($workspaceUid, $businessUid);
        $newsletter = $this->issue($business, $uid);
        $account = $this->senders->defaultFor($business);

        return view('customer.Newsletters.editor', [
            'workspaceUid' => $workspaceUid,
            'businessUid' => $businessUid,
            'basePath' => $this->base($workspaceUid, $businessUid),
            'newsletter' => $newsletter,
            'editable' => $newsletter->isEditable(),
            'lists' => $this->audience->lists($business),
            'senders' => $account === null ? [] : [[
                'id' => (int) $account->id,
                'label' => trim(($account->display_name ? $account->display_name . ' ' : '') . '<' . $account->mailbox_email . '>'),
                'html' => $this->providers->for($account->provider)->capabilities()->htmlSend,
            ]],
            'timezone' => $this->timezone($business),
            'emailUrl' => url('/workspaces/' . $workspaceUid . '/businesses/' . $businessUid . '/email'),
            'listCounts' => Contacts::query()->where('business_id', $business->id)->selectRaw('group_id, COUNT(*) as n')->groupBy('group_id')->pluck('n', 'group_id')->map(fn ($n) => (int) $n)->all(),
            'businessName' => (string) $business->name,
            'outcomes' => $newsletter->isEditable() ? null : $this->service->outcomes($newsletter),
            'assets' => $this->assets->library($business),
            'designs' => BusinessEmailDesign::query()->where('business_id', $business->id)->orderByDesc('id')->limit(50)->get(['uid', 'name']),
            'mergeFieldPicker' => app(\App\Library\Merge\MergeFieldRegistry::class)->picker($business, [\App\Library\Merge\MergeFieldRegistry::GROUP_CONTACT, \App\Library\Merge\MergeFieldRegistry::GROUP_CUSTOM, \App\Library\Merge\MergeFieldRegistry::GROUP_BUSINESS]),
            'failures' => $newsletter->isEditable() ? [] : NewsletterRecipient::query()
                ->where('newsletter_id', $newsletter->id)->whereIn('status', ['failed', 'unconfirmed'])->limit(20)
                ->get(['status', 'outcome_detail'])->all(),
        ]);
    }

    /** Autosave / save. Only a draft is editable; a frozen issue answers 409. */
    public function update(Request $request, string $workspaceUid, string $businessUid, string $uid): JsonResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $newsletter = $this->issue($business, $uid);

        if (! $newsletter->isEditable()) {
            return response()->json(['message' => 'This issue is scheduled or sent. Return it to draft to edit it.'], 409);
        }

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:160'],
            'subject' => ['sometimes', 'nullable', 'string', 'max:200'],
            'preview_text' => ['sometimes', 'nullable', 'string', 'max:200'],
            'content' => ['sometimes', 'array'],
            'contact_group_id' => ['sometimes', 'nullable', 'integer'],
            'business_email_account_id' => ['sometimes', 'nullable', 'integer'],
            'reply_to' => ['sometimes', 'nullable', 'string', 'max:254'],
        ]);

        if (($refused = $this->oversized($data['content'] ?? null)) !== null) {
            return $refused;
        }

        $fill = [];

        foreach (['name', 'subject', 'preview_text'] as $field) {
            if (array_key_exists($field, $data)) {
                $fill[$field] = trim((string) $data[$field]) ?: ($field === 'name' ? 'Untitled newsletter' : ($field === 'subject' ? '' : null));
            }
        }

        if (isset($data['content'])) {
            // Mode comes from the content itself; switching modes goes through convert().
            $content = $this->assets->enforceOwnership($business, EmailContent::normalize($data['content']));
            $fill['content'] = $content;
            $fill['mode'] = $content['mode'];
        }

        if (array_key_exists('contact_group_id', $data)) {
            // Ownership: the list must be this Business's own.
            $fill['contact_group_id'] = $data['contact_group_id'] !== null && $this->audience->ownedList($business, (int) $data['contact_group_id']) !== null
                ? (int) $data['contact_group_id'] : null;
        }

        if (array_key_exists('business_email_account_id', $data)) {
            $account = $this->senders->defaultFor($business);
            $fill['business_email_account_id'] = $account !== null && (int) $data['business_email_account_id'] === (int) $account->id ? $account->id : null;
        }

        if (array_key_exists('reply_to', $data)) {
            $reply = trim((string) $data['reply_to']);
            $fill['reply_to'] = $reply === '' ? null : (BusinessEmailContactResolver::normalize($reply) ?? $reply);
        }

        $newsletter->forceFill($fill)->save();

        return response()->json(['saved_at' => now()->toIso8601String(), 'problems' => $this->service->problems($newsletter->fresh(), $business)]);
    }

    /** Switch editing mode without losing content; a lossy conversion needs `confirm_discard`. */
    public function convert(Request $request, string $workspaceUid, string $businessUid, string $uid): JsonResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $newsletter = $this->issue($business, $uid);

        if (! $newsletter->isEditable()) {
            return response()->json(['message' => 'This issue can no longer be edited.'], 409);
        }

        $data = $request->validate([
            'mode' => ['required', 'in:simple,designed'],
            'content' => ['sometimes', 'array'],
            'confirm_discard' => ['sometimes', 'boolean'],
        ]);

        if (($refused = $this->oversized($data['content'] ?? null)) !== null) {
            return $refused;
        }

        $current = EmailContent::normalize($data['content'] ?? (array) $newsletter->content);

        if ($data['mode'] === 'designed') {
            $converted = ModeConverter::toDesigned($current);
        } else {
            $result = ModeConverter::toSimple($current);

            if ($result['lossy'] && empty($data['confirm_discard'])) {
                return response()->json([
                    'needs_confirmation' => true,
                    'losses' => $result['losses'],
                    'message' => 'Switching to a simple email will remove: ' . implode(', ', $result['losses']) . '.',
                ], 409);
            }

            $converted = $result['content'];
        }

        // Whatever the conversion returns is saved only after the same image-ownership rule as update().
        $converted = $this->assets->enforceOwnership($business, $converted);
        $newsletter->forceFill(['content' => $converted, 'mode' => $converted['mode']])->save();

        return response()->json(['content' => $converted]);
    }

    /** Mode switch without a saved issue (Automations steps keep their own copy). */
    public function convertContent(Request $request, string $workspaceUid, string $businessUid): JsonResponse
    {
        $business = $this->business($workspaceUid, $businessUid, false);
        $data = $request->validate(['mode' => ['required', 'in:simple,designed'], 'content' => ['required', 'array'], 'confirm_discard' => ['sometimes', 'boolean']]);
        $current = EmailContent::normalize($data['content']);

        if ($data['mode'] === 'designed') {
            return response()->json(['content' => $this->assets->enforceOwnership($business, ModeConverter::toDesigned($current))]);
        }

        $result = ModeConverter::toSimple($current);

        if ($result['lossy'] && empty($data['confirm_discard'])) {
            return response()->json(['needs_confirmation' => true, 'losses' => $result['losses'], 'message' => 'Switching to a simple email will remove: ' . implode(', ', $result['losses']) . '.'], 409);
        }

        return response()->json(['content' => $result['content']]);
    }

    public function assetLibrary(string $workspaceUid, string $businessUid): JsonResponse
    {
        return response()->json(['assets' => $this->assets->library($this->business($workspaceUid, $businessUid, false))]);
    }

    /** The one render path, for the editor preview and for the Automations editor. */
    public function render(Request $request, string $workspaceUid, string $businessUid): JsonResponse
    {
        $business = $this->business($workspaceUid, $businessUid, false);
        $data = $request->validate([
            'content' => ['required', 'array'],
            'subject' => ['nullable', 'string', 'max:200'],
            'preview_text' => ['nullable', 'string', 'max:200'],
            'contact_group_id' => ['nullable', 'integer'],
            'unsubscribe' => ['nullable', 'boolean'],
            'mark_blocks' => ['nullable', 'boolean'],
        ]);

        $stub = new Newsletter(['contact_group_id' => $data['contact_group_id'] ?? null]);
        $context = ($stub->contact_group_id !== null && $this->audience->ownedList($business, (int) $stub->contact_group_id) !== null)
            ? $this->service->previewContext($stub, $business, (int) Auth::id())
            : new \App\Library\Merge\MergeContext($business, null);

        $content = $this->assets->enforceOwnership($business, EmailContent::normalize($data['content']));

        $out = $this->renderer->render(
            $content,
            (string) ($data['subject'] ?? ''),
            $data['preview_text'] ?? null,
            $context,
            ($data['unsubscribe'] ?? true) ? EmailSuppression::url((int) $business->id, 'preview@example.com') : null,
            (string) $business->name,
            (bool) ($data['mark_blocks'] ?? false),
        );

        return response()->json($out);
    }

    public function review(string $workspaceUid, string $businessUid, string $uid): JsonResponse
    {
        $business = $this->business($workspaceUid, $businessUid);

        return response()->json($this->service->summary($this->issue($business, $uid), $business, (int) Auth::id()) + ['timezone' => $this->timezone($business)]);
    }

    public function test(Request $request, string $workspaceUid, string $businessUid, string $uid): JsonResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $newsletter = $this->issue($business, $uid);
        $data = $request->validate(['email' => ['required', 'string', 'max:254']]);

        try {
            // Sends only to the entered address; the issue's status is untouched.
            $result = $this->service->sendTest($newsletter, $business, $data['email'], (int) Auth::id());
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($result + ['status_of_issue' => $newsletter->fresh()->status]);
    }

    public function send(Request $request, string $workspaceUid, string $businessUid, string $uid): JsonResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $newsletter = $this->issue($business, $uid);
        $data = $request->validate([
            'when' => ['required', 'in:now,schedule'],
            'scheduled_local' => ['required_if:when,schedule', 'nullable', 'date_format:Y-m-d\TH:i'],
        ]);

        $tz = $this->timezone($business);
        $sendAt = null;

        if ($data['when'] === 'schedule') {
            $sendAt = Carbon::createFromFormat('Y-m-d\TH:i', $data['scheduled_local'], $tz)->utc();
        }

        try {
            $confirmed = $this->service->confirm($newsletter, $business, $sendAt, (int) Auth::id());
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if ($sendAt === null) {
            ProcessNewsletter::dispatch((int) $confirmed->id);
        }

        return response()->json([
            'status' => $confirmed->fresh()->status,
            'scheduled_at' => $confirmed->scheduled_at?->copy()->setTimezone($tz)->format('M j, Y, g:i A T'),
        ]);
    }

    public function unschedule(string $workspaceUid, string $businessUid, string $uid)
    {
        $business = $this->business($workspaceUid, $businessUid);
        $newsletter = $this->issue($business, $uid);

        // Only an issue whose dispatch has not started may return to draft.
        $changed = Newsletter::query()->whereKey($newsletter->id)->where('status', Newsletter::STATUS_SCHEDULED)
            ->update(['status' => Newsletter::STATUS_DRAFT, 'frozen_content' => null, 'confirmed_at' => null, 'scheduled_at' => null, 'updated_at' => now()]);

        return redirect($this->base($workspaceUid, $businessUid) . '/' . $newsletter->uid)
            ->with($changed === 1 ? 'status' : 'error', $changed === 1 ? 'Returned to draft.' : 'This issue is already sending.');
    }

    public function retry(string $workspaceUid, string $businessUid, string $uid)
    {
        $business = $this->business($workspaceUid, $businessUid);
        $newsletter = $this->issue($business, $uid);
        $this->service->retry($newsletter, $business);
        ProcessNewsletter::dispatch((int) $newsletter->id);

        return redirect($this->base($workspaceUid, $businessUid) . '/' . $newsletter->uid);
    }

    public function duplicate(string $workspaceUid, string $businessUid, string $uid)
    {
        $business = $this->business($workspaceUid, $businessUid);
        $source = $this->issue($business, $uid);

        $copy = Newsletter::query()->create([
            'business_id' => $business->id,
            'name' => mb_substr('Copy of ' . $source->name, 0, 160),
            'subject' => $source->subject,
            'preview_text' => $source->preview_text,
            'mode' => $source->mode,
            // The copy gets its OWN content; frozen/scheduled state is never carried over.
            'content' => $source->content,
            'status' => Newsletter::STATUS_DRAFT,
            'contact_group_id' => $source->contact_group_id,
            'business_email_account_id' => $source->business_email_account_id,
            'reply_to' => $source->reply_to,
            'timezone' => $source->timezone,
            'duplicated_from_id' => $source->id,
            'created_by_user_id' => Auth::id(),
        ]);

        return redirect($this->base($workspaceUid, $businessUid) . '/' . $copy->uid);
    }

    public function saveDesign(Request $request, string $workspaceUid, string $businessUid): JsonResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'subject' => ['nullable', 'string', 'max:200'],
            'preview_text' => ['nullable', 'string', 'max:200'],
            'content' => ['required', 'array'],
        ]);

        if (($refused = $this->oversized($data['content'])) !== null) {
            return $refused;
        }

        $content = $this->assets->enforceOwnership($business, EmailContent::normalize($data['content']));

        $design = BusinessEmailDesign::query()->create([
            'business_id' => $business->id,
            'name' => trim($data['name']),
            'mode' => $content['mode'],
            'subject' => $data['subject'] ?? null,
            'preview_text' => $data['preview_text'] ?? null,
            'content' => $content,
            'created_by_user_id' => Auth::id(),
        ]);

        return response()->json(['uid' => $design->uid, 'name' => $design->name], 201);
    }

    /** Saved designs, and one design's content for a COPY into an automation step. */
    public function designs(string $workspaceUid, string $businessUid, ?string $designUid = null): JsonResponse
    {
        $business = $this->business($workspaceUid, $businessUid, false);
        $query = BusinessEmailDesign::query()->where('business_id', $business->id);

        if ($designUid !== null) {
            $design = $query->where('uid', $designUid)->firstOrFail();

            return response()->json([
                'uid' => $design->uid, 'name' => $design->name, 'subject' => $design->subject,
                'preview_text' => $design->preview_text, 'content' => $design->content,
            ]);
        }

        return response()->json(['designs' => $query->orderByDesc('id')->limit(100)->get(['uid', 'name', 'mode'])]);
    }
}
