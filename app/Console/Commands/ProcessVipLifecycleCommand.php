<?php

namespace App\Console\Commands;

use App\Services\VipAccessService;
use Illuminate\Console\Command;

class ProcessVipLifecycleCommand extends Command
{
    protected $signature = 'vip:process-lifecycle';

    protected $description = 'Süresi dolan VIP üyelikleri otomatik sonlandırır ve geçmişe kaydeder.';

    public function handle(VipAccessService $vip): int
    {
        $expired = $vip->expireDueSubscriptions();
        $rolledOver = $vip->processRollovers();
        $this->info("VIP yaşam döngüsü tamamlandı. Süresi dolan üyelik: {$expired}, devredilen kota: {$rolledOver}");

        return self::SUCCESS;
    }
}
