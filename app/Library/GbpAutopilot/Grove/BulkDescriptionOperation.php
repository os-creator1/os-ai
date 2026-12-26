<?php

namespace App\Library\GbpAutopilot\Grove;

/** "Improve all my clients' Google descriptions." Each text comes from that business's own recorded facts. */
final class BulkDescriptionOperation extends BulkOperation
{
    protected const OPERATION = 'description';

    public function description(): string
    {
        return 'Prepare a Google description for every eligible client from its own recorded facts.';
    }
}
