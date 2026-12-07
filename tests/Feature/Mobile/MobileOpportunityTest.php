<?php

namespace Tests\Feature\Mobile;

use App\Models\ContactGroups;
use App\Models\Contacts;
use App\Models\CrmOpportunity;
use App\Models\CrmPipeline;
use App\Models\CrmPipelineStage;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\V1Acceptance\LeadLifecycle\LeadLifecycleTestCase;

/** The phone's pipeline on the REAL CRM services, permissions and Location ACL. Nothing leaves the process. */
class MobileOpportunityTest extends LeadLifecycleTestCase
{
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Http::preventStrayRequests();
        // Real customer permissions (view_contact / update_contact come from here, not from a user-id shortcut).
        $this->owner->permissions = \App\Models\Customer::customerPermissions();
        $this->owner->save();
        $user = $this->owner->user;
        $user->forceFill(['password' => Hash::make('correct-horse-battery'), 'email_verified_at' => now()])->save();
        $this->app['auth']->forgetGuards();
        $this->token = $this->postJson('/api/mobile/v1/auth/login', [
            'email' => $user->email, 'password' => 'correct-horse-battery',
            'device' => ['installation_id' => 'install-' . Str::random(8), 'platform' => 'android'],
        ])->assertOk()->json('data.token');
    }

    private function api(string $method, string $tail, array $body = [])
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer ' . $this->token])
            ->json($method, "/api/mobile/v1/workspaces/{$this->workspace->uid}/businesses/{$this->business->uid}/opportunities{$tail}", $body);
    }

    private function contact(string $phone = '14155550188'): Contacts
    {
        $group = ContactGroups::query()->where('business_id', $this->business->id)->first()
            ?? ContactGroups::create(['customer_id' => $this->business->customer_id, 'business_id' => $this->business->id, 'name' => 'Contacts', 'status' => true]);

        return Contacts::create([
            'customer_id' => $group->customer_id, 'business_id' => $this->business->id, 'location_id' => $this->locationA->id,
            'group_id' => $group->id, 'phone' => $phone, 'status' => Contacts::STATUS_SUBSCRIBE,
        ]);
    }

    public function test_create_move_edit_and_win_persist_and_show_on_a_fresh_board_read(): void
    {
        $pipelines = $this->api('GET', '/pipelines')->assertOk()->json('data');
        $this->assertNotEmpty($pipelines);
        $p = $pipelines[0];
        $this->assertGreaterThanOrEqual(2, count($p['stages']));
        $contact = $this->contact();

        $made = $this->api('POST', '', ['title' => 'Gala booth', 'contact_uid' => $contact->uid, 'pipeline_uid' => $p['uid'], 'value' => '900'])->assertCreated();
        $uid = $made->json('data.uid');
        $this->assertSame($p['stages'][0]['uid'], $made->json('data.stage.uid'));

        $board = $this->api('GET', '?pipeline=' . $p['uid'])->assertOk();
        $cards = collect($board->json('data.columns'))->pluck('cards')->flatten(1)->pluck('uid')->all();
        $this->assertContains($uid, $cards);

        $this->api('POST', "/{$uid}/move", ['stage_uid' => $p['stages'][1]['uid'], 'from_stage_uid' => $p['stages'][0]['uid']])->assertOk()->assertJsonPath('data.stage.uid', $p['stages'][1]['uid']);
        $this->assertSame($p['stages'][1]['uid'], CrmPipelineStage::find(CrmOpportunity::where('uid', $uid)->value('stage_id'))->uid);

        // A stale "from" stage is a 409 conflict, and the deal does not move.
        $this->api('POST', "/{$uid}/move", ['stage_uid' => $p['stages'][0]['uid'], 'from_stage_uid' => $p['stages'][0]['uid']])->assertStatus(409)->assertJsonPath('error.code', 'stage_conflict');
        $this->assertSame($p['stages'][1]['uid'], $this->api('GET', "/{$uid}")->json('data.stage.uid'));

        $this->api('POST', "/{$uid}", ['title' => 'Gala booth (updated)', 'value' => '950'])->assertOk()->assertJsonPath('data.title', 'Gala booth (updated)');
        $this->api('POST', "/{$uid}/won")->assertOk()->assertJsonPath('data.status', 'won');
        $this->assertSame('won', CrmOpportunity::where('uid', $uid)->first()->status->value);
        $this->api('POST', "/{$uid}/reopen")->assertOk()->assertJsonPath('data.status', 'open');
        $this->api('POST', "/{$uid}/lost", ['reason' => 'Went elsewhere'])->assertOk()->assertJsonPath('data.status', 'lost')->assertJsonPath('data.lost_reason', 'Went elsewhere');

        $history = $this->api('GET', "/{$uid}")->json('data.history');
        $this->assertNotEmpty($history);
    }

    public function test_validation_and_foreign_records_are_refused_without_writing(): void
    {
        $r0 = $this->api('GET', '/pipelines');
        $p = $r0->json('data.0');
        $contact = $this->contact();
        $before = CrmOpportunity::count();

        $this->api('POST', '', ['title' => '', 'contact_uid' => $contact->uid, 'pipeline_uid' => $p['uid']])->assertStatus(422);
        $this->api('POST', '', ['title' => 'X', 'contact_uid' => (string) Str::uuid(), 'pipeline_uid' => $p['uid']])->assertNotFound();
        $this->api('POST', '', ['title' => 'X', 'contact_uid' => $contact->uid, 'pipeline_uid' => (string) Str::uuid()])->assertNotFound();
        $this->assertSame($before, CrmOpportunity::count());

        $this->api('GET', '/' . Str::uuid())->assertNotFound();
        $this->api('POST', '/' . Str::uuid() . '/won')->assertNotFound();

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer ' . $this->token])
            ->getJson("/api/mobile/v1/workspaces/" . Str::uuid() . "/businesses/{$this->business->uid}/opportunities")->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer bad'])->getJson("/api/mobile/v1/workspaces/{$this->workspace->uid}/businesses/{$this->business->uid}/opportunities")->assertUnauthorized();
    }

    public function test_the_business_feature_list_advertises_opportunities_and_calendar_to_an_entitled_owner(): void
    {
        $this->app['auth']->forgetGuards();
        $r = $this->withHeaders(['Authorization' => 'Bearer ' . $this->token])->getJson('/api/mobile/v1/businesses')->assertOk();
        $f = $r->json('data.businesses.0.features');
        $this->assertTrue($f['opportunities']);
        $this->assertTrue($f['calendar']);
    }
}
