<?php

namespace App\Library\GuidedSetup\Analytics;

use App\Models\GuidedSetupEvent;
use App\Models\GuidedSetupSession;
use Illuminate\Support\Collection;

/** Completion, time to complete, drop-off, connections, first meaningful action and activation, from stored rows. */
final class SetupProgress
{
    public const MILESTONES = [
        'started' => 'Started',
        'shared' => 'Shared business details',
        'answered' => 'Answered a question',
        'built' => 'Built the account',
        'connected' => 'Connected a service',
        'activated' => 'Finished activation',
    ];

    /** @return array<string, bool> */
    public function milestones(GuidedSetupSession $session, ?int $connected = null): array
    {
        return [
            'started' => true,
            'shared' => $session->sources()->exists(),
            'answered' => ($session->answers ?? []) !== [],
            'built' => $session->configured_at !== null,
            'connected' => ($connected ?? 0) > 0 || GuidedSetupEvent::query()->where('session_id', $session->id)->where('name', 'connected')->exists(),
            'activated' => $session->activated_at !== null,
        ];
    }

    public function percent(GuidedSetupSession $session): int
    {
        if ($session->activated_at !== null) {
            return 100;
        }

        return (int) round(count(array_filter($this->milestones($session))) * 100 / count(self::MILESTONES));
    }

    /**
     * Note what is connected now, once each, and the first real thing that happened in the business after it was
     * built (a contact, an enquiry or an appointment).
     *
     * @param  list<array{key: string, status: string}>  $connections
     */
    public function observe(GuidedSetupSession $session, array $connections): void
    {
        foreach ($connections as $card) {
            if ($card['status'] === 'connected'
                && ! GuidedSetupEvent::query()->where('session_id', $session->id)->where('name', 'connected')->where('meta->connection', $card['key'])->exists()) {
                GuidedSetupEvent::create(['session_id' => $session->id, 'user_id' => $session->user_id, 'name' => 'connected', 'meta' => ['connection' => $card['key']]]);
            }
        }

        if ($session->first_action_at !== null || $session->configured_at === null || $session->business_id === null) {
            return;
        }

        $firsts = array_filter([
            \App\Models\Contacts::query()->where('business_id', $session->business_id)->where('created_at', '>=', $session->configured_at)->min('created_at'),
            \App\Models\CrmOpportunity::query()->where('business_id', $session->business_id)->where('created_at', '>=', $session->configured_at)->min('created_at'),
        ]);

        if ($firsts !== []) {
            $session->forceFill(['first_action_at' => min($firsts)])->save();
        }
    }

    /**
     * @param  Collection<int, GuidedSetupSession>  $sessions
     * @return array<string, mixed>
     */
    public function summary(Collection $sessions): array
    {
        $done = $sessions->whereNotNull('configured_at');
        $minutes = $done->map(fn ($s) => (int) round($s->started_at?->diffInSeconds($s->configured_at) / 60))->sort()->values();
        $drop = [];

        foreach ($sessions->whereNull('configured_at')->filter(fn ($s) => $s->last_activity_at?->lt(now()->subDays(3))) as $session) {
            $last = collect($this->milestones($session))->filter()->keys()->last();
            $drop[self::MILESTONES[$last]] = ($drop[self::MILESTONES[$last]] ?? 0) + 1;
        }

        arsort($drop);
        $connected = GuidedSetupEvent::query()->whereIn('session_id', $sessions->pluck('id'))->where('name', 'connected')->get();

        return [
            'total' => $sessions->count(),
            'built' => $done->count(),
            'activated' => $sessions->whereNotNull('activated_at')->count(),
            'first_action' => $sessions->whereNotNull('first_action_at')->count(),
            'average_percent' => $sessions->isEmpty() ? 0 : (int) round($sessions->avg(fn ($s) => $this->percent($s))),
            'median_minutes' => $minutes->isEmpty() ? null : (int) $minutes->median(),
            'drop_off' => $drop,
            'connections' => $connected->groupBy(fn ($e) => $e->meta['connection'] ?? 'other')->map->count()->all(),
        ];
    }
}
