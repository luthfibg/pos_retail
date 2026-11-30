<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ImportMigrationStockRequest extends FormRequest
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
            'rows.*.sku' => ['nullable', 'string', 'max:40'],
            'rows.*.barcode' => ['nullable', 'string', 'max:64'],
            'rows.*.qty' => ['required', 'numeric', 'gt:0', 'max:999999999', 'decimal:0,3'],
            'rows.*.unit_cost' => ['nullable', 'numeric', 'min:0', 'max:999999999999', 'decimal:0,4'],
            'rows.*.expiry_date' => ['nullable', 'date_format:Y-m-d'],
        ];
    }
}
