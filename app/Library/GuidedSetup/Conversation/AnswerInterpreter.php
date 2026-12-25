<?php

namespace App\Library\GuidedSetup\Conversation;

use App\Library\GuidedSetup\Connections\ConnectionGuide;
use App\Library\GuidedSetup\Discovery\Block;
use App\Library\GuidedSetup\Discovery\DiscoveryRunner;
use App\Library\GuidedSetup\Discovery\Fact;
use App\Library\GuidedSetup\Discovery\TextFactExtractor;
use App\Library\GuidedSetup\EventLog;
use App\Library\GuidedSetup\Playbooks\PlaybookRegistry;
use App\Library\GuidedSetup\SessionManager;
use App\Library\GuidedSetup\SuggestionStore;
use App\Models\GuidedSetupSession;
use App\Models\User;

/**
 * Turns one plain-language message into a change to the setup's own draft. It is deterministic: it can record
 * answers, edit suggestions, read a shared address and point to a connection screen. It cannot create, send,
 * publish or connect anything.
 */
final class AnswerInterpreter
{
    private const YES = '/^(y|yes|yeah|yep|yup|sure|correct|they are|we do|i do|ok|okay|looks (right|good)|that\'?s right)\b/i';

    private const NO = '/^(n|no|nope|not (really|yet)|we don\'?t|i don\'?t|none)\b/i';

    public function __construct(
        private readonly SessionManager $sessions,
        private readonly SuggestionStore $suggestions,
        private readonly QuestionPlanner $planner,
        private readonly PlaybookRegistry $playbooks,
        private readonly DiscoveryRunner $discovery,
        private readonly TextFactExtractor $extractor,
        private readonly ConnectionGuide $connections,
        private readonly EventLog $events,
    ) {
    }

    /** @return bool false when this exact message was already handled */
    public function handle(User $actor, GuidedSetupSession $session, string $text, ?string $clientMessageId = null): bool
    {
        $text = trim($text);

        if ($text === '') {
            return false;
        }

        if (SensitiveInput::detected($text)) {
            $this->sessions->say($session, "Please don't send passwords, keys or card numbers here. I haven't saved that message. Accounts are connected on their own secure screens.", 'warning');

            return true;
        }

        $question = $this->planner->next($session);

        if ($this->sessions->hear($session, $text, $clientMessageId) === null) {
            return false;
        }

        $this->events->once($session, 'first_reply');

        if ($this->connection($actor, $session, $text) || $this->skip($session, $text, $question) || $this->edit($session, $text) || $this->website($session, $text)) {
            $this->prompt($session->refresh());

            return true;
        }

        if ($question !== null && $this->reply($session, $question, $text)) {
            // A whole description that happens to name the industry is still worth reading for details.
            if ($question['key'] === 'industry' && mb_strlen($text) > 60) {
                $this->describe($session, $text);
            }

            $this->prompt($session->refresh());

            return true;
        }

        $this->describe($session, $text);
        $this->prompt($session->refresh());

        return true;
    }

    /** Say the next open question, unless it was the last thing said. */
    public function prompt(GuidedSetupSession $session): void
    {
        if ($session->sources()->whereIn('status', ['pending', 'working'])->exists()) {
            return;
        }

        $question = $this->planner->next($session);
        $last = $session->messages()->where('role', 'assistant')->reorder('id', 'desc')->first();
        $key = $question['key'] ?? 'done';

        // Once built there is nothing left to say when nothing is left to ask.
        if (($question === null && $session->configured_at !== null) || ($last !== null && ($last->payload['question'] ?? null) === $key)) {
            return;
        }

        $this->sessions->say($session, $question === null
            ? 'That is everything I need. Review the cards, then build your account.'
            : $question['prompt'], 'question', ['question' => $key]);
    }

    /** A structured answer from a button or form, for the question named. */
    public function answerChoice(GuidedSetupSession $session, string $key, string $value): void
    {
        $question = collect($this->planner->open($session))->firstWhere('key', $key);

        if ($question !== null) {
            $this->reply($session, $question, $value);
        } elseif ($key === 'industry' && $session->configured_at === null && $this->playbooks->find($value) !== null) {
            // Changing a business type that was picked up automatically, before anything is built from it.
            $session->forceFill(['playbook_key' => $value])->save();
            $this->sessions->answer($session, $key, $value);
        }
    }

