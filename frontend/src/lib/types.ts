export type UserRole =
  | "ADMIN_HEAD"
  | "ACADEMIC_HEAD"
  | "SCHEDULER"
  | "QA_MANAGER"
  | "BUILDING_INCHARGE"
  | "FLOOR_INCHARGE"
  | "TEACHER"
  | "CA_ACCOUNTS"
  | "PLATFORM_OWNER";

export interface AssignedBuildingSummary {
  id: number;
  code: string;
  name: string;
  campus_id?: number;
  campus_code?: string | null;
  campus_name?: string | null;
}

export type TaskType = string;

export interface Campus {
  id: number;
  code: string;
  name: string;
  short_name: string;
  academic_head_user_id?: number | null;
  academic_head_name?: string | null;
  academic_head_phone?: string | null;
  wing_address?: string | null;
  wing_contact_email?: string | null;
  wing_website?: string | null;
  effective_lunch_window_start?: string;
  effective_lunch_window_end?: string;
  effective_mid_break_max_minutes?: number;
  effective_lunch_break_late_alert_minutes?: number;
  default_period_minutes?: number | null;
  effective_default_period_minutes?: number;
  is_wing_override?: boolean;
}

export interface Building {
  id: number;
  campus_id: number;
  code: string;
  name: string;
  stream: string;
  total_floors?: number | null;
  floor_labels?: string[] | null;
  floor_options?: string[];
}

export interface RoomTypeItem {
  id: number;
  code: string;
  name: string;
  description?: string | null;
  is_exclusive: boolean;
  is_system: boolean;
  is_active: boolean;
  sort_order: number;
  rooms_count?: number;
}

export interface TaskTypeItem {
  id: number;
  code: string;
  name: string;
  description?: string | null;
  scope: "ALL" | "OCS" | "DPR" | string;
  color?: string | null;
  counts_toward_duty_hours: boolean;
  occupies_room: boolean;
  is_batch_conflict_eligible: boolean;
  priority_rank: number;
  is_system?: boolean;
  is_active?: boolean;
  sort_order: number;
  slots_count?: number;
  dpr_tasks_count?: number;
  usage_count?: number;
}

export interface Room {
  id: number;
  campus_id: number;
  building_id: number;
  room_no: string;
  room_type: string;
  floor_number?: number | null;
  floor_label?: string | null;
  building?: Building;
}

export interface OcsDivision {
  id: number;
  campus_id: number;
  code: string;
  name: string;
  stream: string;
  is_active?: boolean;
  campus?: Campus;
}

export interface Batch {
  id: number;
  campus_id: number;
  campus_code?: string | null;
  campus_name?: string | null;
  ocs_division_id: number | null;
  ocs_division_code?: string | null;
  ocs_division_name?: string | null;
  code: string;
  name: string;
  short_class_label: string;
  coordinator_name?: string | null;
  coordinator_phone?: string | null;
  is_active?: boolean;
  slots_count?: number;
  campus?: Campus;
  ocs_division?: OcsDivision | null;
}

export interface FacultySummary {
  id: number;
  emp_code: string | null;
  faculty_code: string;
  name: string;
  subject: string | null;
  home_campus_id: number | null;
  home_campus_code: string | null;
  designation: string;
  min_daily_duty_minutes: number;
  monitoring_enabled: boolean;
  include_in_low_duty_audit: boolean;
  is_hod_excluded: boolean;
  is_active?: boolean;
  is_birthday_today?: boolean;
  is_birthday_on_date?: boolean;
  birth_day_label?: string | null;
  visibility_mode?: "GLOBAL" | "WING_SCOPED" | string;
  visible_campus_ids?: number[];
  campuses?: Array<{
    campus_id: number;
    campus_code: string | null;
    division: string;
    is_primary: boolean;
  }>;
}

export interface AssignedRoomSummary {
  id: number;
  campus_id?: number;
  campus_code?: string | null;
  building_id: number;
  building_code?: string | null;
  building_name?: string | null;
  room_no: string;
  room_type: string;
  floor_number?: number | null;
  floor_label?: string | null;
}

export interface AuthUser {
  id: number;
  name: string;
  email: string;
  phone: string | null;
  avatar_url?: string | null;
  is_birthday_today?: boolean;
  birth_day_label?: string | null;
  role: UserRole;
  role_label: string;
  is_super_admin?: boolean;
  must_change_password?: boolean;
  two_factor_otp_enabled?: boolean;
  wing_restricted_campus_id?: number | null;
  wing_restricted_campus_ids?: number[] | null;
  permissions?: string[];
  campus: Campus | null;
  assigned_building?: { id: number; code: string; name: string } | null;
  assigned_buildings?: AssignedBuildingSummary[];
  assigned_building_ids?: number[];
  assigned_floor?: string | null;
  assigned_floors?: string[];
  assigned_rooms?: AssignedRoomSummary[];
  assigned_room_ids?: number[];
  visibility_mode?: "GLOBAL" | "WING_SCOPED" | string;
  visible_campus_ids?: number[];
  covering_campus_ids?: number[];
  faculty: {
    id: number;
    emp_code: string | null;
    faculty_code: string;
    name: string;
    subject: string | null;
    home_campus_code: string | null;
  } | null;
}

export interface NotificationChangeItem {
  field: string;
  old: string;
  new: string;
}

export interface NotificationPayloadMeta {
  schedule_date?: string;
  event_label?: string;
  reason?: string;
  actor_id?: number | null;
  actor_name?: string;
  actor_role?: string;
  faculty_code?: string | null;
  changes?: NotificationChangeItem[];
  url?: string;
  stage?: string;
  task_count?: number;
  total_minutes?: number;
}

export interface NotificationLogItem {
  id: number;
  channel: "WEB_PUSH" | "WHATSAPP";
  event_type: string;
  schedule_date?: string | null;
  recipient: string;
  title: string;
  body: string;
  status: string;
  error_message?: string | null;
  sent_at: string;
  payload?: NotificationPayloadMeta | null;
  faculty?: { id: number; faculty_code: string; name?: string } | null;
  user?: { id: number; name: string; email?: string } | null;
}

export interface FirebasePublicConfig {
  sender_id: string;
  vapid_public_key: string;
  api_key: string | null;
  auth_domain: string | null;
  project_id: string | null;
  storage_bucket?: string | null;
  app_id: string | null;
  measurement_id?: string | null;
  app_check_site_key?: string | null;
  app_check_provider?: "recaptcha_v3" | "enterprise" | string;
}

export interface SupportCaptchaPublicConfig {
  enabled: boolean;
  required?: boolean;
  auth_enabled?: boolean;
  provider: "turnstile" | "recaptcha" | "recaptcha_enterprise" | "";
  site_key: string;
  action?: string;
}

export interface ClientConfigResponse {
  firebase: FirebasePublicConfig;
  web_push_vapid_public_key?: string | null;
  phone_auth_ready: boolean;
  fcm_v1_ready: boolean;
  web_push_ready?: boolean;
  email_otp_ready: boolean;
  support_captcha?: SupportCaptchaPublicConfig;
}

export interface WingTimeSlotItem {
  id: number;
  campus_id: number;
  label: string | null;
  start_time: string;
  end_time: string;
  time_key: string;
  duration_minutes?: number;
  sort_order: number;
  is_active: boolean;
  effective_from?: string | null;
  effective_to?: string | null;
  replaced_by_id?: number | null;
}

export interface WingSlotReplacementItem {
  id: number;
  campus_id: number;
  old_wing_time_slot_id: number | null;
  new_wing_time_slot_id: number | null;
  old_start_time: string;
  old_end_time: string;
  new_start_time: string;
  new_end_time: string;
  effective_from: string;
  affected_ocs_slots_count: number;
  affected_dpr_tasks_count: number;
  reason: string | null;
  created_by_name?: string | null;
  created_at?: string | null;
}

export interface BootstrapDspPlanRef {
  id: number;
  campus_id: number;
  owner_faculty_id: number | null;
  batch_id: number | null;
  batch_display: string;
  subject: string;
  title: string;
  total_lectures: number;
}

export interface BootstrapData {
  campuses: Campus[];
  shareable_campuses?: Array<{
    id: number;
    code: string;
    name: string;
    short_name: string | null;
  }>;
  buildings: Building[];
  rooms: Room[];
  ocs_divisions: OcsDivision[];
  batches: Batch[];
  faculty: FacultySummary[];
  active_dsp_plans?: BootstrapDspPlanRef[];
  wing_time_slots?: WingTimeSlotItem[];
  room_types?: RoomTypeItem[];
  task_types?: TaskTypeItem[];
  default_period_minutes?: number;
  available_dates: string[];
}

export interface ClashDetails {
  has_clash?: boolean;
  faculty_clashes?: Array<{
    conflicting_task_id?: number | null;
    ocs_slot_id?: number | null;
    with_task_id?: number | null;
    with_kind?: string | null;
    faculty_code?: string | null;
    faculty_name?: string | null;
    campus_code: string | null;
    room_no?: string | null;
    task_type: string;
    batch_display?: string | null;
    start_time?: string;
    end_time?: string;
    time?: string;
    overlap_minutes: number;
    cross_campus: boolean;
    via_substitute?: boolean;
  }>;
  room_clashes?: Array<{
    conflicting_task_id?: number | null;
    ocs_slot_id?: number | null;
    with_task_id?: number | null;
    with_kind?: string | null;
    faculty_code?: string | null;
    faculty_name?: string | null;
    with_faculty?: string | null;
    campus_code?: string | null;
    room_no?: string | null;
    batch_display?: string | null;
    start_time?: string;
    end_time?: string;
    time?: string;
    overlap_minutes: number;
  }>;
  batch_clashes?: Array<{
    conflicting_task_id?: number | null;
    ocs_slot_id?: number | null;
    with_task_id?: number | null;
    with_kind?: string | null;
    batch_display?: string | null;
    faculty_code?: string | null;
    faculty_name?: string | null;
    with_faculty?: string | null;
    campus_code?: string | null;
    room_no?: string | null;
    start_time?: string;
    end_time?: string;
    time?: string;
    overlap_minutes: number;
  }>;
  room_break_warnings?: Array<RoomBreakSlotItem & { overlap_minutes?: number }>;
  on_leave?: boolean;
  leave_details?: {
    leave_id: number;
    leave_date: string;
    leave_type: string;
    leave_scope: string;
    reason?: string | null;
  } | null;
}

export interface RoomBreakSlotItem {
  id: number;
  campus_id?: number;
  campus_code?: string | null;
  building_id?: number;
  building_code?: string | null;
  room_id: number;
  room_no?: string | null;
  floor_label?: string | null;
  schedule_date?: string | null;
  scope: "RECURRING" | "DATE" | "DATE_SLOT" | string;
  break_kind: "LUNCH_BREAK" | "CLASS_BREAK" | "SHORT_BREAK" | "ROOM_BREAK" | string;
  label: string;
  start_time: string;
  end_time: string;
  window: string;
  duration_minutes: number;
  is_active?: boolean;
}

