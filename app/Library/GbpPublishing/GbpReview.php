<?php

namespace App\Library\GbpPublishing;

/**
 * The few review facts the queue uses. Reviewer identity is not carried at all.
 */
final class GbpReview
{
    public function __construct(
        public readonly string $resourceName,
        public readonly int $rating,
        public readonly string $comment,
        public readonly bool $hasReply,
        /** Google's moderation of our reply: PENDING, APPROVED, REJECTED, or null when not reported. */
        public readonly ?string $replyState = null,
        public readonly ?string $replyViolation = null,
        /** When the review was written (ISO 8601), when Google says. */
        public readonly ?string $createdAt = null,
    ) {
    }
}
