<?php

namespace App\Http\Controllers\Auth;

use App\Exceptions\PlatformBilling\PlatformBillingException;
use App\Http\Controllers\Controller;
use App\Library\PlatformBilling\Offers\OfferReturn;
use App\Library\PlatformBilling\Offers\PrivateOfferRedemptionManager;
use App\Library\PlatformBilling\PlatformPlanPresenter;
use App\Library\PlatformBilling\V1SignupDraft;
use App\Library\PlatformBilling\V1SignupManager;
use App\Models\PlatformPrivateOffer;
use App\Models\PlatformPrivateOfferRedemption;
use App\Models\PlatformSubscription;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

/**
 * The customer's side of a Private Offer link.
 *
 * OPENING THE LINK CHANGES NOTHING. `show()` is a read; the only thing that
 * ever starts a payment is an authenticated POST in which the customer has
 * ticked the box accepting the exact terms they were shown. Even then nothing
 * is paid or entitled until Stripe's own confirmation arrives (see
 * PrivateOfferRedemptionManager / OfferReconciler).
 *
 * The page carries a secret in its URL, so it is never cached and never leaks
 * through a Referer header. The Checkout return URLs carry the redemption uid,
 * not the secret.
 */
class PrivateOfferController extends Controller
{
    public function __construct(
        private readonly PrivateOfferRedemptionManager $offers,
        private readonly PlatformPlanPresenter $plans,
        private readonly V1SignupManager $signup,
    ) {
    }

    public function show(Request $request, string $token): Response
    {
        $offer = $this->offers->findByToken($token) ?? abort(404);
        $viewer = $request->user();

        // Remembered for a signed-out visitor, and for a signed-in one who still has to verify their email (the verification link
        // brings them back here); forgotten once there is nothing left to come back for.
        if ($viewer === null || $this->offers->emailStillUnverified($viewer)) {
            OfferReturn::remember($token);
        } else {
            OfferReturn::forget();
        }

        $view = $this->offers->present($offer, $viewer, $request->query('workspace') !== null ? (string) $request->query('workspace') : null);

        return $this->private(response()->view('offers.show', [
            'token' => $token,
            'view' => $view,
            'offer' => $offer,
            'plan' => $this->plans->presentTier($offer->catalog->tier),
            'canSignUp' => config('account.can_register')
                && config('account.verify_account')
                && ! $offer->isBillingChange()
                && $offer->target_workspace_id === null,
        ]));
    }

    /**
     * A brand-new customer arriving from an offer link: the normal signup,
     * fixed to the offered plan, ending back on the offer page instead of at an
     * undiscounted Checkout.
     */
    public function signup(Request $request, string $token): RedirectResponse
    {
        $offer = $this->offers->findByToken($token) ?? abort(404);

        if (Auth::check()) {
            return redirect()->route('offers.show', ['token' => $token]);
        }

        $view = $this->offers->present($offer, null);

        if ($view['state'] === 'unavailable'
            || $offer->isBillingChange()
            || $offer->target_workspace_id !== null
            || ! config('account.can_register')
            || ! config('account.verify_account')) {
            return redirect()->route('offers.show', ['token' => $token]);
        }

        OfferReturn::remember($token);

        $draft = new V1SignupDraft($request->session());
        $draft->setOfferToken($token);
        $draft->setTier($offer->catalog->tier->value);

        return redirect()->route('register.account');
    }

    /**
     * "This gift is for another account" -> "Switch account".
     *
     * A POST (the route accepts nothing else, and the web group's CSRF check
     * guards it): signing out is a state change and must never be a link a page
     * or an image can trigger. The session is invalidated and its token
     * regenerated, then ONLY the offer's token is remembered in the fresh session
     * (OfferReturn builds our own `offers.show` URL from it -- it never echoes a
     * caller-supplied destination, so there is no open redirect) and the visitor
     * goes to the sign-in page, which returns them to this same offer.
     *
     * An administrator "viewing as" a customer keeps the existing impersonation
     * protections: this never signs them out of, or around, that session -- the
     * real exit stays the existing impersonation flow.
     */
    public function switchAccount(Request $request, string $token): RedirectResponse
    {
        $this->offers->findByToken($token) ?? abort(404);

        if ($request->session()->has('admin_user_id') || $request->session()->has('parent_user_id')) {
            return redirect()->route('offers.show', ['token' => $token])->with([
                'status' => 'error',
                'message' => __('You are viewing as another user. Exit that session first, then open this offer link again.'),
            ]);
        }

        Auth::guard()->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        OfferReturn::remember($token);

        return redirect()->route('login')->with([
            'status' => 'info',
            'message' => __('Sign in with the account this offer was sent to.'),
        ]);
    }

