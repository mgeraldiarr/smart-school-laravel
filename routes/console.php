<?php

use App\Models\UserNotification;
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
// Pengingat admin: kelas belum dimulai 10 menit / pengganti belum ditunjuk 30 menit sebelum mulai.
Schedule::command('attendance:alert-admins')->everyMinute()->withoutOverlapping();
// Notifikasi lebih dari 30 hari dihapus otomatis (kontrak API §5).
Schedule::command('model:prune', ['--model' => [UserNotification::class]])->dailyAt('01:00');
