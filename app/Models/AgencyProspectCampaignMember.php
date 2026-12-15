<?php

namespace App\Models;

use App\Enums\AgencyProspecting\AgencyProspectStage;
use App\Library\Traits\HasUid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AgencyProspectCampaignMember extends Model
{
    use HasUid;

    protected $fillable = [
        'workspace_id',
        'campaign_id',
        'prospect_id',
        'stage',
        'enrolled_at',
        'last_inbound_at',
        'last_outbound_at',
        'booking_link_sent_at',
        'followup_at',
        'followup_sent_at',
        'followup_cancelled_at',
        'proposed_slot',
        'last_provider_message_id',
        'soft_negative_count',
        'chat_box_id',
        'ai_paused_at',
        'ai_paused_by_user_id',
        'sequence_sent_ids',
        'source_contact_id',
        'sequence_evidence',
        'scheduling_state',
        'booked_at',
        'booking_appointment_id',
    ];

    protected $casts = [
        'stage' => AgencyProspectStage::class,
        'enrolled_at' => 'datetime',
        'last_inbound_at' => 'datetime',
        'last_outbound_at' => 'datetime',
        'booking_link_sent_at' => 'datetime',
        'followup_at' => 'datetime',
        'followup_sent_at' => 'datetime',
        'followup_cancelled_at' => 'datetime',
        'soft_negative_count' => 'integer',
        'ai_paused_at' => 'datetime',
        'sequence_sent_ids' => 'array',
        'sequence_evidence' => 'array',
        'scheduling_state' => 'array',
        'booked_at' => 'datetime',
    ];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(AgencyProspectCampaign::class, 'campaign_id');
    }

    public function prospect(): BelongsTo
    {
        return $this->belongsTo(AgencyProspect::class, 'prospect_id');
    }

    /** A scheduling exchange is in progress: generic follow-ups and sequence steps stay quiet until it ends. */
    public function isScheduling(): bool
    {
        $state = $this->scheduling_state;

        return is_array($state) && ($state['phase'] ?? null) !== null && ($state['phase'] ?? null) !== 'booked';
    }

    /** This member holds the prospect's booked-call conversion (the one counted by every Calls booked figure). */
    public function isCredited(): bool
    {
        return $this->booked_at !== null || $this->stage === AgencyProspectStage::Booked;
    }

    /** Members that hold a conversion: stamped by the booking detector, or Booked before stamping existed. */
    public function scopeCredited($query)
    {
        return $query->where(fn ($q) => $q->whereNotNull('booked_at')->orWhere('stage', AgencyProspectStage::Booked->value));
    }

    public function isAiPaused(): bool
    {
        return $this->ai_paused_at !== null;
    }

    public function messages(): HasMany
    {
        return $this->hasMany(AgencyProspectMessage::class, 'campaign_member_id');
    }

    /**
     * Runtime pass — a membership is "active" (non-terminal) for the
     * one-open-conversation invariant when its stage is neither Booked
     * (6) nor StoppedOptOut (99).
     */
    public function isTerminal(): bool
    {
        return in_array($this->stage, [AgencyProspectStage::Booked, AgencyProspectStage::StoppedOptOut], true);
    }
}
