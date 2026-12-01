<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Schedule;
use App\Models\Teacher;
use App\Models\TeacherAttendance;
use App\Services\NotificationService;
use App\Support\SchoolDay;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Laporan guru berhalangan dari aplikasi. Admin menunjuk guru pengganti;
 * pengganti dan wali murid kelas itu menerima notifikasi.
 */
class SubstitutionController extends Controller
{
    public function index(): View
    {
        $reports = TeacherAttendance::with(['schedule.subject', 'schedule.schoolClass', 'teacher', 'substitute'])
            ->whereIn('status', ['Berhalangan', 'Digantikan'])
            ->where('date', '>=', Carbon::today()->toDateString())
            ->get()
            ->sortBy(fn (TeacherAttendance $r) => $r->date.' '.$r->schedule->start_time)
            ->values();

        return view('admin.substitutions.index', compact('reports'));
    }

    public function edit(TeacherAttendance $substitution): View
    {
        $substitution->load(['schedule.subject', 'schedule.schoolClass', 'teacher', 'substitute']);

        $teachers = Teacher::with('user')
            ->whereKeyNot($substitution->teacher_id)
            ->orderBy('full_name')
            ->get()
            ->map(fn (Teacher $t) => [
                'teacher' => $t,
                'clash' => $this->clashFor($t, $substitution),
            ]);

        return view('admin.substitutions.form', ['report' => $substitution, 'teachers' => $teachers]);
    }

    public function update(Request $request, TeacherAttendance $substitution, NotificationService $notifications): RedirectResponse
    {
        $validated = $request->validate([
            'substitute_teacher_id' => 'required|exists:teachers,id',
        ], [
            'substitute_teacher_id.required' => 'Pilih guru pengganti.',
        ]);
        $substitution->load(['schedule', 'teacher']);
        $substitute = Teacher::findOrFail($validated['substitute_teacher_id']);

        $error = match (true) {
            $substitution->isStarted() => 'Pelajaran ini sudah dimulai, jadi pengganti tidak bisa ditunjuk.',
            (int) $substitute->id === (int) $substitution->teacher_id => 'Guru pengganti harus guru lain.',
            default => $this->clashFor($substitute, $substitution),
        };
        if ($error) {
            throw ValidationException::withMessages(['substitute_teacher_id' => $error]);
        }

        $changed = (int) $substitution->substitute_teacher_id !== (int) $substitute->id;
        $substitution->update(['status' => 'Digantikan', 'substitute_teacher_id' => $substitute->id]);
        if ($changed) {
            $notifications->substituteAssigned($substitution->fresh());
        }

        return redirect()->route('admin.substitutions.index')
            ->with('success', "{$substitute->full_name} ditunjuk sebagai guru pengganti.");
    }

    /** Pesan bila guru ini sudah mengajar di jam yang bertabrakan pada tanggal itu. */
    private function clashFor(Teacher $teacher, TeacherAttendance $report): ?string
    {
        $lesson = $report->schedule;
        $day = SchoolDay::nameOf(Carbon::parse($report->date));
        $overlaps = fn ($q) => $q->where('start_time', '<', $lesson->end_time)->where('end_time', '>', $lesson->start_time);

        $own = Schedule::where('teacher_id', $teacher->id)
            ->where('day_of_week', $day)
            ->whereKeyNot($lesson->id)
            ->where($overlaps)
            ->exists();

        $substituting = TeacherAttendance::where('date', $report->date)
            ->where('substitute_teacher_id', $teacher->id)
            ->whereKeyNot($report->id)
            ->whereHas('schedule', $overlaps)
            ->exists();

        return $own || $substituting ? "{$teacher->full_name} sudah mengajar di jam yang sama." : null;
    }
}
