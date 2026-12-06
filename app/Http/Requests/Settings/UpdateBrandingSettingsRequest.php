<?php

namespace App\Http\Requests\Settings;

use Illuminate\Foundation\Http\FormRequest;

class UpdateBrandingSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('website_title') && is_string($this->input('website_title'))) {
            $title = trim($this->input('website_title'));

            // Kosong/whitespace saja = kembali ke title bawaan "Dikasir".
            $this->merge(['website_title' => $title === '' ? null : $title]);
        }
    }

    public function rules(): array
    {
        return [
            // Title tab browser; kosong = fallback "Dikasir".
            'website_title' => ['nullable', 'string', 'max:60'],
            // SVG sengaja tidak diizinkan (risiko script di file upload).
            'web_logo' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp,gif', 'max:2048'],
            'remove_web_logo' => ['nullable', 'boolean'],
            'favicon' => ['nullable', 'file', 'mimes:png,jpg,jpeg,webp,ico', 'max:1024'],
            'remove_favicon' => ['nullable', 'boolean'],
        ];
    }
}
