<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ImportMigrationReceivablesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'rows' => ['required', 'array', 'min:1', 'max:2000'],
            'rows.*.line' => ['required', 'integer', 'min:1'],
            'rows.*.customer_no' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9._\-\/]+$/'],
            'rows.*.ktp_no' => ['required', 'digits:16'],
            'rows.*.name' => ['required', 'string', 'max:150'],
            'rows.*.phone' => ['required', 'string', 'max:30', 'regex:/^[+0-9()\-\s]{6,30}$/'],
            'rows.*.address' => ['required', 'string', 'max:1000'],
            'rows.*.domicile' => ['required', 'string', 'max:1000'],
            'rows.*.company_name' => ['required', 'string', 'max:190'],
            'rows.*.position' => ['required', 'string', 'max:100'],
            'rows.*.department' => ['required', 'string', 'max:100'],
            'rows.*.employment_type' => ['required', Rule::in(['permanent', 'contract'])],
            'rows.*.employment_start_date' => ['required', 'date_format:Y-m-d'],
            'rows.*.hrd_name' => ['required', 'string', 'max:150'],
            'rows.*.hrd_phone' => ['required', 'string', 'max:30', 'regex:/^[+0-9()\-\s]{6,30}$/'],
            'rows.*.supervisor_name' => ['required', 'string', 'max:150'],
            'rows.*.supervisor_phone' => ['required', 'string', 'max:30', 'regex:/^[+0-9()\-\s]{6,30}$/'],
            'rows.*.amount' => ['required', 'numeric', 'gt:0', 'max:999999999999', 'decimal:0,2'],
            'rows.*.credit_limit' => ['required', 'numeric', 'min:0', 'max:999999999999', 'decimal:0,2'],
        ];
    }
}
