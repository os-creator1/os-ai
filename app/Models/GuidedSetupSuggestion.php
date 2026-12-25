<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class GuidedSetupSuggestion extends Model
{
    protected $table = 'guided_setup_suggestions';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            $model->uid ??= (string) Str::uuid();
        });

        static::saving(function (self $model): void {
            if ($model->isDirty(['value', 'status', 'replace_existing']) && $model->decidedByItsOwner()) {
                $model->client_decided_at = now();
            }
        });
    }

    protected $casts = ['value' => 'array', 'replace_existing' => 'boolean', 'client_decided_at' => 'datetime'];

    /** The signed-in person is the one this setup belongs to, and it is theirs rather than an agency's draft. */
    private function decidedByItsOwner(): bool
    {
        if (! in_array($this->status, ['confirmed', 'edited'], true) || auth()->id() === null) {
            return false;
        }

        $session = GuidedSetupSession::query()->find($this->session_id);

        return $session !== null && (int) $session->user_id === (int) auth()->id()
            && ($session->agency_workspace_id === null || $session->business_id !== null);
    }
}
