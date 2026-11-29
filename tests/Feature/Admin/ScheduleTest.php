<?php

namespace Tests\Feature\Admin;

use App\Models\Schedule;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\User;
use Carbon\Carbon;
use Laravel\Sanctum\Sanctum;

/**
 * Jadwal pelajaran diatur admin di web. Guru hanya melihat jadwalnya sendiri
 * di aplikasi, jadi bentrok jam harus dicegah di sini.
 */
class ScheduleTest extends AdminTestCase
{
    private Teacher $teacher;
    private SchoolClass $class;
    private Subject $subject;

    protected function setUp(): void
    {
        parent::setUp();
        $this->signInAsAdmin();
        $this->teacher = $this->makeTeacher();
        $this->class = $this->makeClass('8-A');
        $this->subject = Subject::create(['name' => 'Matematika', 'code' => 'MTK-01']);
    }

    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'class_id' => $this->class->id,
            'subject_id' => $this->subject->id,
            'teacher_id' => $this->teacher->id,
            'day_of_week' => 'Senin',
            'start_time' => '07:00',
            'end_time' => '08:30',
        ];
    }

    public function test_admin_can_add_a_schedule(): void
    {
        $this->post('/admin/schedules', $this->payload())
            ->assertRedirect('/admin/schedules')
            ->assertSessionHas('success');

        $schedule = Schedule::firstOrFail();
        $this->assertSame('Senin', $schedule->day_of_week);
        $this->assertSame('07:00:00', $schedule->start_time);
        $this->assertSame('08:30:00', $schedule->end_time);
    }

    public function test_new_schedule_appears_in_teacher_app(): void
    {
        $this->post('/admin/schedules', $this->payload(['day_of_week' => 'Jumat']));

        Sanctum::actingAs($this->teacher->user);
        $this->getJson('/api/teacher/schedules?day=Jumat')
            ->assertOk()
            ->assertJsonPath('data.0.class_name', '8-A')
            ->assertJsonPath('data.0.subject_name', 'Matematika')
            ->assertJsonPath('data.0.start_time', '07:00');
    }

    public function test_end_time_must_be_after_start_time(): void
    {
        $this->post('/admin/schedules', $this->payload(['start_time' => '09:00', 'end_time' => '08:00']))
            ->assertSessionHasErrors('end_time');

        $this->assertSame(0, Schedule::count());
    }

    public function test_teacher_cannot_teach_two_overlapping_lessons(): void
    {
        $this->makeSchedule($this->teacher, $this->makeClass('9-B'));   // Senin 07:00-08:00

        $this->post('/admin/schedules', $this->payload(['start_time' => '07:30', 'end_time' => '09:00']))
            ->assertSessionHasErrors('teacher_id');

        $this->assertSame(1, Schedule::count());
    }

    public function test_class_cannot_have_two_overlapping_lessons(): void
    {
        $other = $this->makeTeacher('9999888877776666', 'lain@example.com');
        $this->makeSchedule($other, $this->class);                     // Senin 07:00-08:00

        $this->post('/admin/schedules', $this->payload(['start_time' => '07:59', 'end_time' => '09:00']))
            ->assertSessionHasErrors('class_id');
    }

    public function test_back_to_back_lessons_are_allowed(): void
    {
        $this->makeSchedule($this->teacher, $this->class);             // Senin 07:00-08:00

        $this->post('/admin/schedules', $this->payload(['start_time' => '08:00', 'end_time' => '09:00']))
            ->assertSessionHasNoErrors();

        $this->assertSame(2, Schedule::count());
    }

    public function test_same_time_on_another_day_is_allowed(): void
    {
        $this->makeSchedule($this->teacher, $this->class, 'Senin');

        $this->post('/admin/schedules', $this->payload(['day_of_week' => 'Selasa']))
            ->assertSessionHasNoErrors();
    }

    public function test_editing_a_schedule_does_not_clash_with_itself(): void
    {
        $schedule = $this->makeSchedule($this->teacher, $this->class);

        $this->put("/admin/schedules/{$schedule->id}", $this->payload(['start_time' => '07:15', 'end_time' => '08:15']))
            ->assertRedirect('/admin/schedules')
            ->assertSessionHasNoErrors();

        $this->assertSame('07:15:00', $schedule->fresh()->start_time);
    }

    public function test_invalid_day_is_rejected(): void
    {
        $this->post('/admin/schedules', $this->payload(['day_of_week' => 'Minggu']))
            ->assertSessionHasErrors('day_of_week');
    }

    public function test_schedule_without_attendance_can_be_deleted(): void
    {
        $schedule = $this->makeSchedule($this->teacher, $this->class);

        $this->delete("/admin/schedules/{$schedule->id}")->assertRedirect('/admin/schedules');

        $this->assertModelMissing($schedule);
    }

    public function test_schedule_with_attendance_cannot_be_deleted(): void
    {
        $schedule = $this->makeSchedule($this->teacher, $this->class);
        $student = $this->makeStudent(['class_id' => $this->class->id]);
        $this->makeAttendance($student, $schedule, '2026-11-23');

        $this->delete("/admin/schedules/{$schedule->id}")->assertSessionHas('error');

        $this->assertModelExists($schedule);
    }

    public function test_list_filters_by_day_class_and_teacher(): void
    {
        $other = $this->makeTeacher('9999888877776666', 'lain@example.com');
        $other->update(['full_name' => 'Pak Agus']);
        $this->teacher->update(['full_name' => 'Bu Dewi']);
        $mine = $this->makeSchedule($this->teacher, $this->class, 'Senin');
        $theirs = $this->makeSchedule($other, $this->makeClass('9-B'), 'Selasa');

        // Nama guru selalu ada di pilihan filter, jadi yang dicek isi tabelnya.
        $shown = fn (string $url) => $this->get($url)->assertOk()->viewData('schedules')->pluck('id')->all();

        $this->assertSame([$mine->id], $shown('/admin/schedules?hari=Senin'));
        $this->assertSame([$mine->id], $shown("/admin/schedules?kelas={$this->class->id}"));
        $this->assertSame([$theirs->id], $shown("/admin/schedules?guru={$other->id}"));
        $this->assertSame([$mine->id, $theirs->id], $shown('/admin/schedules'));
        $this->get('/admin/schedules')->assertSee('Bu Dewi')->assertSee('Pak Agus');
        $this->get('/admin/schedules/create')->assertOk();
        $this->get('/admin/schedules/'.Schedule::first()->id.'/edit')->assertOk();
    }

    public function test_create_form_defaults_to_today(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-27 10:00', 'Asia/Jakarta')); // Jumat

        $this->get('/admin/schedules/create')->assertSee('<option value="Jumat" selected', false);

        Carbon::setTestNow();
    }

    public function test_non_admin_cannot_open_schedules(): void
    {
        auth()->logout();
        $this->actingAs(User::where('role', 'teacher')->first() ?? $this->teacher->user);

        $this->get('/admin/schedules')->assertStatus(403);
    }
}
