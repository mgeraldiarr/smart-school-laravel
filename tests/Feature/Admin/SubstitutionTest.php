<?php

namespace Tests\Feature\Admin;

use App\Models\Schedule;
use App\Models\SchoolClass;
use App\Models\Teacher;
use App\Models\TeacherAttendance;
use App\Models\User;
use App\Models\UserNotification;
use Carbon\Carbon;

/** Menu web "Guru berhalangan": admin menunjuk guru pengganti. */
class SubstitutionTest extends AdminTestCase
{
    private Teacher $teacher;
    private Teacher $substitute;
    private SchoolClass $class;
    private Schedule $schedule;
    private TeacherAttendance $report;
    private User $parent;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-23 06:30:00', 'Asia/Jakarta'));

        $this->teacher = $this->makeTeacher();
        $this->substitute = $this->makeTeacher('9999888877776666', 'pengganti@example.com');
        $this->class = $this->makeClass('8-A');
        $this->schedule = $this->makeSchedule($this->teacher, $this->class, 'Senin');
        $this->parent = $this->makeParentAccount($this->makeStudent(['class_id' => $this->class->id]));
        $this->report = TeacherAttendance::create([
            'schedule_id' => $this->schedule->id,
            'date' => '2026-11-23',
            'teacher_id' => $this->teacher->id,
            'status' => 'Berhalangan',
            'reason' => 'Sakit',
            'note' => 'Demam',
        ]);
        $this->signInAsAdmin();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_index_lists_upcoming_reports(): void
    {
        TeacherAttendance::create([
            'schedule_id' => $this->schedule->id,
            'date' => '2026-11-16',
            'teacher_id' => $this->teacher->id,
            'status' => 'Berhalangan',
            'reason' => 'Rapat',
        ]);

        $this->get('/admin/substitutions')
            ->assertOk()
            ->assertSee($this->teacher->full_name)
            ->assertSee('Demam')
            ->assertDontSee('Rapat');
    }

    public function test_admin_assigns_substitute_and_everyone_is_notified(): void
    {
        $this->put("/admin/substitutions/{$this->report->id}", ['substitute_teacher_id' => $this->substitute->id])
            ->assertRedirect('/admin/substitutions');

        $report = $this->report->fresh();
        $this->assertSame('Digantikan', $report->status);
        $this->assertSame($this->substitute->id, (int) $report->substitute_teacher_id);

        $this->assertSame('substitute_assigned', UserNotification::where('user_id', $this->substitute->user_id)->sole()->type);
        $toParent = UserNotification::where('user_id', $this->parent->id)->sole();
        $this->assertSame('teacher_substituted', $toParent->type);
        $this->assertStringContainsString($this->substitute->full_name, $toParent->body);
        $this->assertSame(['schedule_id' => $this->schedule->id, 'date' => '2026-11-23'], $toParent->data);
    }

    public function test_form_marks_teachers_who_are_busy_at_that_time(): void
    {
        $busy = $this->makeTeacher('5555666677778888', 'sibuk@example.com');
        $this->makeSchedule($busy, $this->makeClass('9-B'), 'Senin');

        $this->get("/admin/substitutions/{$this->report->id}/edit")
            ->assertOk()
            ->assertSee($this->substitute->full_name)
            ->assertSee($busy->full_name.' · '.$busy->nuptk.' (mengajar di jam ini)', false);
    }

    public function test_original_teacher_cannot_be_the_substitute(): void
    {
        $this->put("/admin/substitutions/{$this->report->id}", ['substitute_teacher_id' => $this->teacher->id])
            ->assertSessionHasErrors('substitute_teacher_id');
    }

    public function test_substitute_with_a_clashing_lesson_is_rejected(): void
    {
        $this->makeSchedule($this->substitute, $this->makeClass('9-B'), 'Senin'); // 07:00-08:00 juga

        $this->put("/admin/substitutions/{$this->report->id}", ['substitute_teacher_id' => $this->substitute->id])
            ->assertSessionHasErrors('substitute_teacher_id');
        $this->assertSame('Berhalangan', $this->report->fresh()->status);
    }

    public function test_started_lesson_cannot_get_a_substitute(): void
    {
        $this->report->update(['status' => 'Hadir', 'confirmed_at' => '06:50:00', 'confirmed_by_teacher_id' => $this->teacher->id]);

        $this->put("/admin/substitutions/{$this->report->id}", ['substitute_teacher_id' => $this->substitute->id])
            ->assertSessionHasErrors('substitute_teacher_id');
    }
}
