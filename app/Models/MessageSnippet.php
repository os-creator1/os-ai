<?php

namespace App\Models;

use App\Library\Traits\HasUid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A reusable Email/SMS message of ONE Business. Every read is keyed by
 * business_id by the callers (MessageSnippetManager); there is no global scope
 * to forget.
 *
 * @property string $uid
 * @property int $business_id
 * @property string $name
 * @property string $shortcut        lower-case, without the leading "/"
 * @property bool $sms_enabled
 * @property bool $email_enabled
 * @property string|null $sms_body
 * @property string|null $email_subject
 * @property string|null $email_body
 * @property string|null $first_name_fallback
 * @property int $version
 */
class MessageSnippet extends Model
{
    use HasUid;

    public const CHANNEL_SMS = 'sms';

    public const CHANNEL_EMAIL = 'email';

    protected $table = 'message_snippets';

    protected $fillable = [
        'business_id', 'name', 'shortcut', 'sms_enabled', 'email_enabled',
        'sms_body', 'email_subject', 'email_body', 'first_name_fallback', 'version', 'created_by_user_id',
    ];

    protected $casts = [
        'sms_enabled' => 'boolean',
        'email_enabled' => 'boolean',
        'version' => 'integer',
    ];

    public function generateUid(): void
    {
        $this->uid = (string) Str::uuid();
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    /** Enabled AND written: the only state in which a channel may be inserted or sent. */
    public function isReadyFor(string $channel): bool
    {
        return match ($channel) {
            self::CHANNEL_SMS => $this->sms_enabled && trim((string) $this->sms_body) !== '',
            self::CHANNEL_EMAIL => $this->email_enabled && trim((string) $this->email_subject) !== '' && trim((string) $this->email_body) !== '',
            default => false,
        };
    }

    /** @return array{subject: string|null, body: string}|null the channel's content, or null when it is not ready */
    public function contentFor(string $channel): ?array
    {
        if (! $this->isReadyFor($channel)) {
            return null;
        }

        return $channel === self::CHANNEL_SMS
            ? ['subject' => null, 'body' => (string) $this->sms_body]
            : ['subject' => (string) $this->email_subject, 'body' => (string) $this->email_body];
    }
}