    private function connection(User $actor, GuidedSetupSession $session, string $text): bool
    {
        $keys = $this->connections->match($text);

        if ($keys === []) {
            return false;
        }

        foreach ($keys as $key) {
            $card = $this->connections->card($actor, $session, $key);
            $this->sessions->say($session, $card['message'], 'connection', ['connection' => $key]);
            $this->events->record($session, 'connection_requested', ['connection' => $key]);
        }

        return true;
    }

    private function skip(GuidedSetupSession $session, string $text, ?array $question): bool
    {
        if ($question === null || preg_match('/^(skip|later|not now|skip (this|that|it)|i don\'?t know|not sure)[.!]?$/i', $text) !== 1) {
            return false;
        }

        $this->sessions->skip($session, $question['key']);

        return true;
    }

    private function edit(GuidedSetupSession $session, string $text): bool
    {
        if (preg_match('/^(?:my |our |change (?:my |our |the )?)?(business name|name|email|phone(?: number)?|description) (?:is|to|should be) (.{2,500})$/i', $text, $m) === 1) {
            $field = ['business name' => 'business.name', 'name' => 'business.name', 'email' => 'business.email', 'phone' => 'business.phone', 'phone number' => 'business.phone', 'description' => 'business.description'][strtolower($m[1])];
            $value = rtrim(trim($m[2]), '.');

            if (! $this->valid($field, $value)) {
                $this->sessions->say($session, "That doesn't look right. Please check it and send it again.");

                return true;
            }

            $this->suggestions->state($session, $field, '', ['text' => $value]);
            $this->sessions->say($session, 'Updated.');

            return true;
        }

        if (preg_match('/^(?:remove|delete|drop) (?:the )?(.{2,100}?)(?: (package|service|area|city))?[.!]?$/i', $text, $m) === 1) {
            $slug = Fact::slug($m[1]);
            $count = $session->suggestions()->whereIn('field_key', ['package', 'service', 'area'])->where('item_key', $slug)
                ->update(['status' => SuggestionStore::REJECTED, 'updated_at' => now()]);

            if ($count > 0) {
                $this->sessions->say($session, 'Removed.');

                return true;
            }
        }

        return false;
    }

    private function website(GuidedSetupSession $session, string $text): bool
    {
        if (preg_match('#^(?:(?:it\'?s|my website is|our website is|website:?)\s+)?((?:https?://)?(?:[\p{L}0-9\-]+\.)+[a-z]{2,24}(?:/\S*)?)[.!]?$#iu', $text, $m) !== 1 || str_contains($m[1], '@')) {
            return false;
        }

        $this->shareWebsite($session, $m[1]);

        return true;
    }

    public function shareWebsite(GuidedSetupSession $session, string $address): void
    {
        $address = preg_match('#^https?://#i', trim($address)) === 1 ? trim($address) : 'https://'.ltrim(trim($address), '/');
        $session->forceFill(['website_url' => mb_substr($address, 0, 2048)])->save();
        $this->sessions->say($session, "Thanks. I'm reading your website now. This can take a minute.", 'working');
        $this->discovery->add($session, 'website', $address, $address);
    }

