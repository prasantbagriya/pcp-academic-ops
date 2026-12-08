<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class StoreEodLogRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && ($user->isTeacher() || $user->isAdminHead());
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'topic_name' => ['required', 'string', 'max:255'],
            'lecture_no' => ['required', 'string', 'max:64'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ];
    }
}
