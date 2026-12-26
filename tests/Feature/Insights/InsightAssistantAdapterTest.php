<?php

namespace Tests\Feature\Insights;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Growth\Concerns\CreatesGrowthFixtures;
use Tests\TestCase;

/**
 * Against the real AI engine contract. Skipped until that code is in this
 * branch (os-creator1/os-ai PR #890).
 */
class InsightAssistantAdapterTest extends TestCase
{
    use CreatesGrowthFixtures;
    use RefreshDatabase;
    use Concerns\CreatesInsightFixtures;

    private const ROUTE = 'customer.workspaces.businesses.grove.recommendations';

    protected function setUp(): void
    {
        parent::setUp();

        if (! Route::has(self::ROUTE)) {
            $this->markTestSkipped('The AI engine recommendations API is not in this branch yet.');
        }

        config(['grove.api_enabled' => true, 'grove.enabled_modules' => ['*'], 'business_insights.enabled' => true]);
        $this->setUpGrowthBusiness();
    }

    public function test_the_engine_reports_our_findings_once_and_only_while_enabled(): void
    {
        config(['business_insights.enabled' => true]);
        $this->missedCall('+15550009999');
        $this->evaluateGrowth();
        $owner = \App\Models\Customer::query()->where('user_id', $this->business->customer_id)->firstOrFail();
        $this->authenticateAs($owner);
        $url = route(self::ROUTE, [$this->workspace->uid, $this->business->uid]);

        $items = $this->getJson($url)->assertOk()->json('recommendations');
        $titles = array_column($items, 'title');
        $this->assertContains('Missed calls with no follow-up', $titles);
        $this->assertSame(array_values(array_unique($titles)), $titles);

        config(['business_insights.enabled' => false]);
        foreach ($this->getJson($url)->assertOk()->json('recommendations') as $item) {
            $this->assertStringStartsWith('growth:', $item['id']);
        }
    }

    public function test_recommendation_buttons_preview_first_and_change_nothing_until_confirmed(): void
    {
        $this->actAsOwner();
        $this->overduePayment();
        $this->evaluateGrowth();
        $ids = [$this->workspace->uid, $this->business->uid];

        $insights = $this->getJson(route('customer.workspaces.businesses.insights.feed', $ids))->assertOk()->json('insights');
        $insight = collect($insights)->firstWhere('type', 'payments.overdue_balance:v1');
        $this->assertSame('prepare_payment_reminders', $insight['action']['proposal']['tool']);

        $sent = \Illuminate\Support\Facades\DB::table('business_documents')->get()->toJson();
        $proposal = $this->postJson(route('customer.workspaces.businesses.grove.actions.prepare', $ids), [
            'tool' => 'prepare_payment_reminders', 'args' => (object) [], 'client_request_id' => (string) \Illuminate\Support\Str::uuid(),
        ])->assertStatus(201)->json('proposal');

        $this->assertSame('1 payment reminder', $proposal['preview']['title']);

        $done = $this->postJson(route('customer.workspaces.businesses.grove.actions.confirm', [...$ids, $proposal['uid']]), ['confirmation_token' => $proposal['confirmation_token']]);
        $this->assertSame('handed_off', $done->assertOk()->json('state'), $done->getContent());
        $this->assertSame($sent, \Illuminate\Support\Facades\DB::table('business_documents')->get()->toJson());
    }

    public function test_no_button_is_offered_for_a_tool_the_engine_would_refuse(): void
    {
        $this->actAsOwner();
        $this->overduePayment();
        $this->evaluateGrowth();
        $ids = [$this->workspace->uid, $this->business->uid];
        // New engine tools stay off until their module is rolled out.
        config(['grove.enabled_modules' => []]);

        $insights = $this->getJson(route('customer.workspaces.businesses.insights.feed', $ids))->assertOk()->json('insights');
        $insight = collect($insights)->firstWhere('type', 'payments.overdue_balance:v1');

        $this->assertNull($insight['action']['proposal']);
        $this->assertNotEmpty($insight['action']['url']);
        $this->get(route('customer.workspaces.businesses.insights.index', $ids))->assertOk()->assertDontSee('data-bi-prepare="', false);
    }

    public function test_every_proposed_tool_and_arguments_are_accepted_by_the_engine(): void
    {
        $this->actAsOwner();
        $ids = [$this->workspace->uid, $this->business->uid];
        $actions = app(\App\Library\Insights\InsightActions::class);
        $seen = 0;

        foreach (['automations.missing_followup:v1' => [], 'schedule.availability_gaps:v1' => ['dates' => [now()->addWeek()->toDateString()]]] as $type => $evidence) {
            $wanted = $actions->for($this->business, (int) $this->business->customer_id, $type, $evidence);

            if ($wanted === null) {
                continue;
            }

            $seen++;
            $response = $this->postJson(route('customer.workspaces.businesses.grove.actions.prepare', $ids), [
                'tool' => $wanted['tool'], 'args' => (object) $wanted['args'], 'client_request_id' => (string) \Illuminate\Support\Str::uuid(),
            ]);
            $this->assertSame(201, $response->status(), $type . ': ' . $response->getContent());
        }

        $this->assertSame(2, $seen);
    }

