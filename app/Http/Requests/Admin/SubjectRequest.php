<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SubjectRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'code' => ['required', 'string', 'max:20', 'regex:/^[A-Z0-9\-]+$/',
                Rule::unique('subjects', 'code')->ignore($this->route('subject'))],
        ];
    }

    public function attributes(): array
    {
        return ['name' => 'nama mata pelajaran', 'code' => 'kode'];
    }

    public function messages(): array
    {
        return ['code.regex' => 'Kode hanya boleh berisi huruf, angka, dan tanda -.'];
    }

    protected function prepareForValidation(): void
    {
        // Kode disimpan huruf besar agar "mtk-01" dan "MTK-01" tidak dianggap berbeda.
        $this->merge([
            'name' => trim((string) $this->input('name')),
            'code' => strtoupper(trim((string) $this->input('code'))),
        ]);
    }
}
