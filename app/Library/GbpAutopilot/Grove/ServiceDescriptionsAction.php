<?php

namespace App\Library\GbpAutopilot\Grove;

use App\Library\AgencySeo\ClientFacts;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantMissingInformation;
use App\Library\GbpAutopilot\ServiceDescriptions;
use App\Models\Business;

final class ServiceDescriptionsAction extends ProfileChangeAction
{
    protected const KEY = 'gbp_draft_service_descriptions';

    protected const TITLE = 'Draft Google service descriptions';

    protected const FIELD = 'service_descriptions';

    public function description(): string
    {
        return 'Draft a Google description for each recorded service of one business. args: client (business name, optional).';
    }

    public function rules(): array
    {
        return ['client' => ['nullable', 'string', 'max:120']];
    }

    protected function input(AssistantContext $context, Business $business, array $args): array
    {
        $rows = ServiceDescriptions::draft(app(ClientFacts::class)->gather($business));
        if ($rows === []) {
            throw new AssistantMissingInformation(['Record this business\'s services and town first.']);
        }

        return [$rows, count($rows).' services: '.implode(', ', array_slice(array_column($rows, 'name'), 0, 8))];
    }
}
