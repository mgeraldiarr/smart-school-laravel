<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Batas percobaan OTP dihitung per email (bukan per IP), karena lewat ngrok
        // semua request terlihat dari IP yang sama.
        RateLimiter::for('otp-send', fn (Request $request) => Limit::perMinute(3)
            ->by('otp-send|'.$this->otpKey($request))
            ->response($this->tooManyAttempts(...)));

        RateLimiter::for('otp-verify', fn (Request $request) => Limit::perMinute(5)
            ->by('otp-verify|'.$this->otpKey($request))
            ->response($this->tooManyAttempts(...)));

        // Tanya Guru: cukup untuk percakapan wajar, menahan banjir pesan ke guru.
        RateLimiter::for('questions', fn (Request $request) => Limit::perMinute(10)
            ->by('questions|'.$request->user()?->id)
            ->response(fn () => response()->json([
                'status' => 'error',
                'message' => 'Terlalu banyak pesan. Tunggu sebentar lalu coba lagi.',
            ], 429)));

        // Login (terpadu maupun rute lama): dibatasi per identifier + IP agar
        // tebakan sandi lambat. Rute lama memakai field `nuptk` / `nis`.
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(5)
            ->by('login|'.strtolower(trim((string) ($request->input('identifier')
                ?? $request->input('nuptk') ?? $request->input('nis')))).'|'.$request->ip())
            ->response($this->tooManyAttempts(...)));
    }

    private function otpKey(Request $request): string
    {
        return strtolower(trim((string) $request->input('email'))) ?: $request->ip();
    }

    private function tooManyAttempts(Request $request, array $headers)
    {
        return response()->json([
            'status' => 'error',
            'message' => 'Terlalu banyak percobaan. Silakan coba lagi dalam '.($headers['Retry-After'] ?? 60).' detik.',
        ], 429, $headers);
    }
}
