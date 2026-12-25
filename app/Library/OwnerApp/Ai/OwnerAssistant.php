<?php

namespace App\Library\OwnerApp\Ai;

use App\Library\OwnerApp\Accounts\OwnerAccountDirectory;
use App\Library\OwnerApp\Stats\OwnerMetrics;
use App\Models\AutomationExecution;
use App\Models\Business;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * The Owner app's assistant. It answers questions from the platform's own records and PROPOSES changes; a proposal is
 * previewed and confirmed exactly like a tapped button. It never executes anything.
 */
class OwnerAssistant implements OwnerIntentInterpreter
{
    public function __construct(
        private readonly OwnerRequestParser $parser,
        private readonly OwnerModelParser $model,
        private readonly OwnerAccountDirectory $accounts,
        private readonly OwnerMetrics $metrics,
    ) {
    }

    public function interpret(User $owner, string $request, array $catalog, array $context = []): array
    {
        $intent = $this->parser->parse($request);

        if ($intent['intent'] === 'unknown' && config('owner.ai_enabled')) {
            $intent = $this->model->parse((int) $owner->id, $request);
        }

        $timezone = (string) ($context['timezone'] ?? 'UTC');
        $reason = mb_substr('Assistant request: ' . $request, 0, 500);

        return match ($intent['intent']) {
            'plan_access' => $this->change($intent, $context, 'owner_temporary_plan_access',
                ['tier' => $intent['tier'], 'days' => $intent['days'], 'reason' => $reason]),
            'module' => $this->change($intent, $context, 'owner_set_module',
                ['module' => $intent['target'], 'state' => $intent['state'] === 'on' ? 'enabled' : 'disabled', 'reason' => $reason]),
            'service' => $this->change($intent, $context, 'owner_set_service',
                ['service' => $intent['target'], 'state' => $intent['state'], 'reason' => $reason]),
            'trials_expiring' => $this->list('trial_expiring', $intent['days'], $timezone,
                match ($intent['days']) {
                    0 => 'Trials expiring today',
                    1 => 'Trials expiring tomorrow',
                    default => 'Trials expiring in the next ' . $intent['days'] . ' days',
                }),
            'inactive' => $this->list('inactive', $intent['days'], $timezone, 'No sign-in for ' . $intent['days'] . ' days'),
            'revenue' => $this->revenue($intent['range'], $timezone),
            'failed_automations' => $this->failedAutomations($timezone),
            'announcement' => $this->announcement($intent),
            default => $this->reply('I did not understand that. Try: “Give Kaleb 30 days of Growth”, “Enable SEO for Kaleb”, '
                . '“Who has a trial ending this week?”, “Who has not logged in for 14 days?”, “Show monthly revenue”, '
                . '“Show failed automations today” or “Prepare an announcement for every Growth customer”.'),
        };
    }

    private function change(array $intent, array $context, string $action, array $args): array
    {
        $name = $intent['account'] ?? null;

        if ($name === null) {
            $workspace = isset($context['account']) ? Workspace::query()->where('uid', $context['account'])->first() : null;

            return $workspace === null
                ? $this->reply('Which account? Say its name, or open the account first and ask from there.')
                : ['action' => $action, 'args' => ['workspace' => $workspace->uid] + $args, 'reply' => 'Check this before you confirm.'];
        }

        $found = $this->accounts->accounts(['q' => $name]);

        if ($found['total'] === 0) {
            return $this->reply('No account matches “' . $name . '”.');
        }

        if ($found['total'] > 1) {
            // Never guess between accounts: the owner picks, then asks again about that one.
            return $this->reply($found['total'] . ' accounts match “' . $name . '”. Open the right one and ask from there, or use its full name.')
                + ['results' => ['title' => 'Matches', 'items' => $this->items($found['items'], fn ($a) => $a['owner']['email'] ?? '')]];
        }

        return ['action' => $action, 'args' => ['workspace' => $found['items'][0]['uid']] + $args,
            'reply' => 'For ' . $found['items'][0]['name'] . '. Check this before you confirm.'];
    }

    private function list(string $filter, int $days, string $timezone, string $title): array
    {
        $found = $this->accounts->accounts(['filter' => $filter, 'days' => $days, 'timezone' => $timezone]);
        $detail = $filter === 'inactive'
            ? fn ($a) => $a['last_active_at'] === null ? 'Never signed in' : 'Last seen ' . substr($a['last_active_at'], 0, 10)
            : fn ($a) => 'Trial ends ' . substr((string) $a['trial_ends_at'], 0, 10);
        $shown = count($found['items']);

        return $this->reply($found['total'] === 0 ? $title . ': none.' : $title . ': ' . $found['total'] . ($shown < $found['total'] ? ' (showing ' . $shown . ')' : '') . '.')
            + ['results' => ['title' => $title, 'items' => $this->items($found['items'], $detail)]];
    }

    private function revenue(string $range, string $timezone): array
    {
        $overview = $this->metrics->overview($range === 'today' ? 'today' : ($range === 'year' ? 'year' : $range), $timezone);
        $card = $overview['revenue']['range'];
        $label = ['today' => 'today', 'week' => 'this week', 'month' => 'this month', 'year' => 'this year'][$range];

        if ($card['value'] === null) {
            return $this->reply('Revenue ' . $label . ' is not available. ' . ($card['note'] ?? ''));
        }

        $amounts = collect($card['value'])->map(fn ($minor, $currency) => \App\Library\PlatformBilling\Offers\PlatformMoney::display((int) $minor, (string) $currency))->implode(', ');

        return $this->reply('Collected subscription revenue ' . $label . ': ' . ($amounts === '' ? 'nothing yet' : $amounts) . '. ' . ($card['note'] ?? ''));
    }

    private function failedAutomations(string $timezone): array
    {
        $since = CarbonImmutable::now($timezone)->startOfDay()->utc();
        $rows = AutomationExecution::query()->where('status', 'failed')->where('updated_at', '>=', $since)
            ->selectRaw('business_id, count(*) as n')->groupBy('business_id')->orderByDesc('n')->limit(25)->get();
        $businesses = Business::query()->with('workspace:id,uid')->whereIn('id', $rows->pluck('business_id'))->get()->keyBy('id');
        $items = $rows->map(fn ($r) => ['uid' => $businesses[$r->business_id]?->workspace?->uid, 'title' => (string) $businesses[$r->business_id]?->name,
            'detail' => $r->n . ' failed today'])->all();

        return $this->reply($items === [] ? 'No automation has failed today.' : 'Failed automations today: ' . (int) $rows->sum('n') . '.')
            + ['results' => ['title' => 'Failed automations today', 'items' => $items]];
    }

    private function announcement(array $intent): array
    {
        $audience = match (true) {
            $intent['tier'] !== null => ['kind' => 'tiers', 'tiers' => [$intent['tier']]],
            (bool) $intent['trial'] => ['kind' => 'trial'],
            default => ['kind' => 'everyone'],
        };
        $who = $intent['tier'] !== null ? 'every ' . ucfirst($intent['tier']) . ' customer' : ($intent['trial'] ? 'everyone on a trial' : 'everyone');

        return $this->reply('Write the message for ' . $who . '. Nothing is sent until you review and confirm it.')
            + ['draft_announcement' => ['audience' => $audience]];
    }

    private function items(array $accounts, callable $detail): array
    {
        return array_map(fn ($a) => ['uid' => $a['uid'], 'title' => $a['name'], 'detail' => $detail($a)], array_slice($accounts, 0, 25));
    }

    private function reply(string $text): array
    {
        return ['action' => null, 'args' => [], 'reply' => $text];
    }
}
