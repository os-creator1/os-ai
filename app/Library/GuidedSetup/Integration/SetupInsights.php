<?php

namespace App\Library\GuidedSetup\Integration;

use App\Models\Business;
use App\Models\GuidedSetupSession;
use Illuminate\Support\Facades\Route;

/**
 * What is unfinished about one Business's setup, shaped as the recommendation record in the Grove AI contract (§8:
 * id, title, detail, severity, url). It reads stored rows only. Consumed by the Grove tool and, once that interface is in
 * this codebase, by Integration\Assistant\OnboardingInsightProvider.
 */
final class SetupInsights
{
    /** @return list<array{id: string, title: string, detail: string, severity: string, url: ?string}> */
    public function for(Business $business, int $userId, int $limit = 3): array
    {
        if (! config('guided_setup.enabled')) {
            return [];
        }

        $session = GuidedSetupSession::query()->where('business_id', $business->id)->where('user_id', $userId)
            ->where('status', '!=', GuidedSetupSession::ABANDONED)->latest('id')->first();

        if ($session === null || $session->activated_at !== null) {
            return [];
        }

        $url = Route::has('customer.guided-setup.show') ? route('customer.guided-setup.show', ['session' => $session->uid]) : null;
        $insights = [];

        if ($session->configured_at === null) {
            $insights[] = ['id' => 'guided_setup.build', 'title' => 'Finish setting up your business', 'detail' => 'Your setup is saved part way. Pick up where you left off.', 'severity' => 'warning', 'url' => $url];
        } else {
            $insights[] = ['id' => 'guided_setup.activate', 'title' => 'Switch on what was prepared', 'detail' => 'Your forms, booking and follow-ups are prepared but not switched on.', 'severity' => 'info', 'url' => $url];
        }

        foreach (($session->results ?? []) as $part => $result) {
            if ($result['status'] === 'needs_input' && count($insights) < $limit) {
                $insights[] = ['id' => 'guided_setup.'.$part, 'title' => 'One detail is missing', 'detail' => $result['detail'], 'severity' => 'info', 'url' => $url];
            }
        }

        return array_slice($insights, 0, max(0, $limit));
    }
}
