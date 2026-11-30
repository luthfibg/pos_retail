<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreMigrationStockLinesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'items' => ['sometimes', 'array', 'min:1', 'max:200'],
            'product_id' => ['required_without:items', 'integer', 'min:1'],
            'qty' => ['required_without:items', 'numeric', 'gt:0', 'max:999999999', 'decimal:0,3'],
            'unit_cost' => ['nullable', 'numeric', 'min:0', 'max:999999999999', 'decimal:0,4'],
            'expiry_date' => ['nullable', 'date_format:Y-m-d'],
            'items.*.product_id' => ['required', 'integer', 'min:1'],
            'items.*.qty' => ['required', 'numeric', 'gt:0', 'max:999999999', 'decimal:0,3'],
            'items.*.unit_cost' => ['nullable', 'numeric', 'min:0', 'max:999999999999', 'decimal:0,4'],
            'items.*.expiry_date' => ['nullable', 'date_format:Y-m-d'],
        ];
    }
}