export interface OcsSlotItem {
  id: number;
  dpr_task_id?: number | null;
  has_mid_lecture_shift?: boolean;
  shift_segments?: ShiftSegmentItem[];
  ocs_division_id: number | null;
  ocs_division_code?: string | null;
  ocs_division_name?: string | null;
  schedule_date: string;
  campus_id: number;
  campus_code: string | null;
  building_id: number;
  building_code: string | null;
  room_id: number | null;
  room_no: string | null;
  floor_number?: number;
  floor_label?: string | null;
  batch_id: number | null;
  batch_display: string | null;
  short_class_label: string | null;
  faculty_id: number | null;
  faculty_code: string | null;
  faculty_name: string | null;
  substitute_faculty_id?: number | null;
  substitute_faculty_code?: string | null;
  substitute_faculty_name?: string | null;
  emp_code: string | null;
  subject: string | null;
  topic_name?: string | null;
  planned_dsp_lecture_id?: number | null;
  task_type: TaskType;
  is_self_study?: boolean;
  task_label?: string;
  task_color?: string | null;
  last_published_changed_at?: string | null;
  last_published_changed_at_ist?: string | null;
  execution_campus_id: number | null;
  execution_campus_code: string | null;
  start_time: string;
  end_time: string;
  time_key: string;
  duration_minutes: number;
  status: string;
  has_unpublished_changes?: boolean;
  last_change_note?: string | null;
  has_fac_clash: boolean;
  has_room_clash: boolean;
  has_batch_clash?: boolean;
  clash_details: ClashDetails | null;
  has_started?: boolean;
  has_historical_records?: boolean;
  faculty_on_leave?: boolean;
  leave_type?: string | null;
  leave_scope?: string | null;
  coverage_status?: "ON_SCHEDULE" | "NEEDS_SUBSTITUTE" | "COVERED" | string;
}

export interface WeeklySlotFrequency {
  days_count: number;
  weekdays_iso: number[];
  day_labels: string[];
  short_label: string;
  day_numbers_label?: string;
  badge_label: string;
  dates: string[];
  week_start: string;
  week_end: string;
}

export interface ShiftSegmentItem {
  id: number | null;
  segment_order: number;
  start_time: string;
  end_time: string;
  duration_minutes: number;
  assigned_faculty_id: number | null;
  assigned_faculty_code: string | null;
  assigned_faculty_name: string | null;
  original_faculty_id: number | null;
  segment_kind: string;
  outgoing_disposition: string | null;
  target_dpr_task_id: number | null;
  source_dpr_task_id: number | null;
  handover_note: string | null;
  dsp_subject_mismatch?: boolean;
}

export interface DprTaskItem {
  id: number;
  ocs_slot_id?: number | null;
  ocs_division_id?: number | null;
  campus_id?: number | null;
  credit_campus_id?: number | null;
  building_id?: number | null;
  room_id?: number | null;
  batch_id?: number | null;
  campus_code: string | null;
  credit_campus_code: string | null;
  building_code: string | null;
  room_no: string | null;
  batch_display: string | null;
  short_class_label: string | null;
  subject: string | null;
  topic_name?: string | null;
  planned_dsp_lecture_id?: number | null;
  faculty_id?: number | null;
  faculty_code?: string | null;
  faculty_name?: string | null;
  substitute_faculty_id?: number | null;
  substitute_faculty_code?: string | null;
  substitute_faculty_name?: string | null;
  faculty_on_leave?: boolean;
  leave_type?: string | null;
  leave_scope?: string | null;
  coverage_status?: "ON_SCHEDULE" | "NEEDS_SUBSTITUTE" | "COVERED" | string;
  is_substitute_duty?: boolean;
  covering_for_code?: string | null;
  covering_for_name?: string | null;
  is_self_study?: boolean;
  task_type: TaskType;
  task_label?: string;
  task_color?: string | null;
  start_time: string;
  end_time: string;
  duration_minutes: number;
  day_code_1_7?: string | null;
  weekly_frequency?: WeeklySlotFrequency | null;
  day_rule?: string;
  status: string;
  source?: string;
  has_fac_clash: boolean;
  has_room_clash: boolean;
  has_batch_clash?: boolean;
  clash_details: ClashDetails | null;
  has_started?: boolean;
  has_historical_records?: boolean;
  admin_change_note?: string | null;
  has_mid_lecture_shift?: boolean;
  shift_segments?: ShiftSegmentItem[];
  dsp_sessions?: DprTaskDspSession[];
  dsp_target?: {
    plan_id: number;
    plan_title: string;
    lecture_id?: number;
    is_explicitly_planned?: boolean;
    owner_faculty_code: string | null;
    owner_faculty_name: string | null;
    total_lectures: number;
    completed_lectures: number;
    default_minutes_per_lecture: number;
    week_no: number;
    lecture_no: number;
    lecture_name: string | null;
    status: string;
    completion_pct: number;
    planned_sessions: number;
    planned_minutes: number;
    actual_minutes_spent: number;
  } | null;
  can_raise_resolution?: boolean;
  resolution_block_reason?: string | null;
  monitoring_log?: {
    id: number;
    status: string;
    hui_activity: string;
    actual_in_time: string | null;
    actual_out_time: string | null;
    substitute_faculty_code?: string | null;
    credit_minutes: number;
    remark: string | null;
    is_locked: boolean;
    lock_at: string | null;
  } | null;
  eod_teaching_log?: {
    id: number;
    eod_status?: EodStatus;
    topic_name: string | null;
    lecture_no: string | null;
    dsp_plan_id?: number | null;
    dsp_target_lecture_no?: number | null;
    dsp_completed_lecture_no?: number | null;
    dsp_progress_status?: string | null;
    test_name?: string | null;
    remarks: string | null;
    is_auto_accepted: boolean;
    is_late_submission?: boolean;
    late_by_minutes?: number;
    submitted_at: string;
  } | null;
  eod_dsp_selection?: {
    dsp_lecture_ids: number[];
    session_outcome: "COMPLETED" | "PARTIAL" | "CONTINUED" | "NOT_TAKEN" | "CANCELLED" | string;
    actual_minutes: number;
    progress_pct_delta: number;
    remaining_subtopic?: string | null;
    covered_topic_paths?: string[];
    topic_progress?: Record<string, number>;
    delay_reason_code?: string | null;
  } | null;
  dsp_progress?: DspProgressMeta | null;
  objections?: TeacherResolutionItem[];
}

export interface LunchBreakTracking {
  mode: "SLOT" | "WING_POLICY" | "DISABLED" | string;
  enabled: boolean;
  scheduled_start: string | null;
  scheduled_end: string | null;
  scheduled_window: string;
  scheduled_minutes: number;
  actual_start: string | null;
  actual_end: string | null;
  actual_received_minutes: number | null;
  shortfall_minutes: number;
  overrun_minutes: number;
  is_estimated: boolean;
  status: "SCHEDULED" | "RECEIVED_FULL" | "SHORT_LUNCH" | "OVERRUN" | "MISSED" | "DISABLED" | string;
}

export interface DspProgressMeta {
  dsp_plan_id: number;
  title: string;
  batch_display: string;
  subject: string;
  owner_faculty_id?: number | null;
  owner_faculty_code?: string | null;
  owner_faculty_name?: string | null;
  default_minutes_per_lecture?: number;
  total_lectures: number;
  target_lecture_id?: number | null;
  target_lecture_no: number;
  target_topic?: string | null;
  target_subtopic?: string | null;
  completed_lecture_no: number;
  completed_lectures_count?: number;
  all_lectures_completed?: boolean;
  dpr_status?: string;
  dpr_actual_minutes?: number;
  dpr_time_source?: "FLOOR_DPR_CLOCK" | "FLOOR_DPR_CREDIT" | "SLOT_DURATION" | "NOT_TAKEN" | string;
  lag_lectures: number;
  ahead_lectures: number;
  leaves_shifted_days: number;
  revised_end_date: string;
  adherence_status: "COMPLETED" | "ON_TRACK" | "SLIGHT_LAG" | "BEHIND" | string;
  selectable_lectures?: DspSelectableLecture[];
  delay_reasons?: Record<string, string>;
}

export interface PenaltyEntryItem {
  id: number;
  faculty_id: number;
  faculty_code?: string | null;
  faculty_name?: string | null;
  campus_code?: string | null;
  entry_date: string;
  billing_month: string;
  rule_code: string;
  rule_name: string;
  points: number;
  quantity: number;
  total_points: number;
  source: "AUTO_LATE" | "MANUAL_AH" | "SCHEDULER_DPR" | "NOTICE_LINKED" | string;
  status: "PENDING_APPROVAL" | "ACTIVE" | "REJECTED" | "WAIVED" | string;
  reason?: string | null;
  waived_reason?: string | null;
  teacher_notice_id?: number | null;
  notice_reference_no?: string | null;
  notice_reply_status?: string | null;
  recorded_by_name?: string | null;
  approved_by_name?: string | null;
  approved_at?: string | null;
  approval_note?: string | null;
  waived_by_name?: string | null;
  waive_locked?: boolean;
  waive_lock_reason?: string | null;
}

export interface PenaltySummary {
  billing_month: string;
  cl_deduction_enabled?: boolean;
  points_per_half_cl: number;
  penalty_cl_step?: number;
  carry_forward_enabled?: boolean;
  cycle_day: number;
  ca_dispatch_day?: number;
  opening_carry_forward_points: number;
  month_fault_points: number;
  gross_points: number;
  projected_cl_deduction: number;
  projected_carry_forward_points: number;
  monthly_ledger?: {
    id: number;
    ca_status: "DRAFT" | "SENT_TO_CA" | "APPROVED" | "RETURNED";
    sent_to_ca_at: string | null;
    ca_reviewed_at: string | null;
    ca_reviewed_by_name: string | null;
    ca_remarks: string | null;
    notice_sent_at: string | null;
  } | null;
  entries: PenaltyEntryItem[];
}

export type EodStatus = "COMPLETED" | "IN_PROCESS" | "PENDING" | "NOT_COMPLETED";

export interface EodWindowMeta {
  schedule_date: string;
  is_same_day: boolean;
  is_future_day?: boolean;
  is_late_window?: boolean;
  late_by_minutes?: number;
  can_edit_eod: boolean;
  is_locked: boolean;
  eod_deadline: string;
  eod_deadline_label: string;
  deadline_mode?: "FIXED_CUTOFF" | "AFTER_LAST_CLASS" | string;
  grace_after_last_class_minutes?: number;
  last_class_end_time?: string | null;
  cutoff_time?: string;
  server_now?: string;
}

