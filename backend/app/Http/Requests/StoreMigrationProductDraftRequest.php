<?php

namespace App\Http\Requests;

use App\Services\StoreContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreMigrationProductDraftRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $storeId = app(StoreContext::class)->requireIdFor($this->user());

        return [
            'sku' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9._\-]+$/'],
            'barcode' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9\-]+$/'],
            'name' => ['required', 'string', 'max:200'],
            'supplier_ids' => ['sometimes', 'array', 'max:100'],
            'supplier_ids.*' => ['required', 'integer', 'distinct', Rule::exists('suppliers', 'id')->where('store_id', $storeId)->where('is_active', 1)],
            'draft_supplier_ids' => ['sometimes', 'array', 'max:100'],
            'draft_supplier_ids.*' => ['required', 'integer', 'distinct', 'min:1'],
            'category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')->where('store_id', $storeId)->where('is_active', 1)],
            'draft_category_id' => ['nullable', 'integer', 'min:1'],
            'unit_name' => ['required', 'string', 'max:20'],
            'track_expiry' => ['required', 'boolean'],
            'sell_price' => ['required', 'numeric', 'min:0', 'max:999999999999', 'decimal:0,2'],
            'unit_cost' => ['nullable', 'numeric', 'min:0', 'max:99999999999999', 'decimal:0,4'],
            'min_stock' => ['nullable', 'numeric', 'min:0', 'max:999999999', 'decimal:0,3'],
            'critical_stock' => ['nullable', 'numeric', 'min:0', 'max:999999999', 'decimal:0,3'],
            'restock_quantity' => ['nullable', 'numeric', 'min:0', 'max:99999', 'decimal:0,3'],
            'stock_lines' => ['required', 'array', 'min:1', 'max:100'],
            'stock_lines.*.qty' => ['required', 'numeric', 'gt:0', 'max:999999999', 'decimal:0,3'],
            'stock_lines.*.unit_cost' => ['nullable', 'numeric', 'min:0', 'max:999999999999', 'decimal:0,4'],
            'stock_lines.*.expiry_date' => ['nullable', 'date_format:Y-m-d'],
        ];
    }
}
