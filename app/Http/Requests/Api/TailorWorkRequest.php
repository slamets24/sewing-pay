<?php

namespace App\Http\Requests\Api;

use App\Services\Sewing\TailorWork\TailorWorkHistory;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class TailorWorkRequest extends FormRequest
{
    public const MAX_RANGE_DAYS = 366;

    public const MIN_SEARCH_LENGTH = 2;

    public const MAX_SEARCH_LENGTH = 50;

    private const DATE_FORMAT = 'Y-m-d';

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'employee_number' => ['required', 'string', 'min:1', 'max:50'],
            'from' => ['nullable', 'date_format:'.self::DATE_FORMAT],
            'to' => ['nullable', 'date_format:'.self::DATE_FORMAT, 'after_or_equal:from'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.TailorWorkHistory::MAX_PER_PAGE],
            'q' => ['nullable', 'string', 'min:'.self::MIN_SEARCH_LENGTH, 'max:'.self::MAX_SEARCH_LENGTH],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'employee_number' => $this->trimmedQuery('employee_number') ?? '',
            'q' => $this->trimmedQuery('q'),
        ]);
    }

    private function trimmedQuery(string $key): ?string
    {
        $value = $this->query($key);
        $trimmed = is_string($value) ? trim($value) : '';

        return $trimmed === '' ? null : $trimmed;
    }

    public function after(): array
    {
        return [fn (Validator $validator) => $this->validateRange($validator)];
    }

    private function validateRange(Validator $validator): void
    {
        if ($validator->errors()->isNotEmpty() || ! $this->filled('from') || ! $this->filled('to')) {
            return;
        }

        $days = CarbonImmutable::parse($this->input('from'))->diffInDays(CarbonImmutable::parse($this->input('to')));

        if ($days > self::MAX_RANGE_DAYS) {
            $validator->errors()->add('from', 'Rentang from-to maksimal '.self::MAX_RANGE_DAYS.' hari.');
        }
    }

    /** @return array{from?: ?string, to?: ?string, page?: ?int, per_page?: ?int, q?: ?string} */
    public function filters(): array
    {
        return $this->safe()->only(['from', 'to', 'page', 'per_page', 'q']);
    }
}
