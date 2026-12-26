<?php

namespace App\Library\Assistant\Modules;

/**
 * One module's contribution to the assistant (contract §3). Register with
 * `$app->tag([MyProvider::class], AssistantToolProvider::TAG)`.
 */
interface AssistantToolProvider
{
    public const TAG = 'assistant.tool_providers';

    public function module(): string;

    /** @return array<int, class-string<\App\Library\Assistant\Tools\ReadTool>> */
    public function reads(): array;

    /** @return array<int, class-string<\App\Library\Assistant\Tools\ActionTool>> */
    public function actions(): array;

    /** Lower-case words that make this module relevant to a message. Empty = always relevant (core). */
    public function keywords(): array;
}
