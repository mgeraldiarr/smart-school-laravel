<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kehadiran guru per jadwal per tanggal (keputusan tim #3-4). Satu baris
 * mencatat konfirmasi mulai mengajar, laporan berhalangan, dan pengganti.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('teacher_attendances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('schedule_id')->constrained('schedules')->cascadeOnDelete();
            $table->date('date');
            // Guru pemilik jadwal (bukan pengganti).
            $table->foreignId('teacher_id')->constrained('teachers')->cascadeOnDelete();
            $table->enum('status', ['Hadir', 'Berhalangan', 'Digantikan']);
            $table->string('reason', 30)->nullable();
            $table->string('note', 500)->nullable();
            $table->foreignId('substitute_teacher_id')->nullable()->constrained('teachers')->nullOnDelete();
            // Guru yang menekan "Konfirmasi Mulai Mengajar" (pemilik atau pengganti).
            $table->foreignId('confirmed_by_teacher_id')->nullable()->constrained('teachers')->nullOnDelete();
            $table->time('confirmed_at')->nullable();
            $table->timestamps();

            $table->unique(['schedule_id', 'date']);
            $table->index(['substitute_teacher_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('teacher_attendances');
    }
};
