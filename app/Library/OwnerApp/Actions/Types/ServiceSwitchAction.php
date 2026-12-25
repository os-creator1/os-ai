<?php

namespace App\Library\OwnerApp\Actions\Types;

use App\Library\OwnerApp\Actions\ActionPlan;
use App\Library\OwnerApp\OwnerAppException;
use App\Library\PlatformOwner\ServiceSwitches;
use App\Models\User;

/** Turn Calling, SMS, Email or AI off (optionally for a number of days) or back on for one account. */
class ServiceSwitchAction extends WorkspaceAction
{
    public function key(): string
    {
        return 'owner_set_service';
    }

    public function description(): string
    {
        return 'Turn calling, SMS, email or AI off or on for an account';
    }

    public function rules(): array
    {
        return $this->baseRules() + [
            'service' => ['required', 'in:' . implode(',', array_keys(ServiceSwitches::LABELS))],
            'state' => ['required', 'in:on,off'],
            'days' => ['nullable', 'integer', 'between:1,365'],
        ];
    }

    public function plan(User $owner, array $args): ActionPlan
    {
        $workspace = $this->workspace($args['workspace']);
        $service = $args['service'];
        $label = ServiceSwitches::LABELS[$service];
        $current = ServiceSwitches::active($workspace->id)[$service] ?? null;
        $off = $args['state'] === 'off';
        $days = isset($args['days']) ? (int) $args['days'] : null;

        if (! $off && $current === null) {
            throw new OwnerAppException('refused', $label . ' is already on for this account.');
        }

        if (! $off && $days !== null) {
            throw new OwnerAppException('refused', 'Turning a service back on cannot be temporary. Turn it off for a number of days instead.');
        }

        if ($off && $current !== null && $current->expires_at === null && $days === null) {
            throw new OwnerAppException('refused', $label . ' is already off for this account.');
        }

        $expires = $off && $days !== null ? now()->addDays($days)->startOfSecond() : null;

        return new ActionPlan(
            title: ($off ? 'Turn off ' : 'Turn on ') . $label . ' for ' . $workspace->name,
            lines: [
                ['label' => 'Account', 'value' => $workspace->name],
                ['label' => 'Service', 'value' => $label],
                ['label' => 'Now', 'value' => $current === null ? 'On' : 'Off' . ($current->expires_at ? ' until ' . $this->date($current->expires_at) : '')],
                ['label' => 'New setting', 'value' => $off ? 'Off' : 'On'],
                ['label' => 'Ends', 'value' => $expires === null ? 'Stays until changed' : $this->date($expires) . ' (then back on)'],
                $this->billingLine($workspace),
            ],
            warnings: $off ? [match ($service) {
                ServiceSwitches::CALLING => 'People on this account cannot place or receive calls in MotionGrove.',
                ServiceSwitches::SMS => 'Texts, campaigns and automated messages from this account stop. They are not queued for later.',
                ServiceSwitches::EMAIL => 'Email this account sends to its contacts stops, including appointment and document email. Payment receipts, sign-in and billing email are not affected.',
                ServiceSwitches::AI => 'Every AI feature on this account stops working.',
            }] : [],
            state: ['block' => $current === null ? null : [$current->expires_at?->getTimestamp()]],
            before: [$service => $current === null ? 'on' : 'off'],
            after: [$service => $off ? 'off' : 'on', 'expires_at' => $expires?->toIso8601String()],
            subjectType: 'workspace',
            subjectRef: $workspace->uid,
            apply: function () use ($workspace, $service, $off, $expires, $owner, $args, $label): string {
                $off
                    ? ServiceSwitches::block($workspace->id, $service, $expires, (int) $owner->id, $args['reason'])
                    : ServiceSwitches::unblock($workspace->id, $service);

                return $label . ($off ? ' is off' . ($expires ? ' until ' . $this->date($expires) : '') . '.' : ' is on.');
            },
        );
    }
}
