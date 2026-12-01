<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ResetMigrationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'approver_user_id' => ['sometimes', 'integer', 'min:1'],
            'approver_username' => ['required', 'string', 'max:100'],
            'approver_password' => ['required', 'string', 'max:255'],
        ];
    }
}
