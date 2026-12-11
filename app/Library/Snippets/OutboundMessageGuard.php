<?php

namespace App\Library\Snippets;

/**
 * The last check before a Conversation or Automation message leaves.
 *
 * Whatever the UI said, whatever the step config held, a message that still
 * contains a "{{…}}" token — an empty value left in place, an unknown token, a
 * variable nobody filled — is refused here. Every field of the message is
 * checked: an SMS body, an email subject, an email body (text and html).
 *
 * Deliberately has no allow-list and no escape hatch: if "{{" … "}}" is still
 * in what would be sent, it is not sent.
 */
final class OutboundMessageGuard
{
    private const ANY_TOKEN = '/\{\{[^{}]{0,200}\}\}/';

    /** @return list<string> the unresolved tokens found, each once */
    public static function unresolved(?string ...$parts): array
    {
        $found = [];

        foreach ($parts as $part) {
            if ($part === null || ! str_contains($part, '{{')) {
                continue;
            }

            if (preg_match_all(self::ANY_TOKEN, $part, $matches) > 0) {
                foreach ($matches[0] as $token) {
                    $found[] = $token;
                }
            }
        }

        return array_values(array_unique($found));
    }

    /** @throws UnresolvedVariableException */
    public static function assertDeliverable(?string ...$parts): void
    {
        $found = self::unresolved(...$parts);

        if ($found !== []) {
            throw new UnresolvedVariableException($found);
        }
    }
}
