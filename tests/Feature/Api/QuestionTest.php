<?php

namespace Tests\Feature\Api;

use App\Models\Question;
use App\Models\SchoolClass;
use App\Models\SchoolParent;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Admin\AdminTestCase;

/** Tanya Guru (kontrak API §5a). */
class QuestionTest extends AdminTestCase
{
    private Teacher $teacher;
    private SchoolClass $class;
    private Student $student;
    private User $parent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->teacher = $this->makeTeacher();
        $this->class = $this->makeClass('8-A');
        $this->makeSchedule($this->teacher, $this->class);
        $this->student = $this->makeStudent(['class_id' => $this->class->id, 'full_name' => 'Ahmad Rizki']);
        $this->parent = $this->makeParentAccount($this->student);
    }

    private function ask(array $overrides = []): TestResponse
    {
        Sanctum::actingAs($this->parent);

        return $this->postJson('/api/questions', $overrides + [
            'student_id' => $this->student->id,
            'teacher_id' => $this->teacher->id,
            'topic' => 'Nilai',
            'message' => 'Apakah ada remedial?',
        ]);
    }

    public function test_parent_sees_homeroom_first_then_every_subject_teacher(): void
    {
        $homeroom = $this->makeTeacher('2222', 'wali@kelas.id');
        $homeroom->update(['full_name' => 'Zahra']);
        $this->class->update(['homeroom_teacher_id' => $homeroom->id]);
        $this->makeSchedule($this->teacher, $this->class, 'Selasa'); // Dua jam, tetap satu guru.
        $this->makeSchedule($this->makeTeacher('3333', 'lain@kelas.id'), $this->makeClass('9-B'));
        $inactive = $this->makeTeacher('4444', 'nonaktif@kelas.id');
        $inactive->user->update(['is_active' => false]);
        $this->makeSchedule($inactive, $this->class);

        Sanctum::actingAs($this->parent);
        $this->getJson('/api/parent/teachers?student_id='.$this->student->id)
            ->assertOk()
            ->assertJsonPath('data.teachers', [
                ['id' => $homeroom->id, 'name' => 'Zahra', 'is_homeroom' => true, 'subjects' => []],
                ['id' => $this->teacher->id, 'name' => $this->teacher->full_name, 'is_homeroom' => false, 'subjects' => ['Matematika']],
            ])
            ->assertJsonPath('data.topics', Question::TOPICS);
    }

    public function test_question_reaches_the_teacher_and_the_answer_reaches_the_parent(): void
    {
        $id = $this->ask()->assertCreated()->assertJsonPath('data.status', 'Menunggu')->json('data.id');

        $notification = UserNotification::where('user_id', $this->teacher->user_id)->sole();
        $this->assertSame('question_message', $notification->type);
        $this->assertSame($id, $notification->data['question_id']);
        $this->assertStringNotContainsString('remedial', $notification->body); // Isi pesan tidak bocor di layar kunci.

        Sanctum::actingAs($this->teacher->user);
        $this->getJson('/api/questions')->assertJsonPath('data.items.0.unread_count', 1)
            ->assertJsonPath('data.items.0.last_message', 'Apakah ada remedial?')
            ->assertJsonPath('data.items.0.student.class', '8-A');
        $this->postJson("/api/questions/{$id}/messages", ['message' => 'Ada, hari Jumat.'])
            ->assertCreated()->assertJsonPath('data.status', 'Dijawab')->assertJsonCount(2, 'data.messages');

        Sanctum::actingAs($this->parent);
        $this->getJson('/api/questions')->assertJsonPath('data.items.0.unread_count', 1);
        $this->assertSame('Balasan Guru', UserNotification::where('user_id', $this->parent->id)->sole()->title);
    }

    public function test_opening_a_question_marks_messages_and_notifications_read(): void
    {
        $id = $this->ask()->json('data.id');

        Sanctum::actingAs($this->teacher->user);
        $this->getJson("/api/questions/{$id}")->assertOk()->assertJsonPath('data.messages.0.sender', 'parent');

        $this->getJson('/api/questions')->assertJsonPath('data.items.0.unread_count', 0);
        $this->assertNotNull(UserNotification::where('user_id', $this->teacher->user_id)->sole()->read_at);
    }

    public function test_parent_cannot_ask_about_other_children_or_unrelated_teachers(): void
    {
        $other = $this->makeStudent(['class_id' => $this->class->id]);
        $stranger = $this->makeTeacher('3333', 'lain@kelas.id');

        $this->ask(['student_id' => $other->id])->assertNotFound();
        $this->ask(['teacher_id' => $stranger->id])->assertUnprocessable()
            ->assertJsonPath('message', 'Guru ini tidak mengajar anak Anda.');
        $this->ask(['topic' => 'Gosip'])->assertUnprocessable();
        $this->ask(['message' => '   '])->assertUnprocessable();
        $this->ask(['message' => str_repeat('a', 1001)])->assertUnprocessable();
        $this->getJson('/api/parent/teachers?student_id='.$other->id)->assertNotFound();

        $this->assertSame(0, Question::count());
    }

    public function test_conversations_are_private_to_their_parent_and_teacher(): void
    {
        $id = $this->ask()->json('data.id');

        // Guru lain, dan wali kedua dari anak yang sama.
        $otherTeacher = $this->makeTeacher('3333', 'lain@kelas.id');
        $otherParent = User::create(['email' => 'ibu@example.com', 'password' => 'secret123', 'role' => 'parent', 'is_active' => true]);
        SchoolParent::create(['user_id' => $otherParent->id, 'full_name' => 'Ibu'])->students()->attach($this->student->id);

        foreach ([$otherTeacher->user, $otherParent] as $user) {
            Sanctum::actingAs($user);
            $this->getJson('/api/questions')->assertJsonCount(0, 'data.items');
            $this->getJson("/api/questions/{$id}")->assertNotFound();
            $this->postJson("/api/questions/{$id}/messages", ['message' => 'Halo'])->assertNotFound();
            $this->postJson("/api/questions/{$id}/close")->assertNotFound();
        }

        Sanctum::actingAs($this->signInAsAdmin());
        $this->getJson('/api/questions')->assertForbidden();
    }

    public function test_teachers_cannot_start_a_question(): void
    {
        Sanctum::actingAs($this->teacher->user);

        $this->postJson('/api/questions', [
            'student_id' => $this->student->id, 'teacher_id' => $this->teacher->id, 'topic' => 'Nilai', 'message' => 'Halo',
        ])->assertForbidden();
    }

    public function test_closed_question_rejects_replies_and_sinks_below_open_ones(): void
    {
        $closed = $this->ask()->json('data.id');
        $open = $this->ask(['topic' => 'Tugas'])->json('data.id');

        $this->travel(1)->minutes();
        Sanctum::actingAs($this->teacher->user);
        $this->postJson("/api/questions/{$closed}/messages", ['message' => 'Sudah dibahas.'])->assertCreated();
        $this->postJson("/api/questions/{$closed}/close")->assertOk()->assertJsonPath('data.status', 'Selesai');
        $this->postJson("/api/questions/{$closed}/messages", ['message' => 'Lagi'])->assertUnprocessable();

        $this->getJson('/api/questions')->assertJsonPath('data.items.0.id', $open)->assertJsonPath('data.items.1.id', $closed);
    }

    public function test_messages_are_rate_limited(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->ask()->assertCreated();
        }

        $this->ask()->assertStatus(429)->assertJsonPath('message', 'Terlalu banyak pesan. Tunggu sebentar lalu coba lagi.');
    }
}
