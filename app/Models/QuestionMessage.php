<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class QuestionMessage extends Model
{
    protected $fillable = ['question_id', 'sender', 'body'];

    public function question()
    {
        return $this->belongsTo(Question::class);
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'sender' => $this->sender,
            'body' => $this->body,
            'created_at' => $this->created_at->timezone('Asia/Jakarta')->toIso8601String(),
        ];
    }
}
