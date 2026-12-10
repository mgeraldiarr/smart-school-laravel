<?php

namespace Tests\Feature\Admin;

use App\Models\SchoolParent;
use App\Models\User;
use App\Support\PhoneNumber;
use Illuminate\Testing\TestResponse;

class AccountInvitationTest extends AdminTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->signInAsAdmin();
    }

    /** Akun guru baru yang belum pernah dikirim. */
    private function newTeacher(): User
    {
        $teacher = $this->makeTeacher();
        $teacher->update(['phone_number' => '081234567890', 'full_name' => 'Dewi Lestari, S.Pd']);
        $teacher->user->update(['must_change_password' => true]);

        return $teacher->user->fresh();
    }

    /** @return array{0: string, 1: string} [isi pesan, kata sandi awal] */
    private function invite(User $user, string $phone = '6281234567890'): array
    {
        $url = $this->post("/admin/accounts/{$user->id}/invite")->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith("https://wa.me/{$phone}?text=", $url);

        $text = rawurldecode(explode('?text=', $url)[1]);
        $this->assertSame(1, preg_match('/Kata sandi awal: \*([A-Z0-9]{4}-[A-Z0-9]{4})\*/', $text, $m));

        return [$text, $m[1]];
    }

    private function login(string $identifier, string $password): TestResponse
    {
        return $this->postJson('/api/auth/login', compact('identifier', 'password'));
    }

    public function test_account_cannot_be_used_before_it_is_sent(): void
    {
        $teacher = $this->newTeacher();

        $this->login($teacher->username, 'secret123')->assertForbidden()
            ->assertJsonPath('message', 'Akun ini belum diaktifkan. Minta admin sekolah mengirim akun Anda lewat WhatsApp.');
        $this->postJson('/api/auth/teacher/login', ['nuptk' => $teacher->username, 'password' => 'secret123'])->assertForbidden();

        // Orang yang salah sandi tidak diberi tahu status akunnya.
        $this->login($teacher->username, 'tebakan')->assertUnauthorized();
    }

    public function test_teacher_receives_nuptk_and_password_then_must_change_it(): void
    {
        $teacher = $this->newTeacher();

        [$text, $password] = $this->invite($teacher);

        $this->assertStringContainsString('Yth. Bapak/Ibu Dewi Lestari, S.Pd,', $text);
        $this->assertStringContainsString("NUPTK: *{$teacher->username}*", $text);
        $this->login($teacher->username, $password)->assertOk()->assertJsonPath('data.user.must_change_password', true);

        // Salinan dengan huruf kecil dan tanpa tanda hubung tetap diterima.
        $this->login($teacher->username, strtolower(str_replace('-', '', $password)))->assertOk();
    }

    public function test_initial_password_expires_after_seven_days(): void
    {
        $teacher = $this->newTeacher();
        [, $password] = $this->invite($teacher);

        $this->travel(6)->days();
        $this->login($teacher->username, $password)->assertOk();

        $this->travel(2)->days();
        $this->login($teacher->username, $password)->assertForbidden()
            ->assertJsonPath('message', 'Kata sandi awal sudah kedaluwarsa. Minta admin sekolah mengirim yang baru lewat WhatsApp.');
        $this->get('/admin/accounts?status=kedaluwarsa')->assertSee('Dewi Lestari, S.Pd');
        $this->get('/admin/accounts?status=menunggu')->assertDontSee('Dewi Lestari, S.Pd');
    }

    public function test_resending_replaces_password_and_ends_sessions(): void
    {
        $teacher = $this->newTeacher();
        $teacher->update(['must_change_password' => false]);
        $teacher->createToken('hp-hilang');

        [, $first] = $this->invite($teacher);
        $this->assertSame(0, $teacher->tokens()->count());
        $this->assertTrue($teacher->fresh()->must_change_password);

        [, $second] = $this->invite($teacher);
        $this->login($teacher->username, $first)->assertUnauthorized();
        $this->login($teacher->username, $second)->assertOk();
    }

    public function test_parent_message_lists_every_active_child(): void
    {
        $older = $this->makeStudent(['full_name' => 'Kakak', 'nis' => '20260001']);
        $younger = $this->makeStudent(['full_name' => 'Adik', 'nis' => '20260002']);
        $graduated = $this->makeStudent(['full_name' => 'Lulusan', 'nis' => '20200001', 'is_active' => false]);
        $parent = $this->makeParentAccount($older);
        $parent->schoolParent->students()->attach([$younger->id, $graduated->id]);
        $parent->schoolParent->update(['phone_number' => '081234567890']);

        [$text, $password] = $this->invite($parent);

        $this->assertStringContainsString('NIS Kakak: *20260001*', $text);
        $this->assertStringContainsString('NIS Adik: *20260002*', $text);
        $this->assertStringNotContainsString('Lulusan', $text);
        $this->login('20260002', $password)->assertOk()->assertJsonPath('data.student.full_name', 'Adik');
    }

    public function test_two_parents_of_one_child_each_log_in_with_their_own_password(): void
    {
        $student = $this->makeStudent(['nis' => '20260001']);
        $father = $this->makeParentAccount($student);
        $father->schoolParent->update(['phone_number' => '081234567890']);

        $mother = User::create(['email' => 'ibu@example.com', 'password' => 'secret123', 'role' => 'parent', 'is_active' => true]);
        SchoolParent::create(['user_id' => $mother->id, 'full_name' => 'Ibu', 'phone_number' => '081298765432'])
            ->students()->attach($student->id);

        [, $fatherPassword] = $this->invite($father);
        [, $motherPassword] = $this->invite($mother, '6281298765432');

        $this->login('20260001', $fatherPassword)->assertOk()->assertJsonPath('data.user.id', $father->id);
        $this->login('20260001', $motherPassword)->assertOk()->assertJsonPath('data.user.id', $mother->id);
        $this->postJson('/api/auth/parent/login', ['nis' => '20260001', 'password' => $motherPassword])
            ->assertOk()->assertJsonPath('data.user.id', $mother->id);
    }

    public function test_incomplete_or_inactive_accounts_are_not_sent(): void
    {
        $teacher = $this->newTeacher();
        $password = $teacher->password;

        $teacher->teacher->update(['phone_number' => null]);
        $this->post("/admin/accounts/{$teacher->id}/invite")->assertRedirect('/admin/accounts')->assertSessionHas('error');

        $teacher->teacher->update(['phone_number' => '081234567890']);
        $teacher->update(['is_active' => false]);
        $this->post("/admin/accounts/{$teacher->id}/invite")->assertRedirect('/admin/accounts')->assertSessionHas('error');

        $this->assertSame($password, $teacher->fresh()->password);
    }

    public function test_admin_accounts_are_out_of_reach(): void
    {
        $admin = User::where('role', 'admin')->first();

        $this->post("/admin/accounts/{$admin->id}/invite")->assertNotFound();
        $this->patch("/admin/accounts/{$admin->id}/phone", ['phone_number' => '081234567890'])->assertNotFound();
        $this->get('/admin/accounts')->assertOk()->assertSee('Belum ada akun');
    }

    public function test_only_admins_can_send_accounts(): void
    {
        $teacher = $this->newTeacher();
        auth()->logout();

        $this->post("/admin/accounts/{$teacher->id}/invite")->assertRedirect('/admin/login');
        $this->assertNull($teacher->fresh()->invited_at);
    }

    public function test_phone_can_be_fixed_from_the_list(): void
    {
        $teacher = $this->newTeacher();

        $this->patch("/admin/accounts/{$teacher->id}/phone", ['phone_number' => '+62 857-1111-2222'])->assertSessionHas('success');
        $this->assertSame('085711112222', $teacher->teacher->fresh()->phone_number);

        $this->patch("/admin/accounts/{$teacher->id}/phone", ['phone_number' => '123'])->assertSessionHas('error');
        $this->assertSame('085711112222', $teacher->teacher->fresh()->phone_number);
    }

    public function test_list_can_be_searched_and_filtered(): void
    {
        $this->newTeacher();
        $this->makeParentAccount($this->makeStudent(['full_name' => 'Rizky', 'nis' => '20260077']));

        $this->get('/admin/accounts')->assertSee('Dewi Lestari')->assertSee('Budi Pratama')->assertSee('1 akun');
        $this->get('/admin/accounts?peran=wali')->assertSee('Budi Pratama')->assertDontSee('Dewi Lestari');
        $this->get('/admin/accounts?status=belum')->assertSee('Dewi Lestari')->assertDontSee('Budi Pratama');
        $this->get('/admin/accounts?status=aktif')->assertSee('Budi Pratama')->assertDontSee('Dewi Lestari');
        $this->get('/admin/accounts?q=20260077')->assertSee('Budi Pratama')->assertDontSee('Dewi Lestari');
    }

    public function test_phone_numbers_are_normalized(): void
    {
        foreach (['081234567890', '81234567890', '6281234567890', '+62 812-3456-7890', '+62 0812 3456 7890'] as $input) {
            $this->assertSame('081234567890', PhoneNumber::normalize($input), $input);
        }
        foreach ([null, '', '0215551234', '08123', 'abc', '08123456789012345', '+1 415 555 0100'] as $input) {
            $this->assertNull(PhoneNumber::normalize($input), (string) $input);
        }
    }
}
