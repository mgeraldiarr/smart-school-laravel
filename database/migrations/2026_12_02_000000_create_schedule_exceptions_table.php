<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pengecualian jadwal (kontrak API §1): pelajaran yang ditiadakan pada tanggal
 * tertentu. Pelajaran yang ditiadakan tidak bisa dimulai, tidak bisa diabsen,
 * dan tidak menghasilkan Alpa otomatis.
 *
 * - `libur`: rentang tanggal, untuk seluruh sekolah (`class_id` null) atau satu kelas.
 * - `jam_kosong`: satu pelajaran (`schedule_id`) pada satu tanggal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('schedule_exceptions', function (Blueprint $table) {
            $table->id();
            $table->enum('type', ['libur', 'jam_kosong']);
            $table->date('start_date');
            $table->date('end_date');
            $table->foreignId('class_id')->nullable()->constrained('school_classes')->cascadeOnDelete();
            $table->foreignId('schedule_id')->nullable()->constrained('schedules')->cascadeOnDelete();
            $table->string('note', 255);
            $table->timestamps();

            $table->index(['start_date', 'end_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('schedule_exceptions');
    }
};
