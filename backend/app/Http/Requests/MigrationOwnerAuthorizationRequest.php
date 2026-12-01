<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class MigrationOwnerAuthorizationRequest extends FormRequest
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
            'approver_password' => ['nullable', 'string', 'max:255'],
            'approver_key' => ['nullable', 'string', 'max:255'],
        ];
    }
}