    public function test_the_ai_home_panel_gets_the_fields_it_draws(): void
    {
        $this->actAsOwner();
        $this->overduePayment();
        $this->evaluateGrowth();
        $ids = [$this->workspace->uid, $this->business->uid];

        $item = $this->getJson(route('customer.workspaces.businesses.insights.feed', $ids) . '?limit=5')->assertOk()->json('insights.0');

        foreach (['id', 'title', 'headline', 'explanation', 'category_label', 'urgency', 'severity', 'evidence.summary', 'date_range.label', 'impact.assumption', 'impact.expected', 'confidence', 'detail_url', 'action.label'] as $path) {
            $this->assertNotNull(data_get($item, $path), $path);
        }

        $this->assertNotEmpty($this->getJson(route('customer.workspaces.businesses.insights.briefing', $ids))->assertOk()->json('lines'));
    }

    public function test_every_record_by_record_action_is_accepted_by_the_engine(): void
    {
        $this->actAsOwner(['business_advisor', 'view_contact', 'update_contact', 'delete_contact', 'create_contact', 'chat_box', 'payments_contracts', 'automations', 'website', 'access_backend']);
        $ids = [$this->workspace->uid, $this->business->uid];
        $planner = app(\App\Library\Insights\Actions\RecommendationActions::class);
        $user = \App\Models\User::query()->findOrFail($this->business->customer_id);
        $emails = app(\App\Library\Contacts\ContactEmailIdentity::class);

        $waiting = $this->crmContact($this->business, ['FIRST_NAME' => 'Dana'], '15550002222');
        $this->conversation([['incoming', 30]]);
        $deal = $this->deal($this->business, contact: $this->crmContact($this->business, ['FIRST_NAME' => 'Priya']), title: 'Spring gala');
        $emails->ensureField($deal->contact->contactGroup);
        $emails->save($deal->contact, 'priya@example.test');
        $this->document('signed', ['signed_at' => now()->subDays(20), 'contact_id' => $deal->contact_id], [[85000, -10]], 85000);

        $plans = [];

        foreach (['conversations.inbound_awaiting_reply:v1' => [], 'crm.stale_opportunities:v1' => ['uids' => [$deal->uid]], 'payments.overdue_balance:v1' => [], 'automations.missing_followup:v1' => []] as $type => $evidence) {
            $plans[$type] = $planner->plan($this->business->fresh(), $user->fresh(), $this->workspace->uid, $type, $evidence);
        }

        $tools = [];

        foreach ($plans as $type => $plan) {
            foreach ($plan['items'] as $item) {
                foreach ($item['actions'] as $action) {
                    if (! $action['available']) {
                        continue;
                    }

                    $response = $this->postJson(route('customer.workspaces.businesses.grove.actions.prepare', $ids), [
                        'tool' => $action['tool'], 'args' => $action['args'], 'client_request_id' => (string) \Illuminate\Support\Str::uuid(),
                    ]);
                    $this->assertSame(201, $response->status(), $type . ' ' . $action['tool'] . ': ' . $response->getContent());
                    $tools[] = $action['tool'];
                }
            }
        }

        foreach (['draft_reply', 'move_opportunity', 'send_email', 'build_automation'] as $expected) {
            $this->assertContains($expected, $tools, $expected . ' was never offered: ' . json_encode($plans));
        }

        // Preparing is all that happened: nothing was sent, moved or created.
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('chat_box_messages')->count());
        $this->assertSame((int) $deal->stage_id, (int) $deal->fresh()->stage_id);
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('automation_workflows')->count());
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('business_email_messages')->count());
    }

    public function test_contact_website_call_review_and_automation_actions_are_accepted_too(): void
    {
        $permissions = ['business_advisor', 'view_contact', 'update_contact', 'delete_contact', 'create_contact', 'chat_box', 'automations', 'website', 'view_google_business_profile', 'access_backend'];
        $this->actAsOwner($permissions);
        $ids = [$this->workspace->uid, $this->business->uid];
        $planner = app(\App\Library\Insights\Actions\RecommendationActions::class);
        $user = \App\Models\User::query()->findOrFail($this->business->customer_id);
        $db = \Illuminate\Support\Facades\DB::class;

        // Two records sharing an email address.
        $first = $this->crmContact($this->business, ['FIRST_NAME' => 'Ada']);
        app(\App\Library\Contacts\ContactEmailIdentity::class)->ensureField($first->contactGroup);

        foreach ([$first, $this->crmContact($this->business, ['FIRST_NAME' => 'Ada'])] as $contact) {
            app(\App\Library\Contacts\ContactEmailIdentity::class)->save($contact, 'ada@example.test');
        }

        $website = \App\Models\Website::create(['business_id' => $this->business->id, 'name' => 'Site', 'status' => \App\Enums\Website\WebsiteStatus::Draft]);
        \App\Models\WebsitePage::create(['website_id' => $website->id, 'title' => 'Home', 'slug' => null, 'is_home' => true, 'sections' => [], 'noindex' => false, 'sort_order' => 0]);

        $caller = $this->crmContact($this->business, ['FIRST_NAME' => 'Noor'], '15550007777');
        $this->missedCall('+15550007777');
        $db::table('business_voice_calls')->update(['contact_id' => $caller->id, 'created_at' => now()->subHours(5)]);
        $db::table('chat_boxes')->where('id', $this->conversation([['incoming', 200]]))->update(['to' => '15550007777']);

        $connection = \App\Models\BusinessGoogleConnection::create([
            'business_id' => $this->business->id, 'state' => \App\Enums\GoogleBusinessProfile\GoogleConnectionState::Active,
            'refresh_token_encrypted' => 'fake', 'connected_at' => now(),
        ]);
        $binding = \App\Models\BusinessGoogleLocation::create([
            'business_google_connection_id' => $connection->id, 'business_id' => $this->business->id, 'business_location_id' => $this->primaryLocation->id,
            'provider_account_resource_name' => 'accounts/A1', 'provider_location_resource_name' => 'locations/L1', 'has_voice_of_merchant' => true,
        ]);
        \App\Models\GbpPublishItem::create([
            'business_id' => $this->business->id, 'business_google_location_id' => $binding->id, 'kind' => 'review_reply', 'status' => 'draft',
            'source' => 'review', 'body' => 'Sorry to hear that.', 'review_resource_name' => 'locations/L1/reviews/R1',
            'review_rating' => 1, 'review_excerpt' => 'Terrible, I want a refund.',
        ]);

        $run = fn (string $type, array $evidence = []) => $planner->plan($this->business->fresh(), $user->fresh(), $this->workspace->uid, $type, $evidence);
        $prepare = function (array $action) use ($ids) {
            $response = $this->postJson(route('customer.workspaces.businesses.grove.actions.prepare', $ids), [
                'tool' => $action['tool'], 'args' => $action['args'], 'client_request_id' => (string) \Illuminate\Support\Str::uuid(),
            ]);
            $this->assertSame(201, $response->status(), $action['tool'] . ': ' . $response->getContent());

            return $response->json('proposal');
        };
        $only = function (array $plan): array {
            $this->assertNotEmpty($plan['items'], json_encode($plan));
            $action = $plan['items'][0]['actions'][0] ?? $this->fail(json_encode($plan));
            $this->assertTrue($action['available'], $action['tool'] . ': ' . $action['disabled_reason']);

            return $action;
        };

        $merge = $prepare($only($run('leads.duplicate_contacts:v1')));
        $this->assertNotEmpty($merge['preview']['lines']);
        $prepare($only($run('seo.technical_findings:v1')));
        $prepare($only($run('responses.missed_calls:v1')));

        $replies = $prepare($only($run('reviews.awaiting_reply:v1')));
        $this->assertStringStartsWith('Needs your attention', $replies['preview']['lines'][0]['label']);
        $done = $this->postJson(route('customer.workspaces.businesses.grove.actions.confirm', [...$ids, $replies['uid']]), ['confirmation_token' => $replies['confirmation_token']]);
        $this->assertSame('handed_off', $done->assertOk()->json('state'), $done->getContent());

        // Build the missing follow-up, confirm it, then offer to pause it once published.
        $build = $prepare($only($run('automations.missing_followup:v1')));
        $this->postJson(route('customer.workspaces.businesses.grove.actions.confirm', [...$ids, $build['uid']]), ['confirmation_token' => $build['confirmation_token']])->assertOk();
        $workflow = $db::table('automation_workflows')->where('business_id', $this->business->id)->first();
        $this->assertSame('draft', $workflow->status, 'A recommendation never switches an automation on');
        $db::table('automation_workflows')->where('id', $workflow->id)->update(['status' => 'published']);
        $prepare($only($run('automations.duplicate_sends:v1', ['uids' => [$workflow->uid]])));

        // Previews and hand-offs changed nothing else.
        $this->assertSame('draft', $db::table('gbp_publish_items')->value('status'));
        $this->assertSame(3 + 0, $db::table('contacts')->where('business_id', $this->business->id)->count());
        $this->assertNull($db::table('website_pages')->value('meta_description'));
    }

    private function overduePayment(): void
    {
        $this->document('signed', ['signed_at' => now()->subDays(20)], [[85000, -10]], 85000);
        // Unsigned: no payment is owed yet, so it must not be listed.
        $this->document('sent', ['title' => 'Unsigned quote'], [[40000, -5]], 40000);
    }

    private function actAsOwner(array $permissions = []): void
    {
        $customer = \App\Models\Customer::query()->where('user_id', $this->business->customer_id)->firstOrFail();
        $permissions === [] ? $this->authenticateAs($customer) : $this->authenticateAs($customer, $permissions);
    }
}
