<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StartUrlRedirectMigrationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'products_enabled' => ['nullable', 'boolean'],
            'categories_enabled' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'products_enabled.boolean' => 'products_enabled must be true or false',
            'categories_enabled.boolean' => 'categories_enabled must be true or false',
        ];
    }
}
