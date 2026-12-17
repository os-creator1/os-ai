<?php

namespace App\Library\AgencyOutreach;

/**
 * Contextual reading of a polite, indirect "no" ("we're booked to the brim", "we appreciate the offer but we're
 * good", "we already have someone handling this"). Deterministic, no model: the optional bounded model call for a
 * reply this class cannot settle is OutreachReplyIntentAi's, and it only ever runs on UNCERTAIN.
 *
 *   reject     a genuine rejection. The conversation ends (the same non-permanent `rejected` stop as a plain "no
 *              thanks": NOT a carrier opt-out, no Blacklists row) and pending automated follow-ups are cancelled.
 *   uncertain  a weak signal ("we're busy", "we're covered") or a rejection that keeps a door open ("fully booked this
 *              month but interested in next month"). The pitch must not advance on its own: AI classifies when the
 *              Agency allows it, else the conversation is held for a person.
 *   none       nothing rejecting, or a rejection-sounding phrase that is really a question / scheduling request / interest
 *              ("we already have someone but what do you charge?", "we're busy today, can we talk tomorrow?").
 *
 * "Fully booked" says nothing about a MotionGrove appointment: this class never marks anyone booked.
 */
final class OutreachRejectionClassifier
{
    public const REJECT = 'reject';

    public const UNCERTAIN = 'uncertain';

    public const NONE = 'none';

    /** Phrases that, on their own, are a polite refusal (normalised text: lower case, apostrophes dropped). */
    private const STRONG = [
        '/\b(?:fully|completely|totally) booked\b/',
        '/\bbooked (?:to the brim|solid|up|out|full)\b/',
        '/\b(?:over ?booked|sold out)\b/',
        '/\b(?:more|too much) (?:business|work|bookings|events|clients|customers|leads) than we (?:can|could|know what to|are able to|need)\b/',
        '/\b(?:swamped|slammed|buried|overwhelmed|flooded) with (?:work|business|bookings|events|leads|inquiries)\b/',
        '/\b(?:at|over|beyond|near) (?:full )?capacity\b/',
        '/\b(?:arent|are not|isnt|is not|not|no longer|wont be|will not be|cant|cannot|can not|not currently|are not currently|dont|do not|stopped|done) (?:be )?(?:taking(?: on)?|accepting|booking|adding|looking (?:for|to take on)) (?:on )?(?:any |anymore |any more |more |new |additional )(?:more |new |additional )?(?:events?|bookings?|clients?|customers?|work|business|jobs?|dates?)\b/',
        '/\b(?:we|i|were|weve|ive) already (?:have|got|use|work with|hired) (?:someone|somebody|a person|a team|a company|a guy|a vendor|an agency|a partner|a provider|a service|somebody else|someone else)\b/',
        '/\b(?:have|got) (?:someone|somebody|a person|a team|a company|a guy|a vendor|an agency|a partner|a provider|a service) (?:who |that )?(?:is |already )?(?:handling|doing|covering|taking care of|managing) (?:this|that|it|these|our|my|all)\b/',
        '/\b(?:someone|somebody|a person|a team|a company|an agency|a vendor) (?:is )?(?:already )?(?:handling|covering|taking care of|managing|doing) (?:this|that|it|our|my)\b/',
        '/\b(?:happy|content|satisfied|comfortable|pleased) with (?:our|my|the) (?:current|existing|present|setup|situation|provider|vendor|arrangement|workload|bookings|business)\b/',
        '/\b(?:happy|content|satisfied|comfortable) with (?:what we have|where we are|how things are|things as they are)\b/',
        '/\b(?:(?:we|i) )?(?:dont|do not|wont|will not|no longer) (?:really )?(?:need|want|require)(?: any| anymore| any more)?(?: more| additional| new| extra)? ?(?:bookings?|help|leads?|business|clients?|customers?|events?|work|services?|assistance|support|this|that|it|anyone)\b/',
        '/\b(?:we|i) (?:are|re|m|am)? ?(?:all|already) (?:sorted|covered|taken care of)\b/',
        '/\b(?:we|were|im|i m|i am|we are|we re) (?:all )?(?:sorted|well covered|fully covered|set for now|covered)\b/',
        '/\b(?:thanks|thank you|appreciate (?:it|that)|we appreciate (?:the|your) (?:offer|outreach|reaching out|message|text|interest|thought)|i appreciate (?:the|your) (?:offer|outreach|reaching out|message|text|interest|thought))[ ,.]{0,3}(?:but |however |though )?(?:we|i|were|im) ?(?:are|re|m|am|ll|will)? ?(?:good|fine|ok|okay|set|all set|all good|covered|sorted|passing|going to pass|gonna pass|will pass|ll pass)\b(?! to (?:go|chat|talk|roll|start|proceed))/',
        '/\b(?:we|i) (?:will|ll|are going to|gonna) (?:have to )?pass\b/',
        '/\b(?:not|isnt|arent|aren t|isn t) (?:a )?(?:good|right) (?:fit|time)\b(?! (?:this|right now) (?:week|month|but)\b)/',
        '/\bnot (?:currently )?in need\b/',
    ];

