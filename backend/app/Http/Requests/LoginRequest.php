<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class LoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'identifier' => ['required', 'string', 'max:160'],
            'password' => ['required', 'string', 'min:4', 'max:128'],
            'device_name' => ['nullable', 'string', 'max:80'],
            'remember_me' => ['nullable', 'boolean'],
            'captcha_token' => ['nullable', 'string', 'max:4096'],
        ];
    }
}
