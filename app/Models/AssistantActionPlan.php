<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AssistantActionPlan extends Model
{
    public const ACTIVE = 'active';

    public const COMPLETED = 'completed';

    public const CANCELLED = 'cancelled';

    protected $guarded = ['id'];

    protected $casts = ['steps' => 'array', 'current_step' => 'integer'];
}
