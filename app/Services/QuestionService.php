<?php

namespace App\Services;

use App\Models\Question;
use App\Models\QuestionMessage;
use App\Models\Schedule;
use App\Models\SchoolParent;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Tanya Guru: wali bertanya ke guru yang mengajar anaknya, guru membalas. */
class QuestionService
{
    public function __construct(private NotificationService $notifications) {}

    /**
     * Guru yang boleh ditanya tentang siswa ini: wali kelas (paling atas) dan
     * semua guru mapel di kelasnya. Guru yang akunnya nonaktif tidak termasuk.
     *
     * @return Collection<int, array{id: int, name: string, is_homeroom: bool, subjects: array<int, string>}>
     */
    public function teachersOf(Student $student): Collection
    {
        $schedules = Schedule::with(['teacher.user', 'subject'])
            ->where('class_id', $student->class_id)
            ->get()
            ->groupBy('teacher_id');
        $homeroom = $student->schoolClass?->homeroomTeacher;

        return $schedules->map(fn ($items) => $items->first()->teacher)
            ->push($homeroom)
            ->filter(fn (?Teacher $teacher) => $teacher?->user?->is_active)
            ->unique('id')
            ->map(fn (Teacher $teacher) => [
                'id' => $teacher->id,
                'name' => $teacher->full_name,
                'is_homeroom' => $teacher->id === $homeroom?->id,
                'subjects' => ($schedules->get($teacher->id) ?? collect())
                    ->map(fn ($s) => $s->subject->name ?? null)->filter()->unique()->sort()->values()->all(),
            ])
            ->sortBy([['is_homeroom', 'desc'], ['name', 'asc']])
            ->values();
    }

    public function ask(SchoolParent $parent, Student $student, int $teacherId, string $topic, string $body): Question
    {
        return DB::transaction(function () use ($parent, $student, $teacherId, $topic, $body) {
            $question = Question::create([
                'parent_id' => $parent->id,
                'student_id' => $student->id,
                'teacher_id' => $teacherId,
                'topic' => $topic,
                'last_sender' => 'parent',
                'last_message_at' => now(),
            ]);
            $this->addMessage($question, 'parent', $body);
            $this->notifications->questionMessage($question, 'parent', isNew: true);

            return $question;
        });
    }

    public function reply(Question $question, string $sender, string $body): QuestionMessage
    {
        return DB::transaction(function () use ($question, $sender, $body) {
            $message = $this->addMessage($question, $sender, $body);
            $this->notifications->questionMessage($question, $sender);

            return $message;
        });
    }

    /** Percakapan dibuka: semua pesan dan notifikasinya dianggap sudah dilihat. */
    public function markRead(Question $question, User $user): void
    {
        $question->update(["{$user->role}_read_id" => $question->messages()->reorder()->max('id') ?? 0]);

        UserNotification::where('user_id', $user->id)
            ->where('type', NotificationService::QUESTION_MESSAGE)
            ->where('data->question_id', $question->id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);
    }

    private function addMessage(Question $question, string $sender, string $body): QuestionMessage
    {
        $message = $question->messages()->create(['sender' => $sender, 'body' => $body]);

        $question->update([
            'last_sender' => $sender,
            'last_message_at' => $message->created_at,
            "{$sender}_read_id" => $message->id, // Pengirim tentu sudah membaca sampai pesannya sendiri.
        ]);

        return $message;
    }
}
