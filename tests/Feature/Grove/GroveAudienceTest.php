<?php

namespace Tests\Feature\Grove;

use App\Models\Newsletter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\BusinessEmail\Concerns\CreatesBusinessEmailFixtures;
use Tests\TestCase;

/** A campaign approval is bound to the addresses it was shown for, not only to how many there were. */
class GroveAudienceTest extends TestCase
{
    use CreatesBusinessEmailFixtures;
    use RefreshDatabase;

    public function test_an_address_swapped_after_the_preview_stops_the_send(): void
    {
        Http::preventStrayRequests();
        $this->bindFakeEmailProviders();
        config(['grove.api_enabled' => true, 'grove.enabled_modules' => ['*']]);
        [$customer, $business, $workspace] = $this->emailTenant();
        $this->activeAccount($business);
        $this->contactWithEmails($business, ['ann@example.com'], null, 'Ann');
        $groupId = (int) DB::table('contact_groups')->where('business_id', $business->id)->value('id');
        $this->authenticateAs($customer);
        Queue::fake();

        $this->post(url('/workspaces/' . $workspace->uid . '/businesses/' . $business->uid . '/newsletters'), ['name' => 'Winter', 'mode' => 'simple'])->assertRedirect();
        $newsletter = Newsletter::query()->firstOrFail();
        $newsletter->forceFill(['subject' => 'Winter news', 'content' => ['mode' => 'simple', 'body' => 'Hello'], 'contact_group_id' => $groupId])->save();

        $url = fn (string $route, array $extra = []): string => route('customer.workspaces.businesses.grove.' . $route, array_merge([$workspace->uid, $business->uid], $extra));
        $prepared = $this->postJson($url('actions.prepare'), ['tool' => 'send_newsletter', 'args' => ['name' => 'Winter'], 'client_request_id' => (string) Str::uuid()]);
        $this->assertSame(201, $prepared->status(), $prepared->getContent());
        $action = $prepared->json('proposal');

        DB::table('contacts_custom_field')->where('value', 'ann@example.com')->update(['value' => 'someone-else@example.com']);
        $done = $this->postJson($url('actions.confirm', [$action['uid']]), ['confirmation_token' => $action['confirmation_token']]);

        $this->assertNotSame('completed', $done->json('state'), $done->getContent());
        $this->assertSame(Newsletter::STATUS_DRAFT, $newsletter->refresh()->status);
    }
}
