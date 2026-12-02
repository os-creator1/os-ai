<?php

namespace App\Models;

use App\Library\Traits\HasUid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A named, reusable set of Outreach message settings owned by ONE Workspace.
 *
 * `settings` holds the message fields (see OutreachTemplateManager::FIELDS). A campaign never reads a
 * template after it is created: it keeps its own copy, so editing a template changes future campaigns only.
 */
class AgencyOutreachTemplate extends Model
{
    use HasUid;

    protected $fillable = ['workspace_id', 'name', 'reply_mode', 'settings'];

    protected $casts = ['settings' => 'array'];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }
}
