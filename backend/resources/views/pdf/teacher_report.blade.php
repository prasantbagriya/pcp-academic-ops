<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <title>PCP Faculty Report - {{ $faculty->faculty_code }}</title>
    <style>
        @page { margin: 12mm 13mm; }
        body {
            font-family: DejaVu Sans, Helvetica, Arial, sans-serif;
            font-size: 10px;
            color: #010440;
            margin: 0;
            line-height: 1.42;
        }
        table.data thead { display: table-header-group; }
        table.data tr, .summary-grid { page-break-inside: avoid; }
        h2 { page-break-after: avoid; }
        .header {
            background: #010440;
            color: #ffffff;
            padding: 14px 16px;
            border-radius: 6px;
            margin-bottom: 14px;
        }
        .header-sub {
            font-size: 9px;
            color: #99a637;
            text-transform: uppercase;
            letter-spacing: 1px;
            font-weight: bold;
        }
        .header-title {
            font-size: 16px;
            font-weight: bold;
            margin: 4px 0 2px;
        }
        .meta-line {
            font-size: 10px;
            color: #ccd3d9;
        }
        .summary-grid {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 14px;
        }
        .summary-grid td {
            border: 1px solid #ccd3d9;
            padding: 8px 10px;
            background: #f6f8fa;
            width: 25%;
        }
        .label {
            font-size: 8.5px;
            color: #4b71bf;
            text-transform: uppercase;
            font-weight: bold;
        }
        .val {
            font-size: 13px;
            font-weight: bold;
            color: #010440;
            margin-top: 2px;
        }
        h2 {
            font-size: 12px;
            color: #010440;
            border-bottom: 1.5px solid #3b4fbf;
            padding-bottom: 3px;
            margin: 14px 0 8px;
        }
        table.data {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 10px;
        }
        table.data th {
            background: #010440;
            color: #ffffff;
            text-align: left;
            font-size: 9px;
            padding: 6px 7px;
            border: 1px solid #010440;
        }
        table.data td {
            font-size: 9.5px;
            padding: 5px 7px;
            border: 1px solid #ccd3d9;
            vertical-align: top;
        }
        .badge {
            display: inline-block;
            padding: 1px 5px;
            border-radius: 3px;
            font-size: 8px;
            font-weight: bold;
            border: 1px solid #ccd3d9;
            background: #f6f8fa;
        }
        .badge-ok { background: #eef3d3; border-color: #99a637; color: #010440; }
        .badge-warn { background: #fee2e2; border-color: #fca5a5; color: #7f1d1d; }
        .footer {
            margin-top: 14px;
            font-size: 8.5px;
            color: #334155;
            border-top: 1px solid #ccd3d9;
            padding-top: 6px;
        }
    </style>
</head>
<body>
    <div class="header">
        <table style="width:100%;border-collapse:collapse;">
            <tr>
                @if(!empty($logo_data_uri))
                    <td style="width:46px;padding-right:10px;border:none;vertical-align:middle;">
                        <img src="{{ $logo_data_uri }}" alt="Prince Eduhub" style="height:36px;width:auto;background:#ffffff;border-radius:3px;padding:2px;" />
                    </td>
                @endif
                <td style="border:none;vertical-align:middle;">
                    <div class="header-sub">Prince Eduhub · Sikar · Academic Operations</div>
                    <div class="header-title">
                        {{ $faculty->faculty_code }} — {{ $faculty->name }}
                    </div>
                    <div class="meta-line">
                        @if(!empty($show_emp_in_pdf) && $faculty->emp_code)
                            EMP: {{ $faculty->emp_code }} ·
                        @endif
                        Campus: {{ $faculty->homeCampus?->code ?: '—' }} · Subject: {{ $faculty->subject ?: 'General' }}
                        <br />
                        @if (!empty($date_from) && !empty($date_to) && $date_from !== $date_to)
                            Selected Period: {{ $date_from }} to {{ $date_to }} ({{ $period_summary['tasks_count'] ?? 0 }} tasks · {{ \App\Support\DurationFormatter::formatHours($period_summary['scheduled_hours'] ?? 0) }} sched / {{ \App\Support\DurationFormatter::formatHours($period_summary['credited_hours'] ?? 0) }} cred) ·
                        @endif
                        Date: {{ $date }} ({{ $window['day_name'] }}) · Week: {{ $window['week_label'] }} · Resolution Cutoff: {{ $window['resolution_deadline_label'] }} ({{ $window['is_finalized'] ? 'FINALIZED' : 'OPEN' }})
                    </div>
                </td>
            </tr>
        </table>
    </div>

    <table class="summary-grid">
        <tr>
            <td>
                <div class="label">Effective Duty</div>
                <div class="val">{{ \App\Support\DurationFormatter::formatHours($daily_summary['effective_duty_hours'] ?? 0) }}</div>
            </td>
            <td>
                <div class="label">Daily Norm</div>
                <div class="val">{{ \App\Support\DurationFormatter::formatMinutes($daily_summary['norm_minutes'] ?? 480) }}</div>
            </td>
            <td>
                <div class="label">Deficit / Clash</div>
                <div class="val">{{ \App\Support\DurationFormatter::formatHours($daily_summary['deficit_hours'] ?? 0) }} / {{ !empty($daily_summary['has_clash']) ? 'CLASH' : 'CLEAN' }}</div>
            </td>
            <td>
                <div class="label">Notices &amp; Resolutions</div>
                <div class="val">{{ $notices->count() }} / {{ $objections->count() }}</div>
            </td>
        </tr>
    </table>

    @if(!empty($daily_leave))
        <div style="background:#fef2f2;border:1px solid #fca5a5;color:#7f1d1d;padding:7px 10px;border-radius:4px;font-size:9px;margin-bottom:10px;">
            <strong>ON LEAVE ({{ $daily_leave['leave_type'] }} · {{ $daily_leave['leave_scope_label'] }}):</strong>
            Teacher was marked off duty on {{ $date }}.
            @if(!empty($daily_leave['replacement_name'])) · Covered by: <strong>{{ $daily_leave['replacement_name'] }}</strong> @endif
            @if(!empty($daily_leave['reason'])) · Reason: {{ $daily_leave['reason'] }} @endif
        </div>
    @endif

    @if(!empty($continuous_stretches))
        <div style="background:#fff7ed;border:1px solid #fdba74;color:#9a3412;padding:6px 10px;border-radius:4px;font-size:8.5px;margin-bottom:10px;">
            <strong>&#9888; Long Continuous Stretch:</strong>
            @foreach($continuous_stretches as $idx => $st)
                {{ $idx > 0 ? ' · ' : '' }}{{ $st['start_time'] }}–{{ $st['end_time'] }} ({{ $st['duration_minutes'] }} min without &ge;10m break)
            @endforeach
        </div>
    @endif

    <h2>1. Daily Schedule, Monitoring &amp; EOD Report ({{ $date }})</h2>
    <table class="data">
        <thead>
            <tr>
                <th>Time</th>
                <th>Location</th>
                <th>Batch &amp; Task</th>
                <th>Floor Status &amp; Actual In/Out</th>
                <th>EOD Log</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($daily_tasks as $task)
                @php($showRowSubject = $task->subject && strtolower(trim((string) $task->subject)) !== strtolower(trim((string) ($faculty->subject ?? ''))))
                @php($changedAtIst = $task->last_published_changed_at ? $task->last_published_changed_at->copy()->setTimezone('Asia/Kolkata')->format('h:i A').' IST' : null)
                <tr>
                    <td>
                        {{ substr((string) $task->start_time, 0, 5) }}–{{ substr((string) $task->end_time, 0, 5) }}<br />
                        ({{ $task->duration_minutes }}m)
                        @php($wf = $daily_weekly_frequency[(int) $task->id] ?? null)
                        @if (!empty($wf['badge_label']))
                            <br /><span class="badge" style="background:#eef2ff;border-color:#c7d2fe;color:#3b4fbf;font-weight:bold;margin-top:2px;">{{ $wf['badge_label'] }}</span>
                        @endif
                    </td>
                    <td>
                        <strong>{{ $task->campus?->code }}</strong>
                        {{ $task->building?->code ? '· '.$task->building->code : '' }}
                        {{ $task->room?->room_no ? '· '.$task->room->room_no : '' }}
                        @if ($task->creditCampus && $task->creditCampus->id !== $task->campus_id)
                            <br /><span class="badge">Exec: {{ $task->creditCampus->code }}</span>
                        @endif
                    </td>
                    <td>
                        <strong>{{ \App\Models\TaskTypeOption::labelFor($task->task_type) }}</strong>
                        @if ($showRowSubject) · {{ $task->subject }} @endif
                        @if ($task->is_self_study) <span class="badge">Self-Study</span> @endif
                        @if ($changedAtIst) <span class="badge" style="background:#fef3c7;border-color:#d97706;color:#92400e;">&#9888; {{ $changedAtIst }}</span> @endif
                        <br />{{ $task->batch_display ?: ($task->short_class_label ?: '—') }}
                        @if ($task->topic_name)
                            <br /><span style="font-size:8px;color:#334155;">Topic: {{ $task->topic_name }}</span>
                        @endif
                        @if ($task->substituteFaculty)
                            <br /><span style="font-size:8px;color:#334155;">Sub: {{ $task->substituteFaculty->faculty_code }}</span>
                        @endif
                        @if ($task->batch && ($task->batch->coordinator_name || $task->batch->coordinator_phone))
                            <br /><span style="font-size:8px;color:#475569;">Coord: {{ collect([$task->batch->coordinator_name, $task->batch->coordinator_phone])->filter()->implode(' · ') }}</span>
                        @endif
                    </td>
                    <td>
                        @if (in_array($task->task_type, ['LUNCH_BREAK', 'ROOM_BREAK'], true))
                            <span class="badge badge-ok">{{ $task->task_type === 'ROOM_BREAK' ? 'Room Break' : 'Lunch Break' }}</span>
                        @elseif ($task->monitoringLog)
                            @php($mStatus = $task->monitoringLog->status->value)
                            @php($mLabel = match ($mStatus) { 'NAHI_HUA' => 'NOT ATTENDED', 'CHHUTTI' => 'ON LEAVE', 'CANCELLED' => 'CANCELLED', default => $mStatus })
                            @php($mBadgeClass = $mStatus === 'HELD' ? 'badge-ok' : 'badge-warn')
                            <span class="badge {{ $mBadgeClass }}">{{ $mLabel }}</span>
                            ({{ ($task->monitoringLog->credit_faculty_id !== null && (int) $task->monitoringLog->credit_faculty_id !== $faculty->id) ? 0 : $task->monitoringLog->credit_minutes }}m)
                            @if (!in_array($mStatus, ['NAHI_HUA', 'CHHUTTI', 'CANCELLED'], true))
                                <br />In: {{ $task->monitoringLog->effectiveTeacherInTime((string) $task->start_time) ?? '—' }} /
                                Out: {{ $task->monitoringLog->actual_out_time ? substr((string) $task->monitoringLog->actual_out_time, 0, 5) : '—' }}
                            @endif
                        @else
                            <span class="badge">{{ $task->status->value === 'DRAFT' ? 'Unpublished' : 'Pending Floor Log' }}</span>
                        @endif
                    </td>
                    <td>
                        @if ($task->eodTeachingLog)
                            <span class="badge {{ ($task->eodTeachingLog->eod_status ?? 'COMPLETED') === 'COMPLETED' ? 'badge-ok' : 'badge-warn' }}">
                                {{ str_replace('_', ' ', $task->eodTeachingLog->eod_status ?? 'COMPLETED') }}
                            </span>
                            @if ($task->eodTeachingLog->topic_name)
                                <br /><strong>Topic:</strong> {{ $task->eodTeachingLog->topic_name }}
                            @endif
                            @if ($task->eodTeachingLog->lecture_no)
                                ({{ $task->eodTeachingLog->lecture_no }})
                            @endif
                            @if ($task->eodTeachingLog->test_name)
                                <br /><strong>Test:</strong> {{ $task->eodTeachingLog->test_name }}
                            @endif
                            @if ($task->eodTeachingLog->remarks)
                                <br />{{ $task->eodTeachingLog->remarks }}
                            @endif
                        @else
                            —
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="5">No tasks scheduled on {{ $date }}.</td></tr>
            @endforelse
        </tbody>
    </table>

    @if (!empty($daily_eod_report))
        <div style="border: 1px solid #cbd5e1; padding: 8px 10px; margin-bottom: 12px; background: #f8fafc;">
            <strong>Time Table cum DPR Sign-Off ({{ $date }}):</strong>
            Status: Auto-Accepted ·
            <strong>Remarks by Faculty:</strong> {{ $daily_eod_report->remarks_by_faculty ?: 'None' }} ·
            <strong>Sign.:</strong> {{ $daily_eod_report->faculty_signature ?: $faculty->name }} ·
            <strong>Submitted:</strong> {{ $daily_eod_report->submitted_at?->setTimezone('Asia/Kolkata')->format('d M Y, h:i A') }} IST
        </div>
    @endif

    @if (!empty($date_from) && !empty($date_to) && $date_from !== $date_to && isset($period_tasks))
        <h2>1B. Selected Period Task Breakdown ({{ $date_from }} to {{ $date_to }})</h2>
        <table class="data">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Time</th>
                    <th>Location &amp; Batch</th>
                    <th>Floor Log</th>
                    <th>EOD Status</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($period_tasks as $pt)
                    <tr>
                        <td>{{ $pt->schedule_date->toDateString() }}</td>
                        <td>{{ substr((string) $pt->start_time, 0, 5) }}–{{ substr((string) $pt->end_time, 0, 5) }}</td>
                        <td>{{ $pt->campus?->code }} {{ $pt->room?->room_no ? '· '.$pt->room->room_no : '' }} — {{ $pt->batch_display ?: \App\Models\TaskTypeOption::labelFor($pt->task_type) }}</td>
                        <td>
                            @if ($pt->monitoringLog)
                                @php($pStatus = $pt->monitoringLog->status->value)
                                @php($pLabel = match ($pStatus) { 'NAHI_HUA' => 'NOT ATTENDED', 'CHHUTTI' => 'ON LEAVE', 'CANCELLED' => 'CANCELLED', default => $pStatus })
                                <span class="badge {{ $pStatus === 'HELD' ? 'badge-ok' : 'badge-warn' }}">{{ $pLabel }}</span> ({{ $pt->monitoringLog->credit_minutes }}m)
                            @else
                                Pending
                            @endif
                        </td>
                        <td>
                            @if ($pt->eodTeachingLog)
                                {{ str_replace('_', ' ', $pt->eodTeachingLog->eod_status ?? 'COMPLETED') }}
                                @if ($pt->eodTeachingLog->topic_name) · {{ $pt->eodTeachingLog->topic_name }} @endif
                            @else
                                —
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5">No tasks scheduled in selected period ({{ $date_from }} to {{ $date_to }}).</td></tr>
                @endforelse
            </tbody>
        </table>
    @endif

    <h2>2. Weekly Report ({{ $window['week_label'] }} — Monday to Sunday)</h2>
    <table class="data">
        <thead>
            <tr>
                <th>Day</th>
                <th>Scheduled Tasks</th>
                <th>Classes Held</th>
                <th>Scheduled Hours</th>
                <th>Credited Hours</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($weekly_days as $wday)
                <tr>
                    <td>
                        {{ $wday['day'] }} ({{ $wday['date'] }})
                        @if(!empty($wday['on_leave']))
                            <br /><span class="badge badge-warn">ON LEAVE · {{ $wday['leave_type'] }}@if(!empty($wday['replacement_name'])) · Covered by {{ $wday['replacement_name'] }}@endif</span>
                        @endif
                    </td>
                    <td>{{ $wday['tasks_count'] }}</td>
                    <td>{{ $wday['held_count'] }}</td>
                    <td>{{ \App\Support\DurationFormatter::formatHours($wday['scheduled_hours']) }}</td>
                    <td>{{ \App\Support\DurationFormatter::formatHours($wday['credited_hours']) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <h2>3. Notices, Complaints &amp; Resolution History</h2>
    <table class="data">
        <thead>
            <tr>
                <th>Date</th>
                <th>Type / Status</th>
                <th>Title &amp; Details</th>
                <th>Admin Decision / Issuer</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($notices as $notice)
                <tr>
                    <td>{{ $notice->notice_date?->toDateString() }}</td>
                    <td>
                        <span class="badge {{ $notice->severity === 'URGENT' ? 'badge-warn' : 'badge-ok' }}">
                            {{ $notice->displayCategoryLabel() }} · {{ $notice->severity }}
                        </span>
                        <br /><span style="font-size: 7.8px; color: #334155;">{{ $notice->timelineSummary()['final_validity_label'] }}</span>
                        @if(!empty($notice->reference_no))
                            <br /><span style="font-size: 8px; color: #475569;">{{ $notice->reference_no }}</span>
                        @endif
                    </td>
                    <td>
                        <strong>{{ $notice->title }}</strong><br />{{ $notice->message }}
                        @if(!empty($notice->teacher_reply_text))
                            <br /><span style="font-size: 8px; color: #1e3a8a;"><strong>Teacher Reply/Objection:</strong> {{ $notice->teacher_reply_text }}</span>
                        @endif
                        @if(!empty($notice->ah_review_note))
                            <br /><span style="font-size: 8px; color: #010440;"><strong>AH Decision:</strong> {{ $notice->ah_review_note }}</span>
                        @endif
                    </td>
                    <td>{{ $notice->signatory_line ?: ($notice->issuer?->name ?? 'Admin Head') }}</td>
                </tr>
            @empty
                <tr><td colspan="4">No formal notices or complaints on record.</td></tr>
            @endforelse

            @foreach ($objections as $obj)
                <tr>
                    <td>{{ $obj->task_date?->toDateString() ?? $obj->week_start_date?->toDateString() }}</td>
                    <td><span class="badge">RESOLUTION · {{ $obj->status->value }}</span></td>
                    <td>{{ $obj->resolution_type }}: {{ $obj->reason_text }}</td>
                    <td>
                        {{ $obj->reviewer?->name ?? 'Pending Admin Head' }}
                        @if ($obj->ah_resolution_note)
                            <br />Note: {{ $obj->ah_resolution_note }}
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>

    @if(!empty($abbreviation_legend))
        <div style="margin-top: 10px; padding: 6px 8px; background: #f8fafc; border: 1px solid #ccd3d9; border-radius: 3px; font-size: 7.8px; color: #475569;">
            <strong>Legend:</strong> {{ implode(' · ', $abbreviation_legend) }}
        </div>
    @endif

    <div class="footer">
        Generated at {{ $generated_at }} · Official Faculty Report · Prince Eduhub, Sikar · Confidential Institutional Record
    </div>
</body>
</html>
