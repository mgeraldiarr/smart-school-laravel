@extends('layouts.admin')

@php($lesson = $report->schedule)

@section('title', 'Tunjuk guru pengganti')

@section('content')
    <x-admin.page-header
        title="Tunjuk guru pengganti"
        description="Guru yang sudah mengajar di jam yang sama tidak bisa dipilih."
        :back="['href' => route('admin.substitutions.index'), 'label' => 'Guru berhalangan']" />

    <form method="POST" action="{{ route('admin.substitutions.update', $report) }}" class="grid gap-5 lg:grid-cols-3">
        @csrf
        @method('PUT')

        <x-admin.panel class="lg:col-span-2" title="Guru pengganti">
            <x-admin.field label="Guru" name="substitute_teacher_id">
                <select id="substitute_teacher_id" name="substitute_teacher_id" required class="field" @error('substitute_teacher_id') aria-invalid="true" @enderror>
                    <option value="">Pilih guru pengganti</option>
                    @foreach ($teachers as ['teacher' => $teacher, 'clash' => $clash])
                        <option value="{{ $teacher->id }}"
                            @selected((int) old('substitute_teacher_id', $report->substitute_teacher_id) === $teacher->id)
                            @disabled($clash || $teacher->user?->is_active === false)>
                            {{ $teacher->full_name }} · {{ $teacher->nuptk }}{{ $clash ? ' (mengajar di jam ini)' : '' }}{{ $teacher->user?->is_active === false ? ' (nonaktif)' : '' }}
                        </option>
                    @endforeach
                </select>
            </x-admin.field>
        </x-admin.panel>

        <x-admin.panel title="Pelajaran">
            <dl class="space-y-2 text-sm">
                <div><dt class="text-redup">Tanggal</dt><dd class="font-semibold">{{ \Carbon\Carbon::parse($report->date)->locale('id')->translatedFormat('l, j F Y') }}</dd></div>
                <div><dt class="text-redup">Jam</dt><dd class="font-semibold">{{ substr($lesson->start_time, 0, 5) }}–{{ substr($lesson->end_time, 0, 5) }}</dd></div>
                <div><dt class="text-redup">Pelajaran</dt><dd class="font-semibold">{{ $lesson->subject->name ?? '-' }} · Kelas {{ $lesson->schoolClass->name ?? '-' }}</dd></div>
                <div><dt class="text-redup">Guru berhalangan</dt><dd class="font-semibold">{{ $report->teacher->full_name ?? '-' }}</dd></div>
                <div><dt class="text-redup">Alasan</dt><dd class="font-semibold">{{ $report->reason }}{{ $report->note ? ' — '.$report->note : '' }}</dd></div>
            </dl>
        </x-admin.panel>

        <div class="flex flex-wrap items-center gap-2 lg:col-span-3">
            <button type="submit" class="btn btn-primary">Simpan pengganti</button>
            <a href="{{ route('admin.substitutions.index') }}" class="btn btn-secondary">Batal</a>
        </div>
    </form>
@endsection
