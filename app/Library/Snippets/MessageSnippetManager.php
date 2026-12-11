<?php

namespace App\Library\Snippets;

use App\Models\Business;
use App\Models\MessageSnippet;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Create / edit / list / delete a Business's snippets. Every read and write is
 * keyed by the Business: a uid from another Business simply is not found.
 *
 * Validation lives here (not in the controller) so every caller gets the same
 * rules: a shortcut is lower-case, unambiguous within the Business, and a
 * snippet never saves a token nothing can resolve. An enabled channel may be
 * saved EMPTY — that is a draft for later editing; it is not offered anywhere
 * until it is written (MessageSnippet::isReadyFor()).
 */
class MessageSnippetManager
{
    public const SMS_MAX = 1600;

    public const SUBJECT_MAX = 200;

    public const EMAIL_MAX = 20000;

    public function __construct(private readonly SnippetRenderer $renderer)
    {
    }

    public function find(Business $business, string $uid): ?MessageSnippet
    {
        return MessageSnippet::query()->where('business_id', (int) $business->id)->where('uid', $uid)->first();
    }

    /** The shortcut as stored: no leading slash, lower case. */
    public static function normalizeShortcut(string $shortcut): string
    {
        return strtolower(ltrim(trim($shortcut), '/'));
    }

    /**
     * @param string|null $channel 'sms' | 'email' | null for all
     *
     * @return Collection<int, MessageSnippet>
     */
    public function list(Business $business, ?string $channel = null, string $search = ''): Collection
    {
        $query = MessageSnippet::query()->where('business_id', (int) $business->id)->orderBy('name')->orderBy('id');

        if ($channel === MessageSnippet::CHANNEL_SMS) {
            $query->where('sms_enabled', true);
        } elseif ($channel === MessageSnippet::CHANNEL_EMAIL) {
            $query->where('email_enabled', true);
        }

        $search = trim($search);

        if ($search !== '') {
            $like = '%' . addcslashes(ltrim($search, '/'), '%_\\') . '%';
            $query->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('shortcut', 'like', $like));
        }

