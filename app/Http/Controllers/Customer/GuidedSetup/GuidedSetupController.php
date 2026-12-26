<?php

namespace App\Http\Controllers\Customer\GuidedSetup;

use App\Http\Controllers\Controller;
use App\Library\Business\BusinessLocaleOptions;
use App\Library\GuidedSetup\Activation\ActivationChecklist;
use App\Library\GuidedSetup\Agency\AgencyOnboarding;
use App\Library\GuidedSetup\Analytics\SetupProgress;
use App\Library\GuidedSetup\Configure\AccountBuilder;
use App\Library\GuidedSetup\Connections\ConnectionGuide;
use App\Library\GuidedSetup\Conversation\AnswerInterpreter;
use App\Library\GuidedSetup\Conversation\QuestionPlanner;
use App\Library\GuidedSetup\Discovery\DiscoveryRunner;
use App\Library\GuidedSetup\Discovery\DocumentTextReader;
use App\Library\GuidedSetup\Discovery\Fact;
use App\Library\GuidedSetup\Discovery\OcrReader;
use App\Library\GuidedSetup\EventLog;
use App\Library\GuidedSetup\Playbooks\PlaybookRegistry;
use App\Library\GuidedSetup\SessionManager;
use App\Library\GuidedSetup\SetupStatus;
use App\Library\GuidedSetup\SuggestionStore;
use App\Models\Business;
use App\Models\GuidedSetupSession;
use App\Models\GuidedSetupSuggestion;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * The guided setup screen. Every action is an ordinary form post (the script only swaps the panel in place), so
 * it works without JavaScript and resumes wherever the person left it.
 */
class GuidedSetupController extends Controller
{
    public function __construct(
        private readonly SessionManager $sessions,
        private readonly AnswerInterpreter $conversation,
        private readonly QuestionPlanner $planner,
        private readonly SuggestionStore $suggestions,
        private readonly DiscoveryRunner $discovery,
    ) {
    }

    public function index(Request $request, AgencyOnboarding $agency, SetupStatus $status)
    {
        $user = $this->user();
        $businesses = $this->sessions->businessesFor($user);
        $waiting = $agency->waitingFor($user);

        // Settings and Home link here for one business.
        if (($uid = (string) $request->query('business')) !== '') {
            $businesses = $businesses->where('uid', $uid)->values();
            abort_if($businesses->isEmpty(), 404);
        }

        // One obvious place to go: go there. Starting is still a button, so nothing is created by a page view.
        if ($businesses->count() <= 1 && $waiting->isEmpty()) {
            $current = $this->sessions->current($user, $businesses->first());

            if ($current !== null) {
                return redirect()->route('customer.guided-setup.show', ['session' => $current->uid]);
            }
        }

        $missing = $businesses->count() === 1 ? $status->missing($businesses->first()) : [];
        // Only somebody still in the classic wizard has a classic setup to go back to.
        $classic = config('business.onboarding.enabled') && $businesses->every(fn (Business $b) => $b->status->value === 'draft');

        return view('customer.guided-setup.index', compact('businesses', 'waiting', 'missing', 'classic'));
    }

    public function start(Request $request): RedirectResponse
    {
        $user = $this->user();
        $businesses = $this->sessions->businessesFor($user);
        $uid = (string) $request->input('business');
        $business = $uid === '' ? ($businesses->count() === 1 ? $businesses->first() : null) : $businesses->firstWhere('uid', $uid);

        abort_if($uid !== '' && $business === null, 404);
        abort_if($business === null && ($businesses->isNotEmpty() || $user->customer === null), 404);

        $session = $this->sessions->start($user, $business);

        return redirect()->route('customer.guided-setup.show', ['session' => $session->uid]);
    }

    public function show(string $session)
    {
        return view('customer.guided-setup.show', $this->data($this->find($session)));
    }

    public function panel(string $session)
    {
        return view('customer.guided-setup._panel', $this->data($this->find($session)));
    }

    public function claim(Request $request, string $session, AgencyOnboarding $agency): RedirectResponse
    {
        $user = $this->user();
        $draft = $agency->waitingFor($user)->firstWhere('uid', $session);
        abort_if($draft === null, 404);
        $business = $this->sessions->businessesFor($user)->first(fn (Business $b) => (int) $b->workspace_id === (int) $draft->shared_with_workspace_id);
        abort_if($business === null, 404);

        $agency->claim($user, $draft, $business);
        $this->conversation->prompt($draft->refresh());

        return redirect()->route('customer.guided-setup.show', ['session' => $draft->uid]);
    }

