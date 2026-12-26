<?php

namespace App\Library\Assistant;

use App\Library\Opportunity\CanonicalJson;
use App\Models\AssistantActionProposal;

/**
 * What a confirmation is bound to: the exact tool, resolved parameters (which hold the recipient set), Business,
 * person, preview shown and the version of the data it was computed against. If any of those differ at execution, the
 * stored hash no longer matches and nothing runs. The API's confirmation token is derived from the same hash.
 */
final class ConfirmationBinding
{
    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $preview
     */
    public static function hash(string $tool, array $params, int $businessId, int $userId, array $preview, string $fingerprint): string
    {
        return hash('sha256', CanonicalJson::encode([
            'tool' => $tool,
            'params' => $params,
            'business' => $businessId,
            'user' => $userId,
            'preview' => $preview,
            'state' => $fingerprint,
        ]));
    }

    public static function intact(AssistantActionProposal $p): bool
    {
        return hash_equals(
            (string) $p->params_hash,
            self::hash($p->tool_key, (array) $p->params, (int) $p->business_id, (int) $p->user_id, (array) $p->preview, (string) $p->state_fingerprint),
        );
    }

    public static function token(AssistantActionProposal $p): string
    {
        return hash_hmac('sha256', $p->uid . '|' . $p->params_hash, (string) config('app.key'));
    }
}
