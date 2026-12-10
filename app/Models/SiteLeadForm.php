<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The Forms V1 form a registered static site posts its leads into (see SiteLeadFormProvisioner).
 *
 * @property int $id
 * @property string $site_key
 * @property int $business_id
 * @property int $form_id
 */
class SiteLeadForm extends Model
{
    protected $table = 'site_lead_forms';

    protected $fillable = ['site_key', 'business_id', 'form_id'];

    protected $casts = [
        'business_id' => 'integer',
        'form_id' => 'integer',
    ];
}
