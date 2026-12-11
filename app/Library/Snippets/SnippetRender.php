<?php

namespace App\Library\Snippets;

/**
 * The outcome of rendering one piece of snippet text for one contact.
 *
 * `text` keeps every UNRESOLVED token literally ("{{deposit_amount}}") so that
 * what an operator sees, what is sent, and what the delivery guard checks are
 * the same string. `segments` is the same text cut into plain / filled /
 * unresolved runs for highlighting; it is presentation only.
 */
final readonly class SnippetRender
{
    /**
     * @param list<array{t: string, v: string, token?: string, fallback?: bool}> $segments
     * @param array<string, string> $filled token key => value that was substituted
     * @param list<string> $missing known variables with no value
     * @param list<string> $ambiguous variables that could come from more than one booking/document
     * @param list<string> $unknown tokens that name nothing the catalog or resolver knows
     */
    public function __construct(
        public string $text,
        public array $segments = [],
        public array $filled = [],
        public array $missing = [],
        public array $ambiguous = [],
        public array $unknown = [],
    ) {
    }

    public function isComplete(): bool
    {
        return $this->missing === [] && $this->ambiguous === [] && $this->unknown === [];
    }

    /** Every unresolved token key / literal, for messages. @return list<string> */
    public function unresolved(): array
    {
        return array_values(array_unique(array_merge($this->missing, $this->ambiguous, $this->unknown)));
    }
}
