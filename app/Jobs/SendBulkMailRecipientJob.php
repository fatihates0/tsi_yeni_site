<?php

namespace App\Jobs;

use App\Mail\BulkAnnouncementMail;
use App\Models\BulkMailCampaign;
use App\Models\BulkMailRecipient;
use App\Notifications\BulkAnnouncementNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

class SendBulkMailRecipientJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @var list<int>
     */
    public array $backoff = [60, 300, 900];

    public function __construct(public int $recipientId)
    {
        $this->onQueue('mail_gonderimi');
    }

    public function handle(): void
    {
        $recipient = BulkMailRecipient::query()
            ->with(['campaign', 'user'])
            ->find($this->recipientId);

        if (! $recipient || ! $recipient->campaign) {
            return;
        }

        if (in_array($recipient->status, [BulkMailRecipient::STATUS_SENT, BulkMailRecipient::STATUS_SKIPPED], true)) {
            return;
        }

        $campaign = $recipient->campaign;

        if ($campaign->status === BulkMailCampaign::STATUS_CANCELLED) {
            DB::transaction(function () use ($recipient, $campaign): void {
                $locked = BulkMailRecipient::query()->whereKey($recipient->id)->lockForUpdate()->first();
                if (! $locked || $locked->status !== BulkMailRecipient::STATUS_PENDING) {
                    return;
                }

                $locked->update(['status' => BulkMailRecipient::STATUS_SKIPPED]);
                $this->syncCampaignProgress($campaign->id);
            });

            return;
        }

        if ($campaign->status === BulkMailCampaign::STATUS_QUEUED) {
            BulkMailCampaign::query()
                ->whereKey($campaign->id)
                ->where('status', BulkMailCampaign::STATUS_QUEUED)
                ->update([
                    'status' => BulkMailCampaign::STATUS_PROCESSING,
                    'started_at' => $campaign->started_at ?? now(),
                ]);
        }

        $recipient->increment('attempts');

        $recipientName = is_string($recipient->name) && trim($recipient->name) !== ''
            ? trim($recipient->name)
            : 'Değerli Üyemiz';

        $channel = $campaign->channel ?? BulkMailCampaign::CHANNEL_MAIL;

        if (in_array($channel, [BulkMailCampaign::CHANNEL_NOTIFICATION, BulkMailCampaign::CHANNEL_BOTH], true) && $recipient->user) {
            $recipient->user->notifyNow(new BulkAnnouncementNotification($campaign));
        }

        if (in_array($channel, [BulkMailCampaign::CHANNEL_MAIL, BulkMailCampaign::CHANNEL_BOTH], true)) {
            Mail::to($recipient->email, $recipientName)->send(
                new BulkAnnouncementMail($campaign, $recipientName)
            );
        }

        DB::transaction(function () use ($recipient, $campaign): void {
            $locked = BulkMailRecipient::query()->whereKey($recipient->id)->lockForUpdate()->first();
            if (! $locked || $locked->status === BulkMailRecipient::STATUS_SENT) {
                return;
            }

            $locked->update([
                'status' => BulkMailRecipient::STATUS_SENT,
                'error_message' => null,
                'sent_at' => now(),
                'failed_at' => null,
            ]);

            $this->syncCampaignProgress($campaign->id);
        });
    }

    public function failed(Throwable $exception): void
    {
        $recipient = BulkMailRecipient::query()->find($this->recipientId);
        if (! $recipient) {
            return;
        }

        DB::transaction(function () use ($recipient, $exception): void {
            $locked = BulkMailRecipient::query()->whereKey($recipient->id)->lockForUpdate()->first();
            if (! $locked || $locked->status === BulkMailRecipient::STATUS_SENT) {
                return;
            }

            $locked->update([
                'status' => BulkMailRecipient::STATUS_FAILED,
                'error_message' => Str::limit($exception->getMessage(), 500),
                'failed_at' => now(),
            ]);

            $this->syncCampaignProgress($locked->campaign_id);
        });
    }

    private function syncCampaignProgress(int $campaignId): void
    {
        $campaign = BulkMailCampaign::query()->whereKey($campaignId)->lockForUpdate()->first();
        if (! $campaign) {
            return;
        }

        $counts = BulkMailRecipient::query()
            ->where('campaign_id', $campaignId)
            ->selectRaw("
                SUM(CASE WHEN status = 'sent' THEN 1 ELSE 0 END) as sent_total,
                SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed_total,
                SUM(CASE WHEN status = 'skipped' THEN 1 ELSE 0 END) as skipped_total,
                SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending_total
            ")
            ->first();

        $sent = (int) ($counts->sent_total ?? 0);
        $failed = (int) ($counts->failed_total ?? 0);
        $skipped = (int) ($counts->skipped_total ?? 0);
        $pending = (int) ($counts->pending_total ?? 0);

        $updates = [
            'sent_count' => $sent,
            'failed_count' => $failed,
            'skipped_count' => $skipped,
        ];

        if ($campaign->status !== BulkMailCampaign::STATUS_CANCELLED && $pending === 0) {
            $updates['status'] = ($sent === 0 && $failed > 0)
                ? BulkMailCampaign::STATUS_FAILED
                : BulkMailCampaign::STATUS_COMPLETED;
            $updates['completed_at'] = now();
        }

        $campaign->update($updates);
    }
}