    /** A single weak word: worth a second look, never enough to end the conversation by itself. */
    private const WEAK = '/\b(?:booked|busy|slammed|swamped|capacity|handled|covered|sorted|all good|doing (?:fine|well|great)|good for now|no openings|no availability|no room)\b/';

    /** Readiness / agreement: "we're good to go", "good with that", "ready to chat". It reads positive whatever "good" is near. */
    private const AFFIRMS = '/\b(?:good|ready|set|all set|happy|down) to (?:go|chat|talk|roll|start|begin|proceed|move forward|do (?:it|this|that)|hop on|jump on)\b|\bgood (?:with|for) (?:that|this|it|me|us)\b/';

    /** "I booked a call" is the prospect talking about OUR appointment, not about being busy. */
    private const MADE_A_BOOKING = '/\b(?:i|we|just|already|ive|weve) booked (?:a|the|it|that|my|our|you|with|an|some|us)\b|\bbooked (?:a|the|it|that|an) (?:call|time|slot|demo|appointment|meeting|spot)\b/';

    /** The prospect asks, wants information, or proposes to talk: whatever else they said, this is not a rejection. */
    private const ENGAGED = [
        // asking about price / what it is / how it works
        '/\b(?:what|how much)(?: do| does| would| will| is| are| s)?(?: you| it| that| this| the)? ?(?:charge|cost|price|pricing|fee|fees|rates?|commission)\b/',
        '/\bhow much\b/',
        '/\b(?:pricing|prices|your rates|rate card|commission)\b/',
        '/\b(?:tell me more|more (?:info|information|details)|send (?:me |us )?(?:info|information|details|a link|the link)|how does (?:it|this) work|what (?:is|exactly is) (?:it|this)|what do you (?:do|offer)|whats the catch|how would (?:it|that|this) work|can you explain|what would (?:it|that) look like)\b/',
        // proposes to talk / asks for a call / a time
        '/\b(?:can|could|should|shall|may) (?:we|you|i) (?:still )?(?:talk|chat|speak|call|connect|meet|catch up|discuss|do a call|hop on)\b/',
        '/\b(?:call|text|ring|phone|reach|contact) (?:me|us)(?: back)?(?: (?:tomorrow|later|next|on|in|after|at|this|around))\b/',
        '/\bgive (?:me|us) a (?:call|ring|buzz)\b/',
        '/\b(?:talk|chat|speak|call|connect|meet) (?:tomorrow|later|next|on (?:monday|tuesday|wednesday|thursday|friday|saturday|sunday)|monday|tuesday|wednesday|thursday|friday|in an? |after |this (?:afternoon|evening|week))\b/',
        '/\b(?:tomorrow|later today|this (?:afternoon|evening)|next week) (?:works|is better|would be better|is good)\b/',
        '/\b(?:what|when) (?:times?|days?) (?:do you|are you|works|would)\b/',
    ];

