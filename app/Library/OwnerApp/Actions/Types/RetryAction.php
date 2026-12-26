<?php

namespace App\Library\OwnerApp\Actions\Types;

use App\Enums\Website\WebsiteDomainStatus;
use App\Jobs\PlatformBilling\ProcessPlatformSubscriptionEvent;
use App\Library\OwnerApp\Actions\ActionPlan;
use App\Library\OwnerApp\Actions\OwnerAction;
use App\Library\OwnerApp\OwnerAppException;
use App\Library\Website\Domains\WebsiteDomainService;
use App\Models\PlatformSubscriptionEvent;
use App\Models\User;
use App\Models\WebsiteDomain;

/**
 * The only retries offered are of work that is safe to repeat: a failed platform billing event (claimed before
 * processing, and it re-reads Stripe rather than trusting the payload) and a website domain check. Failed queue jobs
 * are never replayed from here: many of them send messages or move money.
 */
class RetryAction implements OwnerAction
{
    public function __construct(private readonly WebsiteDomainService $domains)
    {
    }

    public function key(): string
    {
        return 'owner_retry';
    }

    public function description(): string
    {
        return 'Retry a failed billing event or a website domain check';
    }

    public function sensitive(): bool
    {
        return false;
    }

    public function rules(): array
    {
        return ['kind' => ['required', 'in:billing_event,website_domain'], 'id' => ['required', 'integer']];
    }

    public function plan(User $owner, array $args): ActionPlan
    {
        $id = (int) $args['id'];

        if ($args['kind'] === 'billing_event') {
            $event = PlatformSubscriptionEvent::query()->find($id)
                ?? throw new OwnerAppException('not_found', 'That event does not exist.', 404);

            if ($event->state?->value !== 'failed') {
                throw new OwnerAppException('refused', 'Only a failed event can be retried.');
            }

            return new ActionPlan(
                title: 'Retry billing event',
                lines: [['label' => 'Event', 'value' => (string) $event->event_type], ['label' => 'Attempts', 'value' => (string) $event->attempts]],
                warnings: [],
                state: ['attempts' => $event->attempts],
                before: ['state' => 'failed'],
                after: ['state' => 'queued'],
                subjectType: 'billing_event',
                subjectRef: (string) $event->id,
                apply: function () use ($event): string {
                    ProcessPlatformSubscriptionEvent::dispatch((int) $event->id)->afterCommit();

                    return 'Queued for processing.';
                },
            );
        }

        $domain = WebsiteDomain::query()->find($id) ?? throw new OwnerAppException('not_found', 'That domain does not exist.', 404);

        if ($domain->status !== WebsiteDomainStatus::Failed) {
            throw new OwnerAppException('refused', 'Only a failed domain can be checked again.');
        }

        return new ActionPlan(
            title: 'Retry ' . $domain->domain,
            lines: [['label' => 'Domain', 'value' => (string) $domain->domain], ['label' => 'Problem', 'value' => (string) $domain->failure_reason]],
            warnings: [],
            state: ['status' => $domain->status->value, 'attempts' => $domain->attempts],
            before: ['status' => 'failed'],
            after: ['status' => 'pending_verification'],
            subjectType: 'website_domain',
            subjectRef: (string) $domain->id,
            apply: function () use ($domain): string {
                $this->domains->retry($domain);

                return 'The domain will be checked again within a minute.';
            },
        );
    }
}
