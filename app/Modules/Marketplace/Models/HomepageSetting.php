<?php

namespace App\Modules\Marketplace\Models;

use Illuminate\Database\Eloquent\Model;

/** OD-046: one admin override for the home page (see the homepage_settings migration for the key shapes). */
class HomepageSetting extends Model
{
    protected $fillable = ['key', 'value', 'updated_by'];
}
