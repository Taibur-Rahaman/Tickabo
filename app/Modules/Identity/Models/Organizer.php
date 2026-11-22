<?php

namespace App\Modules\Identity\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Organizer extends Model
{
    use HasUuids;

    protected $fillable = ['name', 'status'];
}