    public function accept(Request $request, string $token): RedirectResponse
    {
        $offer = $this->offers->findByToken($token) ?? abort(404);

        $validator = Validator::make($request->all(), [
            'terms_hash' => ['required', 'string', 'size:64'],
            // The explicit act. A missing or unticked box is a refusal, not a default.
            'accept_terms' => ['required', 'accepted'],
            // Which of their workspaces an email-bound offer is for. Never trusted:
            // the manager only accepts one the signed-in user owns.
            'workspace_uid' => ['nullable', 'string', 'max:64'],
        ], [
            'accept_terms.required' => __('Please tick the box to confirm you accept these terms.'),
            'accept_terms.accepted' => __('Please tick the box to confirm you accept these terms.'),
        ]);

        if ($validator->fails()) {
            return redirect()->route('offers.show', ['token' => $token])->withErrors($validator->errors());
        }

        // Verifying the email comes AFTER the payment method: keep the way back to this offer through the Stripe round trip.
        OfferReturn::remember($token);

        $hash = (string) $validator->validated()['terms_hash'];
        $workspaceUid = $validator->validated()['workspace_uid'] ?? null;
        $user = $request->user();

        try {
            if ($offer->isBillingChange()) {
                $this->offers->acceptBillingChange($offer, $user, $hash);

                return redirect()->route('offers.show', ['token' => $token])->with([
                    'status' => 'success',
                    'message' => __('Done. Your new price starts at your next renewal; nothing is charged today.'),
                ]);
            }

            $session = $this->offers->accept(
                $offer,
                $user,
                $hash,
                fn (PlatformPrivateOfferRedemption $r): array => [
                    route('offers.return', ['redemption' => $r->uid]),
                    route('offers.cancelled', ['redemption' => $r->uid]),
                ],
                $workspaceUid,
            );
        } catch (PlatformBillingException $e) {
            return redirect()->route('offers.show', ['token' => $token])->with([
                'status' => 'error',
                'message' => $e->customerMessage(),
            ]);
        }

        return redirect()->away((string) $session->url);
    }

    /**
     * Back from Stripe. Provider truth decides: the redirect itself proves
     * nothing (a `?success` query flag would be forgeable).
     */
    public function checkoutReturn(Request $request, string $redemption): RedirectResponse
    {
        $row = PlatformPrivateOfferRedemption::query()->where('uid', $redemption)->firstOrFail();

        try {
            $state = $this->offers->handleReturn($row, $request->user());
        } catch (PlatformBillingException $e) {
            abort_if($e->reason === PlatformBillingException::OFFER_NOT_FOR_YOU, 404);

            return redirect()->route(\Illuminate\Support\Facades\Route::has('signup.plan') ? 'signup.plan' : 'user.home')
                ->with(['status' => 'error', 'message' => $e->customerMessage()]);
        }

        $subscription = PlatformSubscription::query()->where('workspace_id', $row->workspace_id)->first();

        if ($subscription !== null && $state === PlatformPrivateOfferRedemption::STATE_REDEEMED) {
            // The same idempotent seam the webhook uses: assigns the plan from
            // the CONFIRMED subscription, never from this redirect.
            $this->signup->activateFromConfirmedSubscription($subscription->refresh());

            $user = $request->user();

            // The card is on file: now, and only now, the customer verifies their email. It is the offer page's own
            // "Verify your email" screen, and the verification link brings them back to this offer.
            if ($user !== null && $this->offers->emailStillUnverified($user) && ($offerUrl = OfferReturn::url()) !== null) {
                try {
                    $user->sendEmailVerificationNotification();
                } catch (\Throwable $e) {
                    report($e); // a mail outage must not undo a paid signup; the screen can resend it
                }

                return redirect()->to($offerUrl);
            }

            return redirect()->route('user.home')->with([
                'status' => 'success',
                'message' => __('Your subscription is active. Welcome aboard.'),
            ]);
        }

        // Not confirmed yet (the webhook can lag a few seconds). The signup
        // provisioning screen already polls provider truth and hands off.
        return redirect()->route(\Illuminate\Support\Facades\Route::has('signup.success') ? 'signup.success' : 'user.home');
    }

    public function checkoutCancelled(Request $request, string $redemption): RedirectResponse
    {
        $row = PlatformPrivateOfferRedemption::query()->where('uid', $redemption)->firstOrFail();

        try {
            $this->offers->handleCancel($row, $request->user());
        } catch (PlatformBillingException) {
            abort(404);
        }

        return redirect()->route('user.home')->with([
            'status' => 'info',
            'message' => __('No payment was taken. Your offer link still works until it expires.'),
        ]);
    }

    private function private(Response $response): Response
    {
        return $response
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
