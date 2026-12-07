<?php

namespace Tests\Local;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Automations\Workflow\Calling\CallMeThenCallLeadTest;

/**
 * DISPOSABLE LOCAL BACKEND FIXTURE — not part of the normal suite (it skips unless LOCAL_FIXTURE=1).
 *
 * Builds the same fictional world the "Call me, then call the lead" tests use (one Business with a voice number, a staff member allowed to call,
 * a deployed lead form) into the *disposable* test database and LEAVES it there, so `php artisan serve` plus the mobile APK / a browser can use it.
 * Safety is the suite's own: TestDatabaseSafety refuses any database that does not look like a disposable test database, and every address
 * and number below is fictional (@example.test, 555 numbers). It writes the connection details to the file named by LOCAL_FIXTURE_OUT.
 *
 *   LOCAL_FIXTURE=1 LOCAL_FIXTURE_OUT=/tmp/fixture.json php artisan test tests/Local/SeedLocalCallFixtureTest.php --filter test_seed_local_call_fixture
 *
 * NOTE: this runs migrate:fresh on the configured test database first.
 */
class SeedLocalCallFixtureTest extends CallMeThenCallLeadTest
{
    /** Keep what the world builder wrote: no wrapping transaction to roll back. */
    public function beginDatabaseTransaction(): void
    {
    }

    public function test_seed_local_call_fixture(): void
    {
        if (getenv('LOCAL_FIXTURE') !== '1') {
            $this->markTestSkipped('Set LOCAL_FIXTURE=1 to build the disposable local fixture.');
        }

        $owner = User::findOrFail($this->owner->user_id ?? $this->owner->user->id);
        $owner->forceFill(['password' => Hash::make('Local-Fixture-Owner-1'), 'email_verified_at' => now(), 'two_factor' => 0])->save();
        $this->staffUser->forceFill(['password' => Hash::make('Local-Fixture-Staff-1')])->save();

        // The phone registrations the world builder made carry the frozen test clock; a real phone signs in itself.
        DB::table('mobile_devices')->delete();
        DB::table('personal_access_tokens')->delete();

        $number = DB::table('business_messaging_numbers')->where('voice_connection_id', 'conn_callcontrol_1')->value('phone_number');

        $out = [
            'owner' => ['email' => $owner->email, 'password' => 'Local-Fixture-Owner-1'],
            'staff' => ['email' => $this->staffUser->email, 'password' => 'Local-Fixture-Staff-1', 'user_id' => $this->staffUser->id, 'first_name' => $this->staffUser->first_name],
            'workspace_uid' => $this->workspace->uid,
            'business_uid' => $this->business->uid,
            'business_name' => $this->business->name,
            'voice_number' => $number,
            'form_deployment_uid' => $this->formA->uid,
            'form_url' => route('public.forms.show', [$this->formA->uid]),
            'builder_url' => route('customer.workspaces.businesses.automations.workflows.index', [$this->workspace->uid, $this->business->uid]),
        ];
        file_put_contents((string) (getenv('LOCAL_FIXTURE_OUT') ?: sys_get_temp_dir() . '/local-call-fixture.json'), json_encode($out, JSON_PRETTY_PRINT));
        $this->assertNotEmpty($number);
    }

    // The parent's scenarios are not run for the fixture build.
}
