<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StorePrestashopConnectionRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $isNew = ! \App\Models\PrestashopConnection::query()
            ->where('shop_id', request()->attributes->get('shop')?->id)
            ->exists();

        return [
            'api_url' => [$isNew ? 'required' : 'sometimes', 'url', 'max:255'],
            'api_key' => [$isNew ? 'required' : 'nullable', 'string', 'max:255'],
            'debug_mode' => ['nullable', 'boolean'],
            'language_config' => ['nullable', 'array'],
            'prestashop_shop_id' => ['nullable', 'string', 'max:64'],
            'prestashop_shop_name' => ['nullable', 'string', 'max:255'],
        ];
    }
}
