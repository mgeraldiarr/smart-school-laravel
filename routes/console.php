<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Alpa otomatis setelah pelajaran selesai (kontrak API §7).
// Development: jalankan `php artisan schedule:work` di samping `php artisan serve`.
Schedule::command('attendance:close-sessions')->everyFiveMinutes()->withoutOverlapping();
// Mengejar hari kemarin bila server sempat mati di akhir hari.
Schedule::command('attendance:close-sessions', ['--date' => 'yesterday'])->dailyAt('00:10');
