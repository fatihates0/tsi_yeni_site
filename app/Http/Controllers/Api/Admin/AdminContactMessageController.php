<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\ContactMessage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AdminContactMessageController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $status = (string) $request->query('status', 'all');
        $search = trim((string) $request->query('search', ''));
        $perPage = min(max((int) $request->query('per_page', 20), 5), 100);

        $query = ContactMessage::query()
            ->with(['readByUser:id,name'])
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if (in_array($status, ContactMessage::ALLOWED_STATUSES, true)) {
            $query->where('status', $status);
        }

        if ($search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $query->where(function ($q) use ($like): void {
                $q->where('first_name', 'like', $like)
                    ->orWhere('last_name', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('phone', 'like', $like)
                    ->orWhere('message', 'like', $like);
            });
        }

        $paginator = $query->paginate($perPage);

        $counts = [
            'all' => ContactMessage::query()->count(),
            'unread' => ContactMessage::query()->where('status', ContactMessage::STATUS_UNREAD)->count(),
            'read' => ContactMessage::query()->where('status', ContactMessage::STATUS_READ)->count(),
            'archived' => ContactMessage::query()->where('status', ContactMessage::STATUS_ARCHIVED)->count(),
        ];

        return response()->json([
            'data' => $paginator->items(),
            'counts' => $counts,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function unreadCount(): JsonResponse
    {
        return response()->json([
            'count' => ContactMessage::query()
                ->where('status', ContactMessage::STATUS_UNREAD)
                ->count(),
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $contact = ContactMessage::with(['readByUser:id,name'])->findOrFail($id);

        if ($contact->status === ContactMessage::STATUS_UNREAD) {
            $contact->status = ContactMessage::STATUS_READ;
            $contact->read_at = now();
            $contact->read_by = $request->user()?->id;
            $contact->save();
            $contact->load('readByUser:id,name');
        }

        return response()->json([
            'data' => $contact,
        ]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $contact = ContactMessage::findOrFail($id);

        $validated = $request->validate([
            'status' => ['sometimes', 'string', Rule::in(ContactMessage::ALLOWED_STATUSES)],
            'admin_note' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        if (array_key_exists('status', $validated)) {
            $contact->status = $validated['status'];
            if ($validated['status'] === ContactMessage::STATUS_UNREAD) {
                $contact->read_at = null;
                $contact->read_by = null;
            } elseif ($contact->read_at === null) {
                $contact->read_at = now();
                $contact->read_by = $request->user()?->id;
            }
        }

        if (array_key_exists('admin_note', $validated)) {
            $note = is_string($validated['admin_note']) ? trim($validated['admin_note']) : '';
            $contact->admin_note = $note !== '' ? $note : null;
        }

        $contact->save();
        $contact->load('readByUser:id,name');

        return response()->json([
            'message' => 'İletişim mesajı güncellendi.',
            'data' => $contact,
        ]);
    }

    public function destroy(int $id): JsonResponse
    {
        $contact = ContactMessage::findOrFail($id);
        $contact->delete();

        return response()->json([
            'message' => 'İletişim mesajı silindi.',
        ]);
    }
}
