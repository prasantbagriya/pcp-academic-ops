"use client";

import React, { useEffect, useState } from "react";
import { ChevronDown, ChevronRight, Maximize2, Minimize2, Plus } from "lucide-react";
import { FlatSelect } from "@/components/FlatSelect";
import { SideDrawer } from "@/components/SideDrawer";
import { ApiError, apiRequest } from "@/lib/api";
import { getTodayIstYmd } from "@/lib/dateIst";
import type { BootstrapData } from "@/lib/types";

interface DspDraftTopicNode {
  id: string;
  topic: string;
  children: DspDraftTopicNode[];
  collapsed?: boolean;
}

interface DspDraftRow {
  week_no: number;
  lecture_name: string;
  planned_days: number;
  planned_classes: number;
  planned_minutes: number;
  minutes_manual: boolean;
  collapsed?: boolean;
  topics: DspDraftTopicNode[];
}

interface BatchStreamOverviewItem {
  subject: string;
  faculty_id: number | null;
  faculty_code: string | null;
  faculty_name: string | null;
  classes_count: number;
  total_minutes: number;
  avg_minutes_per_class: number;
  slot_samples: Array<{
    date: string;
    time: string;
    room_no: string;
    minutes: number;
  }>;
  assigned_plan: {
    id: number;
    title: string;
    subject: string;
    owner_faculty_id: number | null;
    owner_faculty_code: string | null;
    owner_faculty_name: string | null;
    default_minutes_per_lecture: number;
    total_lectures: number;
    completed_lectures: number;
    overall_completion_pct: number;
    total_planned_minutes: number;
    total_actual_minutes: number;
    forecast_end_date: string | null;
    active_lecture: {
      id: number;
      week_no: number;
      lecture_no: number;
      lecture_name: string;
      status: string;
      completion_pct: number;
      planned_sessions: number;
      planned_minutes: number;
      actual_minutes_spent: number;
    } | null;
  } | null;
}

interface BatchClassesOverview {
  batch_display: string;
  week_start: string;
  week_end: string;
  schedule_source: string;
  total_classes: number;
  total_minutes: number;
  streams_count: number;
  plans_assigned_count: number;
  unplanned_streams_count: number;
  streams: BatchStreamOverviewItem[];
}

interface OcsSchedulePreview {
  week_start: string;
  week_end: string;
  classes_found: number;
  classes_in_week: number;
  total_minutes_in_week: number;
  avg_minutes_per_class: number;
  configured_default_minutes?: number;
  global_default_minutes?: number;
  is_wing_period_override?: boolean;
  source:
    | "OCS_WEEK"
    | "OCS_SLOTS_WEEK"
    | "OCS_RECENT"
    | "OCS_TEACHER_RECENT"
    | "WING_POLICY_DEFAULT"
    | "WING_SLOT_DEFAULT"
    | "GLOBAL_POLICY_DEFAULT"
    | "DEFAULT_FALLBACK"
    | string;
  sample_dates?: Array<{
    date: string;
    time: string;
    minutes: number;
  }>;
  batch_overview?: BatchClassesOverview | null;
}

let nodeSeq = 1;
function makeTopicNode(topic = ""): DspDraftTopicNode {
  return { id: `tn-${nodeSeq++}`, topic, children: [] };
}

function makeEmptyLectureRow(weekNo: number, defaultMins: number): DspDraftRow {
  return {
    week_no: weekNo,
    lecture_name: "",
    planned_days: 1,
    planned_classes: 1,
    planned_minutes: defaultMins,
    minutes_manual: false,
    topics: [makeTopicNode()],
  };
}

function updateNodeInTree(
  nodes: DspDraftTopicNode[],
  targetId: string,
  fn: (n: DspDraftTopicNode) => DspDraftTopicNode
): DspDraftTopicNode[] {
  return nodes.map((n) =>
    n.id === targetId
      ? fn(n)
      : n.children.length > 0
        ? { ...n, children: updateNodeInTree(n.children, targetId, fn) }
        : n
  );
}

function removeNodeInTree(nodes: DspDraftTopicNode[], targetId: string): DspDraftTopicNode[] {
  return nodes
    .filter((n) => n.id !== targetId)
    .map((n) =>
      n.children.length > 0 ? { ...n, children: removeNodeInTree(n.children, targetId) } : n
    );
}

function countNamedNodes(nodes: DspDraftTopicNode[]): number {
  return nodes.reduce(
    (acc, n) => acc + (n.topic.trim() ? 1 : 0) + countNamedNodes(n.children),
    0
  );
}

interface SerializedTopicNode {
  topic: string;
  subtopics: string[];
  children: SerializedTopicNode[];
}

function serializeTopicTree(nodes: DspDraftTopicNode[]): SerializedTopicNode[] {
  const out: SerializedTopicNode[] = [];
  for (const n of nodes) {
    const children = serializeTopicTree(n.children);
    const t = n.topic.trim();
    if (!t && children.length === 0) continue;
    out.push({
      topic: t || (children[0]?.topic ?? "Topic"),
      subtopics: children.map((c) => c.topic),
      children,
    });
  }
  return out;
}

function TopicNodeEditor({
  node,
  depth,
  canRemove,
  onChangeName,
  onAddChild,
  onRemove,
  onToggleCollapse,
}: {
  node: DspDraftTopicNode;
  depth: number;
  canRemove: boolean;
  onChangeName: (id: string, val: string) => void;
  onAddChild: (id: string) => void;
  onRemove: (id: string) => void;
  onToggleCollapse: (id: string) => void;
}) {
  const placeholder =
    depth === 0
      ? "Main Topic (e.g. Kinematics)"
      : depth === 1
        ? "Subtopic (e.g. 1D Motion)"
        : `Sub-topic Level ${depth + 1}`;

  return (
    <div
      className={
        depth === 0
          ? "p-2.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200 space-y-2"
          : "space-y-1.5"
      }
    >
      <div className="flex items-center gap-1.5">
        {node.children.length > 0 && (
          <button
            type="button"
            onClick={() => onToggleCollapse(node.id)}
            title={node.collapsed ? "Expand sub-topics" : "Collapse sub-topics"}
            className="p-1 rounded-[4px] border border-slate-200 bg-white text-[#010440] shrink-0"
          >
            {node.collapsed ? (
              <ChevronRight className="w-3 h-3" />
            ) : (
              <ChevronDown className="w-3 h-3" />
            )}
          </button>
        )}
        <input
          type="text"
          value={node.topic}
          onChange={(e) => onChangeName(node.id, e.target.value)}
          placeholder={placeholder}
          className={`flex-1 px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white text-[#010440] ${
            depth === 0 ? "font-semibold text-xs" : "text-[11px]"
          }`}
        />
        {node.children.length > 0 && node.collapsed && (
          <span className="px-1.5 py-0.5 rounded-[4px] bg-white border border-slate-200 tabular-nums text-[10px] text-slate-500 shrink-0">
            +{node.children.length}
          </span>
        )}
        {depth < 7 && (
          <button
            type="button"
            onClick={() => onAddChild(node.id)}
            title="Add nested sub-topic inside this topic"
            className="inline-flex items-center gap-0.5 px-2 py-1.5 rounded-[4px] border border-slate-200 bg-white hover:border-[#3B4FBF]/45 text-[10px] font-semibold text-[#3B4FBF] whitespace-nowrap shrink-0"
          >
            <Plus className="w-3 h-3" />
            Sub
          </button>
        )}
        {canRemove && (
          <button
            type="button"
            onClick={() => onRemove(node.id)}
            className="px-2 py-1 text-slate-400 hover:text-rose-700 font-bold shrink-0"
            title="Remove topic"
          >
            ×
          </button>
        )}
      </div>

      {node.children.length > 0 && !node.collapsed && (
        <div className="pl-3 border-l-2 border-[#CCD3D9] space-y-1.5">
          {node.children.map((child) => (
            <TopicNodeEditor
              key={child.id}
              node={child}
              depth={depth + 1}
              canRemove={true}
              onChangeName={onChangeName}
              onAddChild={onAddChild}
              onRemove={onRemove}
              onToggleCollapse={onToggleCollapse}
            />
          ))}
        </div>
      )}
    </div>
  );
}

