<?php

namespace App\DTO\BusinessEmail;

use App\Enums\BusinessEmail\BusinessEmailSource;
use App\Models\Business;
use App\Models\BusinessEmailMessage;
use App\Models\BusinessLocation;
use App\Models\Contacts;

/**
 * The canonical, application-level request to email a Contact. It carries
 * application identity only — never a provider, an account id or a
 * credential. The sender resolves the account, sender identity and provider.
 *
 * `operationKey` is the idempotency identity (unique per Business). A
 * manual form uses a per-render token; a future Automation step will use a
 * deterministic key derived from its step run so a retry never double-sends.
 */
final class BusinessEmailSendRequest
{
    public function __construct(
        public readonly Business $business,
        /** Null only for a reply to a sender who is not a Contact. */
        public readonly ?Contacts $contact,
        public readonly string $subject,
        public readonly string $bodyText,
        public readonly string $operationKey,
        public readonly BusinessEmailSource $source = BusinessEmailSource::Manual,
        public readonly ?BusinessLocation $location = null,
        public readonly ?int $sentByUserId = null,
        public readonly ?int $automationStepRunId = null,
        /** Makes this a reply: same thread, RFC reply headers, counterpart address. */
        public readonly ?BusinessEmailMessage $inResponseTo = null,
        /** Sanitized HTML alternative (App\Library\BusinessEmail\SafeEmailMarkup), only when the person used formatting. */
        public readonly ?string $bodyHtml = null,
        /** Newsletters: a validated reply-to address and the RFC 8058 one-click unsubscribe URL. */
        public readonly ?string $replyTo = null,
        public readonly ?string $listUnsubscribeUrl = null,
    ) {
    }
}
