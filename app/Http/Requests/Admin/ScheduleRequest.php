<?php

namespace App\Http\Requests\Admin;

use App\Models\Schedule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class ScheduleRequest extends FormRequest
{
    public const DAYS = ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'class_id' => ['required', 'integer', 'exists:school_classes,id'],
            'subject_id' => ['required', 'integer', 'exists:subjects,id'],
            'teacher_id' => ['required', 'integer', 'exists:teachers,id'],
            'day_of_week' => ['required', 'in:'.implode(',', self::DAYS)],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
        ];
    }

    public function attributes(): array
    {
        return [
            'class_id' => 'kelas',
            'subject_id' => 'mata pelajaran',
            'teacher_id' => 'guru',
            'day_of_week' => 'hari',
            'start_time' => 'jam mulai',
            'end_time' => 'jam selesai',
        ];
    }

    public function messages(): array
    {
        return ['end_time.after' => 'Jam selesai harus setelah jam mulai.'];
    }

    /**
     * Guru tidak bisa mengajar dua kelas sekaligus, dan satu kelas tidak bisa
     * punya dua pelajaran sekaligus. Jadwal yang bersambung (08:00 selesai,
     * 08:00 mulai) tetap boleh.
     */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $clash = fn (string $column) => Schedule::with(['schoolClass', 'subject', 'teacher'])
                ->where($column, $this->input($column))
                ->where('day_of_week', $this->input('day_of_week'))
                ->where('start_time', '<', $this->input('end_time').':00')
                ->where('end_time', '>', $this->input('start_time').':00')
                ->when($this->route('schedule'), fn ($q, $current) => $q->whereKeyNot($current->id))
                ->first();

            if ($other = $clash('teacher_id')) {
                $validator->errors()->add('teacher_id', sprintf(
                    'Guru ini sudah mengajar %s di kelas %s pada %s %s.',
                    $other->subject->name ?? '-', $other->schoolClass->name ?? '-',
                    $other->day_of_week, $this->range($other),
                ));
            }

            if ($other = $clash('class_id')) {
                $validator->errors()->add('class_id', sprintf(
                    'Kelas ini sudah ada pelajaran %s (%s) pada %s %s.',
                    $other->subject->name ?? '-', $other->teacher->full_name ?? '-',
                    $other->day_of_week, $this->range($other),
                ));
            }
        }];
    }

    /** Data siap simpan: jam dalam format H:i:s seperti data lama. */
    public function scheduleData(): array
    {
        $data = $this->validated();
        $data['start_time'] .= ':00';
        $data['end_time'] .= ':00';

        return $data;
    }

    private function range(Schedule $schedule): string
    {
        return substr($schedule->start_time, 0, 5).'-'.substr($schedule->end_time, 0, 5);
    }
}
