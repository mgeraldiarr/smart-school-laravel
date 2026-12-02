<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\Schedule;
use App\Models\Student;
use App\Models\TeacherAttendance;
use App\Support\SchoolDay;
use Carbon\Carbon;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Riwayat presensi guru: pertemuan (jadwal + tanggal) yang sudah berjalan,
 * terbaru dulu. Pertemuan = ada presensi siswa, atau guru sudah konfirmasi
 * mulai mengajar. Detailnya dibuka lewat GET /teacher/attendance/session?date=
 * (tanggal lampau hanya bisa dilihat).
 */
class AttendanceHistoryController extends Controller
{
    private const PER_PAGE = 20;

    // GET /api/teacher/attendance/history?schedule_id=&page=
    public function index(Request $request)
    {
        $validated = $request->validate([
            'schedule_id' => 'nullable|integer',
            'page' => 'nullable|integer|min:1',
        ]);
        $teacher = $request->user()->teacher;
        if (! $teacher) {
            throw new HttpResponseException(response()->json(['status' => 'error', 'message' => 'Data profil guru tidak ditemukan.'], 404));
        }
        $today = Carbon::today()->toDateString();

        // Jadwal milik guru ini, ditambah pertemuan yang ia ajar sebagai pengganti.
        $ownIds = Schedule::where('teacher_id', $teacher->id)->pluck('id');
        $substitutions = TeacherAttendance::where('substitute_teacher_id', $teacher->id)
            ->where('status', 'Digantikan')
            ->where('date', '<=', $today)
            ->get(['schedule_id', 'date']);
        $scheduleIds = $ownIds->merge($substitutions->pluck('schedule_id'))->unique();
        if (! empty($validated['schedule_id'])) {
            $scheduleIds = $scheduleIds->intersect([(int) $validated['schedule_id']]);
        }

        $substituteKeys = $substitutions->map(fn ($r) => $r->schedule_id.'|'.$r->date)->flip();
        $isMine = fn (int $scheduleId, string $date) => $ownIds->contains($scheduleId)
            || $substituteKeys->has($scheduleId.'|'.$date);

        // Semua pasangan (jadwal, tanggal) yang berjalan.
        $fromStudents = Attendance::whereIn('schedule_id', $scheduleIds)
            ->where('date', '<=', $today)
            ->select('schedule_id', 'date')->distinct()->get();
        $fromTeacher = TeacherAttendance::whereIn('schedule_id', $scheduleIds)
            ->where('date', '<=', $today)
            ->whereNotNull('confirmed_at')
            ->get(['schedule_id', 'date']);

        $meetings = $fromStudents->concat($fromTeacher)
            ->map(fn ($r) => ['schedule_id' => (int) $r->schedule_id, 'date' => substr((string) $r->date, 0, 10)])
            ->filter(fn ($m) => $isMine($m['schedule_id'], $m['date']))
            ->unique(fn ($m) => $m['schedule_id'].'|'.$m['date'])
            ->sortByDesc(fn ($m) => $m['date'])
            ->values();

        $page = (int) ($validated['page'] ?? 1);
        $slice = $meetings->forPage($page, self::PER_PAGE)->values();
        $paginator = new LengthAwarePaginator($slice, $meetings->count(), self::PER_PAGE, $page);

        return response()->json([
            'status' => 'success',
            'data' => [
                'items' => $this->describe($slice, $teacher->id),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'total' => $paginator->total(),
                ],
            ],
        ], 200);
    }

    private function describe($slice, int $teacherId): array
    {
        $schedules = Schedule::with(['subject', 'schoolClass', 'teacher'])
            ->whereIn('id', $slice->pluck('schedule_id'))->get()->keyBy('id');
        $classSizes = Student::where('is_active', true)
            ->whereIn('class_id', $schedules->pluck('class_id'))
            ->selectRaw('class_id, count(*) as total')->groupBy('class_id')
            ->pluck('total', 'class_id');

        return $slice->map(function (array $m) use ($schedules, $classSizes, $teacherId) {
            $schedule = $schedules->get($m['schedule_id']);
            $record = TeacherAttendance::with('substitute')
                ->where('schedule_id', $m['schedule_id'])->where('date', $m['date'])->first();
            $statuses = Attendance::where('schedule_id', $m['schedule_id'])->where('date', $m['date'])->pluck('status');
            $isSubstitute = (int) $schedule->teacher_id !== $teacherId;
            $handedOver = ! $isSubstitute && $record?->isSubstituted();

            return [
                'schedule_id' => $schedule->id,
                'date' => $m['date'],
                'day' => SchoolDay::nameOf(Carbon::parse($m['date'])),
                'subject_name' => $schedule->subject->name ?? '-',
                'class_name' => $schedule->schoolClass->name ?? '-',
                'class_id' => $schedule->class_id,
                'subject_id' => $schedule->subject_id,
                'start_time' => substr($schedule->start_time, 0, 5),
                'end_time' => substr($schedule->end_time, 0, 5),
                'is_substitute' => $isSubstitute,
                'original_teacher_name' => $isSubstitute ? ($schedule->teacher->full_name ?? '-') : null,
                'substitute_teacher_name' => $handedOver ? $record->substitute?->full_name : null,
                'teacher_attendance_status' => $record->status ?? TeacherAttendance::NOT_CONFIRMED,
                // Pertemuan yang diajar pengganti tidak bisa dibuka guru pemilik (403).
                'can_open' => ! $handedOver,
                'summary' => AttendanceController::summaryOf($statuses, (int) $classSizes->get($schedule->class_id, 0)),
            ];
        })->all();
    }
}