    /** Explicit, present-tense interest in continuing: "we'd love to learn more", "interested in hearing more". */
    private const INTEREST = '/\b(?:(?:i|we|wed|id|would|d) ?(?:really )?(?:love|like|want|be (?:happy|glad|interested|keen))|interested|curious|keen)(?: to| in| about)? ?(?:learn|learning|hear|hearing|know|knowing|find out|discuss|discussing|talk|talking|chat|chatting|connect|more)\b/';

    /** Interest that is only deferred: the door is open but the pitch is not ours to advance. */
    private const DEFERRED_INTEREST = '/\b(?:but|though|however|except)\b.{0,40}\b(?:interested|open to|keep (?:us|me|it) in mind|check back|reach (?:back )?out|circle back|get back to|follow up|contact (?:me|us) (?:again|later|in|next|after))\b|\b(?:interested|open to)\b.{0,30}\b(?:next|after|in|later|once|when)\b|\b(?:check back|reach (?:back )?out|circle back|follow up|touch base|contact (?:me|us)|get back to (?:me|us)) (?:with (?:us|me) )?(?:in|next|after|later|at the end of|around|once)\b|\bnext (?:month|season|year|quarter|week)\b.{0,30}\b(?:interested|open|available|openings?|talk|call)\b/';

    /**
     * @return array{verdict: string, rule: string} the verdict and a short, content-free rule name for diagnostics
     */
    public static function detect(string $body): array
    {
        $text = OutreachIntentClassifier::normalise($body);

        if ($text === '') {
            return ['verdict' => self::NONE, 'rule' => 'empty'];
        }

        $engaged = self::engagedIndex($body, $text);

        if ($engaged !== null) {
            return ['verdict' => self::NONE, 'rule' => 'engaged_' . $engaged];
        }

        if (self::affirms($body)) {
            return ['verdict' => self::NONE, 'rule' => 'affirms'];
        }

        // Explicit continued interest outranks a contextual capacity objection ("fully booked this month, but we'd love to learn more").
        if (self::expressesInterest($text)) {
            return ['verdict' => self::NONE, 'rule' => 'explicit_interest'];
        }

        // Only STATEMENTS can decline. "Are you fully booked?" asks about the Agency; it is a question for the answer path.
        $statements = OutreachIntentClassifier::normalise(implode('. ', self::statements($body)));

        if ($statements === '') {
            return ['verdict' => self::NONE, 'rule' => 'questions_only'];
        }

        $strong = null;

        foreach (self::STRONG as $i => $pattern) {
            if (preg_match($pattern, $statements, $m, PREG_OFFSET_CAPTURE) === 1) {
                // "we're NOT fully booked", "we aren't at capacity": a negator just before the phrase flips it.
                $before = substr($statements, max(0, $m[0][1] - 24), min(24, $m[0][1]));

                if (preg_match('/\b(?:not|isnt|arent|wasnt|werent|never|no longer|dont|wont|cant|hardly|barely)\b(?:\s+\w+){0,2}\s*$/', $before) === 1) {
                    continue;
                }

                $strong = $i;
                break;
            }
        }

        $deferred = preg_match(self::DEFERRED_INTEREST, $statements) === 1;

        if ($strong !== null) {
            // "Fully booked this month but interested in next month": a rejection with a door left open.
            return $deferred
                ? ['verdict' => self::UNCERTAIN, 'rule' => 'deferred_interest']
                : ['verdict' => self::REJECT, 'rule' => 'polite_rejection_' . $strong];
        }

        if ($deferred && preg_match('/\b(?:not now|not right now|not this|not at the moment|cant right now|no for now)\b/', $statements) === 1) {
            return ['verdict' => self::UNCERTAIN, 'rule' => 'deferred_interest'];
        }

        // A weak word in a statement is held, never advanced and never silently rejected.
        if (preg_match(self::WEAK, $statements) === 1 && preg_match(self::MADE_A_BOOKING, $statements) !== 1 && str_word_count($statements) <= 40) {
            return ['verdict' => self::UNCERTAIN, 'rule' => 'weak_signal'];
        }

        return ['verdict' => self::NONE, 'rule' => 'none'];
    }

