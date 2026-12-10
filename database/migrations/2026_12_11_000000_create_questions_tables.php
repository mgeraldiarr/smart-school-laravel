<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Tanya Guru: satu percakapan per wali, anak, guru, dan topik (kontrak API §5a). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->constrained('school_parents')->cascadeOnDelete();
            $table->foreignId('student_id')->constrained('students')->cascadeOnDelete();
            $table->foreignId('teacher_id')->constrained('teachers')->cascadeOnDelete();
            $table->string('topic', 30);
            $table->string('last_sender', 10); // parent / teacher
            $table->timestamp('last_message_at');
            // Pesan terakhir yang sudah dilihat masing-masing pihak (id question_messages).
            $table->unsignedBigInteger('parent_read_id')->default(0);
            $table->unsignedBigInteger('teacher_read_id')->default(0);
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->index(['parent_id', 'last_message_at']);
            $table->index(['teacher_id', 'last_message_at']);
        });

        Schema::create('question_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('question_id')->constrained('questions')->cascadeOnDelete();
            $table->string('sender', 10); // parent / teacher
            $table->text('body');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('question_messages');
        Schema::dropIfExists('questions');
    }
};
