<?php

namespace App\Library\AgencyOutreach;

/**
 * Deterministic equivalence for the commonest paraphrases a prospect sends back, so the approved-answer matcher and the
 * Unanswered questions queue treat them as ONE question regardless of capitalisation, punctuation, a greeting, a business
 * confirmation ("yes this is X"), a signature or harmless extra words.
 *
 * Today that is the "how can I help you?" family: "How may we help?", "How can we assist you?", "What can I do for you?",
 * "How can I be of assistance?", "What do you need help with?".
 *
 * Meaning is preserved, not flattened: a QUALIFIED question ("how can I help you with pricing?") is a different question and
 * is not part of the family, and "how can YOU help ME" (the prospect asking what we do) is a different question too.
 */
final class OutreachQuestionNormalizer
{
    public const HELP_OFFER = 'help_offer';

    /** Subject is always I/we (the prospect offering help), never "you". */
    private const HELP_CORE = '/\b(?:how (?:can|may|could|might|would) (?:i|we) (?:help|assist|serve|be (?:of )?(?:help|assistance|service|use|useful))(?: (?:you|u))?|what (?:can|may|could|would) (?:i|we) do for (?:you|u)|what (?:can|may|could) (?:i|we) (?:help|assist)(?: (?:you|u))? with|what (?:do|did) (?:you|u) need(?: help with| assistance with| from (?:me|us))?|what (?:can|may|could) (?:i|we) (?:help|assist) (?:you|u) (?:with|out))\b/u';

    /** After the core, any of these followed by a word narrows the question: it is no longer the generic offer of help. */
    private const QUALIFIER = '/\b(?:with|about|regarding|concerning|on|for|re|in|at|if|when|because|since)\s+\p{L}/u';

    public static function isHelpOffer(string $text): bool
    {
        $norm = OutreachIntentClassifier::normalise($text);

        if ($norm === '' || preg_match(self::HELP_CORE, $norm, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return false;
        }

        $after = substr($norm, $m[0][1] + strlen($m[0][0]));

        return preg_match(self::QUALIFIER, $after) !== 1;
    }

    /** Where the family is first mentioned in the (normalised) text, or null. */
    public static function helpOfferOffset(string $text): ?int
    {
        if (! self::isHelpOffer($text)) {
            return null;
        }

        preg_match(self::HELP_CORE, OutreachIntentClassifier::normalise($text), $m, PREG_OFFSET_CAPTURE);

        return (int) $m[0][1];
    }

    /** The canonical comparison key: one fixed key for the whole help-offer family, else the exact alias key. */
    public static function key(string $text): string
    {
        return self::isHelpOffer($text) ? self::HELP_OFFER : OutreachFaq::aliasKey($text);
    }
}
