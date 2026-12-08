<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\Schedule;
use App\Models\Teacher;
use App\Models\TeacherAttendance;
use App\Services\LessonAccess;
use App\Services\NotificationService;
use App\Support\SchoolDay;
use Carbon\Carbon;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Kehadiran guru (kontrak API §3): konfirmasi mulai mengajar dan laporan
 * berhalangan. Guru pengganti ditunjuk admin di web (menu Guru berhalangan).
 */
class TeacherAttendanceController extends Controller
{
    /** Konfirmasi boleh dimulai sekian menit sebelum jam pelajaran. */
    public const EARLY_MINUTES = 15;

    public function __construct(private readonly LessonAccess $access)
    {
    }

    // POST /api/teacher/attendance/start
    public function start(Request $request)
    {
        $validated = $request->validate(['schedule_id' => 'required|exists:schedules,id']);
        $teacher = $this->currentTeacher();
        $now = Carbon::now();
        $today = $now->toDateString();
        $schedule = $this->access->schedule($teacher, (int) $validated['schedule_id'], $now);

        if (! SchoolDay::isScheduledOn($schedule, $now)) {
            $this->fail("Jadwal ini berlangsung hari {$schedule->day_of_week}, bukan hari ini.", 422);
        }
        $this->access->ensureHeld($schedule, $today);

        $opensAt = Carbon::parse($today.' '.$schedule->start_time, $now->getTimezone())->subMinutes(self::EARLY_MINUTES);
        $closesAt = Carbon::parse($today.' '.$schedule->end_time, $now->getTimezone());
        if ($now->lt($opensAt) || $now->gt($closesAt)) {
            $this->fail('Konfirmasi mengajar hanya bisa '.self::EARLY_MINUTES.' menit sebelum pelajaran dimulai ('
                .$opensAt->format('H:i').') sampai pelajaran selesai ('.$closesAt->format('H:i').').', 422);
        }

        $record = TeacherAttendance::firstOrNew(
            ['schedule_id' => $schedule->id, 'date' => $today],
            ['teacher_id' => $schedule->teacher_id],
        );
        if ($record->isStarted()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Pelajaran ini sudah dikonfirmasi pada pukul '.substr($record->confirmed_at, 0, 5).' WIB.',
                'data' => ['status' => $record->status, 'confirmed_at' => $record->confirmed_at],
            ], 409);
        }

        // Pengganti: status tetap Digantikan. Guru yang tadinya melapor
        // berhalangan tapi tetap datang (belum ada pengganti) menjadi Hadir.
        if (! $record->isSubstituted()) {
            $record->status = 'Hadir';
        }
        $record->confirmed_by_teacher_id = $teacher->id;
        $record->confirmed_at = $now->format('H:i:s');
        $record->save();

        return response()->json([
            'status' => 'success',
            'message' => 'Kehadiran Anda tercatat. Silakan mulai presensi siswa.',
            'data' => [
                'teacher_attendance_id' => $record->id,
                'status' => $record->status,
                'confirmed_at' => $record->confirmed_at,
                'session' => AttendanceController::sessionData($schedule, $today),
            ],
        ], 201);
    }

    // POST /api/teacher/attendance/cancel-start
    public function cancelStart(Request $request)
    {
        $validated = $request->validate(['schedule_id' => 'required|exists:schedules,id']);
        $teacher = $this->currentTeacher();
        $now = Carbon::now();
        $today = $now->toDateString();
        $schedule = $this->access->schedule($teacher, (int) $validated['schedule_id'], $now);

        $newStatus = DB::transaction(function () use ($schedule, $today) {
            $record = TeacherAttendance::where('schedule_id', $schedule->id)
                ->where('date', $today)
                ->lockForUpdate()
                ->first();

            if (! $record || ! $record->isStarted()) {
                $this->fail('Pelajaran ini belum dimulai.', 422);
            }

            if (Attendance::where('schedule_id', $schedule->id)->where('date', $today)->exists()) {
                $this->fail('Mulai mengajar tidak bisa dibatalkan karena sudah ada siswa yang tercatat.', 422);
            }

            if ($record->isSubstituted()) {
                $record->update([
                    'confirmed_by_teacher_id' => null,
                    'confirmed_at' => null,
                ]);

                return 'Digantikan';
            }

            if ($record->reason !== null) {
                $record->update([
                    'status' => 'Berhalangan',
                    'confirmed_by_teacher_id' => null,
                    'confirmed_at' => null,
                ]);

                return 'Berhalangan';
            }

            $record->delete();

            return TeacherAttendance::NOT_CONFIRMED;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Konfirmasi mulai mengajar dibatalkan.',
            'data' => [
                'schedule_id' => $schedule->id,
                'date' => $today,
                'status' => $newStatus,
                'confirmed_at' => null,
            ],
        ], 200);
    }

    // POST /api/teacher/attendance/unavailable
    public function unavailable(Request $request)
    {
        $validated = $request->validate([
            'schedule_id' => 'required|exists:schedules,id',
            'date' => 'required|date_format:Y-m-d',
            'reason' => ['required', Rule::in(TeacherAttendance::REASONS)],
            'note' => 'nullable|string|max:500',
        ]);
        $teacher = $this->currentTeacher();
        $schedule = Schedule::with(['subject', 'schoolClass'])->findOrFail($validated['schedule_id']);
        if ((int) $schedule->teacher_id !== (int) $teacher->id) {
            $this->fail('Jadwal ini bukan jadwal mengajar Anda.', 403);
        }

        $date = Carbon::parse($validated['date'], 'Asia/Jakarta');
        $now = Carbon::now();
        $lessonEnd = Carbon::parse($validated['date'].' '.$schedule->end_time, $now->getTimezone());
        if ($date->lt($now->copy()->startOfDay()) || $now->gt($lessonEnd)) {
            $this->fail('Tanggal atau jam pelajaran ini sudah lewat.', 422);
        }
        if (! SchoolDay::isScheduledOn($schedule, $date)) {
            $this->fail("Jadwal ini berlangsung hari {$schedule->day_of_week}, bukan pada tanggal tersebut.", 422);
        }
        $this->access->ensureHeld($schedule, $validated['date']);

        $record = TeacherAttendance::firstOrNew(
            ['schedule_id' => $schedule->id, 'date' => $validated['date']],
            ['teacher_id' => $schedule->teacher_id],
        );
        if ($record->isStarted()) {
            $this->fail('Pelajaran ini sudah dimulai, jadi tidak bisa dilaporkan berhalangan.', 422);
        }
        if ($record->isSubstituted()) {
            $this->fail('Laporan sudah diterima dan guru pengganti sudah ditunjuk.', 409);
        }

        $record->fill([
            'status' => 'Berhalangan',
            'reason' => $validated['reason'],
            'note' => $validated['note'] ?? null,
        ])->save();
        app(NotificationService::class)->teacherUnavailable($record->setRelation('schedule', $schedule)->setRelation('teacher', $teacher));

        return response()->json([
            'status' => 'success',
            'message' => 'Laporan berhalangan terkirim. Admin sekolah akan menunjuk guru pengganti.',
            'data' => [
                'teacher_attendance_id' => $record->id,
                'schedule_id' => $schedule->id,
                'date' => $validated['date'],
                'status' => $record->status,
            ],
        ], 201);
    }

    private function currentTeacher(): Teacher
    {
        $teacher = $this->user()?->teacher;
        if (! $teacher) {
            $this->fail('Data profil guru tidak ditemukan.', 404);
        }

        return $teacher;
    }

    private function user()
    {
        return request()->user();
    }

    private function fail(string $message, int $status): never
    {
        throw new HttpResponseException(response()->json(['status' => 'error', 'message' => $message], $status));
    }
}
