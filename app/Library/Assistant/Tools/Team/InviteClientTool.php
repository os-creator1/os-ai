<?php

namespace App\Library\Assistant\Tools\Team;

use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\Capability\Risk;
use App\Library\Assistant\RequiresStepUp;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\Assistant\Tools\Support\RefusesInDemo;
use App\Library\Workspace\ClientInvitationManager;
use App\Models\AssistantActionProposal;
use Illuminate\Support\Facades\DB;

/** An agency invites a new client. The invitation service itself decides whether this account and person may. */
final class InviteClientTool extends BaseAction implements RequiresStepUp
{
    use RefusesInDemo;

    protected const KEY = 'invite_client';

    protected const TITLE = 'Invite an agency client';

    protected const MODULE = 'agency';

    protected const RISK = Risk::High;

    public function description(): string
    {
        return 'Agencies only: invite a new client to sign up. args: email, business_name (optional).';
    }

    public function rules(): array
    {
        return ['email' => ['required', 'email', 'max:190'], 'business_name' => ['nullable', 'string', 'max:120']];
    }

    public function available(AssistantContext $context): bool
    {
        return parent::available($context) && $context->entitled('agency_package_capabilities') && TeamTool::manages($context);
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $this->refuseInDemo();
        $email = mb_strtolower(trim((string) $args['email']));
        $name = trim((string) ($args['business_name'] ?? ''));

        return new ActionPreview(
            title: 'Invite client',
            lines: array_values(array_filter([$this->line('Email', $email), $name === '' ? null : $this->line('Business', $name)])),
            effects: ['An invitation email is sent. No charge is made by sending it.', 'You will be asked for your password to confirm.'],
            recipients: [$email],
            cost: null,
            resolved: ['email' => $email, 'business_name' => $name],
            confirmLabel: 'Send invitation',
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        return [TeamTool::manages($context)];
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        $proposalUid = (string) $resolved['_proposal_uid'];

        DB::afterCommit(function () use ($context, $resolved, $proposalUid): void {
            try {
                app(ClientInvitationManager::class)->send((int) $context->user->id, $context->workspace, $resolved['email'], $resolved['business_name'] ?: null);
                [$ok, $note] = [true, 'The invitation was sent.'];
            } catch (\Throwable $e) {
                report($e);
                [$ok, $note] = [false, 'The invitation was not sent. Check the client page for an existing invitation or plan limits.'];
            }

            AssistantActionProposal::query()->where('uid', $proposalUid)->update(['result' => json_encode(['ok' => $ok, 'message' => $note, 'url' => null, 'details' => []])]);
        });

        return new ActionOutcome('The invitation is being sent.');
    }
}
