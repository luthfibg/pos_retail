<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ImportMigrationCatalogCategoriesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'categories' => ['required', 'array', 'min:1', 'max:2000'],
            'categories.*.name' => ['required', 'string', 'max:120'],
        ];
    }
}
