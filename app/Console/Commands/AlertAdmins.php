<?php

namespace App\Console\Commands;

use App\Models\Schedule;
use App\Models\ScheduleException;
use App\Models\TeacherAttendance;
use App\Services\NotificationService;
use App\Support\SchoolDay;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Pengingat untuk admin (web) agar kelas tidak kosong karena human error:
 * - pelajaran sudah lewat LATE_MINUTES dari jam mulai, belum ada guru yang mulai mengajar;
 * - guru melapor berhalangan, pelajaran mulai dalam SOON_MINUTES, pengganti belum ditunjuk.
 *
 * Pelajaran yang ditiadakan (libur/jam kosong) dilewati. Tiap pengingat hanya
 * dikirim sekali per pelajaran per tanggal, jadi aman dijalankan berulang.
 */
class AlertAdmins extends Command
{
    public const LATE_MINUTES = 10;

    public const SOON_MINUTES = 30;

    protected $signature = 'attendance:alert-admins';

    protected $description = 'Ingatkan admin: kelas belum dimulai dan pengganti yang belum ditunjuk';

    public function handle(NotificationService $notifications): int
    {
        $now = Carbon::now();
        $today = $now->toDateString();
        $exceptionOf = ScheduleException::lookup($today);
        $schedules = Schedule::with(['subject', 'schoolClass', 'teacher'])
            ->where('day_of_week', SchoolDay::nameOf($now))
            ->get()
            ->reject(fn (Schedule $s) => $exceptionOf($s));
        $records = TeacherAttendance::with(['teacher', 'substitute'])
            ->where('date', $today)
            ->whereIn('schedule_id', $schedules->pluck('id'))
            ->get()
            ->keyBy('schedule_id');

        $sent = 0;
        foreach ($schedules as $schedule) {
            $record = $records->get($schedule->id)?->setRelation('schedule', $schedule);
            $start = Carbon::parse("{$today} {$schedule->start_time}", $now->getTimezone());
            $end = Carbon::parse("{$today} {$schedule->end_time}", $now->getTimezone());

            $late = $now->gte($start->copy()->addMinutes(self::LATE_MINUTES)) && $now->lt($end);
            if ($late && ! $record?->isStarted()
                && ! $notifications->adminAlertSent('lesson_not_started', $schedule->id, $today)) {
                $notifications->lessonNotStarted($schedule, $today, $record, (int) $start->diffInMinutes($now));
                $sent++;
            }

            $soon = $now->gte($start->copy()->subMinutes(self::SOON_MINUTES)) && $now->lt($start);
            if ($soon && $record?->status === 'Berhalangan'
                && ! $notifications->adminAlertSent('substitute_pending', $schedule->id, $today)) {
                $notifications->substitutePending($record, (int) ceil($now->diffInMinutes($start)));
                $sent++;
            }
        }

        $this->info("{$sent} pengingat dikirim ke admin.");

        return self::SUCCESS;
    }
}
