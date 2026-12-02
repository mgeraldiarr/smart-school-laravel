<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ScheduleRequest;
use App\Models\Attendance;
use App\Models\Schedule;
use App\Models\ScheduleException;
use App\Models\SchoolClass;
use App\Models\TeacherAttendance;
use App\Services\NotificationService;
use App\Support\SchoolDay;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Menu web "Libur & jam kosong". Pelajaran yang ditiadakan tidak bisa dimulai
 * atau diabsen di aplikasi dan tidak menghasilkan Alpa otomatis. Guru dan wali
 * murid yang terdampak diberi tahu.
 */
class ScheduleExceptionController extends Controller
{
    public function index(): View
    {
        $exceptions = ScheduleException::with(['schoolClass', 'schedule.subject', 'schedule.schoolClass'])
            ->where('end_date', '>=', Carbon::today()->toDateString())
            ->orderBy('start_date')
            ->get();

        return view('admin.schedule-exceptions.index', compact('exceptions'));
    }

    public function create(Request $request): View
    {
        $type = $request->query('type') === 'jam_kosong' ? 'jam_kosong' : 'libur';

        return view('admin.schedule-exceptions.form', [
            'type' => $type,
            'classes' => SchoolClass::orderBy('name')->get(),
            'schedules' => $type === 'jam_kosong'
                ? Schedule::with(['schoolClass', 'subject', 'teacher'])->get()
                    ->sortBy(fn (Schedule $s) => [$s->schoolClass->name ?? '', array_search($s->day_of_week, ScheduleRequest::DAYS, true), $s->start_time])
                    ->groupBy(fn (Schedule $s) => 'Kelas '.($s->schoolClass->name ?? '-'))
                : collect(),
        ]);
    }

    public function store(Request $request, NotificationService $notifications): RedirectResponse
    {
        $today = Carbon::today()->toDateString();
        $type = $request->input('type');

        $validated = $type === 'jam_kosong'
            ? $request->validate([
                'type' => 'required|in:jam_kosong',
                'date' => "required|date_format:Y-m-d|after_or_equal:{$today}",
                'schedule_id' => 'required|exists:schedules,id',
                'note' => 'required|string|max:255',
            ], $this->messages(), ['date' => 'tanggal', 'schedule_id' => 'pelajaran', 'note' => 'keterangan'])
            : $request->validate([
                'type' => 'required|in:libur',
                'start_date' => "required|date_format:Y-m-d|after_or_equal:{$today}",
                'end_date' => 'required|date_format:Y-m-d|after_or_equal:start_date',
                'class_id' => 'nullable|exists:school_classes,id',
                'note' => 'required|string|max:255',
            ], $this->messages(), ['start_date' => 'tanggal mulai', 'end_date' => 'tanggal selesai', 'note' => 'keterangan']);

        $attributes = $type === 'jam_kosong'
            ? $this->jamKosong($validated)
            : [
                'type' => 'libur',
                'start_date' => $validated['start_date'],
                'end_date' => $validated['end_date'],
                'class_id' => $validated['class_id'] ?? null,
                'schedule_id' => null,
                'note' => $validated['note'],
            ];

        $exception = new ScheduleException($attributes);
        if ($this->anyLessonRan($exception)) {
            throw ValidationException::withMessages([
                $type === 'jam_kosong' ? 'schedule_id' : 'start_date' => $type === 'jam_kosong'
                    ? 'Pelajaran ini sudah berjalan (sudah ada presensi atau guru sudah mulai mengajar).'
                    : 'Sudah ada pelajaran yang berjalan pada rentang ini. Mulai libur dari besok, atau tandai jam kosong per pelajaran.',
            ]);
        }

        $exception->save();
        $notifications->scheduleException($exception, cancelled: false);

        return redirect()->route('admin.schedule-exceptions.index')
            ->with('success', $exception->label().' disimpan. Guru dan wali murid terkait diberi tahu.');
    }

    public function destroy(ScheduleException $scheduleException, NotificationService $notifications): RedirectResponse
    {
        if ($scheduleException->end_date->toDateString() < Carbon::today()->toDateString()) {
            return back()->with('error', 'Pengecualian yang sudah lewat tidak bisa dihapus.');
        }

        $notifications->scheduleException($scheduleException, cancelled: true);
        $scheduleException->delete();

        return redirect()->route('admin.schedule-exceptions.index')
            ->with('success', $scheduleException->label().' dibatalkan. Pelajaran berjalan sesuai jadwal.');
    }

    /** Atribut jam kosong; tanggalnya harus jatuh di hari jadwal itu. */
    private function jamKosong(array $validated): array
    {
        $schedule = Schedule::findOrFail($validated['schedule_id']);
        $date = Carbon::parse($validated['date']);
        if (! SchoolDay::isScheduledOn($schedule, $date)) {
            throw ValidationException::withMessages([
                'date' => "Pelajaran ini berlangsung hari {$schedule->day_of_week}, bukan ".SchoolDay::nameOf($date).'.',
            ]);
        }
        if (ScheduleException::for($schedule, $date)) {
            throw ValidationException::withMessages(['schedule_id' => 'Pelajaran ini sudah ditiadakan pada tanggal tersebut.']);
        }

        return [
            'type' => 'jam_kosong',
            'start_date' => $validated['date'],
            'end_date' => $validated['date'],
            'class_id' => $schedule->class_id,
            'schedule_id' => $schedule->id,
            'note' => $validated['note'],
        ];
    }

    /** Sudah ada presensi siswa atau konfirmasi guru pada pelajaran yang terdampak. */
    private function anyLessonRan(ScheduleException $exception): bool
    {
        $range = [$exception->start_date->toDateString(), $exception->end_date->toDateString()];
        $scope = function ($query) use ($exception) {
            if ($exception->schedule_id) {
                $query->where('schedule_id', $exception->schedule_id);
            } elseif ($exception->class_id) {
                $query->whereIn('schedule_id', Schedule::where('class_id', $exception->class_id)->select('id'));
            }
        };

        return Attendance::whereBetween('date', $range)->where($scope)->exists()
            || TeacherAttendance::whereBetween('date', $range)->whereNotNull('confirmed_at')->where($scope)->exists();
    }

    private function messages(): array
    {
        return [
            'after_or_equal' => ':Attribute tidak boleh sebelum hari ini.',
            'end_date.after_or_equal' => 'Tanggal selesai tidak boleh sebelum tanggal mulai.',
        ];
    }
}
