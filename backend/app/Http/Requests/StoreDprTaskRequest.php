<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\TaskTypeOption;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreDprTaskRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->has('task_type')) {
            $raw = preg_replace('/[^A-Z0-9_]+/', '_', strtoupper(trim((string) $this->input('task_type')))) ?: '';
            $this->merge(['task_type' => trim($raw, '_')]);
        }
    }

    public function authorize(): bool
    {
        return $this->user()?->hasPermission('faculty_dpr', 'ocs_scheduler') ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        TaskTypeOption::ensureDefaults();

        return [
            'schedule_date' => ['required', 'date_format:Y-m-d'],
            'campus_id' => ['required', 'integer', 'exists:campuses,id'],
            'credit_campus_id' => ['nullable', 'integer', 'exists:campuses,id'],
            'building_id' => ['nullable', 'integer', 'exists:buildings,id'],
            'room_id' => ['nullable', 'integer', 'exists:rooms,id'],
            'batch_id' => ['nullable', 'integer', 'exists:batches,id'],
            'batch_display' => ['nullable', 'string', 'max:128'],
            'short_class_label' => ['nullable', 'string', 'max:64'],
            'subject' => ['nullable', 'string', 'max:64'],
            'topic_name' => ['nullable', 'string', 'max:200'],
            'planned_dsp_lecture_id' => ['nullable', 'integer', 'exists:dsp_lectures,id'],
            'substitute_faculty_id' => ['nullable', 'integer', 'exists:faculty,id'],
            'is_self_study' => ['nullable', 'boolean'],
            'task_type' => ['required', 'string', 'max:32', Rule::in(TaskTypeOption::activeCodes())],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            'day_rule' => ['nullable', 'string', 'max:32'],
            'allow_clash' => ['nullable', 'boolean'],
            'change_reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
