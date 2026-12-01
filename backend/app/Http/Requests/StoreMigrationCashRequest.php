<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreMigrationCashRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'amount' => ['required', 'string', 'numeric', 'min:0', 'max:999999999999', 'decimal:0,2'],
            'note' => ['nullable', 'string', 'max:255'],
            'cash_registers' => ['sometimes', 'array'],
            'cash_registers.*.register_id' => ['required', 'integer', 'min:1', 'distinct'],
            'cash_registers.*.amount' => ['nullable', 'string', 'numeric', 'min:0', 'max:999999999999', 'decimal:0,2'],
        ];
    }
}
