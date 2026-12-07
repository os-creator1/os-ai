<?php

namespace Tests\Feature\Seo\Backlinks;

use App\Enums\BusinessEmail\BusinessEmailAccountState;
use App\Enums\BusinessEmail\BusinessEmailProviderType;
use App\Library\BusinessEmail\BusinessEmailOAuthConfig;
use App\Library\BusinessEmail\GoogleBusinessEmailProvider;
use App\Library\BusinessEmail\MicrosoftBusinessEmailProvider;
use App\Library\ExternalSite\Fixtures\FixtureExternalSiteTransport;
use App\Library\ExternalSite\Fixtures\FixtureHostResolver;
use App\Library\Seo\Backlinks\BacklinkScanner;
use App\Models\Business;
use App\Models\BusinessEmailAccount;
use App\Models\BusinessLocation;
use App\Models\Customer;
use App\Models\SeoBacklinkOpportunity;
use App\Models\SeoBacklinkPage;
use App\Models\SeoBacklinkVenue;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\Feature\BusinessEmail\Support\FakeBusinessEmailProvider;
use Tests\Feature\Dashboards\Concerns\CreatesDashboardFixtures;

/**
 * SEO Backlinks — shared fixtures: a Growth tenant whose Business has a known website, an in-memory venue website
 * (no network, ever), a fake business-email provider (no live outreach, ever), and helpers that run the scheduled
 * scan / verification exactly as the job does.
 */
trait CreatesBacklinkFixtures
{
    use CreatesDashboardFixtures;

    public const VENUE_HOST = 'oakridge-venue.example';
    public const OWN_HOST = 'harborlane.example';

    protected FakeBusinessEmailProvider $fakeGoogle;

    protected FixtureExternalSiteTransport $web;

    protected function bootBacklinkWorld(): void
    {
        config(['external_site_audit.driver' => 'fake', 'external_site_audit.request_delay_ms' => 0]);
        $this->app->forgetInstance(\App\Library\ExternalSite\ExternalSiteConfig::class);
        $this->web = $this->app->make(FixtureExternalSiteTransport::class);
        $resolver = $this->app->make(FixtureHostResolver::class);
        $resolver->set(self::VENUE_HOST, ['93.184.216.34'])->set('www.' . self::VENUE_HOST, ['93.184.216.34']);
        $resolver->set(self::OWN_HOST, ['93.184.216.35'])->set('www.' . self::OWN_HOST, ['93.184.216.35']);

        $this->fakeGoogle = new FakeBusinessEmailProvider(BusinessEmailProviderType::Google);
        $this->app->instance(GoogleBusinessEmailProvider::class, $this->fakeGoogle);
        $this->app->instance(MicrosoftBusinessEmailProvider::class, new FakeBusinessEmailProvider(BusinessEmailProviderType::Microsoft));

        foreach (BusinessEmailProviderType::cases() as $provider) {
            config([
                "business_email.{$provider->value}.client_id" => 'test-client-' . $provider->value,
                "business_email.{$provider->value}.client_secret" => 'test-secret-' . $provider->value,
                "business_email.{$provider->value}.redirect" => route(BusinessEmailOAuthConfig::CALLBACK_ROUTE, ['provider' => $provider->value]),
            ]);
        }
    }

    /** @return array{0: Customer, 1: Business, 2: \App\Models\Workspace} */
    protected function backlinkTenant(string $name = 'Harbor Lane Studios', \App\Enums\Entitlement\WorkspacePlanTier $tier = \App\Enums\Entitlement\WorkspacePlanTier::Growth): array
    {
        $tenant = $this->tenant($tier, businessName: $name, workspaceName: $name . ' Workspace');
        if (BusinessLocation::query()->where('business_id', $tenant[1]->id)->doesntExist()) {
            BusinessLocation::create(['business_id' => $tenant[1]->id, 'name' => 'Primary Location', 'service_mode' => 'storefront', 'country_code' => 'US']);
        }
        DB::table('businesses')->where('id', $tenant[1]->id)->update(['website_url' => 'https://' . self::OWN_HOST]);
        $tenant[1]->refresh();

        return $tenant;
    }

