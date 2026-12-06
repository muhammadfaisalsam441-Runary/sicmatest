<?php

namespace App\Http\Requests\Admin;

use App\Models\Academic\ClassGroup;
use App\Models\Academic\Course;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Tambah/ubah mata kuliah.
 */
class CourseRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    /**
     * Normalisasi program studi dan kode MK sebelum validasi.
     */
    protected function prepareForValidation(): void
    {
        $merged = [];

        if ($this->has('code')) {
            $merged['code'] = trim((string) $this->input('code'));
        }

        if ($this->has('study_program')) {
            $merged['study_program'] = ClassGroup::normalizedProgram(
                is_string($this->input('study_program')) ? $this->input('study_program') : null,
            );
        }

        if ($merged !== []) {
            $this->merge($merged);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $routeCourse = $this->route('course');
        $courseId = $routeCourse instanceof Course ? $routeCourse->id : (is_numeric($routeCourse) ? (int) $routeCourse : null);

        $codeRules = [
            'required',
            'string',
            'max:20',
            Rule::unique('courses', 'code')->whereNull('deleted_at')->ignore($courseId),
        ];

        if ($courseId !== null) {
            $codeRules[] = function (string $attribute, mixed $value, Closure $fail) use ($courseId): void {
                $trashedExists = Course::onlyTrashed()
                    ->where('code', (string) $value)
                    ->whereKeyNot($courseId)
                    ->exists();

                if ($trashedExists) {
                    $fail("Kode MK \"{$value}\" pernah digunakan oleh mata kuliah yang sudah dihapus. Gunakan kode lain atau buat ulang mata kuliah dengan kode tersebut untuk memulihkannya.");
                }
            };
        }

        return [
            'code' => $codeRules,
            'name' => ['required', 'string', 'max:120'],
            'sks' => ['required', 'integer', 'between:1,8'],
            'curriculum' => ['nullable', 'string', 'max:60'],
            'study_program' => ['nullable', 'string', 'max:120'],
            'semester' => ['nullable', 'integer', 'between:1,8'],
            'track' => ['nullable', 'string', Rule::in(array_keys(Course::TRACKS))],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'code' => 'kode MK',
            'name' => 'nama mata kuliah',
            'study_program' => 'program studi',
            'semester' => 'semester paket',
            'track' => 'jalur mata kuliah',
        ];
    }
}
