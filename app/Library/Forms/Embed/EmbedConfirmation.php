<?php

namespace App\Library\Forms\Embed;

use App\Models\FormSubmission;
use App\Models\FormVersion;
use Carbon\Carbon;

/**
 * The owner's extra confirmation content for ONE form deployment, shown only inside an embed after an accepted
 * submission: which of the form's own fields to echo back (in the owner's order), up to five "what happens next"
 * steps, and up to two action buttons. A closed, length-bounded value, re-normalised on every read.
 *
 * Nothing here is invented: a row is the field's configured label plus the visitor's accepted answer; a step or button
 * that is not fully populated is simply not rendered; fields that were not explicitly selected never appear.
 */
final class EmbedConfirmation
{
    public const MAX_SUMMARY = 8;

    public const MAX_STEPS = 5;

    /** @var list<string> */
    public readonly array $summary;

    /** @var list<array{title: string, text: string}> */
    public readonly array $steps;

    /** @var array{primary: array{label: string, url: string}, secondary: array{label: string, url: string}} */
    public readonly array $actions;

    private function __construct(array $summary, array $steps, array $actions)
    {
        $this->summary = $summary;
        $this->steps = $steps;
        $this->actions = $actions;
    }

    public static function from(mixed $stored): self
    {
        $stored = is_array($stored) ? $stored : [];

        $summary = collect(is_array($stored['summary'] ?? null) ? $stored['summary'] : [])
            ->filter(fn ($key) => is_string($key) && preg_match('/^[a-z0-9_]{1,64}$/', $key))
            ->unique()->take(self::MAX_SUMMARY)->values()->all();

        $steps = collect(is_array($stored['steps'] ?? null) ? $stored['steps'] : [])
            ->map(fn ($step) => is_array($step) ? [
                'title' => self::clean($step['title'] ?? '', 80),
                'text' => self::clean($step['text'] ?? '', 240),
            ] : null)
            ->filter(fn ($step) => $step !== null && ($step['title'] !== '' || $step['text'] !== ''))
            ->take(self::MAX_STEPS)->values()->all();

        $actions = [];
        foreach (['primary', 'secondary'] as $slot) {
            $raw = is_array($stored['actions'][$slot] ?? null) ? $stored['actions'][$slot] : [];
            $actions[$slot] = ['label' => self::clean($raw['label'] ?? '', 40), 'url' => self::destination($raw['url'] ?? '') ?? ''];
        }

        return new self($summary, $steps, $actions);
    }

    /** @return array{summary: list<string>, steps: list<array{title: string, text: string}>, actions: array<string, array{label: string, url: string}>} */
    public function toArray(): array
    {
        return ['summary' => $this->summary, 'steps' => $this->steps, 'actions' => $this->actions];
    }

    /** A button is shown only when BOTH its label and a valid destination are present. */
    public function visibleActions(): array
    {
        return array_values(array_filter(
            [['slot' => 'primary'] + $this->actions['primary'], ['slot' => 'secondary'] + $this->actions['secondary']],
            fn (array $action) => $action['label'] !== '' && $action['url'] !== '',
        ));
    }

    /**
     * The selected fields, in the owner's order, as label + the visitor's accepted answer. Resolved against the
     * submission's OWN pinned version, so a label or key the owner changed later never misreads an old answer. A field
     * the version no longer has, a content element and an empty answer are skipped.
     *
     * @return list<array{label: string, value: string}>
     */
    public function rows(FormVersion $version, FormSubmission $submission): array
    {
        $fields = collect($version->inputFields())->keyBy('key');
        $values = (array) $submission->values;
        $rows = [];

        foreach ($this->summary as $key) {
            $field = $fields->get($key);

            if ($field === null) {
                continue;
            }

            $text = self::display((string) $field['type'], $values[$key] ?? null);

            if ($text !== '') {
                $rows[] = ['label' => (string) $field['label'], 'value' => $text];
            }
        }

        return $rows;
    }

    /** The first word of the visitor's own answer to the form's contact-name field, or null. */
    public static function firstName(FormVersion $version, FormSubmission $submission): ?string
    {
        foreach ($version->inputFields() as $field) {
            if (! empty($field['contact_name'])) {
                $name = trim((string) (((array) $submission->values)[$field['key']] ?? ''));

                return $name === '' ? null : (preg_split('/\s+/u', $name)[0] ?: null);
            }
        }

        return null;
    }

    /** An https link, or mailto:, tel: or sms:; nothing else (never javascript:, data:, http: or a credentialed URL). */
    public static function destination(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        if ($value === '' || strlen($value) > 2048 || preg_match('/[\s\x00-\x1f<>"\'\\\\]/', $value)) {
            return null;
        }

        if (preg_match('#^https://#i', $value)) {
            $parts = parse_url($value);

            return $parts !== false && ! isset($parts['user']) && str_contains((string) ($parts['host'] ?? ''), '.') ? $value : null;
        }

        if (preg_match('/^mailto:[^@,;?]+@[^@,;?]+\.[^@,;?]+(\?[A-Za-z0-9=&%._+\-]*)?$/i', $value)) {
            return $value;
        }

        if (preg_match('/^(tel|sms):\+?[0-9][0-9().\-]{5,30}(\?[A-Za-z0-9=&%._+\-]*)?$/i', $value)) {
            return $value;
        }

        return null;
    }

    private static function display(string $type, mixed $value): string
    {
        if (is_array($value)) {
            return implode(', ', array_filter(array_map(fn ($v) => is_scalar($v) ? trim((string) $v) : '', $value), fn ($v) => $v !== ''));
        }

        if (is_bool($value) || in_array($type, ['checkbox', 'consent_transactional', 'consent_marketing'], true)) {
            return $value ? 'Yes' : '';
        }

        $text = is_scalar($value) ? trim((string) $value) : '';

        if ($text === '') {
            return '';
        }

        try {
            if ($type === 'date') {
                return Carbon::createFromFormat('!Y-m-d', $text)->format('D, M j, Y');
            }
            if ($type === 'datetime') {
                return Carbon::createFromFormat('Y-m-d\TH:i', $text)->format('D, M j, Y · g:i A');
            }
        } catch (\Throwable) {
            return $text;
        }

        return $text;
    }

    private static function clean(mixed $value, int $max): string
    {
        $value = is_scalar($value) ? trim(preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f]/', '', (string) $value)) : '';

        return mb_substr($value, 0, $max);
    }
}
