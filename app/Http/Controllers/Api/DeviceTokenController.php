<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DeviceToken;
use Illuminate\Http\Request;

/** Pendaftaran token FCM perangkat untuk push notification (kontrak API §5). */
class DeviceTokenController extends Controller
{
    // POST /api/auth/device-token
    public function store(Request $request)
    {
        $validated = $request->validate([
            'token' => 'required|string|max:512',
            'platform' => 'nullable|in:android,ios,web',
        ]);

        // Token yang sama di HP yang sama berpindah ke akun yang baru login.
        DeviceToken::updateOrCreate(
            ['token' => $validated['token']],
            ['user_id' => $request->user()->id, 'platform' => $validated['platform'] ?? 'android'],
        );

        return response()->json(['status' => 'success', 'message' => 'Perangkat terdaftar untuk notifikasi.'], 200);
    }

    // DELETE /api/auth/device-token (saat logout)
    public function destroy(Request $request)
    {
        $validated = $request->validate(['token' => 'required|string|max:512']);

        DeviceToken::where('token', $validated['token'])->where('user_id', $request->user()->id)->delete();

        return response()->json(['status' => 'success', 'message' => 'Perangkat dihapus dari notifikasi.'], 200);
    }
}
