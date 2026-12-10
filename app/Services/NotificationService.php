<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\Grade;
use App\Models\Question;
use App\Models\Schedule;
use App\Models\ScheduleException;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\TeacherAttendance;
use App\Models\User;
use App\Models\UserNotification;
use App\Support\SchoolDay;
use Carbon\Carbon;

/**
 * Membuat notifikasi di aplikasi saat ada kejadian nyata. Jenis (`type`) yang
 * dipakai tercantum di kontrak API §5. Setiap notifikasi juga dikirim sebagai push
 * (FCM) ke HP penerima bila FIREBASE_CREDENTIALS diatur (lihat PushService).
 */
class NotificationService
{
    public const QUESTION_MESSAGE = 'question_message';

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

    /**
     * Admin meniadakan pelajaran (libur/jam kosong) atau membatalkannya →
     * guru yang mengajar di rentang itu (termasuk pengganti) dan wali murid kelas terdampak.
     */
    public function scheduleException(ScheduleException $exception, bool $cancelled): void
    {
        $exception->loadMissing(['schoolClass', 'schedule.subject', 'schedule.schoolClass']);
        $start = $exception->start_date->copy();
        $end = $exception->end_date->copy();
        $data = [
            'exception_id' => $exception->id,
            'type' => $exception->type,
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
            'schedule_id' => $exception->schedule_id,
        ];

        if ($exception->type === 'jam_kosong') {
            $schedule = $exception->schedule;
            $what = ($schedule->subject->name ?? 'Pelajaran').' kelas '.($schedule->schoolClass->name ?? '-').', '
                .$start->locale('id')->translatedFormat('l, j F Y').' pukul '
                .substr($schedule->start_time, 0, 5).'-'.substr($schedule->end_time, 0, 5);
            [$title, $body] = $cancelled
                ? ['Jam Kosong Dibatalkan', "{$what} tetap berlangsung sesuai jadwal."]
                : ['Jam Kosong', "{$what} ditiadakan: {$exception->note}."];
            $schedules = collect([$schedule]);
        } else {
            $range = $start->equalTo($end)
                ? $start->locale('id')->translatedFormat('l, j F Y')
                : $start->locale('id')->translatedFormat('j F').' s.d. '.$end->locale('id')->translatedFormat('j F Y');
            $who = $exception->class_id ? ' kelas '.($exception->schoolClass->name ?? '-') : '';
            [$title, $body] = $cancelled
                ? ['Libur Dibatalkan', "Libur{$who} {$range} ({$exception->note}) dibatalkan. Pelajaran berjalan sesuai jadwal."]
                : ['Libur', "Libur{$who} {$range}: {$exception->note}. Tidak ada pelajaran."];
            $days = collect();
            for ($d = $start->copy(); $d->lte($end); $d->addDay()) {
                $days->push(SchoolDay::nameOf($d));
            }
            $schedules = Schedule::whereIn('day_of_week', $days->unique())
                ->when($exception->class_id, fn ($q) => $q->where('class_id', $exception->class_id))
                ->get();
        }

        // Guru: pemilik jadwal, ditambah pengganti yang sudah ditunjuk di rentang itu.
        $teacherIds = $schedules->pluck('teacher_id')->merge(
            TeacherAttendance::whereIn('schedule_id', $schedules->pluck('id'))
                ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
                ->whereNotNull('substitute_teacher_id')
                ->pluck('substitute_teacher_id')
        )->unique();
        foreach (Teacher::whereIn('id', $teacherIds)->pluck('user_id') as $userId) {
            $this->send($userId, 'schedule_exception', $title, $body, $data);
        }

        // Wali: siswa aktif di kelas terdampak (seluruh sekolah bila libur umum).
        $students = Student::with('parents')
            ->where('is_active', true)
            ->when(
                $exception->class_id,
                fn ($q) => $q->where('class_id', $exception->class_id),
                fn ($q) => $q->whereIn('class_id', $schedules->pluck('class_id')->unique()),
            )
            ->get();
        $notified = [];
        foreach ($students as $student) {
            foreach ($student->parents as $parent) {
                // Wali dengan beberapa anak cukup sekali.
                if (isset($notified[$parent->user_id])) {
                    continue;
                }
                $notified[$parent->user_id] = true;
                $this->send($parent->user_id, 'schedule_exception', $title, $body, $data);
            }
        }
    }

