<?php

namespace App\Modules\Identity\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 3.2 (OD-037): an organizer applicant's ID-proof submission. The application table is the
 * source of truth for the pending state; `organizers.status` is not extended. The document file
 * lives on the local disk only and is served to admins through a controller route, never a public URL.
 */
class OrganizerApplication extends Model
{
    use HasUuids;

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const DOCUMENT_TYPES = ['nid', 'trade_licence', 'other'];

    protected $fillable = ['user_id', 'document_type', 'document_path', 'status', 'reviewed_by', 'review_reason'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