    private function reply(GuidedSetupSession $session, array $question, string $text): bool
    {
        $key = $question['key'];
        $yes = preg_match(self::YES, $text) === 1;
        $no = preg_match(self::NO, $text) === 1;

        switch ($key) {
            case 'business_name':
                if (! $this->valid('business.name', $text)) {
                    return false;
                }
                $this->suggestions->state($session, 'business.name', '', ['text' => $text]);
                break;

            case 'industry':
                $playbook = $this->playbooks->find($text) ?? $this->playbooks->detect($text);
                if ($playbook === null) {
                    $this->sessions->answer($session, $key, 'other');

                    return true;
                }
                $session->forceFill(['playbook_key' => $playbook->key])->save();
                $this->sessions->answer($session, $key, $playbook->key);

                return true;

            case 'locale':
                // Needs a country and timezone: only the form can give those reliably.
                return false;

            case 'packages_current':
                if ($yes) {
                    $this->suggestions->confirmConfident($session, 'package');
                } elseif (! $no) {
                    return false;
                }
                break;

            case 'packages':
                if ($no) {
                    break;
                }
                $found = array_filter($this->extractor->extract(Block::fromText(str_replace([';', "\n"], "\n", $text)), 'pricing'), fn (Fact $f) => $f->field === 'package');
                if ($found === []) {
                    return false;
                }
                foreach ($found as $fact) {
                    $this->suggestions->state($session, 'package', $fact->item, $fact->value);
                }
                break;

            case 'services':
            case 'cities':
                $field = $key === 'services' ? 'service' : 'area';
                $names = $this->listOf($text);
                if ($names === []) {
                    return false;
                }
                foreach ($names as $name) {
                    $this->suggestions->state($session, $field, Fact::slug($name), $field === 'service' ? ['name' => $name] : ['text' => $name]);
                }
                break;

            case 'inquiry_email':
                $email = preg_match('/[^\s,;<>]+@[^\s,;<>]+\.[a-z]{2,24}/i', $text, $m) === 1 ? strtolower(rtrim($m[0], '.')) : null;
                if ($email === null && $yes) {
                    $email = $this->suggestions->live($session)->firstWhere('field_key', 'business.email')?->value['text'] ?? $session->business?->email;
                }
                if ($email === null || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                    return false;
                }
                $this->sessions->answer($session, $key, $email);

                return true;

            case 'deposit':
                $value = ['required' => ! $no, 'text' => $text];
                if (preg_match('/(\d{1,3})\s?%/', $text, $m) === 1 && (int) $m[1] <= 100) {
                    $value['percent'] = (int) $m[1];
                } elseif (preg_match('/[$£€]\s?([\d,]{1,9}(?:\.\d{1,2})?)/u', $text, $m) === 1) {
                    $value['amount_minor'] = (int) round((float) str_replace(',', '', $m[1]) * 100);
                }
                if (! $yes && ! $no && ! isset($value['percent']) && ! isset($value['amount_minor'])) {
                    return false;
                }
                $this->suggestions->state($session, 'policy.deposit', '', $value);
                break;

            case 'cancellation':
                if (mb_strlen($text) < 8) {
                    if (! $no) {
                        return false;
                    }
                    break;
                }
                $this->suggestions->state($session, 'policy.cancellation', '', ['text' => mb_substr($text, 0, 1500)]);
                break;

            case 'website_draft':
                if (! $yes && ! $no) {
                    return false;
                }
                $this->sessions->answer($session, $key, $yes);

                return true;

            default:
                return false;
        }

        $this->sessions->answer($session, $key, mb_substr($text, 0, 500));

        return true;
    }

    /** Anything else is a description of the business: kept as a source and read like a document. */
    private function describe(GuidedSetupSession $session, string $text): void
    {
        if (mb_strlen($text) < 25) {
            $this->sessions->say($session, "I didn't catch that. Answer the question, say \"skip\", or tell me about your business.");

            return;
        }

        try {
            $this->discovery->add($session, 'description', 'What you told us', null, $text);
            $this->sessions->say($session, 'Got it. Let me pick out the details.', 'working');
        } catch (\InvalidArgumentException $e) {
            $this->sessions->say($session, $e->getMessage());
        }
    }

    /** @return list<string> */
    private function listOf(string $text): array
    {
        $text = (string) preg_replace('/^(we|i)\s+(serve|offer|provide|do|cover|work in)\s+/i', '', $text);
        $names = [];

        foreach (preg_split('/\s*(?:,|;|\n|\band\b|&|\+)\s*/iu', $text) ?: [] as $part) {
            $part = trim($part, " \t.!-");

            if (mb_strlen($part) >= 2 && mb_strlen($part) <= 80 && preg_match('/\p{L}/u', $part) === 1 && preg_match(self::NO, $part) !== 1) {
                $names[Fact::slug($part)] = $part;
            }
        }

        return array_slice(array_values($names), 0, 30);
    }

    private function valid(string $field, string $value): bool
    {
        return match ($field) {
            'business.email' => filter_var($value, FILTER_VALIDATE_EMAIL) !== false,
            'business.phone' => strlen((string) preg_replace('/\D/', '', $value)) >= 7 && mb_strlen($value) <= 40,
            'business.name' => mb_strlen($value) >= 2 && mb_strlen($value) <= 120 && preg_match('/[\p{L}\p{N}]/u', $value) === 1,
            default => mb_strlen($value) <= 2000,
        };
    }
}
