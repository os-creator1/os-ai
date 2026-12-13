<?php

namespace App\Library\Snippets;

use App\Models\Business;
use App\Models\MessageSnippet;

/**
 * What a Send SMS / Send email step actually says, for the new "Write new" /
 * "Use a snippet" modes.
 *
 * A step is SNIPPET-AWARE when its config has `source` = "write" | "snippet".
 * Steps saved before this feature have no `source` and are never touched: they
 * keep the original executor path byte for byte.
 *
 *   source = write    the step's own `body` (and `subject`), plus an optional
 *                     `first_name_fallback`.
 *   source = snippet  `snippet_uid` names a snippet of the SAME Business.
 *     snippet_sync on   every run reads the CURRENT snippet (its present
 *                       version, fallback and channel content).
 *     snippet_sync off  the step reads `snippet_snapshot`, the copy of the
 *                       channel content and fallback taken when it was saved;
 *                       editing or deleting the snippet changes nothing.
 *
 * A snippet that is gone, or no longer ready for the step's channel, is a
 * PROBLEM — reported here (and at publish, by WorkflowActionVerifier) instead of
 * sending anything.
 */
class SnippetStepContent
{
    public const SOURCE_WRITE = 'write';

    public const SOURCE_SNIPPET = 'snippet';

    public const PROBLEM_MISSING = 'snippet_missing';

    public const PROBLEM_CHANNEL = 'snippet_channel_unavailable';

    public const PROBLEM_SNAPSHOT = 'snippet_snapshot_missing';

    public const PROBLEM_EMPTY = 'content_empty';

    public static function isSnippetAware(array $config): bool
    {
        return in_array($config['source'] ?? null, [self::SOURCE_WRITE, self::SOURCE_SNIPPET], true);
    }

    public static function usesSnippet(array $config): bool
    {
        return ($config['source'] ?? null) === self::SOURCE_SNIPPET;
    }

    public static function isWritten(array $config): bool
    {
        return ($config['source'] ?? null) === self::SOURCE_WRITE;
    }

    /** Sync defaults ON; the builder's hidden field may deliver "1" / "0" / "true" / "false". */
    public static function staysSynced(array $config): bool
    {
        $value = $config['snippet_sync'] ?? true;

        if ($value === '' || $value === null) {
            return true;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
    }

    /** @return array<string, mixed>|null */
    public static function snapshot(array $config): ?array
    {
        $raw = $config['snippet_snapshot'] ?? null;

        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }

        return is_array($raw) ? $raw : null;
    }

    /**
     * The snapshot to store when a step saves with sync OFF.
     *
     * @return array<string, mixed>
     */
    public static function snapshotOf(MessageSnippet $snippet): array
    {
        return [
            'name' => $snippet->name,
            'shortcut' => $snippet->shortcut,
            'version' => (int) $snippet->version,
            'first_name_fallback' => $snippet->first_name_fallback,
            'sms' => $snippet->isReadyFor(MessageSnippet::CHANNEL_SMS) ? ['body' => (string) $snippet->sms_body] : null,
            'email' => $snippet->isReadyFor(MessageSnippet::CHANNEL_EMAIL) ? ['subject' => (string) $snippet->email_subject, 'body' => (string) $snippet->email_body] : null,
        ];
    }

    /**
     * @return array{problem: ?string, subject: ?string, body: string, fallback: ?string, label: string}
     */
    public function resolve(array $config, Business $business, string $channel): array
    {
        $failed = fn (string $problem, string $label = ''): array => ['problem' => $problem, 'subject' => null, 'body' => '', 'fallback' => null, 'label' => $label];

        if (! self::usesSnippet($config)) {
            $subject = is_string($config['subject'] ?? null) ? trim($config['subject']) : null;
            $body = is_string($config['body'] ?? null) ? (string) $config['body'] : '';
            $fallback = is_string($config['first_name_fallback'] ?? null) && trim($config['first_name_fallback']) !== '' ? trim($config['first_name_fallback']) : null;

            if (trim($body) === '' || ($channel === MessageSnippet::CHANNEL_EMAIL && ($subject === null || $subject === ''))) {
                return $failed(self::PROBLEM_EMPTY);
            }

            return ['problem' => null, 'subject' => $subject, 'body' => $body, 'fallback' => $fallback, 'label' => 'written in the step'];
        }

        if (self::staysSynced($config)) {
            $snippet = MessageSnippet::query()->where('business_id', (int) $business->id)->where('uid', (string) ($config['snippet_uid'] ?? ''))->first();

            if ($snippet === null) {
                return $failed(self::PROBLEM_MISSING);
            }

            $content = $snippet->contentFor($channel);

            if ($content === null) {
                return $failed(self::PROBLEM_CHANNEL, $snippet->name);
            }

            return ['problem' => null, 'subject' => $content['subject'], 'body' => $content['body'], 'fallback' => $snippet->first_name_fallback, 'label' => $snippet->name . ' (synced)'];
        }

        $snapshot = self::snapshot($config);
        $content = is_array($snapshot[$channel] ?? null) ? $snapshot[$channel] : null;

        if ($content === null || trim((string) ($content['body'] ?? '')) === '') {
            return $failed(self::PROBLEM_SNAPSHOT);
        }

        return [
            'problem' => null,
            'subject' => $channel === MessageSnippet::CHANNEL_EMAIL ? (string) ($content['subject'] ?? '') : null,
            'body' => (string) $content['body'],
            'fallback' => isset($snapshot['first_name_fallback']) && trim((string) $snapshot['first_name_fallback']) !== '' ? trim((string) $snapshot['first_name_fallback']) : null,
            'label' => ((string) ($snapshot['name'] ?? 'snippet')) . ' (saved copy)',
        ];
    }

    /** Plain-language text for a problem code. */
    public static function describe(string $problem): string
    {
        return match ($problem) {
            self::PROBLEM_MISSING => 'The snippet this step uses was deleted. Pick another snippet or write the message here.',
            self::PROBLEM_CHANNEL => 'The snippet this step uses no longer has content for this channel. Edit the snippet or pick another.',
            self::PROBLEM_SNAPSHOT => 'This step has no saved copy of the snippet for this channel.',
            default => 'This step has no message to send.',
        };
    }
}
