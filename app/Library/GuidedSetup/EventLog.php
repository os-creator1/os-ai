<?php

namespace App\Library\GuidedSetup;

use App\Models\GuidedSetupEvent;
use App\Models\GuidedSetupSession;

/** Onboarding analytics: one row per thing that happened. Names only; never the content of an answer. */
final class EventLog
{
    public function record(GuidedSetupSession $session, string $name, array $meta = [], ?int $userId = null): void
    {
        GuidedSetupEvent::create([
            'session_id' => $session->id,
            'user_id' => $userId ?? $session->user_id,
            'name' => $name,
            'meta' => $meta === [] ? null : $meta,
        ]);
    }

    /** Record a milestone only the first time it happens. */
    public function once(GuidedSetupSession $session, string $name, array $meta = []): void
    {
        if (! GuidedSetupEvent::query()->where('session_id', $session->id)->where('name', $name)->exists()) {
            $this->record($session, $name, $meta);
        }
    }
}
