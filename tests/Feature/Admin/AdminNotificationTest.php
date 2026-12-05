<?php

namespace Tests\Feature\Admin;

use App\Models\Schedule;
use App\Models\ScheduleException;
use App\Models\Teacher;
use App\Models\TeacherAttendance;
use App\Models\User;
use App\Models\UserNotification;
use Carbon\Carbon;
use Laravel\Sanctum\Sanctum;

/** Notifikasi admin di web: guru berhalangan, kelas belum dimulai, pengganti belum ditunjuk. */
class AdminNotificationTest extends AdminTestCase
{
    private User $admin;
    private Teacher $teacher;
    private Schedule $schedule; // Senin 07:00-08:00

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('2026-11-23 06:00:00'); // Senin
        $this->admin = $this->signInAsAdmin();
        $this->teacher = $this->makeTeacher();
        $this->schedule = $this->makeSchedule($this->teacher, $this->makeClass('8-A'), 'Senin');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function at(string $time): void
    {
        Carbon::setTestNow(Carbon::parse($time, 'Asia/Jakarta'));
    }

    private function adminNotes(?string $type = null)
    {
        return UserNotification::where('user_id', $this->admin->id)->when($type, fn ($q) => $q->where('type', $type))->get();
    }

    private function report(string $status = 'Berhalangan'): TeacherAttendance
    {
        return TeacherAttendance::create([
            'schedule_id' => $this->schedule->id, 'date' => '2026-11-23', 'teacher_id' => $this->teacher->id,
            'status' => $status, 'reason' => 'Sakit',
        ]);
    }

    public function test_teacher_report_notifies_admin_with_link_to_assign_substitute(): void
    {
        Sanctum::actingAs($this->teacher->user);
        $this->postJson('/api/teacher/attendance/unavailable', [
            'schedule_id' => $this->schedule->id, 'date' => '2026-11-23', 'reason' => 'Sakit',
        ])->assertCreated();

        $note = $this->adminNotes('teacher_unavailable')->sole();
        $this->assertStringContainsString($this->teacher->full_name, $note->body);
        $record = TeacherAttendance::sole();
        $this->assertSame("/admin/substitutions/{$record->id}/edit", $note->data['url']);

        // Diklik dari lonceng: ditandai dibaca, lalu diarahkan ke halaman tunjuk pengganti.
        $this->actingAs($this->admin)->get("/admin/notifications/{$note->id}/open")
            ->assertRedirect("/admin/substitutions/{$record->id}/edit");
        $this->assertNotNull($note->fresh()->read_at);
    }

    public function test_lesson_not_started_alert_is_sent_once_after_ten_minutes(): void
    {
        $this->at('2026-11-23 07:09:00');
        $this->artisan('attendance:alert-admins')->assertSuccessful();
        $this->assertCount(0, $this->adminNotes());

        $this->at('2026-11-23 07:10:00');
        $this->artisan('attendance:alert-admins')->assertSuccessful();
        $this->at('2026-11-23 07:15:00');
        $this->artisan('attendance:alert-admins')->assertSuccessful();

        $note = $this->adminNotes('lesson_not_started')->sole();
        $this->assertStringContainsString('belum mulai mengajar', $note->body);
        $this->assertSame("/admin/teachers/{$this->teacher->id}/edit", $note->data['url']);
    }

    public function test_no_alert_when_teacher_started_or_lesson_cancelled(): void
    {
        TeacherAttendance::create([
            'schedule_id' => $this->schedule->id, 'date' => '2026-11-23', 'teacher_id' => $this->teacher->id,
            'status' => 'Hadir', 'confirmed_by_teacher_id' => $this->teacher->id, 'confirmed_at' => '06:58:00',
        ]);
        $other = $this->makeSchedule($this->makeTeacher('9999888877776666', 'b@example.com'), $this->makeClass('9-B'), 'Senin');
        ScheduleException::create([
            'type' => 'jam_kosong', 'start_date' => '2026-11-23', 'end_date' => '2026-11-23',
            'class_id' => $other->class_id, 'schedule_id' => $other->id, 'note' => 'Rapat',
        ]);

        $this->at('2026-11-23 07:20:00');
        $this->artisan('attendance:alert-admins')->assertSuccessful();

        $this->assertCount(0, $this->adminNotes());
    }

    public function test_substitute_pending_alert_thirty_minutes_before(): void
    {
        $record = $this->report();

        $this->at('2026-11-23 06:29:00');
        $this->artisan('attendance:alert-admins');
        $this->assertCount(0, $this->adminNotes('substitute_pending'));

        $this->at('2026-11-23 06:30:00');
        $this->artisan('attendance:alert-admins');
        $this->at('2026-11-23 06:45:00');
        $this->artisan('attendance:alert-admins');

        $note = $this->adminNotes('substitute_pending')->sole();
        $this->assertStringContainsString('30 menit lagi', $note->body);
        $this->assertSame("/admin/substitutions/{$record->id}/edit", $note->data['url']);

        // Setelah jam mulai, belum ada pengganti: kelas belum dimulai, dengan keterangan berhalangan.
        $this->at('2026-11-23 07:10:00');
        $this->artisan('attendance:alert-admins');
        $this->assertStringContainsString('belum ada pengganti', $this->adminNotes('lesson_not_started')->sole()->body);
    }

    public function test_no_substitute_reminder_once_assigned(): void
    {
        $record = $this->report('Digantikan');
        $record->update(['substitute_teacher_id' => $this->makeTeacher('9999888877776666', 'b@example.com')->id]);

        $this->at('2026-11-23 06:40:00');
        $this->artisan('attendance:alert-admins');

        $this->assertCount(0, $this->adminNotes());
    }

    public function test_feed_and_read_all(): void
    {
        UserNotification::create(['user_id' => $this->admin->id, 'type' => 'teacher_unavailable', 'title' => 'A', 'body' => 'x', 'data' => []]);
        UserNotification::create(['user_id' => $this->teacher->user_id, 'type' => 'x', 'title' => 'Bukan milik admin', 'body' => 'x', 'data' => []]);

        $this->getJson('/admin/notifications/feed')
            ->assertOk()
            ->assertJsonPath('unread_count', 1)
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.title', 'A');

        $this->postJson('/admin/notifications/read-all')->assertOk()->assertJsonPath('unread_count', 0);
        $this->getJson('/admin/notifications/feed')->assertJsonPath('unread_count', 0);
    }

    public function test_cannot_open_other_users_notification_and_external_urls_are_ignored(): void
    {
        $foreign = UserNotification::create(['user_id' => $this->teacher->user_id, 'type' => 'x', 'title' => 'x', 'body' => 'x', 'data' => []]);
        $this->get("/admin/notifications/{$foreign->id}/open")->assertNotFound();

        $evil = UserNotification::create(['user_id' => $this->admin->id, 'type' => 'x', 'title' => 'x', 'body' => 'x', 'data' => ['url' => '//evil.example']]);
        $this->get("/admin/notifications/{$evil->id}/open")->assertRedirect(route('admin.dashboard'));
    }

    public function test_layout_shows_bell(): void
    {
        $this->get('/admin/dashboard')->assertOk()->assertSee('data-notifications', false);
    }
}