export function DspPlanDrawer({
  open,
  onClose,
  meta,
  defaultCampusId,
  restrictedCampusId = null,
  presetFacultyId = null,
  presetSubject = null,
  lockFaculty = false,
  initialMode = "BATCH",
  masterPlanOptions = [],
  classLabelOptions = [],
  subjectOptionsOverride = [],
  onSaved,
}: {
  open: boolean;
  onClose: () => void;
  meta: BootstrapData | null;
  defaultCampusId: number;
  restrictedCampusId?: number | null;
  presetFacultyId?: number | null;
  presetSubject?: string | null;
  lockFaculty?: boolean;
  initialMode?: "MASTER" | "BATCH";
  masterPlanOptions?: Array<{ id: number; campus_id: number; subject: string; class_label?: string | null; title: string; total_lectures: number }>;
  classLabelOptions?: string[];
  subjectOptionsOverride?: string[];
  onSaved: (message: string) => Promise<void> | void;
}) {
  const todayIst = getTodayIstYmd();
  const [step, setStep] = useState<1 | 2>(1);
  const [planMode, setPlanMode] = useState<"MASTER" | "BATCH">(lockFaculty ? "BATCH" : initialMode);
  const [campusId, setCampusId] = useState<number>(defaultCampusId);
  const [ownerFacultyId, setOwnerFacultyId] = useState<string>(
    presetFacultyId ? String(presetFacultyId) : ""
  );
  const [batchDisplay, setBatchDisplay] = useState("");
  const [classLabel, setClassLabel] = useState("");
  const [selectedMasterPlanId, setSelectedMasterPlanId] = useState("");
  const [subject, setSubject] = useState(presetSubject || "");
  const [title, setTitle] = useState("");
  const [startDate, setStartDate] = useState(todayIst);
  const [defaultMins, setDefaultMins] = useState("80");
  const [defaultMinsManual, setDefaultMinsManual] = useState(false);
  const [ocsPreview, setOcsPreview] = useState<OcsSchedulePreview | null>(null);
  const [previewLoading, setPreviewLoading] = useState(false);
  const [rows, setRows] = useState<DspDraftRow[]>([makeEmptyLectureRow(1, 80)]);
  const [err, setErr] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  const [isWide, setIsWide] = useState(false);

  const effectiveCampusId = restrictedCampusId
    ? restrictedCampusId
    : campusId > 0
      ? campusId
      : defaultCampusId || meta?.campuses?.[0]?.id || 0;
  const wingDefaultMin = Math.max(
    20,
    Math.min(
      240,
      meta?.campuses?.find((c) => c.id === effectiveCampusId)?.effective_default_period_minutes ??
        meta?.default_period_minutes ??
        80
    )
  );
  const effectiveOwnerFacultyId = lockFaculty && presetFacultyId
    ? String(presetFacultyId)
    : ownerFacultyId;
  const autoMin = Math.max(20, Math.min(240, Number(defaultMins) || wingDefaultMin));

  useEffect(() => {
    if (!open || defaultMinsManual) return;
    let cancelled = false;
    Promise.resolve().then(() => {
      if (cancelled) return;
      setDefaultMins(String(wingDefaultMin));
      setRows((prev) =>
        prev.map((r) =>
          r.minutes_manual ? r : { ...r, planned_minutes: r.planned_classes * wingDefaultMin }
        )
      );
    });
    return () => {
      cancelled = true;
    };
  }, [open, wingDefaultMin, defaultMinsManual]);

  useEffect(() => {
    if (!open || effectiveCampusId <= 0) return;
    let cancelled = false;
    const t = setTimeout(async () => {
      setPreviewLoading(true);
      try {
        const qs = new URLSearchParams({ campus_id: String(effectiveCampusId) });
        if (effectiveOwnerFacultyId) qs.set("faculty_id", effectiveOwnerFacultyId);
        if (batchDisplay.trim()) qs.set("batch_display", batchDisplay.trim());
        if (subject.trim()) qs.set("subject", subject.trim());
        if (startDate) qs.set("start_date", startDate);
        const res = await apiRequest<{ success: boolean; data: OcsSchedulePreview }>(
          `/governance/dsp/schedule-preview?${qs.toString()}`
        );
        if (cancelled) return;
        setOcsPreview(res.data);
        if (!defaultMinsManual && res.data.avg_minutes_per_class > 0) {
          const nextAuto = res.data.avg_minutes_per_class;
          setDefaultMins(String(nextAuto));
          setRows((prev) =>
            prev.map((r) =>
              r.minutes_manual ? r : { ...r, planned_minutes: r.planned_classes * nextAuto }
            )
          );
        }
      } catch {
        if (!cancelled) setOcsPreview(null);
      } finally {
        if (!cancelled) setPreviewLoading(false);
      }
    }, 260);

    return () => {
      cancelled = true;
      clearTimeout(t);
    };
  }, [open, effectiveCampusId, effectiveOwnerFacultyId, batchDisplay, subject, startDate, defaultMinsManual]);

  function resetAndClose() {
    setStep(1);
    setErr(null);
    setPlanMode(lockFaculty ? "BATCH" : initialMode);
    setOwnerFacultyId(presetFacultyId ? String(presetFacultyId) : "");
    setBatchDisplay("");
    setClassLabel("");
    setSelectedMasterPlanId("");
    setSubject(presetSubject || "");
    setTitle("");
    setStartDate(todayIst);
    setDefaultMinsManual(false);
    setRows([makeEmptyLectureRow(1, autoMin)]);
    onClose();
  }

  function handleNextStep() {
    setErr(null);
    if (!effectiveCampusId) {
      setErr("Please select Wing.");
      return;
    }
    if (planMode === "BATCH" && !effectiveOwnerFacultyId) {
      setErr("Please select Assigned Teacher first.");
      return;
    }
    if (planMode === "BATCH" && !batchDisplay.trim()) {
      setErr("Please enter or select Batch.");
      return;
    }
    if (planMode === "MASTER" && !classLabel.trim()) {
      setErr("Please select or enter Class Label (e.g. 11th NEET, 12th JEE).");
      return;
    }
    if (!subject.trim()) {
      setErr("Please select or enter Subject.");
      return;
    }
    if (!title.trim()) {
      setErr("Please enter Plan Title.");
      return;
    }
    if (!startDate) {
      setErr("Please select Start Date.");
      return;
    }
    setStep(2);
  }

  async function handleSubmit(e: React.FormEvent) {
    e.preventDefault();
    const isLinkingExistingMaster = planMode === "BATCH" && Boolean(selectedMasterPlanId);
    if (step === 1 && !isLinkingExistingMaster) {
      handleNextStep();
      return;
    }
    setErr(null);

    if (isLinkingExistingMaster) {
      if (!effectiveCampusId || !batchDisplay.trim() || !startDate) {
        setErr("Select Wing, Batch, and Start Date to assign from the Master Plan.");
        return;
      }
      const matchedBatchRow = (meta?.batches || []).find(
        (b) =>
          b.campus_id === effectiveCampusId &&
          b.name.trim().toLowerCase() === batchDisplay.trim().toLowerCase()
      );
      setSaving(true);
      try {
        const res = await apiRequest<{ message?: string }>(
          `/governance/dsp/${selectedMasterPlanId}/assign-batch`,
          {
            method: "POST",
            body: JSON.stringify({
              batch_id: matchedBatchRow?.id ?? null,
              batch_display: batchDisplay.trim(),
              owner_faculty_id: effectiveOwnerFacultyId ? Number(effectiveOwnerFacultyId) : null,
              start_date: startDate,
              class_label: classLabel.trim() || null,
              default_minutes_per_lecture: autoMin,
            }),
          }
        );
        const msg = res.message || "Batch assigned from Master Lecture Plan.";
        resetAndClose();
        await onSaved(msg);
      } catch (error) {
        setErr(error instanceof ApiError ? error.message : "Failed to assign Master Plan to batch.");
      } finally {
        setSaving(false);
      }
      return;
    }

    const payloadLectures = rows
      .map((r, idx) => {
        const cleanedTopics = serializeTopicTree(r.topics);
        const lecName = r.lecture_name.trim();
        const topicSummary =
          cleanedTopics.length > 0 ? cleanedTopics.map((t) => t.topic).join(", ") : lecName;
        const pDays = Math.max(1, Number(r.planned_days) || 1);
        const pClasses = Math.max(1, Number(r.planned_classes) || 1);
        return {
          lecture_no: idx + 1,
          week_no: Math.max(1, Number(r.week_no) || 1),
          lecture_name: lecName || null,
          topic_name: topicSummary || null,
          topics: cleanedTopics,
          topic_planned_days: pDays,
          planned_sessions: pClasses,
          planned_minutes: r.minutes_manual
            ? Math.max(20, Number(r.planned_minutes) || pClasses * autoMin)
            : pClasses * autoMin,
        };
      })
      .filter((l) => Boolean(l.lecture_name) || (l.topics && l.topics.length > 0));

    if (payloadLectures.length === 0) {
      setErr("Add at least one Lecture Name or Topic before saving.");
      return;
    }

    const matchedBatchRow =
      planMode === "BATCH"
        ? (meta?.batches || []).find(
            (b) =>
              b.campus_id === effectiveCampusId &&
              b.name.trim().toLowerCase() === batchDisplay.trim().toLowerCase()
          )
        : undefined;

    setSaving(true);
    try {
      const res = await apiRequest<{ message?: string }>("/governance/dsp", {
        method: "POST",
        body: JSON.stringify({
          campus_id: effectiveCampusId,
          is_master_plan: planMode === "MASTER",
          class_label: classLabel.trim() || matchedBatchRow?.short_class_label || null,
          batch_id: planMode === "BATCH" ? (matchedBatchRow?.id ?? null) : null,
          owner_faculty_id: planMode === "BATCH" && effectiveOwnerFacultyId ? Number(effectiveOwnerFacultyId) : null,
          batch_display:
            planMode === "MASTER"
              ? `${classLabel.trim()} · ${subject.trim()} (Master)`
              : batchDisplay.trim(),
          subject: subject.trim(),
          title: title.trim(),
          start_date: startDate,
          default_minutes_per_lecture: autoMin,
          lectures: payloadLectures,
        }),
      });
      const msg = res.message || (planMode === "MASTER" ? "Subject + Class Master Lecture Plan created." : "Lecture Plan (DSP) created.");
      resetAndClose();
      await onSaved(msg);
    } catch (error) {
      setErr(error instanceof ApiError ? error.message : "Failed to create Lecture Plan.");
    } finally {
      setSaving(false);
    }
  }

  const wingFaculty = (meta?.faculty || []).filter(
    (f) =>
      f.is_active !== false &&
      (effectiveCampusId <= 0 ||
        f.home_campus_id === effectiveCampusId ||
        (f.visible_campus_ids || []).includes(effectiveCampusId))
  );
  const wingOptions = (meta?.campuses || [])
    .filter((c) => !restrictedCampusId || c.id === restrictedCampusId)
    .map((c) => ({
      value: String(c.id),
      code: c.code,
      label: c.name,
    }));
  const teacherOptions = wingFaculty.map((f) => ({
    value: String(f.id),
    code: f.faculty_code,
    label: f.name,
    sublabel: f.subject || undefined,
  }));
  const batchOptions = (meta?.batches || [])
    .filter((b) => effectiveCampusId <= 0 || b.campus_id === effectiveCampusId)
    .map((b) => ({
      value: b.name,
      label: b.name,
    }));
  const subjectOptions = Array.from(
    new Set(
      [
        "Physics",
        "Chemistry",
        "Mathematics",
        "Biology",
        "Botany",
        "Zoology",
        ...subjectOptionsOverride,
        ...wingFaculty.map((f) => f.subject?.trim()).filter(Boolean),
        ...(meta?.faculty || []).map((f) => f.subject?.trim()).filter(Boolean),
      ] as string[]
    )
  )
    .sort((a, b) => a.localeCompare(b))
    .map((subj) => ({ value: subj, label: subj }));
  const mergedClassLabelOptions = Array.from(
    new Set(
      [
        "11th NEET",
        "12th NEET",
        "11th JEE",
        "12th JEE",
        "Target",
        "Foundation",
        ...classLabelOptions,
        ...(meta?.batches || [])
          .filter((b) => effectiveCampusId <= 0 || b.campus_id === effectiveCampusId)
          .map((b) => b.short_class_label?.trim())
          .filter(Boolean),
      ] as string[]
    )
  )
    .sort((a, b) => a.localeCompare(b))
    .map((lbl) => ({ value: lbl, label: lbl }));
  const eligibleMasterPlans = masterPlanOptions.filter(
    (m) => effectiveCampusId <= 0 || m.campus_id === effectiveCampusId
  );
  const selectedTeacher = (meta?.faculty || []).find(
    (f) => String(f.id) === effectiveOwnerFacultyId
  );
  const selectedCampus = (meta?.campuses || []).find((c) => c.id === effectiveCampusId);

  return (
    <SideDrawer
      open={open}
      onClose={onClose}
      title={planMode === "MASTER" ? "Create Subject + Class Master Lecture Plan" : "Create Batch Execution Plan (DSP)"}
      subtitle={
        step === 1
          ? planMode === "MASTER"
            ? "Step 1 of 2 — Define Wing, Class & Subject for Reusable Master Plan"
            : "Step 1 of 2 — Select Wing, Teacher & Auto-Connect to OCS Weekly Classes"
          : "Step 2 of 2 — Add Lectures with Nested Topics & Subtopics"
      }
      widthClass={isWide ? "max-w-5xl" : "max-w-3xl"}
    >
      <form onSubmit={handleSubmit} className="space-y-4 text-xs">
        <div className="grid grid-cols-2 gap-2">
          <button
            type="button"
            onClick={() => setStep(1)}
            className={`px-3 py-2 rounded-[4px] border text-left font-semibold btn-tactile ${
              step === 1
                ? "bg-[#010440] text-white border-[#010440]"
                : "bg-white text-[#010440] border-slate-200 hover:border-[#3B4FBF]/45"
            }`}
          >
            <span className="text-[10px] tabular-nums block opacity-80">STEP 1</span>
            {planMode === "MASTER" ? "Class & Subject Setup" : "Teacher & OCS Connection"}
          </button>
          <button
            type="button"
            onClick={handleNextStep}
            className={`px-3 py-2 rounded-[4px] border text-left font-semibold btn-tactile ${
              step === 2
                ? "bg-[#010440] text-white border-[#010440]"
                : "bg-white text-[#010440] border-slate-200 hover:border-[#3B4FBF]/45"
            }`}
          >
            <span className="text-[10px] tabular-nums block opacity-80">STEP 2</span>
            Lectures &amp; Nested Topics ({rows.length})
          </button>
        </div>

        {err && (
          <div role="alert" className="px-3 py-2 rounded-[4px] border border-rose-200 bg-rose-50 text-rose-800 text-xs font-semibold">
            {err}
          </div>
        )}

        {step === 1 ? (
          <div className="card-clean rounded-[4px] bg-white p-4 space-y-3">
            {!lockFaculty && (
              <div className="grid grid-cols-2 gap-2 p-1 rounded-[4px] bg-[#F6F8FA] border border-slate-200">
                <button
                  type="button"
                  onClick={() => {
                    setPlanMode("MASTER");
                    setSelectedMasterPlanId("");
                  }}
                  className={`px-2.5 py-1.5 rounded-[4px] text-[11px] font-bold transition-colors ${
                    planMode === "MASTER"
                      ? "bg-[#010440] text-white"
                      : "bg-transparent text-slate-700 hover:bg-white"
                  }`}
                >
                  Subject + Class Master Plan (Shared)
                </button>
                <button
                  type="button"
                  onClick={() => setPlanMode("BATCH")}
                  className={`px-2.5 py-1.5 rounded-[4px] text-[11px] font-bold transition-colors ${
                    planMode === "BATCH"
                      ? "bg-[#010440] text-white"
                      : "bg-transparent text-slate-700 hover:bg-white"
                  }`}
                >
                  Batch Execution Plan
                </button>
              </div>
            )}

            {planMode === "MASTER" && (
              <div className="p-2.5 rounded-[4px] border border-[#3B4FBF]/25 bg-[#EEF2FF]/60 text-[11px] text-[#010440]">
                <strong>One Master Plan per Subject + Class:</strong> Build the canonical lectures once, then assign to multiple batches &amp; teachers with separate class/batch/teacher progress reports.
              </div>
            )}

            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <div className="space-y-1">
                <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                  Wing *
                </span>
                <FlatSelect
                  value={String(effectiveCampusId || "")}
                  disabled={Boolean(restrictedCampusId)}
                  options={wingOptions}
                  placeholder="Select Wing..."
                  searchPlaceholder="Search wing..."
                  searchable={wingOptions.length > 5}
                  required
                  onChange={(val) => {
                    setCampusId(Number(val));
                    setSelectedMasterPlanId("");
                    if (!lockFaculty) setOwnerFacultyId("");
                  }}
                />
              </div>

              <div className="space-y-1">
                <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                  Class Label {planMode === "MASTER" ? "*" : "(optional)"}
                </span>
                <FlatSelect
                  value={classLabel}
                  options={mergedClassLabelOptions}
                  placeholder="e.g. 11th NEET, 12th JEE"
                  searchPlaceholder="Search or type class..."
                  allowCustom
                  searchable
                  clearable
                  required={planMode === "MASTER"}
                  emptyText="Type class label above"
                  onChange={(val) => setClassLabel(val)}
                />
              </div>

              {planMode === "BATCH" && eligibleMasterPlans.length > 0 && (
                <div className="sm:col-span-2 space-y-1">
                  <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                    Link to Existing Subject + Class Master Plan (optional — skips manual lectures)
                  </span>
                  <select
                    value={selectedMasterPlanId}
                    onChange={(e) => {
                      const val = e.target.value;
                      setSelectedMasterPlanId(val);
                      const picked = eligibleMasterPlans.find((m) => String(m.id) === val);
                      if (picked) {
                        setSubject(picked.subject);
                        if (picked.class_label) setClassLabel(picked.class_label);
                        if (!title.trim()) setTitle(picked.title);
                      }
                    }}
                    className="w-full px-2.5 py-2 border border-slate-200 rounded-[4px] bg-white text-[#010440]"
                  >
                    <option value="">-- Create Custom Lectures Manually --</option>
                    {eligibleMasterPlans.map((m) => (
                      <option key={m.id} value={m.id}>
                        {m.class_label ? `${m.class_label} · ` : ""}
                        {m.subject} — {m.title} ({m.total_lectures} lec)
                      </option>
                    ))}
                  </select>
                </div>
              )}

              {planMode === "BATCH" && (
                <div className="space-y-1">
                  <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                    Assigned Teacher *
                  </span>
                  {lockFaculty && selectedTeacher ? (
                    <div className="w-full px-2.5 py-2 border border-[#3B4FBF]/30 rounded-[4px] bg-[#EEF2FF]/70 text-[#010440] text-xs font-semibold flex items-center justify-between gap-2">
                      <span className="truncate">
                        <span className="inline-block px-1.5 py-0.5 mr-1.5 rounded-[3px] bg-[#010440] text-white text-[10px] font-bold">
                          {selectedTeacher.faculty_code}
                        </span>
                        {selectedTeacher.name}
                      </span>
                      <span className="text-[10px] font-bold uppercase text-[#3B4FBF] shrink-0">
                        Locked
                      </span>
                    </div>
                  ) : (
                    <FlatSelect
                      value={effectiveOwnerFacultyId}
                      options={teacherOptions}
                      placeholder="Select Teacher..."
                      searchPlaceholder="Search by code, name or subject..."
                      searchable
                      clearable
                      required
                      emptyText="No teacher found in this wing"
                      onChange={(val) => {
                        setOwnerFacultyId(val);
                        const f = (meta?.faculty || []).find((x) => String(x.id) === val);
                        if (f?.subject && !subject.trim()) {
                          setSubject(f.subject);
                        }
                      }}
                    />
                  )}
                </div>
              )}

              {planMode === "BATCH" && (
                <div className="space-y-1">
                  <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                    Batch *
                  </span>
                  <FlatSelect
                    value={batchDisplay}
                    options={batchOptions}
                    placeholder="Select or type batch (e.g. NEET-A1)"
                    searchPlaceholder="Search or type new batch..."
                    allowCustom
                    searchable
                    clearable
                    required
                    emptyText="No saved batches — type custom name above"
                    onChange={(val) => {
                      setBatchDisplay(val);
                      const matched = (meta?.batches || []).find(
                        (b) => b.campus_id === effectiveCampusId && b.name.toLowerCase() === val.toLowerCase()
                      );
                      if (matched?.short_class_label && !classLabel.trim()) {
                        setClassLabel(matched.short_class_label);
                      }
                    }}
                  />
                </div>
              )}

              <div className="space-y-1">
                <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                  Subject *
                </span>
                <FlatSelect
                  value={subject}
                  options={subjectOptions}
                  placeholder="Select or type subject (e.g. Physics)"
                  searchPlaceholder="Search or type subject..."
                  allowCustom
                  searchable
                  clearable
                  required
                  emptyText="Type subject name above"
                  onChange={(val) => setSubject(val)}
                />
              </div>

              <label className="space-y-1">
                <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                  Plan Title *
                </span>
                <input
                  type="text"
                  required
                  value={title}
                  onChange={(e) => setTitle(e.target.value)}
                  placeholder={planMode === "MASTER" ? "11th NEET Physics Master Plan" : "Mechanics DSP Q4"}
                  className="w-full px-2.5 py-2 border border-slate-200 rounded-[4px] bg-white text-[#010440]"
                />
              </label>

              <label className="space-y-1">
                <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                  Start Date *
                </span>
                <input
                  type="date"
                  required
                  value={startDate}
                  onChange={(e) => setStartDate(e.target.value)}
                  className="w-full px-2.5 py-2 border border-slate-200 rounded-[4px] bg-white tabular-nums text-[#010440]"
                />
              </label>
            </div>

            {planMode === "BATCH" && selectedMasterPlanId && (
              <div className="flex justify-end pt-2 border-t border-slate-200">
                <button
                  type="submit"
                  disabled={saving}
                  className="inline-flex items-center gap-1.5 px-4 py-2 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile disabled:opacity-60"
                >
                  <Plus className="w-3.5 h-3.5" />
                  {saving ? "Assigning..." : "Clone & Assign Master Plan to Batch"}
                </button>
              </div>
            )}

            <div className="p-3 rounded-[4px] bg-[#F6F8FA] border border-slate-200 space-y-2 tabular-nums">
              <div className="flex flex-wrap items-center justify-between gap-2">
                <span className="text-[10px] font-bold uppercase text-[#4B71BF]">
                  Connected OCS Weekly Classes &amp; Teacher Duration
                </span>
                <div className="flex items-center gap-1.5 text-[11px]">
                  <span className="text-slate-600 font-semibold">Min / Class:</span>
                  <input
                    type="number"
                    min={20}
                    max={240}
                    step={5}
                    aria-label="Defined minutes per class"
                    value={defaultMins}
                    onChange={(e) => {
                      const raw = e.target.value;
                      setDefaultMins(raw);
                      setDefaultMinsManual(true);
                      const nextM = Math.max(20, Math.min(240, Number(raw) || wingDefaultMin));
                      setRows((prev) =>
                        prev.map((r) =>
                          r.minutes_manual ? r : { ...r, planned_minutes: r.planned_classes * nextM }
                        )
                      );
                    }}
                    className="w-16 px-1.5 py-0.5 border border-slate-300 rounded-[4px] bg-white font-bold text-[#010440] text-center tabular-nums"
                  />
                  {defaultMinsManual && ocsPreview?.avg_minutes_per_class ? (
                    <button
                      type="button"
                      onClick={() => {
                        setDefaultMinsManual(false);
                        setDefaultMins(String(ocsPreview.avg_minutes_per_class));
                        const nextM = ocsPreview.avg_minutes_per_class;
                        setRows((prev) =>
                          prev.map((r) =>
                            r.minutes_manual ? r : { ...r, planned_minutes: r.planned_classes * nextM }
                          )
                        );
                      }}
                      className="px-1.5 py-0.5 rounded-[3px] border border-[#3B4FBF]/40 bg-[#EEF2FF] text-[#3B4FBF] text-[10px] font-bold"
                    >
                      Auto ({ocsPreview.avg_minutes_per_class}m)
                    </button>
                  ) : (
                    <span className="text-[10px] font-semibold text-slate-500">
                      {previewLoading ? "Syncing..." : "Auto"}
                    </span>
                  )}
                </div>
              </div>
              {ocsPreview && ocsPreview.classes_found > 0 ? (
                <div className="space-y-1.5">
                  <div className="text-[11px] text-slate-600">
                    Week ({ocsPreview.week_start} → {ocsPreview.week_end}):{" "}
                    <strong className="text-[#010440]">
                      {ocsPreview.classes_in_week} class(es)/week
                    </strong>{" "}
                    ·{" "}
                    <strong className="text-[#010440]">
                      {ocsPreview.total_minutes_in_week} min/week
                    </strong>{" "}
                    · source:{" "}
                    <span className="tabular-nums text-[#3B4FBF] font-semibold">
                      {ocsPreview.source === "OCS_WEEK"
                        ? "This Week DPR"
                        : ocsPreview.source === "OCS_SLOTS_WEEK"
                          ? "Draft / Scheduled OCS"
                          : ocsPreview.source === "OCS_RECENT"
                            ? "Recent Batch OCS Avg"
                            : "Teacher OCS Avg"}
                    </span>
                  </div>
                  {ocsPreview.sample_dates && ocsPreview.sample_dates.length > 0 && (
                    <div className="flex flex-wrap gap-1">
                      {ocsPreview.sample_dates.map((s, idx) => (
                        <span
                          key={`sd-${idx}`}
                          className="px-1.5 py-0.5 rounded-[3px] bg-white border border-slate-200 tabular-nums text-[10px] text-[#010440]"
                        >
                          {s.date.slice(5)} · {s.time} ({s.minutes}m)
                        </span>
                      ))}
                    </div>
                  )}
                </div>
              ) : (
                <div className="text-[11px] text-slate-500">
                  {ocsPreview?.source === "WING_POLICY_DEFAULT"
                    ? `No OCS classes scheduled yet for this batch/subject — using this Wing's configured Period Duration (${autoMin} min/class from Settings). You can edit Min / Class above.`
                    : ocsPreview?.source === "WING_SLOT_DEFAULT"
                      ? `No OCS classes scheduled yet for this batch/subject — using Wing Standard Slot average (${autoMin} min/class). You can edit Min / Class above.`
                      : `No OCS classes scheduled yet for this batch/subject — using Global Default Period Duration (${autoMin} min/class from Settings). Define Min / Class above or publish OCS classes.`}
                </div>
              )}
            </div>

            {batchDisplay.trim() && ocsPreview?.batch_overview && (
              <div className="p-3 rounded-[4px] bg-white border border-[#3B4FBF]/25 space-y-2 tabular-nums">
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <span className="text-[10px] font-bold uppercase text-[#010440]">
                    Batch &ldquo;{ocsPreview.batch_overview.batch_display}&rdquo; — All Running Classes &amp; Assigned Plans
                  </span>
                  <div className="flex flex-wrap items-center gap-1.5 text-[10px] font-bold">
                    <span className="px-1.5 py-0.5 rounded-[3px] bg-[#010440] text-white">
                      {ocsPreview.batch_overview.total_classes} classes ({ocsPreview.batch_overview.total_minutes}m)
                    </span>
                    <span className="px-1.5 py-0.5 rounded-[3px] bg-[#99A637]/20 text-[#495113]">
                      {ocsPreview.batch_overview.plans_assigned_count} planned
                    </span>
                    {ocsPreview.batch_overview.unplanned_streams_count > 0 && (
                      <span className="px-1.5 py-0.5 rounded-[3px] bg-amber-50 border border-amber-200 text-amber-900">
                        {ocsPreview.batch_overview.unplanned_streams_count} need plan
                      </span>
                    )}
                  </div>
                </div>
                {ocsPreview.batch_overview.streams.length === 0 ? (
                  <div className="text-[11px] text-slate-500">
                    Is batch ki abhi koi scheduled class ya active plan nahi mila ({ocsPreview.batch_overview.week_start} → {ocsPreview.batch_overview.week_end}).
                  </div>
                ) : (
                  <div className="divide-y divide-slate-100 rounded-[4px] border border-slate-200 overflow-hidden">
                    {ocsPreview.batch_overview.streams.map((st, idx) => {
                      const ap = st.assigned_plan;
                      const al = ap?.active_lecture;
                      const isThisStream =
                        st.subject.toLowerCase() === subject.trim().toLowerCase() &&
                        (!effectiveOwnerFacultyId || String(st.faculty_id || "") === effectiveOwnerFacultyId);
                      return (
                        <div
                          key={`${st.subject}-${st.faculty_id || idx}`}
                          className={`px-2.5 py-2 flex flex-wrap items-center justify-between gap-2 text-[11px] ${
                            isThisStream ? "bg-[#EEF2FF]/70" : "bg-white"
                          }`}
                        >
                          <div className="min-w-0 space-y-0.5">
                            <div className="flex flex-wrap items-center gap-1.5">
                              <strong className="text-[#010440]">{st.subject}</strong>
                              <span className="px-1.5 py-0.5 rounded-[3px] bg-[#F6F8FA] border border-slate-200 text-[10px] font-bold text-[#010440]">
                                {st.faculty_code || "TBA"}
                              </span>
                              <span className="text-slate-600">
                                {st.classes_count > 0
                                  ? `${st.classes_count} cls · ${st.total_minutes}m (${st.avg_minutes_per_class}m/cls)`
                                  : `Plan Only · ${st.avg_minutes_per_class}m/cls`}
                              </span>
                            </div>
                            {ap && (
                              <div className="text-[10px] text-[#495113] font-semibold">
                                Assigned: {ap.title} ({ap.completed_lectures}/{ap.total_lectures} done · {ap.overall_completion_pct}%)
                                {al
                                  ? ` · Active W${al.week_no}·L${al.lecture_no}: ${al.lecture_name} (${al.completion_pct}% · ${al.actual_minutes_spent}/${al.planned_minutes}m)`
                                  : ""}
                              </div>
                            )}
                            {st.slot_samples.length > 0 && (
                              <div className="text-[10px] text-slate-500">
                                {st.slot_samples.map((ss) => `${ss.date.slice(5)} ${ss.time} (${ss.room_no})`).join(" · ")}
                              </div>
                            )}
                          </div>
                          <div className="flex items-center gap-1.5 shrink-0">
                            {ap ? (
                              <span className="px-2 py-0.5 rounded-[3px] bg-[#99A637]/20 border border-[#99A637]/60 text-[10px] font-bold text-[#495113]">
                                Plan Active
                              </span>
                            ) : (
                              <span className="px-2 py-0.5 rounded-[3px] bg-amber-50 border border-amber-200 text-[10px] font-bold text-amber-900">
                                No Plan Yet
                              </span>
                            )}
                            {!lockFaculty && st.faculty_id && !isThisStream && (
                              <button
                                type="button"
                                onClick={() => {
                                  setOwnerFacultyId(String(st.faculty_id));
                                  setSubject(st.subject);
                                  if (st.avg_minutes_per_class > 0 && !defaultMinsManual) {
                                    setDefaultMins(String(st.avg_minutes_per_class));
                                  }
                                }}
                                className="px-2 py-0.5 rounded-[3px] border border-[#3B4FBF]/40 bg-white hover:bg-[#3B4FBF] hover:text-white text-[#3B4FBF] text-[10px] font-bold"
                              >
                                Use
                              </button>
                            )}
                          </div>
                        </div>
                      );
                    })}
                  </div>
                )}
              </div>
            )}

            <div className="pt-3 border-t border-slate-100 flex items-center justify-end gap-2">
              <button
                type="button"
                onClick={onClose}
                className="px-3 py-1.5 rounded-[4px] border border-slate-200 bg-white text-xs font-semibold text-[#010440] btn-tactile"
              >
                Cancel
              </button>
              <button
                type="button"
                onClick={handleNextStep}
                className="px-4 py-1.5 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile"
              >
                Next: Add Lectures →
              </button>
            </div>
          </div>
        ) : (
          <div className="space-y-3">
            <div className="px-3.5 py-2.5 rounded-[4px] bg-[#010440] text-white flex flex-wrap items-center justify-between gap-2 text-[11px]">
              <div className="space-y-0.5 min-w-0">
                <div className="font-bold truncate">
                  {title} — {batchDisplay} · {subject}
                </div>
                <div className="text-[#CCD3D9] tabular-nums text-[10px]">
                  {selectedCampus?.code || "Wing"} · Teacher:{" "}
                  {selectedTeacher
                    ? `${selectedTeacher.faculty_code} (${selectedTeacher.name})`
                    : "—"}{" "}
                  · Per Class: {autoMin}m
                  {ocsPreview && ocsPreview.classes_in_week > 0
                    ? ` (${ocsPreview.classes_in_week}/wk)`
                    : ""}
                </div>
              </div>
              <button
                type="button"
                onClick={() => setStep(1)}
                className="px-2.5 py-1 rounded-[4px] border border-white/30 bg-white/10 hover:bg-white/20 text-[11px] font-semibold shrink-0"
              >
                Edit Details
              </button>
            </div>

            {(() => {
              const totalClasses = rows.reduce((a, r) => a + Math.max(1, Number(r.planned_classes) || 1), 0);
              const totalMinutes = rows.reduce(
                (a, r) =>
                  a +
                  (r.minutes_manual
                    ? Math.max(20, Number(r.planned_minutes) || 0)
                    : Math.max(1, Number(r.planned_classes) || 1) * autoMin),
                0
              );
              const weeklyRate = ocsPreview?.classes_in_week || 0;
              const estWeeks = weeklyRate > 0 ? (totalClasses / weeklyRate).toFixed(1) : null;
              return (
                <div className="grid grid-cols-2 sm:grid-cols-4 gap-2 text-[11px] tabular-nums">
                  <div className="p-2 rounded-[4px] bg-[#F6F8FA] border border-slate-200">
                    <div className="text-[9px] font-bold uppercase text-slate-500">Total Lectures</div>
                    <div className="font-bold text-sm text-[#010440]">{rows.length}</div>
                  </div>
                  <div className="p-2 rounded-[4px] bg-[#F6F8FA] border border-slate-200">
                    <div className="text-[9px] font-bold uppercase text-slate-500">Classes Allotted</div>
                    <div className="font-bold text-sm text-[#010440]">{totalClasses} cls</div>
                  </div>
                  <div className="p-2 rounded-[4px] bg-[#EEF2FF] border border-[#3B4FBF]/30">
                    <div className="text-[9px] font-bold uppercase text-[#3B4FBF]">Total Defined Time</div>
                    <div className="font-bold text-sm text-[#3B4FBF]">
                      {totalMinutes}m ({(totalMinutes / 60).toFixed(1)}h)
                    </div>
                  </div>
                  <div className="p-2 rounded-[4px] bg-[#99A637]/15 border border-[#99A637]/50">
                    <div className="text-[9px] font-bold uppercase text-[#495113]">Est. Duration</div>
                    <div className="font-bold text-sm text-[#495113]">
                      {estWeeks ? `~${estWeeks} wk (${weeklyRate}/wk)` : `${autoMin}m / cls`}
                    </div>
                  </div>
                </div>
              );
            })()}

            <div className="flex flex-wrap items-center justify-between gap-2">
              <span className="text-[10px] font-bold uppercase text-[#4B71BF]">
                Lecture Cards ({rows.length})
              </span>
              <div className="flex flex-wrap items-center gap-1.5">
                <button
                  type="button"
                  onClick={() => setRows((prev) => prev.map((r) => ({ ...r, collapsed: false })))}
                  className="px-2 py-1 rounded-[4px] border border-slate-200 bg-white hover:border-[#3B4FBF]/45 text-[11px] font-semibold text-[#010440]"
                >
                  Expand All
                </button>
                <button
                  type="button"
                  onClick={() => setRows((prev) => prev.map((r) => ({ ...r, collapsed: true })))}
                  className="px-2 py-1 rounded-[4px] border border-slate-200 bg-white hover:border-[#3B4FBF]/45 text-[11px] font-semibold text-[#010440]"
                >
                  Collapse All
                </button>
                <button
                  type="button"
                  onClick={() => setIsWide((v) => !v)}
                  className="inline-flex items-center gap-1 px-2 py-1 rounded-[4px] border border-slate-200 bg-white hover:border-[#3B4FBF]/45 text-[11px] font-semibold text-[#3B4FBF]"
                  title={isWide ? "Switch to normal width" : "Switch to wide view"}
                >
                  {isWide ? (
                    <>
                      <Minimize2 className="w-3 h-3" />
                      Compact
                    </>
                  ) : (
                    <>
                      <Maximize2 className="w-3 h-3" />
                      Wide
                    </>
                  )}
                </button>
              </div>
            </div>

            <div className="space-y-3">
              {rows.map((row, lIdx) => {
                const autoMinsVal = row.planned_classes * autoMin;
                const displayMins = row.minutes_manual ? row.planned_minutes : autoMinsVal;
                const topicCount = countNamedNodes(row.topics);
                return (
                  <div key={lIdx} className="card-clean rounded-[4px] bg-white overflow-hidden">
                    <div
                      onClick={() =>
                        setRows((prev) =>
                          prev.map((r, i) => (i === lIdx ? { ...r, collapsed: !r.collapsed } : r))
                        )
                      }
                      className={`px-3 py-2 bg-[#F6F8FA] flex items-center justify-between gap-2 cursor-pointer hover:bg-slate-100/80 ${
                        row.collapsed ? "" : "border-b border-slate-200"
                      }`}
                    >
                      <div className="flex items-center gap-2 min-w-0">
                        {row.collapsed ? (
                          <ChevronRight className="w-3.5 h-3.5 text-[#010440] shrink-0" />
                        ) : (
                          <ChevronDown className="w-3.5 h-3.5 text-[#010440] shrink-0" />
                        )}
                        <span className="px-1.5 py-0.5 rounded-[4px] bg-[#010440] text-white tabular-nums font-bold text-[10px] shrink-0">
                          L{lIdx + 1}
                        </span>
                        <span className="font-bold text-[#010440] text-[11px] truncate">
                          W{row.week_no} · {row.lecture_name.trim() || `Lecture ${lIdx + 1}`}
                        </span>
                        {row.collapsed && (
                          <span className="text-[10px] tabular-nums text-slate-500 whitespace-nowrap shrink-0">
                            ({row.planned_days}d · {row.planned_classes}c · {displayMins}m · {topicCount}t)
                          </span>
                        )}
                      </div>
                      {rows.length > 1 && (
                        <button
                          type="button"
                          onClick={(e) => {
                            e.stopPropagation();
                            setRows((prev) => prev.filter((_, i) => i !== lIdx));
                          }}
                          className="text-[11px] font-semibold text-rose-700 hover:underline shrink-0"
                        >
                          Remove
                        </button>
                      )}
                    </div>

                    {!row.collapsed && (
                    <div className="p-3 space-y-3">
                      <div className="grid grid-cols-1 sm:grid-cols-6 gap-2">
                        <label className="space-y-1 sm:col-span-1">
                          <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                            Week #
                          </span>
                          <input
                            type="number"
                            min={1}
                            max={104}
                            value={row.week_no}
                            onChange={(e) => {
                              const v = Math.max(1, Number(e.target.value) || 1);
                              setRows((prev) =>
                                prev.map((r, i) => (i === lIdx ? { ...r, week_no: v } : r))
                              );
                            }}
                            className="w-full px-2 py-1.5 border border-slate-200 rounded-[4px] tabular-nums bg-white"
                          />
                        </label>
                        <label className="space-y-1 sm:col-span-5">
                          <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                            Lecture Name *
                          </span>
                          <input
                            type="text"
                            value={row.lecture_name}
                            onChange={(e) => {
                              const v = e.target.value;
                              setRows((prev) =>
                                prev.map((r, i) => (i === lIdx ? { ...r, lecture_name: v } : r))
                              );
                            }}
                            placeholder="e.g. Kinematics Foundation"
                            className="w-full px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white"
                          />
                        </label>
                      </div>

                      <div className="grid grid-cols-1 sm:grid-cols-3 gap-2.5">
                        <label className="space-y-1">
                          <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                            Days to Complete
                          </span>
                          <input
                            type="number"
                            min={1}
                            max={30}
                            value={row.planned_days}
                            onChange={(e) => {
                              const days = Math.max(1, Number(e.target.value) || 1);
                              setRows((prev) =>
                                prev.map((r, i) => (i === lIdx ? { ...r, planned_days: days } : r))
                              );
                            }}
                            className="w-full px-2 py-1.5 border border-slate-200 rounded-[4px] tabular-nums bg-white"
                          />
                        </label>
                        <label className="space-y-1">
                          <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                            Classes Allotted
                          </span>
                          <input
                            type="number"
                            min={1}
                            max={30}
                            value={row.planned_classes}
                            onChange={(e) => {
                              const cls = Math.max(1, Number(e.target.value) || 1);
                              setRows((prev) =>
                                prev.map((r, i) =>
                                  i === lIdx
                                    ? {
                                        ...r,
                                        planned_classes: cls,
                                        planned_minutes: cls * autoMin,
                                        minutes_manual: false,
                                      }
                                    : r
                                )
                              );
                            }}
                            className="w-full px-2 py-1.5 border border-slate-200 rounded-[4px] tabular-nums bg-white"
                          />
                        </label>
                        <div className="space-y-1">
                          <div className="flex items-center justify-between gap-1">
                            <span className="text-[10px] font-bold uppercase text-[#4B71BF]">
                              Min ({row.planned_classes}×{autoMin})
                            </span>
                            <button
                              type="button"
                              onClick={() =>
                                setRows((prev) =>
                                  prev.map((r, i) =>
                                    i === lIdx
                                      ? {
                                          ...r,
                                          minutes_manual: !r.minutes_manual,
                                          planned_minutes: r.planned_classes * autoMin,
                                        }
                                      : r
                                  )
                                )
                              }
                              className="text-[9px] font-semibold text-[#3B4FBF] hover:underline"
                            >
                              {row.minutes_manual ? "Auto" : "Custom"}
                            </button>
                          </div>
                          {row.minutes_manual ? (
                            <input
                              type="number"
                              min={20}
                              max={600}
                              step={5}
                              value={row.planned_minutes}
                              onChange={(e) => {
                                const v = Math.max(
                                  20,
                                  Math.min(600, Number(e.target.value) || autoMin)
                                );
                                setRows((prev) =>
                                  prev.map((r, i) => (i === lIdx ? { ...r, planned_minutes: v } : r))
                                );
                              }}
                              className="w-full px-2 py-1.5 border border-[#3B4FBF] rounded-[4px] tabular-nums bg-white"
                            />
                          ) : (
                            <div className="px-2 py-1.5 border border-slate-200 rounded-[4px] tabular-nums font-bold bg-[#F6F8FA] text-[#010440]">
                              {displayMins}m
                            </div>
                          )}
                        </div>
                      </div>

                      <div className="space-y-2 pt-2 border-t border-slate-100">
                        <div className="flex items-center justify-between gap-2">
                          <span className="text-[10px] font-bold uppercase text-[#4B71BF]">
                            Topic Tree ({countNamedNodes(row.topics)} topic/sub-topic)
                          </span>
                          <button
                            type="button"
                            onClick={() =>
                              setRows((prev) =>
                                prev.map((r, i) =>
                                  i === lIdx ? { ...r, topics: [...r.topics, makeTopicNode()] } : r
                                )
                              )
                            }
                            className="inline-flex items-center gap-1 px-2 py-0.5 rounded-[4px] border border-slate-200 bg-white hover:border-[#3B4FBF]/45 text-[11px] font-semibold text-[#3B4FBF]"
                          >
                            <Plus className="w-3 h-3" />
                            Add Topic
                          </button>
                        </div>

                        <div className="space-y-2">
                          {row.topics.map((tp) => (
                            <TopicNodeEditor
                              key={tp.id}
                              node={tp}
                              depth={0}
                              canRemove={row.topics.length > 1}
                              onChangeName={(id, val) =>
                                setRows((prev) =>
                                  prev.map((r, i) =>
                                    i === lIdx
                                      ? {
                                          ...r,
                                          topics: updateNodeInTree(r.topics, id, (n) => ({
                                            ...n,
                                            topic: val,
                                          })),
                                        }
                                      : r
                                  )
                                )
                              }
                              onAddChild={(id) =>
                                setRows((prev) =>
                                  prev.map((r, i) =>
                                    i === lIdx
                                      ? {
                                          ...r,
                                          topics: updateNodeInTree(r.topics, id, (n) => ({
                                            ...n,
                                            children: [...n.children, makeTopicNode()],
                                          })),
                                        }
                                      : r
                                  )
                                )
                              }
                              onRemove={(id) =>
                                setRows((prev) =>
                                  prev.map((r, i) =>
                                    i === lIdx
                                      ? { ...r, topics: removeNodeInTree(r.topics, id) }
                                      : r
                                  )
                                )
                              }
                              onToggleCollapse={(id) =>
                                setRows((prev) =>
                                  prev.map((r, i) =>
                                    i === lIdx
                                      ? {
                                          ...r,
                                          topics: updateNodeInTree(r.topics, id, (n) => ({
                                            ...n,
                                            collapsed: !n.collapsed,
                                          })),
                                        }
                                      : r
                                  )
                                )
                              }
                            />
                          ))}
                        </div>
                      </div>
                    </div>
                    )}
                  </div>
                );
              })}
            </div>

            <button
              type="button"
              onClick={() => {
                const lastWk =
                  rows.length > 0 ? Math.max(1, Number(rows[rows.length - 1].week_no) || 1) : 1;
                setRows((prev) => [...prev, makeEmptyLectureRow(lastWk, autoMin)]);
              }}
              className="w-full py-2 rounded-[4px] border border-dashed border-[#3B4FBF]/50 bg-white hover:bg-[#F6F8FA] text-xs font-semibold text-[#3B4FBF] inline-flex items-center justify-center gap-1.5"
            >
              <Plus className="w-3.5 h-3.5" />
              Add Another Lecture (L{rows.length + 1})
            </button>

            <div className="pt-3 border-t border-slate-200 flex flex-wrap items-center justify-between gap-2">
              <div className="text-[11px] text-slate-600 tabular-nums">
                <strong>{rows.length}</strong> lec ·{" "}
                <strong>{rows.reduce((a, r) => a + countNamedNodes(r.topics), 0)}</strong> topics ·{" "}
                <strong>
                  {rows.reduce((a, r) => a + (Number(r.planned_days) || 1), 0)}
                </strong>{" "}
                days ·{" "}
                <strong>
                  {rows.reduce((a, r) => a + (Number(r.planned_classes) || 1), 0)}
                </strong>{" "}
                classes ·{" "}
                <strong>
                  {rows.reduce(
                    (a, r) => a + (r.minutes_manual ? r.planned_minutes : r.planned_classes * autoMin),
                    0
                  )}
                  m
                </strong>
              </div>
              <div className="flex items-center gap-2">
                <button
                  type="button"
                  onClick={() => setStep(1)}
                  className="px-3 py-1.5 rounded-[4px] border border-slate-200 bg-white text-xs font-semibold text-[#010440] btn-tactile"
                >
                  ← Back
                </button>
                <button
                  type="submit"
                  disabled={saving}
                  className="inline-flex items-center gap-1.5 px-4 py-1.5 rounded-[4px] border-0 bg-[#3B4FBF] hover:bg-[#010440] text-white text-xs font-semibold btn-tactile disabled:opacity-60"
                >
                  <Plus className="w-3.5 h-3.5" />
                  {saving
                    ? "Saving..."
                    : planMode === "MASTER"
                      ? "Save Subject + Class Master Plan"
                      : "Save Batch Execution Plan"}
                </button>
              </div>
            </div>
          </div>
        )}
      </form>
    </SideDrawer>
  );
}
