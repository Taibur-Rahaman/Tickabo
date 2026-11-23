<?php

namespace App\Modules\Audit\Services;

use App\Modules\Audit\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class AuditLogger
{
    /** Metadata keys that must never reach the audit trail. */
    private const REDACT = ['password', 'token', 'credential', 'secret', 'signature', 'authorization', 'device_token'];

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

    private function correlationId(): ?string
    {
        if (! $this->request) {
            return null;
        }
        $id = $this->request->attributes->get('correlation_id');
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
