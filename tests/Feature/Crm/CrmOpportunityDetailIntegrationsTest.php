<?php

namespace Tests\Feature\Crm;

use App\Models\Appointment;
use App\Models\BookingType;
use App\Models\Business;
use App\Models\BusinessDocument;
use App\Models\BusinessDocumentLineItem;
use App\Models\BusinessLocation;
use App\Models\CatalogItem;
use App\Models\Contacts;
use App\Models\CrmOpportunity;
use App\Models\CrmOpportunityFieldChange;
use App\Models\StaffAvailabilityRule;
use App\Models\Workspace;
use App\Enums\Workspace\LocationAccessScope;
use App\Enums\Workspace\WorkspaceBusinessAccessScope;
use App\Enums\Workspace\WorkspaceMembershipRole;
use App\Repositories\Contracts\WorkspaceMembershipLocationRepository;
use Illuminate\Support\Str;
use App\Library\Documents\Editor\DocumentContactDates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Crm\Concerns\CreatesCrmFixtures;
use Tests\TestCase;

/**
 * Opportunity detail integrations: field changes in Activity, "Send quote"
 * prefill, and "Book a call" linking the appointment to the deal. Nothing here
 * sends a message, places a call or delivers an invitation.
 */
class CrmOpportunityDetailIntegrationsTest extends TestCase
{
    use RefreshDatabase;
    use CreatesCrmFixtures;

    private function location(Business $business): BusinessLocation
    {
        return BusinessLocation::create(['business_id' => $business->id, 'name' => 'Main', 'service_mode' => 'storefront', 'country_code' => 'US']);
    }

    /** A deal whose contact and deal both sit at $location. */
    private function locatedDeal(Business $business, BusinessLocation $location, ?int $valueMinor = null, string $title = 'Website quote request'): CrmOpportunity
    {
        $contact = $this->crmContact($business, ['FIRST_NAME' => 'Lodakk', 'LAST_NAME' => 'Brown']);
        $contact->forceFill(['location_id' => $location->id])->save();
        $deal = $this->deal($business, null, $contact, $title, valueMinor: $valueMinor);
        $deal->forceFill(['location_id' => $location->id])->save();

        return $deal->fresh();
    }

    private function package(Business $business, ?int $priceMinor, string $name = 'Gold 360 package'): CatalogItem
    {
        return CatalogItem::query()->create(['business_id' => $business->id, 'type' => 'package', 'name' => $name, 'price_minor' => $priceMinor, 'currency_code' => $priceMinor === null ? null : 'USD']);
    }

    private function sendQuote(Workspace $workspace, Business $business, CrmOpportunity $deal)
    {
        return $this->post(route('customer.workspaces.businesses.documents.store', [$workspace->uid, $business->uid]), [
            'kind' => 'proposal', 'via' => 'editor', 'prefill' => 'opportunity', 'title' => 'Proposal',
            'contact_uid' => Contacts::query()->findOrFail($deal->contact_id)->uid, 'opportunity_uid' => $deal->uid,
        ]);
    }

    /** @return \Illuminate\Support\Collection<int, BusinessDocumentLineItem> */
    private function lines(BusinessDocument $document)
    {
        return BusinessDocumentLineItem::query()
            ->whereIn('business_document_version_id', $document->versions()->select('id'))
            ->get();
    }

