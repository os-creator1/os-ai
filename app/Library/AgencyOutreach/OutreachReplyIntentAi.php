<?php

namespace App\Library\AgencyOutreach;

use App\Library\Ai\AiGateway;
use App\Library\Ai\AiModelRouter;
use App\Library\Ai\AiRequest;
use App\Library\Ai\Enums\AiLane;
use App\Library\Ai\Enums\AiUsageCategory;
use App\Models\Workspace;
use Throwable;

/**
 * The bounded, structured reading of ONE reply the deterministic classifiers could not settle (a possible polite "no" that
 * no rule decides). It reuses the existing Outreach model request (same gateway, route, usage category and output cap as
 * OutreachQuestionMatcher) and can only answer with one word from a closed list: it never writes customer-facing text and
 * never selects anything to send. Any failure, malformed output or unknown word is `unclear`, which holds the conversation
 * for a person: the pitch is never advanced on a guess.
 */
class OutreachReplyIntentAi
{
    public const REJECT = 'reject';

    public const INTERESTED = 'interested';

    public const QUESTION = 'question';

    public const UNCLEAR = 'unclear';

    private const INTENTS = [self::REJECT, self::INTERESTED, self::QUESTION, self::UNCLEAR];

    public const MAX_OUTPUT_TOKENS = 40;

    public function __construct(
        private readonly AiGateway $gateway,
        private readonly AiModelRouter $router,
    ) {
    }

    /** @return array{intent: string, status: string} status: classified | unavailable | malformed */
    public function classify(Workspace $workspace, string $body, ?string $lastOutbound, int $inboundMessageId): array
    {
        $system = 'You classify one reply from a business owner to a cold sales text. Reply with JSON only, exactly: {"intent":"reject|interested|question|unclear"}. '
            . 'reject = they politely or indirectly decline or say they do not need it (fully booked, at capacity, already have someone, all set). '
            . 'interested = they want to continue, learn more or talk, even if they are busy right now or want a later date. '
            . 'question = they mainly ask something. unclear = you cannot tell. Choose unclear unless the meaning is plain.';

        $user = ($lastOutbound === null ? '' : "Our last text:\n" . mb_substr($lastOutbound, 0, 300) . "\n\n") . "Their reply:\n" . mb_substr($body, 0, 600);

        try {
            $category = AiUsageCategory::AgencyProspectReply;
            $route = $this->router->defaultRouteFor($category);
            $routeConfig = $this->router->config($route);

            $result = $this->gateway->complete(AiRequest::forWorkspace(
                workspace: $workspace,
                business: null,
                category: $category,
                lane: AiLane::Product,
                route: $route,
                messages: [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]],
                maxOutputTokens: min(self::MAX_OUTPUT_TOKENS, (int) $routeConfig['max_output_tokens']),
                idempotencyKey: 'agency_prospect_reply_intent:' . $inboundMessageId,
                actorUserId: null,
            ));
        } catch (Throwable) {
            return ['intent' => self::UNCLEAR, 'status' => 'unavailable'];
        }

        if (! $result->ok) {
            return ['intent' => self::UNCLEAR, 'status' => 'unavailable'];
        }

        $intent = self::parse((string) $result->content);

        return $intent === null ? ['intent' => self::UNCLEAR, 'status' => 'malformed'] : ['intent' => $intent, 'status' => 'classified'];
    }

    public static function parse(string $raw): ?string
    {
        $raw = trim($raw);
        $raw = preg_replace('/^```(?:json)?\s*|\s*```$/', '', $raw) ?? $raw;
        $data = json_decode($raw, true);

        return is_array($data) && is_string($data['intent'] ?? null) && in_array($data['intent'], self::INTENTS, true) ? $data['intent'] : null;
    }
}
