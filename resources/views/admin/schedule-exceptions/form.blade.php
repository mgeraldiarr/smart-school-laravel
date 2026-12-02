@extends('layouts.admin')

@php($isLibur = $type === 'libur')

@section('title', $isLibur ? 'Tambah libur' : 'Tambah jam kosong')

@section('content')
    <x-admin.page-header
        :title="$isLibur ? 'Tambah libur' : 'Tambah jam kosong'"
        :description="$isLibur
            ? 'Semua pelajaran pada rentang tanggal ini ditiadakan, untuk seluruh sekolah atau satu kelas.'
            : 'Satu pelajaran ditiadakan pada satu tanggal, misalnya karena rapat guru.'"
        :back="['href' => route('admin.schedule-exceptions.index'), 'label' => 'Libur & jam kosong']" />

    <form method="POST" action="{{ route('admin.schedule-exceptions.store') }}" class="grid gap-5 lg:grid-cols-3">
        @csrf
        <input type="hidden" name="type" value="{{ $type }}">

        <x-admin.panel class="lg:col-span-2" :title="$isLibur ? 'Data libur' : 'Data jam kosong'">
            <div class="grid gap-4 sm:grid-cols-2">
                @if ($isLibur)
                    <x-admin.field label="Tanggal mulai" name="start_date">
                        <input id="start_date" type="date" name="start_date" value="{{ old('start_date') }}" min="{{ now()->toDateString() }}" required class="field" @error('start_date') aria-invalid="true" @enderror>
                    </x-admin.field>
                    <x-admin.field label="Tanggal selesai" name="end_date">
                        <input id="end_date" type="date" name="end_date" value="{{ old('end_date') }}" min="{{ now()->toDateString() }}" required class="field" @error('end_date') aria-invalid="true" @enderror>
                    </x-admin.field>
                    <x-admin.field label="Berlaku untuk" name="class_id" class="sm:col-span-2">
                        <select id="class_id" name="class_id" class="field" @error('class_id') aria-invalid="true" @enderror>
                            <option value="">Seluruh sekolah</option>
                            @foreach ($classes as $class)
                                <option value="{{ $class->id }}" @selected((int) old('class_id') === $class->id)>Kelas {{ $class->name }}</option>
                            @endforeach
                        </select>
                    </x-admin.field>
                @else
                    <x-admin.field label="Tanggal" name="date">
                        <input id="date" type="date" name="date" value="{{ old('date') }}" min="{{ now()->toDateString() }}" required class="field" @error('date') aria-invalid="true" @enderror>
                    </x-admin.field>
                    <x-admin.field label="Pelajaran" name="schedule_id" hint="Harinya harus sama dengan tanggal yang dipilih.">
                        <select id="schedule_id" name="schedule_id" required class="field" @error('schedule_id') aria-invalid="true" @enderror>
                            <option value="">Pilih pelajaran</option>
                            @foreach ($schedules as $group => $items)
                                <optgroup label="{{ $group }}">
                                    @foreach ($items as $schedule)
                                        <option value="{{ $schedule->id }}" @selected((int) old('schedule_id') === $schedule->id)>
                                            {{ $schedule->day_of_week }} {{ substr($schedule->start_time, 0, 5) }}–{{ substr($schedule->end_time, 0, 5) }} · {{ $schedule->subject->name ?? '-' }} · {{ $schedule->teacher->full_name ?? '-' }}
                                        </option>
                                    @endforeach
                                </optgroup>
                            @endforeach
                        </select>
                    </x-admin.field>
                @endif

                <x-admin.field label="Keterangan" name="note" class="sm:col-span-2" hint="Ditampilkan ke guru dan wali murid.">
                    <input id="note" type="text" name="note" value="{{ old('note') }}" maxlength="255" required
                        placeholder="{{ $isLibur ? 'Contoh: Libur semester ganjil' : 'Contoh: Rapat guru' }}"
                        class="field" @error('note') aria-invalid="true" @enderror>
                </x-admin.field>
            </div>
        </x-admin.panel>

        <x-admin.panel title="Catatan">
            <ul class="list-disc space-y-2 pl-4 text-sm text-redup">
                <li>Pelajaran yang ditiadakan tidak bisa dimulai atau diabsen di aplikasi.</li>
                <li>Tidak ada Alpa otomatis untuk pelajaran yang ditiadakan.</li>
                <li>Pelajaran yang sudah berjalan tidak bisa ditiadakan.</li>
                @if ($isLibur)
                    <li>Pulang lebih awal hari ini? Gunakan jam kosong untuk pelajaran yang tersisa.</li>
                @endif
            </ul>
        </x-admin.panel>

        <div class="flex flex-wrap items-center gap-2 lg:col-span-3">
            <button type="submit" class="btn btn-primary">Simpan</button>
            <a href="{{ route('admin.schedule-exceptions.index') }}" class="btn btn-secondary">Batal</a>
        </div>
    </form>
@endsection