export interface TeacherDailyEodReport {
  id: number;
  faculty_id: number;
  schedule_date: string;
  remarks_by_faculty: string | null;
  faculty_signature: string | null;
  is_auto_accepted: boolean;
  is_late_submission?: boolean;
  late_by_minutes?: number;
  submitted_at: string;
  last_edited_at: string | null;
}

export interface ResolutionWindowMeta {
  schedule_date: string;
  day_name: string;
  week_start: string;
  week_end: string;
  week_label: string;
  resolution_deadline: string;
  resolution_deadline_label: string;
  is_finalized: boolean;
  can_submit_resolution: boolean;
}

export interface TeacherResolutionItem {
  id: number;
  monitoring_log_id: number | null;
  dpr_task_id: number | null;
  faculty_id: number;
  faculty_code?: string | null;
  faculty_name?: string | null;
  home_campus?: string | null;
  task_date: string;
  week_start_date: string;
  week_label: string;
  is_finalized: boolean;
  resolution_type: string;
  reason_text: string;
  requested_status: string | null;
  requested_in_time: string | null;
  requested_out_time: string | null;
  status: "PENDING_AH" | "CCTV_VERIFIED_APPROVED" | "CCTV_VERIFIED_REJECTED" | "AUTO_ACCEPTED";
  adjusted_status: string | null;
  adjusted_in_time: string | null;
  adjusted_out_time: string | null;
  adjusted_credit_minutes: number | null;
  ah_resolution_note: string | null;
  reviewer_name: string | null;
  resolved_at: string | null;
  created_at: string | null;
  task_summary?: {
    time: string;
    campus_code: string | null;
    room_no: string | null;
    batch_display: string | null;
    task_type: string;
  } | null;
  current_log?: {
    status: string;
    actual_in_time: string | null;
    actual_out_time: string | null;
    credit_minutes: number;
  } | null;
}

export interface NoticeStructuredTable {
  columns: string[];
  rows: string[][];
}

export interface SelectablePenaltyRuleItem {
  id: number;
  code: string;
  name: string;
  category: string;
  default_points: number;
  is_automated?: boolean;
  is_active?: boolean;
  description?: string | null;
}

export type NoticeTargetRole =
  | "TEACHER"
  | "FLOOR_INCHARGE"
  | "BUILDING_INCHARGE"
  | "SCHEDULER"
  | "QA_MANAGER";

export interface StaffNoticeRecipient {
  id: number;
  name: string;
  role: Exclude<NoticeTargetRole, "TEACHER">;
  role_label: string;
  campus_id: number | null;
  campus_code: string | null;
  campus_name: string | null;
  building_id: number | null;
  building_code: string | null;
  building_name: string | null;
  building_codes?: string[];
  assigned_floor: string | null;
  phone: string | null;
  email: string | null;
}

export interface StaffNoticeItem {
  id: number;
  notice_scope: "STAFF";
  recipient_user_id: number;
  recipient_role: Exclude<NoticeTargetRole, "TEACHER">;
  recipient_role_label: string;
  campus_id: number | null;
  building_id: number | null;
  template_id?: number | null;
  notice_date: string;
  week_start_date: string;
  reference_no?: string | null;
  category: string;
  custom_type_label?: string | null;
  severity: "INFO" | "WARNING" | "URGENT";
  title: string;
  salutation?: string | null;
  message: string;
  body_html?: string | null;
  structured_table_json?: NoticeStructuredTable | null;
  action_required?: string | null;
  reply_due_date?: string | null;
  cc_line?: string | null;
  signatory_line?: string | null;
  signatory_designation?: string | null;
  contact_line?: string | null;
  ah_contact_name?: string | null;
  ah_contact_phone?: string | null;
  email_status: string;
  push_status: string;
  acknowledged_at: string | null;
  reply_status?: string;
  recipient_reply_text?: string | null;
  recipient_replied_at?: string | null;
  ah_review_note?: string | null;
  ah_reviewed_at?: string | null;
  ah_reviewer_name?: string | null;
  effective_reply_deadline?: string | null;
  effective_reply_deadline_slash?: string | null;
  is_reply_window_open?: boolean;
  is_deadline_expired?: boolean;
  final_validity_status?: string;
  final_validity_label?: string;
  issuer_name?: string;
  created_at?: string | null;
  campus?: {
    id: number;
    code: string;
    name: string;
    wing_address?: string | null;
  } | null;
  building?: {
    id: number;
    code: string;
    name: string;
  } | null;
  recipient?: {
    id: number;
    name: string;
    role: string;
    role_label: string;
    assigned_floor?: string | null;
    phone?: string | null;
    email?: string | null;
  } | null;
  template?: {
    id: number;
    name: string;
    slug: string | null;
    target_role?: NoticeTargetRole;
  } | null;
}

export interface StaffPenaltyRuleItem {
  id: number;
  code: string;
  name: string;
  target_role: "FLOOR_INCHARGE" | "BUILDING_INCHARGE" | "SCHEDULER" | "QA_MANAGER" | "ALL" | string;
  default_points: number;
  description: string | null;
  is_active: boolean;
  sort_order?: number;
}

export interface StaffPenaltyEntryItem {
  id: number;
  recipient_user_id: number;
  recipient_name?: string | null;
  recipient_role: string;
  recipient_role_label?: string | null;
  campus_code?: string | null;
  building_code?: string | null;
  entry_date: string;
  billing_month: string;
  rule_code: string;
  rule_name: string;
  points: number;
  quantity: number;
  total_points: number;
  source: string;
  status: string;
  reason?: string | null;
  waived_reason?: string | null;
  notice_reference_no?: string | null;
  recorded_by_name?: string | null;
  waived_by_name?: string | null;
}

export interface StaffPenaltyMonthlyLedgerItem {
  id: number;
  recipient_user_id: number;
  recipient_name?: string | null;
  recipient_role: string;
  recipient_role_label?: string | null;
  campus_code?: string | null;
  billing_month: string;
  opening_carry_forward_points: number;
  month_fault_points: number;
  gross_points: number;
  points_per_half_cl: number;
  half_cl_units: number;
  cl_deducted: number;
  closing_carry_forward_points: number;
  ca_status: string;
}

export interface StaffPenaltySummary {
  recipient_user_id?: number;
  billing_month: string;
  staff_cl_deduction_enabled: boolean;
  points_per_half_cl: number;
  penalty_cl_step: number;
  carry_forward_enabled: boolean;
  cycle_day: number;
  opening_carry_forward_points: number;
  month_fault_points: number;
  gross_points: number;
  projected_cl_deduction: number;
  projected_carry_forward_points: number;
  entries: StaffPenaltyEntryItem[];
}

export interface NoticeTemplateItem {
  id: number;
  campus_id: number | null;
  target_role?: NoticeTargetRole;
  slug: string | null;
  name: string;
  category: string;
  custom_type_label: string | null;
  severity: "INFO" | "WARNING" | "URGENT";
  penalty_rule_id?: number | null;
  apply_fault_points?: boolean;
  default_fault_quantity?: number;
  reference_prefix: string | null;
  default_subject: string;
  default_salutation: string | null;
  body_html: string;
  structured_table_json: NoticeStructuredTable | null;
  default_action_note: string | null;
  default_cc: string | null;
  default_signatory: string | null;
  default_designation: string | null;
  default_contact_line: string | null;
  is_system: boolean;
  is_active: boolean;
  campus?: { id: number; code: string; name: string } | null;
  penalty_rule?: SelectablePenaltyRuleItem | null;
}

export interface TeacherNoticeItem {
  id: number;
  faculty_id: number;
  template_id?: number | null;
  penalty_rule_id?: number | null;
  fault_rule_code?: string | null;
  fault_rule_name?: string | null;
  fault_points_per_unit?: number;
  fault_quantity?: number;
  fault_total_points?: number;
  linked_fault_entry_id?: number | null;
  linked_fault_status?: string | null;
  notice_date: string;
  week_start_date: string;
  reference_no?: string | null;
  category: string;
  custom_type_label?: string | null;
  severity: "INFO" | "WARNING" | "URGENT";
  title: string;
  salutation?: string | null;
  message: string;
  body_html?: string | null;
  structured_table_json?: NoticeStructuredTable | null;
  action_required?: string | null;
  reply_due_date?: string | null;
  cc_line?: string | null;
  signatory_line?: string | null;
  signatory_designation?: string | null;
  contact_line?: string | null;
  ah_contact_name?: string | null;
  ah_contact_phone?: string | null;
  campus_id?: number | null;
  email_status: string;
  push_status: string;
  include_daily_report_pdf?: boolean;
  acknowledged_at: string | null;
  reply_status?: "NONE" | "ACKNOWLEDGED" | "OBJECTION_PENDING" | "NOTICE_APPROVED" | "NOTICE_REJECTED" | "OBJECTION_APPROVED" | "OBJECTION_REJECTED" | string;
  teacher_reply_text?: string | null;
  teacher_replied_at?: string | null;
  ah_review_note?: string | null;
  ah_reviewed_at?: string | null;
  ah_reviewer_name?: string | null;
  effective_reply_deadline?: string | null;
  effective_reply_deadline_slash?: string | null;
  is_reply_window_open?: boolean;
  is_deadline_expired?: boolean;
  final_validity_status?: string;
  final_validity_label?: string;
  issuer_name?: string;
  related_objection_id?: number | null;
  created_at?: string | null;
  campus?: {
    id: number;
    code: string;
    name: string;
    wing_address?: string | null;
  } | null;
  faculty?: {
    id: number;
    faculty_code: string;
    name: string;
    department?: string | null;
    subject?: string | null;
    home_campus?: { id: number; code: string; name: string } | null;
  } | null;
  issuer?: { id: number; name: string } | null;
}

export interface TeacherHistoryDay {
  date: string;
  day_name: string;
  week_start: string;
  week_label: string;
  resolution_deadline_label: string;
  is_finalized: boolean;
  tasks_count: number;
  held_count: number;
  eod_done_count: number;
  scheduled_hours: number;
  credited_hours: number;
  objections_count: number;
  notices_count: number;
}

export interface TeacherHistoryWeek {
  week_start: string;
  week_end: string;
  week_label: string;
  resolution_deadline_label: string;
  is_finalized: boolean;
  days_count: number;
  tasks_count: number;
  held_count: number;
  scheduled_hours: number;
  credited_hours: number;
  objections_count: number;
  notices_count: number;
}

export interface AssignedCampusInfo {
  campus_id: number;
  campus_code: string | null;
  campus_name: string | null;
  division: string;
  is_primary: boolean;
  shift_opening: string | null;
  shift_closing: string | null;
}

