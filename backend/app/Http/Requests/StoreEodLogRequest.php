<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreEodLogRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null
            && ($user->isTeacher() || $user->isAdminHead() || $user->hasPermission('teacher_portal', 'faculty_dpr'));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'eod_status' => ['nullable', 'string', Rule::in(['COMPLETED', 'IN_PROCESS', 'PENDING', 'NOT_COMPLETED'])],
            'topic_name' => ['nullable', 'string', 'max:255'],
            'lecture_no' => ['nullable', 'string', 'max:100'],
            'dsp_plan_id' => ['nullable', 'integer', 'exists:dsp_plans,id'],
            'dsp_completed_lecture_no' => ['nullable', 'integer', 'min:0', 'max:2000'],
            'dsp_progress_status' => ['nullable', 'string', Rule::in(['ON_TRACK', 'SLIGHT_LAG', 'BEHIND', 'AHEAD', 'COMPLETED'])],
            'dsp_lecture_ids' => ['nullable', 'array', 'max:10'],
            'dsp_lecture_ids.*' => ['integer', 'exists:dsp_lectures,id'],
            'session_outcome' => ['nullable', 'string', Rule::in(['COMPLETED', 'PARTIAL', 'CONTINUED', 'NOT_TAKEN', 'CANCELLED'])],
            'actual_minutes' => ['nullable', 'integer', 'min:0', 'max:600'],
            'progress_pct_delta' => ['nullable', 'integer', 'min:0', 'max:100'],
            'remaining_subtopic' => ['nullable', 'string', 'max:255'],
            'covered_topic_paths' => ['nullable', 'array', 'max:100'],
            'covered_topic_paths.*' => ['string', 'max:255'],
            'topic_progress' => ['nullable', 'array', 'max:200'],
            'delay_reason_code' => ['nullable', 'string', 'max:32'],
            'test_name' => ['nullable', 'string', 'max:180'],
            'students_count' => ['nullable', 'integer', 'min:0', 'max:5000'],
            'remarks' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
