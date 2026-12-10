<?php

namespace App\Library\SiteLeads;

use RuntimeException;

/**
 * A registered site cannot take a lead right now: its business was not found (or not uniquely), has no active
 * location, or the owner switched its form off. The reason is logged; the visitor's page falls back to email.
 */
final class SiteLeadUnavailableException extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
