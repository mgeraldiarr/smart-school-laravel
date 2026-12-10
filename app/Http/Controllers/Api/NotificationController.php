<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\UserNotification;
use Illuminate\Http\Request;

/** Notifikasi milik pengguna yang login (guru atau wali). Kontrak API §5. */
class NotificationController extends Controller
{
    private const PER_PAGE = 20;

    // GET /api/notifications?page=
    public function index(Request $request)
    {
        $page = UserNotification::where('user_id', $request->user()->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE);

        return response()->json([
            'status' => 'success',
            'data' => [
                'items' => collect($page->items())->map->toApi()->values(),
                'meta' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'total' => $page->total(),
                    'unread_count' => $this->unreadCount($request),
                ],
            ],
        ], 200);
    }

    // POST /api/notifications/{id}/read
    public function read(Request $request, int $id)
    {
        // Notifikasi pengguna lain dianggap tidak ada (404), bukan 403.
        $notification = UserNotification::where('user_id', $request->user()->id)->findOrFail($id);
        if (! $notification->read_at) {
            $notification->update(['read_at' => now()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => ['unread_count' => $this->unreadCount($request)],
        ], 200);
    }

    // POST /api/notifications/read-all
    public function readAll(Request $request)
    {
        UserNotification::where('user_id', $request->user()->id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json([
            'status' => 'success',
            'data' => ['unread_count' => 0],
        ], 200);
    }

    // DELETE /api/notifications/{id}
    public function destroy(Request $request, int $id)
    {
        UserNotification::where('user_id', $request->user()->id)->findOrFail($id)->delete();

        return response()->json([
            'status' => 'success',
            'data' => ['unread_count' => $this->unreadCount($request)],
        ], 200);
    }

    // DELETE /api/notifications: hapus semua yang sudah dibaca. Yang belum dibaca tetap ada.
    public function destroyRead(Request $request)
    {
        $deleted = UserNotification::where('user_id', $request->user()->id)->whereNotNull('read_at')->delete();

        return response()->json([
            'status' => 'success',
            'data' => ['deleted' => $deleted, 'unread_count' => $this->unreadCount($request)],
        ], 200);
    }

    private function unreadCount(Request $request): int
    {
        return UserNotification::where('user_id', $request->user()->id)->whereNull('read_at')->count();
    }
}
