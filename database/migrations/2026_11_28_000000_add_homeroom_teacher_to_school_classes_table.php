<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wali kelas: satu guru per kelas, diatur admin di web. Unik supaya satu guru
 * tidak menjadi wali dua kelas. Guru dihapus = kelas tanpa wali (bukan ikut terhapus).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('school_classes', function (Blueprint $table) {
            $table->foreignId('homeroom_teacher_id')->nullable()->unique()->after('academic_year')
                ->constrained('teachers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('school_classes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('homeroom_teacher_id');
        });
    }
};
