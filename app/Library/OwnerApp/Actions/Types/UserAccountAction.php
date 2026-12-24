<?php

namespace App\Library\OwnerApp\Actions\Types;

use App\Library\OwnerApp\Actions\ActionPlan;
use App\Library\OwnerApp\Actions\OwnerAction;
use App\Library\OwnerApp\OwnerAppException;
use App\Library\PlatformOwner\PlatformUserActions;
use App\Models\User;

/** Account recovery, through the same service as the web admin Users page. */
class UserAccountAction implements OwnerAction
{
    private const LABELS = [
        'suspend' => 'Suspend', 'reactivate' => 'Reactivate', 'password_reset' => 'Send a password reset to',
        'resend_verification' => 'Resend email verification to', 'revoke_sessions' => 'Sign out everywhere:',
    ];

    public function __construct(private readonly PlatformUserActions $users)
    {
    }

    public function key(): string
    {
        return 'owner_user_account';
    }

    public function description(): string
    {
        return 'Suspend, reactivate or recover a user account';
    }

    public function sensitive(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['user' => ['required', 'string', 'max:64'], 'op' => ['required', 'in:' . implode(',', array_keys(self::LABELS))], 'reason' => ['required', 'string', 'min:3', 'max:500']];
    }

    public function plan(User $owner, array $args): ActionPlan
    {
        $target = User::query()->where('uid', $args['user'])->where('is_admin', false)->first()
            ?? throw new OwnerAppException('not_found', 'That user does not exist.', 404);
        $op = $args['op'];

        if (($op === 'suspend' && ! $target->status) || ($op === 'reactivate' && $target->status)) {
            throw new OwnerAppException('refused', $op === 'suspend' ? 'This account is already suspended.' : 'This account is already active.');
        }

        $sendsMail = in_array($op, ['password_reset', 'resend_verification'], true);

        return new ActionPlan(
            title: self::LABELS[$op] . ' ' . $target->email,
            lines: [['label' => 'User', 'value' => trim($target->first_name . ' ' . $target->last_name) . ' <' . $target->email . '>'], ['label' => 'Account', 'value' => $target->status ? 'Active' : 'Suspended']],
            warnings: $sendsMail ? ['This sends an email to the user.'] : [],
            state: ['status' => (bool) $target->status, 'verified' => $target->email_verified_at !== null],
            before: ['enabled' => (bool) $target->status],
            after: ['operation' => $op],
            subjectType: 'user',
            subjectRef: (string) $target->uid,
            apply: function () use ($target, $owner, $op, $args): string {
                $actor = (int) $owner->id;
                match ($op) {
                    'suspend' => $this->users->suspend($actor, $target, $args['reason']),
                    'reactivate' => $this->users->reactivate($actor, $target, $args['reason']),
                    'password_reset' => $this->users->sendPasswordReset($actor, $target),
                    'resend_verification' => $this->users->resendVerification($actor, $target),
                    'revoke_sessions' => $this->users->revokeSessions($actor, $target),
                };

                return 'Done.';
            },
        );
    }
}