    public function test_value_package_owner_and_date_changes_are_logged_with_previous_and_new_values(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $deal = $this->deal($business, valueMinor: 100000);
        $package = $this->package($business, 50000);
        $this->authenticateAs($customer);
        $field = fn (string $name, ?string $value) => $this->postJson($this->crmRoute('opportunities.field', $workspace, $business, [$deal->uid]), ['field' => $name, 'value' => $value])->assertOk();
        $history = $deal->history()->count();

        $this->assertStringContainsString('changed from', $field('value', '1250')->json('activity'));
        $field('value', '1250.00'); // unchanged: nothing logged
        $field('event_date', '2027-03-06');
        $field('event_date', '2027-03-13');
        $field('package', $package->uid);
        $field('owner', $customer->user->uid);
        $field('package', null);

        $rows = CrmOpportunityFieldChange::query()->where('opportunity_id', $deal->id)->orderBy('id')->get()
            ->map(fn ($c) => [$c->field, $c->from_label, $c->to_label, $c->actor_user_id])->all();
        $actor = $customer->user->id;
        $this->assertSame([
            ['value', '$1,000.00', '$1,250.00', $actor],
            ['event_date', null, 'Mar 6, 2027', $actor],
            ['event_date', 'Mar 6, 2027', 'Mar 13, 2027', $actor],
            ['package', null, 'Gold 360 package', $actor],
            ['owner', null, trim($customer->user->first_name . ' ' . $customer->user->last_name), $actor],
            ['package', 'Gold 360 package', null, $actor],
        ], $rows);

        // Field edits are Activity only: they never become automation/growth history events.
        $this->assertSame($history, $deal->history()->count());

        $html = $this->get($this->crmRoute('opportunities.show', $workspace, $business, [$deal->uid]))->assertOk()->getContent();
        $this->assertStringContainsString('data-event="field_changed"', $html);
        $this->assertStringContainsString('Value changed from', $html);
        $this->assertStringContainsString('Package cleared (was', $html);
    }

    public function test_send_quote_prefills_the_package_once_and_reopens_the_same_draft(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $location = $this->location($business);
        $deal = $this->locatedDeal($business, $location, 125000);
        $package = $this->package($business, 50000);
        $deal->forceFill(['catalog_item_id' => $package->id])->save();
        $this->authenticateAs($customer);

        $html = $this->get($this->crmRoute('opportunities.show', $workspace, $business, [$deal->uid]))->assertOk()->getContent();
        $this->assertStringContainsString('name="prefill" value="opportunity"', $html);

        $first = $this->sendQuote($workspace, $business, $deal)->assertRedirect();
        $document = BusinessDocument::query()->where('crm_opportunity_id', $deal->id)->sole();
        $this->assertStringContainsString($document->uid . '/editor', $first->headers->get('Location'));

        // Exactly one line: the package at its catalog price. The deal's value is not added on top.
        $lines = $this->lines($document);
        $this->assertCount(1, $lines);
        $this->assertSame(['catalog', 'Gold 360 package', 50000], [$lines[0]->source->value, $lines[0]->name, (int) $lines[0]->unit_price_minor]);
        $this->assertSame(50000, (int) $document->versions()->where('state', 'draft')->value('total_minor'));
        // Shown in the editor through one product block.
        $this->assertSame(['product_list'], collect($document->versions()->where('state', 'draft')->sole()->content['blocks'] ?? [])->pluck('type')->all());

        // A second click reopens the person's draft: no duplicate, no second line.
        $second = $this->sendQuote($workspace, $business, $deal)->assertRedirect();
        $this->assertSame($first->headers->get('Location'), $second->headers->get('Location'));
        $this->assertSame(1, BusinessDocument::query()->where('crm_opportunity_id', $deal->id)->count());
        $this->assertCount(1, $this->lines($document));
    }

    public function test_send_quote_prices_a_quote_only_package_or_a_bare_value_from_the_deal(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $location = $this->location($business);
        $this->authenticateAs($customer);

        $quoteOnly = $this->locatedDeal($business, $location, 90000, 'Custom backdrop');
        $quoteOnly->forceFill(['catalog_item_id' => $this->package($business, null, 'Custom build')->id])->save();
        $this->sendQuote($workspace, $business, $quoteOnly)->assertRedirect();
        $lines = $this->lines(BusinessDocument::query()->where('crm_opportunity_id', $quoteOnly->id)->sole());
        $this->assertSame([['catalog', 'Custom build', 90000]], $lines->map(fn ($l) => [$l->source->value, $l->name, (int) $l->unit_price_minor])->all());

        $valueOnly = $this->locatedDeal($business, $location, 42000, 'Birthday booth');
        $this->sendQuote($workspace, $business, $valueOnly)->assertRedirect();
        $lines = $this->lines(BusinessDocument::query()->where('crm_opportunity_id', $valueOnly->id)->sole());
        $this->assertSame([['custom', 'Birthday booth', 42000]], $lines->map(fn ($l) => [$l->source->value, $l->name, (int) $l->unit_price_minor])->all());

        // Nothing to price: an empty editable draft, never an invented line.
        $empty = $this->locatedDeal($business, $location, null, 'Just asking');
        $this->sendQuote($workspace, $business, $empty)->assertRedirect();
        $this->assertCount(0, $this->lines(BusinessDocument::query()->where('crm_opportunity_id', $empty->id)->sole()));
    }

