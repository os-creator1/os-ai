<?php

namespace App\Models\OwnerApp;

use App\Models\Workspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OwnerTemporaryGrant extends Model
{
    public const ACTIVE = 'active';

    public const EXPIRED = 'expired';

    public const REVOKED = 'revoked';

    protected $table = 'owner_temporary_grants';

    protected $guarded = [];

    protected $casts = [
        'changes' => 'array',
        'end_notes' => 'array',
        'expires_at' => 'datetime',
        'ended_at' => 'datetime',
    ];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }
}
