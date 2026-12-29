<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <title>PCP OCS Master Sheet - {{ $schedule_date }}</title>
    <style>
        @page { margin: 8mm 8mm; }
        body {
            font-family: DejaVu Sans, Helvetica, Arial, sans-serif;
            font-size: 7.2px;
            color: #010440;
            margin: 0;
            line-height: 1.25;
        }
        .sheet-banner {
            background: #010440;
            color: #ffffff;
            padding: 9px 12px;
            border-radius: 4px;
            margin-bottom: 10px;
        }
        .banner-top {
            width: 100%;
            border-collapse: collapse;
        }
        .banner-top td {
            border: none;
            padding: 0;
            vertical-align: middle;
        }
        .banner-kicker {
            font-size: 7.5px;
            color: #99a637;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 0.8px;
        }
        .banner-title {
            font-size: 13px;
            font-weight: bold;
            color: #ffffff;
            margin: 2px 0 0;
        }
        .pill {
            display: inline-block;
            padding: 2px 6px;
            border-radius: 3px;
            font-size: 7.5px;
            font-weight: bold;
            background: #eef2ff;
            color: #010440;
            border: 0.5px solid #cbd5e1;
            margin-left: 4px;
        }
        .lunch-strip {
            margin: 5px 0 7px;
            padding: 4px 8px;
            background: #fef9c3;
            border: 1px solid #d97706;
            border-radius: 3px;
            text-align: center;
            font-weight: bold;
            font-size: 8px;
            color: #78350f;
            letter-spacing: 0.4px;
        }
        .div-card {
            border: 1px solid #94a3b8;
            border-radius: 4px;
            margin-bottom: 10px;
        }
        .div-header {
            background: #010440;
            color: #ffffff;
            padding: 5px 8px;
            font-size: 9px;
            font-weight: bold;
        }
        .div-body {
            padding: 6px;
        }
        .shift-title {
            font-size: 8px;
            font-weight: bold;
            color: #3b4fbf;
            margin: 3px 0 4px;
            text-transform: uppercase;
        }
        table.matrix {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
            margin-bottom: 6px;
        }
        table.matrix thead {
            display: table-header-group;
        }
        table.matrix tr {
            page-break-inside: avoid;
        }
        table.matrix th, table.matrix td {
            border: 0.7px solid #cbd5e1;
            padding: 3px 4px;
            vertical-align: top;
            word-wrap: break-word;
            overflow-wrap: break-word;
        }
        .th-bldg {
            background: #010440;
            color: #ffffff;
            font-size: 7.5px;
            text-align: left;
        }
        .th-room {
            background: #3b4fbf;
            color: #ffffff;
            font-size: 8px;
            font-weight: bold;
            text-align: left;
        }
        .th-batch {
            background: #f1f5f9;
            color: #010440;
            font-size: 7px;
            font-weight: bold;
            text-align: left;
        }
        .th-class {
            background: #eef3d3;
            color: #3f4611;
            font-size: 7px;
            font-weight: bold;
            text-align: left;
        }
        .td-time {
            background: #f8fafc;
            font-weight: bold;
            font-size: 7.5px;
            color: #010440;
            white-space: nowrap;
        }
        .slot-box {
            border-radius: 2px;
            padding: 2px 3px;
            margin-bottom: 2px;
            border: 0.6px solid #cbd5e1;
        }
        .slot-fac {
            font-weight: bold;
            font-size: 8px;
            color: #010440;
        }
        .slot-sub {
            font-size: 7px;
            color: #1e293b;
        }
        .slot-batch {
            font-size: 6.5px;
            color: #475569;
        }
        .slot-clash {
            background: #ffe4e6 !important;
            border-color: #f43f5e !important;
        }
        .slot-draft {
            background: #fef3c7 !important;
            border-color: #f59e0b !important;
        }
        table.simple {
            width: 100%;
            border-collapse: collapse;
            margin-top: 6px;
        }
        table.simple th {
            background: #010440;
            color: #ffffff;
            font-size: 7.5px;
            padding: 3px 5px;
            border: 0.6px solid #010440;
            text-align: left;
        }
        table.simple td {
            font-size: 7.5px;
            padding: 3px 5px;
            border: 0.6px solid #cbd5e1;
            vertical-align: top;
        }
        .section-title {
            font-size: 9.5px;
            font-weight: bold;
            color: #010440;
            border-bottom: 1.5px solid #3b4fbf;
            padding-bottom: 2px;
            margin: 10px 0 5px;
        }
        .page-break {
            page-break-before: always;
        }
        .footer {
            margin-top: 8px;
            font-size: 7px;
            color: #64748b;
            border-top: 0.6px solid #cbd5e1;
            padding-top: 4px;
        }
    </style>
