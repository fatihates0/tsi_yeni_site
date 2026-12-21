<?php

namespace App\Console\Commands;

use App\Services\Invitation\InvitationVipService;
use Illuminate\Console\Command;

class ProcessInvitationPeriodicGrantsCommand extends Command
{
    protected $signature = 'invitations:process-periodic-grants';

    protected $description = 'VIP paketleri ve kullanıcı grupları için dönemsel davetiye haklarını idempotent şekilde dağıtır.';

    public function handle(InvitationVipService $vipService): int
    {
        $count = $vipService->processPeriodicGrants();
        $this->info("{$count} kullanıcıya dönemsel davetiye hakkı tanımlandı.");

        return self::SUCCESS;
    }
}
