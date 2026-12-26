<?php

namespace App\Library\GbpAutopilot\Grove;

use App\Library\AgencySeo\Gbp\ProfileAudit;
use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\GbpAutopilot\ChangeRequests;
use App\Models\Business;

/** A profile edit prepared from chat: it becomes an approval task showing Google's current and the proposed value. */
abstract class ProfileChangeAction extends GbpQueueAction
{
    protected const FIELD = '';

    /** @return array{0: mixed, 1: string} the value ChangeRequests takes, and how to show it */
    abstract protected function input(AssistantContext $context, Business $business, array $args): array;

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $manager = $this->manager($context);
        $business = $this->scope->one($context, $manager, $args['client'] ?? null);
        [$value, $shown] = $this->input($context, $business, $args);
        if (ProfileAudit::latest((int) $business->id) === null) {
            throw new AssistantActionRefused('not_read', 'The Google profile of '.$business->name.' has not been read yet. It needs a connected, verified location.');
        }

        return new ActionPreview(
            static::TITLE.' for '.$business->name,
            [$this->line('Business', (string) $business->name), $this->line('Proposed', $shown)],
            ['Puts the change in Approvals with Google\'s current value beside it.', 'Google is not changed until it is approved there.'],
            [], null,
            ['client' => $business->uid, 'value' => $value],
            'Send to approvals',
        );
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        $manager = $this->manager($context);
        $business = $this->business($context, $resolved);
        $this->guard(fn () => app(ChangeRequests::class)->request($context->user, $manager, $business, static::FIELD, $resolved['value']));

        return new ActionOutcome('The change for '.$business->name.' is waiting for approval. Google has not been changed.',
            $this->approvalsUrl($manager, $business->uid));
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        $business = $this->business($context, $resolved);

        return ['profile' => ProfileAudit::latest((int) $business->id)['profile'] ?? null];
    }

    private function business(AssistantContext $context, array $resolved): Business
    {
        foreach ($this->scope->businesses($this->manager($context)) as $business) {
            if ($business->uid === $resolved['client']) {
                return $business;
            }
        }

        throw new AssistantActionRefused('gone', 'That business is no longer managed from this account.');
    }
}
