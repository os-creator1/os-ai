<?php

namespace App\Library\OwnerApp\Actions\Types;

use App\Library\OwnerApp\Actions\ActionPlan;
use App\Library\OwnerApp\Actions\OwnerAction;
use App\Library\OwnerApp\Grants\TemporaryGrants;
use App\Library\OwnerApp\OwnerAppException;
use App\Models\OwnerApp\OwnerTemporaryGrant;
use App\Models\User;

class EndGrantAction implements OwnerAction
{
    public function __construct(private readonly TemporaryGrants $grants)
    {
    }

    public function key(): string
    {
        return 'owner_end_grant';
    }

    public function description(): string
    {
        return 'End temporary access early';
    }

    public function sensitive(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['grant' => ['required', 'uuid']];
    }

    public function plan(User $owner, array $args): ActionPlan
    {
        $grant = OwnerTemporaryGrant::query()->with('workspace')->where('uid', $args['grant'])->first()
            ?? throw new OwnerAppException('not_found', 'That temporary access does not exist.', 404);

        if ($grant->status !== OwnerTemporaryGrant::ACTIVE) {
            throw new OwnerAppException('refused', 'It has already ended.');
        }

        if ($this->grants->waitsForActiveAccount($grant)) {
            throw new OwnerAppException('refused', 'Restore the account first. This access ends by itself once the account is active.');
        }

        return new ActionPlan(
            title: 'End temporary access for ' . $grant->workspace?->name,
            lines: [['label' => 'Access', 'value' => $grant->label], ['label' => 'Would end', 'value' => $grant->expires_at->toDayDateTimeString() . ' UTC']],
            warnings: ['The previous setting is restored now.'],
            state: ['status' => $grant->status],
            before: ['status' => 'active'],
            after: ['status' => 'revoked'],
            subjectType: 'workspace',
            subjectRef: (string) $grant->workspace?->uid,
            apply: function () use ($grant, $owner): string {
                $this->grants->end($grant, OwnerTemporaryGrant::REVOKED, (int) $owner->id);

                return 'Temporary access ended.';
            },
        );
    }
}
