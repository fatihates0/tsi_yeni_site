<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\AuditLogService;
use Illuminate\Console\Command;

class ResetUserTwoFactorCommand extends Command
{
    protected $signature = 'users:reset-2fa
                            {user? : Kullanıcı ID, e-posta adresi veya kullanıcı adı}';

    protected $description = 'Belirtilen kullanıcının iki faktörlü doğrulama (2FA) ayarını sıfırlar/iptal eder.';

    public function handle(AuditLogService $auditLog): int
    {
        $identifier = trim((string) ($this->argument('user') ?? ''));

        if ($identifier === '') {
            $identifier = trim((string) $this->ask('2FA sıfırlanacak kullanıcının ID, e-posta veya kullanıcı adını girin'));
        }

        if ($identifier === '') {
            $this->error('Lütfen geçerli bir kullanıcı ID, e-posta veya kullanıcı adı belirtin.');

            return self::FAILURE;
        }

        $user = $this->findUser($identifier);

        if (! $user) {
            $this->error("Kullanıcı bulunamadı: {$identifier}");

            return self::FAILURE;
        }

        if (! $user->hasTwoFactorEnabled() && ! filled($user->two_factor_secret) && ! filled($user->two_factor_method)) {
            $this->warn("{$user->name} ({$user->email}) kullanıcısında aktif bir 2FA kurulumu zaten bulunmuyor.");

            return self::SUCCESS;
        }

        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_method' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_last_used_slice' => null,
            'two_factor_email_code' => null,
            'two_factor_email_expires_at' => null,
            'two_factor_email_sent_at' => null,
        ])->save();

        $auditLog->log(
            actor: null,
            action: 'cli.user.two_factor_reset',
            module: 'users',
            targetType: User::class,
            targetId: $user->id,
            metadata: ['identifier' => $identifier],
        );

        $this->info("{$user->name} (#{$user->id} - {$user->email}) kullanıcısının 2FA koruması iptal edildi. Kullanıcı isterse profilinden yeniden aktifleştirebilir.");

        return self::SUCCESS;
    }

    private function findUser(string $identifier): ?User
    {
        if (ctype_digit($identifier)) {
            return User::find((int) $identifier);
        }

        $lower = mb_strtolower($identifier);

        if (str_contains($identifier, '@')) {
            return User::whereRaw('LOWER(email) = ?', [$lower])->first();
        }

        return User::whereRaw('LOWER(name) = ?', [$lower])->first();
    }
}
