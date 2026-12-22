<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Models\VipInstallment;
use App\Notifications\Vip\VipInstallmentNotification;
use App\Notifications\Vip\VipMembershipNotification;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class SendVipRemindersCommand extends Command
{
    protected $signature = 'vip:send-reminders';

    protected $description = 'Süresi yaklaşan VIP üyelikler ve vadesi yaklaşan/geciken taksitler için mail hatırlatmaları kuyruğa alır.';

    public function handle(): int
    {
        $vipSent = $this->sendVipExpiringReminders();
        $installmentSent = $this->sendInstallmentReminders();

        $this->info("VIP hatırlatma mailleri kuyruğa eklendi. VIP: {$vipSent}, Taksit: {$installmentSent}");

        return self::SUCCESS;
    }

    private function sendVipExpiringReminders(): int
    {
        $sent = 0;

        foreach ([3, 1] as $days) {
            $windowStart = now()->addDays($days)->startOfDay();
            $windowEnd = now()->addDays($days)->endOfDay();

            $users = User::with('vipPlanRef:id,name')
                ->where('vip_status', 'active')
                ->whereNotNull('vip_expires_at')
                ->whereNotNull('email')
                ->whereBetween('vip_expires_at', [$windowStart, $windowEnd])
                ->get();

            foreach ($users as $user) {
                $cacheKey = "mail:vip_expiring:{$user->id}:{$days}:{$user->vip_expires_at?->format('Ymd')}";
                if (! Cache::add($cacheKey, true, now()->addDays(7))) {
                    continue;
                }

                $user->notify(new VipMembershipNotification(
                    event: 'expiring_soon',
                    planName: $user->vipPlanRef?->name ?? $user->vip_plan,
                    expiresAtFormatted: $user->vip_expires_at?->format('d.m.Y H:i'),
                    daysRemaining: $days,
                ));
                $sent++;
            }
        }

        return $sent;
    }

    private function sendInstallmentReminders(): int
    {
        $sent = 0;

        $dueSoonStart = now()->addDays(3)->startOfDay();
        $dueSoonEnd = now()->addDays(3)->endOfDay();

        $dueSoon = VipInstallment::with(['user', 'vipPlan:id,name'])
            ->where('status', 'pending')
            ->whereBetween('due_date', [$dueSoonStart, $dueSoonEnd])
            ->get();

        foreach ($dueSoon as $installment) {
            $user = $installment->user;
            if (! $user || empty($user->email)) {
                continue;
            }

            $cacheKey = "mail:vip_installment_due_soon:{$installment->id}:{$installment->due_date?->format('Ymd')}";
            if (! Cache::add($cacheKey, true, now()->addDays(7))) {
                continue;
            }

            $user->notify(new VipInstallmentNotification(
                event: 'due_soon',
                installmentNumber: (int) $installment->installment_number,
                amount: $installment->amount,
                currency: $installment->currency ?: 'TRY',
                dueDateFormatted: $installment->due_date?->format('d.m.Y'),
                remainingCount: (int) $user->vip_installment_remaining,
                planName: $installment->vipPlan?->name ?? $user->vip_plan,
            ));
            $sent++;
        }

        $overdueYesterday = now()->subDay()->toDateString();

        $overdue = VipInstallment::with(['user', 'vipPlan:id,name'])
            ->where('status', 'pending')
            ->whereDate('due_date', $overdueYesterday)
            ->get();

        foreach ($overdue as $installment) {
            $user = $installment->user;
            if (! $user || empty($user->email)) {
                continue;
            }

            $cacheKey = "mail:vip_installment_overdue:{$installment->id}:{$overdueYesterday}";
            if (! Cache::add($cacheKey, true, now()->addDays(14))) {
                continue;
            }

            $user->notify(new VipInstallmentNotification(
                event: 'overdue',
                installmentNumber: (int) $installment->installment_number,
                amount: $installment->amount,
                currency: $installment->currency ?: 'TRY',
                dueDateFormatted: $installment->due_date?->format('d.m.Y'),
                remainingCount: (int) $user->vip_installment_remaining,
                planName: $installment->vipPlan?->name ?? $user->vip_plan,
            ));
            $sent++;
        }

        return $sent;
    }
}
