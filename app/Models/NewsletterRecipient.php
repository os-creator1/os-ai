<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class NewsletterRecipient extends Model
{
    public const PENDING = 'pending';
    public const ACCEPTED = 'accepted';
    public const FAILED = 'failed';
    public const UNCONFIRMED = 'unconfirmed';
    public const SKIPPED_SUPPRESSED = 'skipped_suppressed';
    public const SKIPPED_INVALID = 'skipped_invalid';

    protected $table = 'newsletter_recipients';

    protected $guarded = ['id'];
}
