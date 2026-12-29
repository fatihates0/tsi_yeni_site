<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ContactMessage;
use App\Notifications\Contact\ContactMessageReceivedNotification;
use App\Services\AdminNotificationRecipients;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;

class ContactMessageController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'first_name' => ['required', 'string', 'min:2', 'max:100'],
            'last_name' => ['nullable', 'string', 'max:100'],
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['required', 'email:rfc', 'max:150'],
            'message' => ['required', 'string', 'min:5', 'max:5000'],
        ], [
            'first_name.required' => 'İsim alanı zorunludur.',
            'first_name.min' => 'İsim en az 2 karakter olmalıdır.',
            'email.required' => 'E-posta adresi zorunludur.',
            'email.email' => 'Geçerli bir e-posta adresi giriniz.',
            'message.required' => 'Mesaj alanı zorunludur.',
            'message.min' => 'Mesaj en az 5 karakter olmalıdır.',
        ]);

        $contact = ContactMessage::create([
            'first_name' => trim($validated['first_name']),
            'last_name' => isset($validated['last_name']) && trim($validated['last_name']) !== ''
                ? trim($validated['last_name'])
                : null,
            'phone' => isset($validated['phone']) && trim($validated['phone']) !== ''
                ? trim($validated['phone'])
                : null,
            'email' => mb_strtolower(trim($validated['email'])),
            'message' => trim($validated['message']),
            'status' => ContactMessage::STATUS_UNREAD,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent() ? mb_substr($request->userAgent(), 0, 500) : null,
        ]);

        try {
            $admins = AdminNotificationRecipients::forPermission('contact_messages.view');
            if ($admins->isNotEmpty()) {
                $fullName = trim($contact->first_name.' '.($contact->last_name ?? ''));
                Notification::send($admins, new ContactMessageReceivedNotification(
                    contactId: (int) $contact->id,
                    senderName: $fullName,
                    senderEmail: $contact->email,
                    senderPhone: $contact->phone,
                    messageBody: $contact->message,
                    ipAddress: $contact->ip_address,
                ));
            }
        } catch (\Throwable) {
            // Do not fail contact submission if mail queue dispatch fails.
        }

        return response()->json([
            'message' => 'Mesajınız başarıyla iletildi. En kısa sürede dönüş yapılacaktır.',
            'data' => [
                'id' => $contact->id,
            ],
        ], 201);
    }
}
