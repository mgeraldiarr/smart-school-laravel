<?php

namespace Tests\Feature\Api;

use App\Models\Student;
use App\Models\User;
use Carbon\Carbon;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Admin\AdminTestCase;

/**
 * Pendaftaran wajah oleh admin di aplikasi, dan jaminan bahwa embedding
 * wajah tidak bocor lewat endpoint lain.
 */
class FaceEnrollmentTest extends AdminTestCase
{
    public function test_parent_me_does_not_expose_face_embedding(): void
    {
        $student = $this->makeStudent();
        $student->forceFill(['face_embedding' => [[0.1, 0.2]]])->save();
        Sanctum::actingAs($this->makeParentAccount($student));

        $response = $this->getJson('/api/auth/me')->assertOk();

        $this->assertStringNotContainsString('face_embedding', $response->getContent());
    }

    // ---------- Akses per peran ----------

    public function test_teacher_and_parent_tokens_are_forbidden_on_admin_endpoints(): void
    {
        $student = $this->makeStudent();
        $parent = $this->makeParentAccount($student);
        $teacher = $this->makeTeacher()->user;

        foreach ([$teacher, $parent] as $user) {
            Sanctum::actingAs($user);
            $this->getJson('/api/admin/classes')->assertForbidden();
            $this->getJson("/api/admin/classes/{$student->class_id}/students")->assertForbidden();
            $this->postJson("/api/admin/students/{$student->id}/face-enrollment", $this->payload())->assertForbidden();
            $this->deleteJson("/api/admin/students/{$student->id}/face-enrollment")->assertForbidden();
        }

        $this->assertFalse($student->fresh()->isFaceEnrolled());
    }

    public function test_admin_token_is_forbidden_on_teacher_endpoints(): void
    {
        Sanctum::actingAs($this->makeAdminUser());

        $this->getJson('/api/teacher/schedules')->assertForbidden();
    }

    // ---------- Daftar kelas & siswa ----------

    public function test_classes_list_counts_enrolled_active_students(): void
    {
        $class = $this->makeClass('8-A');
        $enrolled = $this->makeStudent(['class_id' => $class->id]);
        $this->makeStudent(['class_id' => $class->id]);
        $this->makeStudent(['class_id' => $class->id]);
        $inactive = $this->makeStudent(['class_id' => $class->id, 'is_active' => false]);
        $this->markEnrolled($enrolled);
        $this->markEnrolled($inactive);
        Sanctum::actingAs($this->makeAdminUser());

        $this->getJson('/api/admin/classes')
            ->assertOk()
            ->assertJsonPath('data.0.name', '8-A')
            ->assertJsonPath('data.0.total_students', 3)
            ->assertJsonPath('data.0.face_enrolled', 1);
    }

    public function test_class_students_search_by_name_or_nis(): void
    {
        $class = $this->makeClass('8-A');
        $ahmad = $this->makeStudent(['class_id' => $class->id, 'full_name' => 'Ahmad Rizki', 'nis' => '20260001']);
        $this->makeStudent(['class_id' => $class->id, 'full_name' => 'Budi Santoso', 'nis' => '20260002']);
        $this->markEnrolled($ahmad);
        Sanctum::actingAs($this->makeAdminUser());

        $this->getJson("/api/admin/classes/{$class->id}/students?search=ahmad")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.nis', '20260001')
            ->assertJsonPath('data.0.face_enrolled', true)
            ->assertJsonPath('data.0.face_enrolled_at', '2026-11-20T09:12:00+07:00');

        $this->getJson("/api/admin/classes/{$class->id}/students?search=0002")
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.full_name', 'Budi Santoso')
            ->assertJsonPath('data.0.face_enrolled', false)
            ->assertJsonPath('data.0.face_enrolled_at', null);
    }

    public function test_unknown_class_returns_404(): void
    {
        Sanctum::actingAs($this->makeAdminUser());

        $this->getJson('/api/admin/classes/999/students')->assertNotFound();
    }

    // ---------- Pendaftaran ----------

