"use client";

import React, { useEffect, useState } from "react";
import { Plus } from "lucide-react";
import { SideDrawer } from "@/components/SideDrawer";
import { ApiError, apiRequest } from "@/lib/api";
import { getTodayIstYmd } from "@/lib/dateIst";
import type { BootstrapData } from "@/lib/types";

interface DspDraftTopic {
  topic: string;
  subtopics: string[];
}

interface DspDraftRow {
  week_no: number;
  lecture_no: number;
  lecture_name: string;
  planned_days: number;
  planned_classes: number;
  planned_minutes: number;
  minutes_manual?: boolean;
  topics: DspDraftTopic[];
}

interface OcsSchedulePreview {
  week_start: string;
  week_end: string;
  classes_found: number;
  classes_in_week: number;
  total_minutes_in_week: number;
  avg_minutes_per_class: number;
  source: "OCS_WEEK" | "OCS_RECENT" | "OCS_TEACHER_RECENT" | "DEFAULT_FALLBACK" | string;
}

function makeEmptyLectureRow(weekNo: number, lectureNo: number, defaultMins: number): DspDraftRow {
  return {
    week_no: weekNo,
    lecture_no: lectureNo,
    lecture_name: "",
    planned_days: 1,
    planned_classes: 1,
    planned_minutes: defaultMins,
    minutes_manual: false,
    topics: [{ topic: "", subtopics: [""] }],
  };
}