export interface ProfileStats {
  total_scheduled_tasks: number;
  eod_submitted_count: number;
  open_resolutions_count: number;
  notices_count: number;
  question_papers_total?: number;
  question_papers_pending?: number;
  question_papers_overdue?: number;
  question_papers_awaiting_qa?: number;
  question_papers_changes_requested?: number;
  question_papers_finalized?: number;
  qa_total_managed?: number;
  qa_pending_review_count?: number;
  qa_changes_requested_count?: number;
  qa_approved_final_count?: number;
  qa_overdue_count?: number;
}

export interface FullProfile {
  profile_key: string;
  kind: "user" | "faculty";
  target_id: number;
  user_id: number | null;
  faculty_id: number | null;
  name: string;
  role: UserRole;
  role_label: string;
  employee_code: string | null;
  emp_code: string | null;
  faculty_code: string | null;
  email: string | null;
  phone: string | null;
  avatar_url?: string | null;
  subject: string | null;
  department: string | null;
  designation: string | null;
  qualification: string | null;
  experience_years: number | null;
  date_of_birth: string | null;
  joining_date: string | null;
  gender: string | null;
  blood_group: string | null;
  emergency_contact_name: string | null;
  emergency_contact_phone: string | null;
  address: string | null;
  city: string | null;
  bio_notes: string | null;
  home_campus: { id: number; code: string; name: string } | null;
  assigned_building?: { id: number; code: string; name: string } | null;
  assigned_buildings?: AssignedBuildingSummary[];
  assigned_building_ids?: number[];
  assigned_floor?: string | null;
  assigned_floors?: string[];
  assigned_room_ids?: number[];
  assigned_rooms?: AssignedRoomSummary[];
  visibility_mode?: "GLOBAL" | "WING_SCOPED" | string;
  visible_campus_ids?: number[];
  assigned_campuses: AssignedCampusInfo[];
  default_shift_start: string | null;
  default_shift_end: string | null;
  min_daily_duty_minutes: number | null;
  monitoring_enabled: boolean | null;
  include_in_low_duty_audit: boolean | null;
  is_hod_excluded: boolean;
  legacy_name_variants: string[];
  is_own_profile: boolean;
  can_edit: boolean;
  can_view_private: boolean;
  stats?: ProfileStats;
}

export interface PeriodSummaryRow {
  period_key: string;
  period_label: string;
  days_count: number;
  tasks_count: number;
  held_count: number;
  eod_count: number;
  scheduled_hours: number;
  credited_hours: number;
  compliance_pct: number;
  resolutions_count: number;
  notices_count: number;
}

export interface PermissionMeta {
  key: string;
  label: string;
  category: string;
  description: string;
}

export interface ManagedUserItem {
  id: number;
  name: string;
  email: string;
  phone: string | null;
  employee_code: string | null;
  department: string | null;
  designation: string | null;
  role: UserRole;
  role_label: string;
  is_active: boolean;
  is_super_admin: boolean;
  custom_permissions_active: boolean;
  resolved_permissions: string[];
  campus: { id: number; code: string; name: string } | null;
  assigned_building?: { id: number; code: string; name: string } | null;
  assigned_buildings?: AssignedBuildingSummary[];
  assigned_building_ids?: number[];
  assigned_floor?: string | null;
  assigned_floors?: string[];
  assigned_rooms?: AssignedRoomSummary[];
  assigned_room_ids?: number[];
  visibility_mode?: "GLOBAL" | "WING_SCOPED" | string;
  visible_campus_ids?: number[];
  covering_campus_ids?: number[];
  faculty: {
    id: number;
    faculty_code: string;
    emp_code: string | null;
    name: string;
    subject: string | null;
    visibility_mode?: "GLOBAL" | "WING_SCOPED" | string;
    visible_campus_ids?: number[];
  } | null;
  created_at: string | null;
}

export interface ReportsOverviewData {
  scope: "ALL" | "INDIVIDUAL" | "CAMPUS";
  date_from: string;
  date_to: string;
  campus_id: number | null;
  selected_faculty: {
    id: number;
    faculty_code: string;
    emp_code: string | null;
    name: string;
    subject: string | null;
    department: string | null;
    home_campus_code: string | null;
  } | null;
  headline_kpis: {
    faculty_count: number;
    total_tasks: number;
    offline_classes: number;
    held_tasks: number;
    held_rate_pct: number;
    scheduled_minutes?: number;
    credited_minutes?: number;
    scheduled_hours: number;
    credited_hours: number;
    duty_attainment_pct: number;
    eod_submitted_count: number;
    eod_late_count?: number;
    eod_coverage_pct: number;
    clash_count: number;
    resolutions_total: number;
    resolutions_pending: number;
    notices_total: number;
    notices_acknowledged: number;
    late_arrivals_count?: number;
    avg_late_minutes?: number;
    substitute_classes_count?: number;
    staff_leaves_count?: number;
    uncovered_leaves_count?: number;
  };
  visual_series: {
    task_type_breakdown: Array<{
      task_type: string;
      label: string;
      count: number;
      minutes: number;
      hours: number;
      pct: number;
    }>;
    status_breakdown: Array<{
      status: string;
      label: string;
      count: number;
      pct: number;
    }>;
    campus_comparison: Array<{
      campus_code: string;
      campus_name: string;
      faculty_count: number;
      tasks_count: number;
      held_count: number;
      scheduled_hours: number;
      credit_hours: number;
      clash_count: number;
    }>;
    subject_breakdown?: Array<{
      subject: string;
      faculty_count: number;
      batches_count: number;
      tasks_count: number;
      held_count: number;
      eod_count: number;
      scheduled_minutes: number;
      credited_minutes: number;
      scheduled_hours: number;
      credited_hours: number;
      share_pct: number;
      eod_coverage_pct: number;
      attainment_pct: number;
    }>;
    daily_trend: Array<{
      date: string;
      scheduled_hours: number;
      credited_hours: number;
      tasks_count: number;
      held_count: number;
      eod_count: number;
      compliance_pct: number;
    }>;
    weekly_trend: Array<{
      week_start: string;
      week_label: string;
      days_count: number;
      tasks_count: number;
      held_count: number;
      eod_count: number;
      scheduled_hours: number;
      credited_hours: number;
      compliance_pct: number;
      resolutions_count: number;
      notices_count: number;
      window_status: string;
    }>;
    monthly_trend: PeriodSummaryRow[];
    yearly_trend: PeriodSummaryRow[];
    compliance_buckets: Array<{
      bucket: string;
      key: string;
      count: number;
    }>;
  };
  tables: {
    all_faculty_summary: Array<{
      faculty_id: number;
      faculty_code: string;
      emp_code: string | null;
      name: string;
      department: string;
      home_campus_code: string;
      tasks_count: number;
      held_count: number;
      scheduled_hours: number;
      credited_hours: number;
      norm_hours: number;
      variance_minutes: number;
      eod_count: number;
      clash_count: number;
      open_resolutions: number;
      notices_count: number;
      compliance_status: "COMPLIANT" | "NO_TASKS" | "CLASH" | "EXEMPT" | "ON_LEAVE" | string;
      approved_leave_days?: number;
      leave_dates_summary?: string | null;
      substituted_out_count?: number;
      covered_in_count?: number;
      covered_in_hours?: number;
    }>;
    daily_attendance: Array<{
      task_id: number;
      date: string;
      day: string;
      faculty_code: string | null;
      faculty_name: string | null;
      campus_code: string | null;
      room_no: string;
      task_type: string;
      batch_display: string;
      time_slot: string;
      actual_in: string | null;
      actual_out: string | null;
      log_status: string;
      scheduled_minutes: number;
      credited_minutes: number;
      has_clash: boolean;
      faculty_on_leave?: boolean;
      leave_type?: string | null;
      coverage_note?: string | null;
      is_substitute_duty?: boolean;
    }>;
    weekly_summary: ReportsOverviewData["visual_series"]["weekly_trend"];
    monthly_summary: PeriodSummaryRow[];
    yearly_summary: PeriodSummaryRow[];
    subject_summary?: Array<{
      subject: string;
      faculty_count: number;
      batches_count: number;
      tasks_count: number;
      held_count: number;
      eod_count: number;
      scheduled_minutes: number;
      credited_minutes: number;
      scheduled_hours: number;
      credited_hours: number;
      share_pct: number;
      eod_coverage_pct: number;
      attainment_pct: number;
    }>;
    batch_summary?: Array<{
      batch_display: string;
      campus_codes: string;
      subjects: string;
      faculty_count: number;
      tasks_count: number;
      held_count: number;
      eod_count: number;
      scheduled_minutes: number;
      credited_minutes: number;
      eod_coverage_pct: number;
      attainment_pct: number;
    }>;
    room_utilization?: Array<{
      room_id?: number | null;
      campus_code: string;
      building_code: string;
      floor_label: string;
      room_no: string;
      configured_breaks?: string | null;
      break_slots_count?: number;
      break_minutes_per_day?: number;
      break_overlap_count?: number;
      faculty_count: number;
      tasks_count: number;
      held_count: number;
      not_held_count: number;
      substitute_count: number;
      scheduled_minutes: number;
      credited_minutes: number;
      utilization_pct: number;
    }>;
    room_breaks_report?: {
      date_from?: string;
      date_to?: string;
      summary: {
        rooms_total: number;
        rooms_with_breaks: number;
        total_break_slots: number;
        total_break_overlaps: number;
      };
      rooms: Array<{
        room_id: number;
        campus_code: string;
        building_code: string;
        building_name: string;
        floor_label: string;
        room_no: string;
        room_type: string;
        break_slots_count: number;
        break_minutes_per_day: number;
        break_slots: RoomBreakSlotItem[];
        tasks_count: number;
        held_count: number;
        not_held_count: number;
        late_count: number;
        break_overlap_count: number;
        scheduled_minutes: number;
        credited_minutes: number;
        utilization_pct: number;
        sessions: Array<{
          task_id: number;
          date: string;
          time: string;
          duration_minutes: number;
          faculty_code: string | null;
          faculty_name: string | null;
          batch_display: string;
          task_label: string;
          status: string;
          actual_in: string | null;
          actual_out: string | null;
          break_overlap: boolean;
          break_overlap_details: string | null;
        }>;
      }>;
    };
    punctuality_proxy?: Array<{
      task_id: number;
      date: string;
      faculty_code: string | null;
      faculty_name: string | null;
      campus_code: string | null;
      room_no: string;
      batch_display: string;
      scheduled_slot: string;
      actual_in: string | null;
      actual_out: string | null;
      status: string;
      late_minutes: number;
      early_exit_minutes: number;
      scheduled_minutes: number;
      credited_minutes: number;
      is_substitute: boolean;
      substitute_faculty_code: string | null;
      substitute_faculty_name: string | null;
      missed_before_next_class: boolean;
    }>;
    eod_coverage: Array<{
      task_id: number;
      date: string;
      faculty_code: string | null;
      faculty_name: string | null;
      campus_code: string | null;
      batch_display: string;
      subject: string;
      task_type?: string;
      time_slot: string;
      topic_name: string | null;
      lecture_no: string | null;
      test_name?: string | null;
      remarks?: string | null;
      daily_remark?: string | null;
      is_late_submission?: boolean;
      late_by_minutes?: number;
      eod_status: EodStatus | "NOT_SUBMITTED" | "SUBMITTED" | "PENDING";
      submitted_at: string | null;
      submitted_at_label?: string | null;
    }>;
    batch_planned_vs_taken?: BatchPlannedVsTakenReport;
    daily_dpr_compliance?: DailyDprComplianceReport;
    penalty_cl_ledger?: CaMonthlyOverview;
    question_papers?: QuestionPaperReportData;
    dsp_tracking?: DspTrackingReport;
    holiday_leave_report?: HolidayLeaveReport;
    scheduler_submissions?: SchedulerSubmissionReport;
    governance_log: Array<{
      record_key: string;
      kind: "RESOLUTION" | "NOTICE";
      date: string;
      faculty_code: string | null;
      faculty_name: string | null;
      category: string;
      severity: string;
      title: string;
      status: string;
      outcome_note: string;
    }>;
    wing_break_analysis?: WingBreakAnalysisPayload;
    staff_leave_ledger?: StaffLeaveLedgerRow[];
  };
  punctuality_governance?: PunctualityGovernancePayload | null;
  campuses: Campus[];
  faculty_options: Array<{
    id: number;
    faculty_code: string;
    name: string;
    home_campus_code: string | null;
  }>;
}

