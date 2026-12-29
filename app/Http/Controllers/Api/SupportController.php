<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AudioTrack;
use App\Models\MediaItem;
use App\Models\SupportMessage;
use App\Models\SupportRequest;
use App\Models\VipPlan;
use App\Notifications\Support\SupportRequestAdminAlertNotification;
use App\Notifications\Support\SupportRequestUpdatedNotification;
use App\Services\AdminNotificationRecipients;
use App\Services\AuditLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SupportController extends Controller
{
    public function __construct(
        private readonly AuditLogService $auditLog,
    ) {}
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Destek Merkezi için lütfen giriş yapın.'], 401);
        }

        $query = SupportRequest::query()
            ->where('user_id', $user->id)
            ->select(['id', 'uuid', 'request_no', 'user_id', 'title', 'status', 'last_reply_at', 'closed_at', 'user_last_read_at', 'created_at', 'updated_at']);

        if ($request->filled('status') && $request->string('status')->toString() !== 'all') {
            $status = $request->string('status')->toString();
            if ($status === 'active') {
                $query->where('status', '!=', 'rejected');
            } else {
                $query->where('status', $status);
            }
        }

        if ($request->filled('search')) {
            $search = $request->string('search')->toString();
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                    ->orWhere('request_no', 'like', "%{$search}%");
            });
        }

        $paginator = $query
            ->orderByDesc('last_reply_at')
            ->orderByDesc('created_at')
            ->paginate(10);

        $requests = $paginator->getCollection();
        $totalUnread = 0;
        foreach ($requests as $item) {
            $unread = SupportMessage::where('support_request_id', $item->id)
                ->where('is_staff', true)
                ->where('is_internal', false)
                ->when($item->user_last_read_at, fn ($q, $dt) => $q->where('created_at', '>', $dt))
                ->count();
            $item->setAttribute('unread_count', $unread);
            $totalUnread += $unread;
        }

        return response()->json([
            'data' => $requests,
            'unread_total' => $totalUnread,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'total' => $paginator->total(),
                'per_page' => $paginator->perPage(),
            ],
        ]);
    }

    public function unreadCount(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['count' => 0]);
        }

        if ($user->role === 'admin') {
            if (! $user->isAdmin() || ! $user->hasPermission('support.view')) {
                return response()->json(['count' => 0]);
            }

            $rows = SupportRequest::where('status', '!=', 'rejected')
                ->get(['id', 'admin_last_read_at']);
            $total = 0;
            foreach ($rows as $row) {
                $total += SupportMessage::where('support_request_id', $row->id)
                    ->where('is_staff', false)
                    ->when($row->admin_last_read_at, fn ($q, $dt) => $q->where('created_at', '>', $dt))
                    ->count();
            }

            return response()->json(['count' => $total]);
        }

        $rows = SupportRequest::where('user_id', $user->id)
            ->get(['id', 'user_last_read_at']);
        $total = 0;
        foreach ($rows as $row) {
            $total += SupportMessage::where('support_request_id', $row->id)
                ->where('is_staff', true)
                ->where('is_internal', false)
                ->when($row->user_last_read_at, fn ($q, $dt) => $q->where('created_at', '>', $dt))
                ->count();
        }

        return response()->json(['count' => $total]);
    }

    public function trackContext(Request $request, int $trackId): JsonResponse
    {
        abort_unless($request->user(), 401, 'Lütfen giriş yapın.');

        return response()->json(['data' => $this->describeTrack($this->reportableTrack($trackId))]);
    }

    private function reportableTrack(int $id): AudioTrack
    {
        return AudioTrack::with('mediaItem')->whereKey($id)->where('probe_status', 'done')
            ->whereHas('mediaItem', fn ($query) => $query->where('status', 'published'))
            ->firstOrFail();
    }

    private function describeTrack(AudioTrack $track): array
    {
        return [
            'media_id' => $track->media_item_id,
            'media_title' => $track->mediaItem->title,
            'file_name' => $track->file_name,
            'episode' => $track->episode_code,
            'codec' => $track->codec,
            'fps' => $track->fps,
        ];
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Talep oluşturmak için lütfen giriş yapın.'], 401);
        }

        $validated = $request->validate([
            'title' => ['required', 'string', 'min:3', 'max:255'],
            'description' => ['required', 'string', 'min:5', 'max:3000'],
            'media_item_id' => ['nullable', 'integer', 'min:1'],
            'audio_track_id' => ['nullable', 'integer', 'min:1'],
            'audio_issue' => ['required_with:audio_track_id', 'in:sync,wrong_episode,file_error,other,general'],
            'vip_plan_id' => ['nullable', 'integer', 'min:1'],
            'vip_billing_cycle' => ['nullable', 'string', 'in:1,3,6,12,lifetime'],
            'vip_payment_type' => ['nullable', 'string', 'in:cash,installment'],
            'vip_installment_count' => ['nullable', 'integer', 'min:1', 'max:120'],
            'vip_installment_monthly_amount' => ['nullable', 'numeric', 'min:0'],
            'attachment' => ['nullable', 'file', 'max:2048', 'mimes:jpg,jpeg,png,webp,gif,pdf,txt,log,zip,rar,7z,srt,ass,sub'],
        ], [
            'attachment.max' => 'Ek dosya boyutu en fazla 2 MB olabilir.',
            'attachment.mimes' => 'Bu dosya türü desteklenmiyor.',
        ]);

        $track = isset($validated['audio_track_id']) ? $this->reportableTrack((int) $validated['audio_track_id']) : null;
        $mediaItem = ! $track && isset($validated['media_item_id'])
            ? MediaItem::whereKey((int) $validated['media_item_id'])->where('status', 'published')->firstOrFail()
            : null;
        $vipPlan = isset($validated['vip_plan_id'])
            ? VipPlan::whereKey((int) $validated['vip_plan_id'])
                ->where('slug', '!=', 'standart-uye')
                ->first()
            : null;
        $vipRequestContext = $vipPlan ? [
            'plan_id' => $vipPlan->id,
            'plan_name' => $vipPlan->name,
            'plan_slug' => $vipPlan->slug,
            'billing_cycle' => $validated['vip_billing_cycle'] ?? null,
            'payment_type' => $validated['vip_payment_type'] ?? 'cash',
            'installment_count' => isset($validated['vip_installment_count']) ? (int) $validated['vip_installment_count'] : null,
            'monthly_amount' => isset($validated['vip_installment_monthly_amount']) ? (float) $validated['vip_installment_monthly_amount'] : null,
        ] : null;
        $attachmentData = $this->storeAttachment($request);

        $now = now();
        $record = SupportRequest::create([
            'uuid' => (string) Str::uuid(),
            'request_no' => SupportRequest::generateRequestNo(),
            'user_id' => $user->id,
            'type' => ($track || $mediaItem) ? 'sync_issue' : 'guide_question',
            'audio_track_id' => $track?->id,
            'audio_track_context' => $track
                ? [...$this->describeTrack($track), 'issue' => $validated['audio_issue']]
                : ($mediaItem ? [
                    'media_id' => $mediaItem->id,
                    'media_title' => $mediaItem->title,
                    'issue' => 'general',
                ] : null),
            'vip_request_context' => $vipRequestContext,
            'priority' => 'normal',
            'title' => trim($validated['title']),
            'description' => trim($validated['description']),
            'status' => 'pending',
            'last_reply_at' => $now,
            'last_reply_by' => $user->id,
            'user_last_read_at' => $now,
        ]);

        SupportMessage::create(array_merge([
            'support_request_id' => $record->id,
            'user_id' => $user->id,
            'body' => trim($validated['description']),
            'is_staff' => false,
            'is_internal' => false,
        ], $attachmentData));

        $record->load('publicMessages.user:id,name,role,avatar_url');
        $record->setAttribute('unread_count', 0);

        $this->auditLog->log(
            actor: $user,
            action: 'user.support.created',
            module: 'support',
            targetType: SupportRequest::class,
            targetId: $record->id,
            newValues: [
                'uuid' => $record->uuid,
                'category' => $record->category,
                'title' => $record->title,
                'vip_request_context' => $record->vip_request_context,
            ],
            request: $request,
        );

        try {
            $admins = AdminNotificationRecipients::forPermission('support.view', (int) $user->id);
            if ($admins->isNotEmpty()) {
                Notification::send($admins, new SupportRequestAdminAlertNotification(
                    event: 'created',
                    requestUuid: $record->uuid,
                    requestNo: $record->request_no,
                    requestTitle: $record->title,
                    senderName: $user->name,
                    senderEmail: (string) $user->email,
                    status: $record->status,
                    excerpt: Str::limit(trim($validated['description']), 180),
                ));
            }
        } catch (\Throwable) {
            // Do not fail support request creation if mail queue dispatch fails.
        }

        return response()->json([
            'message' => 'Destek talebiniz oluşturuldu.',
            'data' => $record,
        ], 201);
    }

    public function show(Request $request, string $uuid): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Lütfen giriş yapın.'], 401);
        }

        $record = SupportRequest::query()
            ->with([
                'user:id,name,email,role,avatar_url',
                'publicMessages.user:id,name,role,avatar_url',
            ])
            ->where('uuid', $uuid)
            ->firstOrFail();

        $canViewAsAdmin = $user->isAdmin() && $user->hasPermission('support.view');
        if (! $canViewAsAdmin && (int) $record->user_id !== (int) $user->id) {
            return response()->json(['message' => 'Bu talebi görüntüleme yetkiniz yok.'], 403);
        }

        $this->ensureInitialMessage($record);

        if ((int) $record->user_id === (int) $user->id) {
            $record->update(['user_last_read_at' => now()]);
        }

        $record->load('publicMessages.user:id,name,role,avatar_url');
        $record->setAttribute('unread_count', 0);

        $this->auditLog->log(
            actor: $user,
            action: 'user.support.created',
            module: 'support',
            targetType: SupportRequest::class,
            targetId: $record->id,
            newValues: [
                'uuid' => $record->uuid,
                'category' => $record->category,
                'title' => $record->title,
                'vip_request_context' => $record->vip_request_context,
            ],
            request: $request,
        );

        try {
            $admins = AdminNotificationRecipients::forPermission('support.view', (int) $user->id);
            if ($admins->isNotEmpty()) {
                Notification::send($admins, new SupportRequestAdminAlertNotification(
                    event: 'created',
                    requestUuid: $record->uuid,
                    requestNo: $record->request_no,
                    requestTitle: $record->title,
                    senderName: $user->name,
                    senderEmail: (string) $user->email,
                    status: $record->status,
                    excerpt: Str::limit(trim($validated['description']), 180),
                ));
            }
        } catch (\Throwable) {
            // Do not fail support request creation if mail queue dispatch fails.
        }

        return response()->json(['data' => $record]);
    }

    public function reply(Request $request, string $uuid): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Lütfen giriş yapın.'], 401);
        }

        $record = SupportRequest::where('uuid', $uuid)->firstOrFail();
        $isAdmin = $user->isAdmin() && $user->hasPermission('support.reply');

        if (! $isAdmin && (int) $record->user_id !== (int) $user->id) {
            return response()->json(['message' => 'Bu talebe cevap yazma yetkiniz yok.'], 403);
        }

        if (! $isAdmin && $record->status === 'rejected') {
            return response()->json(['message' => 'Kapatılmış talebe yanıt gönderilemez.'], 422);
        }

        $validated = $request->validate([
            'body' => ['nullable', 'string', 'max:3000'],
            'attachment' => ['nullable', 'file', 'max:2048', 'mimes:jpg,jpeg,png,webp,gif,pdf,txt,log,zip,rar,7z,srt,ass,sub'],
        ], [
            'attachment.max' => 'Ek dosya boyutu en fazla 2 MB olabilir.',
            'attachment.mimes' => 'Bu dosya türü desteklenmiyor.',
        ]);

        $body = trim((string) ($validated['body'] ?? ''));
        if ($body === '' && ! $request->hasFile('attachment')) {
            return response()->json(['message' => 'Lütfen bir mesaj yazın veya dosya ekleyin.'], 422);
        }

        $this->ensureInitialMessage($record);

        $attachmentData = $this->storeAttachment($request);
        $now = now();
        $message = SupportMessage::create(array_merge([
            'support_request_id' => $record->id,
            'user_id' => $user->id,
            'body' => $body,
            'is_staff' => $isAdmin,
            'is_internal' => false,
        ], $attachmentData));

        $updates = [
            'last_reply_at' => $now,
            'last_reply_by' => $user->id,
        ];

        if ($isAdmin) {
            $updates['admin_last_read_at'] = $now;
            if ($record->status === 'pending') {
                $updates['status'] = 'in_progress';
            }
        } else {
            $updates['user_last_read_at'] = $now;
            if ($record->status === 'resolved') {
                $updates['status'] = 'pending';
                $updates['closed_at'] = null;
            }
        }

        $record->update($updates);
        $message->load('user:id,name,role,avatar_url');

        try {
            $excerpt = $body !== '' ? Str::limit($body, 180) : null;
            if ($isAdmin && (int) $record->user_id !== (int) $user->id) {
                $record->user?->notify(new SupportRequestUpdatedNotification(
                    event: 'replied',
                    requestUuid: $record->uuid,
                    requestTitle: $record->title,
                    status: $record->status,
                    replyExcerpt: $excerpt,
                ));
            } elseif (! $isAdmin) {
                $admins = AdminNotificationRecipients::forPermission('support.view', (int) $user->id);
                if ($admins->isNotEmpty()) {
                    Notification::send($admins, new SupportRequestAdminAlertNotification(
                        event: 'user_replied',
                        requestUuid: $record->uuid,
                        requestNo: $record->request_no,
                        requestTitle: $record->title,
                        senderName: $user->name,
                        senderEmail: (string) $user->email,
                        status: $record->status,
                        excerpt: $excerpt,
                    ));
                }
            }
        } catch (\Throwable) {
            // Do not fail support reply if mail queue dispatch fails.
        }

        return response()->json([
            'message' => 'Mesaj gönderildi.',
            'data' => $message,
            'request' => $record->fresh(),
        ], 201);
    }

    public function close(Request $request, string $uuid): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Lütfen giriş yapın.'], 401);
        }

        $record = SupportRequest::where('uuid', $uuid)->firstOrFail();
        $canCloseAsAdmin = $user->isAdmin() && $user->hasPermission('support.edit');
        if (! $canCloseAsAdmin && (int) $record->user_id !== (int) $user->id) {
            return response()->json(['message' => 'Bu talebi kapatma yetkiniz yok.'], 403);
        }

        $previousStatus = $record->status;
        $record->update([
            'status' => 'rejected',
            'closed_at' => now(),
        ]);

        $this->auditLog->log(
            actor: $user,
            action: $canCloseAsAdmin && (int) $record->user_id !== (int) $user->id
                ? 'admin.support.closed'
                : 'user.support.closed',
            module: 'support',
            targetType: SupportRequest::class,
            targetId: $record->id,
            oldValues: ['status' => $previousStatus],
            newValues: ['status' => 'rejected'],
            request: $request,
        );

        return response()->json([
            'message' => 'Destek talebi kapatıldı.',
            'data' => $record->fresh(),
        ]);
    }

    public function downloadAttachment(Request $request, int $messageId): StreamedResponse|JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Lütfen giriş yapın.'], 401);
        }

        $message = SupportMessage::with('supportRequest')->findOrFail($messageId);
        $parent = $message->supportRequest;

        $canViewAsAdmin = $user->isAdmin() && $user->hasPermission('support.view');

        if (! $parent || (! $canViewAsAdmin && (int) $parent->user_id !== (int) $user->id)) {
            return response()->json(['message' => 'Bu dosyayı indirme yetkiniz yok.'], 403);
        }

        if ($message->is_internal && ! $canViewAsAdmin) {
            return response()->json(['message' => 'Bu dosyayı indirme yetkiniz yok.'], 403);
        }

        if (! $message->attachment_path || ! Storage::disk('local')->exists($message->attachment_path)) {
            return response()->json(['message' => 'Ek dosya bulunamadı.'], 404);
        }

        $fileName = $message->attachment_name ?: basename($message->attachment_path);
        $mime = (string) ($message->attachment_mime ?? '');
        $isPreviewable = str_starts_with($mime, 'image/')
            || $mime === 'application/pdf'
            || str_starts_with($mime, 'text/');

        if ($request->boolean('inline') && $isPreviewable) {
            return Storage::disk('local')->response(
                $message->attachment_path,
                $fileName,
                [
                    'Content-Type' => $mime,
                    'X-Content-Type-Options' => 'nosniff',
                ]
            );
        }

        return Storage::disk('local')->download($message->attachment_path, $fileName);
    }

    public static function storeAttachment(Request $request): array
    {
        if (! $request->hasFile('attachment')) {
            return [];
        }

        $file = $request->file('attachment');
        $path = $file->store('support-attachments', 'local');

        return [
            'attachment_path' => $path,
            'attachment_name' => $file->getClientOriginalName(),
            'attachment_mime' => $file->getMimeType(),
            'attachment_size' => $file->getSize(),
        ];
    }

    private function ensureInitialMessage(SupportRequest $record): void
    {
        if (! $record->uuid || ! $record->request_no) {
            $record->update([
                'uuid' => $record->uuid ?: (string) Str::uuid(),
                'request_no' => $record->request_no ?: SupportRequest::generateRequestNo(),
            ]);
        }

        if ($record->description && ! SupportMessage::where('support_request_id', $record->id)->exists()) {
            SupportMessage::create([
                'support_request_id' => $record->id,
                'user_id' => $record->user_id,
                'body' => $record->description,
                'is_staff' => false,
                'is_internal' => false,
                'created_at' => $record->created_at,
                'updated_at' => $record->created_at,
            ]);
        }
    }
}
