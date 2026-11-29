<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ScheduleRequest;
use App\Models\Schedule;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\Teacher;
use App\Services\NotificationService;
use App\Support\SchoolDay;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Jadwal pelajaran mingguan. Hanya admin yang mengatur; guru melihat
 * jadwalnya sendiri di aplikasi (GET /api/teacher/schedules).
 */
class ScheduleController extends Controller
{
    public function __construct(private readonly NotificationService $notifications)
    {
    }

    public function index(Request $request): View
    {
        $day = in_array($request->query('hari'), ScheduleRequest::DAYS, true) ? $request->query('hari') : null;
        $classId = $request->integer('kelas') ?: null;
        $teacherId = $request->integer('guru') ?: null;

        $schedules = Schedule::with(['schoolClass', 'subject', 'teacher'])
            ->when($day, fn ($q) => $q->where('day_of_week', $day))
            ->when($classId, fn ($q) => $q->where('class_id', $classId))
            ->when($teacherId, fn ($q) => $q->where('teacher_id', $teacherId))
            ->orderByRaw($this->dayOrder())
            ->orderBy('start_time')
            ->paginate(30)
            ->withQueryString();

        return view('admin.schedules.index', [
            'schedules' => $schedules,
            'days' => ScheduleRequest::DAYS,
            'classes' => SchoolClass::orderBy('name')->get(),
            'teachers' => Teacher::orderBy('full_name')->get(),
            'day' => $day,
            'classId' => $classId,
            'teacherId' => $teacherId,
        ]);
    }

    public function create(): View
    {
        // Hari default = hari ini (bila hari sekolah), memudahkan uji coba.
        $today = SchoolDay::nameOf(now());

        return $this->form(new Schedule([
            'day_of_week' => in_array($today, ScheduleRequest::DAYS, true) ? $today : 'Senin',
        ]));
    }

    public function store(ScheduleRequest $request): RedirectResponse
    {
        $schedule = Schedule::create($request->scheduleData())->load(['schoolClass', 'subject', 'teacher']);
        $this->notifications->scheduleChanged($schedule, $schedule->teacher, 'created');

        return redirect()->route('admin.schedules.index')
            ->with('success', "Jadwal {$schedule->subject->name} kelas {$schedule->schoolClass->name} ditambahkan.");
    }

    public function edit(Schedule $schedule): View
    {
        return $this->form($schedule->loadCount('attendances'));
    }

    public function update(ScheduleRequest $request, Schedule $schedule): RedirectResponse
    {
        $before = (clone $schedule)->load(['schoolClass', 'subject', 'teacher']);
        $schedule->fill($request->scheduleData());
        $changed = $schedule->isDirty();
        $schedule->save();
        $schedule->load(['schoolClass', 'subject', 'teacher']);

        // Pindah guru: guru lama kehilangan jadwal, guru baru mendapatkannya.
        if ((int) $before->teacher_id !== (int) $schedule->teacher_id) {
            $this->notifications->scheduleChanged($before, $before->teacher, 'removed');
            $this->notifications->scheduleChanged($schedule, $schedule->teacher, 'created');
        } elseif ($changed) {
            $this->notifications->scheduleChanged($schedule, $schedule->teacher, 'updated');
        }

        return redirect()->route('admin.schedules.index')->with('success', 'Perubahan jadwal disimpan.');
    }

    public function destroy(Schedule $schedule): RedirectResponse
    {
        // Menghapus jadwal ikut menghapus presensinya (cascade), jadi ditolak.
        if ($schedule->attendances()->exists()) {
            return back()->with('error', 'Jadwal ini sudah punya data presensi, jadi tidak bisa dihapus. Ubah jadwalnya saja.');
        }

        $schedule->load(['schoolClass', 'subject', 'teacher'])->delete();
        $this->notifications->scheduleChanged($schedule, $schedule->teacher, 'removed');

        return redirect()->route('admin.schedules.index')->with('success', 'Jadwal dihapus.');
    }

    private function form(Schedule $schedule): View
    {
        return view('admin.schedules.form', [
            'schedule' => $schedule,
            'days' => ScheduleRequest::DAYS,
            'classes' => SchoolClass::orderBy('name')->get(),
            'subjects' => Subject::orderBy('name')->get(),
            'teachers' => Teacher::with('user')->orderBy('full_name')->get(),
        ]);
    }

    /** Urut Senin..Sabtu (bukan alfabet); jalan di MySQL dan SQLite. */
    private function dayOrder(): string
    {
        $cases = collect(ScheduleRequest::DAYS)
            ->map(fn ($day, $i) => "WHEN '{$day}' THEN {$i}")
            ->implode(' ');

        return "CASE day_of_week {$cases} END";
    }
}