        return $query->get();
    }

    /** Snippets that can actually be used on a channel right now (enabled AND written). @return Collection<int, MessageSnippet> */
    public function usable(Business $business, string $channel, string $search = ''): Collection
    {
        return $this->list($business, $channel, $search)->filter(fn (MessageSnippet $s): bool => $s->isReadyFor($channel))->values();
    }

    /**
     * @param array<string, mixed> $input
     *
     * @throws ValidationException
     */
    public function create(Business $business, array $input, ?int $userId = null): MessageSnippet
    {
        $data = $this->validated($business, $input, null);

        try {
            return MessageSnippet::query()->create($data + ['business_id' => (int) $business->id, 'version' => 1, 'created_by_user_id' => $userId]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['shortcut' => 'That shortcut is already used by another snippet.']);
        }
    }

    /**
     * @param array<string, mixed> $input
     *
     * @throws ValidationException
     */
    public function update(Business $business, MessageSnippet $snippet, array $input): MessageSnippet
    {
        abort_unless((int) $snippet->business_id === (int) $business->id, 404);

        $data = $this->validated($business, $input, $snippet);
        $snippet->fill($data);

        if ($snippet->isDirty(['sms_enabled', 'email_enabled', 'sms_body', 'email_subject', 'email_body', 'first_name_fallback'])) {
            $snippet->version = (int) $snippet->version + 1;
        }

        try {
            $snippet->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['shortcut' => 'That shortcut is already used by another snippet.']);
        }

        return $snippet;
    }

    public function duplicate(Business $business, MessageSnippet $snippet, ?int $userId = null): MessageSnippet
    {
        abort_unless((int) $snippet->business_id === (int) $business->id, 404);

        $base = substr($snippet->shortcut, 0, 27);
        $shortcut = $base . '-2';

        for ($n = 2; MessageSnippet::query()->where('business_id', (int) $business->id)->where('shortcut', $shortcut)->exists(); $n++) {
            $shortcut = substr($base, 0, 32 - strlen((string) $n) - 1) . '-' . $n;
        }

        return MessageSnippet::query()->create([
            'business_id' => (int) $business->id,
            'name' => mb_substr($snippet->name, 0, 112) . ' copy',
            'shortcut' => $shortcut,
            'sms_enabled' => $snippet->sms_enabled,
            'email_enabled' => $snippet->email_enabled,
            'sms_body' => $snippet->sms_body,
            'email_subject' => $snippet->email_subject,
            'email_body' => $snippet->email_body,
            'first_name_fallback' => $snippet->first_name_fallback,
            'version' => 1,
            'created_by_user_id' => $userId,
        ]);
    }

    public function delete(Business $business, MessageSnippet $snippet): void
    {
        abort_unless((int) $snippet->business_id === (int) $business->id, 404);

        $snippet->delete();
    }

    /**
     * Distinct automations (workflows) whose live definitions use each snippet.
     *
     * @param Collection<int, MessageSnippet> $snippets
     *
     * @return array<string, int> snippet uid => count
     */
    public function usageCounts(Business $business, Collection $snippets): array
    {
        $counts = array_fill_keys($snippets->pluck('uid')->all(), 0);

        if ($counts === []) {
            return $counts;
        }

        $versions = DB::table('automation_workflow_versions as v')
            ->join('automation_workflows as w', 'w.id', '=', 'v.workflow_id')
            ->where('v.business_id', (int) $business->id)
            ->where('w.business_id', (int) $business->id)
            ->where('w.status', '!=', 'archived')
            ->whereIn('v.state', ['draft', 'published'])
            ->where('v.definition', 'like', '%snippet_uid%')
            ->get(['v.workflow_id', 'v.definition']);

        $used = [];

        foreach ($versions as $row) {
            foreach (self::snippetUidsIn((string) $row->definition) as $uid) {
                if (array_key_exists($uid, $counts)) {
                    $used[$uid][(int) $row->workflow_id] = true;
                }
            }
        }

        foreach ($used as $uid => $workflows) {
            $counts[$uid] = count($workflows);
        }

        return $counts;
    }

    /** @return list<string> every snippet_uid found in a workflow definition's nodes */
    public static function snippetUidsIn(string $definitionJson): array
    {
        $found = [];
        $walk = function ($value) use (&$walk, &$found): void {
            if (! is_array($value)) {
                return;
            }

            if (isset($value['snippet_uid']) && is_string($value['snippet_uid']) && ($value['source'] ?? null) === 'snippet') {
                $found[$value['snippet_uid']] = true;
            }

            foreach ($value as $child) {
                $walk($child);
            }
        };

        $decoded = json_decode($definitionJson, true);
        $walk($decoded);

        return array_keys($found);
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function validated(Business $business, array $input, ?MessageSnippet $existing): array
    {
        $errors = [];

        $name = trim((string) ($input['name'] ?? ''));

        if ($name === '' || mb_strlen($name) > 120) {
            $errors['name'] = 'Give the snippet a name (up to 120 characters).';
        }

        $shortcut = self::normalizeShortcut((string) ($input['shortcut'] ?? ''));

        if (preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/', $shortcut) !== 1) {
            $errors['shortcut'] = 'A shortcut uses letters, numbers, - or _ only (up to 32 characters), like /deposit.';
        } elseif (MessageSnippet::query()->where('business_id', (int) $business->id)->where('shortcut', $shortcut)
            ->when($existing !== null, fn ($q) => $q->where('id', '!=', $existing->id))->exists()) {
            $errors['shortcut'] = 'That shortcut is already used by another snippet.';
        }

        $sms = filter_var($input['sms_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $email = filter_var($input['email_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if (! $sms && ! $email) {
            $errors['channels'] = 'Choose where this snippet can be used: SMS, Email or both.';
        }

        $smsBody = $this->text($input['sms_body'] ?? null);
        $subject = $this->text($input['email_subject'] ?? null);
        $emailBody = $this->text($input['email_body'] ?? null);

        if ($smsBody !== null && mb_strlen($smsBody) > self::SMS_MAX) {
            $errors['sms_body'] = 'That text is too long. Keep it under ' . self::SMS_MAX . ' characters.';
        }

        if ($subject !== null && (mb_strlen($subject) > self::SUBJECT_MAX || preg_match('/[\r\n]/', $subject) === 1)) {
            $errors['email_subject'] = 'The subject must be one line of up to ' . self::SUBJECT_MAX . ' characters.';
        }

        if ($emailBody !== null && mb_strlen($emailBody) > self::EMAIL_MAX) {
            $errors['email_body'] = 'That email is too long. Keep it under ' . self::EMAIL_MAX . ' characters.';
        }

        foreach (['sms_body' => $smsBody, 'email_subject' => $subject, 'email_body' => $emailBody] as $field => $value) {
            if ($value !== null && ! isset($errors[$field]) && ($unknown = $this->renderer->unknownTokens($value, $business)) !== []) {
                $errors[$field] = 'Unknown variable ' . implode(', ', array_map(fn (string $t): string => '{{' . $t . '}}', $unknown)) . '. Pick variables from the list.';
            }
        }

        $fallback = $this->text($input['first_name_fallback'] ?? null);

        if ($fallback !== null && (mb_strlen($fallback) > 60 || str_contains($fallback, '{') || str_contains($fallback, '}') || preg_match('/[\r\n]/', $fallback) === 1)) {
            $errors['first_name_fallback'] = 'The fallback is a short word like "there" (up to 60 characters, no variables).';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'name' => $name,
            'shortcut' => $shortcut,
            'sms_enabled' => $sms,
            'email_enabled' => $email,
            // Content of a disabled channel is kept (turning it back on restores it) but is never offered.
            'sms_body' => $smsBody,
            'email_subject' => $subject,
            'email_body' => $emailBody,
            'first_name_fallback' => $fallback,
        ];
    }

    private function text(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = str_replace("\r\n", "\n", $value);

        return trim($value) === '' ? null : $value;
    }
}
