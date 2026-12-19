<?php

namespace Tests\Feature\Crm\Tags;

use App\Enums\Automation\Workflow\WorkflowTriggerType;
use App\Library\Crm\TagManager;
use App\Models\Business;
use App\Models\Contacts;
use App\Models\Tag;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Automations\Workflow\Foundations\Support\BuildsFoundationWorkflows;
use Tests\Feature\Crm\Concerns\CreatesCrmFixtures;
use Tests\TestCase;

/**
 * Bulk tagging x automations x tenants.
 *
 * Adding a tag by hand is a real "tag added" occurrence, so a live automation on that tag hears it — once per contact
 * that actually gained the tag. Everything else (creating a tag, removing one, a request that is refused, a repeat that
 * changes nothing, another business's workflows) starts nothing. A positive control proves the silence means something.
 */
class BulkTagAutomationBoundaryTest extends TestCase
{
    use RefreshDatabase;
    use CreatesCrmFixtures;
    use BuildsFoundationWorkflows;

    protected function setUp(): void
    {
        parent::setUp();
        // Enrollment is what is asserted; no journey is advanced.
        Bus::fake([\App\Jobs\Automation\Workflow\AdvanceWorkflowEnrollment::class]);
    }

    private function bulk(Workspace $workspace, Business $business, string $action, array $contacts, array $tags)
    {
        return $this->postJson(
            route('customer.workspaces.businesses.tags.bulk', [$workspace->uid, $business->uid]),
            ['action' => $action, 'contact_uids' => array_map(fn (Contacts $c) => $c->uid, $contacts), 'tag_uids' => array_map(fn (Tag $t) => $t->uid, $tags)],
        );
    }

    private function enrollments(): int
    {
        return DB::table('automation_enrollments')->count();
    }

    public function test_bulk_add_starts_the_tag_automation_once_per_contact_that_gained_it_and_nothing_else(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $this->authenticateAs($customer);
        $this->activate($business);
        $vip = app(TagManager::class)->createTag($business, 'VIP');
        $other = app(TagManager::class)->createTag($business, 'Other');
        $this->triggerWorkflow($business, WorkflowTriggerType::ContactTagAdded, ['tag_id' => $vip->id], null, 'VIP welcome');

        $already = $this->crmContact($business, ['FIRST_NAME' => 'Already'], '+14155550101');
        $newA = $this->crmContact($business, ['FIRST_NAME' => 'NewA'], '+14155550102');
        $newB = $this->crmContact($business, ['FIRST_NAME' => 'NewB'], '+14155550103');
        app(TagManager::class)->attachTag($business, $already, $vip);
        $this->assertSame(1, $this->enrollments(), 'Control: a tag added by hand does start the automation.');
        DB::table('automation_enrollments')->delete();

        // Another tag: this workflow listens only for VIP.
        $this->bulk($workspace, $business, 'add', [$newA], [$other])->assertOk();
        $this->assertSame(0, $this->enrollments(), 'A different tag starts nothing.');

        // The contact that already holds VIP gains nothing; the two new ones start one journey each.
        $this->bulk($workspace, $business, 'add', [$already, $newA, $newB], [$vip])->assertOk()->assertJsonPath('changed', 2);
        $this->assertSame(2, $this->enrollments());
        $this->assertEqualsCanonicalizing([(int) $newA->id, (int) $newB->id], DB::table('automation_enrollments')->pluck('contact_id')->map(fn ($v) => (int) $v)->all());

        // Repeating the same request changes nothing and starts nothing.
        $this->bulk($workspace, $business, 'add', [$already, $newA, $newB], [$vip])->assertOk()->assertJsonPath('changed', 0);
        $this->assertSame(2, $this->enrollments());

        // Removing is not "added".
        DB::table('automation_enrollments')->delete();
        $this->bulk($workspace, $business, 'remove', [$newA, $newB], [$vip])->assertOk();
        $this->assertSame(0, $this->enrollments());
    }

    public function test_creating_a_tag_or_a_refused_request_starts_no_automation_and_another_business_is_never_enrolled(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $this->authenticateAs($customer);
        $this->activate($business);
        [, $otherBusiness] = $this->crmTenant('Other Business', 'Other Workspace');
        $this->activate($otherBusiness);

        // A workflow that would hear ANY tag, in each business.
        $this->triggerWorkflow($business, WorkflowTriggerType::ContactTagAdded, [], null, 'Any tag here');
        $this->triggerWorkflow($otherBusiness, WorkflowTriggerType::ContactTagAdded, [], null, 'Any tag there');

        $mine = $this->crmContact($business, ['FIRST_NAME' => 'Mine'], '+14155550111');
        $foreign = $this->crmContact($otherBusiness, ['FIRST_NAME' => 'Foreign'], '+14155550112');
        $tag = app(TagManager::class)->createTag($business, 'Plain');
        $this->assertSame(0, $this->enrollments(), 'Creating a tag starts nothing.');

        $quick = route('customer.workspaces.businesses.settings.tags.quick', [$workspace->uid, $business->uid]);
        $this->postJson($quick, ['name' => 'Made inline'])->assertSuccessful();
        $this->assertSame(0, $this->enrollments(), 'Inline creation starts nothing until the tag is assigned.');

        // A request that names one foreign contact is refused whole: neither contact is tagged or enrolled.
        $this->bulk($workspace, $business, 'add', [$mine, $foreign], [$tag])->assertNotFound();
        $this->assertSame(0, $this->enrollments());

        // A legitimate bulk add enrolls this business's contact in THIS business's workflow only.
        $this->bulk($workspace, $business, 'add', [$mine], [$tag])->assertOk();
        $rows = DB::table('automation_enrollments')->get();
        $this->assertCount(1, $rows);
        $this->assertSame((int) $business->id, (int) $rows[0]->business_id);
        $this->assertSame((int) $mine->id, (int) $rows[0]->contact_id);
    }
}
