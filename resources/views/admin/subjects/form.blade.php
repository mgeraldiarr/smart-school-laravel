@extends('layouts.admin')

@php($editing = $subject->exists)

@section('title', $editing ? 'Ubah mata pelajaran' : 'Tambah mata pelajaran')

@section('content')
    <x-admin.page-header
        :title="$editing ? $subject->name : 'Tambah mata pelajaran'"
        description="Kode dipakai untuk membedakan mata pelajaran dengan nama mirip."
        :back="['href' => route('admin.subjects.index'), 'label' => 'Daftar mata pelajaran']" />

    <form method="POST" action="{{ $editing ? route('admin.subjects.update', $subject) : route('admin.subjects.store') }}" class="grid gap-5 lg:grid-cols-3">
        @csrf
        @if ($editing) @method('PUT') @endif

        <x-admin.panel class="lg:col-span-2" title="Data mata pelajaran">
            <div class="grid gap-4 sm:grid-cols-2">
                <x-admin.field label="Nama" name="name">
                    <input id="name" name="name" value="{{ old('name', $subject->name) }}" required placeholder="Contoh: Matematika" class="field" @error('name') aria-invalid="true" @enderror>
                </x-admin.field>

                <x-admin.field label="Kode" name="code" hint="Huruf, angka, dan -. Contoh: MTK-01">
                    <input id="code" name="code" value="{{ old('code', $subject->code) }}" required class="field uppercase" @error('code') aria-invalid="true" @enderror>
                </x-admin.field>
            </div>
        </x-admin.panel>

        <div class="flex flex-wrap items-center gap-2 lg:col-span-3">
            <button type="submit" class="btn btn-primary">{{ $editing ? 'Simpan perubahan' : 'Tambah mata pelajaran' }}</button>
            <a href="{{ route('admin.subjects.index') }}" class="btn btn-secondary">Batal</a>
        </div>
    </form>

    @if ($editing)
        <section class="panel mt-8 flex flex-col gap-4 border-alpa/25 p-5 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h2 class="font-bold text-alpa">Hapus mata pelajaran</h2>
                <p class="mt-0.5 text-sm text-redup">Hanya bisa bila belum dipakai di jadwal atau nilai.</p>
            </div>
            <form method="POST" action="{{ route('admin.subjects.destroy', $subject) }}" data-confirm="Hapus {{ $subject->name }}?">
                @csrf
                @method('DELETE')
                <button type="submit" class="btn btn-danger">Hapus mata pelajaran</button>
            </form>
        </section>
    @endif
@endsection
