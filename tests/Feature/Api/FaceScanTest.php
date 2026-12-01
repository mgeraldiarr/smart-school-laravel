<?php

namespace Tests\Feature\Api;

use App\Models\Attendance;
use App\Models\Schedule;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Teacher;
use Carbon\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Admin\AdminTestCase;

/**
 * Scan wajah oleh guru (opsi A): HP mengunduh galeri embedding kelas, mencocokkan
 * di perangkat, lalu mengirim siswa yang cocok beserta skor kemiripannya.
 */
class FaceScanTest extends AdminTestCase
{
    private Teacher $teacher;
    private SchoolClass $class;
    private Schedule $schedule;
    private Student $enrolled;

    protected function setUp(): void
    {
        parent::setUp();
        // Senin 07:30 WIB, di dalam jam pelajaran 07:00-08:00.
        Carbon::setTestNow(Carbon::parse('2026-11-23 07:30:00', 'Asia/Jakarta'));

        $this->teacher = $this->makeTeacher();
        $this->class = $this->makeClass('8-A');
        $this->schedule = $this->makeSchedule($this->teacher, $this->class, 'Senin');
        $this->enrolled = $this->enroll($this->makeStudent(['class_id' => $this->class->id, 'full_name' => 'Ahmad Rizki']));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---------- Galeri ----------

    public function test_gallery_returns_only_enrolled_active_students_of_the_class(): void
    {
        $this->makeStudent(['class_id' => $this->class->id, 'full_name' => 'Belum Daftar']);
        $this->enroll($this->makeStudent(['class_id' => $this->class->id, 'is_active' => false]));
        $this->enroll($this->makeStudent(['class_id' => $this->makeClass('9-B')->id]));
        $this->enroll($this->makeStudent(['class_id' => $this->class->id]), 'model-lama');
        Sanctum::actingAs($this->teacher->user);

        $response = $this->getJson($this->galleryUrl())
            ->assertOk()
            ->assertJsonPath('data.model_version', 'mobilefacenet-v1')
            ->assertJsonPath('data.threshold', 0.75)
            ->assertJsonPath('data.total_students', 3)
            ->assertJsonPath('data.not_enrolled', 2);

        $students = $response->json('data.students');
        $this->assertCount(1, $students);
        $this->assertSame($this->enrolled->id, $students[0]['student_id']);
        $this->assertSame('Ahmad Rizki', $students[0]['name']);
        $this->assertCount(3, $students[0]['embeddings']);
        $this->assertCount(192, $students[0]['embeddings'][0]);
        $this->assertSame('Belum_Absen', $students[0]['status']);
    }

    public function test_gallery_includes_todays_attendance_status(): void
    {
        $this->makeAttendance($this->enrolled, $this->schedule, '2026-11-23');
        Sanctum::actingAs($this->teacher->user);

        $this->getJson($this->galleryUrl())
            ->assertOk()
            ->assertJsonPath('data.students.0.status', 'Hadir');
    }

    public function test_gallery_is_only_for_the_schedule_owner(): void
    {
        Sanctum::actingAs($this->makeTeacher('9999888877776666', 'lain@example.com')->user);

        $this->getJson($this->galleryUrl())->assertForbidden();
    }

    public function test_gallery_only_on_the_schedule_day(): void
    {
        // Selasa: jadwal ini hanya hari Senin.
        Carbon::setTestNow(Carbon::parse('2026-11-24 07:30:00', 'Asia/Jakarta'));
        Sanctum::actingAs($this->teacher->user);

        $this->getJson($this->galleryUrl())->assertStatus(422);
    }

    public function test_gallery_is_forbidden_for_parents(): void
    {
        Sanctum::actingAs($this->makeParentAccount($this->enrolled));

        $this->getJson($this->galleryUrl())->assertForbidden();
    }

    // ---------- Simpan hasil scan ----------

    public function test_scan_with_score_above_threshold_records_hadir(): void
    {
        Sanctum::actingAs($this->teacher->user);

        $this->postJson('/api/attendance/face-scan', $this->payload(0.82))
            ->assertCreated()
            ->assertJsonPath('data.student_name', 'Ahmad Rizki')
            ->assertJsonPath('data.status', 'Hadir')
            ->assertJsonPath('data.method', 'face_scan');

        $this->assertEqualsWithDelta(0.82, Attendance::firstOrFail()->confidence_score, 0.001);
    }

    public function test_scan_below_threshold_is_rejected(): void
    {
        Sanctum::actingAs($this->teacher->user);

        $this->postJson('/api/attendance/face-scan', $this->payload(0.74))->assertStatus(422);
        $this->assertSame(0, Attendance::count());
    }

    public function test_scan_requires_confidence_score(): void
    {
        Sanctum::actingAs($this->teacher->user);

        $this->postJson('/api/attendance/face-scan', [
            'student_id' => $this->enrolled->id,
            'schedule_id' => $this->schedule->id,
        ])->assertStatus(422)->assertJsonValidationErrors('confidence_score');
    }

    public function test_scan_of_student_without_face_data_is_rejected(): void
    {
        $plain = $this->makeStudent(['class_id' => $this->class->id]);
        Sanctum::actingAs($this->teacher->user);

        $this->postJson('/api/attendance/face-scan', [
            'student_id' => $plain->id,
            'schedule_id' => $this->schedule->id,
            'confidence_score' => 0.9,
        ])->assertStatus(422);
        $this->assertSame(0, Attendance::count());
    }

    // ---------- Helper ----------

    private function galleryUrl(): string
    {
        return '/api/teacher/attendance/face-embeddings?schedule_id='.$this->schedule->id;
    }

    private function payload(float $score): array
    {
        return [
            'student_id' => $this->enrolled->id,
            'schedule_id' => $this->schedule->id,
            'confidence_score' => $score,
        ];
    }

    private function enroll(Student $student, string $model = 'mobilefacenet-v1'): Student
    {
        $student->forceFill([
            'face_embedding' => array_fill(0, 3, array_fill(0, 192, 0.072)),
            'face_model_version' => $model,
            'face_enrolled_at' => now(),
        ])->save();

        return $student;
    }
}