    /** The sentences of a reply that are not questions (a "?" or an inverted opener such as "are you ...", "do you ..."). @return list<string> */
    public static function statements(string $body): array
    {
        $out = [];

        foreach (preg_split('/(?<=[.!?])\s+|\R+/u', trim($body)) ?: [] as $sentence) {
            $norm = OutreachIntentClassifier::normalise($sentence);

            if ($norm === '' || str_contains($sentence, '?') || preg_match('/^(?:(?:are|is|do|does|did|can|could|will|would|have|has) (?:you|your|we|they|it|there|this|that|anyone|someone|i)|what|how|when|why|which|who|where)\b/', $norm) === 1) {
                continue;
            }

            $out[] = $sentence;
        }

        return $out;
    }

    /** Interest in continuing, unless a negator sits just before it ("we're not interested in learning more"). */
    public static function expressesInterest(string $text): bool
    {
        if (preg_match(self::INTEREST, $text, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return false;
        }

        $before = substr($text, max(0, $m[0][1] - 24), min(24, $m[0][1]));

        return preg_match('/\b(?:not|isnt|arent|wasnt|werent|never|no longer|dont|wont|cant|hardly|barely|no)\b(?:\s+\w+){0,2}\s*$/', $before) !== 1;
    }

    /** "We're good to go!", "good with that", "ready to chat": agreement, never a refusal. */
    public static function affirms(string $body): bool
    {
        $text = OutreachIntentClassifier::normalise($body);

        if (preg_match(self::AFFIRMS, $text, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return false;
        }

        // "we're NOT ready to chat", "not happy to proceed": a negator just before the phrase flips it.
        $before = substr($text, max(0, $m[0][1] - 24), min(24, $m[0][1]));

        return preg_match('/\b(?:not|isnt|arent|wasnt|werent|never|no longer|dont|wont|cant|hardly|barely)\b(?:\s+\w+){0,2}\s*$/', $before) !== 1;
    }

    public static function verdict(string $body): string
    {
        return self::detect($body)['verdict'];
    }

    /** Does the text ask, want information, or propose to talk? Used to keep a soft "no" phrase from ending a live conversation. */
    public static function isEngaged(string $body): bool
    {
        $text = OutreachIntentClassifier::normalise($body);

        return self::engagedIndex($body, $text) !== null || self::expressesInterest($text);
    }

    /**
     * Which ENGAGED rule the reply satisfies, or null. A negated match ("I do not want more information") is a refusal, and a bare
     * pricing noun counts only inside a question or request ("your pricing is too high" is a complaint, not an information request).
     */
    private static function engagedIndex(string $body, string $text): ?int
    {
        $request = str_contains($body, '?') || preg_match('/\b(?:send|share|tell|give|show|what|whats|how|can|could|would|please|about|wondering|curious|need to know|want to know|looking for)\b/', $text) === 1;

        foreach (self::ENGAGED as $i => $pattern) {
            if (preg_match($pattern, $text, $m, PREG_OFFSET_CAPTURE) !== 1) {
                continue;
            }

            $before = substr($text, max(0, $m[0][1] - 24), min(24, $m[0][1]));

            // Refused wanting or asking: "I do not want more information", "not interested in pricing", "please dont send info".
            if (preg_match('/\b(?:not|dont|wont|never|no longer|isnt|arent|cant)\s+(?:\w+\s+)?(?:want|need|interested in|looking for|care about|send|give|share|tell|wish)\b(?:\s+\w+){0,2}\s*$/', $before) === 1
                || preg_match('/\b(?:not|dont|wont|never|no longer)\s*$/', $before) === 1) {
                continue;
            }

            if ($i === 2 && ! $request) {
                continue;
            }

            return $i;
        }

        return null;
    }
}
