<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SchoolClass extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'grade',
        'academic_year',
        'homeroom_teacher_id',
    ];

    public function students() {
        return $this->hasMany(Student::class, 'class_id');
    }

    public function schedules() {
        return $this->hasMany(Schedule::class, 'class_id');
    }

    /** Wali kelas (boleh kosong). */
    public function homeroomTeacher() {
        return $this->belongsTo(Teacher::class, 'homeroom_teacher_id');
    }
}
