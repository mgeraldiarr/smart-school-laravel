<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Models\SchoolParent;
use App\Models\Student;
use App\Models\Schedule;
use App\Models\ScheduleException;
use App\Models\Attendance;
use App\Models\Grade;
use App\Models\TeacherAttendance;
use App\Support\SchoolDay;
use Carbon\Carbon;

class ParentMonitoringController extends Controller
{
    /**
     * Helper untuk mengambil data anak dari akun Orang Tua yang sedang login
     */
    private function getStudentForParent(Request $request)
    {
        $user = Auth::user();
        $parent = SchoolParent::where('user_id', $user->id)->first();

        if (!$parent) {
            return null;
        }

        // Jika orang tua memilih anak tertentu (opsional), atau default anak pertama
        $students = $parent->students()->with('schoolClass.homeroomTeacher');
        if ($request->has('student_id')) {
            return $students->find($request->student_id);
        }

        return $students->first();
    }

    private function childNotFound()
    {
        return response()->json([
            'status'  => 'error',
            'message' => 'Data anak tidak ditemukan untuk akun orang tua ini.'
        ], 404);
    }

    /**
     * 3. Rekap presensi anak per bulan, dikelompokkan per tanggal.
     * GET /api/parent/attendance-recap?month=YYYY-MM
     */
    public function attendanceRecap(Request $request)
    {
        $validated = $request->validate(['month' => 'nullable|date_format:Y-m']);
        $student = $this->getStudentForParent($request);
        if (!$student) {
            return $this->childNotFound();
        }

        $month = $validated['month'] ?? Carbon::today()->format('Y-m');
        $start = Carbon::createFromFormat('Y-m-d', "{$month}-01")->startOfDay();

        $records = Attendance::with('schedule.subject')
            ->where('student_id', $student->id)
            ->whereBetween('date', [$start->toDateString(), $start->copy()->endOfMonth()->toDateString()])
            ->orderByDesc('date')
            ->get();

        $count = fn ($items, string $status) => $items->where('status', $status)->count();

        $days = $records
            ->groupBy(fn ($r) => Carbon::parse($r->date)->toDateString())
            ->map(fn ($items, $date) => [
                'date' => $date,
                'day' => SchoolDay::nameOf(Carbon::parse($date)),
                'hadir' => $count($items, 'Hadir'),
                'sakit' => $count($items, 'Sakit'),
                'izin' => $count($items, 'Izin'),
                'alpa' => $count($items, 'Alpa'),
                'records' => $items->sortBy(fn ($r) => $r->schedule->start_time ?? '')->map(fn ($r) => [
                    'subject' => $r->schedule->subject->name ?? '-',
                    'time_slot' => $r->schedule
                        ? substr($r->schedule->start_time, 0, 5).' - '.substr($r->schedule->end_time, 0, 5)
                        : '-',
                    'status' => $r->status,
                    'method' => $r->method,
                    'check_in_time' => $r->check_in_time ? Carbon::parse($r->check_in_time)->format('H:i') : null,
                ])->values(),
            ])
            ->values();

        return response()->json([
            'status' => 'success',
            'data' => [
                'month' => $month,
                'summary' => [
                    'hadir' => $count($records, 'Hadir'),
                    'sakit' => $count($records, 'Sakit'),
                    'izin' => $count($records, 'Izin'),
                    'alpa' => $count($records, 'Alpa'),
                ],
                'days' => $days,
            ],
        ], 200);
    }

