<?php

namespace App\Library\Assistant\Agency;

use App\Library\Ai\Enums\AiLane;
use App\Library\Ai\Enums\AiModelRoute;
use App\Library\Ai\Enums\AiUsageCategory;
use App\Library\Ai\AiRequest;
use App\Library\Assistant\Intent\IntentInterpreter;
use App\Library\LocalSeo\AgencySeoBoard;
use App\Models\Business;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Which cross-client operation a sentence asks for. The common requests are recognised without a model call; anything
 * else is put to the model with the operation list only. A named client is matched here, on the server — client names
 * are never sent out.
 */
final class AgencyMessageRouter
{
    public function __construct(private readonly IntentInterpreter $interpreter, private readonly AgencySeoBoard $board)
    {
    }

    /**
     * @param  array<string, AgencyOperation>  $operations
     * @return array{action: ?string, args: array<string, mixed>, reply: string}
     */
    public function route(Workspace $agency, User $actor, string $message, array $operations, string $requestId): array
    {
        $text = mb_strtolower(trim($message));
        $named = null;

        foreach ($this->board->businesses($agency) as $business) {
            $name = mb_strtolower(trim((string) $business->name));

            if ($name !== '' && str_contains($text, $name)) {
                $named = $business;
                $text = str_replace($name, 'that client', $text);

                break;
            }
        }

        $action = match (true) {
            preg_match('/\b(unanswered|unreplied|without (a )?repl)\w*.*\breview|\breviews?\b.*\b(unanswered|need(s|ing)? (a )?repl)/', $text) === 1 => 'agency_unanswered_reviews',
            preg_match('/\b(website|site)s?\b.*\b(problem|issue|broken|down|error)|\b(problem|issue)s?\b.*\b(website|site)/', $text) === 1 => 'agency_website_problems',
            preg_match('/\b(prepare|write|create|draft|make)\b.*\bgoogle (business )?posts?\b/', $text) === 1 => 'agency_prepare_google_posts',
            preg_match('/\b(prepare|create|make|write)\b.*\bdrafts?\b/', $text) === 1 => 'agency_prepare_content',
            preg_match('/\bclients?\b.*\b(need(s|ing)? attention|falling behind)|\b(client overview|who needs attention)/', $text) === 1 => 'agency_client_overview',
            default => null,
        };
        $args = [];
        $reply = '';

        if ($action === null) {
            $catalog = array_values(array_map(fn (AgencyOperation $o): array => ['key' => $o->key(), 'description' => $o->description(), 'arguments' => array_keys($o->rules())], $operations));
            $answer = $this->interpreter->interpret($text, $catalog, fn (array $messages): AiRequest => AiRequest::forWorkspace(
                workspace: $agency,
                // The agency's own Business: its plan's AI entitlement and limits pay for reading the sentence.
                business: Business::query()->where('workspace_id', $agency->id)->orderBy('id')->first(),
                category: AiUsageCategory::AskAssistant,
                lane: AiLane::Interactive,
                route: AiModelRoute::Routine,
                messages: $messages,
                maxOutputTokens: 300,
                idempotencyKey: 'grove-agency-intent:' . $actor->id . ':' . $requestId,
                actorUserId: (int) $actor->id,
                jsonMode: true,
            ));
            [$action, $args, $reply] = [$answer['action'], $answer['args'], $answer['reply']];
        } elseif ($action === 'agency_prepare_google_posts') {
            $date = self::date($text);

            if ($date !== null) {
                $args['date'] = $date;
            }
        }

        if ($action !== null && ! isset($operations[$action])) {
            return ['action' => null, 'args' => [], 'reply' => 'That is not available for your agency yet. Nothing was done.'];
        }

        if ($named !== null) {
            $args['client'] = (string) $named->uid;
        }

        return ['action' => $action, 'args' => $args, 'reply' => $reply !== '' ? $reply : ($action === null ? 'I can’t do that across your clients yet.' : '')];
    }

    /** A date the sentence states plainly; anything vaguer is asked about. */
    private static function date(string $text): ?string
    {
        if (preg_match('/\b(\d{4}-\d{2}-\d{2})\b/', $text, $m) === 1) {
            return $m[1];
        }

        if (preg_match('/\b(today|tomorrow)\b/', $text, $m) === 1) {
            return Carbon::parse($m[1])->toDateString();
        }

        if (preg_match('/\b(monday|tuesday|wednesday|thursday|friday|saturday|sunday)\b/', $text, $m) === 1) {
            return Carbon::today()->is(Str::ucfirst($m[1])) ? Carbon::today()->toDateString() : Carbon::parse('next ' . $m[1])->toDateString();
        }

        return null;
    }
}
