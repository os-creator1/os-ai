<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** How a Business wants to be paid, as its owner confirmed it. */
class BusinessPaymentPreference extends Model
{
    protected $table = 'business_payment_preferences';

    protected $guarded = ['id'];

    protected $casts = [
        'deposit_percent' => 'integer',
        'deposit_amount_minor' => 'integer',
        'balance_days_before' => 'integer',
        'confirmed_at' => 'datetime',
    ];
}