    /**
     * Pesan baru di Tanya Guru → lawan bicara. Isi pesannya sengaja tidak ikut,
     * karena notifikasi bisa terbaca orang lain di layar kunci.
     */
    public function questionMessage(Question $question, string $sender, bool $isNew = false): void
    {
        $question->loadMissing(['parent', 'teacher', 'student.schoolClass']);
        $student = $question->student;
        $data = ['question_id' => $question->id, 'student_id' => $student->id];

        if ($sender === 'teacher') {
            $this->send($question->parent->user_id, self::QUESTION_MESSAGE, 'Balasan Guru',
                "{$question->teacher->full_name} membalas pertanyaan Anda tentang {$question->topic} ({$student->full_name}).", $data);

            return;
        }

        $who = "{$question->parent->full_name}, wali {$student->full_name} (".($student->schoolClass->name ?? '-').')';
        $this->send($question->teacher->user_id, self::QUESTION_MESSAGE, 'Pertanyaan Wali Murid',
            $isNew ? "{$who}, bertanya tentang {$question->topic}." : "{$who}, menulis lagi tentang {$question->topic}.", $data);
    }

    // ---------- Untuk admin (web) ----------

    /** Guru melapor berhalangan → admin segera menunjuk pengganti. */
    public function teacherUnavailable(TeacherAttendance $record): void
    {
        $record->loadMissing(['schedule.subject', 'schedule.schoolClass', 'teacher']);
        $this->toAdmins('teacher_unavailable', 'Guru Berhalangan',
            ($record->teacher->full_name ?? 'Guru').' berhalangan ('.$record->reason.'): '.$this->lessonLabel($record->schedule, $record->date)
                .'. Tunjuk guru pengganti.',
            $this->adminData($record->schedule, $record->date, route('admin.substitutions.edit', $record, false)));
    }

    /** Pelajaran sudah berjalan sekian menit tapi belum ada guru yang mulai mengajar. */
    public function lessonNotStarted(Schedule $schedule, string $date, ?TeacherAttendance $record, int $minutes): void
    {
        $schedule->loadMissing(['subject', 'schoolClass', 'teacher']);
        $who = $record?->isSubstituted()
            ? 'Guru pengganti '.($record->substitute->full_name ?? '-')
            : ($schedule->teacher->full_name ?? 'Guru');
        $extra = $record?->status === 'Berhalangan' ? ' Guru melapor berhalangan dan belum ada pengganti.' : '';
        $this->toAdmins('lesson_not_started', 'Kelas Belum Dimulai',
            "{$who} belum mulai mengajar {$this->lessonLabel($schedule, $date)} ({$minutes} menit setelah jam mulai).{$extra}",
            $this->adminData($schedule, $date, $record?->status === 'Berhalangan'
                ? route('admin.substitutions.edit', $record, false)
                : route('admin.teachers.edit', $schedule->teacher_id, false)));
    }

    /** Laporan berhalangan belum ditangani dan pelajaran segera dimulai. */
    public function substitutePending(TeacherAttendance $record, int $minutes): void
    {
        $record->loadMissing(['schedule.subject', 'schedule.schoolClass', 'teacher']);
        $this->toAdmins('substitute_pending', 'Pengganti Belum Ditunjuk',
            "{$this->lessonLabel($record->schedule, $record->date)} dimulai {$minutes} menit lagi, tetapi pengganti untuk "
                .($record->teacher->full_name ?? 'guru').' belum ditunjuk.',
            $this->adminData($record->schedule, $record->date, route('admin.substitutions.edit', $record, false)));
    }

    /** Sudah pernah dikirim ke admin untuk pelajaran & tanggal ini (agar pengecek tidak mengulang). */
    public function adminAlertSent(string $type, int $scheduleId, string $date): bool
    {
        return UserNotification::where('type', $type)
            ->where('data->schedule_id', $scheduleId)
            ->where('data->date', $date)
            ->exists();
    }

    private function lessonLabel(Schedule $schedule, $date): string
    {
        return ($schedule->subject->name ?? 'Pelajaran').' kelas '.($schedule->schoolClass->name ?? '-').', '
            .Carbon::parse($date)->locale('id')->translatedFormat('l j F').' pukul '.substr($schedule->start_time, 0, 5);
    }

    /** `url` = halaman web admin yang dibuka saat notifikasi diklik. */
    private function adminData(Schedule $schedule, $date, string $url): array
    {
        return ['schedule_id' => $schedule->id, 'date' => Carbon::parse($date)->toDateString(), 'url' => $url];
    }

    private function toAdmins(string $type, string $title, string $body, array $data): void
    {
        foreach (User::where('role', 'admin')->where('is_active', true)->pluck('id') as $userId) {
            $this->send($userId, $type, $title, $body, $data);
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

        $notification = UserNotification::create(compact('type', 'title', 'body', 'data') + ['user_id' => $userId]);

        // Push ke HP dikirim setelah respons selesai, supaya presensi/nilai tidak menunggu FCM.
        $push = app(PushService::class);
        if ($push->enabled()) {
            dispatch(fn () => $push->send($notification))->afterResponse();
        }
    }
}
