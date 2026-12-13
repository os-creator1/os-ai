<?php

namespace App\Library\Snippets;

use RuntimeException;

/** A message still contained a {{variable}} at the point it would have been sent. */
final class UnresolvedVariableException extends RuntimeException
{
    /** @param list<string> $tokens */
    public function __construct(public readonly array $tokens)
    {
        parent::__construct('The message still contains an unfilled value: ' . implode(', ', $tokens) . '.');
    }
}