export interface BatchLectureEntry {
  task_id: number;
  date: string;
  time_slot: string;
  room_no: string;
  faculty_code: string | null;
  faculty_name: string | null;
  substitute_faculty_code: string | null;
  dpr_status: string;
  eod_status: string;
  topic_name: string | null;
  lecture_no: string | null;
  mismatch_flag: "HELD_NO_EOD" | "EOD_NOT_HELD" | null;
}

export interface BatchPlannedVsTakenRow {
  group_key: string;
  campus_id: number;
  campus_code: string;
  batch_display: string;
  subject: string;
  planned_source: "DSP" | "OCS";
  dsp_plan_id: number | null;
  dsp_title: string | null;
  dsp_total_lectures: number;
  dsp_planned_in_range: number;
  dsp_target_lecture_no: number;
  dsp_completed_lecture_no: number;
  ocs_scheduled_lectures: number;
  planned_lectures: number;
  dpr_held_count: number;
  held_regular_count: number;
  held_substitute_count: number;
  dpr_not_held_count: number;
  dpr_leave_count: number;
  dpr_pending_count: number;
  dpr_status_sum: number;
  dpr_reconciled: boolean;
  eod_completed_count: number;
  eod_in_process_count: number;
  eod_not_completed_count: number;
  eod_not_submitted_count: number;
  held_without_eod_count: number;
  eod_without_held_count: number;
  status_mismatch_count: number;
  variance_lectures: number;
  taken_pct: number;
  lecture_entries: BatchLectureEntry[];
}

export interface BatchPlannedVsTakenReport {
  summary: {
    batches_count: number;
    rows_count: number;
    planned_lectures: number;
    ocs_scheduled_lectures: number;
    dpr_held_count: number;
    dpr_not_held_count: number;
    dpr_leave_count: number;
    dpr_pending_count: number;
    eod_completed_count: number;
    status_mismatch_count: number;
    taken_pct: number;
    all_reconciled: boolean;
    batches_list: string[];
  };
  batches_summary: Array<{
    batch_display: string;
    campus_codes: string;
    subjects_count: number;
    planned_lectures: number;
    ocs_scheduled_lectures: number;
    dpr_held_count: number;
    dpr_not_held_count: number;
    dpr_leave_count: number;
    dpr_pending_count: number;
    eod_completed_count: number;
    status_mismatch_count: number;
    variance_lectures: number;
    taken_pct: number;
  }>;
  rows: BatchPlannedVsTakenRow[];
}

export type DprComplianceBucket =
  | "ON_TIME_FILLED"
  | "LATE_FILLED"
  | "PARTIAL"
  | "NOT_FILLED"
  | "ON_LEAVE";

export interface DailyDprComplianceRow {
  row_key: string;
  date: string;
  faculty_id: number;
  faculty_code: string | null;
  faculty_name: string;
  campus_code: string;
  expected_count: number;
  offline_classes_count: number;
  filled_count: number;
  missing_count: number;
  completed_count: number;
  in_process_count: number;
  not_completed_count: number;
  daily_signoff_submitted: boolean;
  submitted_at: string | null;
  submitted_at_label: string | null;
  cutoff_time: string;
  cutoff_label: string;
  late_by_minutes: number;
  filled_pct: number;
  compliance_bucket: DprComplianceBucket;
  bucket_label: string;
}

export interface DailyDprComplianceReport {
  summary: {
    cutoff_time: string;
    cutoff_label: string;
    total_records: number;
    active_faculty_days: number;
    on_time_filled_count: number;
    late_filled_count: number;
    partial_count: number;
    not_filled_count: number;
    on_leave_count: number;
    compliance_rate_pct: number;
    filled_any_rate_pct: number;
    available_dates: string[];
  };
  rows: DailyDprComplianceRow[];
}

export interface DspTopicItem {
  topic: string;
  subtopics?: string[];
  children?: DspTopicItem[];
}

export interface DspSessionHistoryItem {
  session_id: number;
  dpr_task_id: number;
  date: string;
  date_label: string;
  session_outcome: string;
  progress_pct_delta: number;
  cumulative_pct: number;
  actual_minutes: number;
  cumulative_minutes: number;
  extra_minutes: number;
  dpr_status: string;
  mismatch_flag: boolean;
  remaining_subtopic?: string | null;
  is_current_task?: boolean;
}

export interface DspSelectableLecture {
  id: number;
  lecture_no: number;
  week_no: number;
  lecture_name?: string | null;
  topic_name: string;
  subtopic: string | null;
  topics?: DspTopicItem[];
  planned_days?: number;
  planned_sessions: number;
  planned_minutes: number;
  actual_sessions_count?: number;
  actual_minutes_spent?: number;
  prev_sessions_count?: number;
  prev_minutes_spent?: number;
  delay_days?: number;
  completion_pct: number;
  prev_completion_pct?: number;
  already_covered_paths?: string[];
  prev_topic_progress?: Record<string, number>;
  topic_progress?: Record<string, number>;
  session_history?: DspSessionHistoryItem[];
  remaining_subtopic?: string | null;
  status: string;
  planned_start_date: string | null;
  planned_end_date: string | null;
}

export interface QuestionPaperPenaltyRef {
  id: number;
  rule_code: string;
  status: string;
  total_points: number;
}

export interface QuestionPaperNoticeRef {
  id: number;
  reference_no: string | null;
  title: string;
  reply_status: string | null;
}

export interface QuestionPaperHistoryEvent {
  action: string;
  status: string;
  note: string | null;
  actor_id: number | null;
  actor_name: string;
  actor_role: string | null;
  at_ist: string;
  at_iso: string;
}

export interface QuestionPaperTaskItem {
  id: number;
  campus_id: number | null;
  campus_code: string | null;
  faculty_id: number;
  faculty_code: string | null;
  faculty_name: string | null;
  assigned_by_name: string | null;
  title: string;
  exam_type: string;
  batch_label: string | null;
  subject: string | null;
  question_count: number | null;
  instructions: string | null;
  due_at: string;
  due_at_input: string;
  due_at_label: string;
  status:
    | "ASSIGNED"
    | "SUBMITTED_ON_TIME"
    | "SUBMITTED_LATE"
    | "CHANGES_REQUESTED"
    | "VERIFIED"
    | "CANCELLED"
    | string;
  effective_status:
    | "ASSIGNED"
    | "OVERDUE"
    | "SUBMITTED_ON_TIME"
    | "SUBMITTED_LATE"
    | "CHANGES_REQUESTED"
    | "VERIFIED"
    | "CANCELLED"
    | string;
  effective_status_label: string;
  qa_review_status?:
    | "PENDING_SUBMISSION"
    | "PENDING_QA_REVIEW"
    | "CHANGES_REQUESTED"
    | "APPROVED_FINAL"
    | "CANCELLED"
    | string;
  qa_review_status_label?: string;
  qa_decision?: string | null;
  qa_review_note?: string | null;
  qa_reviewed_at?: string | null;
  qa_reviewed_at_label?: string | null;
  qa_reviewed_by_name?: string | null;
  is_final?: boolean;
  finalized_at?: string | null;
  finalized_at_label?: string | null;
  revision_count?: number;
  is_overdue: boolean;
  is_late: boolean;
  late_by_minutes: number;
  late_by_label: string | null;
  submitted_at: string | null;
  submitted_at_label: string | null;
  last_submitted_at_label?: string | null;
  submission_note: string | null;
  submission_link: string | null;
  correction_count: number;
  correction_note: string | null;
  correction_logged_at: string | null;
  verified_at_label: string | null;
  verified_by_name: string | null;
  delay_penalty: QuestionPaperPenaltyRef | null;
  correction_penalty: QuestionPaperPenaltyRef | null;
  linked_notice: QuestionPaperNoticeRef | null;
  suggested_notice_template: string | null;
  qa_review_history?: QuestionPaperHistoryEvent[];
  created_at: string | null;
}

export interface QuestionPaperSummary {
  total: number;
  pending: number;
  overdue: number;
  not_submitted_total?: number;
  awaiting_qa_approval?: number;
  changes_requested?: number;
  approved_final?: number;
  on_time: number;
  late: number;
  corrections: number;
  notices_linked?: number;
}

export interface QuestionPaperFacultyStat {
  faculty_id: number;
  faculty_code: string;
  faculty_name: string;
  campus_code: string;
  assigned: number;
  on_time: number;
  late: number;
  overdue_not_submitted: number;
  pending_upcoming: number;
  awaiting_qa_approval?: number;
  changes_requested?: number;
  approved_final?: number;
  verified: number;
  corrections: number;
  notices_linked: number;
  on_time_rate_pct: number;
}

export interface QuestionPaperReportData {
  date_from: string;
  date_to: string;
  summary: {
    total_assigned: number;
    submitted_on_time: number;
    submitted_late: number;
    overdue_not_submitted: number;
    pending_upcoming: number;
    awaiting_qa_approval?: number;
    changes_requested?: number;
    approved_final?: number;
    verified_count: number;
    total_corrections: number;
    notices_linked: number;
    on_time_rate_pct: number;
  };
  faculty_summary: QuestionPaperFacultyStat[];
  tasks: QuestionPaperTaskItem[];
}

