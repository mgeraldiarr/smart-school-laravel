<?php

namespace Tests\Feature\Admin;

use App\Models\Grade;
use App\Models\Subject;

class SubjectTest extends AdminTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->signInAsAdmin();
    }

    public function test_admin_can_add_a_subject_with_uppercase_code(): void
    {
        $this->post('/admin/subjects', ['name' => 'Bahasa Indonesia', 'code' => ' bin-01 '])
            ->assertRedirect('/admin/subjects')
            ->assertSessionHas('success');

        $this->assertSame('BIN-01', Subject::firstOrFail()->code);
    }

    public function test_code_must_be_unique(): void
    {
        Subject::create(['name' => 'Matematika', 'code' => 'MTK-01']);

        $this->post('/admin/subjects', ['name' => 'Matematika Lanjut', 'code' => 'mtk-01'])
            ->assertSessionHasErrors('code');
    }

    public function test_admin_can_rename_a_subject(): void
    {
        $subject = Subject::create(['name' => 'Matematik', 'code' => 'MTK-01']);

        $this->put("/admin/subjects/{$subject->id}", ['name' => 'Matematika', 'code' => 'MTK-01'])
            ->assertRedirect('/admin/subjects')
            ->assertSessionHasNoErrors();

        $this->assertSame('Matematika', $subject->fresh()->name);
    }

    public function test_unused_subject_can_be_deleted(): void
    {
        $subject = Subject::create(['name' => 'Seni Budaya', 'code' => 'SBK-01']);

        $this->delete("/admin/subjects/{$subject->id}")->assertRedirect('/admin/subjects');

        $this->assertModelMissing($subject);
    }

    public function test_subject_used_by_schedule_cannot_be_deleted(): void
    {
        $schedule = $this->makeSchedule($this->makeTeacher(), $this->makeClass());

        $this->delete("/admin/subjects/{$schedule->subject_id}")->assertSessionHas('error');

        $this->assertModelExists($schedule->subject);
    }

    public function test_subject_used_by_grade_cannot_be_deleted(): void
    {
        $teacher = $this->makeTeacher();
        $class = $this->makeClass();
        $subject = Subject::create(['name' => 'IPA', 'code' => 'IPA-01']);
        Grade::create([
            'student_id' => $this->makeStudent(['class_id' => $class->id])->id,
            'subject_id' => $subject->id,
            'teacher_id' => $teacher->id,
            'class_id' => $class->id,
            'assessment_type' => 'UTS',
            'title' => 'UTS Ganjil',
            'score' => 80,
            'assessment_date' => '2026-10-01',
        ]);

        $this->delete("/admin/subjects/{$subject->id}")->assertSessionHas('error');

        $this->assertModelExists($subject);
    }

    public function test_list_and_forms_render(): void
    {
        Subject::create(['name' => 'Matematika', 'code' => 'MTK-01']);

        $this->get('/admin/subjects')->assertOk()->assertSee('Matematika');
        $this->get('/admin/subjects/create')->assertOk();
        $this->get('/admin/subjects/'.Subject::first()->id.'/edit')->assertOk();
    }
}
