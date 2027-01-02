"use client";

import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import {
  BookmarkPlus,
  Check,
  Download,
  Eye,
  FilePenLine,
  Lock,
  Phone,
  Plus,
  Save,
  Send,
  Table2,
  Trash2,
  Upload,
  Users,
} from "lucide-react";
import { InfoHint } from "@/components/InfoHint";
import { NoticeRichEditor, stripHtmlToText } from "@/components/NoticeRichEditor";
import { SideDrawer } from "@/components/SideDrawer";
import {
  apiRequest,
  importDocxNoticeTemplate,
  previewFormalNoticePdf,
  previewStaffNoticePdf,
} from "@/lib/api";
import { shiftDateYmd } from "@/lib/dateIst";
import {
  buildClientNoticeTokens,
  resolveClientNoticeTokens,
  resolveTableTokensClient,
  SafeNoticeHtml,
} from "@/lib/noticeRenderer";
import type {
  AuthUser,
  BootstrapData,
  DprTaskItem,
  NoticeStructuredTable,
  NoticeTargetRole,
  NoticeTemplateItem,
  SelectablePenaltyRuleItem,
  StaffNoticeRecipient,
} from "@/lib/types";

const TARGET_ROLE_OPTIONS: Array<{ value: NoticeTargetRole; label: string; short: string; prefix: string }> = [
  { value: "TEACHER", label: "Teacher (Faculty)", short: "Teachers", prefix: "No./AHO" },
  { value: "FLOOR_INCHARGE", label: "Floor Incharge", short: "Floor Incharge", prefix: "No./AHO-FI" },
  { value: "BUILDING_INCHARGE", label: "Building Incharge", short: "Building Incharge", prefix: "No./AHO-BI" },
  { value: "SCHEDULER", label: "OCS Scheduler", short: "OCS Scheduler", prefix: "No./AHO-OCS" },
  { value: "QA_MANAGER", label: "Q & A Manager", short: "Q & A Manager", prefix: "No./AHO-QA" },
];

export interface DprNoticeSeedContext {
  batch_name?: string;
  slot_window?: string;
  start_time_12h?: string;
  end_time_12h?: string;
  late_minutes?: string;
}

function to12Hour(hhmm: string): string {
  const [hStr, mStr] = hhmm.slice(0, 5).split(":");
  const h = Number(hStr || 0);
  const m = mStr || "00";
  const ampm = h >= 12 ? "PM" : "AM";
  const hr12 = h % 12 === 0 ? 12 : h % 12;
  return `${hr12}:${m} ${ampm}`;
}

function computeLateMinutes(startTime: string, actualIn: string | null | undefined): number {
  if (!actualIn) return 0;
  const [sh, sm] = startTime.slice(0, 5).split(":").map(Number);
  const [ah, am] = actualIn.slice(0, 5).split(":").map(Number);
  if (Number.isNaN(sh) || Number.isNaN(sm) || Number.isNaN(ah) || Number.isNaN(am)) return 0;
  return Math.max(0, ah * 60 + am - (sh * 60 + sm));
}

export interface QuestionPaperNoticePrefill {
  taskId: number;
  templateSlug?: string;
  title?: string;
  bodyHtml?: string;
  actionRequired?: string;
  batchLabel?: string;
  penaltyRuleCode?: string;
  paperNoticeScope?: "CORRECTION" | "DELAY";
  paperTitle?: string;
  correctionCount?: number;
  correctionNote?: string;
  alreadyLoggedPenaltyPoints?: number | null;
  category?: "NOTICE" | "COMPLAINT" | "COMPLIANCE_WARNING" | "CUSTOM";
  severity?: "INFO" | "WARNING" | "URGENT";
}

export function NoticeStudioDrawer({
  open,
  onClose,
  meta,
  user,
  defaultDate,
  presetFacultyId,
  presetStaffUserId,
  initialTemplateId,
  initialTargetRole,
  paperPrefill,
  dprTasks = [],
  zIndexClass = "z-50",
  onIssued,
  onTemplatesChanged,
}: {
  open: boolean;
  onClose: () => void;
  meta: BootstrapData | null;
  user: AuthUser;
  defaultDate: string;
  presetFacultyId?: number;
  presetStaffUserId?: number;
  initialTemplateId?: number | null;
  initialTargetRole?: NoticeTargetRole;
  paperPrefill?: QuestionPaperNoticePrefill | null;
  dprTasks?: DprTaskItem[];
  zIndexClass?: string;
  onIssued: (message: string) => Promise<void> | void;
  onTemplatesChanged?: () => Promise<void> | void;
}) {
  return (
    <SideDrawer
      open={open}
      onClose={onClose}
      title="Official Custom Notice & Template Studio"
      subtitle="Select role (Teacher, Floor Incharge, Building Incharge, OCS Scheduler), edit or save reusable PCP/.docx formats, preview A4 PDF & file"
      widthClass="max-w-full sm:max-w-[94vw] 2xl:max-w-[1600px]"
      zIndexClass={zIndexClass}
    >
      {open ? (
        <NoticeStudioDrawerBody
          key={`${presetFacultyId || "any"}-${presetStaffUserId || "any"}-${initialTargetRole || "TEACHER"}-${initialTemplateId || "blank"}-${paperPrefill?.taskId || "none"}-${paperPrefill?.paperNoticeScope || ""}-${paperPrefill?.templateSlug || ""}-${paperPrefill?.penaltyRuleCode || ""}-${paperPrefill?.correctionCount || ""}-${paperPrefill?.correctionNote || ""}-${paperPrefill?.alreadyLoggedPenaltyPoints ?? ""}-${defaultDate}`}
          onClose={onClose}
          meta={meta}
          user={user}
          defaultDate={defaultDate}
          presetFacultyId={presetFacultyId}
          presetStaffUserId={presetStaffUserId}
          initialTemplateId={initialTemplateId}
          initialTargetRole={initialTargetRole}
          paperPrefill={paperPrefill}
          dprTasks={dprTasks}
          onIssued={onIssued}
          onTemplatesChanged={onTemplatesChanged}
        />
      ) : null}
    </SideDrawer>
  );
}

