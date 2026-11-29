@extends('layouts.admin')

@section('title', 'Jadwal')

@section('content')
    <x-admin.page-header title="Jadwal pelajaran" :description="$schedules->total() . ' jadwal. Guru melihat jadwalnya sendiri di aplikasi; hanya admin yang bisa mengubahnya.'">
        <x-slot:actions>
            <a href="{{ route('admin.schedules.create') }}" class="btn btn-primary">
                <x-icon name="plus" class="size-4" />
                Tambah jadwal
            </a>
        </x-slot:actions>
    </x-admin.page-header>

    <div class="panel overflow-hidden">
        <form method="GET" class="flex flex-wrap gap-2 border-b border-garis p-3">
            <label for="hari" class="sr-only">Hari</label>
            <select id="hari" name="hari" class="field w-36" data-auto-submit>
                <option value="">Semua hari</option>
                @foreach ($days as $option)
                    <option value="{{ $option }}" @selected($day === $option)>{{ $option }}</option>
                @endforeach
            </select>

            <label for="kelas" class="sr-only">Kelas</label>
            <select id="kelas" name="kelas" class="field w-40" data-auto-submit>
                <option value="">Semua kelas</option>
                @foreach ($classes as $class)
                    <option value="{{ $class->id }}" @selected($classId === $class->id)>Kelas {{ $class->name }}</option>
                @endforeach
            </select>

            <label for="guru" class="sr-only">Guru</label>
            <select id="guru" name="guru" class="field w-56" data-auto-submit>
                <option value="">Semua guru</option>
                @foreach ($teachers as $teacher)
                    <option value="{{ $teacher->id }}" @selected($teacherId === $teacher->id)>{{ $teacher->full_name }}</option>
                @endforeach
            </select>

            <noscript><button type="submit" class="btn btn-secondary">Terapkan</button></noscript>
            @if ($day || $classId || $teacherId)
                <a href="{{ route('admin.schedules.index') }}" class="btn btn-secondary">Reset</a>
            @endif
        </form>

        <div class="overflow-x-auto">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Hari</th>
                        <th>Jam</th>
                        <th>Kelas</th>
                        <th>Mata pelajaran</th>
                        <th>Guru</th>
                        <th><span class="sr-only">Aksi</span></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($schedules as $schedule)
                        <tr>
                            <td class="font-semibold">{{ $schedule->day_of_week }}</td>
                            <td class="whitespace-nowrap">{{ substr($schedule->start_time, 0, 5) }}–{{ substr($schedule->end_time, 0, 5) }}</td>
                            <td>{{ $schedule->schoolClass->name ?? '-' }}</td>
                            <td>{{ $schedule->subject->name ?? '-' }}</td>
                            <td>{{ $schedule->teacher->full_name ?? '-' }}</td>
                            <td class="text-right">
                                <a href="{{ route('admin.schedules.edit', $schedule) }}" class="font-semibold text-dongker hover:underline">Ubah</a>
                            </td>
                        </tr>
                    @empty
                        @if ($day || $classId || $teacherId)
                            <x-admin.empty-row colspan="6" title="Tidak ada jadwal yang cocok">
                                Coba saring dengan hari, kelas, atau guru lain.
                            </x-admin.empty-row>
                        @else
                            <x-admin.empty-row colspan="6" title="Belum ada jadwal">
                                Tambahkan jadwal agar guru bisa memulai presensi di aplikasi.
                            </x-admin.empty-row>
                        @endif
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    {{ $schedules->links('admin.partials.pagination') }}
@endsection
