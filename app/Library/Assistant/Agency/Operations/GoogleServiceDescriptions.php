<?php

namespace App\Library\Assistant\Agency\Operations;

final class GoogleServiceDescriptions extends GoogleForOneClient
{
    public function key(): string
    {
        return 'agency_draft_google_services';
    }

    public function title(): string
    {
        return 'Draft Google service descriptions';
    }

    public function description(): string
    {
        return 'Draft a Google description for each recorded service of one client.';
    }

    protected function action(): string
    {
        return 'gbp_draft_service_descriptions';
    }
}
