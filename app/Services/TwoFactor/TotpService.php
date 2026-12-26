<?php

namespace App\Services\TwoFactor;

use App\Models\User;

class TotpService
{
    private const string BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    private const string RECOVERY_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public const int PERIOD_SECONDS = 30;

    public const int DIGITS = 6;

    public function generateSecret(int $bytes = 20): string
    {
        $random = random_bytes($bytes);

        return $this->base32Encode($random);
    }

    public function formatSecretForDisplay(string $secret): string
    {
        $clean = strtoupper(preg_replace('/[^A-Z2-7]/i', '', $secret) ?? '');

        return trim(chunk_split($clean, 4, ' '));
    }

    public function getOtpAuthUri(string $issuer, string $accountName, string $secret): string
    {
        $encodedIssuer = rawurlencode($issuer);
        $encodedAccount = rawurlencode($accountName);
        $label = $encodedIssuer.':'.$encodedAccount;

        $query = http_build_query([
            'secret' => strtoupper($secret),
            'issuer' => $issuer,
            'algorithm' => 'SHA1',
            'digits' => self::DIGITS,
            'period' => self::PERIOD_SECONDS,
        ], '', '&', PHP_QUERY_RFC3986);

        return 'otpauth://totp/'.$label.'?'.$query;
    }

    /**
     * Verify a 6-digit TOTP code with drift tolerance and replay protection.
     *
     * @return int|null The matched 30-second time slice, or null if invalid / replayed.
     */
    public function verifyCode(
        string $secret,
        string $code,
        ?int $lastUsedSlice = null,
        int $window = 1,
        ?int $timestamp = null,
    ): ?int {
        $normalized = preg_replace('/[\s\-]+/', '', trim($code)) ?? '';
        if (preg_match('/^\d{6}$/', $normalized) !== 1) {
            return null;
        }

        $binarySecret = $this->base32Decode($secret);
        if ($binarySecret === '') {
            return null;
        }

        $currentSlice = intdiv($timestamp ?? time(), self::PERIOD_SECONDS);

        for ($offset = -$window; $offset <= $window; $offset++) {
            $slice = $currentSlice + $offset;
            if ($slice < 0) {
                continue;
            }

            if ($lastUsedSlice !== null && $slice <= $lastUsedSlice) {
                continue;
            }

            $expected = $this->hotp($binarySecret, $slice);
            if (hash_equals($expected, $normalized)) {
                return $slice;
            }
        }

        return null;
    }

    public function codeAt(string $secret, int $timestamp): string
    {
        $binarySecret = $this->base32Decode($secret);
        $slice = intdiv($timestamp, self::PERIOD_SECONDS);

        return $this->hotp($binarySecret, $slice);
    }

    /**
     * @return list<string>
     */
    public function generateRecoveryCodes(int $count = 8): array
    {
        $codes = [];
        $alphabetLen = strlen(self::RECOVERY_ALPHABET);

        for ($i = 0; $i < $count; $i++) {
            $part1 = '';
            $part2 = '';
            for ($j = 0; $j < 5; $j++) {
                $part1 .= self::RECOVERY_ALPHABET[random_int(0, $alphabetLen - 1)];
                $part2 .= self::RECOVERY_ALPHABET[random_int(0, $alphabetLen - 1)];
            }
            $codes[] = $part1.'-'.$part2;
        }

        return $codes;
    }

    public function verifyAndConsumeRecoveryCode(User $user, string $inputCode): bool
    {
        $normalizedInput = strtoupper(preg_replace('/[\s\-]+/', '', trim($inputCode)) ?? '');
        if ($normalizedInput === '') {
            return false;
        }

        $stored = is_array($user->two_factor_recovery_codes) ? $user->two_factor_recovery_codes : [];
        if ($stored === []) {
            return false;
        }

        $matchedIndex = null;
        foreach ($stored as $index => $candidate) {
            if (! is_string($candidate)) {
                continue;
            }

            $normalizedCandidate = strtoupper(preg_replace('/[\s\-]+/', '', $candidate) ?? '');
            if ($normalizedCandidate !== '' && hash_equals($normalizedCandidate, $normalizedInput)) {
                $matchedIndex = $index;

                break;
            }
        }

        if ($matchedIndex === null) {
            return false;
        }

        unset($stored[$matchedIndex]);
        $user->forceFill([
            'two_factor_recovery_codes' => array_values($stored),
        ])->save();

        return true;
    }

    private function hotp(string $binarySecret, int $counter): string
    {
        $high = intdiv($counter, 0x100000000);
        $low = $counter & 0xFFFFFFFF;
        $counterBytes = pack('N2', $high, $low);

        $hash = hash_hmac('sha1', $counterBytes, $binarySecret, true);
        $offset = ord($hash[19]) & 0x0F;

        $binary = ((ord($hash[$offset]) & 0x7F) << 24)
            | ((ord($hash[$offset + 1]) & 0xFF) << 16)
            | ((ord($hash[$offset + 2]) & 0xFF) << 8)
            | (ord($hash[$offset + 3]) & 0xFF);

        $otp = $binary % (10 ** self::DIGITS);

        return str_pad((string) $otp, self::DIGITS, '0', STR_PAD_LEFT);
    }

    public function base32Encode(string $data): string
    {
        if ($data === '') {
            return '';
        }

        $binary = '';
        $len = strlen($data);
        for ($i = 0; $i < $len; $i++) {
            $binary .= str_pad(decbin(ord($data[$i])), 8, '0', STR_PAD_LEFT);
        }

        $encoded = '';
        $chunks = str_split($binary, 5);
        foreach ($chunks as $chunk) {
            if (strlen($chunk) < 5) {
                $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
            }
            $encoded .= self::BASE32_ALPHABET[bindec($chunk)];
        }

        return $encoded;
    }

    public function base32Decode(string $encoded): string
    {
        $clean = strtoupper(preg_replace('/[^A-Z2-7]/i', '', $encoded) ?? '');
        if ($clean === '') {
            return '';
        }

        $binary = '';
        $len = strlen($clean);
        for ($i = 0; $i < $len; $i++) {
            $pos = strpos(self::BASE32_ALPHABET, $clean[$i]);
            if ($pos === false) {
                return '';
            }
            $binary .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
        }

        $output = '';
        $bytes = str_split($binary, 8);
        foreach ($bytes as $byte) {
            if (strlen($byte) === 8) {
                $output .= chr((int) bindec($byte));
            }
        }

        return $output;
    }
}
