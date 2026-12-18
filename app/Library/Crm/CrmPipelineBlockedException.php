<?php

namespace App\Library\Crm;

use App\Library\Crm\Exceptions\CrmRuleException;

/**
 * A pipeline cannot be archived or deleted while something still depends on it.
 * Carries what, so the dialog can list it and link to where it is fixed.
 */
class CrmPipelineBlockedException extends CrmRuleException
{
    /**
     * @param  list<array{kind: string, name: string, url: ?string}>  $blocking
     * @param  list<array{kind: string, name: string}>  $repointable
     */
    public function __construct(string $message, public readonly array $blocking = [], public readonly array $repointable = [])
    {
        parent::__construct($message);
    }
}
