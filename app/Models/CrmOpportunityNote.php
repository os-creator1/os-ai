<?php

namespace App\Models;

use App\Library\Traits\HasUid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * One append-only note on a CRM deal.
 *
 * @property int $id
 * @property string $uid
 * @property int $business_id
 * @property int $opportunity_id
 * @property string $body
 * @property ?int $author_user_id
 * @property ?string $client_token
 */
class CrmOpportunityNote extends Model
{
    use HasUid;

    public const UPDATED_AT = null;

    public const BODY_MAX = 2000;

    protected $table = 'crm_opportunity_notes';

    protected $fillable = ['business_id', 'opportunity_id', 'body', 'author_user_id', 'client_token'];

    public function generateUid(): void
    {
        $this->uid = (string) Str::uuid();
    }

    public function opportunity(): BelongsTo
    {
        return $this->belongsTo(CrmOpportunity::class, 'opportunity_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_user_id');
    }
}
