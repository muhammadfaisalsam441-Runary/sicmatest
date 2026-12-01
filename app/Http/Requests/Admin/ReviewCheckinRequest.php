<?php

namespace App\Http\Requests\Admin;

use App\Enums\CheckinVerificationStatus;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReviewCheckinRequest extends FormRequest
{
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
            'status' => [
                'required',
                Rule::in([
                    CheckinVerificationStatus::Verified->value,
                    CheckinVerificationStatus::Flagged->value,
                ]),
            ],
            'review_note' => ['nullable', 'required_if:status,flagged', 'string', 'max:255'],
        ];
    }
}
