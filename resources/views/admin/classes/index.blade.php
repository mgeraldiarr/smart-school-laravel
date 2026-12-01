@extends('layouts.admin')

@section('title', 'Kelas')

@section('content')
    <x-admin.page-header title="Kelas" :description="$classes->total() . ' kelas. Atur wali kelas di sini; kelas juga dibuat otomatis saat menambah siswa.'">
        <x-slot:actions>
            <a href="{{ route('admin.classes.create') }}" class="btn btn-primary">
                <x-icon name="plus" class="size-4" />
                Tambah kelas
            </a>
        </x-slot:actions>
    </x-admin.page-header>

    <div class="panel overflow-hidden">
        <div class="overflow-x-auto">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Kelas</th>
                        <th>Wali kelas</th>
                        <th>Siswa aktif</th>
                        <th>Jadwal</th>
                        <th><span class="sr-only">Aksi</span></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($classes as $class)
                        <tr>
                            <td class="font-semibold">{{ $class->name }}</td>
                            <td>{{ $class->homeroomTeacher->full_name ?? 'Belum ditentukan' }}</td>
                            <td class="text-redup">{{ $class->students_count }} siswa</td>
                            <td class="whitespace-nowrap text-redup">{{ $class->schedules_count }} jam/minggu</td>
                            <td class="text-right">
                                <a href="{{ route('admin.classes.edit', $class) }}" class="font-semibold text-dongker hover:underline">Ubah</a>
                            </td>
                        </tr>
                    @empty
                        <x-admin.empty-row colspan="5" title="Belum ada kelas">
                            Tambahkan kelas di sini, atau langsung lewat form siswa.
                        </x-admin.empty-row>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    {{ $classes->links('admin.partials.pagination') }}
@endsection
