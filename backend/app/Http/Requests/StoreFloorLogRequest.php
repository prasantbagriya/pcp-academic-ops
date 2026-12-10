<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\HuiActivity;
use App\Enums\MonitoringStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreFloorLogRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && ($user->isFloorIncharge() || $user->isBuildingIncharge() || $user->isAdminHead());
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'status' => ['required', Rule::enum(MonitoringStatus::class)],
            'hui_activity' => ['required', Rule::enum(HuiActivity::class)],
            'actual_in_time' => ['nullable', 'date_format:H:i'],
            'actual_out_time' => ['nullable', 'date_format:H:i'],
            'substitute_faculty_id' => ['nullable', 'integer', 'exists:faculty,id'],
            'student_count' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'remark' => ['nullable', 'string', 'max:500'],
            'teacher_arrived_on_time' => ['sometimes', 'boolean'],
            'teacher_arrived_at' => ['nullable', 'date_format:H:i'],
            'delay_reason' => ['nullable', 'string', 'max:255'],
            'floor_miss_reason' => ['nullable', 'string', 'max:500'],
            'allow_clash' => ['nullable', 'boolean'],
        ];
    }
}
