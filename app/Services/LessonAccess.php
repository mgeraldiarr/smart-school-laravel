<?php

namespace App\Services;

use App\Models\Schedule;
use App\Models\ScheduleException;
use App\Models\Teacher;
use App\Models\TeacherAttendance;
use Carbon\CarbonInterface;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Siapa yang boleh menjalankan pelajaran (presensi siswa) pada satu tanggal:
 * guru pemilik jadwal, atau guru pengganti yang ditunjuk admin untuk tanggal
 * itu. Bila sudah digantikan, guru pemilik tidak bisa lagi menjalankannya.
 */
class LessonAccess
{
    public function record(Schedule $schedule, CarbonInterface|string $date): ?TeacherAttendance
    {
        return TeacherAttendance::with('substitute')
            ->where('schedule_id', $schedule->id)
            ->where('date', $this->day($date))
            ->first();
    }

    public function schedule(Teacher $teacher, int $scheduleId, CarbonInterface|string $date): Schedule
    {
        $schedule = Schedule::with(['subject', 'schoolClass', 'teacher'])->findOrFail($scheduleId);
        $record = $this->record($schedule, $date);

        if ($record?->isSubstituted() && (int) $record->substitute_teacher_id === (int) $teacher->id) {
            return $schedule;
        }

        // Cast ke int: driver MySQL tertentu mengembalikan ID sebagai string.
        if ((int) $schedule->teacher_id !== (int) $teacher->id) {
            $this->fail('Jadwal ini bukan jadwal mengajar Anda.', 403);
        }

        if ($record?->isSubstituted()) {
            $this->fail('Pelajaran ini diajar oleh guru pengganti ('.($record->substitute->full_name ?? '-').') pada tanggal tersebut.', 403);
        }

        return $schedule;
    }

    /** Tolak (422) bila pelajaran ini ditiadakan pada tanggal itu (libur atau jam kosong). */
    public function ensureHeld(Schedule $schedule, CarbonInterface|string $date): void
    {
        $exception = ScheduleException::for($schedule, $this->day($date));
        if ($exception) {
            $this->fail("Pelajaran ini ditiadakan ({$exception->label()}).", 422);
        }
    }

    private function day(CarbonInterface|string $date): string
    {
        return is_string($date) ? substr($date, 0, 10) : $date->toDateString();
    }

    private function fail(string $message, int $status): never
    {
        throw new HttpResponseException(response()->json(['status' => 'error', 'message' => $message], $status));
    }
}
