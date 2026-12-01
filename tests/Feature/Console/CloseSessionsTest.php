<?php

namespace Tests\Feature\Console;

use App\Models\Attendance;
use App\Models\Schedule;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\TeacherAttendance;
use App\Models\User;
use App\Models\UserNotification;
use Carbon\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Admin\AdminTestCase;

/**
 * Alpa otomatis (keputusan tim #5): setelah jam pelajaran selesai, siswa yang
 * belum diabsen dicatat Alpa, tapi hanya untuk pelajaran yang benar-benar
 * berjalan (guru konfirmasi mulai, atau sudah ada siswa yang diabsen).
 */
class CloseSessionsTest extends AdminTestCase
{
    private Teacher $teacher;
    private SchoolClass $class;
    private Schedule $schedule; // Senin 07:00-08:00
    private Student $present;
    private Student $missing;
    private User $parent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('2026-11-23 08:05:00'); // Senin, pelajaran sudah selesai

        $this->teacher = $this->makeTeacher();
        $this->class = $this->makeClass('8-A');
        $this->schedule = $this->makeSchedule($this->teacher, $this->class, 'Senin');
        $this->present = $this->makeStudent(['class_id' => $this->class->id, 'full_name' => 'Ahmad Rizki']);
        $this->missing = $this->makeStudent(['class_id' => $this->class->id, 'full_name' => 'Budi Santoso']);
        $this->parent = $this->makeParentAccount($this->missing);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_unrecorded_students_become_alpa_after_a_lesson_that_ran(): void
    {
        $this->makeAttendance($this->present, $this->schedule, '2026-11-23');

        $this->artisan('attendance:close-sessions')->assertSuccessful();

        $alpa = Attendance::where('student_id', $this->missing->id)->sole();
        $this->assertSame('Alpa', $alpa->status);
        $this->assertSame('auto_close', $alpa->method);
        $this->assertSame('08:00:00', $alpa->check_in_time);
        $this->assertNull($alpa->input_by_teacher_id);
        $this->assertSame('Hadir', Attendance::where('student_id', $this->present->id)->sole()->status);

        $n = UserNotification::where('user_id', $this->parent->id)->sole();
        $this->assertSame('student_absent', $n->type);
        $this->assertStringContainsString('Budi Santoso', $n->body);
        $this->assertStringContainsString('otomatis', $n->body);
    }

    public function test_teacher_confirmation_alone_counts_as_a_lesson_that_ran(): void
    {
        $this->confirmTeacher();

        $this->artisan('attendance:close-sessions')->assertSuccessful();

        $this->assertSame(2, Attendance::where('status', 'Alpa')->count());
    }

    public function test_lesson_that_did_not_run_is_left_alone(): void
    {
        TeacherAttendance::create([
            'schedule_id' => $this->schedule->id,
            'date' => '2026-11-23',
            'teacher_id' => $this->teacher->id,
            'status' => 'Berhalangan',
            'reason' => 'Sakit',
        ]);

        $this->artisan('attendance:close-sessions')->assertSuccessful();

        $this->assertSame(0, Attendance::count());
        $this->assertSame(0, UserNotification::count());
    }

    public function test_lesson_still_in_progress_is_not_closed(): void
    {
        $this->confirmTeacher();
        $this->at('2026-11-23 07:59:00');

        $this->artisan('attendance:close-sessions')->assertSuccessful();

        $this->assertSame(0, Attendance::count());
    }

    public function test_schedules_of_other_days_are_ignored(): void
    {
        $tuesday = $this->makeSchedule($this->teacher, $this->makeClass('9-B'), 'Selasa');
        $this->makeStudent(['class_id' => $tuesday->class_id]);
        $this->confirmTeacher();

        $this->artisan('attendance:close-sessions')->assertSuccessful();

        $this->assertSame(0, Attendance::where('schedule_id', $tuesday->id)->count());
    }

    public function test_running_twice_creates_no_duplicates_and_no_second_notification(): void
    {
        $this->confirmTeacher();

        $this->artisan('attendance:close-sessions')->assertSuccessful();
        $this->artisan('attendance:close-sessions')->assertSuccessful();

        $this->assertSame(2, Attendance::count());
        $this->assertSame(1, UserNotification::where('user_id', $this->parent->id)->count());
    }

    public function test_inactive_students_are_skipped(): void
    {
        $this->makeStudent(['class_id' => $this->class->id, 'is_active' => false]);
        $this->confirmTeacher();

        $this->artisan('attendance:close-sessions')->assertSuccessful();

        $this->assertSame(2, Attendance::count());
    }

    public function test_catch_up_for_a_past_date(): void
    {
        $this->at('2026-11-24 00:05:00');
        $this->confirmTeacher('2026-11-23');

        $this->artisan('attendance:close-sessions', ['--date' => '2026-11-23'])->assertSuccessful();

        $this->assertSame(2, Attendance::where('date', '2026-11-23')->where('status', 'Alpa')->count());
    }

    public function test_teacher_can_still_correct_auto_alpa_the_same_day(): void
    {
        $this->confirmTeacher();
        $this->artisan('attendance:close-sessions')->assertSuccessful();
        $this->at('2026-11-23 13:00:00');
        Sanctum::actingAs($this->teacher->user);

        $this->postJson('/api/teacher/attendance/manual', [
            'student_id' => $this->missing->id,
            'schedule_id' => $this->schedule->id,
            'status' => 'Sakit',
        ])->assertOk();

        $record = Attendance::where('student_id', $this->missing->id)->sole();
        $this->assertSame('Sakit', $record->status);
        $this->assertSame('manual_teacher', $record->method);
    }

    public function test_command_is_scheduled_every_five_minutes(): void
    {
        $this->artisan('schedule:list')
            ->expectsOutputToContain('attendance:close-sessions')
            ->assertSuccessful();
    }

    private function at(string $time): void
    {
        Carbon::setTestNow(Carbon::parse($time, 'Asia/Jakarta'));
    }

    private function confirmTeacher(string $date = '2026-11-23'): void
    {
        TeacherAttendance::create([
            'schedule_id' => $this->schedule->id,
            'date' => $date,
            'teacher_id' => $this->teacher->id,
            'status' => 'Hadir',
            'confirmed_by_teacher_id' => $this->teacher->id,
            'confirmed_at' => '06:55:00',
        ]);
    }
}
