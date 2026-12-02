<?php

namespace Tests\Feature\Api;

use App\Models\Schedule;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\TeacherAttendance;
use Carbon\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Admin\AdminTestCase;

/**
 * Riwayat presensi guru: daftar pertemuan (jadwal + tanggal) yang sudah
 * berjalan, terbaru dulu. Detail tiap pertemuan memakai GET session?date=.
 */
class AttendanceHistoryTest extends AdminTestCase
{
    private Teacher $teacher;
    private Teacher $other;
    private SchoolClass $class;
    private Schedule $math; // Senin 07:00-08:00
    private Student $ahmad;
    private Student $budi;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-30 10:00:00', 'Asia/Jakarta')); // Senin

        $this->teacher = $this->makeTeacher();
        $this->other = $this->makeTeacher('9999888877776666', 'lain@example.com');
        $this->class = $this->makeClass('8-A');
        $this->math = $this->makeSchedule($this->teacher, $this->class, 'Senin');
        $this->ahmad = $this->makeStudent(['class_id' => $this->class->id, 'full_name' => 'Ahmad Rizki']);
        $this->budi = $this->makeStudent(['class_id' => $this->class->id, 'full_name' => 'Budi Santoso']);
        Sanctum::actingAs($this->teacher->user);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_lists_meetings_that_ran_newest_first_with_summary(): void
    {
        $this->makeAttendance($this->ahmad, $this->math, '2026-11-23');
        $this->makeAttendance($this->budi, $this->math, '2026-11-23', 'Alpa');
        $this->makeAttendance($this->ahmad, $this->math, '2026-11-30');

        $this->getJson('/api/teacher/attendance/history')
            ->assertOk()
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items.0.date', '2026-11-30')
            ->assertJsonPath('data.items.0.day', 'Senin')
            ->assertJsonPath('data.items.0.schedule_id', $this->math->id)
            ->assertJsonPath('data.items.0.subject_name', 'Matematika')
            ->assertJsonPath('data.items.0.class_name', '8-A')
            ->assertJsonPath('data.items.0.start_time', '07:00')
            ->assertJsonPath('data.items.0.is_substitute', false)
            ->assertJsonPath('data.items.0.summary.hadir', 1)
            ->assertJsonPath('data.items.0.summary.belum_absen', 1)
            ->assertJsonPath('data.items.1.date', '2026-11-23')
            ->assertJsonPath('data.items.1.summary.alpa', 1)
            ->assertJsonPath('data.meta.last_page', 1);
    }

    public function test_teacher_confirmation_without_students_still_counts_as_a_meeting(): void
    {
        $this->record($this->math, '2026-11-23', ['status' => 'Hadir', 'confirmed_at' => '06:55:00', 'confirmed_by_teacher_id' => $this->teacher->id]);

        $this->getJson('/api/teacher/attendance/history')
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.teacher_attendance_status', 'Hadir')
            ->assertJsonPath('data.items.0.summary.belum_absen', 2);
    }

    public function test_future_and_unrelated_meetings_are_excluded(): void
    {
        $this->makeAttendance($this->ahmad, $this->math, '2026-12-07'); // masa depan (data aneh)
        $foreign = $this->makeSchedule($this->other, $this->makeClass('9-B'), 'Selasa');
        $this->makeAttendance($this->makeStudent(['class_id' => $foreign->class_id]), $foreign, '2026-11-24');

        $this->getJson('/api/teacher/attendance/history')->assertJsonCount(0, 'data.items');
    }

    public function test_substitute_sees_the_meeting_they_taught_and_owner_sees_it_marked(): void
    {
        $this->record($this->math, '2026-11-23', ['status' => 'Digantikan', 'substitute_teacher_id' => $this->other->id]);
        $this->makeAttendance($this->ahmad, $this->math, '2026-11-23');

        $this->getJson('/api/teacher/attendance/history')
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.teacher_attendance_status', 'Digantikan')
            ->assertJsonPath('data.items.0.can_open', false)
            ->assertJsonPath('data.items.0.substitute_teacher_name', $this->other->full_name);

        Sanctum::actingAs($this->other->user);
        $this->getJson('/api/teacher/attendance/history')
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.is_substitute', true)
            ->assertJsonPath('data.items.0.can_open', true)
            ->assertJsonPath('data.items.0.original_teacher_name', $this->teacher->full_name);
    }

    public function test_filter_by_schedule(): void
    {
        $science = $this->makeSchedule($this->teacher, $this->makeClass('9-B'), 'Selasa');
        $this->makeAttendance($this->makeStudent(['class_id' => $science->class_id]), $science, '2026-11-24');
        $this->makeAttendance($this->ahmad, $this->math, '2026-11-23');

        $this->getJson('/api/teacher/attendance/history?schedule_id='.$this->math->id)
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.schedule_id', $this->math->id);
    }

    public function test_paginated_by_twenty(): void
    {
        for ($week = 0; $week < 22; $week++) {
            $this->makeAttendance($this->ahmad, $this->math, Carbon::parse('2026-11-30')->subWeeks($week)->toDateString());
        }

        $this->getJson('/api/teacher/attendance/history?page=2')
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.meta.current_page', 2)
            ->assertJsonPath('data.meta.last_page', 2);
    }

    public function test_detail_of_a_past_meeting_is_read_only(): void
    {
        $this->makeAttendance($this->ahmad, $this->math, '2026-11-23');

        $this->getJson('/api/teacher/attendance/session?schedule_id='.$this->math->id.'&date=2026-11-23')
            ->assertOk()
            ->assertJsonPath('data.schedule.manual_open', false)
            ->assertJsonPath('data.summary.hadir', 1);
    }

    private function record(Schedule $schedule, string $date, array $attributes): void
    {
        TeacherAttendance::create($attributes + [
            'schedule_id' => $schedule->id,
            'date' => $date,
            'teacher_id' => $schedule->teacher_id,
        ]);
    }
}