    public function test_send_quote_offers_the_event_date_and_stays_inside_the_business(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant('Harbor Lane Studios', 'Harbor');
        [, $other] = $this->crmTenant('Other Studio', 'Other');
        $location = $this->location($business);
        $deal = $this->locatedDeal($business, $location, 50000);
        $deal->forceFill(['event_date' => '2027-03-06'])->save();
        $theirs = $this->locatedDeal($other, $this->location($other), 50000, 'Their deal');
        $this->authenticateAs($customer);

        $this->sendQuote($workspace, $business, $deal)->assertRedirect();
        $document = BusinessDocument::query()->where('crm_opportunity_id', $deal->id)->sole();
        $candidates = collect(app(DocumentContactDates::class)->candidates($document));
        $this->assertSame('2027-03-06', $candidates->firstWhere('source', 'opportunity')['date'] ?? null);

        // Another Business's deal (with this Business's contact) is indistinguishable from absent.
        $this->post(route('customer.workspaces.businesses.documents.store', [$workspace->uid, $business->uid]), [
            'kind' => 'proposal', 'via' => 'editor', 'prefill' => 'opportunity', 'title' => 'Proposal',
            'contact_uid' => Contacts::query()->findOrFail($deal->contact_id)->uid, 'opportunity_uid' => $theirs->uid,
        ])->assertNotFound();
        $this->assertSame(0, BusinessDocument::query()->where('crm_opportunity_id', $theirs->id)->count());
        $this->assertSame(1, BusinessDocument::query()->count());
    }

