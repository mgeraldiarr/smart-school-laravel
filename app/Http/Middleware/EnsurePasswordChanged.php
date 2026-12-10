<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Menolak akun yang masih memakai kata sandi awal dari sekolah. Selama belum
 * diganti, token hanya bisa dipakai untuk melihat akun, mengganti sandi, dan
 * keluar (kontrak API §2). Aplikasi mengenali kondisi ini dari `code`.
 */
class EnsurePasswordChanged
{
    public const CODE = 'password_change_required';

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->must_change_password) {
            return response()->json([
                'status' => 'error',
                'code' => self::CODE,
                'message' => 'Ganti kata sandi awal Anda dulu sebelum memakai aplikasi.',
            ], 403);
        }

        return $next($request);
    }
}
