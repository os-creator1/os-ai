<?php

namespace App\Models;

use App\Enums\AgencyProspecting\AgencyProspectCampaignStatus;
use App\Library\Traits\HasUid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AgencyProspectCampaign extends Model
{
    use HasUid;

    protected $fillable = [
        'workspace_id',
        'channel_id',
        'name',
        'status',
        'context',
        'opening_message',
        'sending_mode',
        'reply_mode',
        'script_snapshot',
        'template_id',
        'recipient_source',
        'contact_group_id',
        'contact_group_business_id',
        'recipients_synced_at',
        'recipient_report',
        'min_send_interval_seconds',
    ];

    /** Recipients come from a Business-scoped CRM contact group. NULL = legacy individual enrollment. */
    public const SOURCE_CONTACT_GROUP = 'contact_group';

    public function usesContactGroup(): bool
    {
        return $this->recipient_source === self::SOURCE_CONTACT_GROUP;
    }

    /** BYO-channel Prospecting runtime (every pre-Outreach campaign). */
    public const MODE_CHANNEL = 'channel';

    /** Agency Outreach: canonical messaging + the deterministic engine. */
    public const MODE_MANAGED = 'managed';

    public function isManaged(): bool
    {
        return $this->sending_mode === self::MODE_MANAGED;
    }

    /** The existing behaviour: scripted follow-ups, approved-answer matching and AI help. */
    public const REPLY_AUTOMATED = 'automated';

    /** One opener per prospect; the owner answers every reply. Nothing else is ever sent automatically. */
    public const REPLY_OPENER_ONLY = 'opener_only';

    public function isOpenerOnly(): bool
    {
        return $this->reply_mode === self::REPLY_OPENER_ONLY;
    }

    protected $casts = [
        'status' => AgencyProspectCampaignStatus::class,
        'recipients_synced_at' => 'datetime',
        'recipient_report' => 'array',
        'script_snapshot' => 'array',
    ];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function channel(): BelongsTo
    {
        return $this->belongsTo(AgencyProspectingChannel::class, 'channel_id');
    }

    public function members(): HasMany
    {
        return $this->hasMany(AgencyProspectCampaignMember::class, 'campaign_id');
    }
}
