<?php

namespace Tests\Feature\Api;

use App\Models\Student;
use App\Models\User;
use Carbon\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Admin\AdminTestCase;

/** Wali dengan lebih dari satu anak: daftar anak saat login dan `student_id` di endpoint wali. */
class ParentMultiChildTest extends AdminTestCase
{
    private Student $older;
    private Student $younger;
    private User $parent;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-27 10:00', 'Asia/Jakarta'));
        $this->older = $this->makeStudent(['full_name' => 'Ahmad Rizki', 'class_id' => $this->makeClass('9-A')->id]);
        $this->younger = $this->makeStudent(['full_name' => 'Bunga Lestari', 'class_id' => $this->makeClass('7-B')->id]);
        $this->parent = $this->makeParentAccount($this->older);
        $this->parent->schoolParent->students()->attach($this->younger->id);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_login_with_either_nis_lists_all_children(): void
    {
        $this->postJson('/api/auth/login', ['identifier' => $this->younger->nis, 'password' => 'secret123'])
            ->assertOk()
            ->assertJsonPath('data.student.id', $this->younger->id)
            ->assertJsonCount(2, 'data.children')
            ->assertJsonPath('data.children.0.full_name', 'Ahmad Rizki')
            ->assertJsonPath('data.children.0.class', '9-A')
            ->assertJsonPath('data.children.1.id', $this->younger->id);
    }

    public function test_student_id_selects_child_and_rejects_other_students(): void
    {
        Sanctum::actingAs($this->parent);

        $this->getJson('/api/parent/student-status')
            ->assertOk()
            ->assertJsonPath('data.student.id', $this->older->id);

        foreach (['student-status', 'student-grades', 'attendance-recap', 'schedules'] as $endpoint) {
            $this->getJson("/api/parent/{$endpoint}?student_id={$this->younger->id}")->assertOk();
        }
        $this->getJson("/api/parent/student-status?student_id={$this->younger->id}")
            ->assertJsonPath('data.student.name', 'Bunga Lestari')
            ->assertJsonPath('data.student.class', '7-B');

        $stranger = $this->makeStudent();
        $this->getJson("/api/parent/student-status?student_id={$stranger->id}")->assertNotFound();
        $this->getJson("/api/parent/student-grades?student_id={$stranger->id}")->assertNotFound();
    }
}
