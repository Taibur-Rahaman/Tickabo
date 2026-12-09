<?php

namespace App\Modules\Audit\Services;

use App\Modules\Audit\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class AuditLogger
{
    /** Metadata keys that must never reach the audit trail. */
    private const REDACT = ['password', 'token', 'credential', 'secret', 'signature', 'authorization', 'device_token'];

    /**
     * Brief F point 21 (retention scope): the Activity log keeps SECURITY-MANDATORY entries only. These
     * high-volume, non-security actions are never written at all — the per-user payment counts live on the
     * payments table instead (ProfilePresenter / admin Users page), so dropping the rows loses no number,
     * and a callback rejection still lands as payment.callback_rejected with its reason in metadata.
     * A failed sign-in stays (auth.login with result=failure); a successful one was never written.
     * Everything not listed here is still recorded: role changes, approval decisions, admin actions,
     * callback rejections, access denials, device/staff/gate changes and money decisions (refunds,
     * payouts, order.refunded).
     */
    private const NOT_RETAINED = [
        'auth.login' => ['success'], // failed sign-ins (result=failure) are kept
        'auth.logout' => null, // any result: sign-outs are noise (OD-027)
        'auth.logout_all' => null,
        'payment.failed' => null,
        'payment.succeeded' => null,
        'order.created' => null,
        'tickets.issued' => null, // one row per ticket issued: the highest-volume non-security row
    ];

    public function __construct(private readonly ?Request $request = null) {}

    public function record(
        string $action,
        string $result,
        ?string $actorUserId = null,
        ?string $resourceType = null,
        ?string $resourceId = null,
        array $metadata = [],
        ?string $actorDeviceId = null,
    ): AuditLog {
        if ($this->isNotRetained($action, $result)) {
            // Not written. An unsaved row is returned so callers that hold the return value keep
            // working (no caller uses it today, but the signature promises an AuditLog).
            return new AuditLog([
                'actor_user_id' => $actorUserId,
                'actor_device_id' => $actorDeviceId,
                'action' => $action,
                'resource_type' => $resourceType,
                'resource_id' => $resourceId,
                'result' => $result,
                'correlation_id' => $this->correlationId(),
                'ip_address' => $this->request?->ip(),
                'metadata' => self::redact($metadata) ?: null,
            ]);
        }

        return AuditLog::create([
            'actor_user_id' => $actorUserId,
            'actor_device_id' => $actorDeviceId,
            'action' => $action,
            'resource_type' => $resourceType,
            'resource_id' => $resourceId,
            'result' => $result,
            'correlation_id' => $this->correlationId(),
            'ip_address' => $this->request?->ip(),
            'metadata' => self::redact($metadata) ?: null,
        ]);
    }

    /** Whether this (action, result) pair is outside the Brief F point 21 retention scope. */
    public static function isNotRetained(string $action, string $result): bool
    {
        if (! array_key_exists($action, self::NOT_RETAINED)) {
            return false;
        }
        $results = self::NOT_RETAINED[$action];

        return $results === null || in_array($result, $results, true);
    }

    /** The actions ActivityQuery hides for rows written before the retention change (same list). */
    public static function notRetainedActions(): array
    {
        return array_keys(self::NOT_RETAINED);
    }

    private function correlationId(): ?string
    {
        if (! $this->request) {
            return null;
        }        $id = $this->request->attributes->get('correlation_id');
        if (! $id) {
            $header = (string) $this->request->header('X-Request-Id', '');
            $id = preg_match('/^[A-Za-z0-9\-]{8,64}$/', $header) ? $header : (string) Str::uuid7();
            $this->request->attributes->set('correlation_id', $id);
        }

        return $id;
    }

    /** Also applied again on read by the activity history (defence in depth for rows written before a rule change). */
    public static function redact(array $data): array
    {
        foreach ($data as $key => $value) {
            foreach (self::REDACT as $needle) {
                if (is_string($key) && str_contains(strtolower($key), $needle)) {
                    unset($data[$key]);
                    continue 2;
                }
            }
            if (is_array($value)) {
                $data[$key] = self::redact($value);
            }
        }

        return $data;
    }
}
