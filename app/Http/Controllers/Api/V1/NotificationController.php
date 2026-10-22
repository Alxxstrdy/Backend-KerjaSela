<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\NotificationResource;
use App\Models\Notification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class NotificationController extends Controller
{
    /**
     * Daftar notifikasi milik pengguna yang sedang login.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $userId = $request->user()->id;

        $notifications = Notification::where('user_id', $userId)
            ->when($request->boolean('unread_only'), fn ($query) => $query->whereNull('read_at'))
            ->latest()
            ->paginate(min(max((int) $request->query('per_page', 15), 1), 50))
            ->withQueryString();

        $unreadCount = Notification::where('user_id', $userId)->whereNull('read_at')->count();

        return NotificationResource::collection($notifications)
            ->additional(['meta' => ['unread_count' => $unreadCount]]);
    }

    /**
     * Tandai notifikasi sebagai sudah dibaca.
     */
    public function read(Request $request, Notification $notification): JsonResponse
    {
        if ($notification->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Notifikasi tidak ditemukan.'], 404);
        }

        $notification->update(['read_at' => $notification->read_at ?? now()]);

        return response()->json([
            'message' => 'Notifikasi ditandai sudah dibaca.',
            'data' => (new NotificationResource($notification->fresh()))->toArray($request),
        ]);
    }
}
