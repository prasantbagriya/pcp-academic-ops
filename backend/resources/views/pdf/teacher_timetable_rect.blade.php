<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <title>PCP Faculty Timetable - {{ $faculty->faculty_code }}</title>
    <style>
        @page { margin: 8mm 8mm; }
        body {
            font-family: DejaVu Sans, Helvetica, Arial, sans-serif;
            font-size: 8px;
            color: #010440;
            margin: 0;
            line-height: 1.28;
        }
        .rect-frame {
            border: 1.5px solid #010440;
            border-radius: 5px;
            overflow: hidden;
            background: #ffffff;
        }
        .rect-header {
            background: #010440;
            color: #ffffff;
            padding: 10px 14px;
        }
        .hdr-table {
            width: 100%;
            border-collapse: collapse;
        }
        .hdr-table td {
            border: none;
            padding: 0;
            vertical-align: middle;
        }
        .kicker {
            font-size: 8px;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 0.9px;
            color: #99a637;
        }
        .fac-title {
            font-size: 15px;
            font-weight: bold;
            margin: 2px 0;
        }
        .fac-meta {
            font-size: 8.5px;
            color: #cbd5e1;
        }
        .meta-pill {
            display: inline-block;
            padding: 3px 7px;
            border-radius: 3px;
            font-size: 8px;
            font-weight: bold;
            background: #eef2ff;
            color: #010440;
            margin-left: 4px;
        }
        .meta-pill-lunch {
            background: #fef9c3;
            color: #78350f;
            border: 0.6px solid #d97706;
        }
        .kpi-bar {
            width: 100%;
            border-collapse: collapse;
            background: #f8fafc;
            border-bottom: 1px solid #cbd5e1;
        }
        .kpi-bar td {
            border-right: 0.8px solid #cbd5e1;
            padding: 5px 10px;
            width: 20%;
        }
        .kpi-bar td:last-child { border-right: none; }
        .kpi-lbl {
            font-size: 7.5px;
            color: #4b71bf;
            font-weight: bold;
            text-transform: uppercase;
        }
        .kpi-val {
            font-size: 11px;
            font-weight: bold;
            color: #010440;
            margin-top: 1px;
        }
        table.rect-grid {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
        }
        table.rect-grid th {
            background: #3b4fbf;
            color: #ffffff;
            font-size: 7px;
            padding: 3.5px 4px;
            border: 0.7px solid #cbd5e1;
            text-align: left;
            word-wrap: break-word;
            overflow-wrap: break-word;
        }
        table.rect-grid td {
            border: 0.7px solid #cbd5e1;
            padding: 3.5px 4px;
            vertical-align: top;
            font-size: 7px;
            word-wrap: break-word;
            overflow-wrap: break-word;
        }
        .lunch-row td {
            background: #fef9c3 !important;
            color: #78350f !important;
            font-weight: bold;
            text-align: center;
            padding: 5px 8px;
            border-top: 1.2px solid #d97706;
            border-bottom: 1.2px solid #d97706;
            font-size: 8.5px;
            letter-spacing: 0.4px;
        }
        .cell-pill {
            border: 0.6px solid #cbd5e1;
            border-radius: 3px;
            padding: 3px 5px;
            margin-bottom: 3px;
        }
        .cell-pill:last-child { margin-bottom: 0; }
        .badge {
            display: inline-block;
            padding: 1px 4px;
            border-radius: 2px;
            font-size: 7.5px;
            font-weight: bold;
            border: 0.6px solid #cbd5e1;
            background: #ffffff;
            color: #010440;
        }
        .free-row td {
            background: #f8fafc !important;
            color: #64748b !important;
            font-style: italic;
            font-size: 8px;
            padding: 4px 8px;
        }
        .stretch-warn {
            background: #fff7ed;
            border-bottom: 1px solid #fdba74;
            color: #9a3412;
            padding: 5px 12px;
            font-size: 8px;
            font-weight: bold;
        }
        .legend-bar {
            background: #f8fafc;
            border-top: 0.8px solid #cbd5e1;
            padding: 4px 12px;
            font-size: 7.2px;
            color: #475569;
        }
        .rect-footer {
            background: #f8fafc;
            border-top: 1px solid #cbd5e1;
            padding: 6px 12px;
            font-size: 7.5px;
            color: #475569;
        }
    </style>
