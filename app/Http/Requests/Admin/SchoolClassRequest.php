<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SchoolClassRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $class = $this->route('class');

        return [
            'name' => ['required', 'string', 'max:20', Rule::unique('school_classes', 'name')->ignore($class)],
            'grade' => ['required', 'string', 'max:5'],
            'homeroom_teacher_id' => ['nullable', 'integer', 'exists:teachers,id',
                Rule::unique('school_classes', 'homeroom_teacher_id')->ignore($class)],
        ];
    }

    public function attributes(): array
    {
        return ['name' => 'nama kelas', 'grade' => 'tingkat', 'homeroom_teacher_id' => 'wali kelas'];
    }

    public function messages(): array
    {
        return ['homeroom_teacher_id.unique' => 'Guru ini sudah menjadi wali kelas lain.'];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'name' => strtoupper(trim((string) $this->input('name'))),
            'grade' => trim((string) $this->input('grade')),
            'homeroom_teacher_id' => $this->input('homeroom_teacher_id') ?: null,
        ]);
    }
}