    public function message(Request $request, string $session)
    {
        $input = $request->validate(['text' => ['required', 'string', 'max:4000'], 'client_message_id' => ['nullable', 'uuid']]);
        $setup = $this->find($session);
        $this->conversation->handle($this->user(), $setup, $input['text'], $input['client_message_id'] ?? null);

        return $this->done($request, $setup);
    }

    public function answer(Request $request, string $session)
    {
        $setup = $this->find($session);
        $key = (string) $request->input('key');

        if ($key === 'locale') {
            $input = $request->validate([
                'country_code' => ['required', 'string', 'size:2'],
                'timezone' => ['required', 'timezone'],
                'currency_code' => ['required', 'string', 'size:3'],
                'service_mode' => ['required', 'in:service_area,storefront,hybrid,online'],
                'city' => ['nullable', 'string', 'max:120'],
                'region' => ['nullable', 'string', 'max:120'],
                'address_line_1' => ['nullable', 'string', 'max:190'],
            ]);
            $input['country_code'] = strtoupper($input['country_code']);
            $input['currency_code'] = strtoupper($input['currency_code']);
            $this->sessions->answer($setup, 'locale', array_filter($input, fn ($v) => filled($v)));
        } else {
            $input = $request->validate(['key' => ['required', 'string', 'max:40'], 'value' => ['required', 'string', 'max:2000']]);
            $this->conversation->answerChoice($setup, $input['key'], $input['value']);
        }

        $this->conversation->prompt($setup->refresh());

        return $this->done($request, $setup);
    }

    public function skip(Request $request, string $session)
    {
        $setup = $this->find($session);
        $question = $this->planner->next($setup);

        if ($question !== null && $question['key'] === (string) $request->input('key')) {
            $this->sessions->skip($setup, $question['key']);
            $this->conversation->prompt($setup->refresh());
        }

        return $this->done($request, $setup);
    }

    public function website(Request $request, string $session)
    {
        $input = $request->validate(['url' => ['required', 'string', 'max:2000']]);
        $setup = $this->find($session);

        return $this->guarded($request, $setup, fn () => $this->conversation->shareWebsite($setup, $input['url']));
    }

    public function files(Request $request, string $session, DocumentTextReader $reader)
    {
        $ocr = app(OcrReader::class);
        $extensions = array_merge((array) config('guided_setup.uploads.extensions'), $ocr->available() ? OcrReader::IMAGE_EXTENSIONS : []);
        $request->validate([
            'kind' => ['required', 'in:document,price_list'],
            'file' => ['nullable', 'file', 'max:'.(int) config('guided_setup.uploads.max_kilobytes')],
            'description' => ['nullable', 'string', 'max:20000', 'required_without:file'],
        ]);
        $setup = $this->find($session);

        return $this->guarded($request, $setup, function () use ($request, $setup, $reader, $extensions, $ocr) {
            $file = $request->file('file');

            if ($file === null) {
                $this->discovery->add($setup, 'description', 'What you told us', null, (string) $request->input('description'));

                return;
            }

            $extension = strtolower($file->getClientOriginalExtension());

            if (! in_array($extension, $extensions, true)) {
                throw ValidationException::withMessages(['file' => 'Upload a '.implode(', ', $extensions).' file.']);
            }

            $label = mb_substr($file->getClientOriginalName(), 0, 190);
            $type = $extension === 'csv' ? 'csv' : $request->input('kind');
            $isImage = in_array($extension, OcrReader::IMAGE_EXTENSIONS, true);
            $text = $isImage ? null : $reader->read($file->getRealPath(), $extension);

            // A picture, or a PDF that is only pictures of text: read it with OCR, in the background.
            if ($isImage || ($extension === 'pdf' && ($text === null || trim($text) === '') && $ocr->readsPdf())) {
                $bytes = (string) file_get_contents($file->getRealPath());

                if ($isImage ? ! $ocr->acceptableImage($bytes) : ! str_starts_with($bytes, '%PDF')) {
                    throw ValidationException::withMessages(['file' => 'That file is not a picture I can read (PNG, JPG or WebP, up to 8000 pixels).']);
                }

                $this->discovery->addScan($setup, $type, $label, $bytes, $isImage ? (string) getimagesizefromstring($bytes)['mime'] : 'application/pdf');

                return;
            }

            if ($text === null || trim($text) === '') {
                throw ValidationException::withMessages(['file' => "I couldn't find any text in that file. A scanned picture can't be read on this server."]);
            }

            // Only the extracted text is kept; the file itself is not stored.
            $this->discovery->add($setup, $type, $label, null, mb_substr($text, 0, (int) config('guided_setup.uploads.max_text_chars')));
        });
    }

    public function googleProfile(Request $request, string $session)
    {
        $setup = $this->find($session);
        abort_if($setup->business_id === null, 404);

        return $this->guarded($request, $setup, fn () => $this->discovery->add($setup, 'google_profile', 'Google Business Profile'));
    }

