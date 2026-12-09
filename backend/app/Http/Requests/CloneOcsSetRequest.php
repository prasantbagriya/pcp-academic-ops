<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class CloneOcsSetRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        if ($user === null || ! $user->hasPermission('ocs_scheduler')) {
            return false;
        }

        if ($this->boolean('force_replace_logged') && ! $user->isAdminHead()) {
            return false;
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'source_date' => ['required', 'date_format:Y-m-d'],
            'target_date' => ['required', 'date_format:Y-m-d', 'different:source_date'],
            'ocs_division_id' => ['nullable', 'integer', 'exists:ocs_divisions,id'],
            'campus_id' => ['nullable', 'integer', 'exists:campuses,id'],
            'building_code' => ['nullable', 'string', 'max:32'],
            'mode' => ['nullable', 'string', 'in:REPLACE_SCOPE,APPEND_ONLY'],
            'force_replace_logged' => ['nullable', 'boolean'],
        ];
    }
}
