<?php

namespace App\Modules\Marketplace\Models;

use Illuminate\Database\Eloquent\Model;

/** OD-046: one home page "new event updates" subscription. Email stored lower-case and unique. */
class NewsletterSubscription extends Model
{
    protected $fillable = ['email', 'subscribed_at'];

    protected function casts(): array
    {
        return ['subscribed_at' => 'datetime'];
    }
}
