@extends('layouts.admin')

@section('title', 'Akun & WhatsApp')

@php
    $filtered = $search !== '' || request('peran') || request('status');
@endphp

@section('content')
    <x-admin.page-header
        title="Akun & WhatsApp"
        :description="'Kirim NUPTK atau NIS beserta kata sandi awal lewat WhatsApp. Kata sandinya acak, berlaku ' . \App\Models\User::INVITATION_DAYS . ' hari, dan wajib diganti saat pertama masuk.'" />

    @if ($pending > 0)
        <p class="mb-5 rounded-lg border border-garis bg-white px-4 py-3 text-sm">
            <strong class="font-semibold">{{ $pending }} akun</strong> belum dikirim, jadi pemiliknya belum bisa masuk.
            <a href="{{ route('admin.accounts.index', ['status' => 'belum']) }}" class="font-semibold text-dongker hover:underline">Tampilkan</a>
        </p>
    @endif

    <div class="panel overflow-hidden">
        <form method="GET" class="flex flex-col gap-2 border-b border-garis p-3 sm:flex-row sm:items-center" role="search">
            <div class="relative flex-1">
                <x-icon name="search" class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-redup" />
                <label for="q" class="sr-only">Cari akun</label>
                <input id="q" type="search" name="q" value="{{ $search }}" placeholder="Cari nama guru, wali, siswa, NUPTK, atau NIS" class="field pl-9">
            </div>
            <label for="peran" class="sr-only">Peran</label>
            <select id="peran" name="peran" class="field sm:w-40">
                <option value="">Guru dan wali</option>
                <option value="guru" @selected(request('peran') === 'guru')>Guru</option>
                <option value="wali" @selected(request('peran') === 'wali')>Wali murid</option>
            </select>
            <label for="status" class="sr-only">Status</label>
            <select id="status" name="status" class="field sm:w-44">
                <option value="">Semua status</option>
                @foreach (\App\Http\Controllers\Admin\AccountController::STATUSES as $key => $label)
                    <option value="{{ $key }}" @selected(request('status') === $key)>{{ $label }}</option>
                @endforeach
            </select>
            <div class="flex gap-2">
                <button type="submit" class="btn btn-primary flex-1">Terapkan</button>
                @if ($filtered)
                    <a href="{{ route('admin.accounts.index') }}" class="btn btn-secondary">Reset</a>
                @endif
            </div>
        </form>

        <div class="overflow-x-auto">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Nama</th>
                        <th>Masuk dengan</th>
                        <th>Nomor WhatsApp</th>
                        <th>Status</th>
                        <th><span class="sr-only">Aksi</span></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($accounts as $account)
                        @php
                            $profile = $account->profile();
                            $status = $account->invitationStatus();
                        @endphp
                        <tr>
                            <td>
                                <p class="font-semibold">{{ $profile->full_name }}</p>
                                <p class="text-[13px] text-redup">{{ $account->role === 'teacher' ? 'Guru' : 'Wali murid' }}</p>
                            </td>
                            <td class="text-redup">
                                @if ($account->role === 'teacher')
                                    NUPTK {{ $profile->nuptk }}
                                @else
                                    @forelse ($profile->students as $child)
                                        <p>NIS {{ $child->nis }} <span class="text-[13px]">({{ $child->full_name }}{{ $child->is_active ? '' : ', nonaktif' }})</span></p>
                                    @empty
                                        Belum tertaut ke siswa
                                    @endforelse
                                @endif
                            </td>
                            <td>
                                <p @class(['text-alpa' => ! $profile->phone_number])>{{ $profile->phone_number ?? 'Belum ada nomor' }}</p>
                                <details>
                                    <summary class="cursor-pointer text-[13px] font-semibold text-dongker hover:underline">{{ $profile->phone_number ? 'Ubah nomor' : 'Isi nomor' }}</summary>
                                    <form method="POST" action="{{ route('admin.accounts.phone', $account) }}" class="mt-2 flex gap-2">
                                        @csrf
                                        @method('PATCH')
                                        <label for="phone-{{ $account->id }}" class="sr-only">Nomor WhatsApp {{ $profile->full_name }}</label>
                                        <input id="phone-{{ $account->id }}" type="tel" name="phone_number" value="{{ $profile->phone_number }}" required placeholder="08xxxxxxxxxx" class="field w-40">
                                        <button type="submit" class="btn btn-secondary">Simpan</button>
                                    </form>
                                </details>
                            </td>
                            <td>
                                <x-admin.status :status="$status" />
                                @if ($status === 'Menunggu login')
                                    <p class="mt-1 text-[13px] text-redup">Berlaku sampai {{ $account->invitationExpiresAt()->locale('id')->translatedFormat('j M, H.i') }}</p>
                                @endif
                            </td>
                            <td class="text-right">
                                @if ($account->is_active && $profile->phone_number)
                                    <form method="POST" action="{{ route('admin.accounts.invite', $account) }}" target="_blank" data-invite
                                          @if ($status === 'Aktif') data-confirm="{{ $profile->full_name }} sudah memakai aplikasi. Kirim kata sandi awal baru? Kata sandi lamanya tidak berlaku lagi dan ia harus masuk ulang." @endif>
                                        @csrf
                                        <button type="submit" @class(['btn whitespace-nowrap', 'btn-primary' => $status !== 'Aktif', 'btn-secondary' => $status === 'Aktif'])>
                                            <x-icon name="chat" class="size-4" />
                                            {{ match ($status) { 'Belum dikirim' => 'Kirim via WA', 'Aktif' => 'Reset & kirim ulang', default => 'Kirim ulang' } }}
                                        </button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <x-admin.empty-row colspan="5" :title="$filtered ? 'Tidak ada akun yang cocok' : 'Belum ada akun'">
                            {{ $filtered ? 'Coba kata kunci atau filter lain.' : 'Akun dibuat otomatis saat guru atau siswa ditambahkan.' }}
                        </x-admin.empty-row>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    {{ $accounts->links('admin.partials.pagination') }}
@endsection
