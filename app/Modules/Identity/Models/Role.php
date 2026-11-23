<?php

namespace App\Modules\Identity\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Role extends Model
{
    use HasUuids;

    public const SUPER_ADMIN = 'super_admin';
    public const ADMIN = 'admin';
    public const ORGANIZER = 'organizer';
    public const STAFF = 'staff';
    public const CUSTOMER = 'customer';

    protected $fillable = ['key', 'name'];

    public static function idFor(string $key): string
    {
        return static::query()->where('key', $key)->valueOrFail('id');
    }
}
