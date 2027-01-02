<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ExportMediaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'asset_ids' => ['required', 'array', 'min:1', 'max:50'],
            'asset_ids.*' => ['required'],
            'variant' => ['nullable', 'string', 'in:original,webp,large,medium,small,thumb'],
            'async' => ['nullable', 'boolean'],
        ];
    }
}
