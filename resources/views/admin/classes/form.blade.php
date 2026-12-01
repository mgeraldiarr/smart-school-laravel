@extends('layouts.admin')

@php($editing = $class->exists)

@section('title', $editing ? 'Ubah kelas' : 'Tambah kelas')

@section('content')
    <x-admin.page-header
        :title="$editing ? 'Kelas ' . $class->name : 'Tambah kelas'"
        description="Satu guru hanya bisa menjadi wali untuk satu kelas."
        :back="['href' => route('admin.classes.index'), 'label' => 'Daftar kelas']" />

    <form method="POST" action="{{ $editing ? route('admin.classes.update', $class) : route('admin.classes.store') }}" class="grid gap-5 lg:grid-cols-3">
        @csrf
        @if ($editing) @method('PUT') @endif

        <x-admin.panel class="lg:col-span-2" title="Data kelas">
            <div class="grid gap-4 sm:grid-cols-2">
                <x-admin.field label="Nama kelas" name="name" hint="Contoh: 8-A">
                    <input id="name" name="name" value="{{ old('name', $class->name) }}" required class="field uppercase" @error('name') aria-invalid="true" @enderror>
                </x-admin.field>

                <x-admin.field label="Tingkat" name="grade" hint="Contoh: 8">
                    <input id="grade" name="grade" value="{{ old('grade', $class->grade) }}" required inputmode="numeric" class="field" @error('grade') aria-invalid="true" @enderror>
                </x-admin.field>

                <x-admin.field label="Wali kelas" name="homeroom_teacher_id" class="sm:col-span-2">
                    <select id="homeroom_teacher_id" name="homeroom_teacher_id" class="field" @error('homeroom_teacher_id') aria-invalid="true" @enderror>
                        <option value="">Belum ditentukan</option>
                        @foreach ($teachers as $teacher)
                            @php($elsewhere = $teacher->homeroomClass && $teacher->homeroomClass->id !== $class->id)
                            <option value="{{ $teacher->id }}" @selected((int) old('homeroom_teacher_id', $class->homeroom_teacher_id) === $teacher->id)>
                                {{ $teacher->full_name }}{{ $elsewhere ? ' (wali kelas ' . $teacher->homeroomClass->name . ')' : '' }}
                            </option>
                        @endforeach
                    </select>
                </x-admin.field>
            </div>
        </x-admin.panel>

        <div class="flex flex-wrap items-center gap-2 lg:col-span-3">
            <button type="submit" class="btn btn-primary">{{ $editing ? 'Simpan perubahan' : 'Tambah kelas' }}</button>
            <a href="{{ route('admin.classes.index') }}" class="btn btn-secondary">Batal</a>
        </div>
    </form>

    @if ($editing)
        <section class="panel mt-8 flex flex-col gap-4 border-alpa/25 p-5 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h2 class="font-bold text-alpa">Hapus kelas</h2>
                <p class="mt-0.5 text-sm text-redup">Hanya bisa untuk kelas tanpa siswa dan tanpa jadwal.</p>
            </div>
            <form method="POST" action="{{ route('admin.classes.destroy', $class) }}" data-confirm="Hapus kelas {{ $class->name }}?">
                @csrf
                @method('DELETE')
                <button type="submit" class="btn btn-danger">Hapus kelas</button>
            </form>
        </section>
    @endif
@endsection
