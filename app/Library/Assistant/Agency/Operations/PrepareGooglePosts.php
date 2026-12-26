<?php

namespace App\Library\Assistant\Agency\Operations;

use App\Library\AgencySeo\AgencySeoContext;
use App\Library\AgencySeo\Permissions;
use App\Library\Assistant\Agency\AgencyOperation;
use App\Library\Assistant\Gbp\GbpActions;
use App\Models\AgencyClientWorkspaceRelationship;
use App\Models\Business;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Carbon;

/** "Prepare a Google post for all my clients": one catalogue call per client, so each succeeds or fails alone. */
final class PrepareGooglePosts extends AgencyOperation
{
    public function __construct(private readonly GbpActions $gbp, private readonly AgencySeoContext $context)
    {
    }

    public function key(): string
    {
        return 'agency_prepare_google_posts';
    }

    public function title(): string
    {
        return 'Prepare Google posts';
    }

    public function description(): string
    {
        return 'Write a Google post for a date for each eligible client and put it in the approval queue. args: date (YYYY-MM-DD).';
    }

    public function writes(): bool
    {
        return true;
    }

    public function module(): string
    {
        return 'gbp';
    }

    public function available(Workspace $agency): bool
    {
        return $this->gbp->has('gbp_prepare_posts');
    }

    public function rules(): array
    {
        return ['date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today', 'before_or_equal:' . Carbon::today()->addDays(30)->format('Y-m-d')]];
    }

    public function effect(): string
    {
        return 'Puts each post in the approval queue. Nothing is sent to Google until it is approved there.';
    }

    public function ineligible(Workspace $agency, User $actor, Business $business, AgencyClientWorkspaceRelationship $link, array $args): ?string
    {
        $facts = app(\App\Library\AgencySeo\ClientFacts::class)->gather($business);

        return match (true) {
            \App\Library\GbpAutopilot\GbpSettings::mode((int) $agency->id, (int) $business->id) === \App\Library\GbpAutopilot\GbpSettings::MANUAL => 'Manual mode',
            empty($facts['services']) || blank($facts['locations'][0]['city'] ?? null) => 'Add a service and town first',
            $this->context->paused((int) $agency->id, (int) $business->id) => 'Paused',
            $this->context->decision((int) $agency->id, (int) $business->id, 'gbp_post') === Permissions::DISABLED => 'Google posts are switched off',
            default => null,
        };
    }

    public function plan(Workspace $agency, Business $business, AgencyClientWorkspaceRelationship $link, array $args): array
    {
        return ['line' => 'One post for ' . $args['date'], 'cost_micros' => 0, 'state' => hash('sha256', (string) $args['date'])];
    }

    public function apply(Workspace $agency, User $actor, Business $business, AgencyClientWorkspaceRelationship $link, array $args): array
    {
        $result = $this->gbp->run($actor, $agency, 'gbp_prepare_posts', ['date' => $args['date'], 'client' => (string) $business->uid]);
        $row = collect((array) ($result['clients'] ?? []))->firstWhere('client', (string) $business->uid);

        return ['ok' => (bool) ($row['prepared'] ?? false), 'note' => (string) ($row['note'] ?? $result['message'] ?? 'Not prepared')];
    }
}
