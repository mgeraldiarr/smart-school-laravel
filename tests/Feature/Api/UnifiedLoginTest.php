<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Admin\AdminTestCase;

/**
 * POST /auth/login: satu kolom isian untuk guru (NUPTK), wali (NIS), dan
 * admin (username). Kegagalan apa pun memberi pesan yang sama, supaya orang
 * luar tidak bisa menebak NUPTK/NIS yang terdaftar.
 */
class UnifiedLoginTest extends AdminTestCase
{
    private const FAILED = 'NUPTK/NIS atau kata sandi salah.';

    public function test_teacher_logs_in_with_nuptk(): void
    {
        $teacher = $this->makeTeacher('1111222233334444');

        $this->login('1111222233334444', 'secret123')
            ->assertOk()
            ->assertJsonPath('data.user.role', 'teacher')
            ->assertJsonPath('data.teacher.nuptk', $teacher->nuptk)
            ->assertJsonStructure(['data' => ['token']]);
    }

    public function test_parent_logs_in_with_nis(): void
    {
        $student = $this->makeStudent();
        $this->makeParentAccount($student);

        $this->login($student->nis, 'secret123')
            ->assertOk()
            ->assertJsonPath('data.user.role', 'parent')
            ->assertJsonPath('data.student.nis', $student->nis);
    }

    public function test_admin_logs_in_with_username(): void
    {
        $this->makeAdmin();

        $this->login('admin', 'secret123')
            ->assertOk()
            ->assertJsonPath('data.user.role', 'admin')
            ->assertJsonPath('data.admin.username', 'admin');
    }

    public function test_unknown_identifier_and_wrong_password_give_identical_401(): void
    {
        $this->makeTeacher('1111222233334444');

        $unknown = $this->login('9999999999999999', 'secret123')->assertUnauthorized();
        $wrong = $this->login('1111222233334444', 'salah123')->assertUnauthorized();

        $this->assertSame(self::FAILED, $unknown->json('message'));
        $this->assertSame(self::FAILED, $wrong->json('message'));
    }

    public function test_inactive_account_with_correct_password_gets_403(): void
    {
        $this->makeTeacher('1111222233334444')->user->update(['is_active' => false]);

        $this->login('1111222233334444', 'secret123')->assertForbidden();
    }

    public function test_inactive_account_with_wrong_password_gets_401(): void
    {
        $this->makeTeacher('1111222233334444')->user->update(['is_active' => false]);

        $this->login('1111222233334444', 'salah123')
            ->assertUnauthorized()
            ->assertJsonPath('message', self::FAILED);
    }

    public function test_nis_without_parent_account_gets_401(): void
    {
        $student = $this->makeStudent();

        $this->login($student->nis, 'secret123')
            ->assertUnauthorized()
            ->assertJsonPath('message', self::FAILED);
    }

    public function test_login_is_throttled_after_five_attempts(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->login('admin', 'salah123')->assertUnauthorized();
        }

        $this->login('admin', 'salah123')->assertStatus(429);
    }

    public function test_deprecated_login_routes_are_throttled_too(): void
    {
        $this->makeTeacher('1111222233334444');

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/teacher/login', ['nuptk' => '1111222233334444', 'password' => 'salah123']);
        }

        $this->postJson('/api/auth/teacher/login', ['nuptk' => '1111222233334444', 'password' => 'salah123'])
            ->assertStatus(429);
    }

    public function test_admin_me_returns_admin_profile(): void
    {
        Sanctum::actingAs($this->makeAdmin());

        $this->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.role', 'admin')
            ->assertJsonPath('data.profile.username', 'admin');
    }

    private function login(string $identifier, string $password)
    {
        return $this->postJson('/api/auth/login', ['identifier' => $identifier, 'password' => $password]);
    }

    private function makeAdmin(): User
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
