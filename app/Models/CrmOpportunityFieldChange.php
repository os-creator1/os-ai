<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One inline edit of a deal's value, event date, package or owner, as the
 * Activity timeline shows it: the display labels before and after (frozen when
 * the change was made, so a later rename of a package or member does not
 * rewrite history) and who made it. Append-only.
 *
 * @property int $id
 * @property int $business_id
 * @property int $opportunity_id
 * @property string $field
 * @property ?string $from_label
 * @property ?string $to_label
 * @property ?int $actor_user_id
 */
class CrmOpportunityFieldChange extends Model
{
    public const UPDATED_AT = null;

    public const FIELDS = ['value', 'event_date', 'package', 'owner'];

    public const LABEL_MAX = 191;

    protected $table = 'crm_opportunity_field_changes';

    protected $fillable = ['business_id', 'opportunity_id', 'field', 'from_label', 'to_label', 'actor_user_id'];

    public function opportunity(): BelongsTo
    {
        return $this->belongsTo(CrmOpportunity::class, 'opportunity_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