</head>
<body>
    <div class="rect-frame">
        <div class="rect-header">
            <table class="hdr-table">
                <tr>
                    @if(!empty($logo_data_uri))
                        <td style="width: 44px; padding-right: 10px;">
                            <img src="{{ $logo_data_uri }}" alt="Prince Eduhub" style="height: 36px; width: auto; background: #ffffff; border-radius: 3px; padding: 2px;" />
                        </td>
                    @endif
                    <td>
                        <div class="kicker">
                            Prince Eduhub · Sikar · {{ $layout === 'timetable_weekly' ? 'Faculty Weekly Timetable' : 'Faculty Daily Timetable' }}
                        </div>
                        <div class="fac-title">{{ $faculty->faculty_code }} — {{ $faculty->name }}</div>
                        <div class="fac-meta">
                            Subject: {{ $faculty->subject ?: 'General' }}
                            @if(!empty($show_emp_in_pdf) && $faculty->emp_code)
                                · EMP: {{ $faculty->emp_code }}
                            @endif
                            · Home Wing: {{ $faculty->homeCampus?->code ?: '—' }}
                            · {{ $layout === 'timetable_weekly' ? 'Week: '.$window['week_label'] : 'Date: '.$date.' ('.$window['day_name'].')' }}
                        </div>
                    </td>
                    <td style="text-align: right;">
                        <span class="meta-pill">
                            Norm: {{ \App\Support\DurationFormatter::formatMinutes($daily_summary['norm_minutes'] ?? $faculty->min_daily_duty_minutes ?? 480) }}
                        </span>
                    </td>
                </tr>
            </table>
        </div>

        @if ($layout === 'timetable_weekly')
            @php($grid = $weekly_rect_grid ?? ['days' => [], 'rows' => [], 'total_tasks' => 0, 'total_scheduled_hours' => 0])
            <table class="kpi-bar">
                <tr>
                    <td><div class="kpi-lbl">Week Window</div><div class="kpi-val">{{ $window['week_label'] }}</div></td>
                    <td><div class="kpi-lbl">OCS Periods</div><div class="kpi-val">{{ $grid['total_tasks'] ?? 0 }} Periods</div></td>
                    <td><div class="kpi-lbl">Weekly Scheduled Hours</div><div class="kpi-val">{{ \App\Support\DurationFormatter::formatHours($grid['total_scheduled_hours'] ?? 0) }}</div></td>
                    <td><div class="kpi-lbl">Lunch Break</div><div class="kpi-val">{{ $grid['lunch_window'] ?? ($daily_pattern['lunch_window'] ?? '13:00–13:40') }}</div></td>
                    <td><div class="kpi-lbl">Wings Active</div><div class="kpi-val">{{ !empty($grid['wings']) ? implode(', ', $grid['wings']) : ($faculty->homeCampus?->code ?: 'ALL') }}</div></td>
                </tr>
            </table>

            <table class="rect-grid">
                <thead>
                    <tr>
                        <th style="width: 13%;">TIME</th>
                        @foreach (($grid['days'] ?? []) as $day)
                            @php($wMeta = collect($weekly_days ?? [])->firstWhere('date', $day['date']))
                            <th style="width: {{ round(87 / max(1, count($grid['days'] ?? [])), 2) }}%;">
                                {{ $day['short_day'] }}<br />
                                <span style="font-weight:normal;font-size:6.2px;color:#e2e8f0;">
                                    {{ $day['date'] }} · {{ $day['tasks_count'] }}p
                                    @if(!empty($wMeta['on_leave']))
                                        · LEAVE ({{ $wMeta['leave_type'] }})
                                    @endif
                                </span>
                            </th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @forelse (($grid['rows'] ?? []) as $row)
                        @if (($row['row_type'] ?? 'SLOT') === 'LUNCH_BREAK')
                            <tr class="lunch-row">
                                <td colspan="{{ count($grid['days'] ?? []) + 1 }}">
                                    {{ $row['label'] }}
                                </td>
                            </tr>
                        @else
                            <tr>
                                <td style="font-weight:bold;background:#f8fafc;font-size:6.5px;">{!! str_replace('-', '-<br />', e($row['time_key'])) !!}</td>
                                @foreach (($grid['days'] ?? []) as $day)
                                    @php($items = $row['cells'][$day['date']] ?? [])
                                    <td>
                                        @forelse ($items as $item)
                                            <div class="cell-pill" @if(!empty($item['task_color'])) style="background: {{ $item['task_color'] }};" @endif>
                                                <div style="font-weight:bold;">
                                                    <span class="badge">{{ $item['task_label'] }}</span>
                                                    @if(!empty($item['show_subject']) && !empty($item['subject']))
                                                        {{ $item['subject'] }}
                                                    @endif
                                                    @if(!empty($item['is_self_study']))
                                                        <span class="badge">Self-Study</span>
                                                    @endif
                                                    @if(!empty($item['changed_at_ist']))
                                                        <span class="badge" style="background:#fef3c7;border-color:#d97706;color:#92400e;">&#9888; {{ $item['changed_at_ist'] }}</span>
                                                    @endif
                                                </div>
                                                @if(!empty($item['batch_display']))
                                                    <div style="font-size:7.5px;color:#1e293b;">{{ $item['batch_display'] }}</div>
                                                @endif
                                                @if(!empty($item['topic_name']))
                                                    <div style="font-size:7px;color:#334155;">Topic: {{ $item['topic_name'] }}</div>
                                                @endif
                                                <div style="font-size:7px;color:#475569;">
                                                    {{ collect([$item['campus_code'], $item['building_code'], $item['room_no'], $item['floor_label']])->filter()->implode(' · ') }}
                                                </div>
                                            </div>
                                        @empty
                                            <span style="color:#cbd5e1;">—</span>
                                        @endforelse
                                    </td>
                                @endforeach
                            </tr>
                        @endif
                    @empty
                        <tr>
                            <td colspan="{{ count($grid['days'] ?? []) + 1 }}" style="text-align:center;padding:16px;color:#64748b;">
                                No scheduled classes recorded in {{ $window['week_label'] }}.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        @else
            <table class="kpi-bar">
                <tr>
                    <td style="width: 25%;"><div class="kpi-lbl">Scheduled Span</div><div class="kpi-val">{{ !empty($daily_pattern['first_start']) ? $daily_pattern['first_start'].'–'.$daily_pattern['last_end'] : '—' }}</div></td>
                    <td style="width: 25%;">
                        <div class="kpi-lbl">OCS Periods</div>
                        <div class="kpi-val">{{ $daily_pattern['class_slots_count'] ?? 0 }} Periods</div>
                        @if(!empty($daily_pattern['period_breakdown']))
                            <div style="font-size:7.2px;color:#475569;font-weight:normal;">{{ $daily_pattern['period_breakdown'] }}</div>
                        @endif
                    </td>
                    <td style="width: 25%;"><div class="kpi-lbl">Scheduled Duty</div><div class="kpi-val">{{ \App\Support\DurationFormatter::formatMinutes($daily_pattern['pure_class_minutes'] ?? ($daily_summary['effective_duty_minutes'] ?? 0)) }}</div></td>
                    <td style="width: 25%;"><div class="kpi-lbl">Wings Covered</div><div class="kpi-val">{{ !empty($daily_pattern['campuses']) ? implode(', ', $daily_pattern['campuses']) : ($faculty->homeCampus?->code ?: '—') }}</div></td>
                </tr>
            </table>

            @if(!empty($daily_leave))
                <div style="margin: 6px 0 8px 0; padding: 6px 9px; background: #FFFBEB; border: 1px solid #FCD34D; border-left: 3px solid #D97706; border-radius: 3px; font-size: 9px; color: #78350F;">
                    <strong>ON LEAVE ({{ data_get($daily_leave, 'status', 'APPROVED') }}):</strong>
                    {{ str_replace('_', ' ', (string) data_get($daily_leave, 'leave_type', 'LEAVE')) }}
                    · {{ data_get($daily_leave, 'scope_label') ?: str_replace('_', ' ', (string) data_get($daily_leave, 'leave_scope', 'FULL DAY')) }}
                    @if(data_get($daily_leave, 'start_time') && data_get($daily_leave, 'end_time'))
                        ({{ substr((string) data_get($daily_leave, 'start_time'), 0, 5) }}–{{ substr((string) data_get($daily_leave, 'end_time'), 0, 5) }})
                    @endif
                    @if(data_get($daily_leave, 'reason'))
                        — {{ data_get($daily_leave, 'reason') }}
                    @endif
                </div>
            @endif

            @if(!empty($continuous_stretches))
                <div class="stretch-warn">
                    &#9888; Long Continuous Stretch Alert:
                    @foreach($continuous_stretches as $idx => $st)
                        {{ $idx > 0 ? ' · ' : '' }}{{ $st['start_time'] }}–{{ $st['end_time'] }} ({{ $st['duration_minutes'] }} min without &ge;10m break)
                    @endforeach
                </div>
            @endif

            <table class="rect-grid">
                <thead>
                    <tr>
                        <th style="width: 15%;">Time Window</th>
                        <th style="width: 22%;">Wing · Bldg · Room</th>
                        <th style="width: 22%;">Batch &amp; Class</th>
                        <th style="width: 22%;">Task &amp; Details</th>
                        <th style="width: 19%;">Status / Credit</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse (($daily_timeline_items ?? []) as $item)
                        @if ($item['kind'] === 'LUNCH_BREAK')
                            <tr class="lunch-row">
                                <td colspan="5">
                                    {{ $item['label'] }} · {{ $item['start_time'] }}–{{ $item['end_time'] }} ({{ $item['duration_minutes'] }} min)
                                </td>
                            </tr>
                        @elseif ($item['kind'] === 'FREE')
                            <tr class="free-row">
                                <td style="white-space:nowrap;">{{ $item['start_time'] }}–{{ $item['end_time'] }} ({{ $item['duration_minutes'] }} min)</td>
                                <td colspan="4">Free</td>
                            </tr>
                        @else
                            <tr>
                                <td style="font-weight:bold;background:#f8fafc;white-space:nowrap;">
                                    {{ $item['start_time'] }}–{{ $item['end_time'] }}<br />
                                    <span style="font-weight:normal;font-size:7.5px;color:#475569;">({{ $item['duration_minutes'] }} min)</span>
                                </td>
                                <td>
                                    <strong>{{ $item['campus_code'] ?: '—' }}</strong>
                                    {{ $item['building_code'] ? ' · '.$item['building_code'] : '' }}
                                    {{ $item['room_no'] ? ' · '.$item['room_no'] : '' }}
                                    @if(!empty($item['floor_label']))
                                        <br /><span style="font-size:7.5px;color:#4b71bf;">{{ $item['floor_label'] }}</span>
                                    @endif
                                    @if(!empty($item['credit_campus_code']) && $item['credit_campus_code'] !== $item['campus_code'])
                                        <br /><span class="badge">Exec Wing: {{ $item['credit_campus_code'] }}</span>
                                    @endif
                                </td>
                                <td>
                                    <strong>{{ $item['batch_display'] ?: ($item['short_class_label'] ?: '—') }}</strong>
                                    @if(!empty($item['short_class_label']) && $item['batch_display'] !== $item['short_class_label'])
                                        <br /><span style="font-size:7.5px;color:#475569;">{{ $item['short_class_label'] }}</span>
                                    @endif
                                    @if(!empty($item['coordinator_name']) || !empty($item['coordinator_phone']))
                                        <br /><span style="font-size:7.2px;color:#475569;">Coord: {{ collect([$item['coordinator_name'], $item['coordinator_phone']])->filter()->implode(' · ') }}</span>
                                    @endif
                                </td>
                                <td @if(!empty($item['task_color'])) style="background: {{ $item['task_color'] }};" @endif>
                                    <span class="badge">{{ $item['task_label'] }}</span>
                                    @if(!empty($item['show_subject']) && !empty($item['subject']))
                                        <strong>{{ $item['subject'] }}</strong>
                                    @endif
                                    @if(!empty($item['is_self_study']))
                                        <span class="badge">Self-Study</span>
                                    @endif
                                    @if(!empty($item['topic_name']))
                                        <div style="font-size:7.5px;color:#1e293b;margin-top:2px;">Topic: {{ $item['topic_name'] }}</div>
                                    @endif
                                    @if(!empty($item['substitute_faculty_code']))
                                        <div style="font-size:7.5px;color:#334155;margin-top:1px;">Sub: {{ $item['substitute_faculty_code'] }}</div>
                                    @endif
                                    @if(!empty($item['has_clash']))
                                        <span class="badge" style="background:#ffe4e6;border-color:#f43f5e;color:#881337;">CLASH</span>
                                    @endif
                                </td>
                                <td>
                                    @if(!empty($item['monitoring_status']))
                                        <span class="badge">{{ $item['monitoring_status'] }} ({{ $item['credit_minutes'] }}m)</span>
                                        <br /><span style="font-size:7.5px;color:#475569;">In {{ $item['actual_in_time'] ?: '—' }} · Out {{ $item['actual_out_time'] ?: '—' }}</span>
                                    @else
                                        <span class="badge">{{ $item['schedule_status'] }}</span>
                                    @endif
                                    @if(!empty($item['is_changed_after_publish']) && !empty($item['changed_at_ist']))
                                        <br /><span class="badge" style="background:#fef3c7;border-color:#d97706;color:#92400e;margin-top:2px;">&#9888; Edited {{ $item['changed_at_ist'] }}</span>
                                    @endif
                                </td>
                            </tr>
                        @endif
                    @empty
                        <tr>
                            <td colspan="5" style="text-align:center;padding:18px;color:#64748b;">
                                No scheduled classes found for {{ $date }}.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        @endif

        @if(!empty($abbreviation_legend))
            <div class="legend-bar">
                <strong>Legend:</strong> {{ implode(' · ', $abbreviation_legend) }}
            </div>
        @endif

        <div class="rect-footer">
            <strong>Generated:</strong> {{ $generated_at }} ·
            <strong>Official Faculty Timetable</strong> ·
            Prince Eduhub, Sikar
        </div>
    </div>
</body>
</html>
