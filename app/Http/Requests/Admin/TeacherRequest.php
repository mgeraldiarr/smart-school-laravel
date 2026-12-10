<?php

namespace App\Http\Requests\Admin;

use App\Rules\IndonesianPhone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class TeacherRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $teacher = $this->route('teacher');

        return [
            'nuptk' => ['required', 'regex:/^\d+$/', 'max:25', Rule::unique('teachers', 'nuptk')->ignore($teacher)],
            'full_name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($teacher?->user_id)],
            // Wajib saat menambah; guru lama tanpa nomor tetap bisa diubah atau dinonaktifkan.
            'phone_number' => [$teacher ? 'nullable' : 'required', new IndonesianPhone],
            'is_active' => ['boolean'],
        ];
    }

    public function attributes(): array
    {
        return [
            'nuptk' => 'NUPTK',
            'full_name' => 'nama guru',
            'email' => 'email',
            'phone_number' => 'nomor WhatsApp',
        ];
    }

    public function messages(): array
    {
        return [
            'nuptk.regex' => 'NUPTK hanya boleh berisi angka.',
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'is_active' => $this->boolean('is_active'),
            'email' => strtolower(trim((string) $this->input('email'))),
        ]);
    }
}
