<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreDailyEodReportRequest extends FormRequest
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
            'faculty_id' => ['nullable', 'integer', 'exists:faculty,id'],
            'schedule_date' => ['required', 'date_format:Y-m-d'],
            'remarks_by_faculty' => ['nullable', 'string', 'max:2000'],
            'faculty_signature' => ['nullable', 'string', 'max:120'],
            'entries' => ['present', 'array', 'max:50'],
            'entries.*.dpr_task_id' => ['required', 'integer', 'exists:faculty_dpr_tasks,id'],
            'entries.*.eod_status' => ['required', 'string', Rule::in(['COMPLETED', 'IN_PROCESS', 'PENDING', 'NOT_COMPLETED'])],
            'entries.*.topic_name' => ['nullable', 'string', 'max:255'],
            'entries.*.lecture_no' => ['nullable', 'string', 'max:100'],
            'entries.*.dsp_plan_id' => ['nullable', 'integer', 'exists:dsp_plans,id'],
            'entries.*.dsp_completed_lecture_no' => ['nullable', 'integer', 'min:0', 'max:2000'],
            'entries.*.dsp_progress_status' => ['nullable', 'string', Rule::in(['ON_TRACK', 'SLIGHT_LAG', 'BEHIND', 'AHEAD', 'COMPLETED'])],
            'entries.*.dsp_lecture_ids' => ['nullable', 'array', 'max:10'],
            'entries.*.dsp_lecture_ids.*' => ['integer', 'exists:dsp_lectures,id'],
            'entries.*.session_outcome' => ['nullable', 'string', Rule::in(['COMPLETED', 'PARTIAL', 'CONTINUED', 'NOT_TAKEN', 'CANCELLED'])],
            'entries.*.actual_minutes' => ['nullable', 'integer', 'min:0', 'max:600'],
            'entries.*.progress_pct_delta' => ['nullable', 'integer', 'min:0', 'max:100'],
            'entries.*.remaining_subtopic' => ['nullable', 'string', 'max:255'],
            'entries.*.covered_topic_paths' => ['nullable', 'array', 'max:100'],
            'entries.*.covered_topic_paths.*' => ['string', 'max:255'],
            'entries.*.topic_progress' => ['nullable', 'array', 'max:200'],
            'entries.*.delay_reason_code' => ['nullable', 'string', 'max:32'],
            'entries.*.test_name' => ['nullable', 'string', 'max:180'],
            'entries.*.students_count' => ['nullable', 'integer', 'min:0', 'max:5000'],
            'entries.*.remarks' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
