<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ImportMigrationCatalogSuppliersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'suppliers' => ['required', 'array', 'min:1', 'max:2000'],
            'suppliers.*.code' => ['required', 'string', 'max:30', 'regex:/^[A-Za-z0-9._\-]+$/'],
            'suppliers.*.name' => ['required', 'string', 'max:150'],
            'suppliers.*.contact_name' => ['nullable', 'string', 'max:120'],
            'suppliers.*.phone' => ['nullable', 'string', 'max:40'],
            'suppliers.*.address' => ['nullable', 'string', 'max:255'],
        ];
    }
}
