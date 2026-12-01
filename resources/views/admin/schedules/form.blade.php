@extends('layouts.admin')

@php($editing = $schedule->exists)

@section('title', $editing ? 'Ubah jadwal' : 'Tambah jadwal')

@section('content')
    <x-admin.page-header
        :title="$editing ? 'Ubah jadwal' : 'Tambah jadwal'"
        description="Satu guru tidak bisa mengajar dua kelas di jam yang sama, dan satu kelas tidak bisa punya dua pelajaran di jam yang sama."
        :back="['href' => route('admin.schedules.index'), 'label' => 'Daftar jadwal']" />

    @if ($classes->isEmpty() || $subjects->isEmpty() || $teachers->isEmpty())
        <div class="panel mb-5 p-4 text-sm">
            <p class="font-semibold">Data pendukung belum lengkap</p>
            <p class="mt-1 text-redup">
                Jadwal butuh kelas, mata pelajaran, dan guru.
                @if ($classes->isEmpty()) Kelas dibuat otomatis saat menambah <a href="{{ route('admin.students.create') }}" class="font-semibold text-dongker hover:underline">siswa</a>. @endif
                @if ($subjects->isEmpty()) Tambahkan <a href="{{ route('admin.subjects.create') }}" class="font-semibold text-dongker hover:underline">mata pelajaran</a>. @endif
                @if ($teachers->isEmpty()) Tambahkan <a href="{{ route('admin.teachers.create') }}" class="font-semibold text-dongker hover:underline">guru</a>. @endif
            </p>
        </div>
    @endif

    <form method="POST" action="{{ $editing ? route('admin.schedules.update', $schedule) : route('admin.schedules.store') }}" class="grid gap-5 lg:grid-cols-3">
        @csrf
        @if ($editing) @method('PUT') @endif

        <x-admin.panel class="lg:col-span-2" title="Data jadwal">
            <div class="grid gap-4 sm:grid-cols-2">
                <x-admin.field label="Kelas" name="class_id">
                    <select id="class_id" name="class_id" required class="field" @error('class_id') aria-invalid="true" @enderror>
                        <option value="">Pilih kelas</option>
                        @foreach ($classes as $class)
                            <option value="{{ $class->id }}" @selected((int) old('class_id', $schedule->class_id) === $class->id)>Kelas {{ $class->name }}</option>
                        @endforeach
                    </select>
                </x-admin.field>

                <x-admin.field label="Mata pelajaran" name="subject_id">
                    <select id="subject_id" name="subject_id" required class="field" @error('subject_id') aria-invalid="true" @enderror>
                        <option value="">Pilih mata pelajaran</option>
                        @foreach ($subjects as $subject)
                            <option value="{{ $subject->id }}" @selected((int) old('subject_id', $schedule->subject_id) === $subject->id)>{{ $subject->name }} ({{ $subject->code }})</option>
                        @endforeach
                    </select>
                </x-admin.field>

                <x-admin.field label="Guru" name="teacher_id" class="sm:col-span-2">
                    <select id="teacher_id" name="teacher_id" required class="field" @error('teacher_id') aria-invalid="true" @enderror>
                        <option value="">Pilih guru</option>
                        @foreach ($teachers as $teacher)
                            <option value="{{ $teacher->id }}" @selected((int) old('teacher_id', $schedule->teacher_id) === $teacher->id)>
                                {{ $teacher->full_name }} · {{ $teacher->nuptk }}{{ $teacher->user?->is_active === false ? ' (nonaktif)' : '' }}
                            </option>
                        @endforeach
                    </select>
                </x-admin.field>

                <x-admin.field label="Hari" name="day_of_week">
                    <select id="day_of_week" name="day_of_week" required class="field" @error('day_of_week') aria-invalid="true" @enderror>
                        @foreach ($days as $day)
                            <option value="{{ $day }}" @selected(old('day_of_week', $schedule->day_of_week) === $day)>{{ $day }}</option>
                        @endforeach
                    </select>
                </x-admin.field>

                <div class="grid grid-cols-2 gap-3">
                    <x-admin.field label="Jam mulai" name="start_time">
                        <input id="start_time" type="time" name="start_time" value="{{ old('start_time', $schedule->start_time ? substr($schedule->start_time, 0, 5) : '') }}" required class="field" @error('start_time') aria-invalid="true" @enderror>
                    </x-admin.field>
                    <x-admin.field label="Jam selesai" name="end_time">
                        <input id="end_time" type="time" name="end_time" value="{{ old('end_time', $schedule->end_time ? substr($schedule->end_time, 0, 5) : '') }}" required class="field" @error('end_time') aria-invalid="true" @enderror>
                    </x-admin.field>
                </div>
            </div>
        </x-admin.panel>

        <x-admin.panel title="Catatan">
            <ul class="list-disc space-y-2 pl-4 text-sm text-redup">
                <li>Guru hanya bisa memindai wajah siswa selama jam pelajaran ini.</li>
                <li>Jadwal langsung muncul di aplikasi guru pada hari tersebut.</li>
                @if ($editing && $schedule->attendances_count > 0)
                    <li>Jadwal ini sudah punya {{ $schedule->attendances_count }} catatan presensi, jadi tidak bisa dihapus.</li>
                @endif
            </ul>
        </x-admin.panel>

        <div class="flex flex-wrap items-center gap-2 lg:col-span-3">
            <button type="submit" class="btn btn-primary">{{ $editing ? 'Simpan perubahan' : 'Tambah jadwal' }}</button>
            <a href="{{ route('admin.schedules.index') }}" class="btn btn-secondary">Batal</a>
        </div>
    </form>

    @if ($editing && $schedule->attendances_count === 0)
        <section class="panel mt-8 flex flex-col gap-4 border-alpa/25 p-5 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h2 class="font-bold text-alpa">Hapus jadwal</h2>
                <p class="mt-0.5 text-sm text-redup">Hanya bisa untuk jadwal yang belum punya data presensi.</p>
            </div>
            <form method="POST" action="{{ route('admin.schedules.destroy', $schedule) }}" data-confirm="Hapus jadwal ini?">
                @csrf
                @method('DELETE')
                <button type="submit" class="btn btn-danger">Hapus jadwal</button>
            </form>
        </section>
    @endif
@endsection
