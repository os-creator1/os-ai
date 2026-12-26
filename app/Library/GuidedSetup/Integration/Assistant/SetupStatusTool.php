<?php

namespace App\Library\GuidedSetup\Integration\Assistant;

use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\Capability\CapabilityDefinition;
use App\Library\Assistant\Capability\Risk;
use App\Library\Assistant\ToolResult;
use App\Library\Assistant\Tools\ReadTool;
use App\Library\GuidedSetup\Integration\SetupInsights;

/**
 * Lets Grove answer "what's left to set up?". Read-only: setup itself happens on the guided setup screen, where
 * every change is the owner's own. Loaded only when the Grove AI contract's interfaces exist (see
 * GuidedSetupServiceProvider).
 */
final class SetupStatusTool implements ReadTool
{
    public function __construct(private readonly SetupInsights $insights)
    {
    }

    public function key(): string
    {
        return 'onboarding_status';
    }

    public function definition(): CapabilityDefinition
    {
        return new CapabilityDefinition('Check account setup', 'onboarding', Risk::Read);
    }

    public function description(): string
    {
        return 'What is still unfinished in this business\'s account setup, with a link to continue. Use for "finish setting up", "what is left to set up", "connect my email/calendar/phone".';
    }

    public function rules(): array
    {
        return [];
    }

    public function available(AssistantContext $context): bool
    {
        return (bool) config('guided_setup.enabled');
    }

    public function read(AssistantContext $context, array $args): ToolResult
    {
        $items = $this->insights->for($context->business, (int) $context->user->id, 5);
        $url = $items[0]['url'] ?? route('customer.guided-setup.index');

        return new ToolResult(
            $this->key(),
            ['unfinished' => array_map(fn (array $i) => ['title' => $i['title'], 'detail' => $i['detail']], $items)],
            [],
            [['label' => 'Open setup', 'url' => $url]],
        );
    }
}
