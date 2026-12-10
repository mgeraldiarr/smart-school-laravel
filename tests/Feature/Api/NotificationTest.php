<?php

namespace Tests\Feature\Api;

use App\Models\Grade;
use App\Models\Schedule;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use App\Models\UserNotification;
use Carbon\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Admin\AdminTestCase;

/**
 * Notifikasi di aplikasi (kontrak API §5). Dibuat oleh server saat ada
 * kejadian nyata; aplikasi mengambilnya saat dibuka atau ditarik refresh.
 */
class NotificationTest extends AdminTestCase
{
    private Teacher $teacher;
    private SchoolClass $class;
    private Schedule $schedule;
    private Student $student;
    private User $parent;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-23 07:30:00', 'Asia/Jakarta'));

        $this->teacher = $this->makeTeacher();
        $this->class = $this->makeClass('8-A');
        $this->schedule = $this->makeSchedule($this->teacher, $this->class, 'Senin');
        $this->student = $this->makeStudent(['class_id' => $this->class->id, 'full_name' => 'Ahmad Rizki']);
        $this->student->forceFill([
            'face_embedding' => [array_fill(0, 192, 0.072)],
            'face_model_version' => 'mobilefacenet-v1',
            'face_enrolled_at' => now(),
        ])->save();
        $this->parent = $this->makeParentAccount($this->student);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---------- Pemicu: presensi ----------

    public function test_face_scan_notifies_the_parent(): void
    {
        Sanctum::actingAs($this->teacher->user);
        $this->postJson('/api/attendance/face-scan', $this->attendancePayload() + ['confidence_score' => 0.9])->assertCreated();

        $n = UserNotification::where('user_id', $this->parent->id)->sole();
        $this->assertSame('student_attendance', $n->type);
        $this->assertStringContainsString('Ahmad Rizki', $n->body);
        $this->assertStringContainsString('Matematika', $n->body);
        $this->assertStringContainsString('07:30', $n->body);
        $this->assertSame(['student_id' => $this->student->id, 'schedule_id' => $this->schedule->id, 'date' => '2026-11-23', 'status' => 'Hadir'], $n->data);
        $this->assertSame(0, UserNotification::where('user_id', $this->teacher->user_id)->count());
    }

    public function test_manual_alpa_sends_student_absent_and_only_when_status_changes(): void
    {
        Sanctum::actingAs($this->teacher->user);

        $this->postJson('/api/teacher/attendance/manual', $this->attendancePayload() + ['status' => 'Alpa'])->assertOk();
        $this->postJson('/api/teacher/attendance/manual', $this->attendancePayload() + ['status' => 'Alpa'])->assertOk();
        $this->postJson('/api/teacher/attendance/manual', $this->attendancePayload() + ['status' => 'Sakit'])->assertOk();

        $types = UserNotification::where('user_id', $this->parent->id)->orderBy('id')->pluck('type')->all();
        $this->assertSame(['student_absent', 'student_attendance'], $types);
    }

    // ---------- Pemicu: nilai ----------

    public function test_new_grade_and_score_change_notify_the_parent(): void
    {
        Sanctum::actingAs($this->teacher->user);

        $id = $this->postJson('/api/teacher/grades', [
            'student_id' => $this->student->id,
            'subject_id' => $this->schedule->subject_id,
            'class_id' => $this->class->id,
            'assessment_type' => 'UTS',
            'title' => 'UTS Ganjil',
            'score' => 85,
        ])->assertCreated()->json('data.id');

        $this->putJson("/api/teacher/grades/{$id}", ['teacher_notes' => 'Bagus'])->assertOk();
        $this->putJson("/api/teacher/grades/{$id}", ['score' => 90])->assertOk();

        $items = UserNotification::where('user_id', $this->parent->id)->orderBy('id')->get();
        $this->assertSame(['grade_posted', 'grade_updated'], $items->pluck('type')->all());
        $this->assertStringContainsString('85', $items[0]->body);
        $this->assertStringContainsString('90', $items[1]->body);
        $this->assertSame((int) $id, $items[0]->data['grade_id']);
    }

    // ---------- Pemicu: web admin ----------

    public function test_schedule_changes_by_admin_notify_affected_teachers(): void
    {
        $other = $this->makeTeacher('9999888877776666', 'lain@example.com');
        $this->signInAsAdmin();

        $this->post('/admin/schedules', [
            'class_id' => $this->class->id,
            'subject_id' => $this->schedule->subject_id,
            'teacher_id' => $this->teacher->id,
            'day_of_week' => 'Selasa',
            'start_time' => '09:00',
            'end_time' => '10:00',
        ])->assertRedirect();
        $created = Schedule::where('day_of_week', 'Selasa')->sole();

        // Pindah ke guru lain: guru lama dan guru baru sama-sama diberi tahu.
        $this->put("/admin/schedules/{$created->id}", [
            'class_id' => $this->class->id,
            'subject_id' => $this->schedule->subject_id,
            'teacher_id' => $other->id,
            'day_of_week' => 'Selasa',
            'start_time' => '09:00',
            'end_time' => '10:00',
        ])->assertRedirect();
        $this->delete("/admin/schedules/{$created->id}")->assertRedirect();

        $this->assertSame(
            ['schedule_changed', 'schedule_changed'],
            UserNotification::where('user_id', $this->teacher->user_id)->pluck('type')->all(),
        );
        $this->assertSame(2, UserNotification::where('user_id', $other->user_id)->count());
    }

