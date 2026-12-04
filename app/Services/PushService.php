<?php

namespace App\Services;

use App\Models\DeviceToken;
use App\Models\UserNotification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Push notification lewat FCM HTTP v1. Setiap notifikasi di aplikasi
 * (UserNotification) juga dikirim ke semua perangkat akun penerimanya.
 *
 * Tanpa FIREBASE_CREDENTIALS, push dilewati diam-diam: aplikasi tetap
 * mengambil daftar notifikasi seperti biasa. Gagal kirim tidak pernah
 * menggagalkan request utama (presensi, nilai, dll.).
 */
class PushService
{
    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    /** Kode error FCM yang berarti token sudah tidak berlaku. */
    private const DEAD_TOKEN_ERRORS = ['UNREGISTERED', 'INVALID_ARGUMENT'];

    public function enabled(): bool
    {
        return $this->credentials() !== null;
    }

    public function send(UserNotification $notification): void
    {
        $credentials = $this->credentials();
        if (! $credentials) {
            return;
        }

        $tokens = DeviceToken::where('user_id', $notification->user_id)->pluck('token');
        if ($tokens->isEmpty()) {
            return;
        }

        try {
            $accessToken = $this->accessToken($credentials);
        } catch (Throwable $e) {
            Log::warning('FCM: gagal mengambil access token', ['error' => $e->getMessage()]);

            return;
        }

        $url = "https://fcm.googleapis.com/v1/projects/{$credentials['project_id']}/messages:send";
        foreach ($tokens as $token) {
            try {
                $response = Http::withToken($accessToken)->timeout(5)->post($url, [
                    'message' => $this->message($notification, $token),
                ]);
                if ($response->failed()) {
                    $this->handleFailure($token, $response->json('error.details.0.errorCode') ?? $response->json('error.status'));
                }
            } catch (Throwable $e) {
                Log::warning('FCM: gagal mengirim', ['error' => $e->getMessage()]);
            }
        }
    }

    /** Isi pesan FCM: judul & isi tampil di HP, `data` untuk aplikasi. */
    public function message(UserNotification $notification, string $token): array
    {
        // FCM hanya menerima data berupa string.
        $data = collect($notification->data ?? [])
            ->map(fn ($value) => match (true) {
                $value === null => '',
                is_scalar($value) => (string) $value,
                default => json_encode($value),
            })
            ->put('notification_id', (string) $notification->id)
            ->put('type', $notification->type)
            ->all();

        return [
            'token' => $token,
            'notification' => ['title' => $notification->title, 'body' => $notification->body],
            'data' => $data,
            'android' => [
                'priority' => 'high',
                'notification' => ['channel_id' => 'smart_school', 'tag' => (string) $notification->id],
            ],
        ];
    }

    private function handleFailure(string $token, ?string $error): void
    {
        if (in_array($error, self::DEAD_TOKEN_ERRORS, true)) {
            DeviceToken::where('token', $token)->delete(); // Aplikasi dihapus atau token diganti.

            return;
        }
        Log::warning('FCM: pengiriman ditolak', ['error' => $error]);
    }

    /** Access token OAuth2 dari service account (JWT RS256), di-cache 50 menit. */
    private function accessToken(array $credentials): string
    {
        return Cache::remember('fcm.access_token', now()->addMinutes(50), function () use ($credentials) {
            $now = time();
            $segments = [
                $this->base64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])),
                $this->base64url(json_encode([
                    'iss' => $credentials['client_email'],
                    'scope' => self::SCOPE,
                    'aud' => $credentials['token_uri'] ?? 'https://oauth2.googleapis.com/token',
                    'iat' => $now,
                    'exp' => $now + 3600,
                ])),
            ];
            openssl_sign(implode('.', $segments), $signature, $credentials['private_key'], 'sha256WithRSAEncryption');
            $segments[] = $this->base64url($signature);

            return Http::asForm()->timeout(10)->post($credentials['token_uri'] ?? 'https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => implode('.', $segments),
            ])->throw()->json('access_token');
        });
    }

    /** Isi file service account, atau null bila belum diatur / tidak valid. */
    private function credentials(): ?array
    {
        $path = config('services.fcm.credentials');
        if (! $path) {
            return null;
        }
        if (! str_starts_with($path, '/') && ! preg_match('/^[A-Za-z]:[\\\\\/]/', $path)) {
            $path = base_path($path);
        }
        if (! is_file($path)) {
            return null;
        }
        $json = json_decode((string) file_get_contents($path), true);

        return isset($json['project_id'], $json['client_email'], $json['private_key']) ? $json : null;
    }

    private function base64url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
