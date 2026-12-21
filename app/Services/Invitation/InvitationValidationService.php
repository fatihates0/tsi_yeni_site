<?php

namespace App\Services\Invitation;

use App\Models\Invitation;
use App\Models\InvitationSetting;

class InvitationValidationService
{
    public function __construct(
        private readonly InvitationSettingsService $settingsService,
    ) {}

    public function normalizeCode(string $rawCode): string
    {
        return strtoupper(trim($rawCode));
    }

    public function isValidFormat(string $normalizedCode): bool
    {
        return preg_match('/^TSI-[A-F0-9]{32}$/', $normalizedCode) === 1;
    }

    public function hashCode(string $normalizedCode): string
    {
        return hash('sha256', $normalizedCode);
    }

    public function maskCode(string $normalizedCode): string
    {
        if (strlen($normalizedCode) < 12) {
            return 'TSI-••••';
        }

        return substr($normalizedCode, 0, 8).'••••'.substr($normalizedCode, -4);
    }

    /**
     * Validate registration mode and optional/required invitation code.
     *
     * @return array{
     *     valid: bool,
     *     mode: string,
     *     invitation: ?Invitation,
     *     message: ?string,
     *     error_code: ?string
     * }
     */
    public function validateForRegistration(?string $rawCode, ?string $email = null): array
    {
        $settings = $this->settingsService->get();
        $mode = $settings->registration_mode;

        if ($mode === InvitationSetting::MODE_CLOSED) {
            return [
                'valid' => false,
                'mode' => $mode,
                'invitation' => null,
                'message' => 'Yeni üye kayıtları şu anda kapalıdır.',
                'error_code' => 'registration_closed',
            ];
        }

        $trimmed = $rawCode !== null ? trim($rawCode) : '';

        if ($trimmed === '') {
            if ($mode === InvitationSetting::MODE_INVITE_ONLY) {
                return [
                    'valid' => false,
                    'mode' => $mode,
                    'invitation' => null,
                    'message' => 'Kayıt olabilmek için geçerli bir TSI davetiye kodu gereklidir.',
                    'error_code' => 'invite_required',
                ];
            }

            return [
                'valid' => true,
                'mode' => $mode,
                'invitation' => null,
                'message' => null,
                'error_code' => null,
            ];
        }

        $normalized = $this->normalizeCode($trimmed);
        if (! $this->isValidFormat($normalized)) {
            return [
                'valid' => false,
                'mode' => $mode,
                'invitation' => null,
                'message' => 'Davetiye kodu biçimi geçersiz. Kod TSI- ile başlamalıdır.',
                'error_code' => 'invalid_format',
            ];
        }

        $invitation = Invitation::query()
            ->where('code_hash', $this->hashCode($normalized))
            ->first();

        if ($invitation === null) {
            return [
                'valid' => false,
                'mode' => $mode,
                'invitation' => null,
                'message' => 'Davetiye kodu geçersiz veya kullanılamaz.',
                'error_code' => 'invalid_code',
            ];
        }

        $eligibilityError = $this->checkInvitationEligibility($invitation, $email);
        if ($eligibilityError !== null) {
            return [
                'valid' => false,
                'mode' => $mode,
                'invitation' => null,
                'message' => $eligibilityError['message'],
                'error_code' => $eligibilityError['error_code'],
            ];
        }

        return [
            'valid' => true,
            'mode' => $mode,
            'invitation' => $invitation,
            'message' => null,
            'error_code' => null,
        ];
    }

    /**
     * @return ?array{message: string, error_code: string}
     */
    public function checkInvitationEligibility(Invitation $invitation, ?string $email = null): ?array
    {
        if (in_array($invitation->status, [Invitation::STATUS_REVOKED, Invitation::STATUS_BLOCKED], true)) {
            return [
                'message' => 'Bu davetiye kodu iptal edilmiş veya engellenmiştir.',
                'error_code' => 'invitation_revoked',
            ];
        }

        if ($invitation->status === Invitation::STATUS_EXPIRED || $invitation->isExpired()) {
            return [
                'message' => 'Bu davetiye kodunun geçerlilik süresi dolmuştur.',
                'error_code' => 'invitation_expired',
            ];
        }

        if ($invitation->status === Invitation::STATUS_USED || $invitation->used_count >= $invitation->max_uses) {
            return [
                'message' => 'Bu davetiye kodunun kullanım kapasitesi dolmuştur.',
                'error_code' => 'invitation_exhausted',
            ];
        }

        if (! in_array($invitation->status, [Invitation::STATUS_ACTIVE, Invitation::STATUS_PARTIALLY_USED], true)) {
            return [
                'message' => 'Bu davetiye kodu şu anda kullanılamaz.',
                'error_code' => 'invitation_unavailable',
            ];
        }

        if ($invitation->email_constraint !== null && $email !== null) {
            $normalizedEmail = strtolower(trim($email));
            if ($normalizedEmail !== '' && strtolower(trim($invitation->email_constraint)) !== $normalizedEmail) {
                return [
                    'message' => 'Bu davetiye kodu yalnızca belirli bir e-posta adresi için tanımlanmıştır.',
                    'error_code' => 'email_mismatch',
                ];
            }
        }

        return null;
    }
}
