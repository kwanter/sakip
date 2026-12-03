<?php

namespace App\Http\Requests\Sakip;

use App\Constants\CollectionMethod;
use App\Models\Program;
use App\Rules\TenantRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdatePerformanceIndicatorRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $indicatorId = $this->route('indicator')?->id;
        $instansiId = $this->input('instansi_id') ?? $this->route('indicator')?->instansi_id;

        return [
            // Tenant binding: an indicator may not be moved to another
            // institution by a delegated actor (ProgramFormRequest already
            // enforces the same rule for programs).
            'instansi_id' => TenantRule::ownInstansi($this->user()),
            'sasaran_strategis_id' => [
                'nullable',
                Rule::exists('sasaran_strategis', 'id')->where('instansi_id', $instansiId),
            ],
            'program_id' => [
                'nullable',
                Rule::exists('programs', 'id')->where('instansi_id', $instansiId),
            ],
            'kegiatan_id' => [
                'nullable',
                Rule::exists('kegiatans', 'id')->whereIn(
                    'program_id',
                    Program::query()
                        ->where('instansi_id', $instansiId)
                        ->select('id'),
                ),
            ],
            'code' => 'required|string|max:50|unique:performance_indicators,code,'.$indicatorId,
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'measurement_unit' => 'required|string|max:100',
            'measurement_type' => [
                'nullable',
                Rule::in(['percentage', 'number', 'ratio', 'index']),
            ],
            'data_source' => 'required|string|max:255',
            // The vocabulary is the one the column actually stores and the
            // indicator form offers. It was free text here, so an update
            // accepted values a create would refuse.
            'collection_method' => [
                'required',
                Rule::in(CollectionMethod::all()),
            ],
            'calculation_formula' => 'nullable|string',
            'frequency' => ['required', Rule::in(['monthly', 'quarterly', 'semester', 'annual'])],
            // The vocabulary is the one the column actually stores
            // (input/output/outcome/impact); the previous list
            // (financial/service/...) rejected every update.
            'category' => ['required', Rule::in([
                'input', 'output', 'outcome', 'impact',
            ])],
            'weight' => 'required|numeric|min:0|max:100',
            'is_mandatory' => 'boolean',
            'metadata' => 'nullable|array',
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
            'instansi_id.required' => 'The instansi field is required.',
            'instansi_id.exists' => 'The selected instansi is invalid.',
            'code.required' => 'The indicator code is required.',
            'code.unique' => 'The indicator code has already been taken.',
            'name.required' => 'The indicator name is required.',
            'measurement_unit.required' => 'The measurement unit is required.',
            'measurement_type.in' => 'The measurement type must be one of: percentage, number, ratio, index.',
            'data_source.required' => 'The data source is required.',
            'collection_method.required' => 'The collection method is required.',
            'collection_method.in' => 'The collection method must be one of: '.implode(', ', CollectionMethod::all()).'.',
            'frequency.required' => 'The frequency is required.',
            'frequency.in' => 'The frequency must be one of: monthly, quarterly, semester, annual.',
            'category.required' => 'The category is required.',
            'category.in' => 'The category must be one of the predefined categories.',
            'weight.required' => 'The weight is required.',
            'weight.numeric' => 'The weight must be a number.',
            'weight.min' => 'The weight must be at least 0.',
            'weight.max' => 'The weight may not be greater than 100.',
        ];
    }
}
