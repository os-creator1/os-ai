<?php

namespace App\Library\GbpAutopilot\Grove;

use App\Library\AgencySeo\ClientFacts;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantMissingInformation;
use App\Library\GbpAutopilot\ServiceDescriptions;
use App\Models\Business;

/** "Improve this business's Google description." */
final class ImproveDescriptionAction extends ProfileChangeAction
{
    protected const KEY = 'gbp_improve_description';

    protected const TITLE = 'Improve the Google description';

    protected const FIELD = 'gbp_description';

    public function description(): string
    {
        return 'Prepare a better Google business description from recorded facts (or from the text given). args: client (business name, optional), text (optional replacement, max 750 characters).';
    }

    public function rules(): array
    {
        return ['client' => ['nullable', 'string', 'max:120'], 'text' => ['nullable', 'string', 'max:750']];
    }

    protected function input(AssistantContext $context, Business $business, array $args): array
    {
        $text = trim((string) ($args['text'] ?? '')) ?: ServiceDescriptions::profile(app(ClientFacts::class)->gather($business));
        if ($text === null || $text === '') {
            throw new AssistantMissingInformation(['Record this business\'s services and town first, or give me the description you want.']);
        }

        return [$text, $text];
    }
}