    public function retry(Request $request, string $session, string $source)
    {
        $setup = $this->find($session);
        $row = $setup->sources()->where('uid', $source)->firstOrFail();

        if ($row->status === 'failed' || $this->discovery->isStale($row)) {
            // updated_at moves even when nothing else does, so the retry shows as running again.
            $row->forceFill(['status' => 'pending', 'error_code' => null, 'updated_at' => now()])->save();
            \App\Jobs\GuidedSetup\ReadGuidedSetupSources::dispatch($setup->id)->onQueue((string) config('guided_setup.queue'))->afterCommit();
        }

        return $this->done($request, $setup);
    }

    public function suggestion(Request $request, string $session, string $suggestion)
    {
        $setup = $this->find($session);
        $row = $setup->suggestions()->where('uid', $suggestion)->firstOrFail();
        $action = $request->validate(['action' => ['required', 'in:confirm,reject,edit']])['action'];

        if ($action === 'reject') {
            $row->update(['status' => SuggestionStore::REJECTED]);
        } elseif ($action === 'confirm') {
            $row->update(['status' => $row->status === SuggestionStore::EDITED ? $row->status : SuggestionStore::CONFIRMED, 'replace_existing' => $request->boolean('replace')]);
        } else {
            $row->update(['value' => $this->editedValue($request, $row), 'status' => SuggestionStore::EDITED, 'confidence' => Fact::HIGH, 'replace_existing' => $request->boolean('replace')]);
        }

        $this->conversation->prompt($setup->refresh());

        return $this->done($request, $setup);
    }

    public function confirmAll(Request $request, string $session)
    {
        $setup = $this->find($session);
        $this->suggestions->confirmConfident($setup);

        // "These look right" also answers whether the listed prices are current.
        if ($this->suggestions->accepted($setup, 'package')->isNotEmpty()) {
            $this->sessions->answer($setup, 'packages_current', 'yes');
        }

        $this->conversation->prompt($setup->refresh());

        return $this->done($request, $setup);
    }

    public function build(Request $request, string $session, AccountBuilder $builder)
    {
        $setup = $this->find($session);
        // An agency prepares a draft; only the client's own owner builds it.
        abort_if($setup->agency_workspace_id !== null && $setup->business_id === null, 404);
        $result = $builder->build($this->user(), $setup);

        return $this->done($request, $setup, $result['ok'] ? null : $result['message']);
    }

    public function approve(Request $request, string $session, ActivationChecklist $checklist)
    {
        $input = $request->validate(['items' => ['required', 'array', 'max:20'], 'items.*' => ['string', 'max:80']]);
        $setup = $this->find($session);
        abort_if($setup->business_id === null, 404);
        $checklist->approve($this->user(), $setup, $input['items']);

        return $this->done($request, $setup);
    }

    public function finish(Request $request, string $session, ActivationChecklist $checklist)
    {
        $setup = $this->find($session);

        return $this->guarded($request, $setup, fn () => $checklist->finish($this->user(), $setup));
    }

    public function abandon(string $session, EventLog $events): RedirectResponse
    {
        $setup = $this->find($session);

        if ($setup->configured_at === null) {
            $setup->update(['status' => GuidedSetupSession::ABANDONED]);
            $events->record($setup, 'abandoned');
        }

        return redirect()->route('customer.guided-setup.index');
    }

    private function user(): User
    {
        return Auth::user();
    }

    /** Someone else's setup and one that does not exist look the same. */
    private function find(string $uid): GuidedSetupSession
    {
        try {
            $session = $this->sessions->find($this->user(), $uid);
        } catch (AuthorizationException) {
            abort(404);
        }

        abort_if($session->status === GuidedSetupSession::ABANDONED, 404);

        if (request()->isMethod('post')) {
            // Handed over: an agency viewing the client's account reads it, and applies only from its own screen.
            abort_if($this->sessions->actingForClient($this->user(), $session), 403, 'Only the client can change this setup.');
            $this->sessions->noteClientAction($this->user(), $session);
        }

        return $session;
    }

    private function guarded(Request $request, GuidedSetupSession $session, \Closure $do)
    {
        try {
            $do();
        } catch (InvalidArgumentException|AuthorizationException $e) {
            return $this->done($request, $session, $e->getMessage());
        }

        return $this->done($request, $session);
    }

    private function done(Request $request, GuidedSetupSession $session, ?string $problem = null)
    {
        if ($request->header('X-Setup-Partial')) {
            return view('customer.guided-setup._panel', $this->data($session->refresh()) + ['problem' => $problem]);
        }

        return redirect()->route('customer.guided-setup.show', ['session' => $session->uid])->with('guided_setup_problem', $problem);
    }

