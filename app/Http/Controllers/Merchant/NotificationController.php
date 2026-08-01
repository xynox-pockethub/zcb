<?php
// app/Http/Controllers/Merchant/NotificationController.php

namespace App\Http\Controllers\Merchant;

use App\Http\Controllers\Controller;
use App\Models\Notification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    // ─── List Notifications ───────────────────────────────────

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'type'     => ['sometimes', 'string', 'max:50'],
            'is_read'  => ['sometimes', 'in:true,false,0,1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $merchant = $request->attributes->get('merchant');

        $query = Notification::forMerchantUser($merchant->id)
            ->orderByDesc('created_at');

        if ($request->filled('type')) {
            $query->where('type', $request->type);
        }

        if ($request->filled('is_read')) {
            $isRead = filter_var($request->is_read, FILTER_VALIDATE_BOOLEAN);
            $query->where('is_read', $isRead);
        }

        $notifications = $query->paginate($request->input('per_page', 20));

        $unreadCount = Notification::forMerchantUser($merchant->id)
            ->unread()->count();

        return response()->json([
            'success' => true,
            'data'    => [
                'notifications' => $notifications->map(fn($n) => [
                    'id'             => $n->uuid,
                    'type'           => $n->type,
                    'title'          => $n->title,
                    'message'        => $n->message,
                    'data'           => $n->data,
                    'reference_type' => $n->reference_type,
                    'reference_id'   => $n->reference_id,
                    'is_read'        => $n->is_read,
                    'read_at'        => $n->read_at,
                    'email_sent'     => $n->email_sent,
                    'email_skipped'  => $n->email_skipped,
                    'created_at'     => $n->created_at,
                ]),
                'pagination'   => [
                    'total'        => $notifications->total(),
                    'per_page'     => $notifications->perPage(),
                    'current_page' => $notifications->currentPage(),
                    'last_page'    => $notifications->lastPage(),
                ],
                'unread_count' => $unreadCount,
            ],
        ]);
    }

    // ─── Mark as Read ─────────────────────────────────────────

    public function markRead(Request $request, string $uuid): JsonResponse
    {
        $merchant     = $request->attributes->get('merchant');
        $notification = Notification::forMerchantUser($merchant->id)
            ->where('uuid', $uuid)->firstOrFail();

        $notification->markRead();

        return response()->json([
            'success' => true,
            'message' => 'Notification marked as read',
        ]);
    }

    // ─── Mark All as Read ─────────────────────────────────────

    public function markAllRead(Request $request): JsonResponse
    {
        $merchant = $request->attributes->get('merchant');

        Notification::forMerchantUser($merchant->id)
            ->unread()
            ->update([
                'is_read' => true,
                'read_at' => now(),
            ]);

        return response()->json([
            'success' => true,
            'message' => 'All notifications marked as read',
        ]);
    }

    // ─── Unread Count ─────────────────────────────────────────

    public function unreadCount(Request $request): JsonResponse
    {
        $merchant = $request->attributes->get('merchant');

        $count = Notification::forMerchantUser($merchant->id)
            ->unread()->count();

        return response()->json([
            'success' => true,
            'data'    => ['unread_count' => $count],
        ]);
    }

    // ─── Notification Preferences ─────────────────────────────

    public function preferences(Request $request): JsonResponse
    {
        $merchant = $request->attributes->get('merchant');
        $prefs    = $merchant->notificationPreferences;

        return response()->json([
            'success' => true,
            'data'    => [
                'toggleable' => [
                    'email_payment_received'     => $prefs->email_payment_received ?? true,
                    'email_settlement_credited'  => $prefs->email_settlement_credited ?? true,
                    'email_payout_completed'     => $prefs->email_payout_completed ?? true,
                    'email_payout_failed'        => $prefs->email_payout_failed ?? true,
                    'email_conversion_completed' => $prefs->email_conversion_completed ?? true,
                    'email_kyc_update'           => $prefs->email_kyc_update ?? true,
                    'email_low_balance'          => $prefs->email_low_balance ?? false,
                    'email_welcome'              => $prefs->email_welcome ?? true,
                    'email_kyc_submitted'        => $prefs->email_kyc_submitted ?? true,
                ],
                'mandatory' => [
                    'email_verification' => 'Always sent — cannot disable',
                    'password_reset'     => 'Always sent — cannot disable',
                    'new_ip_login'       => 'Always sent — cannot disable',
                    'api_key_rotated'    => 'Always sent — cannot disable',
                ],
            ],
        ]);
    }

    // ─── Update Preferences ───────────────────────────────────

    public function updatePreferences(Request $request): JsonResponse
    {
        $request->validate([
            'email_payment_received'     => ['sometimes', 'boolean'],
            'email_settlement_credited'  => ['sometimes', 'boolean'],
            'email_payout_completed'     => ['sometimes', 'boolean'],
            'email_payout_failed'        => ['sometimes', 'boolean'],
            'email_conversion_completed' => ['sometimes', 'boolean'],
            'email_kyc_update'           => ['sometimes', 'boolean'],
            'email_low_balance'          => ['sometimes', 'boolean'],
            'email_welcome'              => ['sometimes', 'boolean'],
            'email_kyc_submitted'        => ['sometimes', 'boolean'],
        ]);

        $merchant = $request->attributes->get('merchant');

        $merchant->notificationPreferences()->updateOrCreate(
            ['merchant_id' => $merchant->id],
            $request->only([
                'email_payment_received',
                'email_settlement_credited',
                'email_payout_completed',
                'email_payout_failed',
                'email_conversion_completed',
                'email_kyc_update',
                'email_low_balance',
                'email_welcome',
                'email_kyc_submitted',
            ])
        );

        return response()->json([
            'success' => true,
            'message' => 'Notification preferences updated',
        ]);
    }
}