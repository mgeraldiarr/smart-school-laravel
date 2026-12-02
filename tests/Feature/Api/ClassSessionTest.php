<?php

namespace Tests\Feature\Api;

use App\Models\Schedule;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Teacher;
use Carbon\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Admin\AdminTestCase;

/**
 * Data untuk layar "Sesi Kelas" (satu pusat presensi per pelajaran) dan
 * kartu dashboard guru yang tetap tampil setelah pelajaran selesai.
 */
class ClassSessionTest extends AdminTestCase
{
    private Teacher $teacher;
    private SchoolClass $class;
    private Schedule $schedule; // Senin 07:00-08:00
    private Student $ahmad;
    private Student $budi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('2026-11-23 07:30:00');

        $this->teacher = $this->makeTeacher();
        $this->class = $this->makeClass('8-A');
        $this->schedule = $this->makeSchedule($this->teacher, $this->class, 'Senin');
        $this->ahmad = $this->makeStudent(['class_id' => $this->class->id, 'full_name' => 'Ahmad Rizki']);
        $this->ahmad->forceFill([
            'face_embedding' => [array_fill(0, 192, 0.072)],
            'face_model_version' => 'mobilefacenet-v1',
            'face_enrolled_at' => now(),
        ])->save();
        $this->budi = $this->makeStudent(['class_id' => $this->class->id, 'full_name' => 'Budi Santoso']);
        Sanctum::actingAs($this->teacher->user);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_session_marks_students_without_face_data(): void
    {
        $this->getJson($this->sessionUrl())
            ->assertOk()
            ->assertJsonPath('data.students.0.name', 'Ahmad Rizki')
            ->assertJsonPath('data.students.0.face_enrolled', true)
            ->assertJsonPath('data.students.1.face_enrolled', false);
    }

    public function test_scan_and_manual_are_open_during_the_lesson(): void
    {
        $this->getJson($this->sessionUrl())
            ->assertJsonPath('data.schedule.scan_open', true)
            ->assertJsonPath('data.schedule.manual_open', true);
    }

    public function test_after_the_lesson_only_manual_correction_is_open(): void
    {
        $this->at('2026-11-23 13:00:00');

        $this->getJson($this->sessionUrl())
            ->assertJsonPath('data.schedule.scan_open', false)
            ->assertJsonPath('data.schedule.manual_open', true);
    }

    public function test_past_dates_are_read_only(): void
    {
        $this->at('2026-11-30 07:30:00'); // Senin berikutnya

        $this->getJson($this->sessionUrl('2026-11-23'))
            ->assertOk()
            ->assertJsonPath('data.schedule.date', '2026-11-23')
            ->assertJsonPath('data.schedule.scan_open', false)
            ->assertJsonPath('data.schedule.manual_open', false);
    }

    public function test_session_includes_teacher_attendance(): void
    {
        $this->postJson('/api/teacher/attendance/start', ['schedule_id' => $this->schedule->id])->assertCreated();

        $this->getJson($this->sessionUrl())
            ->assertJsonPath('data.schedule.teacher_attendance_status', 'Hadir')
            ->assertJsonPath('data.schedule.confirmed_at', '07:30:00');
    }

    public function test_todays_schedules_include_an_attendance_summary(): void
    {
        $this->makeAttendance($this->ahmad, $this->schedule, '2026-11-23');

        $this->getJson('/api/teacher/schedules?date=2026-11-23')
            ->assertOk()
            ->assertJsonPath('data.0.attendance_summary', [
                'total_students' => 2,
                'hadir' => 1,
                'sakit' => 0,
                'izin' => 0,
                'alpa' => 0,
                'belum_absen' => 1,
            ]);
    }

    public function test_parent_sees_lesson_not_started_instead_of_absent(): void
    {
        $this->at('2026-11-23 06:00:00');
        Sanctum::actingAs($this->makeParentAccount($this->budi));

        $this->getJson('/api/parent/student-status')
            ->assertJsonPath('data.date_info.live_status', 'Pelajaran belum dimulai');
    }

    public function test_parent_sees_no_lessons_on_a_day_without_schedule(): void
    {
        $this->at('2026-11-24 09:00:00'); // Selasa
        Sanctum::actingAs($this->makeParentAccount($this->budi));

        $this->getJson('/api/parent/student-status')
            ->assertJsonPath('data.date_info.live_status', 'Tidak ada pelajaran');
    }

    public function test_parent_still_sees_not_present_once_lessons_have_started(): void
    {
        $this->at('2026-11-23 07:10:00');
        Sanctum::actingAs($this->makeParentAccount($this->budi));

        $this->getJson('/api/parent/student-status')
            ->assertJsonPath('data.date_info.live_status', 'Belum Hadir');
    }

    private function at(string $time): void
    {
        Carbon::setTestNow(Carbon::parse($time, 'Asia/Jakarta'));
    }

    private function sessionUrl(?string $date = null): string
    {
        return '/api/teacher/attendance/session?schedule_id='.$this->schedule->id.($date ? "&date={$date}" : '');
    }
}
