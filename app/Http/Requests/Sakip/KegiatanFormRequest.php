<?php

namespace App\Http\Requests\Sakip;

use App\Constants\ValidationRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Kegiatan Form Request
 *
 * Handles validation for Kegiatan (Activity) create and update operations.
 * Eliminates duplicate validation logic from controllers.
 */
class KegiatanFormRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        // Policy-based authorization will be handled by middleware
        // This allows for flexible authorization strategies
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array|string>
     */
    public function rules(): array
    {
        $kegiatanId = $this->route('kegiatan')?->id;
        $programRule = Rule::exists('programs', 'id');

        if ($this->user() && ! $this->user()->isAdmin()) {
            $programRule = $programRule->where('instansi_id', $this->user()->instansi_id);
        }

        return [
            'program_id' => [
                'required',
                'string',
                $programRule,
            ],
            'kode_kegiatan' => [
                'required',
                'string',
                'max:'.ValidationRules::CODE_MAX_LENGTH,
                Rule::unique('kegiatans', 'kode_kegiatan')->ignore($kegiatanId),
            ],
            'nama_kegiatan' => [
                'required',
                'string',
                'max:'.ValidationRules::NAME_MAX_LENGTH,
            ],
            'deskripsi' => [
                'nullable',
                'string',
                'max:'.ValidationRules::LONG_TEXT_MAX_LENGTH,
            ],
            'status' => [
                'required',
                'string',
                Rule::in(['draft', 'berjalan', 'selesai', 'tunda']),
            ],
            'anggaran' => [
                'required',
                'numeric',
                'min:0',
            ],
            'tanggal_mulai' => [
                'nullable',
                'date',
            ],
            'tanggal_selesai' => [
                'nullable',
                'date',
                'after_or_equal:tanggal_mulai',
            ],
            'penanggung_jawab' => [
                'nullable',
                'string',
                'max:'.ValidationRules::SHORT_TEXT_MAX_LENGTH,
            ],
        ];
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'program_id.required' => 'Program wajib dipilih.',
            'program_id.exists' => 'Program yang dipilih tidak valid.',
            'kode_kegiatan.required' => 'Kode kegiatan wajib diisi.',
            'kode_kegiatan.unique' => 'Kode kegiatan sudah digunakan.',
            'kode_kegiatan.max' => 'Kode kegiatan maksimal :max karakter.',
            'nama_kegiatan.required' => 'Nama kegiatan wajib diisi.',
            'nama_kegiatan.max' => 'Nama kegiatan maksimal :max karakter.',
            'deskripsi.max' => 'Deskripsi maksimal :max karakter.',
            'status.required' => 'Status wajib dipilih.',
            'status.in' => 'Status harus salah satu dari: draft, berjalan, selesai, atau tunda.',
            'anggaran.required' => 'Anggaran wajib diisi.',
            'anggaran.numeric' => 'Anggaran harus berupa angka.',
            'anggaran.min' => 'Anggaran tidak boleh negatif.',
            'tanggal_mulai.date' => 'Tanggal mulai harus berupa tanggal yang valid.',
            'tanggal_selesai.date' => 'Tanggal selesai harus berupa tanggal yang valid.',
            'tanggal_selesai.after_or_equal' => 'Tanggal selesai harus sama atau setelah tanggal mulai.',
            'penanggung_jawab.max' => 'Nama penanggung jawab maksimal :max karakter.',
        ];
    }

    /**
     * Get custom attributes for validator error messages.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'program_id' => 'Program',
            'kode_kegiatan' => 'Kode Kegiatan',
            'nama_kegiatan' => 'Nama Kegiatan',
            'deskripsi' => 'Deskripsi',
            'status' => 'Status',
            'anggaran' => 'Anggaran',
            'tanggal_mulai' => 'Tanggal Mulai',
            'tanggal_selesai' => 'Tanggal Selesai',
            'penanggung_jawab' => 'Penanggung Jawab',
        ];
    }

    /**
     * Prepare the data for validation.
     *
     * This method is called before validation occurs. Use it to
     * sanitize or normalize input data.
     */
    protected function prepareForValidation(): void
    {
        // Trim string fields
        $this->merge([
            'kode_kegiatan' => $this->input('kode_kegiatan') ? trim($this->input('kode_kegiatan')) : null,
            'nama_kegiatan' => $this->input('nama_kegiatan') ? trim($this->input('nama_kegiatan')) : null,
            'penanggung_jawab' => $this->input('penanggung_jawab') ? trim($this->input('penanggung_jawab')) : null,
        ]);
    }
}
