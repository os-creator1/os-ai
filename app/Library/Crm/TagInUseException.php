<?php

namespace App\Library\Crm;

use App\Library\Crm\Exceptions\CrmRuleException;

/**
 * A tag cannot be deleted while an automation still uses it. Carries the
 * blockers so the page can name each automation and link to it.
 */
class TagInUseException extends CrmRuleException
{
    /** @param  list<array{tag: string, uses: list<array{kind: string, name: string, url: string}>}>  $blockers */
    public function __construct(public readonly array $blockers)
    {
        $names = array_map(fn (array $blocker): string => '"' . $blocker['tag'] . '"', $blockers);

        parent::__construct(
            (count($names) === 1 ? $names[0] . ' is' : implode(', ', $names) . ' are')
            . ' still used by an automation. Update the automation first, or archive the tag instead.'
        );
    }
}
