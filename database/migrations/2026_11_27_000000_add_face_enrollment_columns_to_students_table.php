<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Data pendaftaran wajah dari aplikasi admin. `face_embedding` (sudah ada)
 * berisi JSON 3-5 sampel; kolom baru mencatat model pembuatnya dan kapan
 * didaftarkan. Siswa dianggap terdaftar bila `face_enrolled_at` terisi, jadi
 * isi lama `face_embedding` (bila ada) diabaikan sampai ditimpa pendaftaran.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->string('face_model_version')->nullable()->after('face_embedding');
            $table->timestamp('face_enrolled_at')->nullable()->after('face_model_version');
        });
    }

    public function down(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->dropColumn(['face_model_version', 'face_enrolled_at']);
        });
    }
};
