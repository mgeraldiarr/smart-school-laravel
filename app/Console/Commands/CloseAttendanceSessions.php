<?php

namespace App\Console\Commands;

use App\Models\Attendance;
use App\Models\Schedule;
use App\Models\ScheduleException;
use App\Models\Student;
use App\Models\TeacherAttendance;
use App\Services\NotificationService;
use App\Support\SchoolDay;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Alpa otomatis (keputusan tim #5). Setelah jam pelajaran selesai, siswa aktif
 * yang belum punya catatan dicatat Alpa dengan metode `auto_close`.
 *
 * Pelajaran yang ditiadakan (libur/jam kosong) dilewati. Selain itu, hanya
 * pelajaran yang benar-benar berjalan: guru sudah konfirmasi mulai
 * mengajar, atau sudah ada minimal satu siswa yang diabsen. Pelajaran yang
 * tidak berjalan (guru lupa/berhalangan tanpa pengganti) dibiarkan, supaya
 * wali tidak menerima notifikasi Alpa yang salah.
 *
 * Aman dijalankan berulang: siswa yang sudah punya catatan dilewati.
 */
class CloseAttendanceSessions extends Command
{
    protected $signature = 'attendance:close-sessions {--date= : Tanggal YYYY-MM-DD (default hari ini; untuk mengejar hari yang terlewat)}';

    protected $description = 'Catat Alpa untuk siswa yang belum diabsen setelah pelajaran selesai';

    public function handle(NotificationService $notifications): int
    {
        $now = Carbon::now();
        $date = $this->option('date') ? Carbon::parse($this->option('date'), $now->getTimezone()) : $now->copy();
        $day = $date->toDateString();
        $isToday = $day === $now->toDateString();

        $schedules = Schedule::with('subject')
            ->where('day_of_week', SchoolDay::nameOf($date))
            // Hari ini: hanya pelajaran yang jamnya sudah lewat.
            ->when($isToday, fn ($q) => $q->where('end_time', '<=', $now->format('H:i:s')))
            ->get();

        $exceptionOf = ScheduleException::lookup($day);
        $closed = 0;
        foreach ($schedules as $schedule) {
            // Libur/jam kosong: pelajaran ditiadakan, tidak ada yang Alpa.
            if ($exceptionOf($schedule) || ! $this->lessonRan($schedule, $day)) {
                continue;
            }

            $recorded = Attendance::where('schedule_id', $schedule->id)->where('date', $day)->pluck('student_id');
            $missing = Student::where('class_id', $schedule->class_id)
                ->where('is_active', true)
                ->whereNotIn('id', $recorded)
                ->get();

            foreach ($missing as $student) {
                $attendance = Attendance::create([
                    'student_id' => $student->id,
                    'schedule_id' => $schedule->id,
                    'date' => $day,
                    'check_in_time' => $schedule->end_time,
                    'status' => 'Alpa',
                    'method' => 'auto_close',
                ]);
                $notifications->attendanceRecorded($attendance);
                $closed++;
            }
        }

        $this->info("{$closed} siswa dicatat Alpa untuk {$day}.");

        return self::SUCCESS;
    }

    private function lessonRan(Schedule $schedule, string $day): bool
    {
        $teacherConfirmed = TeacherAttendance::where('schedule_id', $schedule->id)
            ->where('date', $day)
            ->whereNotNull('confirmed_at')
            ->exists();

        return $teacherConfirmed
            || Attendance::where('schedule_id', $schedule->id)->where('date', $day)->exists();
    }
}
