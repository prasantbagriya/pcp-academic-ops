<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\PublicationStage;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class PublishScheduleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isAdminHead() ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'schedule_date' => ['required', 'date_format:Y-m-d'],
            'stage' => ['required', Rule::enum(PublicationStage::class)],
            'campus_id' => ['nullable', 'integer', 'exists:campuses,id'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
