<?php

namespace App\DTO\BusinessEmail;

/**
 * What a provider adapter needs to put one plain-text email on the wire.
 * Application identity (Business/Contact/Location) is deliberately absent:
 * adapters never see tenancy, only an address, a subject and a body.
 */
final class BusinessEmailOutbound
{
    public function __construct(
        public readonly string $fromEmail,
        public readonly ?string $fromName,
        public readonly string $toEmail,
        public readonly string $subject,
        public readonly string $bodyText,
        public readonly ?string $inReplyTo = null,
        public readonly ?string $references = null,
        public readonly ?string $threadId = null,
        /** Provider id of the message being answered, for providers that thread by reply (Graph createReply). */
        public readonly ?string $replyToProviderMessageId = null,
        /** Sanitized HTML alternative; only ever set for a provider whose capabilities say htmlSend. */
        public readonly ?string $bodyHtml = null,
        public readonly ?string $replyTo = null,
        public readonly ?string $listUnsubscribeUrl = null,
    ) {
    }
}