    public function test_homeroom_assignment_notifies_the_teacher_once(): void
    {
        $this->signInAsAdmin();
        $data = ['name' => '8-A', 'grade' => '8', 'homeroom_teacher_id' => $this->teacher->id];

        $this->put("/admin/classes/{$this->class->id}", $data)->assertRedirect();
        $this->put("/admin/classes/{$this->class->id}", $data)->assertRedirect();

        $n = UserNotification::where('user_id', $this->teacher->user_id)->sole();
        $this->assertSame('homeroom_assigned', $n->type);
        $this->assertStringContainsString('8-A', $n->body);
    }

    // ---------- Endpoint ----------

    public function test_list_shows_only_own_notifications_newest_first_with_unread_count(): void
    {
        $this->notify($this->parent, 'Lama');
        Carbon::setTestNow(now()->addMinute());
        $this->notify($this->parent, 'Baru')->update(['read_at' => now()]);
        $this->notify($this->teacher->user, 'Milik guru');
        Sanctum::actingAs($this->parent);

        $this->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items.0.title', 'Baru')
            ->assertJsonPath('data.items.1.read_at', null)
            ->assertJsonPath('data.meta.unread_count', 1)
            ->assertJsonPath('data.meta.current_page', 1)
            ->assertJsonPath('data.meta.last_page', 1)
            ->assertJsonStructure(['data' => ['items' => [['id', 'type', 'title', 'body', 'data', 'read_at', 'created_at']]]]);
    }

    public function test_list_is_paginated_by_twenty(): void
    {
        for ($i = 0; $i < 25; $i++) {
            $this->notify($this->parent, "N{$i}");
        }
        Sanctum::actingAs($this->parent);

        $this->getJson('/api/notifications?page=2')
            ->assertOk()
            ->assertJsonCount(5, 'data.items')
            ->assertJsonPath('data.meta.last_page', 2);
    }

    public function test_mark_one_as_read_only_for_own_notification(): void
    {
        $mine = $this->notify($this->parent, 'Punya wali');
        $theirs = $this->notify($this->teacher->user, 'Punya guru');
        Sanctum::actingAs($this->parent);

        $this->postJson("/api/notifications/{$mine->id}/read")->assertOk()->assertJsonPath('data.unread_count', 0);
        $this->postJson("/api/notifications/{$theirs->id}/read")->assertNotFound();

        $this->assertNotNull($mine->fresh()->read_at);
        $this->assertNull($theirs->fresh()->read_at);
    }

    public function test_read_all_marks_only_own_notifications(): void
    {
        $this->notify($this->parent, 'A');
        $this->notify($this->parent, 'B');
        $theirs = $this->notify($this->teacher->user, 'C');
        Sanctum::actingAs($this->parent);

        $this->postJson('/api/notifications/read-all')->assertOk()->assertJsonPath('data.unread_count', 0);

        $this->assertSame(0, UserNotification::where('user_id', $this->parent->id)->whereNull('read_at')->count());
        $this->assertNull($theirs->fresh()->read_at);
    }

    public function test_delete_one_only_for_own_notification(): void
    {
        $mine = $this->notify($this->parent, 'Punya wali');
        $theirs = $this->notify($this->teacher->user, 'Punya guru');
        Sanctum::actingAs($this->parent);

        $this->deleteJson("/api/notifications/{$theirs->id}")->assertNotFound();
        $this->deleteJson("/api/notifications/{$mine->id}")->assertOk()->assertJsonPath('data.unread_count', 0);

        $this->assertModelMissing($mine);
        $this->assertModelExists($theirs);
    }

    public function test_delete_all_removes_only_own_read_notifications(): void
    {
        $read = $this->notify($this->parent, 'Sudah dibaca');
        $read->update(['read_at' => now()]);
        $unread = $this->notify($this->parent, 'Belum dibaca');
        $theirs = $this->notify($this->teacher->user, 'Punya guru');
        $theirs->update(['read_at' => now()]);
        Sanctum::actingAs($this->parent);

        $this->deleteJson('/api/notifications')
            ->assertOk()
            ->assertJsonPath('data.deleted', 1)
            ->assertJsonPath('data.unread_count', 1);

        $this->assertModelMissing($read);
        $this->assertModelExists($unread);
        $this->assertModelExists($theirs);
    }

    public function test_notifications_older_than_30_days_are_pruned(): void
    {
        $old = $this->notify($this->parent, 'Lama');
        $old->forceFill(['created_at' => now()->subDays(31)])->save();
        $recent = $this->notify($this->parent, 'Baru');
        $recent->forceFill(['created_at' => now()->subDays(29)])->save();

        $this->artisan('model:prune', ['--model' => [UserNotification::class]])->assertSuccessful();

        $this->assertModelMissing($old);
        $this->assertModelExists($recent);
    }

    public function test_admin_cannot_use_notification_endpoints(): void
    {
        Sanctum::actingAs($this->signInAsAdmin());

        $this->getJson('/api/notifications')->assertForbidden();
    }

    // ---------- Helper ----------

    private function attendancePayload(): array
    {
        return ['student_id' => $this->student->id, 'schedule_id' => $this->schedule->id];
    }

    private function notify(User $user, string $title): UserNotification
    {
        return UserNotification::create([
            'user_id' => $user->id,
            'type' => 'student_attendance',
            'title' => $title,
            'body' => 'Isi',
            'data' => [],
        ]);
    }
}
