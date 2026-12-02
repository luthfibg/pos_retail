<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class ImportMigrationProductDraftsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'products' => ['required', 'array', 'min:1', 'max:2000'],
            'products.*.line' => ['required', 'integer', 'min:1'],
            'products.*.sku' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9._\-]+$/'],
            'products.*.barcode' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9\-]+$/'],
            'products.*.name' => ['required', 'string', 'max:200'],
            'products.*.unit_name' => ['required', 'string', 'max:20'],
            'products.*.track_expiry' => ['required', 'boolean'],
            'products.*.sell_price' => ['required', 'numeric', 'min:0', 'max:999999999999', 'decimal:0,2'],
            'products.*.unit_cost' => ['nullable', 'numeric', 'min:0', 'max:99999999999999', 'decimal:0,4'],
            'products.*.min_stock' => ['nullable', 'numeric', 'min:0', 'max:999999999', 'decimal:0,3'],
            'products.*.critical_stock' => ['nullable', 'numeric', 'min:0', 'max:999999999', 'decimal:0,3'],
            'products.*.restock_quantity' => ['nullable', 'numeric', 'min:0', 'max:99999', 'decimal:0,3'],
            'products.*.category_name' => ['nullable', 'string', 'max:120'],
            'products.*.supplier_codes' => ['sometimes', 'array', 'max:100'],
            'products.*.supplier_codes.*' => ['required', 'string', 'max:30', 'regex:/^[A-Za-z0-9._\-]+$/'],
            'products.*.stock_lines' => ['required', 'array', 'min:1', 'max:100'],
            'products.*.stock_lines.*.line' => ['required', 'integer', 'min:1'],
            'products.*.stock_lines.*.qty' => ['required', 'numeric', 'gt:0', 'max:999999999', 'decimal:0,3'],
            'products.*.stock_lines.*.unit_cost' => ['nullable', 'numeric', 'min:0', 'max:999999999999', 'decimal:0,4'],
            'products.*.stock_lines.*.expiry_date' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    /** @return list<callable> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                foreach ($this->input('products', []) as $productIndex => $product) {
                    if (! \is_array($product) || ! \is_array($product['supplier_codes'] ?? null)) {
                        continue;
                    }

                    $seenCodes = [];
                    foreach ($product['supplier_codes'] as $codeIndex => $code) {
                        if (! \is_string($code)) {
                            continue;
                        }
                        $normalized = strtolower(trim($code));
                        if (isset($seenCodes[$normalized])) {
                            $validator->errors()->add(
                                "products.{$productIndex}.supplier_codes.{$codeIndex}",
                                'Kode supplier tidak boleh berulang untuk produk yang sama.',
                            );
                        }
                        $seenCodes[$normalized] = true;
                    }
                }
            },
        ];
    }
}
