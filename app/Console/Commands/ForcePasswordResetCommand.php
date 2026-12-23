<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class ForcePasswordResetCommand extends Command
{
    protected $signature = 'users:force-password-reset
                            {--include-admins : Admin hesaplarını da zorunlu şifre sıfırlamaya dahil et}';

    protected $description = 'Tüm üyeler için bir sonraki girişte zorunlu e-posta ile şifre sıfırlamayı aktif eder.';

    public function handle(): int
    {
        $includeAdmins = (bool) $this->option('include-admins');

        $query = User::query()->where('must_reset_password', false);

        if (! $includeAdmins) {
            $query->where('role', '!=', 'admin')
                ->where('is_super_admin', false);
        }

        $affected = $query->update([
            'must_reset_password' => true,
            'remember_token' => null,
        ]);

        $scopeLabel = $includeAdmins ? 'tüm hesaplar (adminler dahil)' : 'üyeler (adminler hariç)';
        $this->info("{$affected} kullanıcı ({$scopeLabel}) için zorunlu şifre sıfırlama aktif edildi.");

        return self::SUCCESS;
    }
}