function NoticeStudioDrawerBody({
  onClose,
  meta,
  user,
  defaultDate,
  presetFacultyId,
  presetStaffUserId,
  initialTemplateId,
  initialTargetRole,
  paperPrefill,
  dprTasks = [],
  onIssued,
  onTemplatesChanged,
}: {
  onClose: () => void;
  meta: BootstrapData | null;
  user: AuthUser;
  defaultDate: string;
  presetFacultyId?: number;
  presetStaffUserId?: number;
  initialTemplateId?: number | null;
  initialTargetRole?: NoticeTargetRole;
  paperPrefill?: QuestionPaperNoticePrefill | null;
  dprTasks?: DprTaskItem[];
  onIssued: (message: string) => Promise<void> | void;
  onTemplatesChanged?: () => Promise<void> | void;
}) {
  const facultyList = useMemo(() => meta?.faculty || [], [meta?.faculty]);
  const [targetRole, setTargetRole] = useState<NoticeTargetRole>(
    presetFacultyId ? "TEACHER" : (initialTargetRole || "TEACHER")
  );
  const isStaffMode = targetRole !== "TEACHER";
  const [staffList, setStaffList] = useState<StaffNoticeRecipient[]>([]);
  const [staffRecipientId, setStaffRecipientId] = useState<string>(
    presetStaffUserId ? String(presetStaffUserId) : ""
  );
  const [staffRecipientIds, setStaffRecipientIds] = useState<number[]>([]);
  const [templates, setTemplates] = useState<NoticeTemplateItem[]>([]);
  const [penaltyRules, setPenaltyRules] = useState<SelectablePenaltyRuleItem[]>([]);
  const [staffPenaltyRules, setStaffPenaltyRules] = useState<
    Array<{ id: number; code: string; name: string; target_role: string; default_points: number; is_active: boolean }>
  >([]);
  const [staffFaultRuleId, setStaffFaultRuleId] = useState<string>("");
  const canManageStaffFaults = Boolean(
    user.is_super_admin || user.role === "ADMIN_HEAD" || user.role === "ACADEMIC_HEAD"
  );
  const [loadingTpl, setLoadingTpl] = useState(true);
  const [selectedTemplateId, setSelectedTemplateId] = useState<string>("");

  const [applyFaultPoints, setApplyFaultPoints] = useState(false);
  const [penaltyRuleId, setPenaltyRuleId] = useState<string>("");
  const [faultQuantity, setFaultQuantity] = useState<string>("1");
  const [faultPointsOverride, setFaultPointsOverride] = useState<string>("");
  const [customFaultName, setCustomFaultName] = useState<string>("");

  const isLockedRecipient = Boolean(presetFacultyId);
  const initialFacultyId = presetFacultyId
    ? String(presetFacultyId)
    : facultyList[0]
      ? String(facultyList[0].id)
      : "";

  const [multiMode, setMultiMode] = useState(false);
  const [facultyId, setFacultyId] = useState(initialFacultyId);
  const [facultyIds, setFacultyIds] = useState<number[]>(() =>
    initialFacultyId ? [Number(initialFacultyId)] : []
  );
  const [facSearch, setFacSearch] = useState("");

  const effectiveMultiMode = !isLockedRecipient && multiMode;
  const effectiveFacultyId = isLockedRecipient ? String(presetFacultyId) : facultyId;

  const [noticeDate, setNoticeDate] = useState(defaultDate);
  const [wingCampusId, setWingCampusId] = useState<string>(() => {
    if (user.wing_restricted_campus_id) return String(user.wing_restricted_campus_id);
    const presetFac = presetFacultyId ? facultyList.find((f) => f.id === presetFacultyId) : null;
    if (presetFac?.home_campus_id) return String(presetFac.home_campus_id);
    const firstFac = facultyList[0];
    if (firstFac?.home_campus_id) return String(firstFac.home_campus_id);
    return meta?.campuses?.[0] ? String(meta.campuses[0].id) : "";
  });
  const selectedWingCampus = useMemo(
    () => (meta?.campuses || []).find((c) => String(c.id) === wingCampusId) || null,
    [meta?.campuses, wingCampusId]
  );

  const [category, setCategory] = useState<"NOTICE" | "COMPLAINT" | "COMPLIANCE_WARNING" | "CUSTOM">(
    "NOTICE"
  );
  const [customTypeLabel, setCustomTypeLabel] = useState("");
  const [severity, setSeverity] = useState<"INFO" | "WARNING" | "URGENT">("WARNING");
  const [refMeta, setRefMeta] = useState<{
    reference_no: string;
    existing_active_count: number;
    next_sequence: number;
    wing_active_count: number;
    campus_code: string;
  } | null>(null);
  const [loadingRefMeta, setLoadingRefMeta] = useState(false);
  const [title, setTitle] = useState("");
  const [salutation, setSalutation] = useState("Dear {{faculty_name}},");
  const [bodyHtml, setBodyHtml] = useState("<p></p>");
  const [hasTable, setHasTable] = useState(false);
  const [tableData, setTableData] = useState<NoticeStructuredTable>({
    columns: ["S.No.", "Subject", "Class", "Exam Date", "Q.Number", "In Answer key", "Final Decision"],
    rows: [["1.", "{{subject}}", "{{batch_name}}", "{{notice_date_slash}}", "120", "1", "2"]],
  });
  const [actionRequired, setActionRequired] = useState("");
  const [replyDueDate, setReplyDueDate] = useState(() => shiftDateYmd(defaultDate, 2));
  const [ccLine, setCcLine] = useState("Academic Head / HOD");
  const [signatoryLine, setSignatoryLine] = useState("{{ah_name}}");
  const [signatoryDesignation, setSignatoryDesignation] = useState("Academic Head ({{campus_code}}) Campus");
  const [contactLine, setContactLine] = useState("{{wing_website}} · {{wing_email}}");
  const [ahContactName, setAhContactName] = useState("{{ah_name}}");
  const [ahContactPhone, setAhContactPhone] = useState("{{ah_phone}}");

  const [sendEmail, setSendEmail] = useState(true);
  const [sendPush, setSendPush] = useState(true);
  const [includeDailyReportPdf, setIncludeDailyReportPdf] = useState(false);

  const [ctxBatchName, setCtxBatchName] = useState(() => {
    const firstClass = dprTasks.find((t) => t.batch_display);
    return firstClass?.batch_display || "";
  });
  const [ctxSlotWindow, setCtxSlotWindow] = useState(() => {
    const dcTask = dprTasks.find((t) => t.task_type === "DOUBT_CLEARING") || dprTasks[0];
    return dcTask ? `${to12Hour(dcTask.start_time)} - ${to12Hour(dcTask.end_time)}` : "09:00 AM - 11:00 AM";
  });
  const [ctxStart12h, setCtxStart12h] = useState(() => {
    const dcTask = dprTasks.find((t) => t.task_type === "DOUBT_CLEARING") || dprTasks[0];
    return dcTask ? to12Hour(dcTask.start_time) : "1:00 PM";
  });
  const [ctxEnd12h, setCtxEnd12h] = useState(() => {
    const dcTask = dprTasks.find((t) => t.task_type === "DOUBT_CLEARING") || dprTasks[0];
    return dcTask ? to12Hour(dcTask.end_time) : "3:00 PM";
  });
  const [ctxLateMinutes, setCtxLateMinutes] = useState(() => {
    const lateTask = dprTasks.find(
      (t) => computeLateMinutes(t.start_time, t.monitoring_log?.actual_in_time) > 0
    );
    return lateTask
      ? String(computeLateMinutes(lateTask.start_time, lateTask.monitoring_log?.actual_in_time))
      : "15";
  });

  // Save Format & .docx Import state
  const docxInputRef = useRef<HTMLInputElement | null>(null);
  const [importingDocx, setImportingDocx] = useState(false);
  const [saveFmtOpen, setSaveFmtOpen] = useState(false);
  const [fmtName, setFmtName] = useState("");
  const [fmtGlobal, setFmtGlobal] = useState(Boolean(user.is_super_admin));
  const [savingFmt, setSavingFmt] = useState(false);

  const [mobileTab, setMobileTab] = useState<"compose" | "preview">("compose");
  const [previewBusy, setPreviewBusy] = useState(false);
  const [sending, setSending] = useState(false);
  const [errMsg, setErrMsg] = useState<string | null>(null);
  const [okMsg, setOkMsg] = useState<string | null>(null);

  const resetToBlankCustom = useCallback((roleOverride?: NoticeTargetRole) => {
    const r = roleOverride ?? targetRole;
    setSelectedTemplateId("");
    setCategory("CUSTOM");
    setCustomTypeLabel("Custom Circular");
    setSeverity("INFO");
    setApplyFaultPoints(false);
    setPenaltyRuleId("");
    setStaffFaultRuleId("");
    setFaultQuantity("1");
    setFaultPointsOverride("");
    setCustomFaultName("");
    setTitle("");
    setSalutation(r === "TEACHER" ? "Dear {{faculty_name}}," : "Dear {{recipient_name}},");
    setBodyHtml("<p></p>");
    setHasTable(false);
    setActionRequired("");
    setOkMsg("Blank Custom Notice mode ready.");
    setErrMsg(null);
  }, [targetRole]);

  const applyTemplate = useCallback((tpl: NoticeTemplateItem) => {
    setSelectedTemplateId(String(tpl.id));
    const catUpper = (tpl.category || "NOTICE").toUpperCase();
    setCategory(
      catUpper === "COMPLAINT" || catUpper === "COMPLIANCE_WARNING" || catUpper === "CUSTOM"
        ? (catUpper as "COMPLAINT" | "COMPLIANCE_WARNING" | "CUSTOM")
        : "NOTICE"
    );
    setCustomTypeLabel(tpl.custom_type_label || "");
    setSeverity(tpl.severity || "INFO");
    setTitle(tpl.default_subject || "");
    setSalutation(tpl.default_salutation || "Dear {{faculty_name}},");
    setBodyHtml(tpl.body_html || "<p></p>");
    if (tpl.penalty_rule_id && tpl.apply_fault_points !== false) {
      setApplyFaultPoints(true);
      setPenaltyRuleId(String(tpl.penalty_rule_id));
      setFaultQuantity(String(tpl.default_fault_quantity || 1));
      setFaultPointsOverride(
        tpl.penalty_rule?.default_points ? String(tpl.penalty_rule.default_points) : ""
      );
      setCustomFaultName("");
    } else {
      setApplyFaultPoints(false);
      setPenaltyRuleId(tpl.penalty_rule_id ? String(tpl.penalty_rule_id) : "");
      setFaultQuantity(String(tpl.default_fault_quantity || 1));
      setFaultPointsOverride("");
      setCustomFaultName("");
    }
    if (tpl.structured_table_json && tpl.structured_table_json.columns?.length) {
      setHasTable(true);
      setTableData({
        columns: [...tpl.structured_table_json.columns],
        rows: (tpl.structured_table_json.rows || []).map((r) => [...r]),
      });
    } else {
      setHasTable(false);
    }
    setActionRequired(tpl.default_action_note || "");
    setCcLine(tpl.default_cc || "");
    setSignatoryLine(tpl.default_signatory || "{{ah_name}}");
    setSignatoryDesignation(tpl.default_designation || "Academic Head ({{campus_code}}) Campus");
    const rawContact = tpl.default_contact_line || "";
    setContactLine(
      rawContact && !rawContact.includes("9610-44-7938")
        ? rawContact
        : "{{wing_website}} · {{wing_email}}"
    );
    setOkMsg(`Loaded format: ${tpl.name}`);
    setErrMsg(null);
  }, []);

  const loadTemplates = useCallback(async (roleOverride?: NoticeTargetRole) => {
    const r = roleOverride ?? targetRole;
    setLoadingTpl(true);
    try {
      const [res, rulesRes, staffRulesRes] = await Promise.all([
        apiRequest<{ success: boolean; data: NoticeTemplateItem[] }>(
          `/admin/notice-templates?target_role=${encodeURIComponent(r)}`
        ),
        r === "TEACHER"
          ? apiRequest<{ success: boolean; data: SelectablePenaltyRuleItem[] }>(
              "/governance/penalty-rules/selectable"
            ).catch(() => ({ success: false, data: [] as SelectablePenaltyRuleItem[] }))
          : Promise.resolve({ success: true, data: [] as SelectablePenaltyRuleItem[] }),
        r !== "TEACHER" && canManageStaffFaults
          ? apiRequest<{
              success: boolean;
              data: Array<{ id: number; code: string; name: string; target_role: string; default_points: number; is_active: boolean }>;
            }>(`/governance/staff-penalty-rules?target_role=${encodeURIComponent(r)}`).catch(() => ({
              success: false,
              data: [] as Array<{ id: number; code: string; name: string; target_role: string; default_points: number; is_active: boolean }>,
            }))
          : Promise.resolve({
              success: true,
              data: [] as Array<{ id: number; code: string; name: string; target_role: string; default_points: number; is_active: boolean }>,
            }),
      ]);
      setTemplates(res.data || []);
      if (r === "TEACHER") {
        setPenaltyRules(rulesRes.data || []);
      } else {
        setStaffPenaltyRules((staffRulesRes.data || []).filter((sr) => sr.is_active));
      }
    } catch {
      setTemplates([]);
    } finally {
      setLoadingTpl(false);
    }
  }, [targetRole, canManageStaffFaults]);

  useEffect(() => {
    if (presetFacultyId) return;
    let cancelled = false;
    void apiRequest<{ success: boolean; data: StaffNoticeRecipient[] }>("/admin/staff-notice-recipients")
      .then((res) => {
        if (!cancelled) setStaffList(res.data || []);
      })
      .catch(() => {
        if (!cancelled) setStaffList([]);
      });
    return () => {
      cancelled = true;
    };
  }, [presetFacultyId]);

  const roleFilteredStaff = useMemo(() => {
    if (!isStaffMode) return [];
    return staffList.filter((s) => s.role === targetRole);
  }, [staffList, targetRole, isStaffMode]);

  const activeStaffRecipient = useMemo(() => {
    if (!isStaffMode) return null;
    const idNum = effectiveMultiMode ? staffRecipientIds[0] : Number(staffRecipientId);
    return (
      roleFilteredStaff.find((s) => s.id === idNum) ||
      roleFilteredStaff[0] ||
      null
    );
  }, [isStaffMode, roleFilteredStaff, effectiveMultiMode, staffRecipientId, staffRecipientIds]);

  const handleTargetRoleSwitch = useCallback((nextRole: NoticeTargetRole) => {
    if (isLockedRecipient || nextRole === targetRole) return;
    setTargetRole(nextRole);
    setSelectedTemplateId("");
    setStaffRecipientId("");
    setStaffRecipientIds([]);
    setFacSearch("");
    setApplyFaultPoints(false);
    setPenaltyRuleId("");
    setFaultPointsOverride("");
    setCustomFaultName("");
    setIncludeDailyReportPdf(false);
    setSalutation(nextRole === "TEACHER" ? "Dear {{faculty_name}}," : "Dear {{recipient_name}},");
    setOkMsg(`Switched to ${TARGET_ROLE_OPTIONS.find((o) => o.value === nextRole)?.label || nextRole} notices.`);
    setErrMsg(null);
  }, [isLockedRecipient, targetRole]);

  useEffect(() => {
    let cancelled = false;
    Promise.resolve().then(() => {
      if (!cancelled) setLoadingTpl(true);
    });
    void Promise.all([
      apiRequest<{ success: boolean; data: NoticeTemplateItem[] }>(
        `/admin/notice-templates?target_role=${encodeURIComponent(targetRole)}`
      ),
      targetRole === "TEACHER"
        ? apiRequest<{ success: boolean; data: SelectablePenaltyRuleItem[] }>(
            "/governance/penalty-rules/selectable"
          ).catch(() => ({ success: false, data: [] as SelectablePenaltyRuleItem[] }))
        : Promise.resolve({ success: true, data: [] as SelectablePenaltyRuleItem[] }),
    ])
      .then(([res, rulesRes]) => {
        if (cancelled) return;
        const list = res.data || [];
        const rulesList = rulesRes.data || [];
        setTemplates(list);
        if (targetRole === "TEACHER") setPenaltyRules(rulesList);
        let matchedTemplateBody = "";
        if (initialTemplateId) {
          const match = list.find((t) => t.id === initialTemplateId);
          if (match) {
            matchedTemplateBody = match.body_html || "";
            applyTemplate(match);
          }
        } else if (targetRole === "TEACHER" && paperPrefill?.templateSlug) {
          const slugMatch = list.find((t) => t.slug === paperPrefill.templateSlug);
          if (slugMatch) {
            matchedTemplateBody = slugMatch.body_html || "";
            applyTemplate(slugMatch);
          }
        }
        if (targetRole === "TEACHER" && paperPrefill) {
          if (paperPrefill.category) setCategory(paperPrefill.category);
          if (paperPrefill.severity) setSeverity(paperPrefill.severity);
          if (paperPrefill.title) setTitle(paperPrefill.title);
          if (paperPrefill.bodyHtml) {
            setBodyHtml(paperPrefill.bodyHtml);
          } else if (
            paperPrefill.templateSlug === "pcp-question-paper-correction" &&
            (paperPrefill.correctionCount || paperPrefill.correctionNote || paperPrefill.paperTitle)
          ) {
            const esc = (s: string) =>
              s
                .replace(/&/g, "&amp;")
                .replace(/</g, "&lt;")
                .replace(/>/g, "&gt;")
                .replace(/"/g, "&quot;");
            const parts: string[] = [];
            if (paperPrefill.paperTitle) {
              parts.push(`<strong>Paper:</strong> ${esc(paperPrefill.paperTitle)}`);
            }
            if (paperPrefill.correctionCount && paperPrefill.correctionCount > 0) {
              parts.push(`<strong>Total Corrections:</strong> ${paperPrefill.correctionCount}`);
            }
            if (paperPrefill.correctionNote) {
              parts.push(`<strong>Details:</strong> ${esc(paperPrefill.correctionNote)}`);
            }
            if (parts.length > 0) {
              const summaryP = `<p>${parts.join(" &middot; ")}</p>`;
              setBodyHtml(matchedTemplateBody ? `${matchedTemplateBody}\n${summaryP}` : summaryP);
            }
          }
          if (paperPrefill.actionRequired) setActionRequired(paperPrefill.actionRequired);
          if (paperPrefill.batchLabel) setCtxBatchName(paperPrefill.batchLabel);

          const alreadyLogged =
            paperPrefill.alreadyLoggedPenaltyPoints !== null &&
            paperPrefill.alreadyLoggedPenaltyPoints !== undefined;
          const derivedCorrectionQty =
            paperPrefill.correctionCount && paperPrefill.correctionCount > 0
              ? paperPrefill.correctionCount
              : paperPrefill.penaltyRuleCode === "PAPER_CORRECTION_5_PLUS"
                ? 5
                : paperPrefill.penaltyRuleCode === "PAPER_CORRECTION_4"
                  ? 4
                  : paperPrefill.penaltyRuleCode === "PAPER_CORRECTION_3"
                    ? 3
                    : paperPrefill.penaltyRuleCode === "PAPER_CORRECTION_2"
                      ? 2
                      : 1;

          if (paperPrefill.penaltyRuleCode) {
            const ruleMatch = rulesList.find((r) => r.code === paperPrefill.penaltyRuleCode);
            if (ruleMatch) {
              setPenaltyRuleId(String(ruleMatch.id));
              setFaultQuantity(String(derivedCorrectionQty));
              setFaultPointsOverride(
                ruleMatch.code.startsWith("PAPER_CORRECTION") ? "" : String(ruleMatch.default_points)
              );
            }
          }
          // Always suppress duplicate fault-point queuing when an entry is already logged, even if rules fetch fails.
          if (alreadyLogged) {
            setApplyFaultPoints(false);
          } else if (paperPrefill.penaltyRuleCode && rulesList.some((r) => r.code === paperPrefill.penaltyRuleCode)) {
            setApplyFaultPoints(true);
          }
        }
      })
      .catch(() => {
        if (!cancelled) setTemplates([]);
      })
      .finally(() => {
        if (!cancelled) setLoadingTpl(false);
      });
    return () => {
      cancelled = true;
    };
  }, [targetRole, initialTemplateId, paperPrefill, applyTemplate]);

  const activeFaculty = useMemo(() => {
    if (isStaffMode) return null;
    const idNum = effectiveMultiMode ? facultyIds[0] : Number(effectiveFacultyId);
    return facultyList.find((f) => f.id === idNum) || (isLockedRecipient ? null : facultyList[0] || null);
  }, [isStaffMode, facultyList, effectiveMultiMode, effectiveFacultyId, facultyIds, isLockedRecipient]);

  useEffect(() => {
    let cancelled = false;
    if (isStaffMode) {
      const uidForQuery = effectiveMultiMode ? "" : activeStaffRecipient?.id ? String(activeStaffRecipient.id) : "";
      if (effectiveMultiMode || (!uidForQuery && !wingCampusId)) {
        Promise.resolve().then(() => {
          if (cancelled) return;
          setRefMeta(null);
          setLoadingRefMeta(false);
        });
        return () => {
          cancelled = true;
        };
      }
      const params = new URLSearchParams();
      params.set("recipient_role", targetRole);
      if (uidForQuery) params.set("recipient_user_id", uidForQuery);
      if (wingCampusId) params.set("campus_id", wingCampusId);
      if (selectedTemplateId) params.set("template_id", selectedTemplateId);
      Promise.resolve()
        .then(() => {
          if (!cancelled) setLoadingRefMeta(true);
          return apiRequest<{
            success: boolean;
            data: {
              reference_no: string;
              existing_active_count: number;
              next_sequence: number;
              wing_active_count: number;
              campus_code: string;
            };
          }>(`/admin/staff-notices/next-reference?${params.toString()}`);
        })
        .then((res) => {
          if (!cancelled) setRefMeta(res.data);
        })
        .catch(() => {
          if (!cancelled) setRefMeta(null);
        })
        .finally(() => {
          if (!cancelled) setLoadingRefMeta(false);
        });
      return () => {
        cancelled = true;
      };
    }

    const facIdForQuery = effectiveMultiMode ? "" : activeFaculty?.id ? String(activeFaculty.id) : "";
    if (effectiveMultiMode || (!facIdForQuery && !wingCampusId)) {
      Promise.resolve().then(() => {
        if (cancelled) return;
        setRefMeta(null);
        setLoadingRefMeta(false);
      });
      return () => {
        cancelled = true;
      };
    }

    const params = new URLSearchParams();
    if (facIdForQuery) params.set("faculty_id", facIdForQuery);
    if (wingCampusId) params.set("campus_id", wingCampusId);
    if (selectedTemplateId) params.set("template_id", selectedTemplateId);
    if (noticeDate) params.set("notice_date", noticeDate);

    Promise.resolve()
      .then(() => {
        if (!cancelled) setLoadingRefMeta(true);
        return apiRequest<{
          success: boolean;
          data: {
            reference_no: string;
            existing_active_count: number;
            next_sequence: number;
            wing_active_count: number;
            campus_code: string;
          };
        }>(`/admin/notices/next-reference?${params.toString()}`);
      })
      .then((res) => {
        if (cancelled) return;
        setRefMeta(res.data);
      })
      .catch(() => {
        if (!cancelled) setRefMeta(null);
      })
      .finally(() => {
        if (!cancelled) setLoadingRefMeta(false);
      });

    return () => {
      cancelled = true;
    };
  }, [isStaffMode, targetRole, effectiveMultiMode, activeStaffRecipient?.id, activeFaculty?.id, wingCampusId, selectedTemplateId, noticeDate]);

  const tokenMap = useMemo(
    () =>
      buildClientNoticeTokens({
        faculty: activeFaculty,
        staffRecipient: activeStaffRecipient,
        campuses: meta?.campuses,
        wingCampus: selectedWingCampus,
        issuer: user,
        noticeDate,
        signatoryDesignation,
        batchName: ctxBatchName,
        slotWindow: ctxSlotWindow,
        startTime12h: ctxStart12h,
        endTime12h: ctxEnd12h,
        lateMinutes: ctxLateMinutes,
      }),
    [
      activeFaculty,
      activeStaffRecipient,
      meta?.campuses,
      selectedWingCampus,
      user,
      noticeDate,
      signatoryDesignation,
      ctxBatchName,
      ctxSlotWindow,
      ctxStart12h,
      ctxEnd12h,
      ctxLateMinutes,
    ]
  );

  const previewTitle = useMemo(() => resolveClientNoticeTokens(title, tokenMap), [title, tokenMap]);
  const previewSalutation = useMemo(
    () => resolveClientNoticeTokens(salutation, tokenMap),
    [salutation, tokenMap]
  );
  const previewBodyHtml = useMemo(
    () => resolveClientNoticeTokens(bodyHtml, tokenMap),
    [bodyHtml, tokenMap]
  );
  const previewTable = useMemo(
    () => (hasTable ? resolveTableTokensClient(tableData, tokenMap) : null),
    [hasTable, tableData, tokenMap]
  );
  const previewAction = useMemo(
    () => resolveClientNoticeTokens(actionRequired, tokenMap),
    [actionRequired, tokenMap]
  );
  const previewCc = useMemo(() => resolveClientNoticeTokens(ccLine, tokenMap), [ccLine, tokenMap]);
  const previewSignatory = useMemo(
    () => resolveClientNoticeTokens(signatoryLine, tokenMap),
    [signatoryLine, tokenMap]
  );
  const previewDesig = useMemo(
    () => resolveClientNoticeTokens(signatoryDesignation, tokenMap),
    [signatoryDesignation, tokenMap]
  );
  const previewContact = useMemo(
    () => resolveClientNoticeTokens(contactLine, tokenMap),
    [contactLine, tokenMap]
  );
  const previewAhName = useMemo(
    () => resolveClientNoticeTokens(ahContactName, tokenMap),
    [ahContactName, tokenMap]
  );
  const previewAhPhone = useMemo(
    () => resolveClientNoticeTokens(ahContactPhone, tokenMap),
    [ahContactPhone, tokenMap]
  );

  const selectedPenaltyRule = useMemo(
    () => penaltyRules.find((r) => String(r.id) === penaltyRuleId) || null,
    [penaltyRules, penaltyRuleId]
  );
  const safeFaultQty = Math.max(1, Math.min(100, Number(faultQuantity) || 1));
  const isPaperCorrectionRule = Boolean(selectedPenaltyRule?.code?.startsWith("PAPER_CORRECTION"));
  const resolvedPaperTierRule = useMemo(() => {
    if (!isPaperCorrectionRule) return null;
    const targetCode =
      safeFaultQty >= 5
        ? "PAPER_CORRECTION_5_PLUS"
        : safeFaultQty === 4
          ? "PAPER_CORRECTION_4"
          : safeFaultQty === 3
            ? "PAPER_CORRECTION_3"
            : safeFaultQty === 2
              ? "PAPER_CORRECTION_2"
              : "PAPER_CORRECTION";
    return penaltyRules.find((r) => r.code === targetCode) || selectedPenaltyRule;
  }, [isPaperCorrectionRule, safeFaultQty, penaltyRules, selectedPenaltyRule]);
  const effectiveFaultRule = resolvedPaperTierRule || selectedPenaltyRule;
  const isManualOverrideActive =
    !isPaperCorrectionRule && faultPointsOverride.trim() !== "";
  const resolvedFaultUnitPts = isPaperCorrectionRule
    ? resolvedPaperTierRule?.default_points || selectedPenaltyRule?.default_points || 2
    : isManualOverrideActive
      ? Math.max(1, Math.min(50, Number(faultPointsOverride) || 1))
      : selectedPenaltyRule?.default_points || 1;
  const resolvedFaultTotalPts =
    applyFaultPoints && (effectiveFaultRule || customFaultName.trim() !== "")
      ? isPaperCorrectionRule
        ? resolvedFaultUnitPts
        : resolvedFaultUnitPts * safeFaultQty
      : 0;

  function buildSubmitPayload() {
    const plain = stripHtmlToText(bodyHtml);
    if (isStaffMode) {
      const chosenStaffIds = effectiveMultiMode
        ? staffRecipientIds
        : activeStaffRecipient
          ? [activeStaffRecipient.id]
          : [];

      return {
        ...(effectiveMultiMode
          ? { recipient_user_ids: chosenStaffIds }
          : { recipient_user_id: chosenStaffIds[0] }),
        campus_id: wingCampusId ? Number(wingCampusId) : undefined,
        building_id: activeStaffRecipient?.building_id ?? undefined,
        notice_date: noticeDate,
        template_id: selectedTemplateId ? Number(selectedTemplateId) : undefined,
        category,
        custom_type_label: customTypeLabel.trim() || undefined,
        severity,
        title: title.trim(),
        salutation: salutation.trim() || undefined,
        message: plain,
        body_html: bodyHtml,
        structured_table_json: hasTable ? tableData : null,
        action_required: actionRequired.trim() || undefined,
        reply_due_date: replyDueDate || undefined,
        cc_line: ccLine.trim() || undefined,
        signatory_line: signatoryLine.trim() || undefined,
        signatory_designation: signatoryDesignation.trim() || undefined,
        contact_line: contactLine.trim() || undefined,
        ah_contact_name: ahContactName.trim() || undefined,
        ah_contact_phone: ahContactPhone.trim() || undefined,
        send_email: sendEmail,
        send_push: sendPush,
        ...(canManageStaffFaults && applyFaultPoints && (staffFaultRuleId || customFaultName.trim() !== "")
          ? {
              apply_fault_points: true,
              staff_penalty_rule_id: staffFaultRuleId ? Number(staffFaultRuleId) : undefined,
              fault_quantity: safeFaultQty,
              fault_points_override: faultPointsOverride.trim() !== "" ? Math.max(1, Math.min(50, Number(faultPointsOverride) || 1)) : undefined,
              custom_fault_name: !staffFaultRuleId && customFaultName.trim() !== "" ? customFaultName.trim() : undefined,
            }
          : {}),
        context: {
          batch_name: ctxBatchName.trim() || undefined,
          slot_window: ctxSlotWindow.trim() || undefined,
          start_time_12h: ctxStart12h.trim() || undefined,
          end_time_12h: ctxEnd12h.trim() || undefined,
          late_minutes: ctxLateMinutes.trim() || undefined,
          building_name: tokenMap["{{building_name}}"],
          assigned_floor: tokenMap["{{assigned_floor}}"],
        },
      };
    }

    const chosenIds = effectiveMultiMode
      ? facultyIds
      : effectiveFacultyId
        ? [Number(effectiveFacultyId)]
        : [];

    return {
      ...(effectiveMultiMode ? { faculty_ids: chosenIds } : { faculty_id: chosenIds[0] }),
      campus_id: wingCampusId ? Number(wingCampusId) : undefined,
      notice_date: noticeDate,
      template_id: selectedTemplateId ? Number(selectedTemplateId) : undefined,
      category,
      custom_type_label: customTypeLabel.trim() || undefined,
      severity,
      title: title.trim(),
      salutation: salutation.trim() || undefined,
      message: plain,
      body_html: bodyHtml,
      structured_table_json: hasTable ? tableData : null,
      action_required: actionRequired.trim() || undefined,
      reply_due_date: replyDueDate || undefined,
      cc_line: ccLine.trim() || undefined,
      signatory_line: signatoryLine.trim() || undefined,
      signatory_designation: signatoryDesignation.trim() || undefined,
      contact_line: contactLine.trim() || undefined,
      ah_contact_name: ahContactName.trim() || undefined,
      ah_contact_phone: ahContactPhone.trim() || undefined,
      apply_fault_points: applyFaultPoints && Boolean(effectiveFaultRule || customFaultName.trim()),
      penalty_rule_id: applyFaultPoints && effectiveFaultRule ? Number(effectiveFaultRule.id) : null,
      fault_quantity: applyFaultPoints ? safeFaultQty : undefined,
      fault_points_override:
        applyFaultPoints && isManualOverrideActive ? resolvedFaultUnitPts : undefined,
      custom_fault_name:
        applyFaultPoints && !penaltyRuleId && customFaultName.trim() !== ""
          ? customFaultName.trim()
          : undefined,
      send_email: sendEmail,
      send_push: sendPush,
      include_daily_report_pdf: includeDailyReportPdf,
      ...(paperPrefill?.taskId ? { question_paper_task_id: paperPrefill.taskId } : {}),
      ...(paperPrefill?.paperNoticeScope
        ? { question_paper_notice_type: paperPrefill.paperNoticeScope }
        : {}),
      context: {
        batch_name: ctxBatchName.trim() || undefined,
        slot_window: ctxSlotWindow.trim() || undefined,
        start_time_12h: ctxStart12h.trim() || undefined,
        end_time_12h: ctxEnd12h.trim() || undefined,
        late_minutes: ctxLateMinutes.trim() || undefined,
      },
    };
  }

  async function handleSaveTemplate(mode: "create" | "update") {
    setErrMsg(null);
    setOkMsg(null);
    const plain = stripHtmlToText(bodyHtml);
    if (!title.trim() || !plain) {
      setErrMsg("Subject and Notice Body are required before saving a format.");
      return;
    }
    const tplName =
      mode === "create"
        ? fmtName.trim()
        : templates.find((t) => String(t.id) === selectedTemplateId)?.name || fmtName.trim();
    if (!tplName) {
      setErrMsg("Enter a template format name.");
      return;
    }

    const roleMeta = TARGET_ROLE_OPTIONS.find((o) => o.value === targetRole);
    setSavingFmt(true);
    try {
      const tplPayload = {
        target_role: targetRole,
        name: tplName,
        category: category === "NOTICE" || category === "COMPLAINT" || category === "COMPLIANCE_WARNING" ? category : "CUSTOM",
        custom_type_label: customTypeLabel.trim() || null,
        severity,
        penalty_rule_id: !isStaffMode && penaltyRuleId ? Number(penaltyRuleId) : null,
        apply_fault_points: !isStaffMode && applyFaultPoints && Boolean(penaltyRuleId),
        default_fault_quantity: safeFaultQty,
        reference_prefix: `${roleMeta?.prefix || "No./AHO"}/`,
        default_subject: title.trim(),
        default_salutation:
          salutation.trim() || (isStaffMode ? "Dear {{recipient_name}}," : "Dear {{faculty_name}},"),
        body_html: bodyHtml,
        structured_table_json: hasTable ? tableData : null,
        default_action_note: actionRequired.trim() || null,
        default_cc: ccLine.trim() || null,
        default_signatory: signatoryLine.trim() || "{{issuer_name}}",
        default_designation: signatoryDesignation.trim() || "Academic Head ({{campus_code}}) Campus",
        default_contact_line: contactLine.trim() || null,
        campus_id:
          user.wing_restricted_campus_id ??
          (fmtGlobal
            ? null
            : isStaffMode
              ? activeStaffRecipient?.campus_id ?? null
              : activeFaculty?.home_campus_id ?? null),
      };

      const res =
        mode === "update" && selectedTemplateId
          ? await apiRequest<{ success: boolean; message?: string; data: NoticeTemplateItem }>(
              `/admin/notice-templates/${selectedTemplateId}`,
              { method: "PUT", body: JSON.stringify(tplPayload) }
            )
          : await apiRequest<{ success: boolean; message?: string; data: NoticeTemplateItem }>(
              "/admin/notice-templates",
              { method: "POST", body: JSON.stringify(tplPayload) }
            );

      setSaveFmtOpen(false);
      setFmtName("");
      if (res.data?.id) setSelectedTemplateId(String(res.data.id));
      setOkMsg(res.message || "Notice format saved.");
      await loadTemplates(targetRole);
      if (onTemplatesChanged) await onTemplatesChanged();
    } catch (err) {
      setErrMsg(err instanceof Error ? err.message : "Failed to save template.");
    } finally {
      setSavingFmt(false);
    }
  }

  async function handlePreviewPdf() {
    setErrMsg(null);
    setPreviewBusy(true);
    try {
      const payload = buildSubmitPayload();
      if (isStaffMode) {
        await previewStaffNoticePdf(
          payload,
          `PCP_Staff_Notice_Preview_${targetRole}.pdf`
        );
      } else {
        await previewFormalNoticePdf(
          payload,
          `PCP_Notice_Preview_${activeFaculty?.faculty_code || "FACULTY"}.pdf`
        );
      }
    } catch (err) {
      setErrMsg(err instanceof Error ? err.message : "Failed to render PDF preview.");
    } finally {
      setPreviewBusy(false);
    }
  }

  async function handleDispatch(e: React.FormEvent) {
    e.preventDefault();
    setErrMsg(null);
    setOkMsg(null);
    if (isStaffMode) {
      const chosenStaffIds = effectiveMultiMode
        ? staffRecipientIds
        : activeStaffRecipient
          ? [activeStaffRecipient.id]
          : [];
      if (chosenStaffIds.length === 0) {
        setErrMsg(`Select at least one ${TARGET_ROLE_OPTIONS.find((o) => o.value === targetRole)?.label || "staff member"}.`);
        return;
      }
    } else {
      const chosenIds = effectiveMultiMode
        ? facultyIds
        : effectiveFacultyId
          ? [Number(effectiveFacultyId)]
          : [];
      if (chosenIds.length === 0) {
        setErrMsg("Select at least one recipient faculty member.");
        return;
      }
    }
    if (!title.trim() || !stripHtmlToText(bodyHtml)) {
      setErrMsg("Notice Subject and formatted message body are required.");
      return;
    }

    setSending(true);
    try {
      const endpoint = isStaffMode ? "/admin/staff-notices" : "/admin/notices";
      const res = await apiRequest<{ success: boolean; message: string }>(endpoint, {
        method: "POST",
        body: JSON.stringify(buildSubmitPayload()),
      });
      await onIssued(res.message || "Official notice filed & dispatched.");
      onClose();
    } catch (err) {
      setErrMsg(err instanceof Error ? err.message : "Failed to dispatch notice.");
    } finally {
      setSending(false);
    }
  }

  async function handleDocxUpload(e: React.ChangeEvent<HTMLInputElement>) {
    const file = e.target.files?.[0];
    e.target.value = "";
    if (!file) return;

    setErrMsg(null);
    setOkMsg(null);
    setImportingDocx(true);
    try {
      const res = await importDocxNoticeTemplate(file, true, targetRole);
      if (res.data?.template) {
        applyTemplate(res.data.template);
        await loadTemplates(targetRole);
        if (onTemplatesChanged) await onTemplatesChanged();
        setOkMsg(res.message || `Imported & saved "${res.data.template.name}".`);
      } else if (res.data?.parsed) {
        const p = res.data.parsed;
        setCategory(
          p.category === "COMPLAINT" || p.category === "COMPLIANCE_WARNING" || p.category === "CUSTOM"
            ? p.category
            : "NOTICE"
        );
        setCustomTypeLabel(p.custom_type_label || "");
        setSeverity(p.severity || "INFO");
        setTitle(p.default_subject || "");
        setSalutation(
          p.default_salutation || (isStaffMode ? "Dear {{recipient_name}}," : "Dear {{faculty_name}},")
        );
        setBodyHtml(p.body_html || "<p></p>");
        if (p.structured_table_json?.columns?.length) {
          setHasTable(true);
          setTableData(p.structured_table_json);
        }
        setSignatoryLine(p.default_signatory || "{{issuer_name}}");
        setSignatoryDesignation(p.default_designation || "Academic Head ({{campus_code}}) Campus");
        setContactLine(p.default_contact_line || "{{wing_website}} · {{wing_email}}");
        setOkMsg(res.message);
      }
    } catch (err) {
      setErrMsg(err instanceof Error ? err.message : "Failed to parse .docx notice file.");
    } finally {
      setImportingDocx(false);
    }
  }

  const filteredRecipients = useMemo(() => {
    const q = facSearch.trim().toLowerCase();
    if (!q) return facultyList;
    return facultyList.filter((f) =>
      `${f.faculty_code} ${f.name} ${f.subject || ""} ${f.home_campus_code || ""}`
        .toLowerCase()
        .includes(q)
    );
  }, [facultyList, facSearch]);

  const filteredStaffRecipients = useMemo(() => {
    const q = facSearch.trim().toLowerCase();
    if (!q) return roleFilteredStaff;
    return roleFilteredStaff.filter((s) =>
      `${s.name} ${s.role_label} ${s.building_code || ""} ${s.assigned_floor || ""} ${s.campus_code || ""}`
        .toLowerCase()
        .includes(q)
    );
  }, [roleFilteredStaff, facSearch]);

  const activeRoleOption = TARGET_ROLE_OPTIONS.find((o) => o.value === targetRole) || TARGET_ROLE_OPTIONS[0];

  return (
    <form onSubmit={handleDispatch} className="space-y-3 text-xs">
      {/* Top Format / Template Bar — Notice For + Saved Format on ONE single clean row */}
      <div className="card-clean rounded-xl p-3 bg-[#F6F8FA] space-y-2.5">
        <div className="flex flex-col lg:flex-row lg:items-end gap-2">
          {!isLockedRecipient && (
            <label className="w-full lg:w-52 shrink-0">
              <span className="block text-[10px] font-bold uppercase text-[#4B71BF] mb-1">
                Notice For
              </span>
              <select
                value={targetRole}
                onChange={(e) => handleTargetRoleSwitch(e.target.value as NoticeTargetRole)}
                className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white text-xs font-bold text-[#010440]"
              >
                {TARGET_ROLE_OPTIONS.map((opt) => (
                  <option key={opt.value} value={opt.value}>
                    {opt.label}
                  </option>
                ))}
              </select>
            </label>
          )}

          <div className="flex-1 min-w-0">
            <label className="block text-[10px] font-bold uppercase text-[#4B71BF] mb-1 truncate">
              Select Saved PCP / .docx Format or Blank Custom Notice — {activeRoleOption.label} ({templates.length} Saved)
            </label>
            <select
              disabled={loadingTpl}
              value={selectedTemplateId}
              onChange={(e) => {
                const val = e.target.value;
                if (!val) {
                  resetToBlankCustom(targetRole);
                  return;
                }
                const found = templates.find((t) => String(t.id) === val);
                if (found) applyTemplate(found);
              }}
              className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white text-xs font-semibold text-[#010440]"
            >
              <option value="">-- Blank Custom Notice / Create New Format --</option>
              {templates.map((t) => (
                <option key={t.id} value={t.id}>
                  {t.is_system ? "[PCP Standard] " : "[Saved] "}
                  {t.name}
                  {!isStaffMode && t.penalty_rule && t.apply_fault_points !== false
                    ? ` [+${t.penalty_rule.default_points}pt ${t.penalty_rule.code}]`
                    : ""}
                  {t.campus?.code ? ` (${t.campus.code})` : ""}
                </option>
              ))}
            </select>
          </div>

          <div className="flex flex-wrap items-center gap-1.5 shrink-0">
            <input
              ref={docxInputRef}
              type="file"
              accept=".docx"
              onChange={(e) => void handleDocxUpload(e)}
              className="hidden"
            />
            <button
              type="button"
              disabled={importingDocx}
              onClick={() => docxInputRef.current?.click()}
              title="Upload any Word .docx notice file to load & save its content"
              className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg border border-slate-200 hover:border-[#3B4FBF] bg-white text-[#010440] text-[11px] font-semibold btn-tactile disabled:opacity-60"
            >
              <Upload className="w-3 h-3 text-[#3B4FBF]" />
              {importingDocx ? "Importing..." : "Import .docx"}
            </button>
            {selectedTemplateId && (
              <button
                type="button"
                disabled={savingFmt}
                onClick={() => void handleSaveTemplate("update")}
                className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg border border-[#3B4FBF]/40 bg-[#EEF2FF] hover:bg-[#3B4FBF] hover:text-white text-[#010440] text-[11px] font-semibold btn-tactile"
              >
                <Save className="w-3 h-3" />
                Update Format
              </button>
            )}
            <button
              type="button"
              onClick={() => {
                setFmtName(title.trim() ? `${title.trim()} (Custom)` : "");
                setSaveFmtOpen((v) => !v);
              }}
              className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg border border-[#99A637] bg-[#F3F5E4] hover:bg-[#99A637] text-[#010440] text-[11px] font-bold btn-tactile"
            >
              <BookmarkPlus className="w-3 h-3" />
              Save as Template
            </button>
          </div>
        </div>

        {saveFmtOpen && (
          <div className="p-2.5 rounded-lg bg-white border border-[#99A637]/60 flex flex-col sm:flex-row sm:items-end gap-2">
            <label className="flex-1 space-y-1">
              <span className="block text-[10px] font-bold text-[#010440]">New Template Name *</span>
              <input
                type="text"
                value={fmtName}
                onChange={(e) => setFmtName(e.target.value)}
                placeholder="e.g. Monthly Exam Invigilation Notice"
                className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg text-xs"
              />
            </label>
            {user.is_super_admin && !user.wing_restricted_campus_id && !(user.wing_restricted_campus_ids && user.wing_restricted_campus_ids.length > 0) && (
              <label className="inline-flex items-center gap-1.5 text-[11px] font-medium text-[#010440] pb-1.5">
                <input
                  type="checkbox"
                  checked={fmtGlobal}
                  onChange={(e) => setFmtGlobal(e.target.checked)}
                />
                <span>Available to all wings</span>
              </label>
            )}
            <button
              type="button"
              disabled={savingFmt}
              onClick={() => void handleSaveTemplate("create")}
              className="inline-flex items-center justify-center gap-1 px-3 py-1.5 rounded-lg bg-[#010440] text-white text-xs font-semibold btn-tactile disabled:opacity-60"
            >
              <Check className="w-3.5 h-3.5" />
              {savingFmt ? "Saving..." : "Save Format"}
            </button>
          </div>
        )}
      </div>

      {errMsg && (
        <div role="alert" className="px-3 py-2 rounded-lg border border-rose-200 bg-rose-50 text-xs font-semibold text-rose-800">
          {errMsg}
        </div>
      )}
      {okMsg && (
        <div role="status" className="px-3 py-2 rounded-lg border border-[#99A637]/60 bg-[#F3F5E4] text-xs font-semibold text-[#010440]">
          {okMsg}
        </div>
      )}

      {/* Mobile Tab Switcher: Write | Letterhead Preview */}
      <div className="lg:hidden grid grid-cols-2 gap-1.5">
        <button
          type="button"
          onClick={() => setMobileTab("compose")}
          className={`px-3 py-2 rounded-lg border text-xs font-bold inline-flex items-center justify-center gap-1.5 ${
            mobileTab === "compose"
              ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
              : "bg-white text-[#010440] border-slate-200"
          }`}
        >
          <FilePenLine className="w-3.5 h-3.5" />
          Edit Notice
        </button>
        <button
          type="button"
          onClick={() => setMobileTab("preview")}
          className={`px-3 py-2 rounded-lg border text-xs font-bold inline-flex items-center justify-center gap-1.5 ${
            mobileTab === "preview"
              ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
              : "bg-white text-[#010440] border-slate-200"
          }`}
        >
          <Eye className="w-3.5 h-3.5" />
          Letterhead Preview
        </button>
      </div>

      {/* Main Split Workspace */}
      <div className="grid grid-cols-1 lg:grid-cols-12 gap-4 items-start">
        {/* Left: Compose Form */}
        <div className={`lg:col-span-7 space-y-3 ${mobileTab === "preview" ? "hidden lg:block" : ""}`}>
          {/* Recipients + Date + Reference */}
          <div className="card-clean rounded-xl p-3 bg-white space-y-2.5">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <span className="font-bold text-[#010440]">Recipient &amp; Dispatch Details</span>
              {isLockedRecipient ? (
                <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-lg border border-slate-200 bg-[#F6F8FA] text-[10px] font-semibold text-slate-600">
                  <Lock className="w-3 h-3 text-[#3B4FBF]" />
                  Locked to Selected Teacher
                </span>
              ) : (
                <button
                  type="button"
                  onClick={() => setMultiMode((v) => !v)}
                  className="inline-flex items-center gap-1 px-2 py-1 rounded-lg border border-slate-200 bg-[#F6F8FA] hover:border-[#3B4FBF]/45 text-[11px] font-semibold text-[#010440]"
                >
                  <Users className="w-3 h-3 text-[#3B4FBF]" />
                  {effectiveMultiMode
                    ? `Batch Mode (${isStaffMode ? staffRecipientIds.length : facultyIds.length} selected)`
                    : `Switch to Multi-${isStaffMode ? "Staff" : "Teacher"}`}
                </button>
              )}
            </div>

            {isLockedRecipient ? (
              <div className="w-full px-3 py-2 border border-slate-200 rounded-lg bg-[#F6F8FA] flex items-center justify-between gap-2">
                <div className="min-w-0">
                  <div className="text-xs font-bold text-[#010440] truncate">
                    {activeFaculty
                      ? `${activeFaculty.faculty_code} — ${activeFaculty.name}`
                      : `Faculty #${presetFacultyId}`}
                  </div>
                  <div className="text-[11px] text-slate-600 truncate">
                    {activeFaculty?.subject ? `${activeFaculty.subject} · ` : ""}
                    Wing: {activeFaculty?.home_campus_code || "NA"}
                  </div>
                </div>
                <Lock className="w-3.5 h-3.5 text-[#3B4FBF] shrink-0" aria-hidden="true" />
              </div>
            ) : isStaffMode ? (
              roleFilteredStaff.length === 0 ? (
                <div className="px-3 py-2 rounded-lg border border-amber-200 bg-amber-50 text-[11px] text-amber-900 font-medium">
                  No active {activeRoleOption.label} accounts found in your wing scope.
                </div>
              ) : !effectiveMultiMode ? (
                <select
                  required
                  value={activeStaffRecipient ? String(activeStaffRecipient.id) : ""}
                  onChange={(e) => setStaffRecipientId(e.target.value)}
                  className="w-full px-2.5 py-2 border border-slate-200 rounded-lg bg-white text-xs font-medium"
                >
                  {roleFilteredStaff.map((s) => (
                    <option key={s.id} value={s.id}>
                      {s.name}
                      {s.building_code ? ` · ${s.building_code}` : ""}
                      {s.assigned_floor ? ` (${s.assigned_floor})` : ""}
                      {s.campus_code ? ` [${s.campus_code}]` : ""}
                    </option>
                  ))}
                </select>
              ) : (
                <div className="space-y-1.5 border border-slate-200 rounded-lg p-2 bg-[#F6F8FA]">
                  <input
                    type="text"
                    value={facSearch}
                    onChange={(e) => setFacSearch(e.target.value)}
                    placeholder={`Search ${activeRoleOption.short}, building or wing...`}
                    className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white text-xs"
                  />
                  <div className="max-h-32 overflow-y-auto ocs-scroll grid grid-cols-1 sm:grid-cols-2 gap-1">
                    {filteredStaffRecipients.map((s) => {
                      const checked = staffRecipientIds.includes(s.id);
                      return (
                        <label
                          key={s.id}
                          className={`flex items-center gap-1.5 px-2 py-1 rounded-lg border text-[11px] cursor-pointer ${
                            checked ? "bg-white border-[#3B4FBF] font-semibold" : "bg-white/70 border-slate-200"
                          }`}
                        >
                          <input
                            type="checkbox"
                            checked={checked}
                            onChange={(e) =>
                              setStaffRecipientIds((prev) =>
                                e.target.checked ? [...prev, s.id] : prev.filter((id) => id !== s.id)
                              )
                            }
                          />
                          <span className="truncate">
                            {s.name}
                            {s.building_code ? ` · ${s.building_code}` : ""}
                            {s.assigned_floor ? ` (${s.assigned_floor})` : ""}
                          </span>
                        </label>
                      );
                    })}
                  </div>
                </div>
              )
            ) : !effectiveMultiMode ? (
              <select
                required
                value={facultyId}
                onChange={(e) => setFacultyId(e.target.value)}
                className="w-full px-2.5 py-2 border border-slate-200 rounded-lg bg-white text-xs font-medium"
              >
                {facultyList.map((f) => (
                  <option key={f.id} value={f.id}>
                    {f.faculty_code} — {f.name} ({f.home_campus_code || "NA"})
                  </option>
                ))}
              </select>
            ) : (
              <div className="space-y-1.5 border border-slate-200 rounded-lg p-2 bg-[#F6F8FA]">
                <input
                  type="text"
                  value={facSearch}
                  onChange={(e) => setFacSearch(e.target.value)}
                  placeholder="Search faculty code, name or campus..."
                  className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white text-xs"
                />
                <div className="max-h-32 overflow-y-auto ocs-scroll grid grid-cols-1 sm:grid-cols-2 gap-1">
                  {filteredRecipients.map((f) => {
                    const checked = facultyIds.includes(f.id);
                    return (
                      <label
                        key={f.id}
                        className={`flex items-center gap-1.5 px-2 py-1 rounded-lg border text-[11px] cursor-pointer ${
                          checked ? "bg-white border-[#3B4FBF] font-semibold" : "bg-white/70 border-slate-200"
                        }`}
                      >
                        <input
                          type="checkbox"
                          checked={checked}
                          onChange={(e) =>
                            setFacultyIds((prev) =>
                              e.target.checked ? [...prev, f.id] : prev.filter((id) => id !== f.id)
                            )
                          }
                        />
                        <span className="truncate">
                          {f.faculty_code} · {f.name}
                        </span>
                      </label>
                    );
                  })}
                </div>
              </div>
            )}

            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-2">
              <label className="space-y-1">
                <span className="block font-semibold text-[#010440]">Issuing Wing *</span>
                {user.wing_restricted_campus_id ? (
                  <div className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-[#F6F8FA] text-xs font-bold text-[#010440] truncate">
                    {selectedWingCampus ? `${selectedWingCampus.code} — ${selectedWingCampus.name}` : "Assigned Wing"}
                  </div>
                ) : (
                  <select
                    value={wingCampusId}
                    onChange={(e) => setWingCampusId(e.target.value)}
                    className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white text-xs font-semibold text-[#010440]"
                  >
                    {(meta?.campuses || []).map((c) => (
                      <option key={c.id} value={c.id}>
                        {c.code} — {c.name}
                      </option>
                    ))}
                  </select>
                )}
              </label>
              <label className="space-y-1">
                <span className="block font-semibold text-[#010440]">Notice Date *</span>
                <input
                  type="date"
                  required
                  value={noticeDate}
                  onChange={(e) => setNoticeDate(e.target.value)}
                  className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white font-mono"
                />
              </label>
              <div className="space-y-1">
                <div className="flex items-center justify-between gap-1">
                  <span className="font-semibold text-[#010440] inline-flex items-center gap-1">
                    <Lock className="w-3 h-3 text-[#3B4FBF]" />
                    Ref. No.
                  </span>
                  {effectiveMultiMode ? (
                    <span className="text-[10px] font-mono text-slate-600">Per-teacher</span>
                  ) : loadingRefMeta ? (
                    <span className="text-[10px] font-mono text-slate-600">Loading...</span>
                  ) : refMeta ? (
                    <span
                      title="Saved active/approved notices count for this teacher"
                      className="text-[10px] font-mono px-1.5 py-0.5 rounded-lg bg-[#EEF2FF] text-[#3B4FBF] font-bold"
                    >
                      Saved: {refMeta.existing_active_count} · #{refMeta.next_sequence}
                    </span>
                  ) : null}
                </div>
                <div
                  aria-readonly="true"
                  title="System-generated from saved DB count and strictly locked to prevent manipulation"
                  className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-[#F6F8FA] font-mono text-[11px] font-bold text-[#010440] flex items-center justify-between gap-1.5 select-all"
                >
                  <span className="truncate">
                    {effectiveMultiMode
                      ? `Auto per recipient (${activeRoleOption.prefix}-${tokenMap["{{campus_code}}"]}/1, 2...)`
                      : loadingRefMeta
                        ? "Fetching from DB..."
                        : refMeta?.reference_no || `${activeRoleOption.prefix}-${tokenMap["{{campus_code}}"]}/1/`}
                  </span>
                  <span className="text-[10px] font-sans font-bold uppercase px-1.5 py-0.5 rounded-md bg-white border border-slate-200 text-slate-600 shrink-0">
                    Locked
                  </span>
                </div>
              </div>
              <label className="space-y-1">
                <span className="block font-semibold text-[#010440]">Severity</span>
                <select
                  value={severity}
                  onChange={(e) => setSeverity(e.target.value as typeof severity)}
                  className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white"
                >
                  <option value="INFO">INFO</option>
                  <option value="WARNING">WARNING</option>
                  <option value="URGENT">URGENT</option>
                </select>
              </label>
            </div>

            <div className="grid grid-cols-1 sm:grid-cols-2 gap-2">
              <label className="space-y-1">
                <span className="block font-semibold text-[#010440]">Base Category</span>
                <select
                  value={category}
                  onChange={(e) => setCategory(e.target.value as typeof category)}
                  className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white"
                >
                  <option value="NOTICE">Official Notice / Reminder</option>
                  <option value="COMPLIANCE_WARNING">Compliance Warning</option>
                  <option value="COMPLAINT">Formal Complaint</option>
                  <option value="CUSTOM">Custom Notice Type</option>
                </select>
              </label>
              <label className="space-y-1">
                <span className="block font-semibold text-[#010440]">Custom Type Label (Badge)</span>
                <input
                  type="text"
                  value={customTypeLabel}
                  onChange={(e) => setCustomTypeLabel(e.target.value)}
                  placeholder="e.g. Show Cause, Appreciation, Circular"
                  className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg"
                />
              </label>
            </div>

            {/* Linked Fault Point Rule (Teacher notices only; excluded for Floor/Building/OCS staff) */}
            {!isStaffMode && (
            <div className="p-2.5 rounded-lg border border-rose-200 bg-rose-50/40 space-y-2">
              <div className="flex flex-wrap items-center justify-between gap-2">
                <label className="inline-flex items-center gap-2 text-[11px] font-bold text-[#010440] cursor-pointer">
                  <input
                    type="checkbox"
                    checked={applyFaultPoints}
                    onChange={(e) => {
                      const checked = e.target.checked;
                      setApplyFaultPoints(checked);
                      if (checked && !penaltyRuleId && penaltyRules.length > 0) {
                        const firstManual = penaltyRules.find((r) => !r.is_automated) || penaltyRules[0];
                        setPenaltyRuleId(String(firstManual.id));
                        setFaultPointsOverride(String(firstManual.default_points));
                      }
                    }}
                  />
                  <span>Link Fault Point Rule (Auto-queue with Notice)</span>
                </label>
                {applyFaultPoints && resolvedFaultTotalPts > 0 && (
                  <span className="px-2 py-0.5 rounded-lg bg-white border border-rose-300 font-mono text-[10px] font-bold text-rose-800">
                    {isPaperCorrectionRule
                      ? `+${resolvedFaultTotalPts} pt (${safeFaultQty} correction${safeFaultQty === 1 ? "" : "s"} · PDF Tier)`
                      : `+${resolvedFaultTotalPts} pt (${safeFaultQty} × ${resolvedFaultUnitPts} pt)`}
                  </span>
                )}
              </div>

              {paperPrefill?.alreadyLoggedPenaltyPoints != null && !applyFaultPoints && (
                <div className="px-2.5 py-1.5 rounded-lg bg-[#99A637]/15 border border-[#99A637]/50 text-[11px] font-semibold text-[#010440]">
                  Already logged on this paper:{" "}
                  <span className="font-mono font-bold">
                    {paperPrefill.penaltyRuleCode || "Linked Rule"} (+
                    {paperPrefill.alreadyLoggedPenaltyPoints} pt)
                  </span>{" "}
                  — sending this notice links the existing record with no duplicate points.
                </div>
              )}

              {applyFaultPoints && (
                <div className="space-y-2">
                  <div className="grid grid-cols-1 sm:grid-cols-12 gap-2">
                    <label className="sm:col-span-6 space-y-1">
                      <span className="block text-[10px] font-semibold text-[#010440]">Fault Rule</span>
                      <select
                        value={penaltyRuleId}
                        onChange={(e) => {
                          const val = e.target.value;
                          setPenaltyRuleId(val);
                          const found = penaltyRules.find((r) => String(r.id) === val);
                          if (found) {
                            setFaultPointsOverride(
                              found.code.startsWith("PAPER_CORRECTION")
                                ? ""
                                : String(found.default_points)
                            );
                            setCustomFaultName("");
                          }
                        }}
                        className="w-full px-2 py-1.5 border border-slate-200 rounded-lg bg-white text-[11px] font-medium"
                      >
                        <option value="">-- Custom Discipline Fault --</option>
                        {penaltyRules.map((r) => (
                          <option key={r.id} value={r.id}>
                            [{r.code}] {r.name} (+{r.default_points}pt)
                          </option>
                        ))}
                      </select>
                    </label>
                    <label className="sm:col-span-3 space-y-1">
                      <span className="block text-[10px] font-semibold text-[#010440]">
                        {isPaperCorrectionRule ? "Corrections" : "Qty / Times"}
                      </span>
                      <input
                        type="number"
                        min={1}
                        max={100}
                        value={faultQuantity}
                        onChange={(e) => setFaultQuantity(e.target.value)}
                        className="w-full px-2 py-1.5 border border-slate-200 rounded-lg bg-white font-mono text-[11px]"
                      />
                    </label>
                    <label className="sm:col-span-3 space-y-1">
                      <span className="block text-[10px] font-semibold text-[#010440]">
                        {isPaperCorrectionRule ? "Tier Total" : "Pts / Unit"}
                      </span>
                      <input
                        type="number"
                        min={1}
                        max={50}
                        disabled={isPaperCorrectionRule}
                        value={isPaperCorrectionRule ? String(resolvedFaultUnitPts) : faultPointsOverride}
                        onChange={(e) => setFaultPointsOverride(e.target.value)}
                        placeholder={String(effectiveFaultRule?.default_points || 1)}
                        className="w-full px-2 py-1.5 border border-slate-200 rounded-lg bg-white font-mono text-[11px] disabled:bg-slate-100 disabled:text-[#010440]"
                      />
                    </label>
                  </div>
                  {isPaperCorrectionRule && (
                    <div className="text-[10px] font-mono text-[#3B4FBF] bg-white/80 border border-[#3B4FBF]/20 rounded-lg px-2 py-1">
                      Official PDF Tier: 1→2 pt · 2→3 pt · 3→4 pt · 4→5 pt · 5+→10 pt (editable in Settings &amp; Policy)
                    </div>
                  )}
                  {!penaltyRuleId && (
                    <input
                      type="text"
                      value={customFaultName}
                      onChange={(e) => setCustomFaultName(e.target.value)}
                      placeholder="Custom fault name (e.g. Unannounced class exit)"
                      className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white text-[11px]"
                    />
                  )}
                  <div className="inline-flex items-center gap-1 text-[10px] font-semibold text-rose-900">
                    <span>Starts as Pending Approval</span>
                    <InfoHint
                      title="Pending Approval Points"
                      text="Points wait while the reply window is open. They activate once acknowledged, when the window ends without objection, or when Academic Head approves. Removed automatically if rejected."
                    />
                  </div>
                </div>
              )}
            </div>
            )}

            {/* Optional Staff Fault Point Rule Link (separate Staff Fault/CL policy; default OFF = 0 CL) */}
            {isStaffMode && canManageStaffFaults && (
              <div className="p-2.5 rounded-lg border border-amber-200 bg-amber-50/50 space-y-2">
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <label className="inline-flex items-center gap-2 text-[11px] font-bold text-[#010440] cursor-pointer">
                    <input
                      type="checkbox"
                      checked={applyFaultPoints}
                      onChange={(e) => {
                        const checked = e.target.checked;
                        setApplyFaultPoints(checked);
                        if (checked && !staffFaultRuleId && staffPenaltyRules.length > 0) {
                          setStaffFaultRuleId(String(staffPenaltyRules[0].id));
                          setFaultPointsOverride(String(staffPenaltyRules[0].default_points));
                        }
                      }}
                    />
                    <span>Link Staff Fault Rule (Separate Staff CL Policy)</span>
                  </label>
                  <span className="px-2 py-0.5 rounded-lg bg-white border border-amber-300 font-mono text-[10px] font-semibold text-amber-900">
                    Auto-waived if notice rejected
                  </span>
                </div>
                {applyFaultPoints && (
                  <div className="space-y-2">
                    <div className="grid grid-cols-1 sm:grid-cols-12 gap-2">
                      <label className="sm:col-span-6 space-y-1">
                        <span className="block text-[10px] font-semibold text-[#010440]">Staff Fault Rule</span>
                        <select
                          value={staffFaultRuleId}
                          onChange={(e) => {
                            const val = e.target.value;
                            setStaffFaultRuleId(val);
                            const found = staffPenaltyRules.find((sr) => String(sr.id) === val);
                            if (found) {
                              setFaultPointsOverride(String(found.default_points));
                              setCustomFaultName("");
                            }
                          }}
                          className="w-full px-2 py-1.5 border border-slate-200 rounded-lg bg-white text-[11px] font-medium"
                        >
                          <option value="">-- Custom Staff Fault --</option>
                          {staffPenaltyRules.map((sr) => (
                            <option key={sr.id} value={sr.id}>
                              [{sr.code}] {sr.name} (+{sr.default_points}pt)
                            </option>
                          ))}
                        </select>
                      </label>
                      <label className="sm:col-span-3 space-y-1">
                        <span className="block text-[10px] font-semibold text-[#010440]">Qty</span>
                        <input
                          type="number"
                          min={1}
                          max={100}
                          value={faultQuantity}
                          onChange={(e) => setFaultQuantity(e.target.value)}
                          className="w-full px-2 py-1.5 border border-slate-200 rounded-lg bg-white font-mono text-[11px]"
                        />
                      </label>
                      <label className="sm:col-span-3 space-y-1">
                        <span className="block text-[10px] font-semibold text-[#010440]">Pts / Unit</span>
                        <input
                          type="number"
                          min={1}
                          max={50}
                          value={faultPointsOverride}
                          onChange={(e) => setFaultPointsOverride(e.target.value)}
                          className="w-full px-2 py-1.5 border border-slate-200 rounded-lg bg-white font-mono text-[11px]"
                        />
                      </label>
                    </div>
                    {!staffFaultRuleId && (
                      <input
                        type="text"
                        value={customFaultName}
                        onChange={(e) => setCustomFaultName(e.target.value)}
                        placeholder="Custom staff fault name (e.g. Missed floor exit logging)"
                        className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg bg-white text-[11px]"
                      />
                    )}
                    <p className="text-[10px] text-amber-900">
                      Logged under separate Staff Fault Points (CL deduction follows Staff policy toggle — default OFF = tracking only, 0 CL).
                    </p>
                  </div>
                )}
              </div>
            )}

            {/* Optional Context Values (used by Late/Missed/Correction templates) */}
            <details className="border border-slate-200 rounded-lg bg-[#F6F8FA] px-2.5 py-1.5">
              <summary className="cursor-pointer text-[11px] font-semibold text-[#3B4FBF]">
                Dynamic Context Values (Batch, Slot Window, Late Minutes)
              </summary>
              <div className="grid grid-cols-2 sm:grid-cols-3 gap-2 pt-2">
                {dprTasks.length > 0 && (
                  <div className="col-span-2 sm:col-span-3 flex flex-wrap gap-1">
                    {dprTasks
                      .filter((t) => t.task_type !== "LUNCH_BREAK")
                      .map((t) => {
                        const lateMin = computeLateMinutes(
                          t.start_time,
                          t.monitoring_log?.actual_in_time
                        );
                        return (
                          <button
                            key={t.id}
                            type="button"
                            onClick={() => {
                              if (t.batch_display) setCtxBatchName(t.batch_display);
                              const s12 = to12Hour(t.start_time);
                              const e12 = to12Hour(t.end_time);
                              setCtxStart12h(s12);
                              setCtxEnd12h(e12);
                              setCtxSlotWindow(`${s12} - ${e12}`);
                              if (lateMin > 0) {
                                setCtxLateMinutes(String(lateMin));
                              }
                            }}
                            className="px-2 py-0.5 rounded-lg bg-white border border-slate-200 hover:border-[#3B4FBF] text-[10px] font-medium"
                          >
                            Use {t.start_time} {t.batch_display || t.task_label}
                            {lateMin > 0 ? ` (${lateMin}m late)` : ""}
                          </button>
                        );
                      })}
                  </div>
                )}
                <label className="space-y-0.5">
                  <span className="text-[10px] font-semibold text-slate-700">Batch / Class</span>
                  <input
                    type="text"
                    value={ctxBatchName}
                    onChange={(e) => setCtxBatchName(e.target.value)}
                    placeholder="e.g. N-Igniters DELTA-II (EM)"
                    className="w-full px-2 py-1 border border-slate-200 rounded-lg bg-white text-[11px]"
                  />
                </label>
                <label className="space-y-0.5">
                  <span className="text-[10px] font-semibold text-slate-700">Slot Window</span>
                  <input
                    type="text"
                    value={ctxSlotWindow}
                    onChange={(e) => setCtxSlotWindow(e.target.value)}
                    className="w-full px-2 py-1 border border-slate-200 rounded-lg bg-white text-[11px]"
                  />
                </label>
                <label className="space-y-0.5">
                  <span className="text-[10px] font-semibold text-slate-700">Late Minutes</span>
                  <input
                    type="text"
                    value={ctxLateMinutes}
                    onChange={(e) => setCtxLateMinutes(e.target.value)}
                    className="w-full px-2 py-1 border border-slate-200 rounded-lg bg-white text-[11px] font-mono"
                  />
                </label>
              </div>
            </details>
          </div>

          {/* Subject, Salutation & Editable Rich Body */}
          <div className="card-clean rounded-xl p-3 bg-white space-y-2.5">
            <label className="block space-y-1">
              <span className="font-semibold text-[#010440] block">Subject / Notice Title *</span>
              <input
                type="text"
                required
                value={title}
                onChange={(e) => setTitle(e.target.value)}
                placeholder="e.g. Reminder: Late Entry in the Class."
                className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg font-medium"
              />
            </label>

            <label className="block space-y-1">
              <span className="font-semibold text-[#010440] block">Salutation</span>
              <input
                type="text"
                value={salutation}
                onChange={(e) => setSalutation(e.target.value)}
                placeholder="Dear {{faculty_name}},"
                className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg"
              />
            </label>

            <div className="space-y-1">
              <div className="flex items-center justify-between">
                <span className="font-semibold text-[#010440]">Notice Body (Editable &amp; Formatted) *</span>
                <button
                  type="button"
                  onClick={() => setHasTable((v) => !v)}
                  className={`inline-flex items-center gap-1 px-2 py-0.5 rounded-lg border text-[11px] font-semibold ${
                    hasTable
                      ? "bg-[#3B4FBF] text-white border-[#3B4FBF]"
                      : "bg-[#F6F8FA] text-[#010440] border-slate-200"
                  }`}
                >
                  <Table2 className="w-3 h-3" />
                  {hasTable ? "Hide Structured Table" : "+ Add Structured Table"}
                </button>
              </div>
              <NoticeRichEditor value={bodyHtml} onChange={setBodyHtml} />
            </div>

            {/* Editable Structured Table Builder (for Question Paper Corrections or Custom Tables) */}
            {hasTable && (
              <div className="p-2.5 rounded-lg border border-[#3B4FBF]/30 bg-[#F6F8FA] space-y-2">
                <div className="flex items-center justify-between">
                  <span className="font-bold text-[#010440] text-[11px]">
                    Embedded Notice Table (e.g., Question Paper Corrections)
                  </span>
                  <button
                    type="button"
                    onClick={() =>
                      setTableData((prev) => ({
                        ...prev,
                        rows: [
                          ...prev.rows,
                          prev.columns.map((_, idx) =>
                            idx === 0 ? `${prev.rows.length + 1}.` : ""
                          ),
                        ],
                      }))
                    }
                    className="inline-flex items-center gap-1 px-2 py-0.5 rounded-lg bg-[#3B4FBF] text-white text-[11px] font-semibold"
                  >
                    <Plus className="w-3 h-3" />
                    Add Row
                  </button>
                </div>

                <div className="overflow-x-auto ocs-scroll">
                  <table className="w-full text-[11px] border-collapse">
                    <thead>
                      <tr>
                        {tableData.columns.map((col, ci) => (
                          <th scope="col" key={ci} className="p-1 border border-slate-200 bg-white">
                            <input
                              type="text"
                              value={col}
                              onChange={(e) =>
                                setTableData((prev) => ({
                                  ...prev,
                                  columns: prev.columns.map((c, i) => (i === ci ? e.target.value : c)),
                                }))
                              }
                              className="w-full min-w-[75px] px-1.5 py-0.5 border border-slate-200 rounded-lg font-bold text-[#010440]"
                            />
                          </th>
                        ))}
                        <th scope="col" className="p-1 border border-slate-200 bg-white w-8" />
                      </tr>
                    </thead>
                    <tbody>
                      {tableData.rows.map((row, ri) => (
                        <tr key={ri}>
                          {tableData.columns.map((_, ci) => (
                            <td key={ci} className="p-1 border border-slate-200 bg-white">
                              <input
                                type="text"
                                value={row[ci] ?? ""}
                                onChange={(e) =>
                                  setTableData((prev) => ({
                                    ...prev,
                                    rows: prev.rows.map((r, rIdx) =>
                                      rIdx === ri
                                        ? prev.columns.map((__, cIdx) =>
                                            cIdx === ci ? e.target.value : r[cIdx] ?? ""
                                          )
                                        : r
                                    ),
                                  }))
                                }
                                className="w-full min-w-[75px] px-1.5 py-0.5 border border-slate-200 rounded-lg"
                              />
                            </td>
                          ))}
                          <td className="p-1 border border-slate-200 bg-white text-center">
                            <button
                              type="button"
                              onClick={() =>
                                setTableData((prev) => ({
                                  ...prev,
                                  rows: prev.rows.filter((_, rIdx) => rIdx !== ri),
                                }))
                              }
                              className="p-1 text-rose-600 hover:bg-rose-50 rounded-lg"
                              title="Remove row"
                            >
                              <Trash2 className="w-3 h-3" />
                            </button>
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              </div>
            )}

            {/* Action Required, CC, Signatory & Channels */}
            <div className="grid grid-cols-1 sm:grid-cols-3 gap-2">
              <label className="sm:col-span-2 space-y-1">
                <span className="block font-semibold text-[#010440]">Action / Instruction Box (Optional)</span>
                <input
                  type="text"
                  value={actionRequired}
                  onChange={(e) => setActionRequired(e.target.value)}
                  placeholder="e.g. Acknowledge notice & meet Academic Head before 05:00 PM."
                  className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg"
                />
              </label>
              <label className="space-y-1">
                <span className="block font-semibold text-[#010440]">Reply / Objection Deadline</span>
                <input
                  type="date"
                  value={replyDueDate}
                  onChange={(e) => setReplyDueDate(e.target.value)}
                  className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg font-mono"
                />
              </label>
            </div>

            <div className="grid grid-cols-1 sm:grid-cols-2 gap-2">
              <label className="space-y-1">
                <span className="block font-semibold text-[#010440]">Signatory Name</span>
                <input
                  type="text"
                  value={signatoryLine}
                  onChange={(e) => setSignatoryLine(e.target.value)}
                  className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg"
                />
              </label>
              <label className="space-y-1">
                <span className="block font-semibold text-[#010440]">Signatory Designation</span>
                <input
                  type="text"
                  value={signatoryDesignation}
                  onChange={(e) => setSignatoryDesignation(e.target.value)}
                  className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg"
                />
              </label>
              <label className="space-y-1">
                <span className="block font-semibold text-[#010440]">Academic Head Name (Footer)</span>
                <input
                  type="text"
                  value={ahContactName}
                  onChange={(e) => setAhContactName(e.target.value)}
                  placeholder="{{ah_name}}"
                  className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg"
                />
              </label>
              <label className="space-y-1">
                <span className="block font-semibold text-[#010440]">Academic Head Contact No. (Footer)</span>
                <input
                  type="text"
                  value={ahContactPhone}
                  onChange={(e) => setAhContactPhone(e.target.value)}
                  placeholder="{{ah_phone}}"
                  className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg font-mono"
                />
              </label>
              <label className="space-y-1">
                <span className="block font-semibold text-[#010440]">CC Line</span>
                <input
                  type="text"
                  value={ccLine}
                  onChange={(e) => setCcLine(e.target.value)}
                  className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg"
                />
              </label>
              <label className="space-y-1">
                <span className="block font-semibold text-[#010440]">Footer Contact / Website</span>
                <input
                  type="text"
                  value={contactLine}
                  onChange={(e) => setContactLine(e.target.value)}
                  className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg"
                />
              </label>
            </div>

            <div className="flex flex-wrap items-center gap-4 pt-1 text-[11px] font-medium text-[#010440]">
              <label className="inline-flex items-center gap-1.5">
                <input type="checkbox" checked={sendEmail} onChange={(e) => setSendEmail(e.target.checked)} />
                <span>Send Brevo Email (+ Notice PDF)</span>
              </label>
              <label className="inline-flex items-center gap-1.5">
                <input type="checkbox" checked={sendPush} onChange={(e) => setSendPush(e.target.checked)} />
                <span>Send Push Notification</span>
              </label>
              {!isStaffMode && (
                <label className="inline-flex items-center gap-1.5">
                  <input
                    type="checkbox"
                    checked={includeDailyReportPdf}
                    onChange={(e) => setIncludeDailyReportPdf(e.target.checked)}
                  />
                  <span>Also attach Daily DPR Report PDF</span>
                </label>
              )}
            </div>
          </div>
        </div>

        {/* Right: Live A4 PCP Letterhead Preview */}
        <div className={`lg:col-span-5 ${mobileTab === "compose" ? "hidden lg:block" : ""}`}>
          <div className="card-clean rounded-xl overflow-hidden bg-white sticky top-2">
            <div className="px-5 py-4 sm:py-5 bg-[#010440] text-white border-b-4 border-[#99A637]">
              <div className="flex items-center gap-3.5">
                <div className="w-14 h-14 rounded-lg border-[1.5px] border-[#99A637] bg-[#0B1259] flex flex-col items-center justify-center shrink-0 px-1">
                  <span className="text-[17px] font-black tracking-[0.12em] text-white leading-none">
                    PCP
                  </span>
                  <span className="w-9 h-[1px] bg-[#3B4FBF] my-1" />
                  <span className="text-[10px] font-bold tracking-[0.2em] text-[#99A637] leading-none">
                    SIKAR
                  </span>
                </div>

                <div className="flex-1 min-w-0">
                  <div className="text-[10px] font-bold uppercase tracking-[0.18em] text-[#99A637]">
                    Prince Eduhub · {tokenMap["{{campus_code}}"]} Wing
                  </div>
                  <div className="text-base sm:text-[18px] font-extrabold tracking-tight text-white leading-snug mt-0.5">
                    PRINCE CAREER PIONEER (PCP)
                  </div>
                  <div className="text-[11px] font-semibold text-slate-200 mt-0.5 truncate">
                    Office of Academic Operations · {tokenMap["{{campus_name}}"]} · {tokenMap["{{wing_address}}"]}
                  </div>
                  <div className="text-[10px] text-slate-300 mt-1.5 pt-1.5 border-t border-white/15 truncate">
                    {previewContact || `${tokenMap["{{wing_website}}"]} · ${tokenMap["{{wing_email}}"]}`}
                  </div>
                </div>
              </div>
            </div>

            <div className="px-5 py-2 bg-[#EEF2FF] border-b-2 border-[#3B4FBF] flex flex-wrap items-center justify-between gap-2">
              <span className="text-[10px] font-extrabold uppercase tracking-[0.14em] text-[#010440]">
                Official {isStaffMode ? "Staff" : "Faculty"} Notice / Memorandum ({tokenMap["{{campus_code}}"]})
              </span>
              <span
                className={`px-2 py-0.5 rounded-lg text-[10px] font-extrabold uppercase tracking-wider border shrink-0 ${
                  severity === "URGENT"
                    ? "bg-rose-100 text-rose-900 border-rose-300"
                    : severity === "WARNING"
                      ? "bg-amber-100 text-amber-900 border-amber-300"
                      : "bg-white text-[#010440] border-[#3B4FBF]/30"
                }`}
              >
                {customTypeLabel.trim() || category} · {severity}
              </span>
            </div>

            <div className="p-3.5 space-y-2.5 text-xs text-[#010440] max-h-[68vh] overflow-y-auto ocs-scroll">
              <div className="flex items-center justify-between text-[11px] font-mono border-b border-[#3B4FBF]/40 pb-1.5">
                <span>
                  Ref:{" "}
                  {refMeta?.reference_no ||
                    `${activeRoleOption.prefix}-${tokenMap["{{campus_code}}"]}/1/`}
                </span>
                <span>Date: {resolveClientNoticeTokens("{{notice_date_slash}}", tokenMap)}</span>
              </div>

              <div className="p-2.5 rounded-lg bg-[#F6F8FA] border-l-2 border-[#3B4FBF] text-[11px] leading-snug">
                <div className="font-bold">To,</div>
                {isStaffMode ? (
                  <>
                    <div className="font-semibold">
                      {activeStaffRecipient?.name || "Staff Member"} ({activeRoleOption.label})
                    </div>
                    <div>
                      {tokenMap["{{building_name}}"]}
                      {activeStaffRecipient?.assigned_floor ? ` · Floor: ${activeStaffRecipient.assigned_floor}` : ""}
                    </div>
                  </>
                ) : (
                  <>
                    <div className="font-semibold">
                      {activeFaculty?.name || "Faculty Name"} ({activeFaculty?.faculty_code || "CODE"})
                    </div>
                    <div>Educator, Department of {tokenMap["{{department}}"]}</div>
                  </>
                )}
                <div>
                  PCP, {tokenMap["{{campus_name}}"]}, {tokenMap["{{wing_address}}"]}
                </div>
              </div>

              <div className="px-2.5 py-1.5 rounded-lg bg-[#EEF2FF] border border-[#3B4FBF]/20 font-bold text-xs">
                Subject: {previewTitle || "Notice Subject"}
              </div>

              {previewSalutation && <div className="font-semibold">{previewSalutation}</div>}

              <SafeNoticeHtml html={previewBodyHtml} fallbackText="Start typing notice content..." />

              {previewTable && previewTable.rows.length > 0 && (
                <div className="overflow-x-auto">
                  <table className="w-full text-[10px] border-collapse">
                    <thead>
                      <tr className="bg-[#010440] text-white">
                        {previewTable.columns.map((col, idx) => (
                          <th scope="col" key={idx} className="px-2 py-1 text-left border border-[#010440]">
                            {col}
                          </th>
                        ))}
                      </tr>
                    </thead>
                    <tbody>
                      {previewTable.rows.map((row, ri) => (
                        <tr key={ri}>
                          {row.map((cell, ci) => (
                            <td key={ci} className="px-2 py-1 border border-slate-200">
                              {cell}
                            </td>
                          ))}
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}

              {applyFaultPoints && resolvedFaultTotalPts > 0 && (
                <div className="p-2 rounded-lg bg-rose-50 border border-rose-300 text-[11px] text-rose-900">
                  <strong>Linked Fault Credit Point:</strong>{" "}
                  {effectiveFaultRule?.name || customFaultName.trim() || "Discipline Fault"} —{" "}
                  <strong className="font-mono">+{resolvedFaultTotalPts} pt</strong>{" "}
                  {isPaperCorrectionRule
                    ? `(${safeFaultQty} correction${safeFaultQty === 1 ? "" : "s"} · PDF Tier).`
                    : `(${safeFaultQty} × ${resolvedFaultUnitPts} pt).`}{" "}
                  Applied after notice approval / reply window completion (removed if rejected by Academic Head).
                </div>
              )}

              {(previewAction || replyDueDate) && (
                <div className="p-2 rounded-lg bg-amber-50 border border-amber-300 text-[11px] text-amber-950 space-y-0.5">
                  {previewAction && (
                    <div>
                      <strong>Action Required:</strong> {previewAction}
                    </div>
                  )}
                  {replyDueDate && (
                    <div>
                      <strong>Reply / Objection Timeline:</strong> By {replyDueDate} (stays Approved in profile &amp; reports if no objection arrives).
                    </div>
                  )}
                </div>
              )}

              <div className="pt-3 border-t border-slate-200 flex items-end justify-between gap-2 text-[11px]">
                <div className="text-slate-700">{previewCc ? `CC: ${previewCc}` : ""}</div>
                <div className="text-right">
                  <div>Best regards,</div>
                  <div className="font-bold">{previewSignatory}</div>
                  <div className="text-[10px] text-slate-700">{previewDesig}</div>
                </div>
              </div>

              <div className="pt-2 border-t border-slate-200 text-center space-y-0.5">
                <div className="text-[10px] font-bold text-[#010440] inline-flex items-center gap-1 justify-center">
                  <Phone className="w-3 h-3 text-[#3B4FBF]" />
                  <span>
                    Academic Head ({tokenMap["{{campus_code}}"]} Wing):{" "}
                    {previewAhName || tokenMap["{{ah_name}}"]}
                    {previewAhPhone ? ` · Contact No: ${previewAhPhone}` : ""}
                  </span>
                </div>
                <div className="text-[10px] text-slate-600">
                  PCP Official Record ({tokenMap["{{campus_name}}"]}) ·{" "}
                  {previewContact || `${tokenMap["{{wing_website}}"]} · ${tokenMap["{{wing_email}}"]}`}
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>

      {/* Bottom Action Footer */}
      <div className="pt-2 border-t border-slate-200 flex flex-wrap items-center justify-between gap-2">
        <button
          type="button"
          disabled={previewBusy || (isStaffMode ? !activeStaffRecipient : !activeFaculty) || !title.trim()}
          onClick={() => void handlePreviewPdf()}
          className="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg border border-slate-200 hover:border-[#3B4FBF]/45 bg-white text-[#010440] text-xs font-semibold btn-tactile disabled:opacity-50"
        >
          <Download className="w-3.5 h-3.5 text-[#3B4FBF]" />
          {previewBusy ? "Generating Preview..." : "Preview Formal A4 PDF"}
        </button>

        <div className="flex items-center gap-2 ml-auto">
          <button
            type="button"
            onClick={onClose}
            className="px-4 py-2 rounded-lg border border-slate-200 bg-white text-[#010440] text-xs font-semibold"
          >
            Cancel
          </button>
          <button
            type="submit"
            disabled={sending}
            className="inline-flex items-center gap-1.5 px-4 py-2 rounded-lg bg-[#3B4FBF] hover:bg-[#010440] text-white border-0 text-xs font-semibold btn-tactile disabled:opacity-60"
          >
            <Send className="w-3.5 h-3.5" />
            {sending
              ? "Filing & Sending..."
              : isStaffMode
                ? effectiveMultiMode && staffRecipientIds.length > 1
                  ? `File & Send to ${staffRecipientIds.length} Staff`
                  : `File & Send (${activeRoleOption.short})`
                : effectiveMultiMode && facultyIds.length > 1
                  ? `Send to ${facultyIds.length} Teachers`
                  : "Send Official Notice"}
          </button>
        </div>
      </div>
    </form>
  );
}
