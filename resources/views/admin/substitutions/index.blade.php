@extends('layouts.admin')

@section('title', 'Guru berhalangan')

@section('content')
    <x-admin.page-header title="Guru berhalangan" description="Laporan dari aplikasi guru untuk hari ini dan seterusnya. Tunjuk guru pengganti agar pelajaran tetap berjalan; pengganti dan wali murid kelas itu akan diberi tahu." />

    <div class="panel overflow-hidden">
        <div class="overflow-x-auto">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Tanggal</th>
                        <th>Jam</th>
                        <th>Pelajaran</th>
                        <th>Guru</th>
                        <th>Alasan</th>
                        <th>Pengganti</th>
                        <th><span class="sr-only">Aksi</span></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($reports as $report)
                        <tr>
                            <td class="whitespace-nowrap font-semibold">{{ \Carbon\Carbon::parse($report->date)->locale('id')->translatedFormat('D, j M Y') }}</td>
                            <td class="whitespace-nowrap">{{ substr($report->schedule->start_time, 0, 5) }}–{{ substr($report->schedule->end_time, 0, 5) }}</td>
                            <td>{{ $report->schedule->subject->name ?? '-' }} · {{ $report->schedule->schoolClass->name ?? '-' }}</td>
                            <td>{{ $report->teacher->full_name ?? '-' }}</td>
                            <td>
                                <span class="font-semibold">{{ $report->reason }}</span>
                                @if ($report->note)
                                    <span class="block text-sm text-redup">{{ $report->note }}</span>
                                @endif
                            </td>
                            <td>
                                @if ($report->isSubstituted())
                                    <span class="font-semibold text-hadir">{{ $report->substitute->full_name ?? '-' }}</span>
                                    @if ($report->isStarted())
                                        <span class="block text-sm text-redup">Sudah mulai {{ substr($report->confirmed_at, 0, 5) }}</span>
                                    @endif
                                @else
                                    <span class="font-semibold text-alpa">Belum ditunjuk</span>
                                @endif
                            </td>
                            <td class="text-right">
                                @unless ($report->isStarted())
                                    <a href="{{ route('admin.substitutions.edit', $report) }}" class="font-semibold text-dongker hover:underline">
                                        {{ $report->isSubstituted() ? 'Ganti' : 'Tunjuk pengganti' }}
                                    </a>
                                @endunless
                            </td>
                        </tr>
                    @empty
                        <x-admin.empty-row colspan="7" title="Tidak ada laporan">
                            Laporan muncul di sini saat guru menekan "Lapor Berhalangan" di aplikasi.
                        </x-admin.empty-row>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
@endsection
