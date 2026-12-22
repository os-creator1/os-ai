<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AgencySeoTask extends Model
{
    use \App\Library\Traits\HasUid;

    public function generateUid()
    {
        $this->uid = (string) \Illuminate\Support\Str::uuid();
    }

    protected $table = 'agency_seo_tasks';

    protected $guarded = [];

    protected $casts = [
        'status' => 'App\\Library\\AgencySeo\\TaskStatus',
        'evidence' => 'array',
        'current_value' => 'array',
        'proposed_value' => 'array',
        'payload' => 'array',
        'rollback' => 'array',
        'public_change' => 'boolean',
        'recurring_cost' => 'boolean',
        'edited' => 'boolean',
        'cost_micros' => 'integer',
        'snoozed_until' => 'datetime',
        'expires_at' => 'datetime',
        'approved_at' => 'datetime',
        'scheduled_for' => 'datetime',
        'executed_at' => 'datetime',
        'verified_at' => 'datetime',
    ];

    /** What an approval form carries: it stops matching as soon as the facts or the proposed text change. */
    public function token(): string
    {
        return hash('sha256', $this->input_hash.'|'.json_encode($this->proposed_value));
    }

    /** May the agency edit the proposed text before approving it? */
    public function editable(): bool
    {
        return in_array($this->action_type, ['website_meta', 'static_patch', 'site_meta', 'content'], true)
            || ($this->action_type === 'gbp_profile' && ($this->payload['field'] ?? null) === 'gbp_description')
            || ($this->action_type === 'gbp_item' && ($this->payload['kind'] ?? null) !== 'photo');
    }

    public function business(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Business::class);
    }
}
