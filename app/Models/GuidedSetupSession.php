<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class GuidedSetupSession extends Model
{
    protected $table = 'guided_setup_sessions';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            $model->uid ??= (string) Str::uuid();
        });
    }

    public const OPEN = 'open';

    public const CONFIGURED = 'configured';

    public const ACTIVATED = 'activated';

    public const ABANDONED = 'abandoned';

    protected $casts = [
        'answers' => 'array',
        'skipped' => 'array',
        'results' => 'array',
        'connections' => 'array',
        'ai_reading_opt_in' => 'boolean',
        'dismissed_at' => 'datetime',
        'started_at' => 'datetime',
        'configured_at' => 'datetime',
        'activated_at' => 'datetime',
        'first_action_at' => 'datetime',
        'last_activity_at' => 'datetime',
    ];

    public function sources(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(GuidedSetupSource::class, 'session_id')->orderBy('id');
    }

    public function suggestions(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(GuidedSetupSuggestion::class, 'session_id')->orderBy('id');
    }

    public function messages(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(GuidedSetupMessage::class, 'session_id')->orderBy('id');
    }

    public function files(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(GuidedSetupFile::class, 'session_id')->orderBy('id');
    }

    public function business(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function events(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(GuidedSetupEvent::class, 'session_id')->orderBy('id');
    }

    public function answer(string $key, mixed $default = null): mixed
    {
        return $this->answers[$key] ?? $default;
    }

    public function isSkipped(string $key): bool
    {
        return in_array($key, $this->skipped ?? [], true);
    }
}
