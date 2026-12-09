<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\PublicationStage;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ApplyOcsTextSetRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        if ($user === null || ! $user->hasPermission('ocs_scheduler')) {
            return false;
        }

        if ($this->filled('publish_stage') && ! $user->isAdminHead()) {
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
            'target_date' => ['required', 'date_format:Y-m-d'],
            'raw_text' => ['required', 'string', 'max:500000'],
            'ocs_division_id' => ['nullable', 'integer', 'exists:ocs_divisions,id'],
            'campus_id' => ['nullable', 'integer', 'exists:campuses,id'],
            'building_code' => ['nullable', 'string', 'max:32'],
            'mode' => ['nullable', 'string', 'in:REPLACE_SCOPE,MERGE_LINES'],
            'dry_run' => ['nullable', 'boolean'],
            'force_replace_logged' => ['nullable', 'boolean'],
            'publish_stage' => ['nullable', Rule::enum(PublicationStage::class)],
        ];
    }
}