export interface DprTaskDspSession {
  lecture_no: number | null;
  week_no: number;
  topic_name: string | null;
  planned_minutes: number;
  actual_minutes: number;
  verify_status: "MATCHED" | "FLAGGED" | string;
  timeline_match_status: string;
  covered_topic_paths?: string[];
}

export interface DspTrackingPlanCard {
  id: number;
  campus_code: string;
  batch_display: string;
  subject: string;
  title: string;
  owner_faculty_name: string | null;
  start_date: string;
  target_end_date: string | null;
  forecast_end_date: string | null;
  total_lectures: number;
  due_lectures: number;
  completed_lectures: number;
  completion_pct: number;
  lag_lectures: number;
  max_delay_days: number;
  planned_minutes: number;
  actual_minutes: number;
  status: "COMPLETED" | "ON_TRACK" | "BEHIND";
}

export interface DspWeeklyPaceRow {
  week_key: string;
  week_start: string;
  week_end: string;
  week_label: string;
  campus_code: string;
  batch_display: string;
  subject: string;
  plan_title: string;
  owner_faculty_code?: string | null;
  owner_faculty_name?: string | null;
  planned_lectures: number;
  completed_lectures: number;
  planned_sessions: number;
  actual_sessions: number;
  planned_minutes: number;
  actual_minutes: number;
  time_variance_minutes: number;
  delay_days_max: number;
  behind_count: number;
  mismatch_count: number;
  flagged_count?: number;
  week_status: "COMPLETED" | "ON_TRACK" | "BEHIND" | "MISMATCH" | "FLAGGED";
}

export interface DspTopicDriftRow {
  dsp_plan_id: number;
  dsp_lecture_id: number;
  campus_code: string;
  batch_display: string;
  subject: string;
  plan_title: string;
  owner_faculty_code?: string | null;
  owner_faculty_name?: string | null;
  week_no: number;
  lecture_no: number;
  lecture_name?: string | null;
  topic_name: string;
  subtopic: string | null;
  topics?: DspTopicItem[];
  topic_progress?: Record<string, number>;
  planned_days?: number;
  actual_days?: number;
  days_variance?: number;
  planned_sessions: number;
  ocs_scheduled_classes?: number;
  actual_sessions: number;
  classes_variance?: number;
  planned_minutes: number;
  actual_minutes: number;
  time_variance_minutes?: number;
  planned_start_date: string | null;
  planned_end_date: string | null;
  actual_start_date: string | null;
  actual_end_date: string | null;
  completion_pct: number;
  delay_days: number;
  status: string;
  pace_verdict?: "EARLY" | "ON_TIME" | "EXTRA_TIME" | "IN_PROGRESS" | "PENDING" | "DPR_MISMATCH" | string;
  verify_status?: "MATCHED" | "FLAGGED" | "PENDING" | "EARLY" | string;
  flag_reason?: string | null;
  delay_reason_code: string | null;
  delay_reason_label: string | null;
  delay_note: string | null;
  mismatch_count: number;
  taught_by: string;
}

export interface DspMismatchRow {
  session_id: number;
  flag_type?: "DPR_MISMATCH" | "TIME_OVERRUN" | "DELAYED" | string;
  date: string;
  campus_code: string;
  batch_display: string;
  subject: string;
  lecture_label: string;
  teacher_claim: string;
  dpr_status: string | null;
  planned_minutes?: number;
  actual_minutes?: number;
  time_variance_minutes?: number;
  taught_by: string;
  remarks: string | null;
}

export interface DspTeacherSummaryRow {
  key: string;
  campus_code: string;
  teacher_code: string;
  teacher_name: string;
  batch_display: string;
  subject: string;
  total_lectures: number;
  early_count: number;
  on_time_count: number;
  extra_time_count: number;
  in_progress_count: number;
  days_variance: number;
  classes_variance: number;
  time_variance_minutes: number;
  mismatch_count: number;
  extra_topics: string[];
}

export interface DspTrackingReport {
  summary: {
    active_plans_count: number;
    on_track_count: number;
    behind_count: number;
    completed_count: number;
    total_planned_lectures: number;
    total_completed_lectures: number;
    total_planned_minutes: number;
    total_actual_minutes: number;
    time_variance_minutes: number;
    mismatch_count: number;
    flagged_count?: number;
    pending_change_requests_count: number;
  };
  plans: DspTrackingPlanCard[];
  weekly_pace: DspWeeklyPaceRow[];
  topics: DspTopicDriftRow[];
  teacher_summary?: DspTeacherSummaryRow[];
  mismatches: DspMismatchRow[];
  batches_list: string[];
  delay_reasons: Record<string, string>;
}

export interface CaLedgerFaultEntry {
  id: number;
  entry_date: string;
  rule_code: string;
  rule_name: string;
  source: string;
  points: number;
  quantity: number;
  total_points: number;
  status: string;
  reason: string | null;
  waived_reason: string | null;
  teacher_notice_id?: number | null;
  notice_reference_no?: string | null;
}

export interface CaLedgerNotice {
  id: number;
  reference_no: string | null;
  notice_date: string | null;
  title: string;
  category: string;
  custom_type_label: string | null;
  severity: string;
  campus_code: string | null;
  reply_status: string;
  final_validity_status: string;
  final_validity_label: string;
  fault_rule_code: string | null;
  fault_rule_name: string | null;
  fault_total_points: number;
}

export interface CaMonthlyLedgerRow {
  id: number;
  faculty_id: number;
  faculty_code: string | null;
  emp_code: string | null;
  faculty_name: string;
  department: string;
  campus_id: number | null;
  campus_code: string;
  billing_month: string;
  opening_carry_forward_points: number;
  month_fault_points: number;
  gross_points: number;
  points_per_half_cl: number;
  half_cl_units: number;
  cl_deducted: number;
  closing_carry_forward_points: number;
  reasons_summary: string;
  entries_count: number;
  active_entries_count: number;
  notices_count?: number;
  ca_status: "DRAFT" | "SENT_TO_CA" | "APPROVED" | "RETURNED";
  sent_to_ca_at: string | null;
  sent_to_ca_by_name: string | null;
  ca_reviewed_at: string | null;
  ca_reviewed_by_name: string | null;
  ca_remarks: string | null;
  custom_ah_note: string | null;
  notice_sent_at: string | null;
  entries: CaLedgerFaultEntry[];
  notices?: CaLedgerNotice[];
}

export interface CaMonthlyOverview {
  billing_month: string;
  summary: {
    total_faculty: number;
    total_notices?: number;
    total_opening_carry: number;
    total_month_fault_points: number;
    total_gross_points: number;
    total_cl_deducted: number;
    total_closing_carry: number;
    draft_count: number;
    sent_to_ca_count: number;
    approved_count: number;
    returned_count: number;
    points_per_half_cl: number;
    cl_deduction_enabled?: boolean;
    cl_step: number;
    carry_forward_enabled: boolean;
    ca_dispatch_day: number;
    ca_dispatch_time: string;
    auto_send_ca_enabled: boolean;
    available_months: string[];
  };
  rows: CaMonthlyLedgerRow[];
}

export interface WingPolicyOverride {
  campus_id: number;
  code: string;
  name: string;
  lunch_window_start: string | null;
  lunch_window_end: string | null;
  lunch_break_enabled?: boolean | null;
  mid_break_max_minutes: number | null;
  cross_wing_transit_max_minutes?: number | null;
  lunch_break_late_alert_minutes: number | null;
  default_period_minutes?: number | null;
  effective_lunch_window_start: string;
  effective_lunch_window_end: string;
  effective_lunch_break_enabled?: boolean;
  effective_mid_break_max_minutes: number;
  effective_cross_wing_transit_max_minutes?: number;
  effective_lunch_break_late_alert_minutes: number;
  effective_default_period_minutes?: number;
  is_wing_override: boolean;
}

export interface OperationalPolicySettings {
  id: number;
  lunch_window_start: string;
  lunch_window_end: string;
  lunch_break_enabled?: boolean;
  mid_break_max_minutes: number;
  cross_wing_transit_max_minutes?: number;
  lunch_break_late_alert_minutes: number;
  single_class_late_flag_minutes: number;
  weekly_late_days_threshold: number;
  weekly_late_total_minutes_threshold: number;
  weekly_flag_require_both: boolean;
  floor_submission_window_minutes: number;
  daily_publish_time?: string;
  eod_on_time_cutoff?: string;
  eod_deadline_mode?: "FIXED_CUTOFF" | "AFTER_LAST_CLASS" | string;
  eod_after_last_class_minutes?: number;
  auto_publish_enabled?: boolean;
  scheduler_submission_cutoff?: string;
  cl_deduction_enabled?: boolean;
  staff_cl_deduction_enabled?: boolean;
  staff_penalty_points_per_half_cl?: number;
  staff_penalty_cl_step?: number;
  staff_penalty_carry_forward_enabled?: boolean;
  staff_penalty_cycle_day?: number;
  penalty_points_per_half_cl?: number;
  penalty_cl_step?: number;
  penalty_carry_forward_enabled?: boolean;
  penalty_cycle_day?: number;
  ca_dispatch_day?: number;
  ca_dispatch_time?: string;
  auto_send_ca_enabled?: boolean;
  auto_notice_on_late_approval?: boolean;
  dsp_slip_alert_lectures?: number;
  dsp_slip_alert_days?: number;
  default_period_minutes?: number;
  dsp_require_delay_reason?: boolean;
  dsp_auto_shift_holiday?: boolean;
  dsp_auto_shift_leave?: boolean;
  dsp_penalize_unexcused_lag?: boolean;
  show_emp_in_pdf?: boolean;
  require_room_to_publish?: boolean;
  standard_room_break_minutes?: number;
  updated_at?: string | null;
  updated_by?: { id: number; name: string } | null;
  wing_policies?: WingPolicyOverride[];
  scheduled_changes?: Array<{
    id: number;
    effective_from: string | null;
    floor_submission_window_minutes?: number | null;
    cl_deduction_enabled?: boolean | null;
    staff_cl_deduction_enabled?: boolean | null;
    eod_on_time_cutoff?: string | null;
    scheduler_submission_cutoff?: string | null;
    note?: string | null;
    created_by_name?: string | null;
  }>;
}

