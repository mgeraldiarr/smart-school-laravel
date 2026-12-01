@extends('layouts.admin')

@section('title', 'Mata pelajaran')

@section('content')
    <x-admin.page-header title="Mata pelajaran" :description="$subjects->total() . ' mata pelajaran. Dipakai saat membuat jadwal dan nilai.'">
        <x-slot:actions>
            <a href="{{ route('admin.subjects.create') }}" class="btn btn-primary">
                <x-icon name="plus" class="size-4" />
                Tambah mata pelajaran
            </a>
        </x-slot:actions>
    </x-admin.page-header>

    <div class="panel overflow-hidden">
        <div class="overflow-x-auto">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Nama</th>
                        <th>Kode</th>
                        <th>Jadwal</th>
                        <th><span class="sr-only">Aksi</span></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($subjects as $subject)
                        <tr>
                            <td class="font-semibold">{{ $subject->name }}</td>
                            <td class="text-redup">{{ $subject->code }}</td>
                            <td class="whitespace-nowrap text-redup">{{ $subject->schedules_count }} jam/minggu</td>
                            <td class="text-right">
                                <a href="{{ route('admin.subjects.edit', $subject) }}" class="font-semibold text-dongker hover:underline">Ubah</a>
                            </td>
                        </tr>
                    @empty
                        <x-admin.empty-row colspan="4" title="Belum ada mata pelajaran">
                            Tambahkan mata pelajaran sebelum membuat jadwal.
                        </x-admin.empty-row>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    {{ $subjects->links('admin.partials.pagination') }}
@endsection
