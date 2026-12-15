<?php

namespace Tests\Feature\Crm\Visual;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Library\Forms\FormManager;
use App\Library\Forms\FormSubmissionService;
use App\Models\ChatBox;
use App\Models\CrmOpportunity;
use App\Models\CrmPipelineStage;
use App\Models\MessageSnippet;
use Carbon\Carbon;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Tests\Feature\Forms\Concerns\CreatesFormsFixtures;
use Tests\TestCase;

/**
 * NOT a regular test (the file name does not end in Test.php, so no suite picks it up).
 * The "CRM opportunity detail visual" workflow runs it by path against a DISPOSABLE, already
 * migrated MySQL database: it commits one fixture business shaped like the design export, mints a
 * file session for its owner and writes everything the browser run needs to storage/app/visual-fixture.json.
 */
class OpportunityDetailVisualFixture extends TestCase
{
    use CreatesFormsFixtures;

    public function test_build_fixture(): void
    {
        // Freeze the clock to the design's "Dec 14, 4:42 PM" only when asked (pixel comparison). By default every row carries
        // the real date, so the live conversation timeline never renders a day-old item for a thread that was just created.
        if (getenv('FIXTURE_FREEZE') === '1') {
            Carbon::setTestNow(Carbon::parse('2026-12-14 16:42:00'));
        }

        [$customer, $business, $workspace] = $this->formsTenant(WorkspacePlanTier::Growth, 'MaePhotoBooths');
        $user = $customer->user;
        $user->forceFill(['first_name' => 'Mae', 'last_name' => 'P.', 'email_verified_at' => now()])->save();
        $location = $this->formsLocation($business);
        $pipeline = $this->formsPipeline($business);

        // Stage names as in the design; extra stages of the standard template are archived.
        $names = ['New Lead', 'Auto Follow-Up', 'In Contact', 'Proposal Sent', 'Invoice Sent'];
        $active = CrmPipelineStage::query()->where('pipeline_id', $pipeline->id)->whereNull('archived_at')->orderBy('position')->orderBy('id')->get();
        foreach ($active as $i => $stage) {
            $i < count($names) ? $stage->forceFill(['name' => $names[$i]])->save() : $stage->forceFill(['archived_at' => now()])->save();
        }
        for ($i = $active->count(); $i < count($names); $i++) {
            app(\App\Library\Crm\CrmPipelineService::class)->addStage($pipeline, $names[$i]);
        }

        $form = app(FormManager::class)->activate($business, app(FormManager::class)->create($business, [
            'name' => 'maephotobooth', 'intro' => 'Tell us about your event.', 'submit_label' => 'Send', 'success_message' => 'Thanks.', 'create_opportunity' => true,
            'fields' => [
                ['label' => 'Your name', 'type' => 'text', 'required' => true, 'contact_name' => true],
                ['label' => 'Phone', 'type' => 'phone', 'required' => true],
                ['label' => 'Email', 'type' => 'email', 'required' => false],
                ['label' => 'Event', 'type' => 'text', 'required' => false],
                ['label' => 'Message', 'type' => 'textarea', 'required' => false],
            ],
        ]));
        $deployment = $this->deploy($business, $form, $location);
        $submission = app(FormSubmissionService::class)->submit($deployment->uid, [
            'your_name' => 'Lodakk O Brown', 'phone' => '+1 (555) 014-2290', 'email' => 'lodakk.brown@example.com',
            'event' => 'Birthday · 80 guests', 'message' => 'Looking for a 360 booth for a Saturday in March.',
            \App\Library\Forms\FormSubmissionService::TOKEN_FIELD => \App\Library\Forms\FormOperationToken::issue($deployment),
        ])->submission->fresh();

        $deal = CrmOpportunity::query()->findOrFail($submission->crm_opportunity_id);
        // Back to the real clock so "time in stage" reads 2 min, as in the design.
        Carbon::setTestNow();
        $deal->forceFill(['title' => 'Website quote request', 'stage_entered_at' => now()->subMinutes(2), 'owner_user_id' => $user->id])->save();

        \App\Models\CatalogItem::query()->create(['business_id' => $business->id, 'type' => 'package', 'name' => '360 Booth — 3 hours', 'price_minor' => 85000, 'currency_code' => 'USD']);

        // A text conversation and a snippet, so Text / Text a snippet have something real to open.
        $box = ChatBox::query()->create(['user_id' => $user->id, 'business_id' => $business->id, 'contact_id' => $submission->contact_id, 'location_id' => null, 'from' => '14155550000', 'to' => '15550142290']);
        \Illuminate\Support\Facades\DB::table('chat_box_messages')->insert(['box_id' => $box->id, 'message' => 'Hi Lodakk, thanks for reaching out!', 'direction' => 'outgoing', 'sms_type' => 'sms', 'send_by' => 'from', 'created_at' => now(), 'updated_at' => now()]);
        MessageSnippet::query()->create(['business_id' => $business->id, 'name' => 'Quick hello', 'shortcut' => 'hello', 'sms_enabled' => true, 'email_enabled' => false, 'sms_body' => 'Hi {{first_name}}, thanks for reaching out to us!', 'first_name_fallback' => 'there', 'version' => 1, 'created_by_user_id' => $user->id]);

        // A session for the owner, written where `php artisan serve` (SESSION_DRIVER=file) reads it.
        $sessionId = Str::random(40);
        $attributes = [
            '_token' => Str::random(40),
            Auth::guard('web')->getName() => $user->id,
            'permissions' => collect(array_merge(['access_backend'], $this->allCustomerPermissions())),
        ];
        // phpunit.xml forces the array session driver, so write the FILE session the served app reads.
        @mkdir(storage_path('framework/sessions'), 0775, true);
        (new \Illuminate\Session\FileSessionHandler(app('files'), storage_path('framework/sessions'), 525600))->write($sessionId, serialize($attributes));
        $name = config('session.cookie');
        $cookie = app('encrypter')->encrypt(CookieValuePrefix::create($name, app('encrypter')->getKey()) . $sessionId, false);

        $scope = [$workspace->uid, $business->uid];
        file_put_contents(storage_path('app/visual-fixture.json'), json_encode([
            'cookie' => ['name' => $name, 'value' => $cookie],
            'show' => route('customer.workspaces.businesses.crm.opportunities.show', [...$scope, $deal->uid], false),
            'board' => route('customer.workspaces.businesses.crm.board', $scope, false),
            'stages' => $names,
            'owner' => 'Mae P.',
            'contact_uid' => $submission->contact_id ? \App\Models\Contacts::query()->whereKey($submission->contact_id)->value('uid') : null,
        ], JSON_PRETTY_PRINT));

        $this->assertFileExists(storage_path('app/visual-fixture.json'));
    }
}
