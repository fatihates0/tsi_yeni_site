<?php

namespace App\Services\Invitation;

use App\Models\InvitationAuditLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class InvitationAuditService
{
    /** @var list<string> */
    private const array SENSITIVE_KEYS = [
        'code',
        'raw_code',
        'invite_code',
        'password',
        'password_confirmation',
        'token',
        'secret',
    ];

    /**
     * @param  array<string, mixed>|null  $beforeValues
     * @param  array<string, mixed>|null  $afterValues
     */
    public function log(
        ?User $actor,
        string $action,
        string $targetType,
        int|string|null $targetId = null,
        ?array $beforeValues = null,
        ?array $afterValues = null,
        ?string $reason = null,
        ?Request $request = null,
    ): ?InvitationAuditLog {
        $resolvedRequest = $request ?? (app()->bound('request') ? request() : null);

        try {
            return InvitationAuditLog::create([
                'actor_id' => $actor?->id,
                'actor_name' => $actor?->name ?? 'System',
                'target_type' => $targetType,
                'target_id' => $targetId !== null ? (string) $targetId : null,
                'action' => $action,
                'before_values' => $beforeValues !== null ? $this->redact($beforeValues) : null,
                'after_values' => $afterValues !== null ? $this->redact($afterValues) : null,
                'reason' => $reason,
                'request_id' => $resolvedRequest?->header('X-Request-Id') ?? (string) Str::uuid(),
                'ip_address' => $resolvedRequest?->ip(),
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    private function redact(array $data): array
    {
        $sanitized = [];

        foreach ($data as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::SENSITIVE_KEYS, true)) {
                $sanitized[$key] = '[REDACTED]';

                continue;
            }

            if (is_array($value)) {
                $sanitized[$key] = $this->redact($value);

                continue;
            }

            $sanitized[$key] = $value;
        }

        return $sanitized;
    }
}
