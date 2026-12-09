<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\TaskType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreDprTaskRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission('faculty_dpr', 'ocs_scheduler') ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'schedule_date' => ['required', 'date_format:Y-m-d'],
            'campus_id' => ['required', 'integer', 'exists:campuses,id'],
            'credit_campus_id' => ['nullable', 'integer', 'exists:campuses,id'],
            'building_id' => ['nullable', 'integer', 'exists:buildings,id'],
            'room_id' => ['nullable', 'integer', 'exists:rooms,id'],
            'batch_display' => ['nullable', 'string', 'max:128'],
            'short_class_label' => ['nullable', 'string', 'max:64'],
            'subject' => ['nullable', 'string', 'max:64'],
            'task_type' => ['required', Rule::enum(TaskType::class)],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            'day_rule' => ['nullable', 'string', 'max:32'],
            'allow_clash' => ['nullable', 'boolean'],
        ];
    }
}
