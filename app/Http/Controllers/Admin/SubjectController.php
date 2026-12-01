<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SubjectRequest;
use App\Models\Grade;
use App\Models\Subject;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class SubjectController extends Controller
{
    public function index(): View
    {
        $subjects = Subject::withCount('schedules')->orderBy('name')->paginate(30);

        return view('admin.subjects.index', compact('subjects'));
    }

    public function create(): View
    {
        return view('admin.subjects.form', ['subject' => new Subject()]);
    }

    public function store(SubjectRequest $request): RedirectResponse
    {
        $subject = Subject::create($request->validated());

        return redirect()->route('admin.subjects.index')
            ->with('success', "{$subject->name} ditambahkan.");
    }

    public function edit(Subject $subject): View
    {
        return view('admin.subjects.form', ['subject' => $subject]);
    }

    public function update(SubjectRequest $request, Subject $subject): RedirectResponse
    {
        $subject->update($request->validated());

        return redirect()->route('admin.subjects.index')
            ->with('success', "Perubahan {$subject->name} disimpan.");
    }

    public function destroy(Subject $subject): RedirectResponse
    {
        // Menghapus mapel ikut menghapus jadwal & nilainya (cascade), jadi ditolak.
        if ($subject->schedules()->exists() || Grade::where('subject_id', $subject->id)->exists()) {
            return back()->with('error', "{$subject->name} masih dipakai di jadwal atau nilai, jadi tidak bisa dihapus.");
        }

        $subject->delete();

        return redirect()->route('admin.subjects.index')
            ->with('success', "{$subject->name} dihapus.");
    }
}