    public function test_book_a_call_links_the_appointment_to_the_deal_and_shows_it_in_activity(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $location = $this->location($business);
        $deal = $this->locatedDeal($business, $location);
        $contact = Contacts::query()->findOrFail($deal->contact_id);
        $type = BookingType::create(['business_location_id' => $location->id, 'name' => 'Discovery call', 'duration_minutes' => 30, 'is_active' => true, 'notify_email' => false, 'notify_sms' => false]);
        DB::table('booking_type_staff')->insert(['booking_type_id' => $type->id, 'staff_user_id' => $customer->user->id]);
        foreach (range(0, 6) as $day) {
            StaffAvailabilityRule::create(['business_location_id' => $location->id, 'staff_user_id' => $customer->user->id, 'day_of_week' => $day, 'start_time' => '08:00:00', 'end_time' => '20:00:00']);
        }
        $this->authenticateAs($customer);

        $html = $this->get($this->crmRoute('opportunities.show', $workspace, $business, [$deal->uid]))->assertOk()->getContent();
        $book = route('customer.workspaces.businesses.calendar.appointments.create', [$workspace->uid, $business->uid, $location->uid]) . '?contact=' . $contact->uid . '&opportunity=' . $deal->uid;
        $this->assertStringContainsString(e($book), $html);

        $form = $this->get($book)->assertOk()->getContent();
        $this->assertStringContainsString('Linked to opportunity: Website quote request', $form);
        $this->assertStringContainsString('name="opportunity_uid" value="' . $deal->uid . '"', $form);

        $day = Carbon::now((string) ($business->timezone ?: config('app.timezone')))->addDays(3)->format('Y-m-d');
        $this->post(route('customer.workspaces.businesses.calendar.appointments.store', [$workspace->uid, $business->uid, $location->uid]), [
            'booking_type_uid' => $type->uid, 'contact_uid' => $contact->uid, 'staff' => (string) $customer->user->id,
            'date' => $day, 'time' => '10:00', 'opportunity_uid' => $deal->uid,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $appointment = Appointment::query()->sole();
        $this->assertSame($deal->id, (int) $appointment->crm_opportunity_id);
        $html = $this->get($this->crmRoute('opportunities.show', $workspace, $business, [$deal->uid]))->assertOk()->getContent();
        $this->assertStringContainsString('data-event="appointment"', $html);
        $this->assertStringContainsString('Appointment booked for', $html);
    }

    public function test_book_a_call_refuses_a_deal_of_another_contact_or_business(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant('Harbor Lane Studios', 'Harbor');
        [, $other] = $this->crmTenant('Other Studio', 'Other');
        $location = $this->location($business);
        $deal = $this->locatedDeal($business, $location);
        $contact = Contacts::query()->findOrFail($deal->contact_id);
        $someoneElses = $this->locatedDeal($business, $location, null, 'Someone else');
        $theirs = $this->locatedDeal($other, $this->location($other), null, 'Their deal');
        $type = BookingType::create(['business_location_id' => $location->id, 'name' => 'Discovery call', 'duration_minutes' => 30, 'is_active' => true, 'notify_email' => false, 'notify_sms' => false]);
        $this->authenticateAs($customer);
        $create = route('customer.workspaces.businesses.calendar.appointments.create', [$workspace->uid, $business->uid, $location->uid]) . '?contact=' . $contact->uid . '&opportunity=';

        $this->get($create . $someoneElses->uid)->assertNotFound();
        $this->get($create . $theirs->uid)->assertNotFound();

        foreach ([$someoneElses, $theirs] as $foreign) {
            $this->post(route('customer.workspaces.businesses.calendar.appointments.store', [$workspace->uid, $business->uid, $location->uid]), [
                'booking_type_uid' => $type->uid, 'contact_uid' => $contact->uid, 'staff' => (string) $customer->user->id,
                'date' => Carbon::now()->addDays(3)->format('Y-m-d'), 'time' => '10:00', 'opportunity_uid' => $foreign->uid,
            ])->assertNotFound();
        }
        $this->assertSame(0, Appointment::query()->count());

        // Someone who may book but may not see deals gets the plain booking screen, never the deal.
        $this->authenticateAs($customer, array_values(array_diff($this->allCustomerPermissions(), ['view_contact'])));
        $this->get(route('customer.workspaces.businesses.calendar.appointments.create', [$workspace->uid, $business->uid, $location->uid]) . '?contact=' . $contact->uid)->assertOk();
        $this->get($create . $deal->uid)->assertNotFound();
    }

    public function test_activity_shows_appointments_only_at_locations_the_viewer_may_access(): void
    {
        [$owner, $business, $workspace] = $this->crmTenant();
        $mine = $this->location($business);
        $theirs = $this->location($business);
        $deal = $this->locatedDeal($business, $mine);
        $deal->forceFill(['location_id' => null])->save(); // a Business-wide deal
        $type = fn (BusinessLocation $at) => BookingType::create(['business_location_id' => $at->id, 'name' => 'Call', 'duration_minutes' => 30, 'is_active' => true]);
        foreach ([[$mine, '2027-01-11 15:00:00'], [$theirs, '2027-01-12 16:00:00']] as [$at, $start]) {
            DB::table('appointments')->insert([
                'uid' => (string) Str::uuid(), 'business_location_id' => $at->id, 'booking_type_id' => $type($at)->id, 'staff_user_id' => $owner->user->id,
                'contact_id' => $deal->contact_id, 'crm_opportunity_id' => $deal->id, 'status' => 'scheduled',
                'start_at' => $start, 'end_at' => Carbon::parse($start)->addMinutes(30), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $staff = $this->createCustomer();
        $membership = $this->member($workspace, $staff->user, WorkspaceMembershipRole::Staff, WorkspaceBusinessAccessScope::All);
        $membership->forceFill(['location_access_scope' => LocationAccessScope::Selected])->save();
        app(WorkspaceMembershipLocationRepository::class)->assign($membership, $mine);
        $this->authenticateAs($staff, ['view_contact', 'update_contact']);

        $html = $this->get($this->crmRoute('opportunities.show', $workspace, $business, [$deal->uid]))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'data-event="appointment"'));
        $this->assertStringContainsString('Jan 11', $html);
        $this->assertStringNotContainsString('Jan 12', $html);

        // The owner reaches every Location and sees both.
        $this->authenticateAs($owner);
        $this->assertSame(2, substr_count($this->get($this->crmRoute('opportunities.show', $workspace, $business, [$deal->uid]))->getContent(), 'data-event="appointment"'));
    }
}
