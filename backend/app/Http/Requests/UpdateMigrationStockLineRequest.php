<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateMigrationStockLineRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'qty' => ['sometimes', 'required', 'numeric', 'gt:0', 'max:999999999', 'decimal:0,3'],
            'unit_cost' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999999', 'decimal:0,4'],
            'expiry_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ];
    }
}
