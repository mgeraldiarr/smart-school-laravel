<?php

namespace Tests\Feature\Admin;

use App\Models\Schedule;
use App\Models\ScheduleException;
use App\Models\SchoolClass;
use App\Models\Teacher;
use App\Models\TeacherAttendance;
use App\Models\User;
use App\Models\UserNotification;
use Carbon\Carbon;

/** Menu web "Libur & jam kosong". */
class ScheduleExceptionTest extends AdminTestCase
{
    private Teacher $teacher;
    private SchoolClass $class;
    private Schedule $schedule; // Senin 07:00-08:00
    private User $parent;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-23 06:00:00', 'Asia/Jakarta')); // Senin

        $this->teacher = $this->makeTeacher();
        $this->class = $this->makeClass('8-A');
        $this->schedule = $this->makeSchedule($this->teacher, $this->class, 'Senin');
        $this->parent = $this->makeParentAccount($this->makeStudent(['class_id' => $this->class->id]));
        $this->signInAsAdmin();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_pages_render(): void
    {
        $this->get('/admin/schedule-exceptions')->assertOk()->assertSee('Belum ada libur atau jam kosong');
        $this->get('/admin/schedule-exceptions/create?type=libur')->assertOk()->assertSee('Seluruh sekolah');
        $this->get('/admin/schedule-exceptions/create?type=jam_kosong')->assertOk()->assertSee('Kelas 8-A');
    }

    public function test_school_holiday_is_saved_and_notifies_teacher_and_parent(): void
    {
        // Wali dengan dua anak di kelas terdampak cukup sekali diberi tahu.
        $this->parent->schoolParent->students()->attach($this->makeStudent(['class_id' => $this->class->id])->id);

        $this->post('/admin/schedule-exceptions', [
            'type' => 'libur', 'start_date' => '2026-11-23', 'end_date' => '2026-11-28', 'note' => 'Libur semester',
        ])->assertRedirect('/admin/schedule-exceptions');

        $exception = ScheduleException::sole();
        $this->assertNull($exception->class_id);
        $this->assertSame('schedule_exception', UserNotification::where('user_id', $this->teacher->user_id)->sole()->type);
        $toParent = UserNotification::where('user_id', $this->parent->id)->sole();
        $this->assertStringContainsString('Libur semester', $toParent->body);

        $this->get('/admin/schedule-exceptions')->assertSee('Seluruh sekolah')->assertSee('Libur semester');
    }

    public function test_jam_kosong_must_match_lesson_day(): void
    {
        $this->post('/admin/schedule-exceptions', [
            'type' => 'jam_kosong', 'date' => '2026-11-24', 'schedule_id' => $this->schedule->id, 'note' => 'Rapat',
        ])->assertSessionHasErrors('date');

        $this->post('/admin/schedule-exceptions', [
            'type' => 'jam_kosong', 'date' => '2026-11-23', 'schedule_id' => $this->schedule->id, 'note' => 'Rapat',
        ])->assertRedirect('/admin/schedule-exceptions');

        $exception = ScheduleException::sole();
        $this->assertSame($this->schedule->id, (int) $exception->schedule_id);
        $this->assertSame($this->class->id, (int) $exception->class_id);
        $this->assertStringContainsString('ditiadakan: Rapat', UserNotification::where('user_id', $this->teacher->user_id)->sole()->body);

        // Tidak bisa ditiadakan dua kali.
        $this->post('/admin/schedule-exceptions', [
            'type' => 'jam_kosong', 'date' => '2026-11-23', 'schedule_id' => $this->schedule->id, 'note' => 'Rapat',
        ])->assertSessionHasErrors('schedule_id');
    }

    public function test_rejects_past_dates_and_lessons_that_already_ran(): void
    {
        $this->post('/admin/schedule-exceptions', [
            'type' => 'libur', 'start_date' => '2026-11-20', 'end_date' => '2026-11-23', 'note' => 'x',
        ])->assertSessionHasErrors('start_date');

        TeacherAttendance::create([
            'schedule_id' => $this->schedule->id, 'date' => '2026-11-23', 'teacher_id' => $this->teacher->id,
            'status' => 'Hadir', 'confirmed_by_teacher_id' => $this->teacher->id, 'confirmed_at' => '06:50:00',
        ]);
        $this->post('/admin/schedule-exceptions', [
            'type' => 'jam_kosong', 'date' => '2026-11-23', 'schedule_id' => $this->schedule->id, 'note' => 'Rapat',
        ])->assertSessionHasErrors('schedule_id');
        $this->post('/admin/schedule-exceptions', [
            'type' => 'libur', 'start_date' => '2026-11-23', 'end_date' => '2026-11-23', 'class_id' => $this->class->id, 'note' => 'x',
        ])->assertSessionHasErrors('start_date');

        // Kelas lain tidak terhalang.
        $other = $this->makeClass('9-B');
        $this->post('/admin/schedule-exceptions', [
            'type' => 'libur', 'start_date' => '2026-11-23', 'end_date' => '2026-11-23', 'class_id' => $other->id, 'note' => 'Study tour',
        ])->assertRedirect('/admin/schedule-exceptions');
        $this->assertSame(0, UserNotification::where('user_id', $this->parent->id)->count());
    }

    public function test_cancel_notifies_and_past_exception_cannot_be_cancelled(): void
    {
        $upcoming = ScheduleException::create([
            'type' => 'libur', 'start_date' => '2026-11-25', 'end_date' => '2026-11-25', 'note' => 'Hari guru',
        ]);
        $past = ScheduleException::create([
            'type' => 'libur', 'start_date' => '2026-11-16', 'end_date' => '2026-11-16', 'note' => 'Lama',
        ]);

        $this->delete("/admin/schedule-exceptions/{$past->id}")->assertSessionHas('error');
        $this->assertModelExists($past);

        // Rabu tidak ada jadwal; wali kelas 8-A tetap tidak diberi tahu karena kelasnya tidak terdampak.
        $this->delete("/admin/schedule-exceptions/{$upcoming->id}")->assertRedirect('/admin/schedule-exceptions');
        $this->assertModelMissing($upcoming);
        $this->assertSame(0, UserNotification::count());

        $monday = ScheduleException::create([
            'type' => 'jam_kosong', 'start_date' => '2026-11-30', 'end_date' => '2026-11-30',
            'class_id' => $this->class->id, 'schedule_id' => $this->schedule->id, 'note' => 'Rapat',
        ]);
        $this->delete("/admin/schedule-exceptions/{$monday->id}")->assertRedirect();
        $this->assertSame('Jam Kosong Dibatalkan', UserNotification::where('user_id', $this->parent->id)->sole()->title);
    }

    public function test_non_admin_cannot_manage(): void
    {
        $this->actingAs($this->teacher->user);
        $this->get('/admin/schedule-exceptions')->assertForbidden();
    }
}
