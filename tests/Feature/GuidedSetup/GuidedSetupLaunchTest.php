<?php

namespace Tests\Feature\GuidedSetup;

use App\Jobs\GuidedSetup\ReadGuidedSetupSources;
use App\Library\GuidedSetup\Discovery\OcrReader;
use App\Models\CatalogItem;
use App\Models\Currency;
use App\Models\Form;
use App\Models\GuidedSetupSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\GuidedSetup\Concerns\SetsUpGuidedSetup;
use Tests\TestCase;

/** Nothing optional being missing or failing may leave an owner stuck, and the server can be checked before launch. */
class GuidedSetupLaunchTest extends TestCase
{
    use RefreshDatabase;
    use SetsUpGuidedSetup;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGuidedSetup();
    }

    private function show(GuidedSetupSession $session)
    {
        return $this->get(route('customer.guided-setup.show', ['session' => $session->uid]))->assertOk();
    }

    public function test_an_existing_customer_leaves_and_resumes_the_same_setup(): void
    {
        [, $business] = $this->owner();
        $session = $this->startSetup($business->uid);
        $this->say($session, 'We run a photo booth. We offer open-air booth.');
        $before = $session->fresh()->messages()->count();

        $this->app['auth']->logout();
        [$same] = [$this->signIn($business->customer)];
        $again = $this->startSetup($business->uid);

        $this->assertSame($session->id, $again->id);
        $this->assertSame(1, GuidedSetupSession::query()->count());
        $this->assertGreaterThanOrEqual($before, $again->messages()->count());
        $this->show($again);
    }

    public function test_a_website_that_cannot_be_read_still_leads_to_a_built_account_by_hand(): void
    {
        [, $business] = $this->owner();
        $session = $this->startSetup($business->uid);
        $id = ['session' => $session->uid];
        $this->resolver->set('broken.example', ['10.0.0.5']);
        $this->post(route('customer.guided-setup.website', $id), ['url' => 'https://broken.example'])->assertRedirect();
        $this->assertSame('failed', $session->sources()->sole()->status);

        $this->show($session)->assertSee('Retry');
        $this->post(route('customer.guided-setup.answer', $id), ['key' => 'industry', 'value' => 'photo_booth']);
        $this->post(route('customer.guided-setup.answer', $id), ['key' => 'services', 'value' => 'Open-air booth'])->assertRedirect();
        $this->post(route('customer.guided-setup.build', $id))->assertRedirect();

        $this->assertNotNull($session->fresh()->configured_at);
        $this->assertSame(1, Form::query()->where('business_id', $business->id)->count());
        $this->assertSame(0, CatalogItem::query()->where('business_id', $business->id)->count(), 'nothing was made up');
    }

    public function test_a_worker_that_never_runs_does_not_hold_the_setup(): void
    {
        [, $business] = $this->owner();
        $session = $this->startSetup($business->uid);
        Queue::fake();
        $this->boothSite();
        $this->post(route('customer.guided-setup.website', ['session' => $session->uid]), ['url' => 'https://snapbooth.example'])->assertRedirect();

        $this->travel(10)->minutes();
        $this->show($session)->assertSee('Retry')->assertSee('gs-question', false);
        $this->post(route('customer.guided-setup.answer', ['session' => $session->uid]), ['key' => 'industry', 'value' => 'photo_booth']);
        $this->post(route('customer.guided-setup.build', ['session' => $session->uid]))->assertRedirect();
        $this->assertNotNull($session->fresh()->configured_at);
    }

    public function test_without_ocr_tools_pictures_are_not_offered_and_a_waiting_scan_fails_softly(): void
    {
        [, $business] = $this->owner();
        $session = $this->startSetup($business->uid);
        config(['guided_setup.ocr.tesseract' => '/nowhere/tesseract', 'guided_setup.ocr.pdftoppm' => '/nowhere/pdftoppm']);
        $this->assertFalse(app(OcrReader::class)->available());

        $this->post(route('customer.guided-setup.files', ['session' => $session->uid]), ['kind' => 'price_list', 'file' => UploadedFile::fake()->image('menu.png', 600, 600)])->assertSessionHasErrors('file');
        $this->assertSame(0, $session->sources()->count());
        // A scan queued before the tools were removed.
        $png = UploadedFile::fake()->image('menu.png', 600, 600);
        app(\App\Library\GuidedSetup\Discovery\DiscoveryRunner::class)->addScan($session, 'price_list', 'menu.png', (string) file_get_contents($png->getRealPath()), 'image/png');

        $this->assertSame('failed', $session->sources()->sole()->status);
        $this->show($session)->assertSee('gs-question', false);
    }

    public function test_a_queue_that_would_start_a_long_read_twice_turns_ocr_off(): void
    {
        config(['queue.default' => 'redis', 'queue.connections.redis.retry_after' => 90]);
        $this->assertFalse(ReadGuidedSetupSources::queueCanHoldIt());
        $this->assertFalse(app(OcrReader::class)->available());

        config(['queue.connections.redis.retry_after' => 600]);
        $this->assertTrue(ReadGuidedSetupSources::queueCanHoldIt());
    }

    public function test_with_no_currency_an_existing_business_keeps_its_own_and_a_new_owner_is_told(): void
    {
        config(['guided_setup.auto_for_new' => true]);
        Currency::query()->update(['status' => false]);
        [, $business] = $this->owner();
        $session = $this->startSetup($business->uid);
        $this->show($session);

        $onboarding = \App\Models\CustomerOnboarding::query()->make(['customer_id' => $business->customer_id]);
        $this->assertFalse(app(\App\Library\GuidedSetup\SetupStatus::class)->startsAutomatically(request(), $onboarding), 'not sent into a form they cannot finish');

        [$other] = [$this->createCustomer()];
        $this->signIn($other);
        $fresh = GuidedSetupSession::create(['user_id' => $other->user_id, 'status' => 'open', 'step' => 'discover', 'started_at' => now()]);
        $fresh->forceFill(['answers' => ['business_name' => 'Nova'], 'playbook_key' => 'photo_booth'])->save();
        app(\App\Library\GuidedSetup\SuggestionStore::class)->state($fresh, 'business.name', '', ['text' => 'Nova']);
        $this->show($fresh)->assertSee('No currency is available on this system yet');
    }

    public function test_the_readiness_command_reports_blockers_and_never_shows_a_secret(): void
    {
        config([
            'queue.default' => 'database', 'services.google_business_profile.client_secret' => 'TOP-SECRET-VALUE',
            'business_email.google' => ['client_id' => 'ID-VALUE', 'client_secret' => 'ANOTHER-SECRET', 'redirect' => 'https://x.example/cb'],
        ]);
        $owner = $this->createCustomer();
        Currency::query()->updateOrCreate(['code' => 'USD'], ['uid' => uniqid(), 'name' => 'US Dollar', 'format' => '${PRICE}', 'status' => true, 'user_id' => $owner->user_id]);
        $tables = fn () => array_map(fn (string $t) => \Illuminate\Support\Facades\DB::table($t)->count(), ['jobs', 'guided_setup_sessions', 'currencies']);
        $before = $tables();

        $this->assertSame(0, Artisan::call('guided-setup:ready'));
        $output = Artisan::output();
        $this->assertStringContainsString('active currencies', $output);
        $this->assertStringNotContainsString('SECRET', $output);
        $this->assertStringNotContainsString('ID-VALUE', $output);
        $this->assertSame($before, $tables());

        Currency::query()->update(['status' => false]);
        config(['queue.default' => 'sync']);
        $this->assertSame(1, Artisan::call('guided-setup:ready'));
    }
}