export function DspPlanDrawer({
  open,
  onClose,
  meta,
  defaultCampusId,
  onSaved,
}: {
  open: boolean;
  onClose: () => void;
  meta: BootstrapData | null;
  defaultCampusId: number;
  onSaved: (message: string) => Promise<void> | void;
}) {
  const todayIst = getTodayIstYmd();
  const [step, setStep] = useState<1 | 2>(1);
  const [campusId, setCampusId] = useState<number>(defaultCampusId);
  const [ownerFacultyId, setOwnerFacultyId] = useState<string>("");
  const [batchDisplay, setBatchDisplay] = useState("");
  const [subject, setSubject] = useState("");
  const [title, setTitle] = useState("");
  const [startDate, setStartDate] = useState(todayIst);
  const [defaultMins, setDefaultMins] = useState("80");
  const [ocsPreview, setOcsPreview] = useState<OcsSchedulePreview | null>(null);
  const [previewLoading, setPreviewLoading] = useState(false);
  const [rows, setRows] = useState<DspDraftRow[]>([makeEmptyLectureRow(1, 1, 80)]);
  const [err, setErr] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  const effectiveCampusId = campusId > 0 ? campusId : defaultCampusId || meta?.campuses?.[0]?.id || 0;

  useEffect(() => {
    if (!open || effectiveCampusId <= 0) return;
    let cancelled = false;
    const t = setTimeout(async () => {
      setPreviewLoading(true);
      try {
        const qs = new URLSearchParams({ campus_id: String(effectiveCampusId) });
        if (ownerFacultyId) qs.set("faculty_id", ownerFacultyId);
        if (batchDisplay.trim()) qs.set("batch_display", batchDisplay.trim());
        if (subject.trim()) qs.set("subject", subject.trim());
        if (startDate) qs.set("start_date", startDate);
        const res = await apiRequest<{ success: boolean; data: OcsSchedulePreview }>(
          `/governance/dsp/schedule-preview?${qs.toString()}`
        );
        if (cancelled) return;
        setOcsPreview(res.data);
        if (res.data.avg_minutes_per_class > 0) {
          const autoMin = res.data.avg_minutes_per_class;
          setDefaultMins(String(autoMin));
          setRows((prev) =>
            prev.map((r) =>
              r.minutes_manual ? r : { ...r, planned_minutes: r.planned_classes * autoMin }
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
  }, [open, effectiveCampusId, ownerFacultyId, batchDisplay, subject, startDate]);

  function resetAndClose() {
    setStep(1);
    setErr(null);
    setOwnerFacultyId("");
    setBatchDisplay("");
    setSubject("");
    setTitle("");
    setStartDate(todayIst);
    const defMin = Math.max(20, Math.min(240, Number(defaultMins) || 80));
    setRows([makeEmptyLectureRow(1, 1, defMin)]);
    onClose();
  }

  function handleNextStep() {
    setErr(null);
    if (!effectiveCampusId) {
      setErr("Please select Wing.");
      return;
    }
    if (!ownerFacultyId) {
      setErr("Please select Assigned Teacher first.");
      return;
    }
    if (!batchDisplay.trim()) {
      setErr("Please enter or select Batch.");
      return;
    }
    if (!subject.trim()) {
      setErr("Please enter Subject.");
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
    if (step === 1) {
      handleNextStep();
      return;
    }
    setErr(null);
    const defMin = Math.max(20, Math.min(240, Number(defaultMins) || 80));

    const payloadLectures = rows
      .map((r) => {
        const cleanedTopics = r.topics
          .map((t) => ({
            topic: t.topic.trim(),
            subtopics: t.subtopics.map((s) => s.trim()).filter(Boolean),
          }))
          .filter((t) => t.topic.length > 0 || t.subtopics.length > 0);
        const lecName = r.lecture_name.trim();
        const topicSummary =
          cleanedTopics.length > 0
            ? cleanedTopics.map((t) => t.topic || t.subtopics[0]).join(", ")
            : lecName;
        const subSummary = cleanedTopics
          .flatMap((t) => t.subtopics)
          .filter(Boolean)
          .join(", ");
        const pDays = Math.max(1, Number(r.planned_days) || 1);
        const pClasses = Math.max(1, Number(r.planned_classes) || 1);
        return {
          lecture_no: Math.max(1, Number(r.lecture_no) || 1),
          week_no: Math.max(1, Number(r.week_no) || 1),
          lecture_name: lecName || null,
          topic_name: topicSummary || null,
          subtopic: subSummary || null,
          topics: cleanedTopics,
          topic_planned_days: pDays,
          planned_sessions: pClasses,
          planned_minutes: Math.max(20, Number(r.planned_minutes) || pClasses * defMin),
        };
      })
      .filter((l) => Boolean(l.lecture_name) || (l.topics && l.topics.length > 0));

    if (payloadLectures.length === 0) {
      setErr("Add at least one Lecture Name or Topic before saving.");
      return;
    }

    setSaving(true);
    try {
      const res = await apiRequest<{ message?: string }>("/governance/dsp", {
        method: "POST",
        body: JSON.stringify({
          campus_id: effectiveCampusId,
          owner_faculty_id: Number(ownerFacultyId),
          batch_display: batchDisplay.trim(),
          subject: subject.trim(),
          title: title.trim(),
          start_date: startDate,
          default_minutes_per_lecture: defMin,
          lectures: payloadLectures,
        }),
      });
      const msg = res.message || "Master Lecture Plan (DSP) created.";
      resetAndClose();
      await onSaved(msg);
    } catch (error) {
      setErr(error instanceof ApiError ? error.message : "Failed to create Master Lecture Plan.");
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
  const selectedTeacher = (meta?.faculty || []).find((f) => String(f.id) === ownerFacultyId);
  const selectedCampus = (meta?.campuses || []).find((c) => c.id === effectiveCampusId);
  const autoMin = Math.max(20, Math.min(240, Number(defaultMins) || 80));

  return (
    <SideDrawer
      open={open}
      onClose={onClose}
      title="Create Master Lecture Plan (DSP)"
      subtitle={
        step === 1
          ? "Step 1 of 2 — Select Wing, Teacher & Auto-Connect to OCS Weekly Classes"
          : "Step 2 of 2 — Set Days, Classes, Lecture Name, Topics & Subtopics"
      }
      widthClass="max-w-3xl"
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
            <span className="text-[10px] font-mono block opacity-80">STEP 1</span>
            Teacher &amp; OCS Connection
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
            <span className="text-[10px] font-mono block opacity-80">STEP 2</span>
            Lectures, Topics &amp; Subtopics ({rows.length})
          </button>
        </div>

        {err && (
          <div className="px-3 py-2 rounded-[4px] border border-rose-200 bg-rose-50 text-rose-800 text-xs font-semibold">
            {err}
          </div>
        )}

        {step === 1 ? (
          <div className="card-clean rounded-[4px] bg-white p-4 space-y-3">
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <label className="space-y-1">
                <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                  Wing *
                </span>
                <select
                  value={effectiveCampusId}
                  onChange={(e) => {
                    setCampusId(Number(e.target.value));
                    setOwnerFacultyId("");
                  }}
                  required
                  className="w-full px-2.5 py-2 border border-slate-200 rounded-[4px] bg-white text-[#010440]"
                >
                  {(meta?.campuses || []).map((c) => (
                    <option key={c.id} value={c.id}>
                      {c.code} — {c.name}
                    </option>
                  ))}
                </select>
              </label>

              <label className="space-y-1">
                <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                  Assigned Teacher *
                </span>
                <select
                  value={ownerFacultyId}
                  onChange={(e) => {
                    setOwnerFacultyId(e.target.value);
                    const f = (meta?.faculty || []).find((x) => String(x.id) === e.target.value);
                    if (f?.subject && !subject.trim()) {
                      setSubject(f.subject);
                    }
                  }}
                  required
                  className="w-full px-2.5 py-2 border border-slate-200 rounded-[4px] bg-white text-[#010440]"
                >
                  <option value="">Select Teacher...</option>
                  {wingFaculty.map((f) => (
                    <option key={f.id} value={f.id}>
                      {f.faculty_code} — {f.name}
                      {f.subject ? ` (${f.subject})` : ""}
                    </option>
                  ))}
                </select>
              </label>

              <label className="space-y-1">
                <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                  Batch *
                </span>
                <input
                  type="text"
                  list="dsp-drawer-batch-options"
                  required
                  value={batchDisplay}
                  onChange={(e) => setBatchDisplay(e.target.value)}
                  placeholder="NEET-A1"
                  className="w-full px-2.5 py-2 border border-slate-200 rounded-[4px] bg-white text-[#010440]"
                />
                <datalist id="dsp-drawer-batch-options">
                  {(meta?.batches || [])
                    .filter((b) => effectiveCampusId <= 0 || b.campus_id === effectiveCampusId)
                    .map((b) => (
                      <option key={b.id} value={b.name} />
                    ))}
                </datalist>
              </label>

              <label className="space-y-1">
                <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                  Subject *
                </span>
                <input
                  type="text"
                  required
                  value={subject}
                  onChange={(e) => setSubject(e.target.value)}
                  placeholder="Physics"
                  className="w-full px-2.5 py-2 border border-slate-200 rounded-[4px] bg-white text-[#010440]"
                />
              </label>

              <label className="space-y-1">
                <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                  Plan Title *
                </span>
                <input
                  type="text"
                  required
                  value={title}
                  onChange={(e) => setTitle(e.target.value)}
                  placeholder="Mechanics DSP Q4"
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
                  className="w-full px-2.5 py-2 border border-slate-200 rounded-[4px] bg-white font-mono text-[#010440]"
                />
              </label>
            </div>

            {/* Live OCS Weekly Schedule Connection Box */}
            <div className="p-3 rounded-[4px] bg-[#F6F8FA] border border-slate-200 space-y-1 tabular-nums">
              <div className="flex flex-wrap items-center justify-between gap-2">
                <span className="text-[10px] font-bold uppercase text-[#4B71BF]">
                  Connected OCS Weekly Classes
                </span>
                <span className="font-mono text-[11px] font-bold text-[#010440]">
                  {previewLoading
                    ? "Calculating..."
                    : `Auto: ${autoMin} min / class`}
                </span>
              </div>
              {ocsPreview && ocsPreview.classes_found > 0 ? (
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
                  <span className="font-mono text-[#3B4FBF]">
                    {ocsPreview.source === "OCS_WEEK"
                      ? "This Week OCS"
                      : ocsPreview.source === "OCS_RECENT"
                        ? "Recent Batch OCS Avg"
                        : "Teacher OCS Avg"}
                  </span>
                </div>
              ) : (
                <div className="text-[11px] text-slate-500">
                  No OCS classes scheduled yet for this batch/subject — using {autoMin} min/class
                  (auto-updates once OCS classes are published).
                </div>
              )}
            </div>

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
                <div className="text-[#CCD3D9] font-mono text-[10px]">
                  {selectedCampus?.code || "Wing"} · Teacher:{" "}
                  {selectedTeacher
                    ? `${selectedTeacher.faculty_code} (${selectedTeacher.name})`
                    : "—"}{" "}
                  · OCS Avg: {autoMin}m/class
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

            <div className="space-y-3">
              {rows.map((row, lIdx) => (
                <div key={lIdx} className="card-clean rounded-[4px] bg-white overflow-hidden">
                  <div className="px-3 py-2 bg-[#F6F8FA] border-b border-slate-200 flex items-center justify-between gap-2">
                    <span className="font-bold text-[#010440] font-mono text-[11px]">
                      Week {row.week_no} · Lecture {row.lecture_no}
                    </span>
                    {rows.length > 1 && (
                      <button
                        type="button"
                        onClick={() => setRows((prev) => prev.filter((_, i) => i !== lIdx))}
                        className="text-[11px] font-semibold text-rose-700 hover:underline"
                      >
                        Remove Lecture
                      </button>
                    )}
                  </div>

                  <div className="p-3 space-y-3">
                    <div className="grid grid-cols-2 sm:grid-cols-6 gap-2">
                      <label className="space-y-1">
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
                          className="w-full px-2 py-1.5 border border-slate-200 rounded-[4px] font-mono bg-white"
                        />
                      </label>
                      <label className="space-y-1">
                        <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                          Lec #
                        </span>
                        <input
                          type="number"
                          min={1}
                          value={row.lecture_no}
                          onChange={(e) => {
                            const v = Math.max(1, Number(e.target.value) || 1);
                            setRows((prev) =>
                              prev.map((r, i) => (i === lIdx ? { ...r, lecture_no: v } : r))
                            );
                          }}
                          className="w-full px-2 py-1.5 border border-slate-200 rounded-[4px] font-mono bg-white"
                        />
                      </label>
                      <label className="space-y-1 col-span-2 sm:col-span-4">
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

                    <div className="grid grid-cols-3 gap-2">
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
                              prev.map((r, i) =>
                                i === lIdx ? { ...r, planned_days: days } : r
                              )
                            );
                          }}
                          className="w-full px-2 py-1.5 border border-slate-200 rounded-[4px] font-mono bg-white"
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
                          className="w-full px-2 py-1.5 border border-slate-200 rounded-[4px] font-mono bg-white"
                        />
                      </label>
                      <label className="space-y-1">
                        <span className="text-[10px] font-bold uppercase text-[#4B71BF] block">
                          Allotted Min (Auto)
                        </span>
                        <input
                          type="number"
                          min={20}
                          max={600}
                          step={5}
                          value={row.planned_minutes}
                          onChange={(e) => {
                            const v = Math.max(20, Math.min(600, Number(e.target.value) || autoMin));
                            setRows((prev) =>
                              prev.map((r, i) =>
                                i === lIdx
                                  ? { ...r, planned_minutes: v, minutes_manual: true }
                                  : r
                              )
                            );
                          }}
                          className="w-full px-2 py-1.5 border border-slate-200 rounded-[4px] font-mono bg-white"
                        />
                      </label>
                    </div>

                    <div className="space-y-2 pt-2 border-t border-slate-100">
                      <div className="flex items-center justify-between gap-2">
                        <span className="text-[10px] font-bold uppercase text-[#4B71BF]">
                          Topics &amp; Subtopics ({row.topics.length})
                        </span>
                        <button
                          type="button"
                          onClick={() =>
                            setRows((prev) =>
                              prev.map((r, i) =>
                                i === lIdx
                                  ? {
                                      ...r,
                                      topics: [...r.topics, { topic: "", subtopics: [""] }],
                                    }
                                  : r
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
                        {row.topics.map((tp, tIdx) => (
                          <div
                            key={tIdx}
                            className="p-2.5 rounded-[4px] bg-[#F6F8FA] border border-slate-200 space-y-2"
                          >
                            <div className="flex items-center gap-2">
                              <input
                                type="text"
                                value={tp.topic}
                                onChange={(e) => {
                                  const v = e.target.value;
                                  setRows((prev) =>
                                    prev.map((r, i) =>
                                      i === lIdx
                                        ? {
                                            ...r,
                                            topics: r.topics.map((x, j) =>
                                              j === tIdx ? { ...x, topic: v } : x
                                            ),
                                          }
                                        : r
                                    )
                                  );
                                }}
                                placeholder={`Topic ${tIdx + 1} (e.g. Kinematics)`}
                                className="flex-1 px-2.5 py-1.5 border border-slate-200 rounded-[4px] bg-white font-semibold text-[#010440]"
                              />
                              {row.topics.length > 1 && (
                                <button
                                  type="button"
                                  onClick={() =>
                                    setRows((prev) =>
                                      prev.map((r, i) =>
                                        i === lIdx
                                          ? {
                                              ...r,
                                              topics: r.topics.filter((_, j) => j !== tIdx),
                                            }
                                          : r
                                      )
                                    )
                                  }
                                  className="px-2 py-1 text-slate-400 hover:text-rose-700 font-bold"
                                  title="Remove topic"
                                >
                                  ×
                                </button>
                              )}
                            </div>

                            <div className="pl-3 border-l-2 border-[#CCD3D9] space-y-1.5">
                              {tp.subtopics.map((st, sIdx) => (
                                <div key={sIdx} className="flex items-center gap-1.5">
                                  <input
                                    type="text"
                                    value={st}
                                    onChange={(e) => {
                                      const v = e.target.value;
                                      setRows((prev) =>
                                        prev.map((r, i) =>
                                          i === lIdx
                                            ? {
                                                ...r,
                                                topics: r.topics.map((x, j) =>
                                                  j === tIdx
                                                    ? {
                                                        ...x,
                                                        subtopics: x.subtopics.map((sv, k) =>
                                                          k === sIdx ? v : sv
                                                        ),
                                                      }
                                                    : x
                                                ),
                                              }
                                            : r
                                        )
                                      );
                                    }}
                                    placeholder={`Subtopic ${sIdx + 1} (e.g. 1D Equations)`}
                                    className="flex-1 px-2 py-1 border border-slate-200 rounded-[4px] bg-white text-[11px]"
                                  />
                                  {tp.subtopics.length > 1 && (
                                    <button
                                      type="button"
                                      onClick={() =>
                                        setRows((prev) =>
                                          prev.map((r, i) =>
                                            i === lIdx
                                              ? {
                                                  ...r,
                                                  topics: r.topics.map((x, j) =>
                                                    j === tIdx
                                                      ? {
                                                          ...x,
                                                          subtopics: x.subtopics.filter(
                                                            (_, k) => k !== sIdx
                                                          ),
                                                        }
                                                      : x
                                                  ),
                                                }
                                              : r
                                          )
                                        )
                                      }
                                      className="px-1.5 py-0.5 text-slate-400 hover:text-rose-700 font-bold"
                                      title="Remove subtopic"
                                    >
                                      ×
                                    </button>
                                  )}
                                </div>
                              ))}
                              <button
                                type="button"
                                onClick={() =>
                                  setRows((prev) =>
                                    prev.map((r, i) =>
                                      i === lIdx
                                        ? {
                                            ...r,
                                            topics: r.topics.map((x, j) =>
                                              j === tIdx
                                                ? { ...x, subtopics: [...x.subtopics, ""] }
                                                : x
                                            ),
                                          }
                                        : r
                                    )
                                  )
                                }
                                className="inline-flex items-center gap-1 text-[10px] font-semibold text-[#3B4FBF] hover:underline pt-0.5"
                              >
                                <Plus className="w-3 h-3" />
                                Add Subtopic
                              </button>
                            </div>
                          </div>
                        ))}
                      </div>
                    </div>
                  </div>
                </div>
              ))}
            </div>

            <button
              type="button"
              onClick={() => {
                const nextLec =
                  rows.length > 0
                    ? Math.max(...rows.map((r) => Number(r.lecture_no) || 0)) + 1
                    : 1;
                const lastWk =
                  rows.length > 0 ? Math.max(1, Number(rows[rows.length - 1].week_no) || 1) : 1;
                setRows((prev) => [...prev, makeEmptyLectureRow(lastWk, nextLec, autoMin)]);
              }}
              className="w-full py-2 rounded-[4px] border border-dashed border-[#3B4FBF]/50 bg-white hover:bg-[#F6F8FA] text-xs font-semibold text-[#3B4FBF] inline-flex items-center justify-center gap-1.5"
            >
              <Plus className="w-3.5 h-3.5" />
              Add Another Lecture
            </button>

            <div className="pt-3 border-t border-slate-200 flex flex-wrap items-center justify-between gap-2">
              <div className="text-[11px] text-slate-600 tabular-nums">
                <strong>{rows.length}</strong> lec ·{" "}
                <strong>
                  {rows.reduce((a, r) => a + (Number(r.planned_days) || 1), 0)}
                </strong>{" "}
                days ·{" "}
                <strong>
                  {rows.reduce((a, r) => a + (Number(r.planned_classes) || 1), 0)}
                </strong>{" "}
                classes ·{" "}
                <strong>
                  {rows.reduce((a, r) => a + (Number(r.planned_minutes) || 0), 0)}m
                </strong>{" "}
                allotted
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
                  {saving ? "Saving..." : "Save Master Lecture Plan"}
                </button>
              </div>
            </div>
          </div>
        )}
      </form>
    </SideDrawer>
  );
}
