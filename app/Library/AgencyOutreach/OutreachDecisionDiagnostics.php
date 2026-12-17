<?php

namespace App\Library\AgencyOutreach;

use Illuminate\Support\Facades\Log;

/**
 * One concise, structured log line per automated decision: WHY a reply was selected, skipped or held. Only whitelisted,
 * content-free facts are ever written (ids, counts, rule names, outcome codes): never a message body, a phone number, an
 * email address, a calendar URL or a secret.
 */
final class OutreachDecisionDiagnostics
{
    /** Keys that may be logged, and the shape each one is reduced to. */
    private const SCALARS = [
        'member_id', 'inbound_id', 'group_size', 'workspace_id', 'campaign_id', 'stage', 'intent', 'stop', 'rejection_rule',
        'uncertain_rejection', 'reason', 'action', 'match', 'ai', 'ai_intent', 'unresolved', 'step_id',
    ];

    /** @param  array<string, mixed>  $facts */
    public static function log(array $facts): void
    {
        $out = [];

        foreach (self::SCALARS as $key) {
            if (array_key_exists($key, $facts) && (is_scalar($facts[$key]) || $facts[$key] === null)) {
                $out[$key] = $facts[$key];
            }
        }

        foreach (['answer_ids'] as $key) {
            if (isset($facts[$key]) && is_array($facts[$key])) {
                $out[$key] = array_values(array_map(static fn ($id): string => mb_substr((string) $id, 0, 40), array_slice($facts[$key], 0, 12)));
            }
        }

        if (isset($facts['scheduling']) && is_array($facts['scheduling'])) {
            $out['scheduling'] = array_intersect_key($facts['scheduling'], array_flip(['detected', 'request', 'calendar', 'availability', 'skipped', 'surfaced', 'final']));
        }

        Log::info('outreach.decision', $out);
    }
}
