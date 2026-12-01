<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Metode `auto_close`: Alpa yang diisi server setelah pelajaran selesai. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendances', function (Blueprint $table) {
            $table->enum('method', ['face_scan', 'manual_teacher', 'auto_close'])->default('face_scan')->change();
        });
    }

    public function down(): void
    {
        Schema::table('attendances', function (Blueprint $table) {
            $table->enum('method', ['face_scan', 'manual_teacher'])->default('face_scan')->change();
        });
    }
};
