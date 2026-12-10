<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Percakapan Tanya Guru antara satu wali dan satu guru tentang satu anak. */
class Question extends Model
{
    public const TOPICS = ['Kehadiran', 'Nilai', 'Tugas', 'Perilaku', 'Lainnya'];

    public const WAITING = 'Menunggu';

    public const ANSWERED = 'Dijawab';

    public const CLOSED = 'Selesai';

    protected $fillable = [
        'parent_id', 'student_id', 'teacher_id', 'topic',
        'last_sender', 'last_message_at', 'parent_read_id', 'teacher_read_id', 'closed_at',
    ];

    protected $casts = [
        'last_message_at' => 'datetime',
        'closed_at' => 'datetime',
    ];

    public function parent()
    {
        return $this->belongsTo(SchoolParent::class, 'parent_id');
    }

    public function student()
    {
        return $this->belongsTo(Student::class);
    }

    public function teacher()
    {
        return $this->belongsTo(Teacher::class);
    }

    public function messages()
    {
        return $this->hasMany(QuestionMessage::class)->orderBy('id');
    }

    public function latestMessage()
    {
        return $this->hasOne(QuestionMessage::class)->latestOfMany();
    }

    /** Hanya percakapan milik pengguna ini; peran lain tidak mendapat apa pun. */
    public function scopeOwnedBy(Builder $query, User $user): Builder
    {
        return match ($user->role) {
            'parent' => $query->whereHas('parent', fn ($q) => $q->where('user_id', $user->id)),
            'teacher' => $query->whereHas('teacher', fn ($q) => $q->where('user_id', $user->id)),
            default => $query->whereRaw('1 = 0'),
        };
    }

    /** Tambahkan `unread_count`: pesan lawan bicara yang belum dilihat $role. */
    public function scopeWithUnreadCount(Builder $query, string $role): Builder
    {
        return $query->withCount(['messages as unread_count' => fn ($q) => $q
            ->where('sender', '!=', $role)
            ->whereColumn('question_messages.id', '>', "questions.{$role}_read_id")]);
    }

    public function status(): string
    {
        return match (true) {
            $this->closed_at !== null => self::CLOSED,
            $this->last_sender === 'teacher' => self::ANSWERED,
            default => self::WAITING,
        };
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'topic' => $this->topic,
            'status' => $this->status(),
            'student' => [
                'id' => $this->student_id,
                'name' => $this->student->full_name,
                'class' => $this->student->schoolClass->name ?? '-',
            ],
            'teacher' => ['id' => $this->teacher_id, 'name' => $this->teacher->full_name],
            'parent' => ['id' => $this->parent_id, 'name' => $this->parent->full_name],
            'last_message' => $this->latestMessage?->body,
            'last_sender' => $this->last_sender,
            'last_message_at' => $this->last_message_at->timezone('Asia/Jakarta')->toIso8601String(),
            'unread_count' => (int) ($this->unread_count ?? 0),
        ];
    }
}
