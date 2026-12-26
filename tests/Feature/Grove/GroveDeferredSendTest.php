<?php

namespace Tests\Feature\Grove;

use App\Enums\Automation\Workflow\ContactCreationSource;
use App\Models\Contacts;
use App\Models\User;
use App\Repositories\Contracts\ContactsRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use App\Enums\Entitlement\WorkspacePlanTier;
use Tests\Feature\Assistant\Concerns\AssistantTestSupport;
use Tests\TestCase;

/** A group's welcome text cannot be recalled, so it must not leave before the contact is really saved. */
class GroveDeferredSendTest extends TestCase
{
    use AssistantTestSupport;
    use RefreshDatabase;

    public function test_a_welcome_text_waits_for_the_callers_transaction(): void
    {
        $this->bootAssistant();
        [, $business] = $this->tenant(WorkspacePlanTier::Growth, 'Deferred Venue', 'Deferred Account');
        $group = $this->contactGroup($business);
        $group->forceFill(['send_welcome_sms' => true, 'welcome_sms' => 'Welcome!'])->save();

        // The sender is looked up by the account owner; that lookup marks the moment the text is attempted.
        $attempts = 0;
        Event::listen('eloquent.retrieved: ' . User::class, function () use (&$attempts): void {
            $attempts++;
        });
        $create = fn (string $phone) => app(ContactsRepository::class)->createContactFromRequest($group->fresh(), ['PHONE' => $phone, 'FIRST_NAME' => 'Mira', 'LAST_NAME' => 'Lane'], ContactCreationSource::Manual);

        try {
            DB::transaction(function () use ($create): void {
                $create('14165550111');

                throw new RuntimeException('a later row failed');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(0, Contacts::query()->where('business_id', $business->id)->count());
        $this->assertSame(0, $attempts, 'Nothing may be sent for a contact that was rolled back.');

        DB::transaction(fn () => $create('14165550112'));

        $this->assertSame(1, Contacts::query()->where('business_id', $business->id)->count());
        $this->assertGreaterThan(0, $attempts);
    }
}
