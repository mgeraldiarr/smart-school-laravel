<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SchoolClassRequest;
use App\Models\SchoolClass;
use App\Models\Teacher;
use App\Services\NotificationService;
use App\Services\StudentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/** Kelas (rombel) dan wali kelasnya. */
class SchoolClassController extends Controller
{
    public function index(): View
    {
        $classes = SchoolClass::with('homeroomTeacher')
            ->withCount(['students' => fn ($q) => $q->where('is_active', true), 'schedules'])
            ->orderBy('name')
            ->paginate(30);

        return view('admin.classes.index', compact('classes'));
    }

    public function create(): View
    {
        return $this->form(new SchoolClass());
    }

    public function store(SchoolClassRequest $request): RedirectResponse
    {
        $class = SchoolClass::create($request->validated() + [
            'academic_year' => StudentService::DEFAULT_ACADEMIC_YEAR,
        ]);
        $this->notifyHomeroom($class, null);

        return redirect()->route('admin.classes.index')->with('success', "Kelas {$class->name} ditambahkan.");
    }

    public function edit(SchoolClass $class): View
    {
        return $this->form($class);
    }

    public function update(SchoolClassRequest $request, SchoolClass $class): RedirectResponse
    {
        $previous = $class->homeroom_teacher_id;
        $class->update($request->validated());
        $this->notifyHomeroom($class, $previous);

        return redirect()->route('admin.classes.index')->with('success', "Perubahan kelas {$class->name} disimpan.");
    }

    public function destroy(SchoolClass $class): RedirectResponse
    {
        // Siswa, jadwal, dan nilai ikut terhapus (cascade) bila kelas dihapus.
        if ($class->students()->exists() || $class->schedules()->exists()) {
            return back()->with('error', "Kelas {$class->name} masih punya siswa atau jadwal, jadi tidak bisa dihapus.");
        }

        $class->delete();

        return redirect()->route('admin.classes.index')->with('success', "Kelas {$class->name} dihapus.");
    }

    /** Beri tahu guru yang baru ditetapkan sebagai wali kelas. */
    private function notifyHomeroom(SchoolClass $class, ?int $previousTeacherId): void
    {
        $teacherId = $class->homeroom_teacher_id;
        if ($teacherId && (int) $teacherId !== (int) $previousTeacherId) {
            app(NotificationService::class)->homeroomAssigned($class, Teacher::findOrFail($teacherId));
        }
    }

    private function form(SchoolClass $class): View
    {
        return view('admin.classes.form', [
            'class' => $class,
            'teachers' => Teacher::with('homeroomClass')->orderBy('full_name')->get(),
        ]);
    }
}
