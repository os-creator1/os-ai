<?php

namespace App\Library\GuidedSetup\Configure;

use App\Enums\Business\BusinessStatus;
use App\Enums\Business\BusinessIndustry;
use App\Enums\Business\BusinessServiceMode;
use App\Enums\Business\OnboardingStatus;
use App\Enums\Website\WebsiteMode;
use App\Library\Business\BusinessKnowledgeProfileManager;
use App\Library\Business\BusinessLocationManager;
use App\Library\Business\BusinessManager;
use App\Library\Business\BusinessServiceManager;
use App\Library\Business\OnboardingManager;
use App\Library\GuidedSetup\Playbooks\PlaybookRegistry;
use App\Library\GuidedSetup\SuggestionStore;
use App\Models\Business;
use App\Models\BusinessKnowledgeProfileFieldState;
use App\Models\GuidedSetupSession;
use App\Models\User;
use App\Repositories\Contracts\CustomerOnboardingRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The Business itself: identity, location, hours, areas and services, written through the same managers the
 * ordinary screens use. A value the owner already has is only replaced when they ticked "replace" on its card.
 */
final class BusinessFoundation
{
    public function __construct(
        private readonly SuggestionStore $suggestions,
        private readonly OnboardingManager $onboarding,
        private readonly CustomerOnboardingRepository $onboardings,
        private readonly BusinessManager $businesses,
        private readonly BusinessLocationManager $locations,
        private readonly BusinessServiceManager $services,
        private readonly BusinessKnowledgeProfileManager $knowledge,
        private readonly PlaybookRegistry $playbooks,
        private readonly FieldGuard $guard,
    ) {
    }

    /** @return list<string> what still has to be answered before a Business can be created */
    public function missing(GuidedSetupSession $session): array
    {
        if ($session->business_id !== null) {
            return [];
        }

        $missing = [];
        if ($this->value($session, 'business.name') === null) {
            $missing[] = 'your business name';
        }
        $locale = $session->answer('locale');
        if (! is_array($locale) || empty($locale['country_code']) || empty($locale['timezone']) || empty($locale['currency_code'])) {
            $missing[] = 'where you are based';
        }

        return $missing;
    }

    /**
     * The Business this setup is for, creating a Draft one through the ordinary onboarding seam when the person has
     * none. Entitlement and Workspace rules are that seam's.
     */
    public function ensureBusiness(User $actor, GuidedSetupSession $session): Business
    {
        if ($session->business !== null) {
            return $session->business;
        }

        $customer = $actor->customer ?? throw new \InvalidArgumentException('This account cannot own a business.');
        $onboarding = $this->onboarding->start($customer);

        if ($onboarding->business_id === null) {
            $playbook = $this->playbooks->find($session->playbook_key);
            $locale = $session->answer('locale');

            $onboarding = $this->onboarding->saveBusinessStep($onboarding, $customer, array_filter([
                'name' => $this->value($session, 'business.name'),
                'industry' => ($playbook?->industry ?? BusinessIndustry::Other)->value,
                'industry_other' => $playbook === null ? 'Local business' : null,
                'email' => $this->value($session, 'business.email'),
                'phone' => $this->value($session, 'business.phone'),
                'country_code' => $locale['country_code'],
                'timezone' => $locale['timezone'],
                'currency_code' => $locale['currency_code'],
            ], fn ($v) => $v !== null));
        }

        $business = Business::query()->where('customer_id', $customer->user_id)->findOrFail($onboarding->business_id);
        $session->forceFill(['business_id' => $business->id])->save();
        $session->setRelation('business', $business);

        return $business;
    }

    public function profile(User $actor, GuidedSetupSession $session, Business $business): array
    {
        // Decide and write while holding the row, so an edit made at the same moment is not overwritten.
        return DB::transaction(fn () => $this->writeProfile($actor, $session, Business::query()->lockForUpdate()->findOrFail($business->id)));
    }

