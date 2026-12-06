<?php

namespace App\Http\Requests\Admin;

use App\Enums\CalendarExceptionType;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Tambah hari libur / pengecualian tanggal (satu hari atau rentang).
 */
class CalendarExceptionRequest extends FormRequest
{
    public const int MAX_RANGE_DAYS = 90;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'date' => ['required', 'date'],
            'until' => [
                'nullable',
                'date',
                'after_or_equal:date',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value) || trim($value) === '' || ! is_string($this->input('date'))) {
                        return;
                    }

                    try {
                        $start = CarbonImmutable::parse($this->input('date'))->startOfDay();
                        $end = CarbonImmutable::parse($value)->startOfDay();

                        if ($start->diffInDays($end) > self::MAX_RANGE_DAYS) {
                            $fail('Rentang tanggal maksimal '.self::MAX_RANGE_DAYS.' hari dalam sekali input.');
                        }
                    } catch (Throwable) {
                        // Biarkan aturan date bawaan menangani format tidak valid.
                    }
                },
            ],
            'type' => ['required', Rule::enum(CalendarExceptionType::class)],
            'note' => ['nullable', 'string', 'max:120'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'date' => 'tanggal',
            'until' => 'sampai tanggal',
            'note' => 'keterangan',
        ];
    }
}
