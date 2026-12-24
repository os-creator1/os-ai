<?php

namespace Tests\Feature\GuidedSetup;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Models\AutomationWorkflow;
use App\Models\BookingType;
use App\Models\CatalogItem;
use App\Models\ContactGroups;
use App\Models\CrmPipeline;
use App\Models\CustomFieldDefinition;
use App\Models\DocumentTemplate;
use App\Models\Form;
use App\Models\GuidedSetupArtifact;
use App\Models\GuidedSetupSession;
use App\Models\MessageSnippet;
use App\Models\Tag;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\GuidedSetup\Concerns\SetsUpGuidedSetup;
use Tests\TestCase;

class GuidedSetupFlowTest extends TestCase
{
    use RefreshDatabase;
    use SetsUpGuidedSetup;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGuidedSetup();
    }

    public function test_everything_is_absent_while_the_flag_is_off(): void
    {
        [, $business] = $this->owner();
        $session = $this->startSetup($business->uid);
        config(['guided_setup.enabled' => false]);

        $this->get(route('customer.guided-setup.index'))->assertNotFound();
        $this->get(route('customer.guided-setup.show', ['session' => $session->uid]))->assertNotFound();
        $this->post(route('customer.guided-setup.build', ['session' => $session->uid]))->assertNotFound();
    }

    public function test_the_existing_onboarding_offers_it_only_while_the_flag_is_on(): void
    {
        $customer = $this->createCustomer();
        $this->signIn($customer);

        $this->followingRedirects()->get(route('customer.onboarding.show'))->assertOk()->assertSee('data-role="guided-setup-offer"', false);
        config(['guided_setup.enabled' => false]);
        $this->followingRedirects()->get(route('customer.onboarding.show'))->assertOk()->assertDontSee('guided-setup-offer', false);
    }

    public function test_it_opens_with_the_website_question_and_resumes_the_same_setup(): void
    {
        [, $business] = $this->owner();

        $this->get(route('customer.guided-setup.index'))->assertOk()->assertSee("Let's set up your business. What's your website?", false);
        $first = $this->startSetup($business->uid);
        $second = $this->startSetup($business->uid);

        $this->assertSame($first->id, $second->id);
        $this->get(route('customer.guided-setup.index'))->assertRedirect(route('customer.guided-setup.show', ['session' => $first->uid]));
        $this->get(route('customer.guided-setup.show', ['session' => $first->uid]))->assertOk()->assertSee('Share what you have');
    }

    public function test_reading_a_website_stores_sourced_suggestions_and_changes_nothing_else(): void
    {
        [, $business] = $this->owner();
        $this->boothSite();
        $session = $this->startSetup($business->uid);

        $this->say($session, 'snapbooth.example');

        $found = $session->suggestions()->get();
        $packages = $found->where('field_key', 'package')->pluck('value.price_minor', 'value.name')->all();
        $this->assertSame(45000, $packages['Classic Package'] ?? null);
        $this->assertSame(65000, $packages['Deluxe Package'] ?? null);
        $this->assertSame('hello@snapbooth.example', $found->firstWhere('field_key', 'business.email')?->value['text']);
        $this->assertNotNull($found->firstWhere('field_key', 'faq'));
        $this->assertSame(25, $found->firstWhere('field_key', 'policy.deposit')?->value['percent']);
        $this->assertTrue($found->every(fn ($s) => $s->status === 'suggested' && $s->evidence !== '' && $s->source_id !== null));
        $this->assertSame(0, CatalogItem::query()->where('business_id', $business->id)->count());

        // Only the owner's own host was requested.
        $this->assertNotEmpty($this->transport->requestedUrls());
        foreach ($this->transport->requestedUrls() as $request) {
            $this->assertStringContainsString('snapbooth.example', is_string($request) ? $request : json_encode($request));
        }
    }

    public function test_a_private_address_is_refused_and_can_be_retried(): void
    {
        [, $business] = $this->owner();
        $session = $this->startSetup($business->uid);
        $this->resolver->set('intranet.example', ['10.0.0.5']);

        foreach (['http://127.0.0.1/', 'http://169.254.169.254/latest/meta-data', 'https://intranet.example'] as $address) {
            $this->post(route('customer.guided-setup.website', ['session' => $session->uid]), ['url' => $address])->assertRedirect();
        }

        $sources = $session->sources()->get();
        $this->assertSame(['failed', 'failed', 'failed'], $sources->pluck('status')->all());
        $this->assertSame(0, $session->suggestions()->count());
        $this->assertSame([], $this->transport->requestedUrls());
        $this->post(route('customer.guided-setup.retry', ['session' => $session->uid, 'source' => $sources[0]->uid]))->assertRedirect();
        $this->assertSame('failed', $sources[0]->fresh()->status);
    }

    public function test_secrets_are_refused_and_never_stored(): void
    {
        [, $business] = $this->owner();
        $session = $this->startSetup($business->uid);

        $this->say($session, 'my gmail password is hunter2hunter2');
        $this->say($session, 'card 4242 4242 4242 4242');

        $stored = $session->messages()->get()->pluck('body')->implode(' ').$session->sources()->get()->pluck('body')->implode(' ');
        $this->assertStringNotContainsString('hunter2', $stored);
        $this->assertStringNotContainsString('4242', $stored);
        $this->assertStringContainsString("don't send passwords", $stored);
    }

    public function test_conversation_answers_skips_edits_and_points_to_connections(): void
    {
        [, $business] = $this->owner();
        $session = $this->startSetup($business->uid);

        $this->say($session, 'Connect my email');
        $card = $session->messages()->where('kind', 'connection')->first();
        $this->assertSame('email', $card?->payload['connection']);
        $this->say($session, 'Use my Google Calendar');
        $this->say($session, 'Set up my business phone');
        $this->assertSame(['email', 'calendar', 'phone'], $session->messages()->where('kind', 'connection')->get()->pluck('payload.connection')->all());

        $this->say($session, 'skip');
        $this->assertCount(1, $session->fresh()->skipped);

        $this->say($session, 'change my email to bookings@snapbooth.example');
        $this->assertSame('bookings@snapbooth.example', $session->suggestions()->where('field_key', 'business.email')->first()->value['text']);

        $id = (string) \Illuminate\Support\Str::uuid();
        $before = $session->messages()->where('role', 'user')->count();
        foreach ([1, 2] as $_) {
            $this->post(route('customer.guided-setup.message', ['session' => $session->uid]), ['text' => 'We serve Austin and Round Rock', 'client_message_id' => $id]);
        }
        $this->assertSame($before + 1, $session->messages()->where('role', 'user')->count());
    }

    public function test_confirmed_details_build_an_editable_account_once(): void
    {
        [, $business] = $this->owner();
        $business->forceFill(['phone' => '+1 555 000 1111'])->save();
        $this->boothSite();
        $session = $this->startSetup($business->uid);
        $this->say($session, 'snapbooth.example');
        $this->post(route('customer.guided-setup.confirm-all', ['session' => $session->uid]))->assertRedirect();
        $session->refresh()->forceFill(['playbook_key' => 'photo_booth'])->save();
        $this->answerLocale($session);

        $this->post(route('customer.guided-setup.build', ['session' => $session->uid]))->assertRedirect();
        $session->refresh();

        $failed = array_filter($session->results, fn (array $r) => $r['status'] === 'failed');
        $this->assertSame([], $failed);
        $this->assertSame(GuidedSetupSession::CONFIGURED, $session->status);

        // Existing details are kept; blanks are filled.
        $business->refresh();
        $this->assertSame('+1 555 000 1111', $business->phone);
        $this->assertSame('hello@snapbooth.example', $business->email);

        $this->assertSame(['Classic Package', 'Deluxe Package'], CatalogItem::query()->where('business_id', $business->id)->orderBy('name')->pluck('name')->all());
        $this->assertSame(1, CrmPipeline::query()->forBusiness($business)->count());
        $form = Form::query()->where('business_id', $business->id)->firstOrFail();

        // Every industry question saves into its contact field, and the templates use the same fields.
        $fields = CustomFieldDefinition::query()->where('business_id', $business->id)->get()->keyBy('label');
        $mapped = collect($form->currentVersion()->fields)->pluck('custom_field_uid', 'label')->filter();
        foreach (['Event date' => 'Event date', 'Start time' => 'Start time', 'How many hours?' => 'Duration (hours)', 'Venue' => 'Venue', 'How many guests?' => 'Guest count', 'Which booth are you interested in?' => 'Booth type', 'Backdrop preference' => 'Backdrop', 'Anything else you would like?' => 'Additional services'] as $question => $field) {
            $this->assertSame($fields[$field]->uid, $mapped[$question] ?? null, $question);
        }
        $snippet = MessageSnippet::query()->where('business_id', $business->id)->where('shortcut', 'confirm')->firstOrFail();
        $this->assertStringContainsString($fields['Event date']->token(), $snippet->sms_body);
        $this->assertStringContainsString($fields['Venue']->token(), $snippet->sms_body);
        $this->assertNotSame('active', $form->lifecycle_state->value);
        $this->assertFalse((bool) BookingType::query()->whereIn('business_location_id', $business->locations()->pluck('id'))->firstOrFail()->is_active);
        $this->assertSame(0, AutomationWorkflow::query()->where('business_id', $business->id)->whereNotNull('published_version_id')->count());
        $this->assertSame(2, AutomationWorkflow::query()->where('business_id', $business->id)->count());
        $this->assertSame(1, DocumentTemplate::query()->where('business_id', $business->id)->count());

        $snapshot = $this->counts($business);
        CatalogItem::query()->where('business_id', $business->id)->where('name', 'Classic Package')->update(['price_minor' => 99900]);

        $this->post(route('customer.guided-setup.build', ['session' => $session->uid]))->assertRedirect();

        $this->assertSame($snapshot, $this->counts($business));
        $this->assertSame(99900, (int) CatalogItem::query()->where('business_id', $business->id)->where('name', 'Classic Package')->value('price_minor'));

        // The checklist, activation and finishing.
        $this->get(route('customer.guided-setup.show', ['session' => $session->uid]))->assertOk()
            ->assertSee('Your checklist')->assertSee('Switch on your "Request a quote" form');
        $this->post(route('customer.guided-setup.approve', ['session' => $session->uid]), ['items' => ['form', 'booking:not-real']])->assertRedirect();
        $this->assertSame('active', $form->fresh()->lifecycle_state->value);
        $this->assertFalse((bool) BookingType::query()->whereIn('business_location_id', $business->locations()->pluck('id'))->firstOrFail()->is_active);
        $this->post(route('customer.guided-setup.finish', ['session' => $session->uid]))->assertRedirect();
        $this->assertSame(GuidedSetupSession::ACTIVATED, $session->fresh()->status);
        $this->assertSame(0, \DB::table('automation_enrollments')->count());
    }

    public function test_a_new_customer_without_a_business_gets_one_through_the_ordinary_onboarding(): void
    {
        $customer = $this->createCustomer();
        $this->signIn($customer);
        $session = $this->startSetup();

        $this->post(route('customer.guided-setup.build', ['session' => $session->uid]))->assertRedirect()->assertSessionHas('guided_setup_problem');
        $this->assertSame(0, \App\Models\Business::query()->where('customer_id', $customer->user_id)->count());

        $this->say($session, 'Lens and Light Studio');
        $this->post(route('customer.guided-setup.answer', ['session' => $session->uid]), ['key' => 'industry', 'value' => 'general_photography']);
        $this->answerLocale($session);
        $this->post(route('customer.guided-setup.build', ['session' => $session->uid]))->assertRedirect();

        $business = \App\Models\Business::query()->where('customer_id', $customer->user_id)->sole();
        $this->assertSame('Lens and Light Studio', $business->name);
        // No service yet, so the ordinary onboarding is not complete and the Business is not activated.
        $this->assertSame('draft', $business->status->value);
        $this->assertSame([], array_filter($session->fresh()->results, fn (array $r) => $r['status'] === 'failed'));
    }

    public function test_parts_the_plan_does_not_include_are_reported_and_not_built(): void
    {
        ['customer' => $customer, 'business' => $business] = $this->createIndependentWorkspaceBusiness(businessName: 'Unpaid Booths');
        $this->signIn($customer);
        $session = $this->startSetup($business->uid);
        $session->forceFill(['playbook_key' => 'photo_booth'])->save();

        $this->post(route('customer.guided-setup.build', ['session' => $session->uid]))->assertRedirect();

        $results = $session->fresh()->results;
        foreach (['pipeline', 'quote_form', 'follow_ups', 'contract'] as $part) {
            $this->assertSame('needs_plan', $results[$part]['status'], $part);
        }
        $this->assertSame(0, CrmPipeline::query()->forBusiness($business)->count());
        $this->assertSame(0, Form::query()->where('business_id', $business->id)->count());
    }

    public function test_another_account_cannot_see_or_change_a_setup(): void
    {
        [, $business] = $this->owner();
        $session = $this->startSetup($business->uid);
        $this->say($session, 'change my email to mine@snapbooth.example');
        $card = $session->suggestions()->firstOrFail();

        [, $other] = $this->owner(WorkspacePlanTier::Growth, 'Other Co');
        $mine = $this->startSetup($other->uid);

        $this->get(route('customer.guided-setup.show', ['session' => $session->uid]))->assertNotFound();
        $this->get(route('customer.guided-setup.panel', ['session' => $session->uid]))->assertNotFound();
        foreach (['message' => ['text' => 'hi'], 'build' => [], 'finish' => [], 'abandon' => [], 'website' => ['url' => 'a.example']] as $action => $input) {
            $this->post(route('customer.guided-setup.'.$action, ['session' => $session->uid]), $input)->assertNotFound();
        }
        $this->post(route('customer.guided-setup.suggestion', ['session' => $mine->uid, 'suggestion' => $card->uid]), ['action' => 'reject'])->assertNotFound();
        $this->post(route('customer.guided-setup.start'), ['business' => $business->uid])->assertNotFound();
        $this->assertSame('edited', $card->fresh()->status);
    }

    private function answerLocale(GuidedSetupSession $session): void
    {
        $this->post(route('customer.guided-setup.answer', ['session' => $session->uid]), [
            'key' => 'locale', 'country_code' => 'US', 'timezone' => 'America/Chicago', 'currency_code' => 'USD',
            'service_mode' => 'service_area', 'city' => 'Austin', 'region' => 'TX',
        ])->assertRedirect()->assertSessionHasNoErrors();
    }

    /** @return array<string, int> */
    private function counts(\App\Models\Business $business): array
    {
        $counts = [];
        foreach ([CatalogItem::class, ContactGroups::class, CrmPipeline::class, CustomFieldDefinition::class, Tag::class, Form::class, MessageSnippet::class, DocumentTemplate::class, AutomationWorkflow::class, GuidedSetupArtifact::class] as $model) {
            $counts[class_basename($model)] = $model::query()->where('business_id', $business->id)->count();
        }

        return $counts;
    }
}
