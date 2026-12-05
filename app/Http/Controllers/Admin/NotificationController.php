<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\UserNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Lonceng notifikasi di header web admin. Browser memanggil [feed] tiap
 * 20 detik; notifikasi baru tampil sebagai pop-up browser (resources/js/admin-notifications.js).
 */
class NotificationController extends Controller
{
    private const LATEST = 15;

    // GET /admin/notifications/feed
    public function feed(Request $request): JsonResponse
    {
        $query = UserNotification::where('user_id', $request->user()->id);

        return response()->json([
            'unread_count' => (clone $query)->whereNull('read_at')->count(),
            'items' => (clone $query)->orderByDesc('id')->limit(self::LATEST)->get()->map(fn (UserNotification $n) => [
                'id' => $n->id,
                'type' => $n->type,
                'title' => $n->title,
                'body' => $n->body,
                'read' => $n->read_at !== null,
                'time' => $n->created_at->timezone('Asia/Jakarta')->locale('id')->diffForHumans(),
                'open_url' => route('admin.notifications.open', $n),
            ])->values(),
        ]);
    }

    // GET /admin/notifications/{notification}/open → tandai dibaca lalu buka halaman tujuannya
    public function open(Request $request, UserNotification $notification): RedirectResponse
    {
        abort_unless($notification->user_id === $request->user()->id, 404);
        $notification->read_at ??= now();
        $notification->save();

        $url = $notification->data['url'] ?? null;

        // Hanya alamat di aplikasi ini (diawali "/"), bukan situs luar.
        return redirect()->to(is_string($url) && str_starts_with($url, '/') && ! str_starts_with($url, '//')
            ? $url
            : route('admin.dashboard'));
    }

    // POST /admin/notifications/read-all
    public function readAll(Request $request): JsonResponse
    {
        UserNotification::where('user_id', $request->user()->id)->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['unread_count' => 0]);
    }
}
