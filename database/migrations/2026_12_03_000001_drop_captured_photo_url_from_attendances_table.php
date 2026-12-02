<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Keputusan tim (2026-12-03): foto wajah saat scan presensi TIDAK disimpan.
 * Scan dilakukan guru di kelas (guru menjadi saksi), sehingga foto tidak perlu
 * sebagai bukti, dan menyimpan foto wajah anak menambah risiko data pribadi
 * (UU PDP: data biometrik & data anak). Kolom ini tidak pernah diisi aplikasi.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendances', function (Blueprint $table) {
            $table->dropColumn('captured_photo_url');
        });
    }

    public function down(): void
    {
        Schema::table('attendances', function (Blueprint $table) {
            $table->string('captured_photo_url')->nullable();
        });
    }
};
