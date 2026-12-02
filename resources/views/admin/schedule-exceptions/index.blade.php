@extends('layouts.admin')

@section('title', 'Libur & jam kosong')

@section('content')
    <x-admin.page-header title="Libur & jam kosong" description="Pelajaran yang ditiadakan tidak bisa dimulai atau diabsen di aplikasi dan tidak menghasilkan Alpa otomatis. Guru dan wali murid yang terdampak diberi tahu.">
        <x-slot:actions>
            <a href="{{ route('admin.schedule-exceptions.create', ['type' => 'libur']) }}" class="btn btn-primary">
                <x-icon name="plus" class="size-4" />
                Tambah libur
            </a>
            <a href="{{ route('admin.schedule-exceptions.create', ['type' => 'jam_kosong']) }}" class="btn btn-secondary">
                <x-icon name="plus" class="size-4" />
                Tambah jam kosong
            </a>
        </x-slot:actions>
    </x-admin.page-header>

    <div class="panel overflow-hidden">
        <div class="overflow-x-auto">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Tanggal</th>
                        <th>Jenis</th>
                        <th>Berlaku untuk</th>
                        <th>Keterangan</th>
                        <th><span class="sr-only">Aksi</span></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($exceptions as $exception)
                        <tr>
                            <td class="whitespace-nowrap font-semibold">
                                {{ $exception->start_date->locale('id')->translatedFormat('D, j M Y') }}
                                @unless ($exception->start_date->equalTo($exception->end_date))
                                    – {{ $exception->end_date->locale('id')->translatedFormat('D, j M Y') }}
                                @endunless
                            </td>
                            <td>{{ $exception->type === 'libur' ? 'Libur' : 'Jam kosong' }}</td>
                            <td>
                                @if ($exception->schedule)
                                    {{ $exception->schedule->subject->name ?? '-' }} · Kelas {{ $exception->schedule->schoolClass->name ?? '-' }}
                                    <span class="block text-sm text-redup">{{ substr($exception->schedule->start_time, 0, 5) }}–{{ substr($exception->schedule->end_time, 0, 5) }}</span>
                                @elseif ($exception->schoolClass)
                                    Kelas {{ $exception->schoolClass->name }}
                                @else
                                    Seluruh sekolah
                                @endif
                            </td>
                            <td>{{ $exception->note }}</td>
                            <td class="text-right">
                                <form method="POST" action="{{ route('admin.schedule-exceptions.destroy', $exception) }}" data-confirm="Batalkan {{ $exception->type === 'libur' ? 'libur' : 'jam kosong' }} ini? Guru dan wali murid akan diberi tahu.">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="font-semibold text-alpa hover:underline">Batalkan</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <x-admin.empty-row colspan="5" title="Belum ada libur atau jam kosong">
                            Tambahkan libur (rentang tanggal) atau jam kosong (satu pelajaran) yang akan datang.
                        </x-admin.empty-row>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
@endsection
