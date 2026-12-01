<?php

namespace Tests\Feature\Api;

use App\Models\Attendance;
use App\Models\Schedule;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Teacher;
use Carbon\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Admin\AdminTestCase;

/** Rekap presensi bulanan dan jadwal mingguan anak untuk wali murid. */
class ParentMonitoringTest extends AdminTestCase
{
    private Student $student;
    private SchoolClass $class;
    private Teacher $teacher;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-27 10:00', 'Asia/Jakarta'));
        $this->class = $this->makeClass('8-A');
        $this->teacher = $this->makeTeacher();
        $this->teacher->update(['full_name' => 'Bu Dewi']);
        $this->student = $this->makeStudent(['class_id' => $this->class->id]);
        Sanctum::actingAs($this->makeParentAccount($this->student));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_attendance_recap_counts_month_and_groups_per_day(): void
    {
        $monday = $this->makeSchedule($this->teacher, $this->class, 'Senin');
        $other = $this->makeStudent(['class_id' => $this->class->id]);
        $this->makeAttendance($this->student, $monday, '2026-11-23', 'Hadir');
        $this->makeAttendance($this->student, $monday, '2026-11-16', 'Sakit');
        $this->makeAttendance($this->student, $monday, '2026-11-09', 'Alpa');
        $this->makeAttendance($this->student, $monday, '2026-10-26', 'Hadir'); // bulan lain
        $this->makeAttendance($other, $monday, '2026-11-23', 'Izin');          // anak lain

        $this->getJson('/api/parent/attendance-recap?month=2026-11')
            ->assertOk()
            ->assertJsonPath('data.month', '2026-11')
            ->assertJsonPath('data.summary', ['hadir' => 1, 'sakit' => 1, 'izin' => 0, 'alpa' => 1])
            ->assertJsonCount(3, 'data.days')
            ->assertJsonPath('data.days.0.date', '2026-11-23')
            ->assertJsonPath('data.days.0.day', 'Senin')
            ->assertJsonPath('data.days.0.hadir', 1)
            ->assertJsonPath('data.days.0.records.0.subject', 'Matematika')
            ->assertJsonPath('data.days.0.records.0.status', 'Hadir');
    }

    public function test_attendance_recap_defaults_to_current_month(): void
    {
        $this->getJson('/api/parent/attendance-recap')
            ->assertOk()
            ->assertJsonPath('data.month', '2026-11')
            ->assertJsonPath('data.summary.hadir', 0)
            ->assertJsonPath('data.days', []);
    }

    public function test_attendance_recap_rejects_bad_month(): void
    {
        $this->getJson('/api/parent/attendance-recap?month=11-2026')->assertStatus(422);
    }

    public function test_weekly_schedule_of_child_class(): void
    {
        $this->makeSchedule($this->teacher, $this->class, 'Senin');
        Schedule::create([
            'class_id' => $this->class->id, 'subject_id' => Schedule::first()->subject_id,
            'teacher_id' => $this->teacher->id, 'day_of_week' => 'Rabu',
            'start_time' => '09:00:00', 'end_time' => '10:30:00',
        ]);
        $this->makeSchedule($this->makeTeacher('9999888877776666', 'x@example.com'), $this->makeClass('9-B'), 'Senin');

        $response = $this->getJson('/api/parent/schedules')->assertOk();

        $response->assertJsonPath('data.class', '8-A')
            ->assertJsonCount(6, 'data.days')
            ->assertJsonPath('data.days.0.day', 'Senin')
            ->assertJsonCount(1, 'data.days.0.schedules')
            ->assertJsonPath('data.days.0.schedules.0.subject_name', 'Matematika')
            ->assertJsonPath('data.days.0.schedules.0.teacher_name', 'Bu Dewi')
            ->assertJsonPath('data.days.0.schedules.0.start_time', '07:00')
            ->assertJsonPath('data.days.2.schedules.0.end_time', '10:30')
            ->assertJsonPath('data.days.1.schedules', []);
    }

    public function test_teacher_cannot_open_parent_endpoints(): void
    {
        Sanctum::actingAs($this->teacher->user);

        $this->getJson('/api/parent/attendance-recap')->assertForbidden();
        $this->getJson('/api/parent/schedules')->assertForbidden();
    }

    public function test_student_grades_include_teacher_homeroom(): void
    {
        $this->class->update(['homeroom_teacher_id' => $this->teacher->id]);

        $this->getJson('/api/parent/student-status')
            ->assertOk()
            ->assertJsonPath('data.student.homeroom_teacher', 'Bu Dewi');
    }
}