    public function test_enroll_stores_samples_version_and_time(): void
    {
        $student = $this->makeStudent();
        Sanctum::actingAs($this->makeAdminUser());

        $this->postJson("/api/admin/students/{$student->id}/face-enrollment", $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.student_id', $student->id)
            ->assertJsonPath('data.face_enrolled', true)
            ->assertJsonPath('data.samples', 3);

        $student->refresh();
        $this->assertCount(3, $student->face_embedding);
        $this->assertCount(192, $student->face_embedding[0]);
        $this->assertSame('mobilefacenet-v1', $student->face_model_version);
        $this->assertNotNull($student->face_enrolled_at);
    }

    #[DataProvider('invalidPayloads')]
    public function test_enroll_rejects_invalid_payloads(callable $makePayload): void
    {
        $student = $this->makeStudent();
        Sanctum::actingAs($this->makeAdminUser());

        $this->postJson("/api/admin/students/{$student->id}/face-enrollment", $makePayload($this))
            ->assertStatus(422);

        $this->assertFalse($student->fresh()->isFaceEnrolled());
    }

    public static function invalidPayloads(): array
    {
        return [
            '2 sampel' => [fn (self $t) => $t->payload(samples: 2)],
            '6 sampel' => [fn (self $t) => $t->payload(samples: 6)],
            'panjang 191' => [fn (self $t) => $t->payload(length: 191)],
            'liveness gagal' => [fn (self $t) => ['liveness_passed' => false] + $t->payload()],
            'model lain' => [fn (self $t) => ['model_version' => 'lain-v2'] + $t->payload()],
            'bukan angka' => [function (self $t) {
                $payload = $t->payload();
                $payload['embeddings'][0][0] = 'abc';

                return $payload;
            }],
        ];
    }

    public function test_reenroll_overwrites_previous_samples(): void
    {
        $student = $this->makeStudent();
        Sanctum::actingAs($this->makeAdminUser());
        $url = "/api/admin/students/{$student->id}/face-enrollment";

        $this->postJson($url, $this->payload(samples: 5, value: 0.1))->assertCreated();
        $this->postJson($url, $this->payload(samples: 3, value: 0.9))->assertCreated();

        $student->refresh();
        $this->assertCount(3, $student->face_embedding);
        $this->assertEqualsWithDelta(0.9, $student->face_embedding[0][0], 1e-9);
    }

    public function test_enroll_rejects_face_of_another_student_until_confirmed(): void
    {
        $budi = $this->makeStudent(['full_name' => 'Budi Santoso', 'class_id' => $this->makeClass('8-A')->id]);
        $this->markEnrolled($budi);
        $student = $this->makeStudent();
        Sanctum::actingAs($this->makeAdminUser());
        $url = "/api/admin/students/{$student->id}/face-enrollment";

        $response = $this->postJson($url, $this->payload())
            ->assertStatus(409)
            ->assertJsonCount(1, 'data.matches')
            ->assertJsonPath('data.matches.0.student_id', $budi->id)
            ->assertJsonPath('data.matches.0.name', 'Budi Santoso')
            ->assertJsonPath('data.matches.0.class', '8-A');
        $this->assertStringNotContainsString('face_embedding', $response->getContent());
        $this->assertFalse($student->fresh()->isFaceEnrolled());

        $this->postJson($url, ['allow_duplicate' => true] + $this->payload())->assertCreated();
        $this->assertTrue($student->fresh()->isFaceEnrolled());
    }

    public function test_enroll_ignores_different_faces_and_inactive_students(): void
    {
        // Setengah angka berlawanan tanda: kemiripan cosinus 0.
        $different = $this->makeStudent();
        $this->markEnrolled($different);
        $different->forceFill([
            'face_embedding' => [[...array_fill(0, 96, 0.05), ...array_fill(0, 96, -0.05)]],
        ])->save();
        $this->markEnrolled($this->makeStudent(['is_active' => false]));
        $student = $this->makeStudent();
        Sanctum::actingAs($this->makeAdminUser());

        $this->postJson("/api/admin/students/{$student->id}/face-enrollment", $this->payload())->assertCreated();
    }

    public function test_delete_clears_enrollment(): void
    {
        $student = $this->makeStudent();
        $this->markEnrolled($student);
        Sanctum::actingAs($this->makeAdminUser());

        $this->deleteJson("/api/admin/students/{$student->id}/face-enrollment")->assertOk();

        $student->refresh();
        $this->assertFalse($student->isFaceEnrolled());
        $this->assertNull($student->face_embedding);
        $this->assertNull($student->face_model_version);
    }

    public function test_delete_unenrolled_student_returns_200(): void
    {
        $student = $this->makeStudent();
        Sanctum::actingAs($this->makeAdminUser());

        $this->deleteJson("/api/admin/students/{$student->id}/face-enrollment")->assertOk();
    }

    public function test_enroll_unknown_student_returns_404(): void
    {
        Sanctum::actingAs($this->makeAdminUser());

        $this->postJson('/api/admin/students/999/face-enrollment', $this->payload())->assertNotFound();
    }

    // ---------- Helper ----------

    public function payload(int $samples = 3, int $length = 192, float $value = 0.05): array
    {
        return [
            'model_version' => 'mobilefacenet-v1',
            'embeddings' => array_fill(0, $samples, array_fill(0, $length, $value)),
            'liveness_passed' => true,
        ];
    }

    private function markEnrolled(Student $student): void
    {
        $student->forceFill([
            'face_embedding' => [array_fill(0, 192, 0.05)],
            'face_model_version' => 'mobilefacenet-v1',
            'face_enrolled_at' => Carbon::parse('2026-11-20 09:12:00', 'Asia/Jakarta'),
        ])->save();
    }

    private function makeAdminUser(): User
    {
        return User::create([
            'email' => 'admin@example.com',
            'username' => 'admin',
            'password' => 'secret123',
            'role' => 'admin',
            'is_active' => true,
        ]);
    }
}
