<?php

namespace App\Http\Requests\Admin;

use App\Enums\LecturerHomebase;
use App\Enums\LecturerProfileStatus;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Tambah/ubah data dosen. Data belum diketahui dibiarkan kosong (B16).
 */
class LecturerRequest extends FormRequest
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
        $hasLeadership = $this->boolean('is_leader') || $this->filled('leadership_position');

        return [
            'name' => ['required', 'string', 'max:150'],
            'nidn' => ['nullable', 'string', 'max:20', Rule::unique('lecturers', 'nidn')->ignore($this->route('lecturer')?->id)],
            'nip' => ['nullable', 'regex:/^\d{18}$/', Rule::unique('lecturers', 'nip')->ignore($this->route('lecturer')?->id)],
            'homebase' => ['nullable', Rule::enum(LecturerHomebase::class)],
            'rank' => ['nullable', 'string', 'max:60'],
            'grade' => ['nullable', 'string', 'max:10'],
            'functional_position' => ['nullable', 'string', 'max:60'],
            'profile_status' => ['required', Rule::enum(LecturerProfileStatus::class)],
            'is_leader' => ['sometimes', 'boolean'],
            'leadership_position' => ['nullable', 'required_if:is_leader,1,true', 'string', 'max:80'],
            'leadership_from' => ['nullable', 'date'],
            'leadership_to' => [
                'nullable',
                'date',
                ...($hasLeadership
                    ? [$this->filled('leadership_from') ? 'after_or_equal:leadership_from' : 'after_or_equal:today']
                    : []),
            ],
            'target_sks' => ['nullable', 'integer', 'min:0', 'max:60'],
            'max_sks' => ['nullable', 'integer', 'min:0', 'max:60', ...($this->filled('target_sks') ? ['gte:target_sks'] : [])],
            'course_selection_present' => ['sometimes', 'accepted'],
            'course_ids' => ['sometimes', 'array'],
            'course_ids.*' => ['integer', 'distinct', Rule::exists('courses', 'id')->whereNull('deleted_at')],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'max_sks.gte' => 'Maksimum SKS harus lebih besar atau sama dengan target SKS.',
            'nip.regex' => 'NIP terdiri atas 18 angka.',
            'leadership_position.required_if' => 'Isi nama jabatan pimpinan atau matikan status pimpinan.',
            'leadership_to.after_or_equal' => $this->filled('leadership_from')
                ? 'Tanggal akhir menjabat harus sama atau setelah tanggal mulai menjabat.'
                : 'Tanggal akhir menjabat harus sama atau setelah hari ini bila tanggal mulai dikosongkan.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'name' => 'nama dosen',
            'nip' => 'NIP',
            'rank' => 'pangkat',
            'grade' => 'golongan',
            'functional_position' => 'jabatan fungsional',
            'leadership_position' => 'jabatan pimpinan',
            'leadership_from' => 'mulai menjabat',
            'leadership_to' => 'akhir menjabat',
            'target_sks' => 'target SKS',
            'max_sks' => 'maksimum SKS',
            'course_ids.*' => 'mata kuliah',
        ];
    }
}
