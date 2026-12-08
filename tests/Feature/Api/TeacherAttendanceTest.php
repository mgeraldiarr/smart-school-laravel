<?php

namespace Tests\Feature\Api;

use App\Models\Attendance;
use App\Models\Schedule;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\TeacherAttendance;
use Carbon\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Admin\AdminTestCase;

/**
 * Kehadiran guru (keputusan tim #3-4): konfirmasi mulai mengajar, laporan
 * berhalangan, dan guru pengganti yang ditunjuk admin.
 */
class TeacherAttendanceTest extends AdminTestCase
{
    private Teacher $teacher;
    private Teacher $substitute;
    private SchoolClass $class;
    private Schedule $schedule; // Senin 07:00-08:00
    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('2026-11-23 06:50:00'); // Senin

        $this->teacher = $this->makeTeacher();
        $this->substitute = $this->makeTeacher('9999888877776666', 'pengganti@example.com');
        $this->class = $this->makeClass('8-A');
        $this->schedule = $this->makeSchedule($this->teacher, $this->class, 'Senin');
        $this->student = $this->makeStudent(['class_id' => $this->class->id, 'full_name' => 'Ahmad Rizki']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---------- Konfirmasi mulai mengajar ----------

    public function test_start_records_teacher_present_and_returns_session(): void
    {
        Sanctum::actingAs($this->teacher->user);

        $this->postJson('/api/teacher/attendance/start', ['schedule_id' => $this->schedule->id])
            ->assertCreated()
            ->assertJsonPath('data.status', 'Hadir')
            ->assertJsonPath('data.confirmed_at', '06:50:00')
            ->assertJsonPath('data.session.summary.total_students', 1)
            ->assertJsonPath('data.session.students.0.name', 'Ahmad Rizki');

        $record = TeacherAttendance::sole();
        $this->assertSame('Hadir', $record->status);
        $this->assertSame($this->teacher->id, (int) $record->confirmed_by_teacher_id);
    }

    public function test_second_start_on_the_same_day_is_a_conflict(): void
    {
        Sanctum::actingAs($this->teacher->user);
        $this->postJson('/api/teacher/attendance/start', ['schedule_id' => $this->schedule->id])->assertCreated();

        $this->postJson('/api/teacher/attendance/start', ['schedule_id' => $this->schedule->id])->assertStatus(409);
    }

    public function test_start_is_allowed_from_fifteen_minutes_before_until_the_end(): void
    {
        Sanctum::actingAs($this->teacher->user);

        $this->at('2026-11-23 06:44:59');
        $this->postJson('/api/teacher/attendance/start', ['schedule_id' => $this->schedule->id])->assertStatus(422);

        $this->at('2026-11-23 08:00:01');
        $this->postJson('/api/teacher/attendance/start', ['schedule_id' => $this->schedule->id])->assertStatus(422);

        $this->at('2026-11-24 07:30:00'); // Selasa
        $this->postJson('/api/teacher/attendance/start', ['schedule_id' => $this->schedule->id])->assertStatus(422);

        $this->at('2026-11-23 06:45:00');
        $this->postJson('/api/teacher/attendance/start', ['schedule_id' => $this->schedule->id])->assertCreated();
    }

    public function test_other_teacher_cannot_start_the_schedule(): void
    {
        Sanctum::actingAs($this->substitute->user);

        $this->postJson('/api/teacher/attendance/start', ['schedule_id' => $this->schedule->id])->assertForbidden();
    }

    // ---------- Laporan berhalangan ----------

    public function test_teacher_reports_unavailable_before_the_lesson(): void
    {
        Sanctum::actingAs($this->teacher->user);

        $this->postJson('/api/teacher/attendance/unavailable', $this->report())
            ->assertCreated()
            ->assertJsonPath('data.status', 'Berhalangan');

        $record = TeacherAttendance::sole();
        $this->assertSame('Sakit', $record->reason);
        $this->assertSame('Demam', $record->note);
    }

    public function test_report_for_a_future_date_is_allowed(): void
    {
        Sanctum::actingAs($this->teacher->user);

        $this->postJson('/api/teacher/attendance/unavailable', $this->report(['date' => '2026-11-30']))->assertCreated();
    }

    public function test_report_is_rejected_after_start_for_past_date_or_wrong_day(): void
    {
        Sanctum::actingAs($this->teacher->user);

        $this->postJson('/api/teacher/attendance/unavailable', $this->report(['date' => '2026-11-16']))->assertStatus(422);
        $this->postJson('/api/teacher/attendance/unavailable', $this->report(['date' => '2026-11-24']))->assertStatus(422);

        $this->postJson('/api/teacher/attendance/start', ['schedule_id' => $this->schedule->id])->assertCreated();
        $this->postJson('/api/teacher/attendance/unavailable', $this->report())->assertStatus(422);
    }

    public function test_teacher_who_reported_but_still_came_can_start(): void
    {
        Sanctum::actingAs($this->teacher->user);
        $this->postJson('/api/teacher/attendance/unavailable', $this->report())->assertCreated();

        $this->postJson('/api/teacher/attendance/start', ['schedule_id' => $this->schedule->id])
            ->assertCreated()
            ->assertJsonPath('data.status', 'Hadir');
    }

    // ---------- Batalkan mulai mengajar ----------

    public function test_cancel_start_deletes_record_when_teacher_had_not_reported_unavailable(): void
    {
        Sanctum::actingAs($this->teacher->user);
        $this->postJson('/api/teacher/attendance/start', ['schedule_id' => $this->schedule->id])->assertCreated();

        $this->postJson('/api/teacher/attendance/cancel-start', ['schedule_id' => $this->schedule->id])
            ->assertOk()
            ->assertJsonPath('data.status', TeacherAttendance::NOT_CONFIRMED)
            ->assertJsonPath('data.confirmed_at', null);

        $this->assertSame(0, TeacherAttendance::count());

        $this->getJson('/api/teacher/schedules?date=2026-11-23')
            ->assertOk()
            ->assertJsonPath('data.0.teacher_attendance_status', TeacherAttendance::NOT_CONFIRMED)
            ->assertJsonPath('data.0.confirmed_at', null);
    }

    public function test_cancel_start_restores_unavailable_status_when_teacher_previously_reported_unavailable(): void
    {
        Sanctum::actingAs($this->teacher->user);
        $this->postJson('/api/teacher/attendance/unavailable', $this->report())->assertCreated();
        $this->postJson('/api/teacher/attendance/start', ['schedule_id' => $this->schedule->id])
            ->assertCreated()
            ->assertJsonPath('data.status', 'Hadir');

        $this->postJson('/api/teacher/attendance/cancel-start', ['schedule_id' => $this->schedule->id])
            ->assertOk()
            ->assertJsonPath('data.status', 'Berhalangan')
            ->assertJsonPath('data.confirmed_at', null);

        $record = TeacherAttendance::sole();
        $this->assertSame('Berhalangan', $record->status);
        $this->assertSame('Sakit', $record->reason);
        $this->assertSame('Demam', $record->note);
        $this->assertNull($record->confirmed_at);
        $this->assertNull($record->confirmed_by_teacher_id);
    }

    public function test_cancel_start_by_substitute_keeps_substituted_status_and_clears_confirmation(): void
    {
        $this->assignSubstitute();
        Sanctum::actingAs($this->substitute->user);
        $this->postJson('/api/teacher/attendance/start', ['schedule_id' => $this->schedule->id])->assertCreated();

        // Guru pemilik asli tidak boleh membatalkan pelajaran yang sudah digantikan.
        Sanctum::actingAs($this->teacher->user);
        $this->postJson('/api/teacher/attendance/cancel-start', ['schedule_id' => $this->schedule->id])->assertForbidden();

        Sanctum::actingAs($this->substitute->user);
        $this->postJson('/api/teacher/attendance/cancel-start', ['schedule_id' => $this->schedule->id])
            ->assertOk()
            ->assertJsonPath('data.status', 'Digantikan')
            ->assertJsonPath('data.confirmed_at', null);

        $record = TeacherAttendance::sole();
        $this->assertSame('Digantikan', $record->status);
        $this->assertSame($this->substitute->id, (int) $record->substitute_teacher_id);
        $this->assertNull($record->confirmed_at);
        $this->assertNull($record->confirmed_by_teacher_id);
    }

    public function test_cancel_start_is_rejected_once_any_student_is_recorded(): void
    {
        Sanctum::actingAs($this->teacher->user);
        $this->postJson('/api/teacher/attendance/start', ['schedule_id' => $this->schedule->id])->assertCreated();

        Attendance::create([
            'student_id' => $this->student->id,
            'schedule_id' => $this->schedule->id,
            'date' => '2026-11-23',
            'check_in_time' => '07:05:00',
            'status' => 'Hadir',
            'method' => 'manual_teacher',
            'input_by_teacher_id' => $this->teacher->id,
        ]);

        $this->postJson('/api/teacher/attendance/cancel-start', ['schedule_id' => $this->schedule->id])
            ->assertStatus(422)
            ->assertJsonPath('status', 'error');

        $record = TeacherAttendance::sole();
        $this->assertSame('Hadir', $record->status);
        $this->assertNotNull($record->confirmed_at);
    }

    public function test_cancel_start_is_rejected_when_not_started_or_by_other_teacher(): void
    {
        Sanctum::actingAs($this->teacher->user);
        $this->postJson('/api/teacher/attendance/cancel-start', ['schedule_id' => $this->schedule->id])
            ->assertStatus(422);

        $this->postJson('/api/teacher/attendance/unavailable', $this->report())->assertCreated();
        $this->postJson('/api/teacher/attendance/cancel-start', ['schedule_id' => $this->schedule->id])
            ->assertStatus(422);

        $this->postJson('/api/teacher/attendance/start', ['schedule_id' => $this->schedule->id])->assertCreated();

        Sanctum::actingAs($this->substitute->user);
        $this->postJson('/api/teacher/attendance/cancel-start', ['schedule_id' => $this->schedule->id])
            ->assertForbidden();
    }

    // ---------- Jadwal per tanggal & pengganti ----------

    public function test_schedules_by_date_include_teacher_status(): void
    {
        Sanctum::actingAs($this->teacher->user);

        $this->getJson('/api/teacher/schedules?date=2026-11-23')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.is_substitute', false)
            ->assertJsonPath('data.0.teacher_attendance_status', 'Belum_Konfirmasi')
            ->assertJsonPath('data.0.exception', null);
    }

    public function test_substitute_sees_the_lesson_and_can_run_it(): void
    {
        $this->assignSubstitute();
        Sanctum::actingAs($this->substitute->user);

        $this->getJson('/api/teacher/schedules?date=2026-11-23')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->schedule->id)
            ->assertJsonPath('data.0.is_substitute', true)
            ->assertJsonPath('data.0.original_teacher_name', $this->teacher->full_name)
            ->assertJsonPath('data.0.teacher_attendance_status', 'Digantikan');

        // Hari lain: bukan pengganti lagi.
        $this->getJson('/api/teacher/schedules?date=2026-11-30')->assertJsonCount(0, 'data');

        $this->postJson('/api/teacher/attendance/start', ['schedule_id' => $this->schedule->id])
            ->assertCreated()
            ->assertJsonPath('data.status', 'Digantikan');
        $this->getJson('/api/teacher/attendance/session?schedule_id='.$this->schedule->id)->assertOk();

        $this->at('2026-11-23 07:10:00');
        $this->postJson('/api/teacher/attendance/manual', [
            'student_id' => $this->student->id,
            'schedule_id' => $this->schedule->id,
            'status' => 'Hadir',
        ])->assertOk();

        $this->assertSame($this->substitute->id, (int) TeacherAttendance::sole()->confirmed_by_teacher_id);
    }

