"use client";

import { Suspense, useCallback, useEffect, useState } from "react";
import Link from "next/link";
import { useRouter, useSearchParams } from "next/navigation";
import { ArrowLeft, BookOpenCheck, Users } from "lucide-react";
import { AppShell } from "@/components/AppShell";
import { LoadingState } from "@/components/LoadingState";
import {
  TeacherMyPlanView,
  type TeacherPlanItem,
  type TeacherPlanRequestItem,
} from "@/components/TeacherMyPlanView";
import { ApiError, apiRequest, navigateClientHref } from "@/lib/api";
import { useAuthGuard, userHasPermission } from "@/lib/useAuthGuard";

interface PlanOwnerMeta {
  id: number;
  faculty_code: string;
  name: string;
  subject: string | null;
  home_campus_id: number | null;
  home_campus_code: string | null;
}

function MyPlanContent() {
  const { user, loading } = useAuthGuard({
    permissions: ["teacher_portal", "faculty_dpr", "ocs_scheduler", "reports_all_faculty"],
  });
  const router = useRouter();
  const searchParams = useSearchParams();
  const queryFacultyIdRaw = searchParams.get("faculty_id") || "";
  const queryFacultyId = Number(queryFacultyIdRaw) > 0 ? Number(queryFacultyIdRaw) : 0;

  const canInspectOthers = Boolean(
    user &&
      (userHasPermission(user, "faculty_dpr") ||
        userHasPermission(user, "ocs_scheduler") ||
        userHasPermission(user, "reports_all_faculty"))
  );
  const viewingOtherTeacher = Boolean(
    canInspectOthers && queryFacultyId > 0 && queryFacultyId !== user?.faculty?.id
  );

  const [facultyMeta, setFacultyMeta] = useState<PlanOwnerMeta | null>(null);
  const [plans, setPlans] = useState<TeacherPlanItem[]>([]);
  const [requests, setRequests] = useState<TeacherPlanRequestItem[]>([]);
  const [fetching, setFetching] = useState(true);
  const [savingReq, setSavingReq] = useState(false);
  const [banner, setBanner] = useState<{ type: "ok" | "err"; text: string } | null>(null);

  const loadPlans = useCallback(async () => {
    if (!user) return;
    setFetching(true);
    try {
      const qs = new URLSearchParams({ only_owned: "1" });
      if (canInspectOthers && queryFacultyId > 0) {
        qs.set("faculty_id", String(queryFacultyId));
      }
      const res = await apiRequest<{
        success: boolean;
        data: {
          faculty?: PlanOwnerMeta | null;
          plans: TeacherPlanItem[];
          change_requests?: TeacherPlanRequestItem[];
        };
      }>(`/teacher/dsp-plans?${qs.toString()}`);
      setFacultyMeta(res.data?.faculty ?? null);
      setPlans(res.data?.plans || []);
      setRequests(res.data?.change_requests || []);
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof ApiError ? err.message : "Failed to load lecture plan.",
      });
      setPlans([]);
    } finally {
      setFetching(false);
    }
  }, [user, canInspectOthers, queryFacultyId]);

  useEffect(() => {
    if (!user) return;
    let cancelled = false;
    Promise.resolve().then(() => {
      if (!cancelled) void loadPlans();
    });
    return () => {
      cancelled = true;
    };
  }, [user, loadPlans]);

  async function handleSubmitRevisionRequest(payload: {
    dsp_plan_id: number;
    dsp_lecture_id: number | null;
    request_type: "EXTENSION" | "REORDER" | "PACE_ADJUST" | "OTHER";
    requested_extra_sessions: number;
    reason: string;
  }): Promise<boolean> {
    setSavingReq(true);
    setBanner(null);
    try {
      const res = await apiRequest<{ message?: string }>("/teacher/dsp-change-requests", {
        method: "POST",
        body: JSON.stringify(payload),
      });
      setBanner({
        type: "ok",
        text: res.message || "Revision request sent to Academy Head.",
      });
      await loadPlans();
      return true;
    } catch (err) {
      setBanner({
        type: "err",
        text: err instanceof ApiError ? err.message : "Failed to submit revision request.",
      });
      return false;
    } finally {
      setSavingReq(false);
    }
  }

  if (loading || !user) {
    return <LoadingState label="Loading Lecture Plan..." />;
  }

  const pageTitle = viewingOtherTeacher
    ? `Lecture Plan — ${facultyMeta?.faculty_code || `Faculty #${queryFacultyId}`}`
    : "My Lecture Plan";
  const pageSubtitle = viewingOtherTeacher
    ? `${facultyMeta?.name || "Selected Teacher"}${facultyMeta?.home_campus_code ? ` · ${facultyMeta.home_campus_code}` : ""} — Assigned week-by-week syllabus & completion progress`
    : "Your dedicated lecture-by-lecture plan with topic progress, dates, and extra session requests";

  return (
    <AppShell user={user} title={pageTitle} subtitle={pageSubtitle}>
      <div className="space-y-4">
        {banner && (
          <div
            role={banner.type === "err" ? "alert" : "status"}
            className={`px-3.5 py-2.5 rounded-[4px] border text-xs font-semibold ${
              banner.type === "ok"
                ? "bg-[#99A637]/15 border-[#99A637] text-[#010440]"
                : "bg-rose-50 border-rose-200 text-rose-800"
            }`}
          >
            {banner.text}
          </div>
        )}

        {fetching ? (
          <LoadingState label="Loading assigned lecture plans..." />
        ) : (
          <TeacherMyPlanView
            key={`${facultyMeta?.id || queryFacultyId || "me"}-${plans.length}`}
            plans={plans}
            requests={requests}
            savingRequest={savingReq}
            hideBackButton={!viewingOtherTeacher}
            canRequestRevision={!viewingOtherTeacher && user.role === "TEACHER"}
            headerTitle={
              viewingOtherTeacher
                ? `${facultyMeta?.faculty_code || ""} ${facultyMeta?.name || "Teacher"} — Lecture Plan`
                : "My Lecture Plan (Lecture-by-Lecture Sheet)"
            }
            headerSubtitle={
              viewingOtherTeacher
                ? "Only this teacher's assigned Master Lecture Plan(s), progress & session history."
                : "Track your own week-by-week topics, completion %, planned dates & time taken."
            }
            emptyText={
              viewingOtherTeacher
                ? "No Lecture Plan is assigned to this teacher yet. Use 'Manage in DPR' to create one."
                : "Academic Head has not published an active Master Lecture Plan for you yet."
            }
            extraHeaderActions={
              viewingOtherTeacher && canInspectOthers && facultyMeta?.faculty_code ? (
                <Link
                  href={`/faculty?code=${encodeURIComponent(facultyMeta.faculty_code)}&open=plan`}
                  className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[4px] border-0 bg-[#010440] hover:bg-[#3B4FBF] !text-white text-xs font-bold btn-tactile"
                >
                  <BookOpenCheck className="w-3.5 h-3.5 text-[#99A637]" />
                  Add / Manage Plan in DPR
                </Link>
              ) : !viewingOtherTeacher ? (
                <Link
                  href="/teacher"
                  className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[4px] border border-slate-200 bg-[#F6F8FA] hover:bg-white text-xs font-semibold text-[#010440]"
                >
                  <ArrowLeft className="w-3.5 h-3.5 text-[#3B4FBF]" />
                  Schedule &amp; EOD
                </Link>
              ) : null
            }
            onBack={() => {
              if (viewingOtherTeacher && facultyMeta?.faculty_code) {
                navigateClientHref(
                  `/faculty?code=${encodeURIComponent(facultyMeta.faculty_code)}`,
                  router
                );
              } else {
                navigateClientHref("/teacher", router);
              }
            }}
            backLabel={viewingOtherTeacher ? "Back to Faculty DPR" : "Back to Schedule & EOD"}
            onSubmitRevisionRequest={handleSubmitRevisionRequest}
          />
        )}

        {viewingOtherTeacher && (
          <div className="flex flex-wrap items-center justify-end gap-2 text-xs">
            <Link
              href="/profile?tab=directory"
              className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[4px] border border-slate-200 bg-white hover:border-[#3B4FBF] text-[#010440] font-semibold"
            >
              <Users className="w-3.5 h-3.5 text-[#3B4FBF]" />
              All Profiles
            </Link>
          </div>
        )}
      </div>
    </AppShell>
  );
}

export default function MyPlanPage() {
  return (
    <Suspense fallback={<LoadingState label="Loading Lecture Plan..." />}>
      <MyPlanContent />
    </Suspense>
  );
}
