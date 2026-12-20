<?php

namespace App\Services;

use App\Models\AdminAuditLog;
use App\Models\User;
use Illuminate\Http\Request;

class AuditLogService
{
    /**
     * Keys whose values must be redacted before persisting audit payloads.
     *
     * @var list<string>
     */
    private const SENSITIVE_KEYS = [
        'password',
        'password_confirmation',
        'current_password',
        'secret',
        'client_secret',
        'token',
        'access_token',
        'refresh_token',
        'remember_token',
        'api_key',
        'private_key',
        'key',
    ];

    /**
     * Record an immutable admin audit log entry.
     *
     * @param  array<string, mixed>|null  $oldValues
     * @param  array<string, mixed>|null  $newValues
     * @param  array<string, mixed>|null  $metadata
     */
    public function log(
        ?User $actor,
        string $action,
        string $module,
        ?string $targetType = null,
        int|string|null $targetId = null,
        ?array $oldValues = null,
        ?array $newValues = null,
        ?array $metadata = null,
        ?Request $request = null,
    ): ?AdminAuditLog {
        $resolvedRequest = $request ?? (app()->bound('request') ? request() : null);

        try {
            return AdminAuditLog::create([
                'actor_id' => $actor?->id,
                'actor_name' => $actor?->name ?? 'System',
                'action' => $action,
                'module' => $module,
                'target_type' => $targetType,
                'target_id' => $targetId !== null ? (string) $targetId : null,
                'old_values' => $oldValues !== null ? $this->redact($oldValues) : null,
                'new_values' => $newValues !== null ? $this->redact($newValues) : null,
                'ip_address' => $resolvedRequest?->ip(),
                'user_agent' => $resolvedRequest?->userAgent(),
                'metadata' => $metadata !== null ? $this->redact($metadata) : null,
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * Recursively redact sensitive keys from an array payload.
     *
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    public function redact(array $data): array
    {
        $sanitized = [];

        foreach ($data as $key => $value) {
            if (is_string($key) && $this->isSensitiveKey($key)) {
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

    private function isSensitiveKey(string $key): bool
    {
        $normalized = strtolower($key);

        foreach (self::SENSITIVE_KEYS as $sensitive) {
            if ($normalized === $sensitive || str_ends_with($normalized, '_'.$sensitive)) {
                return true;
            }
        }

        return false;
    }
}
