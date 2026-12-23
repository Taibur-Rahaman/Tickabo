<?php

namespace App\Modules\Events\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Brief N item 11: one staff-team record per person per event (created or self-registered). Never deleted. */
class StaffTeamRequest extends Model
{
    use HasUuids;

    public const SOURCE_ORGANIZER = 'organizer_created';
    public const SOURCE_SELF = 'self_registered';

    public const STATUS_ACTIVE = 'active';
    public const STATUS_PENDING = 'pending';
    public const STATUS_REJECTED = 'rejected';

    protected $fillable = ['user_id', 'organizer_id', 'event_id', 'requested_gate_id', 'gate_id', 'source', 'status',
        'assignment_id', 'created_by', 'decided_by', 'decided_at', 'reject_reason'];

    protected function casts(): array
    {
        return ['decided_at' => 'datetime'];
    }
}
