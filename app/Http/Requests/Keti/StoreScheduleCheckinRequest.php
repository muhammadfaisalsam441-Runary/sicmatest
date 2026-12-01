<?php

namespace App\Http\Requests\Keti;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validasi check-in foto untuk pertemuan kuliah terjadwal di My Class.
 */
class StoreScheduleCheckinRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->isApprovedKeti() ?? false;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'session_id' => ['required', 'integer', 'exists:schedule_sessions,id'],
            'original_date' => ['required', 'date_format:Y-m-d'],
            'photo' => [
                'required',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:'.(int) config('sicma.checkin.max_photo_kb', 5120),
            ],
            'note' => ['nullable', 'string', 'max:255'],
        ];
    }
}