export interface WingBreakGapSample {
  date: string;
  window: string;
  total_minutes: number;
  from_wing: string;
  to_wing: string;
  cross_wing: boolean;
  gap_kind?: string;
  lunch_travel_minutes?: number;
  direct_travel_minutes?: number;
  room_break_minutes?: number;
  lunch_break_gap_minutes?: number;
  free_gap_minutes?: number;
  pre_lunch_excluded_minutes: number;
  mid_break_credited_minutes: number;
  cross_wing_transit_credited_minutes?: number;
  excess_uncredited_minutes: number;
}

export interface WingBreakAnalysisRow {
  faculty_id: number;
  faculty_code: string;
  faculty_name: string;
  home_campus_code: string;
  wings_covered: string;
  is_multi_wing: boolean;
  cross_wing_hops: number;
  days_count: number;
  pure_class_minutes: number;
  lunch_travel_minutes?: number;
  direct_travel_minutes?: number;
  mid_break_working_minutes: number;
  cross_wing_transit_minutes?: number;
  room_break_minutes?: number;
  lunch_break_gap_minutes?: number;
  free_gap_minutes?: number;
  excluded_pre_lunch_minutes: number;
  excess_uncredited_minutes: number;
  admin_working_minutes: number;
  gap_samples: WingBreakGapSample[];
}

export interface WingBreakAnalysisPayload {
  policy: {
    lunch_break_enabled?: boolean;
    lunch_window: string;
    standard_room_break_minutes?: number;
    mid_break_max_minutes: number;
    cross_wing_transit_max_minutes?: number;
  } | null;
  wing_policies?: Array<{
    campus_id: number;
    code: string;
    name: string;
    lunch_break_enabled?: boolean;
    lunch_window: string;
    mid_break_max_minutes: number;
    cross_wing_transit_max_minutes?: number;
    is_wing_override: boolean;
  }>;
  summary: {
    faculty_count: number;
    multi_wing_faculty_count: number;
    total_class_minutes: number;
    total_lunch_travel_minutes?: number;
    total_direct_travel_minutes?: number;
    total_mid_break_working_minutes: number;
    total_cross_wing_transit_minutes?: number;
    total_room_break_minutes?: number;
    total_free_gap_minutes?: number;
    total_pre_lunch_excluded_minutes: number;
    total_excess_uncredited_minutes: number;
    total_admin_working_minutes: number;
  } | null;
  rows: WingBreakAnalysisRow[];
}

export interface PunctualityFlagCandidate {
  candidate_key: string;
  faculty_id: number;
  faculty_code: string;
  faculty_name: string;
  campus_code: string;
  flag_scope: "SINGLE_LATE" | "WEEKLY_LATE" | "LUNCH_LATE" | "MANUAL";
  flag_date: string;
  week_start_date: string;
  week_label: string;
  late_days_count: number;
  late_minutes_total: number;
  trigger_reason: string;
}

export interface TeacherPunctualityFlagItem {
  id: number;
  faculty_id: number;
  faculty_code: string | null;
  faculty_name: string | null;
  campus_code: string;
  flag_scope: "SINGLE_LATE" | "WEEKLY_LATE" | "LUNCH_LATE" | "MANUAL";
  trigger_mode: "AUTO_DETECTED" | "ACADEMIC_HEAD_FLAGGED";
  flag_date: string;
  week_start_date: string;
  late_days_count: number;
  late_minutes_total: number;
  trigger_reason: string;
  status: "OPEN" | "ACKNOWLEDGED" | "DISMISSED";
  flagged_by_name: string;
  resolved_by_name: string | null;
  resolution_note: string | null;
}

export interface PunctualityGovernancePayload {
  thresholds: {
    single_class_late_flag_minutes: number;
    weekly_late_days_threshold: number;
    weekly_late_total_minutes_threshold: number;
    weekly_flag_require_both: boolean;
    lunch_break_enabled?: boolean;
    lunch_break_late_alert_minutes: number;
    lunch_window: string;
  };
  live_candidates: PunctualityFlagCandidate[];
  persisted_flags: TeacherPunctualityFlagItem[];
}

export interface BuildingManagedItem {
  id: number;
  campus_id: number;
  campus_code?: string | null;
  campus_name?: string | null;
  code: string;
  name: string;
  stream: "NEET" | "JEE" | "MIXED" | "ALL" | string;
  total_floors?: number | null;
  floor_labels?: string[] | null;
  floor_options?: string[];
  floor_room_counts?: Record<string, number>;
  is_active?: boolean;
  sort_order: number;
  rooms_count?: number;
}

export interface RoomManagedItem {
  id: number;
  campus_id: number;
  campus_code?: string | null;
  building_id: number;
  building_code?: string | null;
  building_name?: string | null;
  room_no: string;
  room_type: string;
  floor_number: number;
  floor_label: string;
  capacity?: number | null;
  is_active: boolean;
  slots_count?: number;
}

export interface CampusManagedItem {
  id: number;
  code: string;
  name: string;
  short_name: string;
  is_active: boolean;
  sort_order: number;
  academic_head_user_id?: number | null;
  academic_head_name?: string | null;
  academic_head_phone?: string | null;
  wing_address?: string | null;
  wing_contact_email?: string | null;
  wing_website?: string | null;
  effective_academic_head_name?: string | null;
  effective_academic_head_phone?: string | null;
  effective_wing_address?: string | null;
  effective_wing_contact_email?: string | null;
  effective_wing_website?: string | null;
  divisions_count?: number;
  buildings_count?: number;
  rooms_count?: number;
  batches_count?: number;
  lunch_window_start?: string | null;
  lunch_window_end?: string | null;
  mid_break_max_minutes?: number | null;
  lunch_break_late_alert_minutes?: number | null;
  effective_lunch_window_start?: string;
  effective_lunch_window_end?: string;
  effective_mid_break_max_minutes?: number;
  effective_lunch_break_late_alert_minutes?: number;
  default_period_minutes?: number | null;
  effective_default_period_minutes?: number;
  is_wing_override?: boolean;
}

export interface FloorInchargeWarningItem {
  id: number;
  floor_user_id: number;
  floor_user_name?: string | null;
  issued_by_user_id?: number | null;
  issued_by_name?: string | null;
  building_id?: number | null;
  building_code?: string | null;
  dpr_task_id?: number | null;
  slot_label?: string | null;
  warning_date: string;
  week_start_date?: string;
  category: "MISSED_ENTRY" | "MISSED_EXIT" | "INCOMPLETE_SLOT" | "MANUAL" | string;
  reason: string;
  status: "OPEN" | "ACKNOWLEDGED" | string;
  acknowledged_at?: string | null;
  created_at?: string | null;
}

export interface FloorDefaultEventItem {
  task_id: number;
  date: string;
  scheduled_slot: string;
  building_id?: number | null;
  building_code: string | null;
  floor_label: string;
  room_no: string;
  batch_display: string;
  floor_default_type: string;
  floor_miss_reason: string | null;
  logged_by_user_id: number | null;
  logged_by_name: string;
  corrected_by_name?: string | null;
  corrected_at?: string | null;
}

export interface FloorAccountabilityKpis {
  total_assigned_slots: number;
  elapsed_slots: number;
  completed_submissions_count: number;
  not_submitted_count: number;
  missing_exit_count: number;
  missed_before_next_class_count: number;
  floor_defaults_count?: number;
  missed_entry_defaults_count?: number;
  missed_exit_defaults_count?: number;
  warnings_issued_count?: number;
  delayed_room_joins_count?: number;
  delayed_room_join_minutes_total?: number;
  resolutions_raised_count: number;
  timing_objections_count: number;
  status_objections_count: number;
  schedule_objections_count: number;
  credit_disputes_count: number;
  approved_corrections_count: number;
  pending_objections_count: number;
  rejected_objections_count: number;
  compliance_rate_pct: number;
  accuracy_rate_pct: number;
  approved_leave_days?: number;
  coverage_days_count?: number;
}

export interface FloorInchargeBadge {
  id: number;
  name: string;
  role?: string;
  campus_code?: string | null;
  building_code?: string | null;
  floor_label: string;
  is_active: boolean;
}

export interface FloorBuildingOversightPayload {
  viewer_mode: "FLOOR_INCHARGE_ANONYMOUS" | "BUILDING_INCHARGE_OVERSIGHT" | "ADMIN_ALL_FLOORS";
  teacher_identities_redacted: boolean;
  floor_submission_window_minutes?: number;
  week_start: string;
  week_end: string;
  week_label: string;
  assigned_buildings: AssignedBuildingSummary[];
  selected_incharge: FloorInchargeBadge | null;
  selected_building_incharge?: FloorInchargeBadge | null;
  kpis: FloorAccountabilityKpis;
  daily_rows: Array<{
    date: string;
    day_name: string;
    assigned_slots: number;
    submitted_complete: number;
    not_submitted: number;
    missing_exit: number;
    missed_before_next_class: number;
    floor_defaults_count?: number;
    delayed_room_joins?: number;
    delayed_room_join_minutes?: number;
    resolutions_count: number;
    timing_objections_count: number;
    on_leave?: boolean;
    leave_type?: string | null;
    covered_by_name?: string | null;
    covering_for_names?: string | null;
  }>;
  floor_default_events?: FloorDefaultEventItem[];
  floor_warnings?: FloorInchargeWarningItem[];
  room_delay_events?: Array<{
    task_id: number;
    date: string;
    scheduled_slot: string;
    scheduled_start: string;
    actual_in_time: string | null;
    teacher_arrived_at: string | null;
    late_room_join_minutes: number;
    delay_reason: string | null;
    building_code: string | null;
    floor_label: string;
    room_no: string;
    batch_display: string;
  }>;
  floor_incharges_comparison: Array<{
    incharge: FloorInchargeBadge;
    kpis: FloorAccountabilityKpis;
  }>;
  building_incharges_comparison: Array<{
    incharge: FloorInchargeBadge;
    assigned_buildings: AssignedBuildingSummary[];
    floor_incharges_count: number;
    warnings_received_count?: number;
    uncovered_floor_faults_count?: number;
    kpis: FloorAccountabilityKpis;
  }>;
  building_summary: Array<{
    building_id: number;
    building_code: string;
    building_name: string;
    campus_code: string | null;
    floor_incharges_count: number;
    kpis: FloorAccountabilityKpis;
  }>;
  floor_logs_ledger: Array<{
    task_id: number;
    date: string;
    time: string;
    building_code: string | null;
    floor_label: string;
    room_no: string;
    batch_display: string;
    logged_by_user_id: number | null;
    logged_by_name: string;
    status: string;
    actual_in_time: string | null;
    actual_out_time: string | null;
    exit_pending: boolean;
    missed_before_next_class: boolean;
    floor_defaulted?: boolean;
    floor_default_type?: string | null;
    floor_miss_reason?: string | null;
    corrected_by_name?: string | null;
    corrected_at?: string | null;
    teacher_arrived_on_time?: boolean;
    teacher_arrived_at?: string | null;
    late_room_join_minutes?: number;
    delay_reason?: string | null;
    objections_count: number;
    timing_objections_count: number;
  }>;
  visual_series?: {
    daily_trend: Array<{
      date: string;
      day_name: string;
      assigned: number;
      completed: number;
      missed: number;
      defaults: number;
      resolutions: number;
      compliance_pct: number;
    }>;
    building_bars: Array<{
      building_id: number;
      label: string;
      assigned: number;
      completed: number;
      defaults: number;
      compliance_pct: number;
    }>;
    floor_manager_bars: Array<{
      id: number;
      name: string;
      assigned: number;
      completed: number;
      defaults: number;
      resolutions: number;
      compliance_pct: number;
      accuracy_pct: number;
    }>;
    building_manager_bars: Array<{
      id: number;
      name: string;
      buildings: string;
      assigned: number;
      completed: number;
      defaults: number;
      warnings_issued: number;
      compliance_pct: number;
    }>;
    status_split: Array<{
      label: string;
      count: number;
      pct: number;
    }>;
  };
}

