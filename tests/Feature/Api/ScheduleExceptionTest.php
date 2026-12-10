<?php

namespace Tests\Feature\Api;

use App\Models\Attendance;
use App\Models\Schedule;
use App\Models\ScheduleException;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Teacher;
use Carbon\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Admin\AdminTestCase;

/**
 * Pengecualian jadwal (libur/jam kosong): pelajaran yang ditiadakan tidak bisa
 * dimulai atau diabsen, tidak menghasilkan Alpa, dan tampil di guru & wali.
 */
class ScheduleExceptionTest extends AdminTestCase
{
    private Teacher $teacher;
    private SchoolClass $class;
    private Schedule $schedule; // Senin 07:00-08:00
    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-23 07:10:00', 'Asia/Jakarta')); // Senin, saat pelajaran

        $this->teacher = $this->makeTeacher();
        $this->class = $this->makeClass('8-A');
        $this->schedule = $this->makeSchedule($this->teacher, $this->class, 'Senin');
        $this->student = $this->makeStudent(['class_id' => $this->class->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function jamKosong(string $date = '2026-11-23', string $note = 'Rapat guru'): ScheduleException
    {
        return ScheduleException::create([
            'type' => 'jam_kosong', 'start_date' => $date, 'end_date' => $date,
            'class_id' => $this->class->id, 'schedule_id' => $this->schedule->id, 'note' => $note,
        ]);
    }

    private function libur(?int $classId = null, string $from = '2026-11-23', string $to = '2026-11-28'): ScheduleException
    {
        return ScheduleException::create([
            'type' => 'libur', 'start_date' => $from, 'end_date' => $to, 'class_id' => $classId, 'note' => 'Libur semester',
        ]);
    }

    public function test_teacher_schedules_show_exception(): void
    {
        $this->jamKosong();
        Sanctum::actingAs($this->teacher->user);

        $this->getJson('/api/teacher/schedules?date=2026-11-23')
            ->assertOk()
            ->assertJsonPath('data.0.exception', ['type' => 'jam_kosong', 'note' => 'Rapat guru']);

        // Senin berikutnya tidak terdampak.
        $this->getJson('/api/teacher/schedules?date=2026-11-30')
            ->assertOk()
            ->assertJsonPath('data.0.exception', null);
    }

    public function test_weekly_schedules_show_exception_per_day(): void
    {
        $this->makeSchedule($this->teacher, $this->class, 'Rabu');
        $this->makeSchedule($this->teacher, $this->class, 'Sabtu');
        $this->libur(null, '2026-11-25', '2026-11-25'); // Hanya Rabu
        Sanctum::actingAs($this->teacher->user);

        // Tanggal mana pun di minggu itu, termasuk Minggu, menghasilkan minggu yang sama.
        foreach (['2026-11-23', '2026-11-26', '2026-11-29'] as $week) {
            $rows = collect($this->getJson("/api/teacher/schedules?week={$week}")->assertOk()->json('data'))->keyBy('day_of_week');

            $this->assertCount(3, $rows);
            $this->assertSame('2026-11-23', $rows['Senin']['date']);
            $this->assertNull($rows['Senin']['exception']);
            $this->assertSame('2026-11-25', $rows['Rabu']['date']);
            $this->assertSame(['type' => 'libur', 'note' => 'Libur semester'], $rows['Rabu']['exception']);
            $this->assertSame('2026-11-28', $rows['Sabtu']['date']);
            $this->assertNull($rows['Sabtu']['exception']);
        }

        // Minggu berikutnya tidak terdampak.
        $next = collect($this->getJson('/api/teacher/schedules?week=2026-11-30')->assertOk()->json('data'));
        $this->assertTrue($next->every(fn ($row) => $row['exception'] === null));
    }

    public function test_week_cannot_be_combined_with_date(): void
    {
        Sanctum::actingAs($this->teacher->user);

        $this->getJson('/api/teacher/schedules?week=2026-11-23&date=2026-11-23')->assertStatus(422);
    }

    public function test_class_holiday_only_affects_that_class(): void
    {
        $other = $this->makeClass('9-B');
        $this->libur($other->id);
        Sanctum::actingAs($this->teacher->user);

        $this->getJson('/api/teacher/schedules?date=2026-11-23')->assertJsonPath('data.0.exception', null);

        $this->libur($this->class->id);
        $this->getJson('/api/teacher/schedules?date=2026-11-23')
            ->assertJsonPath('data.0.exception.type', 'libur');
    }

    public function test_cancelled_lesson_cannot_be_started_or_recorded(): void
    {
        $this->libur();
        Sanctum::actingAs($this->teacher->user);

        $this->postJson('/api/teacher/attendance/start', ['schedule_id' => $this->schedule->id])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Pelajaran ini ditiadakan (Libur: Libur semester).');

        $this->postJson('/api/teacher/attendance/manual', [
            'student_id' => $this->student->id, 'schedule_id' => $this->schedule->id, 'status' => 'Hadir',
        ])->assertStatus(422);

        $this->postJson('/api/attendance/face-scan', [
            'student_id' => $this->student->id, 'schedule_id' => $this->schedule->id, 'confidence_score' => 0.9,
        ])->assertStatus(422);

        $this->getJson('/api/teacher/attendance/face-embeddings?schedule_id='.$this->schedule->id)->assertStatus(422);

        $this->postJson('/api/teacher/attendance/unavailable', [
            'schedule_id' => $this->schedule->id, 'date' => '2026-11-23', 'reason' => 'Sakit',
        ])->assertStatus(422);

        $this->assertSame(0, Attendance::count());
    }

    public function test_session_is_read_only_with_exception(): void
    {
        $this->jamKosong();
        Sanctum::actingAs($this->teacher->user);

        $this->getJson('/api/teacher/attendance/session?schedule_id='.$this->schedule->id)
            ->assertOk()
            ->assertJsonPath('data.schedule.scan_open', false)
            ->assertJsonPath('data.schedule.manual_open', false)
            ->assertJsonPath('data.schedule.exception.type', 'jam_kosong');
    }

    public function test_close_sessions_skips_cancelled_lesson(): void
    {
        // Ada catatan sebelum jam kosong ditetapkan; tetap tidak boleh ada Alpa otomatis.
        $this->makeAttendance($this->makeStudent(['class_id' => $this->class->id]), $this->schedule, '2026-11-23');
        $this->jamKosong();
        Carbon::setTestNow(Carbon::parse('2026-11-23 09:00:00', 'Asia/Jakarta'));

        $this->artisan('attendance:close-sessions')->assertSuccessful();

        $this->assertSame(0, Attendance::where('method', 'auto_close')->count());
    }

    public function test_parent_weekly_schedules_show_exception_per_day(): void
    {
        $this->makeSchedule($this->teacher, $this->class, 'Rabu');
        $this->libur($this->class->id, '2026-11-25', '2026-11-25'); // Hanya Rabu
        $this->libur($this->makeClass('9-B')->id); // Kelas lain: tidak berpengaruh
        Sanctum::actingAs($this->makeParentAccount($this->student));

        $days = collect($this->getJson('/api/parent/schedules?week=2026-11-26')->assertOk()->json('data.days'))->keyBy('day');
        $this->assertSame('2026-11-23', $days['Senin']['date']);
        $this->assertNull($days['Senin']['schedules'][0]['exception']);
        $this->assertSame('2026-11-25', $days['Rabu']['date']);
        $this->assertSame(['type' => 'libur', 'note' => 'Libur semester'], $days['Rabu']['schedules'][0]['exception']);

        // Minggu berikutnya, dan tanpa `week` (aplikasi versi lama): tidak ada pengecualian.
        foreach (['?week=2026-11-30', ''] as $query) {
            $days = collect($this->getJson("/api/parent/schedules{$query}")->assertOk()->json('data.days'))->keyBy('day');
            $this->assertNull($days['Rabu']['schedules'][0]['exception']);
        }
        $this->getJson('/api/parent/schedules?week=besok')->assertStatus(422);
    }

    public function test_parent_sees_exception_and_holiday_status(): void
    {
        $this->libur();
        Sanctum::actingAs($this->makeParentAccount($this->student));

        $this->getJson('/api/parent/student-status?date=2026-11-23')
            ->assertOk()
            ->assertJsonPath('data.date_info.live_status', 'Libur')
            ->assertJsonPath('data.schedules_today.0.exception', ['type' => 'libur', 'note' => 'Libur semester']);
    }

    public function test_parent_status_ignores_cancelled_lessons_for_not_started(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-23 07:30:00', 'Asia/Jakarta'));
        $this->jamKosong(); // 07:00-08:00 ditiadakan
        $later = Schedule::create([
            'class_id' => $this->class->id, 'subject_id' => $this->schedule->subject_id, 'teacher_id' => $this->teacher->id,
            'day_of_week' => 'Senin', 'start_time' => '09:00:00', 'end_time' => '10:00:00',
        ]);
        Sanctum::actingAs($this->makeParentAccount($this->student));

        $this->getJson('/api/parent/student-status')
            ->assertJsonPath('data.date_info.live_status', 'Pelajaran belum dimulai')
            ->assertJsonPath('data.schedules_today.1.schedule_id', $later->id)
            ->assertJsonPath('data.schedules_today.1.exception', null);
    }
}