    public function test_original_teacher_cannot_run_a_substituted_lesson(): void
    {
        $this->assignSubstitute();
        Sanctum::actingAs($this->teacher->user);

        $this->getJson('/api/teacher/schedules?date=2026-11-23')
            ->assertJsonPath('data.0.teacher_attendance_status', 'Digantikan')
            ->assertJsonPath('data.0.substitute_teacher_name', $this->substitute->full_name);
        $this->postJson('/api/teacher/attendance/start', ['schedule_id' => $this->schedule->id])->assertForbidden();
        $this->getJson('/api/teacher/attendance/session?schedule_id='.$this->schedule->id)->assertForbidden();
    }

    public function test_parent_sees_teacher_status_and_substitute(): void
    {
        $this->assignSubstitute();
        Sanctum::actingAs($this->makeParentAccount($this->student));

        $this->getJson('/api/parent/student-status')
            ->assertOk()
            ->assertJsonPath('data.schedules_today.0.teacher_status', 'Digantikan')
            ->assertJsonPath('data.schedules_today.0.substitute_teacher', $this->substitute->full_name);
    }

    // ---------- Helper ----------

    private function at(string $time): void
    {
        Carbon::setTestNow(Carbon::parse($time, 'Asia/Jakarta'));
    }

    private function report(array $overrides = []): array
    {
        return $overrides + [
            'schedule_id' => $this->schedule->id,
            'date' => '2026-11-23',
            'reason' => 'Sakit',
            'note' => 'Demam',
        ];
    }

    private function assignSubstitute(): void
    {
        TeacherAttendance::create([
            'schedule_id' => $this->schedule->id,
            'date' => '2026-11-23',
            'teacher_id' => $this->teacher->id,
            'status' => 'Digantikan',
            'reason' => 'Sakit',
            'substitute_teacher_id' => $this->substitute->id,
        ]);
    }
}
