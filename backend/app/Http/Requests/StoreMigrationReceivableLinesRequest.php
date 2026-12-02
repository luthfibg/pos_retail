<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreMigrationReceivableLinesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        $profileRules = [
            'customer_no' => ['required_without:customer_id', 'string', 'max:40', 'regex:/^[A-Za-z0-9._\-\/]+$/'],
            'ktp_no' => ['required_without:customer_id', 'digits:16'],
            'name' => ['required_without:customer_id', 'string', 'max:150'],
            'phone' => ['required_without:customer_id', 'string', 'max:30', 'regex:/^[+0-9()\-\s]{6,30}$/'],
            'address' => ['required_without:customer_id', 'string', 'max:1000'],
            'domicile' => ['required_without:customer_id', 'string', 'max:1000'],
            'company_name' => ['required_without:customer_id', 'string', 'max:190'],
            'position' => ['required_without:customer_id', 'string', 'max:100'],
            'department' => ['required_without:customer_id', 'string', 'max:100'],
            'employment_type' => ['required_without:customer_id', Rule::in(['permanent', 'contract'])],
            'employment_start_date' => ['required_without:customer_id', 'date_format:Y-m-d'],
            'hrd_name' => ['required_without:customer_id', 'string', 'max:150'],
            'hrd_phone' => ['required_without:customer_id', 'string', 'max:30', 'regex:/^[+0-9()\-\s]{6,30}$/'],
            'supervisor_name' => ['required_without:customer_id', 'string', 'max:150'],
            'supervisor_phone' => ['required_without:customer_id', 'string', 'max:30', 'regex:/^[+0-9()\-\s]{6,30}$/'],
        ];

        if ($this->has('items')) {
            $rules = [
                'items' => ['required', 'array', 'min:1', 'max:200'],
                'items.*' => ['required', 'array'],
                'items.*.customer_id' => ['nullable', 'integer', 'min:1'],
                'items.*.amount' => ['required', 'numeric', 'gt:0', 'max:999999999999', 'decimal:0,2'],
                'items.*.credit_limit' => ['required', 'numeric', 'min:0', 'max:999999999999', 'decimal:0,2'],
            ];
            foreach ($profileRules as $field => $fieldRules) {
                $rules["items.*.{$field}"] = array_map(
                    static fn ($rule) => is_string($rule) && $rule === 'required_without:customer_id'
                        ? 'required_without:items.*.customer_id'
                        : $rule,
                    $fieldRules,
                );
            }

            return $rules;
        }

        return [
            'customer_id' => ['nullable', 'integer', 'min:1'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999999', 'decimal:0,2'],
            'credit_limit' => ['required', 'numeric', 'min:0', 'max:999999999999', 'decimal:0,2'],
        ] + $profileRules;
    }
}
