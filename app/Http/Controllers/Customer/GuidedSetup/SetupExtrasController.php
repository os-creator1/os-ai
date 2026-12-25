<?php

namespace App\Http\Controllers\Customer\GuidedSetup;

use App\Http\Controllers\Controller;
use App\Library\AgencySeo\Google\GoogleSeoSync;
use App\Library\GuidedSetup\Branding\BrandingSetup;
use App\Library\GuidedSetup\Connections\ConnectionFlow;
use App\Library\GuidedSetup\Finance\PaymentPreferences;
use App\Library\GuidedSetup\SessionManager;
use App\Models\GuidedSetupSession;
use App\Models\User;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;

/** Connections, branding, payment terms and the Home reminder for one setup. */
class SetupExtrasController extends Controller
{
    public function __construct(private readonly SessionManager $sessions)
    {
    }

    public function connect(string $session, string $connection, ConnectionFlow $flow): RedirectResponse
    {
        $setup = $this->find($session);

        try {
            return redirect()->away($flow->start($this->user(), $setup, $connection));
        } catch (InvalidArgumentException $e) {
            return $this->back($setup, $e->getMessage());
        }
    }

    public function connectionReturn(string $session, ConnectionFlow $flow): RedirectResponse
    {
        $setup = $this->find($session);
        $flow->finish($this->user(), $setup);

        return redirect()->to(route('customer.guided-setup.show', ['session' => $setup->uid]).'#gs-connections');
    }

    public function connectionSkip(string $session, string $connection, ConnectionFlow $flow): RedirectResponse
    {
        $setup = $this->find($session);
        $flow->skip($setup, $connection);

        return $this->back($setup, anchor: 'gs-connections');
    }

    public function connectionProperty(Request $request, string $session, string $connection, ConnectionFlow $flow, GoogleSeoSync $sync): RedirectResponse
    {
        abort_unless(in_array($connection, ['analytics', 'search_console'], true), 404);
        $setup = $this->find($session);

        return $this->attempt($setup, 'gs-connections', function () use ($request, $setup, $connection, $flow, $sync) {
            $property = (string) $request->input('property');
            $property === ''
                ? $flow->loadProperties(Auth::user(), $setup, $connection)
                : $flow->chooseProperty($this->user(), $setup, $connection, mb_substr($property, 0, 255), $sync);
        });
    }

    public function logoFetch(Request $request, string $session, BrandingSetup $branding): RedirectResponse
    {
        $setup = $this->find($session);
        $url = $request->validate(['url' => ['required', 'string', 'max:2048']])['url'];

        return $this->attempt($setup, 'gs-branding', fn () => $branding->fetchLogo($setup, $url));
    }

    public function logoUpload(Request $request, string $session, BrandingSetup $branding): RedirectResponse
    {
        $setup = $this->find($session);
        $request->validate(['logo' => ['required', 'file', 'max:2048']]);

        return $this->attempt($setup, 'gs-branding', fn () => $branding->uploadLogo($setup, $request->file('logo')));
    }

    /** The held logo, from our own origin, for the preview. */
    public function logoPreview(string $session, string $file)
    {
        $row = $this->find($session)->files()->where('kind', 'logo')->where('uid', $file)->firstOrFail();

        return response($row->bytes(), 200, ['Content-Type' => $row->mime, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, max-age=600']);
    }

    public function branding(Request $request, string $session, BrandingSetup $branding): RedirectResponse
    {
        $setup = $this->find($session);
        $choices = $request->validate([
            'logo' => ['nullable', 'uuid'],
            'color' => ['nullable', 'string', 'max:9'],
            'secondary' => ['nullable', 'string', 'max:9'],
        ]);

        return $this->attempt($setup, 'gs-branding', function () use ($setup, $branding, $choices, $request) {
            $applied = $branding->apply($this->user(), $setup, $choices + ['replace' => $request->boolean('replace')]);
            $this->sessions->say($setup, 'Applied your '.implode(', ', $applied).'. Your website stays unpublished until you publish it.', 'branding');
        });
    }

    public function paymentTerms(Request $request, string $session, PaymentPreferences $preferences): RedirectResponse
    {
        $setup = $this->find($session);
        abort_if($setup->business === null, 404);
        $input = $request->validate([
            'deposit_type' => ['required', 'in:none,percent,fixed'],
            'deposit_percent' => ['nullable', 'integer'],
            'deposit_amount' => ['nullable', 'numeric', 'max:9999999'],
            'balance_due' => ['nullable', 'in:after_deposit,days_before_event'],
            'balance_days_before' => ['nullable', 'integer'],
            'payment_terms' => ['nullable', 'string', 'max:1000'],
            'invoice_notes' => ['nullable', 'string', 'max:1000'],
            'cancellation_terms' => ['nullable', 'string', 'max:1500'],
            'tax_note' => ['nullable', 'string', 'max:500'],
            'confirm' => ['accepted'],
        ], ['confirm.accepted' => 'Tick the box to confirm these are your terms.']);

        return $this->attempt($setup, 'gs-payments', function () use ($setup, $preferences, $input) {
            $saved = $preferences->save($this->user(), $setup->business, $input);
            $this->sessions->answer($setup, 'payment_terms_confirmed', 'yes');
            $this->sessions->say($setup, 'Saved your payment terms. '.$preferences->sentence($saved), 'payments');
        });
    }

    public function aiReading(Request $request, string $session): RedirectResponse
    {
        $setup = $this->find($session);
        $setup->forceFill(['ai_reading_opt_in' => $request->boolean('allow')])->save();

        return $this->back($setup, anchor: 'gs-share');
    }

    public function dismiss(string $session): RedirectResponse
    {
        $this->find($session)->forceFill(['dismissed_at' => now()])->save();

        return back();
    }

    private function user(): User
    {
        return Auth::user();
    }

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

    private function attempt(GuidedSetupSession $session, string $anchor, Closure $do): RedirectResponse
    {
        try {
            $do();
        } catch (InvalidArgumentException|AuthorizationException $e) {
            return $this->back($session, $e->getMessage(), $anchor);
        }

        return $this->back($session, anchor: $anchor);
    }

    private function back(GuidedSetupSession $session, ?string $problem = null, ?string $anchor = null): RedirectResponse
    {
        return redirect()->to(route('customer.guided-setup.show', ['session' => $session->uid]).($anchor ? '#'.$anchor : ''))
            ->with('guided_setup_problem', $problem);
    }
}
