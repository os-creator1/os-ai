<?php

namespace App\Models\OwnerApp;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OwnerDevice extends Model
{
    protected $table = 'owner_app_devices';

    protected $guarded = [];

    protected $hidden = ['access_hash', 'refresh_hash', 'previous_refresh_hash'];

    protected $casts = [
        'access_expires_at' => 'datetime',
        'idle_expires_at' => 'datetime',
        'absolute_expires_at' => 'datetime',
        'step_up_until' => 'datetime',
        'last_seen_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
