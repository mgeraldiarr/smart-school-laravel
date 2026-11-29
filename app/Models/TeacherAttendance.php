<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Kehadiran guru untuk satu jadwal pada satu tanggal. `date` disimpan sebagai
 * teks `Y-m-d` (tanpa cast) agar cocok dengan query `where('date', ...)`.
 */
class TeacherAttendance extends Model
{
    /** Belum ada baris untuk jadwal & tanggal itu; hanya muncul di respons. */
    public const NOT_CONFIRMED = 'Belum_Konfirmasi';

    public const REASONS = ['Sakit', 'Izin', 'Dinas', 'Rapat', 'Lainnya'];

    protected $fillable = [
        'schedule_id',
        'date',
        'teacher_id',
        'status',
        'reason',
        'note',
        'substitute_teacher_id',
        'confirmed_by_teacher_id',
        'confirmed_at',
    ];

    public function schedule()
    {
        return $this->belongsTo(Schedule::class);
    }

    public function teacher()
    {
        return $this->belongsTo(Teacher::class);
    }

    public function substitute()
    {
        return $this->belongsTo(Teacher::class, 'substitute_teacher_id');
    }

    public function isStarted(): bool
    {
        return $this->confirmed_at !== null;
    }

    public function isSubstituted(): bool
    {
        return $this->status === 'Digantikan' && $this->substitute_teacher_id !== null;
    }
}