    private function data(GuidedSetupSession $session): array
    {
        $user = $this->user();
        $this->conversation->prompt($session);

        $connections = app(ConnectionGuide::class)->cards($user, $session);
        $progress = app(SetupProgress::class);
        $progress->observe($session, $connections);

        $live = $this->suggestions->live($session);
        $sources = $session->sources()->get();
        $working = $sources->contains(fn ($s) => in_array($s->status, ['pending', 'working'], true) && ! $this->discovery->isStale($s));
        $locale = app(BusinessLocaleOptions::class);

        $cards = $live->toBase()->groupBy('field_key');
        $question = $working ? null : $this->planner->next($session);
        $checklist = $session->configured_at !== null ? app(ActivationChecklist::class)->build($user, $session) : null;

        return [
            'overview' => app(\App\Library\GuidedSetup\SetupOverview::class)->for($user, $session, $cards, $question, $checklist, collect($connections)->keyBy('key'), $working),
            'guess' => app(\App\Library\GuidedSetup\Conversation\LocaleGuess::class)->for($cards),
            'setup' => $session,
            'business' => $session->business,
            'messages' => $session->messages()->reorder('id', 'desc')->limit(40)->get()->reverse()->values(),
            'question' => $question,
            'questionProgress' => $this->planner->progress($session),
            'cards' => $cards,
            'sources' => $sources,
            'staleSources' => $sources->filter(fn ($s) => $this->discovery->isStale($s))->pluck('id')->all(),
            'working' => $working,
            'connections' => collect($connections)->keyBy('key'),
            'branding' => $session->business === null ? null : app(\App\Library\GuidedSetup\Branding\BrandingSetup::class)->options($session),
            'paymentTerms' => $session->business === null ? null : app(\App\Library\GuidedSetup\Finance\PaymentPreferences::class)->for($session->business),
            'checklist' => $checklist,
            'percent' => $progress->percent($session),
            'playbook' => app(PlaybookRegistry::class)->find($session->playbook_key),
            'locale' => ['countries' => $locale->countries(), 'timezones' => $locale->timezones(), 'currencies' => BusinessLocaleOptions::withStoredValue($locale->currencies(), $session->business?->currency_code)],
            'problem' => session('guided_setup_problem'),
            'ocr' => app(OcrReader::class)->available(),
            // The paid pass is offered only where the platform switched it on; a state, never a price or a guess.
            'aiAllowance' => config('guided_setup.ai_extraction_enabled') && $session->business?->workspace !== null
                ? app(\App\Library\Ai\AiAllowanceReader::class)->forWorkspace($session->business->workspace, $session->business) : null,
        ];
    }

    /** @return array<string, mixed> the card's new value, in the shape setup expects */
    private function editedValue(Request $request, GuidedSetupSuggestion $row): array
    {
        $value = $row->value;

        return match ($row->field_key) {
            'package' => (function () use ($request, $value) {
                $input = $request->validate(['name' => ['required', 'string', 'max:100'], 'price' => ['nullable', 'numeric', 'min:0', 'max:9999999'], 'description' => ['nullable', 'string', 'max:1000']]);

                return ['name' => $input['name'], 'price_minor' => isset($input['price']) ? (int) round($input['price'] * 100) : null,
                    'symbol' => isset($input['price']) && (int) round($input['price'] * 100) !== ($value['price_minor'] ?? null) ? null : ($value['symbol'] ?? null), 'from' => (bool) ($value['from'] ?? false), 'description' => (string) ($input['description'] ?? '')];
            })(),
            'service' => ['name' => $request->validate(['name' => ['required', 'string', 'max:100']])['name']],
            'faq' => $request->validate(['question' => ['required', 'string', 'max:200'], 'answer' => ['required', 'string', 'max:900']]),
            'hours' => $request->boolean('closed')
                ? ['closed' => true]
                : $request->validate(['open' => ['required', 'date_format:H:i'], 'close' => ['required', 'date_format:H:i', 'after:open']]),
            'business.email' => $request->validate(['text' => ['required', 'email', 'max:190']]),
            'business.name' => $request->validate(['text' => ['required', 'string', 'min:2', 'max:120']]),
            'business.phone' => $request->validate(['text' => ['required', 'string', 'min:7', 'max:40']]),
            'social.facebook', 'social.instagram', 'social.google' => $request->validate(['text' => ['required', 'url', 'starts_with:https://,http://', 'max:500']]),
            'policy.deposit' => ['required' => ! $request->boolean('not_required'), 'text' => $request->validate(['text' => ['required', 'string', 'max:1500']])['text']],
            'brand.logo', 'brand.color', 'site.page' => $value,
            default => $request->validate(['text' => ['required', 'string', 'max:1500']]),
        };
    }
}
