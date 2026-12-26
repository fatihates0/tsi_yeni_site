<?php

namespace App\Services\TwoFactor;

use App\Models\User;
use App\Notifications\Auth\TwoFactorCodeNotification;

class EmailTwoFactorService
{
    public const int TTL_MINUTES = 10;

    public const int RESEND_COOLDOWN_SECONDS = 60;

    public function secondsUntilResend(User $user): int
    {
        if ($user->two_factor_email_sent_at === null) {
            return 0;
        }

        $nextAllowedAt = $user->two_factor_email_sent_at->copy()->addSeconds(self::RESEND_COOLDOWN_SECONDS);
        if ($nextAllowedAt->isFuture()) {
            return max(1, (int) now()->diffInSeconds($nextAllowedAt, false));
        }

        return 0;
    }

    public function issueAndSend(User $user, string $purpose = 'login'): string
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        $user->forceFill([
            'two_factor_email_code' => hash('sha256', $code),
            'two_factor_email_expires_at' => now()->addMinutes(self::TTL_MINUTES),
            'two_factor_email_sent_at' => now(),
        ])->save();

        $user->notify(new TwoFactorCodeNotification($code, $purpose));

        return $code;
    }

    public function verifyAndConsume(User $user, string $inputCode): bool
    {
        $normalized = preg_replace('/[\s\-]+/', '', trim($inputCode)) ?? '';
        if (preg_match('/^\d{6}$/', $normalized) !== 1) {
            return false;
        }

        if (! filled($user->two_factor_email_code) || $user->two_factor_email_expires_at === null) {
            return false;
        }

        if ($user->two_factor_email_expires_at->isPast()) {
            return false;
        }

        if (! hash_equals((string) $user->two_factor_email_code, hash('sha256', $normalized))) {
            return false;
        }

        $user->forceFill([
            'two_factor_email_code' => null,
            'two_factor_email_expires_at' => null,
        ])->save();

        return true;
    }

    public function clearPendingCode(User $user): void
    {
        $user->forceFill([
            'two_factor_email_code' => null,
            'two_factor_email_expires_at' => null,
            'two_factor_email_sent_at' => null,
        ])->save();
    }
}
