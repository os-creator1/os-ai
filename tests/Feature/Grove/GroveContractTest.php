<?php

namespace Tests\Feature\Grove;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\Blocks\Blocks;
use App\Library\Assistant\Insights\InsightProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use ReflectionMethod;
use Tests\Feature\Assistant\Concerns\AssistantTestSupport;
use Tests\TestCase;

/** What the other projects build against: rate-limit buckets, result cards and the insight interface. */
class GroveContractTest extends TestCase
{
    use RefreshDatabase;
    use AssistantTestSupport;

    private $business;

    private $workspace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootAssistant();
        config(['grove.api_enabled' => true, 'grove.enabled_modules' => ['*']]);
        [$customer, $this->business, $this->workspace] = $this->tenant(WorkspacePlanTier::Growth, 'Contract Venue', 'Contract Account');
        $this->authenticateAs($customer);
    }

    private function url(string $route, array $extra = []): string
    {
        return route('customer.workspaces.businesses.grove.' . $route, array_merge([$this->workspace->uid, $this->business->uid], $extra));
    }

    private function assertBlocksMatchSchema(array $blocks): void
    {
        foreach ($blocks as $block) {
            $this->assertArrayHasKey($block['type'], Blocks::SCHEMA);

            foreach (Blocks::SCHEMA[$block['type']] as $field) {
                $this->assertArrayHasKey($field, $block, $block['type'] . ' is missing ' . $field);
            }
        }
    }

    public function test_ordinary_traffic_does_not_use_up_the_upload_limit(): void
    {
        for ($i = 0; $i < 12; $i++) {
            $this->getJson($this->url('conversations.index'))->assertOk();
        }

        $file = fn () => UploadedFile::fake()->createWithContent('list.csv', "Phone,Name\n14155550101,Ann\n");

        for ($i = 0; $i < 10; $i++) {
            $this->post($this->url('files'), ['file' => $file()], ['Accept' => 'application/json'])->assertCreated();
        }

        $this->post($this->url('files'), ['file' => $file()], ['Accept' => 'application/json'])->assertStatus(429);
        $this->getJson($this->url('capabilities'))->assertOk();
    }

    public function test_reads_return_cards_that_match_the_published_schema(): void
    {
        $group = $this->contactGroup($this->business);
        $this->postJson($this->url('actions.prepare'), ['tool' => 'create_contact', 'args' => ['phone' => '14155552671', 'first_name' => 'Mira', 'group' => $group->name], 'client_request_id' => (string) Str::uuid()])->assertCreated();
        $action = $this->postJson($this->url('actions.prepare'), ['tool' => 'create_contact', 'args' => ['phone' => '14155552672', 'first_name' => 'Noor', 'group' => $group->name], 'client_request_id' => (string) Str::uuid()])->json('proposal');
        $this->postJson($this->url('actions.confirm', [$action['uid']]), ['confirmation_token' => $action['confirmation_token']])->assertJsonPath('state', 'completed');

        $found = $this->postJson($this->url('reads', ['contact_search']), ['args' => ['query' => 'Noor']]);
        $found = $found->status() === 404 ? $this->postJson($this->url('reads', ['find_contact']), ['args' => ['query' => 'Noor']]) : $found;
        $found->assertOk();
        $this->assertSame('contacts', $found->json('blocks.0.type'));
        $this->assertSame('Noor', $found->json('blocks.0.items.0.name'));
        $this->assertBlocksMatchSchema($found->json('blocks'));

        $groups = $this->postJson($this->url('reads', ['contacts_overview']), ['args' => []])->assertOk();
        $this->assertSame('table', $groups->json('blocks.0.type'));
        $this->assertBlocksMatchSchema($groups->json('blocks'));
    }

    public function test_an_automation_preview_message_carries_a_workflow_card(): void
    {
        $this->modelSays(['action' => 'propose', 'tool' => 'build_automation', 'args' => ['name' => 'Welcome', 'trigger' => 'contact_created', 'steps' => [['type' => 'send_sms', 'message' => 'Hi there']]]]);

        $response = $this->postJson($this->url('messages'), ['q' => 'Build a welcome automation for new contacts', 'client_message_id' => (string) Str::uuid()])->assertOk();
        $blocks = collect($response->json('messages'))->pluck('payload.blocks')->filter()->flatten(1)->all();

        $this->assertSame('workflow', $blocks[0]['type'] ?? null, $response->getContent());
        $this->assertBlocksMatchSchema($blocks);
    }

    public function test_the_insight_interface_is_the_documented_one(): void
    {
        $method = new ReflectionMethod(InsightProvider::class, 'insights');

        $this->assertSame([AssistantContext::class], array_map(fn ($p) => $p->getType()->getName(), $method->getParameters()));
        $this->assertSame('array', $method->getReturnType()->getName());
        $this->assertStringContainsString('public function insights(AssistantContext $context): array;', file_get_contents(base_path('docs/ai/GROVE-AI-CONTRACT.md')));
    }
}
