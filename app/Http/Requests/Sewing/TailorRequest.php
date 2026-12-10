<?php

namespace App\Http\Requests\Sewing;

use App\Enums\TailorType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class TailorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:50', Rule::unique('tailors', 'code')->ignore($this->route('tailor'))],
            'sewing_code' => ['nullable', 'string', 'max:30', Rule::unique('tailors', 'sewing_code')->ignore($this->route('tailor'))],
            'name' => ['required', 'string', 'max:120'],
            'type' => ['required', Rule::enum(TailorType::class)],
            'hr_employee_id' => ['nullable', 'integer'],
            'hr_employee_number' => ['nullable', 'string', 'max:50'],
            'gender' => ['nullable', 'string', 'max:20'],
            'employment_status' => ['nullable', 'string', 'max:50'],
            'joined_at' => ['nullable', 'date'],
            'whatsapp_number' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:500'],
            'is_active' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['sewing_code.unique' => 'Kode jahit ini sudah dipakai penjahit lain.'];
    }

    protected function prepareForValidation(): void
    {
        $code = strtoupper(trim((string) $this->input('sewing_code', '')));
        $this->merge(['sewing_code' => $code === '' ? null : $code]);
    }
}
