<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\Grade;
use App\Models\Schedule;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\TeacherAttendance;
use App\Models\UserNotification;
use Carbon\Carbon;

/**
 * Membuat notifikasi di aplikasi saat ada kejadian nyata. Jenis (`type`) yang
 * dipakai tercantum di kontrak API §5. Push (FCM) belum ada: aplikasi mengambil
 * daftar ini saat dibuka atau ditarik refresh.
 */
class NotificationService
{
    /** Presensi anak tercatat atau statusnya berubah → semua wali siswa tersebut. */
    public function attendanceRecorded(Attendance $attendance): void
    {
        $attendance->loadMissing(['student.parents', 'schedule.subject']);
        $student = $attendance->student;
        $subject = $attendance->schedule->subject->name ?? 'pelajaran';
        $time = Carbon::parse($attendance->check_in_time)->format('H:i');

        [$type, $title, $body] = match ($attendance->status) {
            'Hadir' => ['student_attendance', 'Kehadiran Siswa', "{$student->full_name} hadir pada {$subject} pukul {$time} WIB."],
            'Alpa' => ['student_absent', 'Siswa Tidak Hadir', $attendance->method === 'auto_close'
                ? "{$student->full_name} tercatat Alpa pada {$subject} karena belum diabsen sampai pelajaran selesai (otomatis). Hubungi guru bila ada kekeliruan."
                : "{$student->full_name} tercatat Alpa (tanpa keterangan) pada {$subject}."],
            default => ['student_attendance', 'Kehadiran Siswa', "{$student->full_name} tercatat {$attendance->status} pada {$subject}."],
        };

        $this->toParents($student, $type, $title, $body, [
            'student_id' => $student->id,
            'schedule_id' => $attendance->schedule_id,
            'date' => Carbon::parse($attendance->date)->toDateString(),
            'status' => $attendance->status,
        ]);
    }

    /** Nilai baru diinput, atau angkanya diubah guru → wali siswa. */
    public function gradeSaved(Grade $grade, bool $isNew): void
    {
        $grade->loadMissing(['student.parents', 'subject']);
        $subject = $grade->subject->name ?? 'pelajaran';
        $score = rtrim(rtrim(number_format((float) $grade->score, 2, '.', ''), '0'), '.');

        $this->toParents(
            $grade->student,
            $isNew ? 'grade_posted' : 'grade_updated',
            $isNew ? 'Nilai Baru' : 'Nilai Diperbarui',
            $isNew
                ? "Nilai {$grade->assessment_type} {$subject} ({$grade->title}): {$score}."
                : "Nilai {$grade->assessment_type} {$subject} ({$grade->title}) diubah menjadi {$score}.",
            ['grade_id' => $grade->id, 'student_id' => $grade->student_id, 'subject_id' => $grade->subject_id],
        );
    }

    /** Admin menambah, mengubah, atau menghapus jadwal mengajar seorang guru. */
    public function scheduleChanged(Schedule $schedule, Teacher $teacher, string $action): void
    {
        $schedule->loadMissing(['schoolClass', 'subject']);
        $what = ($schedule->subject->name ?? 'Pelajaran').' kelas '.($schedule->schoolClass->name ?? '-')
            .", {$schedule->day_of_week} ".substr($schedule->start_time, 0, 5).'-'.substr($schedule->end_time, 0, 5);

        $body = match ($action) {
            'created' => "Jadwal baru: {$what}.",
            'removed' => "Jadwal dihapus atau dialihkan: {$what}.",
            default => "Jadwal diubah menjadi: {$what}.",
        };

        $this->send($teacher->user_id, 'schedule_changed', 'Perubahan Jadwal Mengajar', $body, [
            'schedule_id' => $schedule->exists ? $schedule->id : null,
        ]);
    }

    /** Admin menunjuk guru pengganti → guru pengganti dan wali murid kelas itu. */
    public function substituteAssigned(TeacherAttendance $record): void
    {
        $record->loadMissing(['schedule.subject', 'schedule.schoolClass.students.parents', 'teacher', 'substitute']);
        $schedule = $record->schedule;
        $subject = $schedule->subject->name ?? 'Pelajaran';
        $class = $schedule->schoolClass->name ?? '-';
        $time = substr($schedule->start_time, 0, 5).'-'.substr($schedule->end_time, 0, 5);
        $day = Carbon::parse($record->date)->locale('id')->translatedFormat('l, j F Y');
        $original = $record->teacher->full_name ?? '-';
        $substitute = $record->substitute->full_name ?? '-';
        $data = ['schedule_id' => $schedule->id, 'date' => $record->date];

        $this->send($record->substitute?->user_id, 'substitute_assigned', 'Tugas Guru Pengganti',
            "Anda menggantikan {$original} mengajar {$subject} kelas {$class}, {$day} pukul {$time}.", $data);

        foreach ($schedule->schoolClass->students->where('is_active', true) as $student) {
            $this->toParents($student, 'teacher_substituted', 'Guru Pengganti',
                "{$subject} {$day} pukul {$time} diajar oleh {$substitute} menggantikan {$original}.", $data);
        }
    }

    public function homeroomAssigned(SchoolClass $class, Teacher $teacher): void
    {
        $this->send($teacher->user_id, 'homeroom_assigned', 'Wali Kelas', "Anda ditetapkan sebagai wali kelas {$class->name}.", [
            'class_id' => $class->id,
        ]);
    }

    private function toParents(Student $student, string $type, string $title, string $body, array $data): void
    {
        foreach ($student->parents as $parent) {
            $this->send($parent->user_id, $type, $title, $body, $data);
        }
    }

    private function send(?int $userId, string $type, string $title, string $body, array $data): void
    {
        if (! $userId) {
            return;
        }

        UserNotification::create(compact('type', 'title', 'body', 'data') + ['user_id' => $userId]);
    }
}
