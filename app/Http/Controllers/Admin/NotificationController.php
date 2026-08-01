<?php
// app/Http/Controllers/Admin/NotificationController.php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Notification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $admin = $request->attributes->get('admin');

        $query = Notification::forAdminUser($admin->id)
            ->orderByDesc('created_at');

        if ($request->filled('is_read')) {
            $query->where('is_read', filter_var($request->is_read, FILTER_VALIDATE_BOOLEAN));
        }

        $notifications = $query->paginate($request->input('per_page', 20));

        $unreadCount = Notification::forAdminUser($admin->id)->unread()->count();

        return response()->json([
            'success' => true,
            'data'    => [
                'notifications' => $notifications->map(fn($n) => [
                    'id'         => $n->uuid,
                    'type'       => $n->type,
                    'title'      => $n->title,
                    'message'    => $n->message,
                    'data'       => $n->data,
                    'is_read'    => $n->is_read,
                    'read_at'    => $n->read_at,
                    'created_at' => $n->created_at,
                ]),
                'pagination'   => [
                    'total'        => $notifications->total(),
                    'current_page' => $notifications->currentPage(),
                    'last_page'    => $notifications->lastPage(),
                ],
                'unread_count' => $unreadCount,
            ],
        ]);
    }

    public function markRead(Request $request, string $uuid): JsonResponse
    {
        $admin = $request->attributes->get('admin');

        $notification = Notification::forAdminUser($admin->id)
            ->where('uuid', $uuid)->firstOrFail();

        $notification->markRead();

        return response()->json([
            'success' => true,
            'message' => 'Notification marked as read',
        ]);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $admin = $request->attributes->get('admin');

        Notification::forAdminUser($admin->id)->unread()->update([
            'is_read' => true,
            'read_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'All notifications marked as read',
        ]);
    }

    public function unreadCount(Request $request): JsonResponse
    {
        $admin = $request->attributes->get('admin');

        return response()->json([
            'success' => true,
            'data'    => [
                'unread_count' => Notification::forAdminUser($admin->id)->unread()->count(),
            ],
        ]);
    }
}