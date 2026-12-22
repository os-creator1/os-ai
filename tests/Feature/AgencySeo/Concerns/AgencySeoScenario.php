<?php

namespace Tests\Feature\AgencySeo\Concerns;

use App\Enums\Business\BusinessServiceMode;
use App\Library\AgencySeo\Approvals;
use App\Library\AgencySeo\ClientRefresher;
use App\Models\AgencySeoTask;
use App\Models\BusinessLocation;
use Illuminate\Support\Facades\Http;

/** One agency with one linked photo booth client, and (on request) a hosted static site in a temporary folder. */
trait AgencySeoScenario
{
    private array $ctx;

    private ?string $sites = null;

    protected function setUpScenario(): void
    {
        Http::preventStrayRequests();
        $this->ctx = $this->createAgencyManagedClient(clientBusinessName: 'Snap Booth Co', clientWorkspaceName: 'Snap');
        $business = $this->ctx['clientBusiness'];
        $business->forceFill(['phone' => '416-555-0100', 'website_url' => 'https://snapbooth.test'])->save();
        $business->services()->create(['name' => 'Photo Booth Rental', 'slug' => 'photo-booth-rental', 'kind' => 'service']);
        $business->services()->create(['name' => '360 Video Booth', 'slug' => '360-video-booth', 'kind' => 'service']);
        BusinessLocation::create([
            'business_id' => $business->id, 'name' => 'Main', 'service_mode' => BusinessServiceMode::Storefront,
            'address_line_1' => '1 Main St', 'city' => 'Toronto', 'region' => 'ON', 'postal_code' => 'M5V 1A1', 'country_code' => 'CA',
            'public_address' => true, 'is_primary' => true, 'latitude' => 43.65, 'longitude' => -79.38,
        ]);
    }

    protected function tearDownScenario(): void
    {
        if ($this->sites !== null) {
            \Illuminate\Support\Facades\File::deleteDirectory($this->sites);
            $this->sites = null;
        }
    }

    private function hostedSite(): void
    {
        $this->sites = sys_get_temp_dir().'/agency-seo-sites-'.bin2hex(random_bytes(6));
        $page = fn (string $title, string $body, string $up) => '<!doctype html><html><head><title>'.$title.'</title><link rel="stylesheet" href="'.$up.'assets/s.css"></head><body><header><a href="'.$up.'">Home</a></header><main><h1>'.$title.'</h1>'.$body.'</main>'
            .'<footer>Footer</footer><form data-lead-endpoint="https://app.test/lead"><input name="email"><button>Send</button></form><script src="'.$up.'assets/site.js"></script></body></html>';
        mkdir($this->sites.'/snap/site/photo-booth-rental', 0777, true);
        file_put_contents($this->sites.'/snap/site/index.html', $page('Home', '<p>Welcome</p>', ''));
        file_put_contents($this->sites.'/snap/site/photo-booth-rental/index.html', $page('Photo Booth Rental', '<p>Booths.</p>', '../'));
        file_put_contents($this->sites.'/snap/site/sitemap.xml', '<urlset></urlset>');
        config(['site_leads.static_root' => $this->sites, 'site_leads.sites' => ['snap' => [
            'business_uid' => $this->ctx['clientBusiness']->uid, 'leads' => false, 'hosts' => ['snapbooth.test'],
        ]]]);
        $this->app->forgetInstance(\App\Library\SiteLeads\StaticSiteHosts::class);
    }

    private function refresh(): void
    {
        app(ClientRefresher::class)->refresh($this->ctx['agencyWorkspace']->fresh(), $this->ctx['clientBusiness']->fresh());
    }

    private function approve(AgencySeoTask $task): AgencySeoTask
    {
        app(Approvals::class)->approve($this->ctx['agencyOwner']->user, $this->ctx['agencyWorkspace']->fresh(), $task->uid, $task->token());

        return $task->fresh();
    }

    private function task(string $rule, ?string $subject = null): AgencySeoTask
    {
        return AgencySeoTask::query()->where('rule_id', $rule)->when($subject !== null, fn ($q) => $q->where('subject', $subject))->orderBy('id')->firstOrFail();
    }
}