    private function writeProfile(User $actor, GuidedSetupSession $session, Business $business): array
    {
        $map = [
            'name' => 'business.name', 'email' => 'business.email', 'phone' => 'business.phone', 'description' => 'business.description',
            'facebook_url' => 'social.facebook', 'instagram_url' => 'social.instagram', 'google_business_profile_url' => 'social.google',
        ];
        $change = [];
        $kept = 0;

        foreach ($map as $column => $field) {
            $suggestion = $this->suggestions->accepted($session, $field)->first();
            $value = $suggestion?->value['text'] ?? null;

            if ($value === null || $value === $business->{$column}) {
                continue;
            }

            $placeholder = $column === 'name' && $business->name === OnboardingManager::GOOGLE_PROVISIONAL_NAME;

            if (filled($business->{$column}) && ! $suggestion->replace_existing && ! $placeholder) {
                $kept++;

                continue;
            }

            if (! $placeholder && ! $this->guard->allows($business, 'business.'.$column, $business->{$column}, $suggestion)) {
                $kept++;

                continue;
            }

            $change[$column] = $value;
        }

        if (blank($business->website_url) && $this->guard->allows($business, 'business.website_url', $business->website_url) && $session->website_url !== null
            && $session->sources()->where('type', 'website')->where('status', 'ready')->exists()) {
            $change['website_url'] = $session->website_url;
        }

        // Where they are based, as just answered, replaces signup's defaults on an account that has not opened yet.
        if ($business->status === BusinessStatus::Draft) {
            foreach (array_intersect_key((array) $session->answer('locale', []), array_flip(['country_code', 'timezone', 'currency_code'])) as $column => $value) {
                if (filled($value) && $value !== $business->{$column} && $this->guard->allows($business, 'business.'.$column, $business->{$column})) {
                    $change[$column] = $value;
                }
            }
        }

        if ($change !== []) {
            $customer = $business->customer ?? $actor->customer;
            $this->businesses->updateBusiness($customer, $business, $change);
            $business->refresh();
        }

        return StepResult::counted(count($change), $kept, 'profile detail', 'Nothing new to add to your profile.');
    }

    public function location(User $actor, GuidedSetupSession $session, Business $business): array
    {
        return DB::transaction(function () use ($actor, $session, $business) {
            $locked = Business::query()->lockForUpdate()->findOrFail($business->id);
            $locked->primaryLocation()->lockForUpdate()->first();

            return $this->writeLocation($actor, $session, $locked);
        });
    }

    private function writeLocation(User $actor, GuidedSetupSession $session, Business $business): array
    {
        $location = $business->primaryLocation()->first();
        $created = 0;
        $kept = $location === null ? 0 : 1;
        $locale = (array) $session->answer('locale', []);
        $areas = $this->suggestions->accepted($session, 'area')->map(fn ($s) => $s->value['text'])->values()->all();

        if ($location === null) {
            $city = $locale['city'] ?? $this->value($session, 'location.city') ?? ($areas[0] ?? null);
            $mode = BusinessServiceMode::tryFrom((string) ($locale['service_mode'] ?? '')) ?? BusinessServiceMode::ServiceArea;
            $address = $locale['address_line_1'] ?? $this->value($session, 'location.address');

            if ($city === null && $mode !== BusinessServiceMode::Online) {
                return StepResult::make(StepResult::NEEDS_INPUT, 'Tell us your main city to set up your location.');
            }

            if (in_array($mode, [BusinessServiceMode::Storefront, BusinessServiceMode::Hybrid], true) && blank($address)) {
                return StepResult::make(StepResult::NEEDS_INPUT, 'Add your street address on your business settings screen, or choose "I travel to customers".');
            }

            $location = $this->locations->upsertPrimaryLocation($business, array_filter([
                'name' => mb_substr($business->name, 0, 120),
                'service_mode' => $mode->value,
                'address_line_1' => $address,
                'city' => $city,
                'region' => $locale['region'] ?? $this->value($session, 'location.region'),
                'postal_code' => $this->value($session, 'location.postal'),
                'country_code' => $locale['country_code'] ?? $business->country_code,
                'service_area_cities' => $areas === [] ? null : array_slice($areas, 0, 50),
            ], fn ($v) => $v !== null));
            $created++;
        } elseif ($business->status === BusinessStatus::Draft && $locale !== [] && ! $this->onboarding->locationIsComplete($location)
            && $this->locations->canManage((int) $actor->id, $business)) {
            // Signup's blank location on an account that has not opened yet: fill it with what the owner just said.
            $mode = BusinessServiceMode::tryFrom((string) ($locale['service_mode'] ?? '')) ?? BusinessServiceMode::ServiceArea;
            $location = $this->locations->updateLocation($location, $this->allowed($business, $location, array_filter([
                'service_mode' => $mode->value,
                'country_code' => $locale['country_code'] ?? null,
                'address_line_1' => $location->address_line_1 ?: ($locale['address_line_1'] ?? null),
                'city' => $location->city ?: ($locale['city'] ?? $areas[0] ?? null),
                'region' => $location->region ?: ($locale['region'] ?? $this->value($session, 'location.region')),
                'service_area_cities' => $location->service_area_cities ?: ($areas === [] ? null : array_slice($areas, 0, 50)),
            ], fn ($v) => $v !== null)), (int) $actor->id);
            $created++;
        } elseif ($areas !== [] && empty($location->service_area_cities) && $this->locations->canManage((int) $actor->id, $business)
            && $this->guard->allows($business, 'location.service_area_cities', $location->service_area_cities)) {
            $this->locations->updateLocation($location, ['service_area_cities' => array_slice($areas, 0, 50)], (int) $actor->id);
            $created++;
        }

        $hours = [];
        foreach ($this->suggestions->accepted($session, 'hours') as $row) {
            $hours[$row->item_key] = isset($row->value['closed']) ? 'closed' : [['open' => $row->value['open'], 'close' => $row->value['close']]];
        }

        if ($hours !== [] && empty($location->hours) && $this->locations->canManage((int) $actor->id, $business)
            && $this->guard->allows($business, 'location.hours', $location->hours)) {
            $this->knowledge->updateLocationHours($business, $location->refresh(), $hours, 'onboarding', (int) $actor->id, true);
            $created++;
        }

        return StepResult::counted($created, $kept, 'location detail', 'No location details yet.');
    }

