<?php

namespace Tests\Feature\GuidedSetup;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Models\Business;
use App\Models\GuidedSetupSession;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Feature\GuidedSetup\Concerns\SetsUpGuidedSetup;
use Tests\TestCase;

class GuidedSetupAgencyPrepareTest extends TestCase
{
    use RefreshDatabase;
    use SetsUpGuidedSetup;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGuidedSetup();
    }

    public function test_four_details_prepare_a_draft_that_reads_the_website_and_reports_what_is_left(): void
    {
        [, , $agency] = $this->owner(WorkspacePlanTier::Agency, 'Bright Agency');
        $this->boothSite();
        $before = [Business::query()->count(), Workspace::query()->count()];

        $this->post(route('customer.guided-setup.agency.drafts.store', ['workspaceUid' => $agency->uid]), [
            'name' => 'Snap Booth Co', 'website' => 'snapbooth.example', 'email' => 'Sam@SnapBooth.example', 'type' => 'photo_booth',
        ])->assertSessionHasNoErrors();

        $draft = GuidedSetupSession::query()->latest('id')->firstOrFail();
        $this->assertSame(['photo_booth', 'sam@snapbooth.example'], [$draft->playbook_key, $draft->client_email]);
        $this->assertSame('ready', $draft->sources()->firstOrFail()->status);
        $this->assertGreaterThan(0, $draft->suggestions()->where('field_key', 'package')->count());
        $this->assertSame($before, [Business::query()->count(), Workspace::query()->count()]);
        Mail::assertNothingSent();
        Notification::assertNothingSent();

        $this->get(route('customer.guided-setup.agency.index', ['workspaceUid' => $agency->uid]))->assertOk()
            ->assertSee('2 packages')->assertSee('Event bookings pipeline')->assertSee('Country, timezone and currency')->assertSee('Only the client can');
    }

    public function test_a_spreadsheet_prepares_one_separate_draft_per_row_and_reports_bad_rows(): void
    {
        [, , $agency] = $this->owner(WorkspacePlanTier::Agency, 'Bright Agency');
        $book = new Spreadsheet();
        $book->getActiveSheet()->fromArray([
            ['Business name', 'Website URL', 'Client email', 'Business type'],
            ['Alpha DJs', '', 'a@alpha.example', 'Mobile DJ'],
            ['Beta Rentals', 'http://127.0.0.1/', 'b@beta.example', 'event rental'],
            ['Gamma', '', 'not-an-email', ''],
        ]);
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        (new Xlsx($book))->save($path);

        $this->post(route('customer.guided-setup.agency.import', ['workspaceUid' => $agency->uid]), ['file' => new UploadedFile($path, 'clients.xlsx', null, null, true)])
            ->assertSessionHasErrors();

        $drafts = GuidedSetupSession::query()->where('agency_workspace_id', $agency->id)->orderBy('label')->get();
        $this->assertSame(['Alpha DJs', 'Beta Rentals'], $drafts->pluck('label')->all());
        $this->assertSame(['dj', 'event_rental'], $drafts->pluck('playbook_key')->all());
        $this->assertSame('failed', $drafts[1]->sources()->firstOrFail()->status);
        $this->assertSame([], $this->transport->requestedUrls(), 'A private address is never requested.');
        $this->get(route('customer.guided-setup.agency.index', ['workspaceUid' => $agency->uid]))->assertOk()->assertSee("Couldn't read")->assertSee('Needs a look');
    }
}