    /**
     * 4. Jadwal pelajaran mingguan kelas anak (Senin-Sabtu).
     * GET /api/parent/schedules
     */
    public function weeklySchedules(Request $request)
    {
        // ?week=YYYY-MM-DD: sertakan tanggal tiap hari di minggu itu dan libur/jam kosongnya.
        $request->validate(['week' => 'nullable|date_format:Y-m-d']);
        $week = $request->filled('week') ? SchoolDay::weekDates(Carbon::parse($request->input('week'))) : [];
        $exceptionOf = array_map(ScheduleException::lookup(...), $week);

        $student = $this->getStudentForParent($request);
        if (!$student) {
            return $this->childNotFound();
        }

        $schedules = Schedule::with(['subject', 'teacher'])
            ->where('class_id', $student->class_id)
            ->orderBy('start_time')
            ->get()
            ->groupBy('day_of_week');

        $days = collect(['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'])->map(fn ($day) => [
            'day' => $day,
            'date' => $week[$day] ?? null,
            'schedules' => ($schedules->get($day) ?? collect())->map(fn ($s) => [
                'id' => $s->id,
                'subject_name' => $s->subject->name ?? '-',
                'teacher_name' => $s->teacher->full_name ?? '-',
                'start_time' => substr($s->start_time, 0, 5),
                'end_time' => substr($s->end_time, 0, 5),
                'exception' => isset($exceptionOf[$day]) ? $exceptionOf[$day]($s)?->toApi() : null,
            ])->values(),
        ]);

        return response()->json([
            'status' => 'success',
            'data' => [
                'class' => $student->schoolClass->name ?? '-',
                'days' => $days,
            ],
        ], 200);
    }

