<?php

namespace App\Library\AgencyOutreach;

/**
 * The deterministic reading of one prospect reply, everything the stage machine
 * needs and nothing it does not: the stop class, the question intent, whether the
 * reply is a scheduling/time reply, and whether the one-time calendar-link repeat
 * has already been spent for this prospect.
 */
final class OutreachClassification
{
    public function __construct(
        public readonly string $stop = OutreachStopClassifier::NONE,
        public readonly string $intent = OutreachIntentClassifier::NONE,
        public readonly bool $schedulingReply = false,
        public readonly bool $linkRepeatUsed = false,
        /** The reply sounds like a possible "no" that no rule settles: never advance the pitch on it (OutreachRejectionClassifier::UNCERTAIN). */
        public readonly bool $uncertainRejection = false,
        /** The content-free name of the rule behind the rejection reading, for diagnostics. */
        public readonly string $rejectionRule = '',
    ) {
    }

    public static function of(string $body, bool $linkRepeatUsed = false): self
    {
        $stop = OutreachStopClassifier::classify($body);
        $rejection = OutreachRejectionClassifier::detect($body);

        return new self(
            $stop,
            OutreachIntentClassifier::classify($body),
            OutreachIntentClassifier::isSchedulingReply($body),
            $linkRepeatUsed,
            $stop === OutreachStopClassifier::NONE && $rejection['verdict'] === OutreachRejectionClassifier::UNCERTAIN,
            $rejection['rule'],
        );
    }

    public function hasFaq(): bool
    {
        return $this->intent !== OutreachIntentClassifier::NONE;
    }
}
