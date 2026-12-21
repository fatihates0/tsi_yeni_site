<?php

namespace App\Console\Commands;

use App\Services\Invitation\InvitationService;
use Illuminate\Console\Command;

class ExpireInvitationsCommand extends Command
{
    protected $signature = 'invitations:expire {--chunk=100}';

    protected $description = 'Süresi dolan davetiyeleri sonlandırır ve ayarlara göre kullanılmamış rezerve hakları çözer.';

    public function handle(InvitationService $invitationService): int
    {
        $chunk = max(10, (int) $this->option('chunk'));
        $count = $invitationService->expireDueInvitations($chunk);
        $this->info("Süresi dolan {$count} davetiye işlendi.");

        return self::SUCCESS;
    }
}
