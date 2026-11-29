<?php

namespace Tests\Feature\Admin;

use App\Models\SchoolClass;
use Laravel\Sanctum\Sanctum;

/**
 * Kelas dan wali kelasnya diatur admin di web. Satu guru paling banyak
 * menjadi wali untuk satu kelas.
 */
class SchoolClassTest extends AdminTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->signInAsAdmin();
    }

    public function test_admin_can_add_a_class_with_homeroom_teacher(): void
    {
        $teacher = $this->makeTeacher();

        $this->post('/admin/classes', [
            'name' => '7-B',
            'grade' => '7',
            'homeroom_teacher_id' => $teacher->id,
        ])->assertRedirect('/admin/classes')->assertSessionHas('success');

        $class = SchoolClass::where('name', '7-B')->firstOrFail();
        $this->assertSame($teacher->id, $class->homeroom_teacher_id);
        $this->assertSame('2026/2027', $class->academic_year);
    }

    public function test_class_name_must_be_unique(): void
    {
        $this->makeClass('8-A');

        $this->post('/admin/classes', ['name' => '8-A', 'grade' => '8'])->assertSessionHasErrors('name');
    }

    public function test_teacher_can_be_homeroom_of_only_one_class(): void
    {
        $teacher = $this->makeTeacher();
        $this->makeClass('8-A')->update(['homeroom_teacher_id' => $teacher->id]);

        $this->post('/admin/classes', ['name' => '9-A', 'grade' => '9', 'homeroom_teacher_id' => $teacher->id])
            ->assertSessionHasErrors('homeroom_teacher_id');
    }

    public function test_admin_can_change_and_clear_homeroom_teacher(): void
    {
        $teacher = $this->makeTeacher();
        $class = $this->makeClass('8-A');

        $this->put("/admin/classes/{$class->id}", ['name' => '8-A', 'grade' => '8', 'homeroom_teacher_id' => $teacher->id])
            ->assertRedirect('/admin/classes');
        $this->assertSame($teacher->id, $class->fresh()->homeroom_teacher_id);

        $this->put("/admin/classes/{$class->id}", ['name' => '8-A', 'grade' => '8', 'homeroom_teacher_id' => ''])
            ->assertSessionHasNoErrors();
        $this->assertNull($class->fresh()->homeroom_teacher_id);
    }

    public function test_class_with_students_cannot_be_deleted(): void
    {
        $class = $this->makeClass('8-A');
        $this->makeStudent(['class_id' => $class->id]);

        $this->delete("/admin/classes/{$class->id}")->assertSessionHas('error');

        $this->assertModelExists($class);
    }

    public function test_empty_class_can_be_deleted(): void
    {
        $class = $this->makeClass('8-A');

        $this->delete("/admin/classes/{$class->id}")->assertRedirect('/admin/classes');

        $this->assertModelMissing($class);
    }

    public function test_deleting_teacher_clears_homeroom(): void
    {
        $teacher = $this->makeTeacher();
        $class = $this->makeClass('8-A');
        $class->update(['homeroom_teacher_id' => $teacher->id]);

        $this->delete("/admin/teachers/{$teacher->id}");

        $this->assertNull($class->fresh()->homeroom_teacher_id);
    }

    public function test_pages_render(): void
    {
        $teacher = $this->makeTeacher();
        $teacher->update(['full_name' => 'Bu Dewi']);
        $this->makeClass('8-A')->update(['homeroom_teacher_id' => $teacher->id]);

        $this->get('/admin/classes')->assertOk()->assertSee('8-A')->assertSee('Bu Dewi');
        $this->get('/admin/classes/create')->assertOk();
        $this->get('/admin/classes/'.SchoolClass::first()->id.'/edit')->assertOk();
    }

    public function test_teacher_profile_api_shows_homeroom_classes_and_lessons(): void
    {
        $teacher = $this->makeTeacher();
        $classA = $this->makeClass('8-A');
        $classB = $this->makeClass('9-B');
        $classA->update(['homeroom_teacher_id' => $teacher->id]);
        $this->makeSchedule($teacher, $classA, 'Senin');
        $this->makeSchedule($teacher, $classA, 'Selasa');
        $this->makeSchedule($teacher, $classB, 'Rabu');

        Sanctum::actingAs($teacher->user);
        $this->getJson('/api/teacher/profile')
            ->assertOk()
            ->assertJsonPath('data.homeroom_class.name', '8-A')
            ->assertJsonPath('data.classes', ['8-A', '9-B'])
            ->assertJsonPath('data.subjects', ['Matematika'])
            ->assertJsonPath('data.lessons_per_week', 3)
            ->assertJsonPath('data.minutes_per_week', 180);
    }

    public function test_teacher_profile_api_without_homeroom_or_schedule(): void
    {
        $teacher = $this->makeTeacher();

        Sanctum::actingAs($teacher->user);
        $this->getJson('/api/teacher/profile')
            ->assertOk()
            ->assertJsonPath('data.homeroom_class', null)
            ->assertJsonPath('data.classes', [])
            ->assertJsonPath('data.lessons_per_week', 0);
    }
}
