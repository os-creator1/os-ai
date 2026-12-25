<?php

namespace Tests\Feature\Grove;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Models\WorkspaceMemberInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\Feature\Assistant\Concerns\AssistantTestSupport;
use Tests\TestCase;

class GroveTeamTest extends TestCase
{
    use RefreshDatabase;
    use AssistantTestSupport;

    public function test_an_invitation_needs_the_password_again_and_is_sent_once(): void
    {
        Mail::fake();
        Notification::fake();
        $this->bootAssistant();
        config(['grove.api_enabled' => true, 'grove.enabled_modules' => ['*']]);
        [$customer, $business, $workspace] = $this->tenant(WorkspacePlanTier::Growth, 'Team Venue', 'Team Account');
        $customer->user->forceFill(['password' => Hash::make('correct horse')])->save();
        $this->authenticateAs($customer);
        $url = fn (string $route, array $extra = []): string => route('customer.workspaces.businesses.grove.' . $route, array_merge([$workspace->uid, $business->uid], $extra));

        $action = $this->postJson($url('actions.prepare'), ['tool' => 'invite_team_member', 'args' => ['email' => 'new@x.test'], 'client_request_id' => (string) Str::uuid()])->assertCreated()->json('proposal');
        $this->assertTrue($action['requires_password']);

        $confirm = fn (array $extra) => $this->postJson($url('actions.confirm', [$action['uid']]), ['confirmation_token' => $action['confirmation_token']] + $extra);
        $confirm([])->assertStatus(403)->assertJsonPath('error.code', 'step_up_required');
        $confirm(['password' => 'wrong'])->assertStatus(403);
        $this->assertSame(0, WorkspaceMemberInvitation::query()->count());

        $confirm(['password' => 'correct horse'])->assertOk()->assertJsonPath('state', 'completed');
        $this->assertSame(1, WorkspaceMemberInvitation::query()->count());
        $this->postJson($url('reads', ['team']), ['args' => []])->assertOk()->assertJsonPath('data.pending_invitations', 1);
        $this->postJson($url('reads', ['plan_features']), ['args' => []])->assertOk()->assertJsonPath('available', true);
    }
}