</head>
<body>
    <div class="sheet-banner">
        <table class="banner-top">
            <tr>
                <td>
                    <div class="banner-kicker">Prince Eduhub · Sikar · Official Offline Class Schedule (OCS)</div>
                    <div class="banner-title">Master OCS Timetable Sheet — {{ $schedule_date }}</div>
                </td>
                <td style="text-align: right;">
                    <span class="pill">Scope: {{ $scope_label }}</span>
                    <span class="pill">{{ $slots_count }} Slots</span>
                    @foreach (($lunch_breaks ?? []) as $lb)
                        <span class="pill" style="background:#fef9c3;border-color:#d97706;color:#78350f;">
                            {{ $lb['label'] }}
                        </span>
                    @endforeach
                </td>
            </tr>
        </table>
    </div>

    @forelse ($pdf_divisions as $divBlock)
        <div class="div-card">
            <div class="div-header">
                {{ $divBlock['division_code'] }} — {{ $divBlock['division_name'] }}
                ({{ $divBlock['campus_code'] ?: 'WING' }} · {{ $divBlock['stream'] }} · {{ $divBlock['slots_count'] }} slots)
                <span style="float:right;color:#fef08a;">{{ $divBlock['lunch_label'] }}</span>
            </div>
            <div class="div-body">
                @foreach ([['key' => 'morning', 'label' => 'Morning / Pre-Lunch Shift', 'shift' => $divBlock['morning']], ['key' => 'evening', 'label' => 'Second / Post-Lunch Shift', 'shift' => $divBlock['evening']]] as $idx => $sWrap)
                    @if ($idx === 1 && !empty($divBlock['lunch_label']))
                        <div class="lunch-strip">{{ $divBlock['lunch_label'] }}</div>
                    @endif
                    @if (!empty($sWrap['shift']))
                        @php($shift = $sWrap['shift'])
                        @php($colChunks = array_chunk($shift['columns'] ?? [], 5))
                        @foreach ($colChunks as $chunkIdx => $colsChunk)
                            <div class="shift-title">
                                {{ $divBlock['division_name'] }} — {{ $sWrap['label'] }}
                                @if (count($colChunks) > 1)
                                    (Part {{ $chunkIdx + 1 }}/{{ count($colChunks) }})
                                @endif
                                ({{ $shift['slots_count'] }} slots)
                            </div>
                            <table class="matrix">
                                <thead>
                                    <tr>
                                        <th class="th-bldg" style="width:14%;">DIV / BLDG</th>
                                        @foreach ($colsChunk as $col)
                                            <th class="th-bldg" style="width:{{ round(86 / max(1, count($colsChunk)), 2) }}%;">{{ $divBlock['division_code'] }} · {{ $col['building_code'] }} ({{ $col['floor_label'] }})</th>
                                        @endforeach
                                    </tr>
                                    <tr>
                                        <th class="th-room">Room No.</th>
                                        @foreach ($colsChunk as $col)
                                            <th class="th-room">
                                                {{ $col['room_no'] }}
                                                @if(!empty($col['break_slots']))
                                                    @foreach ($col['break_slots'] as $bs)
                                                        <div style="margin-top:2px;font-size:6.2px;font-weight:normal;background:#fef3c7;color:#78350f;padding:1px 3px;border-radius:2px;">
                                                            {{ str_replace(' Break', '', $bs['label'] ?? 'Break') }}: {{ $bs['window'] ?? '' }}
                                                        </div>
                                                    @endforeach
                                                @endif
                                            </th>
                                        @endforeach
                                    </tr>
                                    <tr>
                                        <th class="th-batch">Batch</th>
                                        @foreach ($colsChunk as $col)
                                            <th class="th-batch">{{ $col['batch_display'] }}</th>
                                        @endforeach
                                    </tr>
                                    <tr>
                                        <th class="th-class">Time / Class</th>
                                        @foreach ($colsChunk as $col)
                                            <th class="th-class">{{ $col['short_class_label'] }}</th>
                                        @endforeach
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($shift['time_rows'] as $timeKey)
                                        <tr>
                                            <td class="td-time" style="white-space:normal;font-size:6.6px;">{!! str_replace('-', '-<br />', e($timeKey)) !!}</td>
                                            @foreach ($colsChunk as $col)
                                                @php($items = $shift['cells'][$timeKey.'::'.$col['col_key']] ?? [])
                                                <td>
                                                    @foreach ($items as $cell)
                                                        @php($isClash = !empty($cell['has_fac_clash']) || !empty($cell['has_room_clash']) || !empty($cell['has_batch_clash']))
                                                        @php($isDraft = !empty($cell['has_unpublished_changes']) || ($cell['status'] ?? '') === 'DRAFT')
                                                        <div class="slot-box {{ $isClash ? 'slot-clash' : ($isDraft ? 'slot-draft' : '') }}"
                                                             @if(!$isClash && !$isDraft && !empty($cell['task_color'])) style="background: {{ $cell['task_color'] }};" @endif>
                                                            <div class="slot-fac">
                                                                {{ $cell['faculty_code'] ?: 'UNASSIGNED' }}
                                                                @if($isClash) [CLASH] @elseif($isDraft) [DRAFT] @endif
                                                            </div>
                                                            <div class="slot-sub">{{ $cell['subject'] ?: ($cell['task_label'] ?? 'Class') }}</div>
                                                            @if(!empty($cell['batch_display']))
                                                                <div class="slot-batch">{{ $cell['batch_display'] }}</div>
                                                            @endif
                                                        </div>
                                                    @endforeach
                                                </td>
                                            @endforeach
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        @endforeach
                    @endif
                @endforeach
            </div>
        </div>
    @empty
        <div style="padding:16px;border:1px solid #cbd5e1;text-align:center;">
            No OCS division slots found matching the selected filters on {{ $schedule_date }}.
        </div>
    @endforelse

    @if (!empty($buildings_floor_view))
        <div class="section-title">Buildings &amp; Floor Incharge Coverage ({{ $schedule_date }})</div>
        <table class="simple">
            <thead>
                <tr>
                    <th>Building / Wing</th>
                    <th>Floor &amp; Floor Incharges</th>
                    <th>Room</th>
                    <th>Morning Status</th>
                    <th>Post-Lunch / Evening Status</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($buildings_floor_view as $bld)
                    @foreach ($bld['floors'] as $fl)
                        @foreach ($fl['rooms'] as $rIdx => $rm)
                            <tr>
                                <td>{{ $bld['campus_code'] }} · <strong>{{ $bld['building_code'] }}</strong></td>
                                <td>
                                    <strong>{{ $fl['floor_label'] }}</strong>
                                    @if(!empty($fl['floor_incharges']))
                                        — {{ collect($fl['floor_incharges'])->pluck('name')->implode(', ') }}
                                    @endif
                                </td>
                                <td><strong>{{ $rm['room_no'] }}</strong> ({{ $rm['room_type'] }})</td>
                                <td>{{ $rm['morning_status'] }} {{ $rm['morning_faculty'] ? '· '.$rm['morning_faculty'] : '' }} {{ $rm['morning_batch'] ? '('.$rm['morning_batch'].')' : '' }}</td>
                                <td>{{ $rm['evening_status'] }} {{ $rm['evening_faculty'] ? '· '.$rm['evening_faculty'] : '' }} {{ $rm['evening_batch'] ? '('.$rm['evening_batch'].')' : '' }}</td>
                            </tr>
                        @endforeach
                    @endforeach
                @endforeach
            </tbody>
        </table>
    @endif

    @if (!empty($auxiliary_and_ssm_duties))
        <div class="section-title">Auxiliary &amp; Non-Grid Duties (DPR Only)</div>
        <table class="simple">
            <thead>
                <tr>
                    <th>Time</th>
                    <th>Campus / Room / Floor</th>
                    <th>Faculty</th>
                    <th>Task Type</th>
                    <th>Duty / Batch / Subject</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($auxiliary_and_ssm_duties as $aux)
                    <tr>
                        <td style="white-space:nowrap;">{{ $aux['start_time'] }}–{{ $aux['end_time'] }}</td>
                        <td>{{ $aux['campus_code'] }} {{ $aux['building_code'] ? '· '.$aux['building_code'] : '' }} {{ $aux['room_no'] ? '· '.$aux['room_no'] : '' }}</td>
                        <td><strong>{{ $aux['faculty_code'] }}</strong> — {{ $aux['faculty_name'] }}</td>
                        <td>{{ $aux['task_label'] }}</td>
                        <td>{{ collect([$aux['batch_display'] ?? null, $aux['subject'] ?? null])->filter()->implode(' · ') ?: '—' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <div class="footer">
        Generated at {{ $generated_at }} · PCP Academic Operations · Wing Lunch Windows &amp; Cross-Wing Synchronized Matrix
    </div>
</body>
</html>
