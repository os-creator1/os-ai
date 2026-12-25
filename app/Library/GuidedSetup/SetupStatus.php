<?php

namespace App\Library\GuidedSetup;

use App\Library\Business\BusinessLocaleOptions;
use App\Library\Business\OnboardingManager;
use App\Library\GuidedSetup\Analytics\SetupProgress;
use App\Models\Business;
use App\Models\CatalogItem;
use App\Models\CrmPipeline;
use App\Models\CustomerOnboarding;
use App\Models\Form;
use App\Models\GuidedSetupSession;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Where guided setup should be offered: the Home reminder, what an existing business still lacks, and whether a
 * brand-new signup starts in it. Nothing here ever moves an existing customer anywhere.
 */
final class SetupStatus
{
    public const CLASSIC = 'guided_setup.classic';

    public function __construct(private readonly SetupProgress $progress, private readonly SessionManager $sessions)
    {
    }

    /**
     * The person's unfinished setup for this Business, unless they dismissed it. Null for anyone who never started
     * one: an existing customer is not nagged.
     *
     * @return ?array{session: GuidedSetupSession, percent: int, built: bool}
     */
    public function unfinished(User $user, ?Business $business): ?array
    {
        if (! config('guided_setup.enabled')) {
            return null;
        }

        $session = $this->sessions->current($user, $business);

        if ($session === null || $session->activated_at !== null || $session->dismissed_at !== null || ! $this->sessions->canAccess($user, $session)) {
            return null;
        }

        return ['session' => $session, 'percent' => $this->progress->percent($session), 'built' => $session->configured_at !== null];
    }

    /** @return list<string> the parts of an account that guided setup could still fill in */
    public function missing(Business $business): array
    {
        $has = fn (string $table) => DB::table($table)->where('business_id', $business->id)->exists();

        return array_keys(array_filter([
            'Business contact details' => blank($business->phone) || blank($business->email),
            'A description of what you do' => blank($business->description),
            'Services' => ! $has('business_services'),
            'Packages and prices' => ! CatalogItem::query()->where('business_id', $business->id)->exists(),
            'A sales pipeline' => ! CrmPipeline::query()->forBusiness($business)->exists(),
            'An inquiry form' => ! Form::query()->where('business_id', $business->id)->exists(),
            'Email and text templates' => ! $has('message_snippets'),
            'Your payment terms' => ! $has('business_payment_preferences'),
            'Website branding' => ! DB::table('websites')->where('business_id', $business->id)->whereNotNull('theme->logo_asset_uid')->exists(),
        ]));
    }

    /** Whether a brand-new signup should open guided setup instead of the first classic step. */
    public function startsAutomatically(Request $request, CustomerOnboarding $onboarding): bool
    {
        // With no currency to choose, nobody is sent into a form they could not finish.
        if (! config('guided_setup.enabled') || ! config('guided_setup.auto_for_new') || app(BusinessLocaleOptions::class)->currencies() === []) {
            return false;
        }

        if ($request->boolean('classic')) {
            $request->session()->put(self::CLASSIC, true);
        }

        if ($request->session()->get(self::CLASSIC) || $onboarding->completed_at !== null) {
            return false;
        }

        // Only somebody who has not filled anything in yet, and never set anything up with us before.
        if ($onboarding->business_id !== null && ! app(OnboardingManager::class)->isProvisionalBusiness($onboarding)) {
            $business = Business::query()->find($onboarding->business_id);

            if ($business === null || filled($business->description) || filled($business->phone) || DB::table('business_services')->where('business_id', $business->id)->exists()) {
                return false;
            }
        }

        return ! GuidedSetupSession::query()->where('user_id', $onboarding->customer_id)
            ->where(fn ($q) => $q->whereNotNull('configured_at')->orWhereNotNull('dismissed_at')->orWhere('status', GuidedSetupSession::ABANDONED))->exists();
    }
}