    public function services(User $actor, GuidedSetupSession $session, Business $business): array
    {
        $names = $this->suggestions->accepted($session, 'service')->map(fn ($s) => trim((string) $s->value['name']))->filter()->values();
        $existing = $business->services()->pluck('name')->map(fn ($n) => mb_strtolower(trim($n)))->all();
        $new = $names->reject(fn ($n) => in_array(mb_strtolower($n), $existing, true))->unique(fn ($n) => mb_strtolower($n))->take(30)->values();

        // The ledger keeps a service the owner has since renamed or removed from being made again.
        $created = 0;
        $ledger = app(Ledger::class);

        // One already there is remembered too, so removing it later is not undone.
        foreach ($names->filter(fn ($n) => in_array(mb_strtolower($n), $existing, true)) as $name) {
            $ledger->record($business, $session, 'service', mb_strtolower($name));
        }

        foreach ($new as $name) {
            $created += (int) $ledger->once($business, $session, 'service', mb_strtolower($name), fn () => null,
                fn () => $this->services->add((int) $actor->id, $business, mb_substr($name, 0, 100)));
        }

        return StepResult::counted($created, $names->count() - $created, 'service', 'No services yet. You can add them on the Services screen.');
    }

    /**
     * Carry the ordinary onboarding forward with what now exists, so the person is not asked the same things twice.
     * Completion (and therefore activation of the Draft Business) stays under that flow's own prerequisites and plan
     * rules.
     */
    public function finishClassicOnboarding(User $actor, GuidedSetupSession $session, Business $business): void
    {
        $customer = $actor->customer;
        $onboarding = $customer === null ? null : $this->onboardings->findByCustomer($customer);

        if ($onboarding === null || (int) $onboarding->business_id !== (int) $business->id || $onboarding->status === OnboardingStatus::Completed) {
            return;
        }

        try {
            $location = $business->primaryLocation()->first();
            $services = $business->services()->where('status', \App\Enums\Business\BusinessServiceStatus::Active->value)->orderBy('sort_order')->orderBy('id')->get();

            if ($location === null || $services->isEmpty()) {
                return;
            }

            // The wizard takes its steps in order; signup already gave the business details, so record that first.
            if (! $this->onboarding->isProvisionalBusiness($onboarding)) {
                $onboarding = $this->onboarding->saveBusinessStep($onboarding, $customer, array_filter([
                    'name' => $business->name, 'industry' => $business->industry?->value, 'industry_other' => $business->industry_other,
                    'country_code' => $business->country_code, 'timezone' => $business->timezone, 'currency_code' => $business->currency_code,
                ], filled(...)));
            }

            $onboarding = $this->onboarding->saveLocationStep($onboarding, $customer, $location->only([
                'name', 'service_mode', 'address_line_1', 'address_line_2', 'city', 'region', 'postal_code', 'country_code', 'service_area_cities', 'public_address', 'service_radius_km',
            ]));
            $primary = $services->firstWhere('is_primary', true) ?? $services->first();
            $onboarding = $this->onboarding->saveServicesStep($onboarding, $customer, $services->map(fn ($s) => ['id' => $s->id, 'name' => $s->name, 'status' => $s->status->value, 'is_primary' => $s->id === $primary->id])->all());
            $website = $session->answer('website_draft') === true ? 'build' : (filled($business->website_url) ? 'existing' : 'later');
            $onboarding = $this->onboarding->saveWebsiteStep($onboarding, $customer, $website, $business->website_url);
            $this->onboarding->complete($onboarding, $customer);
        } catch (Throwable $e) {
            // The classic wizard still shows whatever is left (most often: no active plan yet).
            Log::info('Guided setup left the classic onboarding open.', ['business' => $business->id, 'reason' => $e::class]);
        }
    }

    /** Drop the columns the owner has made their own. */
    private function allowed(Business $business, \App\Models\BusinessLocation $location, array $change): array
    {
        return array_filter($change, fn ($value, $column) => $value === $location->{$column}
            || $this->guard->allows($business, 'location.'.$column, $location->{$column}), ARRAY_FILTER_USE_BOTH);
    }

    private function value(GuidedSetupSession $session, string $field): ?string
    {
        return $this->suggestions->accepted($session, $field)->first()?->value['text'] ?? null;
    }
}