export interface OcsDivisionManagedItem {
  id: number;
  campus_id: number;
  campus_code?: string | null;
  campus_name?: string | null;
  code: string;
  name: string;
  stream: "NEET" | "JEE" | "PRE_FDN" | "MIXED" | "ALL" | string;
  is_active?: boolean;
  sort_order: number;
  batches_count?: number;
  slots_count?: number;
}

export type LeaveScopeType = "FULL_DAY" | "HALF_FIRST" | "HALF_SECOND" | "CUSTOM_WINDOW";

export interface ActiveLeaveBanner {
  id: number;
  leave_date: string;
  leave_type: string;
  leave_scope: LeaveScopeType | string;
  scope_label: string;
  start_time?: string | null;
  end_time?: string | null;
  status: string;
  source?: string;
  reason?: string | null;
  decision_note?: string | null;
  replacement_user_name?: string | null;
  approved_by_name?: string | null;
}

export interface UncoveredTeacherSlotItem {
  slot_id: number;
  ocs_division_id: number | null;
  ocs_division_code: string | null;
  campus_id: number;
  campus_code: string | null;
  building_id: number;
  building_code: string | null;
  room_id: number | null;
  room_no: string;
  start_time: string;
  end_time: string;
  time_key: string;
  subject: string | null;
  batch_display: string;
  task_type: string;
  task_label: string;
  faculty_id: number;
  faculty_code: string | null;
  faculty_name: string | null;
  leave_id: number;
  leave_type: string;
  leave_scope: string;
  substitute_faculty_id: number | null;
  substitute_faculty_code: string | null;
  substitute_faculty_name: string | null;
  needs_substitute: boolean;
}

export interface UncoveredStaffLeaveItem {
  leave_id: number;
  leave_date: string;
  leave_type: string;
  user_id: number;
  user_name: string;
  user_role: string;
  role_label: string;
  coverage_role_type: "OCS_SCHEDULER" | "BUILDING_INCHARGE" | string;
  campus_id: number | null;
  campus_code: string | null;
  building_id: number | null;
  building_code: string | null;
}

export interface StaffCoverageOverrideItem {
  id: number;
  coverage_date: string;
  role_type: "OCS_SCHEDULER" | "BUILDING_INCHARGE" | string;
  campus_id: number | null;
  campus_code: string | null;
  building_id: number | null;
  building_code: string | null;
  original_user_id: number;
  original_user_name: string | null;
  original_user_role?: string | null;
  replacement_user_id: number;
  replacement_user_name: string | null;
  assigned_by_name?: string | null;
  reason?: string | null;
}

export interface StaffLeaveLedgerRow {
  leave_id: number;
  date: string;
  person_name: string;
  person_code?: string | null;
  role: string;
  role_label: string;
  campus_code: string;
  leave_type: string;
  leave_scope: string;
  scope_label: string;
  status: string;
  reason?: string | null;
  affected_count: number;
  uncovered_count: number;
  replacement_summary: string;
  coverage_status: "COVERED" | "PARTIAL" | "UNCOVERED" | "N/A" | string;
  approved_by_name?: string | null;
}

export interface OcsMatrixLeaveAlerts {
  uncovered_teacher_slots: UncoveredTeacherSlotItem[];
  covered_teacher_slots: UncoveredTeacherSlotItem[];
  teachers_on_leave_count: number;
  uncovered_floor_leaves: Array<{
    leave_id: number;
    leave_date: string;
    floor_user_id: number;
    floor_user_name: string;
    campus_code?: string | null;
    building_id?: number | null;
    building_code?: string | null;
    assigned_floor: string;
  }>;
  uncovered_staff_leaves: UncoveredStaffLeaveItem[];
  covering_campus_ids: number[];
}

export type CalendarDayType = "HOLIDAY" | "VACATION" | "EXAM_DAY" | "EVENT" | "WORKING_OVERRIDE";
export type CalendarAppliesTo = "ALL" | "STUDENTS_ONLY" | "TEACHERS" | "ALL_STAFF";

export interface AcademicCalendarDayItem {
  id: number;
  calendar_date: string;
  end_date: string;
  group_uuid?: string | null;
  campus_id: number | null;
  campus_code: string;
  campus_name?: string;
  day_type: CalendarDayType;
  title: string;
  description?: string | null;
  applies_to: CalendarAppliesTo;
  is_half_day: boolean;
  day_weight: number;
  lock_schedule: boolean;
  blocks_schedule: boolean;
  is_active: boolean;
  archived_at?: string | null;
  created_by_name?: string | null;
  preserved_ocs_slots: number;
  preserved_dpr_tasks: number;
}

export interface HolidayLeaveStaffSummaryRow {
  person_key: string;
  name: string;
  code: string;
  role_label: string;
  campus_id: number | null;
  campus_code: string;
  wing_holiday_days: number;
  approved_leave_days: number;
  cl_days: number;
  sl_days: number;
  el_days: number;
  od_days: number;
  other_leave_days: number;
  half_days_count: number;
  pending_leave_days: number;
  rejected_leave_days: number;
  leave_on_holiday_days: number;
  total_days_off: number;
  net_working_days: number;
  covered_count: number;
  uncovered_count: number;
  sunday_off_days?: number;
  sunday_duty_days?: number;
  sunday_duty_minutes?: number;
  sunday_duty_dates?: string[];
  leave_dates: string[];
}

export interface SundayDutyRecord {
  schedule_date: string;
  faculty_id: number;
  faculty_code: string;
  faculty_name: string;
  campus_code: string;
  slots_count: number;
  duty_minutes: number;
  duty_hours: number;
  task_types: string;
  override_note: string;
}

export interface HolidayLeaveEntryRow {
  id: number;
  leave_date: string;
  name: string;
  code: string;
  role_label: string;
  campus_code: string;
  leave_type: string;
  leave_scope: string;
  days_count: number;
  status: string;
  reason?: string | null;
  on_holiday: boolean;
  replacement_name?: string | null;
  approved_by_name?: string | null;
}

export interface HolidayLeaveReport {
  date_from: string;
  date_to: string;
  summary: {
    total_calendar_days: number;
    total_holiday_days: number;
    sunday_off_days?: number;
    sunday_duty_count?: number;
    sunday_duty_people_count?: number;
    sunday_duty_hours?: number;
    exam_days_count: number;
    event_days_count: number;
    working_override_days_count: number;
    net_working_days: number;
    approved_leave_requests: number;
    pending_leave_requests: number;
    rejected_leave_requests: number;
    total_personal_leave_days: number;
    people_with_leaves_count: number;
    preserved_ocs_slots: number;
    preserved_dpr_tasks: number;
  };
  wing_breakdown: Array<{
    campus_id: number;
    campus_code: string;
    campus_name: string;
    holiday_days: number;
    exam_days: number;
    event_days: number;
    working_overrides: number;
    net_working_days: number;
  }>;
  calendar_days: AcademicCalendarDayItem[];
  sunday_duty_records?: SundayDutyRecord[];
  staff_summary: HolidayLeaveStaffSummaryRow[];
  leave_entries: HolidayLeaveEntryRow[];
  monthly_summary: Array<{
    month: string;
    label: string;
    holiday_days: number;
    exam_days: number;
    personal_leave_days: number;
  }>;
}

export interface SchedulerSubmissionDailyRow {
  schedule_date: string;
  campus_id: number;
  campus_code: string;
  campus_name: string;
  deadline_ist: string;
  submitted_at_ist: string;
  scheduler_name: string;
  slots_count: number;
  status: "EARLY" | "ON_TIME" | "LATE" | "AUTO_ONLY" | "NOT_SUBMITTED" | "HOLIDAY_EXEMPT" | string;
  variance_minutes: number | null;
  variance_label: string;
  post_cutoff_edits_count: number;
}

export interface SchedulerSubmissionWingRow {
  campus_id: number;
  campus_code: string;
  campus_name: string;
  expected: number;
  early_count: number;
  on_time_count: number;
  late_count: number;
  auto_only_count: number;
  not_submitted_count: number;
  holiday_exempt_count: number;
  post_cutoff_edits: number;
  avg_variance_minutes: number;
  on_time_rate_pct: number;
}

export interface SchedulerSubmissionActorRow {
  scheduler_name: string;
  wings: string;
  total_submissions: number;
  early_count: number;
  on_time_count: number;
  late_count: number;
  max_late_minutes: number;
  earliest_minutes: number;
  avg_variance_minutes: number;
  on_time_rate_pct: number;
}

export interface SchedulerSubmissionReport {
  date_from: string;
  date_to: string;
  cutoff_time: string;
  cutoff_label: string;
  no_cap_note: string;
  summary: {
    total_expected: number;
    early_count: number;
    on_time_count: number;
    late_count: number;
    auto_only_count: number;
    not_submitted_count: number;
    holiday_exempt_count: number;
    post_cutoff_edits_count: number;
    avg_variance_minutes: number;
    on_time_rate_pct: number;
  };
  wing_summary: SchedulerSubmissionWingRow[];
  scheduler_summary: SchedulerSubmissionActorRow[];
  daily_rows: SchedulerSubmissionDailyRow[];
}

export interface DspLectureOption {
  id: number;
  week_no: number;
  lecture_no: number;
  lecture_name: string | null;
  topic_name: string | null;
  status: string;
  completion_pct: number;
  planned_minutes: number;
}

export interface UpcomingScheduleDay {
  date: string;
  day_label: string;
  tasks_count: number;
  draft_count: number;
  tasks: (DprTaskItem & { schedule_date: string })[];
}

export interface UpcomingScheduleResponse {
  date_from: string;
  date_to: string;
  total_slots: number;
  truncated?: boolean;
  days: UpcomingScheduleDay[];
}
