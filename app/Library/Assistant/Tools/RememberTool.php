<?php

namespace App\Library\Assistant\Tools;

use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\Memory\BusinessMemory;
use App\Library\Assistant\Tools\Support\BaseAction;

/** Saving a memory is itself a confirmed action, so nothing is ever remembered without the customer seeing it. */
final class RememberTool extends BaseAction
{
    protected const KEY = 'remember';

    protected const TITLE = 'Remember something';

    protected const MODULE = 'core';

    public function __construct(private readonly BusinessMemory $memory)
    {
    }

    public function available(AssistantContext $context): bool
    {
        return $this->memory->enabled();
    }

    public function description(): string
    {
        return 'Save a short business fact or preference for later conversations (only when the customer asks to remember it). args: fact, personal (true if it is only this person\'s preference).';
    }

    public function rules(): array
    {
        return ['fact' => ['required', 'string', 'min:3', 'max:480'], 'personal' => ['nullable', 'boolean']];
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $fact = $this->memory->clean((string) $args['fact']);
        $personal = (bool) ($args['personal'] ?? false);

        return new ActionPreview(
            title: 'Remember this',
            lines: [$this->line('Remember', $fact), $this->line('Visible to', $personal ? 'Only you' : 'Everyone on this business')],
            effects: ['It is used in later conversations. You can change or delete it any time.'],
            recipients: [],
            cost: null,
            resolved: ['fact' => $fact, 'personal' => $personal],
            confirmLabel: 'Remember it',
        );
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        $memory = $this->memory->add($context, $resolved['fact'], $resolved['personal'], 'assistant');

        return new ActionOutcome('Saved.', null, ['memory_uid' => $memory->uid]);
    }
}
