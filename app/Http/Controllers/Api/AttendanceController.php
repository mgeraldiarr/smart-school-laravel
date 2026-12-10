<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\Schedule;
use App\Models\ScheduleException;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\TeacherAttendance;
use App\Services\LessonAccess;
use App\Services\NotificationService;
use App\Support\SchoolDay;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AttendanceController extends Controller
{
    /** 1. Presensi wajah (face scan), Dipanggil dari kamera HP Guru saat wajah siswa terdeteksi **/

    public function faceScan(Request $request)
    {
        $validated = $request->validate([
            'student_id' => 'required|exists:students,id',
            'schedule_id' => 'required|exists:schedules,id',
            // Skor kemiripan dari pencocokan di HP; di bawah batas berarti bukan orang yang sama.
            'confidence_score' => 'required|numeric|between:0,1',
            // Foto wajah saat scan sengaja tidak diterima/disimpan (keputusan tim, kontrak API §9).
        ]);

        $threshold = (float) config('face.threshold');
        if ((float) $validated['confidence_score'] < $threshold) {
            $this->fail('Kemiripan wajah di bawah batas '.$threshold.'. Scan ulang atau gunakan presensi manual.', 422);
        }

        $now = Carbon::now();
        $today = $now->toDateString();
        $teacher = $this->currentTeacher();
        $schedule = $this->lessonSchedule($teacher, (int) $validated['schedule_id'], $now);
        $student = Student::with(['schoolClass'])->findOrFail($validated['student_id']);

        // Scan wajah hanya selama jam pelajaran; setelah itu guru memakai presensi manual.
        if (! SchoolDay::isDuringLesson($schedule, $now)) {
            $this->fail(
                "Presensi wajah hanya bisa dilakukan selama jam pelajaran ({$schedule->day_of_week}, "
                .substr($schedule->start_time, 0, 5).'-'.substr($schedule->end_time, 0, 5)
                .'). Gunakan presensi manual untuk koreksi.',
                422,
            );
        }

        app(LessonAccess::class)->ensureHeld($schedule, $today);
        $this->ensureStudentInClass($student, $schedule);

        if (! $student->isFaceEnrolled() || $student->face_model_version !== config('face.model_version')) {
            $this->fail("Wajah {$student->full_name} belum didaftarkan. Gunakan presensi manual.", 422);
        }

        // Proteksi anti double-scan: cek apakah sistem sudah absen di jadwal hari ini untuk siswa yang sama
        $existing = Attendance::where('student_id', $student->id)
            ->where('schedule_id', $schedule->id)
            ->where('date', $today)
            ->first();

        if ($existing) {
            return response()->json([
                'status' => 'error',
                'message' => "Siswa {$student->full_name} sudah tercatat presensi sebelumnya pada pukul "
                    .Carbon::parse($existing->check_in_time)->format('H:i').' WIB.',
                'data' => [
                    'student_name' => $student->full_name,
                    'status' => $existing->status,
                    'check_in_time' => Carbon::parse($existing->check_in_time)->format('H:i:s'),
                ],
            ], 409); // Conflict
        }

        // simpan presensi wajah (otomatis hadir)
        $attendance = Attendance::create([
            'student_id' => $student->id,
            'schedule_id' => $schedule->id,
            'date' => $today,
            'check_in_time' => $now->toTimeString(),
            'status' => 'Hadir',
            'method' => 'face_scan',
            'input_by_teacher_id' => $teacher->id,
            'confidence_score' => $validated['confidence_score'] ?? null,
        ]);
        app(NotificationService::class)->attendanceRecorded($attendance);

        return response()->json([
            'status' => 'success',
            'message' => "Presensi wajah berhasil. {$student->full_name} telah tercatat hadir.",
            'data' => [
                'attendance_id' => $attendance->id,
                'student_nis' => $student->nis,
                'student_name' => $student->full_name,
                'class' => $student->schoolClass->name ?? '-',
                'subject' => $schedule->subject->name ?? '-',
                'status' => $attendance->status,
                'method' => $attendance->method,
                'check_in_time' => Carbon::parse($attendance->check_in_time)->format('H:i:s'),
            ],
        ], 201);
    }

    // 2.  Tampilan sesi presensi kelas terkini (guru),
    // mengambil daftar seluruh siswa di kelas beserta status kehadirannya hari ini
    public function sessionAttendance(Request $request)
    {
        $validated = $request->validate([
            'schedule_id' => 'required|exists:schedules,id',
            'date' => 'nullable|date',
        ]);

        $date = $validated['date'] ?? Carbon::today()->toDateString();
        $schedule = $this->lessonSchedule($this->currentTeacher(), (int) $validated['schedule_id'], $date);

        return response()->json([
            'status' => 'success',
            'data' => self::sessionData($schedule, $date),
        ], 200);
    }

    /** Isi sesi presensi: dipakai GET session dan POST /teacher/attendance/start. */
    public static function sessionData(Schedule $schedule, string $date): array
    {
        // ambil seluruh siswa di kelas tersebut
        $students = Student::where('class_id', $schedule->class_id)
            ->where('is_active', true)
            ->orderBy('full_name', 'asc')
            ->get();

        // ambil presensi yang sudah tercatat hari ini pada jadwal ini
        $attendances = Attendance::where('schedule_id', $schedule->id)
            ->where('date', $date)
            ->get()
            ->keyBy('student_id');

        // gabungkan data siswa dengan status presensi
        $sessionList = $students->map(function ($s) use ($attendances) {
            $record = $attendances->get($s->id);

            return [
                'student_id' => $s->id,
                'nis' => $s->nis,
                'name' => $s->full_name,
                'status' => $record ? $record->status : Attendance::NOT_RECORDED,
                'method' => $record ? $record->method : null,
                'check_in_time' => $record ? Carbon::parse($record->check_in_time)->format('H:i') : null,
                'face_enrolled' => $s->isFaceEnrolled() && $s->face_model_version === config('face.model_version'),
            ];
        });

        $now = Carbon::now();
        $isToday = $date === $now->toDateString();
        $teacherRecord = TeacherAttendance::where('schedule_id', $schedule->id)->where('date', $date)->first();
        // Pelajaran yang ditiadakan (libur/jam kosong) hanya bisa dilihat.
        $exception = ScheduleException::for($schedule, $date);
        $held = $isToday && ! $exception;

        return [
            'schedule' => [
                'id' => $schedule->id,
                'class_name' => $schedule->schoolClass->name ?? '-',
                'subject' => $schedule->subject->name ?? '-',
                'day' => $schedule->day_of_week,
                'time' => "{$schedule->start_time} - {$schedule->end_time}",
                'date' => $date,
                // Scan wajah hanya selama jam pelajaran; koreksi manual sampai akhir hari.
                // Tanggal lampau hanya bisa dilihat.
                'scan_open' => $held && SchoolDay::isDuringLesson($schedule, $now),
                'manual_open' => $held && SchoolDay::isScheduledOn($schedule, $now),
                'teacher_attendance_status' => $teacherRecord->status ?? TeacherAttendance::NOT_CONFIRMED,
                'confirmed_at' => $teacherRecord?->confirmed_at,
                'exception' => $exception?->toApi(),
            ],
            'summary' => self::summaryOf($sessionList->pluck('status'), $students->count()),
            'students' => $sessionList->values(),
        ];
    }

    /** Jumlah per status; siswa tanpa catatan dihitung `belum_absen`. */
    public static function summaryOf(\Illuminate\Support\Collection $statuses, int $total): array
    {
        $count = fn (string $status) => $statuses->filter(fn ($s) => $s === $status)->count();

        return [
            'total_students' => $total,
            'hadir' => $count('Hadir'),
            'sakit' => $count('Sakit'),
            'izin' => $count('Izin'),
            'alpa' => $count('Alpa'),
            'belum_absen' => $total - $count('Hadir') - $count('Sakit') - $count('Izin') - $count('Alpa'),
        ];
    }

    // 3. Fallback Manual Guru
    // Guru mengubah status siswa menjadi hadir, sakit, izin, atau alpa secara manual.
    // Boleh selama jam pelajaran dan untuk koreksi sampai akhir hari yang sama.
    public function manualAttendance(Request $request)
    {
        $validated = $request->validate([
            'student_id' => 'required|exists:students,id',
            'schedule_id' => 'required|exists:schedules,id',
            'status' => 'required|in:Hadir,Sakit,Izin,Alpa',
            'date' => 'nullable|date',
        ]);

        $now = Carbon::now();
        $today = $now->toDateString();
        $teacher = $this->currentTeacher();
        $schedule = $this->lessonSchedule($teacher, (int) $validated['schedule_id'], $now);
        $student = Student::findOrFail($validated['student_id']);

        if (isset($validated['date']) && Carbon::parse($validated['date'])->toDateString() !== $today) {
            $this->fail('Presensi manual hanya bisa diisi atau dikoreksi pada hari yang sama.', 422);
        }

        if (! SchoolDay::isScheduledOn($schedule, $now)) {
            $this->fail("Jadwal ini berlangsung hari {$schedule->day_of_week}, bukan hari ini.", 422);
        }

        app(LessonAccess::class)->ensureHeld($schedule, $today);
        $this->ensureStudentInClass($student, $schedule);

        // Jam masuk asli tetap dipertahankan saat guru hanya mengoreksi status.
        $attendance = Attendance::firstOrNew([
            'student_id' => $student->id,
            'schedule_id' => $schedule->id,
            'date' => $today,
        ]);
        $statusChanged = ! $attendance->exists || $attendance->status !== $validated['status'];
        $attendance->fill([
            'status' => $validated['status'],
            'method' => 'manual_teacher',
            'input_by_teacher_id' => $teacher->id,
        ]);
        if (! $attendance->exists) {
            $attendance->check_in_time = $now->toTimeString();
        }
        $attendance->save();

        // Wali hanya diberi tahu bila statusnya benar-benar berubah.
        if ($statusChanged) {
            app(NotificationService::class)->attendanceRecorded($attendance);
        }

        return response()->json([
            'status' => 'success',
            'message' => "Presensi manual berhasil diperbarui untuk {$student->full_name} menjadi {$validated['status']}.",
            'data' => [
                'student_id' => $student->id,
                'student_name' => $student->full_name,
                'status' => $attendance->status,
                'method' => $attendance->method,
                'check_in_time' => Carbon::parse($attendance->check_in_time)->format('H:i:s'),
            ],
        ], 200);
    }

    // Galeri wajah untuk scan guru: embedding siswa aktif di kelas jadwal ini yang
    // sudah daftar wajah dengan model yang sama. Pencocokan dilakukan di HP.
    // Hanya pada hari jadwal itu, supaya data wajah tidak diunduh di luar keperluan.
    // GET /api/teacher/attendance/face-embeddings?schedule_id=
    public function faceEmbeddings(Request $request)
    {
        $validated = $request->validate(['schedule_id' => 'required|exists:schedules,id']);
        $now = Carbon::now();
        $schedule = $this->lessonSchedule($this->currentTeacher(), (int) $validated['schedule_id'], $now);
        if (! SchoolDay::isScheduledOn($schedule, $now)) {
            $this->fail("Jadwal ini berlangsung hari {$schedule->day_of_week}, bukan hari ini.", 422);
        }
        $today = $now->toDateString();
        app(LessonAccess::class)->ensureHeld($schedule, $today);
        $modelVersion = config('face.model_version');

        $students = Student::where('class_id', $schedule->class_id)
            ->where('is_active', true)
            ->orderBy('full_name')
            ->get();

        $statuses = Attendance::where('schedule_id', $schedule->id)
            ->where('date', $today)
            ->pluck('status', 'student_id');

        $gallery = $students
            ->filter(fn (Student $s) => $s->isFaceEnrolled() && $s->face_model_version === $modelVersion)
            ->map(fn (Student $s) => [
                'student_id' => $s->id,
                'nis' => $s->nis,
                'name' => $s->full_name,
                'status' => $statuses->get($s->id, Attendance::NOT_RECORDED),
                'embeddings' => $s->face_embedding ?? [],
            ])
            ->values();

        return response()->json([
            'status' => 'success',
            'data' => [
                'schedule_id' => $schedule->id,
                'model_version' => $modelVersion,
                'threshold' => (float) config('face.threshold'),
                'total_students' => $students->count(),
                'not_enrolled' => $students->count() - $gallery->count(),
                'students' => $gallery,
            ],
        ], 200);
    }

    // Ringkasan profil guru: wali kelas, kelas & mapel yang diampu, beban mengajar.
    // GET /api/teacher/profile
    public function teacherProfile()
    {
        $teacher = $this->currentTeacher()->load('homeroomClass');
        $schedules = Schedule::with(['schoolClass', 'subject'])->where('teacher_id', $teacher->id)->get();

        $minutes = $schedules->sum(fn ($s) => Carbon::parse($s->start_time)->diffInMinutes(Carbon::parse($s->end_time)));

        return response()->json([
            'status' => 'success',
            'data' => [
                'homeroom_class' => $teacher->homeroomClass
                    ? ['id' => $teacher->homeroomClass->id, 'name' => $teacher->homeroomClass->name]
                    : null,
                'classes' => $schedules->pluck('schoolClass.name')->filter()->unique()->sort()->values(),
                'subjects' => $schedules->pluck('subject.name')->filter()->unique()->sort()->values(),
                'lessons_per_week' => $schedules->count(),
                'minutes_per_week' => (int) $minutes,
            ],
        ], 200);
    }

    // 4. ambil jadwal mengajar guru
    // GET /api/teacher/schedules
    // Dengan ?date=YYYY-MM-DD: jadwal hari itu, termasuk saat guru ini menjadi
    // pengganti, beserta status kehadiran guru (kontrak API §3).
    // Dengan ?week=YYYY-MM-DD: jadwal mingguan, tiap jadwal memuat tanggalnya di
    // minggu itu (Senin-Sabtu) dan pengecualiannya (libur/jam kosong).
    public function teacherSchedules(Request $request)
    {
        $teacher = $this->currentTeacher();
        $validated = $request->validate([
            'day' => 'nullable|string',
            'date' => 'nullable|date_format:Y-m-d',
            'week' => 'nullable|date_format:Y-m-d|prohibits:date',
        ]);
        $date = $validated['date'] ?? null;
        $week = isset($validated['week']) ? SchoolDay::weekDates(Carbon::parse($validated['week'])) : null;
        $day = $date ? SchoolDay::nameOf(Carbon::parse($date)) : ($validated['day'] ?? null);

        $schedules = Schedule::with(['schoolClass', 'subject', 'teacher'])
            ->where('teacher_id', $teacher->id)
            ->when($day, fn ($q) => $q->where('day_of_week', $day))
            ->get();

        $records = collect();
        if ($date) {
            $substituteIds = TeacherAttendance::where('date', $date)
                ->where('substitute_teacher_id', $teacher->id)
                ->where('status', 'Digantikan')
                ->pluck('schedule_id');
            $schedules = $schedules->merge(
                Schedule::with(['schoolClass', 'subject', 'teacher'])->whereIn('id', $substituteIds)->get()
            );
            $records = TeacherAttendance::with('substitute')
                ->where('date', $date)
                ->whereIn('schedule_id', $schedules->pluck('id'))
                ->get()
                ->keyBy('schedule_id');
        }

        // Ringkasan hadir per jadwal untuk kartu dashboard ("Selesai · 24/30 hadir").
        $dayAttendances = $date
            ? Attendance::where('date', $date)->whereIn('schedule_id', $schedules->pluck('id'))->get()->groupBy('schedule_id')
            : collect();
        $exceptionOf = $date ? ScheduleException::lookup($date) : null;
        $weekExceptionOf = array_map(ScheduleException::lookup(...), $week ?? []);
        $classSizes = $date
            ? Student::where('is_active', true)->whereIn('class_id', $schedules->pluck('class_id'))
                ->selectRaw('class_id, count(*) as total')->groupBy('class_id')->pluck('total', 'class_id')
            : collect();

        $data = $schedules->sortBy('start_time')->values()->map(function (Schedule $sch) use ($teacher, $date, $records, $dayAttendances, $classSizes, $exceptionOf, $week, $weekExceptionOf) {
            $row = [
                'id' => $sch->id,
                'class_id' => $sch->class_id,
                'class_name' => $sch->schoolClass->name ?? '-',
                'subject_id' => $sch->subject_id,
                'subject_name' => $sch->subject->name ?? '-',
                'day_of_week' => $sch->day_of_week,
                'start_time' => Carbon::parse($sch->start_time)->format('H:i'),
                'end_time' => Carbon::parse($sch->end_time)->format('H:i'),
            ];
            if ($week) {
                $lookup = $weekExceptionOf[$sch->day_of_week] ?? null;

                return $row + [
                    'date' => $week[$sch->day_of_week] ?? null,
                    'exception' => $lookup ? $lookup($sch)?->toApi() : null,
                ];
            }
            if (! $date) {
                return $row;
            }

            $record = $records->get($sch->id);
            $isSubstitute = (int) $sch->teacher_id !== (int) $teacher->id;

            return $row + [
                'is_substitute' => $isSubstitute,
                'original_teacher_name' => $isSubstitute ? ($sch->teacher->full_name ?? '-') : null,
                'substitute_teacher_name' => $record?->isSubstituted() ? $record->substitute?->full_name : null,
                'teacher_attendance_status' => $record->status ?? TeacherAttendance::NOT_CONFIRMED,
                'confirmed_at' => $record?->confirmed_at,
                'exception' => $exceptionOf($sch)?->toApi(),
                'attendance_summary' => self::summaryOf(
                    $dayAttendances->get($sch->id, collect())->pluck('status'),
                    (int) $classSizes->get($sch->class_id, 0),
                ),
            ];
        });

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ], 200);
    }

    // 5. ambil daftar siswa berdasarkan kelas (untuk form nilai dan presensi)
    // Hanya kelas yang diajar guru yang login.
    public function classStudents(int $classId)
    {
        $teacher = $this->currentTeacher();
        $teachesClass = Schedule::where('teacher_id', $teacher->id)
            ->where('class_id', $classId)
            ->exists();

        if (! $teachesClass) {
            $this->fail('Anda tidak mengajar di kelas ini.', 403);
        }

        $students = Student::where('class_id', $classId)
            ->where('is_active', true)
            ->orderBy('full_name', 'asc')
            ->get(['id', 'nis', 'full_name', 'class_id']);

        return response()->json([
            'status' => 'success',
            'total' => $students->count(),
            'data' => $students,
        ], 200);
    }

    private function currentTeacher(): Teacher
    {
        $teacher = Auth::user()->teacher;
        if (! $teacher) {
            $this->fail('Data profil guru tidak ditemukan.', 404);
        }

        return $teacher;
    }

    /** Guru pengampu, atau guru pengganti yang ditunjuk untuk tanggal itu. */
    private function lessonSchedule(Teacher $teacher, int $scheduleId, CarbonInterface|string $date): Schedule
    {
        return app(LessonAccess::class)->schedule($teacher, $scheduleId, $date);
    }

    private function ensureStudentInClass(Student $student, Schedule $schedule): void
    {
        if ((int) $student->class_id !== (int) $schedule->class_id) {
            $this->fail("Siswa {$student->full_name} bukan anggota kelas pada jadwal ini.", 422);
        }
    }

    private function fail(string $message, int $status): never
    {
        throw new HttpResponseException(response()->json([
            'status' => 'error',
            'message' => $message,
        ], $status));
    }
}