    /** A second, active Staff member assigned to this Business (an agency teammate). */
    protected function staffFor(Business $business): Customer
    {
        $staff = $this->createCustomer();
        $workspace = \App\Models\Workspace::query()->findOrFail($business->workspace_id);
        $this->assign($this->member($workspace, $staff->user, \App\Enums\Workspace\WorkspaceMembershipRole::Staff, \App\Enums\Workspace\WorkspaceBusinessAccessScope::Selected), $business);

        return $staff;
    }

    protected function emailAccount(Business $business, string $mailbox = 'owner@harborlane.example'): BusinessEmailAccount
    {
        $account = BusinessEmailAccount::create([
            'business_id' => $business->id,
            'provider' => BusinessEmailProviderType::Google,
            'state' => BusinessEmailAccountState::Pending,
            'connected_by_user_id' => $business->customer_id,
        ]);

        DB::table('business_email_accounts')->where('id', $account->id)->update([
            'state' => BusinessEmailAccountState::Active->value,
            'refresh_token_encrypted' => Crypt::encryptString('stored-refresh-token'),
            'mailbox_email' => $mailbox,
            'display_name' => 'Owner Name',
            'connected_at' => now(),
            'lock_version' => 1,
        ]);

        return $account->fresh();
    }

    /** One fixture page on the venue site. */
    protected function venuePage(string $path, string $html, int $status = 200): void
    {
        $this->web->set('https://' . self::VENUE_HOST . $path, ['status' => $status, 'headers' => ['content-type' => 'text/html; charset=utf-8'], 'body' => $html]);
    }

    protected function venuePageDown(string $path): void
    {
        $this->web->set('https://' . self::VENUE_HOST . $path, ['status' => 0, 'error' => 'connect_timeout']);
    }

    protected function venueHome(): void
    {
        $this->venuePage('/', '<html><head><title>Oakridge Barn</title></head><body><h1>Oakridge Barn</h1><a href="/preferred-vendors">Our preferred vendors</a><a href="/about">About</a></body></html>');
    }

    protected function mentionPage(bool $linked = false, string $href = 'https://' . self::OWN_HOST . '/'): void
    {
        $name = $linked ? '<a href="' . $href . '">Harbor Lane Studios</a>' : 'Harbor Lane Studios';
        $this->venuePage('/preferred-vendors', '<html><head><title>Preferred vendors | Oakridge Barn</title></head><body><h1>Preferred vendors</h1><p>We loved working with ' . $name . ' for the Rivera wedding last spring. Their photo booth was a hit with every guest.</p></body></html>');
    }

    protected function ownSitePage(string $path, int $status = 200): void
    {
        $this->web->set('https://' . self::OWN_HOST . $path, ['status' => $status, 'headers' => ['content-type' => 'text/html'], 'body' => '<html><head><title>Harbor Lane</title></head><body><h1>Harbor Lane Studios</h1></body></html>']);
    }

    /** Add the venue through the real manager and run the scheduled scan twice (home page, then discovered pages). */
    protected function discoverMention(Customer $owner, Business $business): SeoBacklinkOpportunity
    {
        $this->venueHome();
        $this->mentionPage(false);

        app(\App\Library\Seo\Backlinks\SeoBacklinkManager::class)->addSource($owner->user, $business, 'Oakridge Barn', 'https://' . self::VENUE_HOST . '/');
        $this->runScan($business);
        $this->runScan($business);

        return SeoBacklinkOpportunity::query()->where('business_id', $business->id)->firstOrFail();
    }

    protected function runScan(Business $business): void
    {
        SeoBacklinkVenue::query()->where('business_id', $business->id)->update(['next_check_at' => now()->subMinute()]);
        SeoBacklinkPage::query()->where('business_id', $business->id)->update(['next_check_at' => now()->subMinute()]);
        app(BacklinkScanner::class)->run($business->fresh());
    }

    protected function backlinkUrl(string $name, Business $business, array $extra = []): string
    {
        return route('customer.workspaces.businesses.seo.backlinks.' . $name, [\App\Models\Workspace::query()->findOrFail($business->workspace_id)->uid, $business->uid, ...$extra]);
    }
}
