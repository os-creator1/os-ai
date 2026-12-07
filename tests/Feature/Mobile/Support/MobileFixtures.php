<?php

namespace Tests\Feature\Mobile\Support;

use App\Library\Conversations\ConversationHistoryWriter;
use App\Models\Business;
use App\Models\ChatBox;
use App\Models\Customer;
use App\Models\Workspace;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Automations\Concerns\CreatesAutomationFixtures;
use Tests\Feature\Messaging\Concerns\CreatesMessagingFixtures;
use Tests\Feature\Workspace\Concerns\CreatesCustomerContextFixtures;

/**
 * Shared fixtures for the module-level mobile API tests: an entitled Business with a managed sender behind the in-memory
 * FakeMessagingAdapter, a real mobile token, and a URL helper. No HTTP leaves the test (Http::preventStrayRequests).
 */
trait MobileFixtures
{
    use CreatesAutomationFixtures, CreatesCustomerContextFixtures {
        CreatesAutomationFixtures::ensureRequiredAppConfigRowsExist insteadof CreatesCustomerContextFixtures;
        CreatesAutomationFixtures::platformAdminId insteadof CreatesCustomerContextFixtures;
    }
    use CreatesMessagingFixtures;

    protected const PERSON = '14155552671';
    protected const PASSWORD = 'correct-horse-battery';

    protected function bootMobileFixtures(): void
    {
        Http::fake();
        Http::preventStrayRequests();
        $this->bindFakeAdapter();
    }

    /** @return array{0: Customer, 1: Business, 2: Workspace, 3: object} */
    protected function managedTenant(string $number = '+14155550199'): array
    {
        [$customer, $business, $workspace] = $this->entitledTenant();
        $this->sendableChannel($business);
        $identity = $this->attachIdentity($business);
        $this->attachNumber($identity, $number, true);

        $customer->user->sms_unit = 1000;
        $customer->user->save();
        $customer->permissions = Customer::customerPermissions();
        $customer->save();

        return [$customer->fresh(), $business->fresh(), $workspace, $identity];
    }

    protected function conversation(Business $business, string $person = self::PERSON): ChatBox
    {
        $box = app(ConversationHistoryWriter::class)->conversationFor($business, '14155550199', $person);
        $box->reply_by_customer = true;
        $box->save();

        return $box->fresh();
    }

    protected function tokenFor(Customer $customer): string
    {
        $customer->user->forceFill(['password' => Hash::make(self::PASSWORD)])->save();
        $this->app['auth']->forgetGuards();

        return $this->postJson('/api/mobile/v1/auth/login', [
            'email' => $customer->user->email, 'password' => self::PASSWORD,
            'device' => ['installation_id' => 'install-' . Str::random(8), 'platform' => 'android'],
        ])->assertOk()->json('data.token');
    }

    protected function path(Workspace $w, Business $b, string $tail): string
    {
        return "/api/mobile/v1/workspaces/{$w->uid}/businesses/{$b->uid}/{$tail}";
    }

    protected function mobile(string $token, string $method, string $url, array $body = [])
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer ' . $token])->json($method, $url, $body);
    }
}