    /**
     * 1. Monitoring Status Kehadiran Anak Hari Ini (Real-Time)
     * GET /api/parent/student-status
     */
    public function todayStatus(Request $request)
    {
        $student = $this->getStudentForParent($request);

        if (!$student) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Data anak tidak ditemukan untuk akun orang tua ini.'
            ], 404);
        }

        $date = $request->query('date', Carbon::today()->toDateString());

        // Pemetaan nama hari bahasa Indonesia
        $daysMap = [
            0 => 'Minggu',
            1 => 'Senin',
            2 => 'Selasa',
            3 => 'Rabu',
            4 => 'Kamis',
            5 => 'Jumat',
            6 => 'Sabtu',
        ];
        $dayOfWeek = $daysMap[Carbon::parse($date)->dayOfWeek];

        // Ambil jadwal pelajaran anak pada hari tersebut
        $schedules = Schedule::with(['subject', 'teacher'])
            ->where('class_id', $student->class_id)
            ->where('day_of_week', $dayOfWeek)
            ->orderBy('start_time', 'asc')
            ->get();

        // Ambil riwayat presensi anak pada tanggal tersebut
        $attendances = Attendance::where('student_id', $student->id)
            ->where('date', $date)
            ->get()
            ->keyBy('schedule_id');

        // Kehadiran guru per pelajaran (keputusan tim #3): hadir, berhalangan, atau digantikan.
        $teacherRecords = TeacherAttendance::with('substitute')
            ->where('date', $date)
            ->whereIn('schedule_id', $schedules->pluck('id'))
            ->get()
            ->keyBy('schedule_id');

        // Pelajaran yang ditiadakan (libur/jam kosong) pada tanggal itu.
        $exceptionOf = ScheduleException::lookup($date);
        $exceptions = $schedules->mapWithKeys(fn ($sch) => [$sch->id => $exceptionOf($sch)]);
        $heldSchedules = $schedules->filter(fn ($sch) => ! $exceptions->get($sch->id));

        $scheduleStatuses = $schedules->map(function ($sch) use ($attendances, $teacherRecords, $exceptions) {
            $record = $attendances->get($sch->id);
            $teacherRecord = $teacherRecords->get($sch->id);
            return [
                'schedule_id'   => $sch->id,
                'subject'       => $sch->subject->name ?? '-',
                'teacher'       => $sch->teacher->full_name ?? '-',
                'teacher_status' => $teacherRecord->status ?? TeacherAttendance::NOT_CONFIRMED,
                'substitute_teacher' => $teacherRecord?->isSubstituted() ? $teacherRecord->substitute?->full_name : null,
                'exception' => $exceptions->get($sch->id)?->toApi(),
                'time_slot'     => "{$sch->start_time} - {$sch->end_time}",
                'status'        => $record ? $record->status : Attendance::NOT_RECORDED,
                'method'        => $record ? $record->method : null,
                'check_in_time' => $record ? Carbon::parse($record->check_in_time)->format('H:i') : null,
            ];
        });

        // Kesimpulan status keseluruhan hari ini
        $overallStatus = 'Belum Hadir';
        if ($attendances->contains('status', 'Hadir')) {
            $overallStatus = 'Hadir di Sekolah';
        } elseif ($attendances->contains('status', 'Sakit')) {
            $overallStatus = 'Sakit';
        } elseif ($attendances->contains('status', 'Izin')) {
            $overallStatus = 'Izin';
        } elseif ($attendances->contains('status', 'Alpa')) {
            $overallStatus = 'Tidak Hadir (Alpa)';
        } elseif ($schedules->isEmpty()) {
            $overallStatus = 'Tidak ada pelajaran';
        } elseif ($heldSchedules->isEmpty()) {
            // Semua pelajaran ditiadakan: libur, atau semuanya jam kosong.
            $overallStatus = $exceptions->contains(fn ($e) => $e?->type === 'libur') ? 'Libur' : 'Tidak ada pelajaran';
        } elseif ($date === Carbon::today()->toDateString()
            && Carbon::now()->format('H:i:s') < $heldSchedules->min('start_time')) {
            // Belum ada catatan karena pelajaran pertama memang belum mulai,
            // bukan karena anak tidak hadir.
            $overallStatus = 'Pelajaran belum dimulai';
        }

        return response()->json([
            'status' => 'success',
            'data'   => [
                'student' => [
                    'id'         => $student->id,
                    'nis'        => $student->nis,
                    'name'       => $student->full_name,
                    'class'      => $student->schoolClass->name ?? '-',
                    'homeroom_teacher' => $student->schoolClass?->homeroomTeacher?->full_name,
                ],
                'date_info' => [
                    'date'        => $date,
                    'day'         => $dayOfWeek,
                    'live_status' => $overallStatus,
                ],
                'schedules_today' => $scheduleStatuses,
            ]
        ], 200);
    }

    /**
     * 2. Rekap Kartu Nilai Akademik Anak (Tugas, UTS, UAS)
     * GET /api/parent/student-grades
     */
    public function studentGrades(Request $request)
    {
        $student = $this->getStudentForParent($request);

        if (!$student) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Data anak tidak ditemukan untuk akun orang tua ini.'
            ], 404);
        }

        $gradesQuery = Grade::with(['subject', 'teacher'])
            ->where('student_id', $student->id)
            ->latest('assessment_date');

        if ($request->has('subject_id')) {
            $gradesQuery->where('subject_id', $request->subject_id);
        }

        if ($request->has('assessment_type')) {
            $gradesQuery->where('assessment_type', $request->assessment_type);
        }

        $grades = $gradesQuery->get();

        // Hitung rata-rata nilai per mata pelajaran
        $gradesBySubject = $grades->groupBy(fn($g) => $g->subject->name ?? 'Lainnya')->map(function ($items, $subjectName) {
            return [
                'subject_name'  => $subjectName,
                'average_score' => round($items->avg('score'), 1),
                'assessments'   => $items->map(function ($item) {
                    return [
                        'id'              => $item->id,
                        'type'            => $item->assessment_type,
                        'title'           => $item->title,
                        'score'           => (float) $item->score,
                        'teacher_notes'   => $item->teacher_notes,
                        'assessment_date' => $item->assessment_date,
                        'teacher_name'    => $item->teacher->full_name ?? '-',
                    ];
                })->values(),
            ];
        })->values();

        return response()->json([
            'status' => 'success',
            'data'   => [
                'student' => [
                    'id'    => $student->id,
                    'nis'   => $student->nis,
                    'name'  => $student->full_name,
                    'class' => $student->schoolClass->name ?? '-',
                ],
                'summary' => [
                    'total_assessments' => $grades->count(),
                    'overall_average'   => round($grades->avg('score') ?? 0, 1),
                ],
                'grades_by_subject' => $gradesBySubject,
            ]
        ], 200);
    }
}
