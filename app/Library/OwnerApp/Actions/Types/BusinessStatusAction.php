<?php

namespace App\Library\OwnerApp\Actions\Types;

use App\Enums\Business\BusinessStatus;
use App\Library\OwnerApp\Actions\ActionPlan;
use App\Library\OwnerApp\Actions\OwnerAction;
use App\Library\OwnerApp\OwnerAppException;
use App\Library\PlatformOwner\PlatformOwnerAccountActions;
use App\Models\Business;
use App\Models\User;

class BusinessStatusAction implements OwnerAction
{
    public function __construct(private readonly PlatformOwnerAccountActions $accounts)
    {
    }

    public function key(): string
    {
        return 'owner_business_status';
    }

    public function description(): string
    {
        return 'Activate or deactivate a business';
    }

    public function sensitive(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['business' => ['required', 'string', 'max:64'], 'status' => ['required', 'in:active,inactive'], 'reason' => ['required', 'string', 'min:3', 'max:500']];
    }

    public function plan(User $owner, array $args): ActionPlan
    {
        $business = Business::query()->where('uid', $args['business'])->first()
            ?? throw new OwnerAppException('not_found', 'That business does not exist.', 404);
        $to = BusinessStatus::from($args['status']);

        if ($business->status === $to) {
            throw new OwnerAppException('refused', 'The business is already ' . $to->value . '.');
        }

        return new ActionPlan(
            title: ($to === BusinessStatus::Active ? 'Activate ' : 'Deactivate ') . $business->name,
            lines: [['label' => 'Business', 'value' => (string) $business->name], ['label' => 'Current status', 'value' => (string) $business->status?->value], ['label' => 'New status', 'value' => $to->value]],
            warnings: $to === BusinessStatus::Inactive ? ['The business stops operating until it is activated again.'] : [],
            state: ['status' => $business->status?->value],
            before: ['status' => $business->status?->value],
            after: ['status' => $to->value],
            subjectType: 'business',
            subjectRef: (string) $business->uid,
            apply: function () use ($business, $to, $owner, $args): string {
                $this->accounts->changeBusinessStatus((int) $business->id, $to, (int) $owner->id, $args['reason']);

                return 'Business is now ' . $to->value . '.';
            },
        );
    }
}
