"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import { useRouter } from "next/navigation";
import {
  Bug,
  CheckCircle2,
  Eye,
  Headset,
  LogOut,
  RefreshCw,
  Search,
  ShieldCheck,
  Trash2,
} from "lucide-react";
import { LoadingState } from "@/components/LoadingState";
import { ConfirmActionModal } from "@/components/ConfirmActionModal";
import { SideDrawer } from "@/components/SideDrawer";
import { apiRequest, clearAuthSession, navigateClientHref } from "@/lib/api";
import { unsubscribeBrowserAndFcmPush } from "@/lib/firebaseClient";
import { dismissRuntimeBug } from "@/support-desk/bugBus";
import { useAuthGuard } from "@/lib/useAuthGuard";

interface SupportTicketRow {
  id: number;
  ticket_code: string;
  source_type: "RUNTIME_BUG" | "PROFILE_ENQUIRY";
  reporter_name: string | null;
  reporter_email: string | null;
  reporter_phone: string | null;
  reporter_role: string | null;
  page_url: string | null;
  error_title: string;
  user_message: string | null;
  error_details: string | null;
  technical_context: Record<string, unknown> | null;
  has_screenshot: boolean;
  status: "OPEN" | "IN_PROGRESS" | "RESOLVED" | "CLOSED";
  owner_notes: string | null;
  resolved_at: string | null;
  created_at: string | null;
}

interface SupportTicketIndexData {
  counts: {
    ALL: number;
    OPEN: number;
    IN_PROGRESS: number;
    RESOLVED: number;
    CLOSED: number;
  };
  tickets: SupportTicketRow[];
}

export function SupportOwnerDashboard() {
  const router = useRouter();
  const { user, loading } = useAuthGuard({ roles: ["PLATFORM_OWNER"] });
  const [data, setData] = useState<SupportTicketIndexData | null>(null);
  const [statusFilter, setStatusFilter] = useState("ALL");
  const [sourceFilter, setSourceFilter] = useState("ALL");
  const [search, setSearch] = useState("");
  const [busy, setBusy] = useState(false);

  const [selected, setSelected] = useState<SupportTicketRow | null>(null);
  const [screenshotUrl, setScreenshotUrl] = useState<string | null>(null);
  const [screenshotLoading, setScreenshotLoading] = useState(false);
  const [editStatus, setEditStatus] = useState<SupportTicketRow["status"]>("OPEN");
  const [ownerNotes, setOwnerNotes] = useState("");
  const [saving, setSaving] = useState(false);
  const [deletingId, setDeletingId] = useState<number | null>(null);
  const [confirmDeleteTicket, setConfirmDeleteTicket] = useState<SupportTicketRow | null>(null);
  const [loggingOut, setLoggingOut] = useState(false);
  const [banner, setBanner] = useState<string | null>(null);
  const [errorMsg, setErrorMsg] = useState<string | null>(null);
  const inspectSeqRef = useRef(0);

  const loadTickets = useCallback(async () => {
    setBusy(true);
    setErrorMsg(null);
    try {
      const qs = new URLSearchParams();
      if (statusFilter !== "ALL") qs.set("status", statusFilter);
      if (sourceFilter !== "ALL") qs.set("source_type", sourceFilter);
      if (search.trim()) qs.set("search", search.trim());
      const res = await apiRequest<{ success: boolean; data: SupportTicketIndexData }>(
        `/support-desk/admin/tickets?${qs.toString()}`
      );
      setData(res.data);
    } catch (err) {
      setErrorMsg(err instanceof Error ? err.message : "Failed to load support tickets.");
    } finally {
      setBusy(false);
    }
  }, [statusFilter, sourceFilter, search]);

  useEffect(() => {
    if (!user) return;
    const timer = setTimeout(() => {
      void loadTickets();
    }, 150);
    return () => clearTimeout(timer);
  }, [user, loadTickets]);

  async function inspectTicket(t: SupportTicketRow) {
    const seq = ++inspectSeqRef.current;
    setSelected(t);
    setEditStatus(t.status);
    setOwnerNotes(t.owner_notes || "");
    setScreenshotUrl(null);
    if (t.has_screenshot) {
      setScreenshotLoading(true);
      try {
        const res = await apiRequest<{ success: boolean; data: { data_url: string } }>(
          `/support-desk/admin/tickets/${t.id}/screenshot`
        );
        if (inspectSeqRef.current === seq) {
          setScreenshotUrl(res.data.data_url);
        }
      } catch {
        if (inspectSeqRef.current === seq) {
          setScreenshotUrl(null);
        }
      } finally {
        if (inspectSeqRef.current === seq) {
          setScreenshotLoading(false);
        }
      }
    } else {
      setScreenshotLoading(false);
    }
  }

  async function handleSaveTicket(e: React.FormEvent) {
    e.preventDefault();
    if (!selected || saving) return;
    setSaving(true);
    setErrorMsg(null);
    try {
      const res = await apiRequest<{ success: boolean; message: string; data: SupportTicketRow }>(
        `/support-desk/admin/tickets/${selected.id}`,
        {
          method: "PATCH",
          body: JSON.stringify({
            status: editStatus,
            owner_notes: ownerNotes,
          }),
        }
      );
      setBanner(res.message);
      setSelected(res.data);
      await loadTickets();
    } catch (err) {
      setErrorMsg(err instanceof Error ? err.message : "Failed to update support ticket.");
    } finally {
      setSaving(false);
    }
  }

  async function handleConfirmDeleteTicket() {
    if (!confirmDeleteTicket || deletingId !== null) return;
    const target = confirmDeleteTicket;
    setDeletingId(target.id);
    setErrorMsg(null);
    try {
      const res = await apiRequest<{ success: boolean; message: string }>(
        `/support-desk/admin/tickets/${target.id}`,
        { method: "DELETE" }
      );
      setBanner(res.message);
      if (selected?.id === target.id) setSelected(null);
      setConfirmDeleteTicket(null);
      await loadTickets();
    } catch (err) {
      setErrorMsg(err instanceof Error ? err.message : "Failed to delete support ticket.");
    } finally {
      setDeletingId(null);
    }
  }

  async function handleLogout() {
    if (loggingOut) return;
    setLoggingOut(true);
    try {
      await unsubscribeBrowserAndFcmPush();
      await apiRequest("/auth/logout", { method: "POST" });
    } catch {
      // ignore offline logout
    } finally {
      dismissRuntimeBug();
      clearAuthSession();
      navigateClientHref("/login", router);
    }
  }

  if (loading || !user) {
    return <LoadingState label="Opening Isolated Support Desk Panel..." />;
  }

  const counts = data?.counts || { ALL: 0, OPEN: 0, IN_PROGRESS: 0, RESOLVED: 0, CLOSED: 0 };

  return (
    <div className="min-h-screen bg-[#F6F8FA] text-[#010440]">
      {/* Standalone Private Owner Header (No shared coaching menus) */}
      <header className="bg-[#010440] text-white border-b border-[#3B4FBF]/40 px-4 sm:px-6 h-14 flex items-center justify-between gap-3">
        <div className="flex items-center gap-2.5 min-w-0">
          <div className="w-8 h-8 rounded-lg bg-[#3B4FBF] flex items-center justify-center shrink-0">
            <ShieldCheck className="w-4 h-4 text-[#99A637]" />
          </div>
          <div className="min-w-0">
            <div className="text-xs sm:text-sm font-bold truncate">
              Private Support &amp; Bug Desk
            </div>
            <div className="text-[10px] text-[#ccd3d9] truncate">
              Isolated Owner Workspace
            </div>
          </div>
        </div>

        <button
          type="button"
          disabled={loggingOut}
          onClick={() => void handleLogout()}
          className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-white/10 hover:bg-white/20 text-white border border-white/20 hover:border-[#3B4FBF]/45 text-xs font-semibold btn-tactile disabled:opacity-50"
        >
          <LogOut className="w-3.5 h-3.5" />
          {loggingOut ? "Signing out..." : "Sign Out"}
        </button>
      </header>

      <main className="max-w-7xl mx-auto p-4 sm:p-6 space-y-4">
        {errorMsg && (
          <div role="alert" className="p-3 rounded-lg bg-rose-50 border border-rose-200 text-rose-800 text-xs font-semibold flex items-center justify-between">
            <span>{errorMsg}</span>
            <button type="button" onClick={() => setErrorMsg(null)} className="underline text-[11px]">
              Dismiss
            </button>
          </div>
        )}
        {banner && (
          <div className="p-3 rounded-lg bg-[#99A637]/15 border border-[#99A637] text-xs font-semibold flex items-center justify-between">
            <span>{banner}</span>
            <button type="button" onClick={() => setBanner(null)} className="underline text-[11px]">
              Dismiss
            </button>
          </div>
        )}

        {/* KPI Cards */}
        <div className="grid grid-cols-2 sm:grid-cols-5 gap-2.5 text-xs tabular-nums">
          {[
            { id: "ALL", label: "Total Tickets", val: counts.ALL },
            { id: "OPEN", label: "Open Bugs", val: counts.OPEN },
            { id: "IN_PROGRESS", label: "In Progress", val: counts.IN_PROGRESS },
            { id: "RESOLVED", label: "Resolved", val: counts.RESOLVED },
            { id: "CLOSED", label: "Closed", val: counts.CLOSED },
          ].map((c) => (
            <button
              key={c.id}
              type="button"
              onClick={() => setStatusFilter(c.id)}
              className={`card-clean rounded-xl p-3 text-left border hover:border-[#3B4FBF]/45 btn-tactile ${
                statusFilter === c.id ? "bg-[#3B4FBF]/[0.10] text-[#010440] border-[#3B4FBF]/35" : "bg-white"
              }`}
            >
              <div
                className={`text-[10px] font-bold uppercase ${
                  statusFilter === c.id ? "text-[#99A637]" : "text-[#4B71BF]"
                }`}
              >
                {c.label}
              </div>
              <div className="text-xl font-bold mt-1">{c.val}</div>
            </button>
          ))}
        </div>

        {/* Search & Type Filter */}
        <div className="card-clean rounded-xl p-3.5 bg-white flex flex-col sm:flex-row sm:items-center justify-between gap-2.5 text-xs">
          <div className="relative flex-1">
            <Search className="w-3.5 h-3.5 text-[#4B71BF] absolute left-3 top-2.5" />
            <input
              type="text"
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder="Search ticket code, reporter, page URL, or issue..."
              className="w-full pl-8 pr-3 py-1.5 border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-[#F6F8FA] focus:bg-white focus:outline-none"
            />
          </div>

          <div className="flex flex-wrap items-center gap-1.5">
            {[
              { id: "ALL", label: "All Sources" },
              { id: "RUNTIME_BUG", label: "Runtime Bugs" },
              { id: "PROFILE_ENQUIRY", label: "Profile Enquiries" },
            ].map((s) => (
              <button
                key={s.id}
                type="button"
                onClick={() => setSourceFilter(s.id)}
                className={`px-3 py-1.5 rounded-lg border font-semibold btn-tactile ${
                  sourceFilter === s.id
                    ? "bg-[#3B4FBF] !text-white border-[#3B4FBF] hover:border-[#3B4FBF]/45"
                    : "bg-[#F6F8FA] text-[#010440] border-slate-200 hover:border-[#3B4FBF]/45"
                }`}
              >
                {s.label}
              </button>
            ))}

            <button
              type="button"
              onClick={() => void loadTickets()}
              className="inline-flex items-center gap-1 px-3 py-1.5 rounded-lg border border-slate-200 hover:border-[#3B4FBF]/45 bg-white font-semibold btn-tactile"
            >
              <RefreshCw className={`w-3.5 h-3.5 ${busy ? "animate-spin" : ""}`} />
              Refresh
            </button>
          </div>
        </div>

        {/* Tickets Table */}
        <div className="card-clean rounded-xl overflow-hidden bg-white">
          <div className="overflow-x-auto ocs-scroll">
            <table className="w-full min-w-[900px] text-xs text-left tabular-nums">
              <thead className="bg-[#010440] text-white text-[11px] font-medium">
                <tr>
                  <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Ticket &amp; Source</th>
                  <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Reporter &amp; Role</th>
                  <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Issue Summary &amp; Page</th>
                  <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Screenshot</th>
                  <th scope="col" className="px-3 py-2.5 whitespace-nowrap">Status</th>
                  <th scope="col" className="px-3 py-2.5 text-right whitespace-nowrap">Manage</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-[#CCD3D9]/60">
                {(data?.tickets || []).length === 0 ? (
                  <tr>
                    <td colSpan={6} className="px-4 py-10 text-center text-slate-600">
                      No tickets recorded for selected filter.
                    </td>
                  </tr>
                ) : (
                  (data?.tickets || []).map((t) => (
                    <tr key={t.id} className="hover:bg-[#F6F8FA]">
                      <td className="px-3 py-2.5 whitespace-nowrap">
                        <div className="font-mono font-bold text-[#3B4FBF]">{t.ticket_code}</div>
                        <div className="inline-flex items-center gap-1 text-[10px] text-slate-700 mt-0.5">
                          {t.source_type === "RUNTIME_BUG" ? (
                            <>
                              <Bug className="w-3 h-3 text-rose-600" /> Runtime Bug
                            </>
                          ) : (
                            <>
                              <Headset className="w-3 h-3 text-[#495113]" /> Profile Enquiry
                            </>
                          )}
                        </div>
                      </td>
                      <td className="px-3 py-2.5">
                        <div className="max-w-[200px]">
                          <div className="font-bold text-[#010440] truncate">
                            {t.reporter_name || "Guest"}
                          </div>
                          <div className="text-[10px] text-slate-600 truncate">
                            {t.reporter_role || "USER"} · {[t.reporter_phone, t.reporter_email].filter(Boolean).join(" · ") || "—"}
                          </div>
                        </div>
                      </td>
                      <td className="px-3 py-2.5">
                        <div className="max-w-[260px]">
                          <div className="font-semibold text-[#010440] truncate">{t.error_title}</div>
                          <div className="text-[10px] font-mono text-slate-600 truncate">
                            {t.page_url || "/"}
                          </div>
                        </div>
                      </td>
                      <td className="px-3 py-2.5 whitespace-nowrap">
                        {t.has_screenshot ? (
                          <span className="px-2 py-0.5 rounded-lg bg-indigo-50 border border-indigo-200 text-[10px] font-bold text-[#3B4FBF]">
                            Attached
                          </span>
                        ) : (
                          <span className="text-slate-500">None</span>
                        )}
                      </td>
                      <td className="px-3 py-2.5 whitespace-nowrap">
                        <span
                          className={`px-2 py-0.5 rounded-lg border text-[10px] font-bold ${
                            t.status === "RESOLVED" || t.status === "CLOSED"
                              ? "bg-[#99A637]/20 border-[#99A637] text-[#010440]"
                              : t.status === "IN_PROGRESS"
                              ? "bg-amber-50 border-amber-300 text-amber-800"
                              : "bg-rose-50 border-rose-200 text-rose-800"
                          }`}
                        >
                          {t.status}
                        </span>
                      </td>
                      <td className="px-3 py-2.5 text-right whitespace-nowrap">
                        <div className="inline-flex items-center gap-1.5">
                          <button
                            type="button"
                            onClick={() => void inspectTicket(t)}
                            className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-[#3B4FBF] hover:bg-[#010440] text-white border-0 text-[11px] font-semibold btn-tactile"
                          >
                            <Eye className="w-3 h-3" />
                            Inspect
                          </button>
                          <button
                            type="button"
                            disabled={deletingId === t.id}
                            onClick={() => setConfirmDeleteTicket(t)}
                            aria-label={`Delete ticket ${t.ticket_code}`}
                            className="p-1.5 rounded-lg border border-rose-200 hover:border-rose-400 text-rose-700 bg-white btn-tactile disabled:opacity-50"
                            title="Delete Ticket"
                          >
                            <Trash2 className="w-3 h-3" />
                          </button>
                        </div>
                      </td>
                    </tr>
                  ))
                )}
              </tbody>
            </table>
          </div>
        </div>
      </main>

      <SideDrawer
        open={Boolean(selected)}
        onClose={() => setSelected(null)}
        title={selected ? `${selected.ticket_code} — ${selected.error_title}` : "Ticket Details"}
        subtitle={
          selected ? `${selected.reporter_name || "Guest"} · ${selected.page_url || "/"}` : undefined
        }
        widthClass="max-w-2xl"
      >
        {selected && (
          <div className="space-y-4 text-xs">
            <div className="card-clean rounded-xl p-3.5 bg-white space-y-2">
              <div className="grid grid-cols-2 gap-2">
                <div>
                  <span className="text-[10px] uppercase text-slate-600 block">Reporter</span>
                  <strong>{selected.reporter_name || "Guest"}</strong> ({selected.reporter_role})
                </div>
                <div>
                  <span className="text-[10px] uppercase text-slate-600 block">Phone / Email</span>
                  <strong>{[selected.reporter_phone, selected.reporter_email].filter(Boolean).join(" · ") || "—"}</strong>
                </div>
              </div>
              {selected.technical_context && Object.keys(selected.technical_context).length > 0 && (
                <div className="p-2.5 rounded-lg bg-[#F6F8FA] border border-slate-200 font-mono text-[11px] space-y-0.5">
                  <div className="text-[10px] font-bold uppercase text-[#4B71BF] font-sans mb-1">
                    Technical Context
                  </div>
                  {Object.entries(selected.technical_context).map(([k, v]) => (
                    <div key={k} className="break-all">
                      <span className="text-slate-600">{k}:</span> {String(v)}
                    </div>
                  ))}
                </div>
              )}
              {selected.user_message && (
                <div className="p-2.5 rounded-lg bg-[#F6F8FA] border border-slate-200">
                  <div className="text-[10px] font-bold uppercase text-[#4B71BF] mb-1">
                    User Description
                  </div>
                  <div className="whitespace-pre-wrap">{selected.user_message}</div>
                </div>
              )}
              {selected.error_details && (
                <div className="p-2.5 rounded-lg bg-rose-50/60 border border-rose-200 font-mono text-[11px] max-h-40 overflow-y-auto ocs-scroll whitespace-pre-wrap">
                  {selected.error_details}
                </div>
              )}
            </div>

            {selected.has_screenshot && (
              <div className="card-clean rounded-xl p-3.5 bg-white space-y-2">
                <div className="font-bold text-[#010440]">Submitted Screenshot</div>
                {screenshotLoading ? (
                  <LoadingState label="Loading screenshot..." compact />
                ) : screenshotUrl ? (
                  /* eslint-disable-next-line @next/next/no-img-element */
                  <img
                    src={screenshotUrl}
                    alt={`Screenshot for ${selected.ticket_code}`}
                    className="w-full max-h-[380px] object-contain rounded-lg border border-slate-200 bg-[#F6F8FA]"
                  />
                ) : (
                  <div className="text-slate-600">Screenshot preview unavailable.</div>
                )}
              </div>
            )}

            <form onSubmit={handleSaveTicket} className="card-clean rounded-xl p-3.5 bg-white space-y-3">
              <label className="block space-y-1">
                <span className="font-semibold text-[#010440] block">Resolution Status</span>
                <select
                  value={editStatus}
                  onChange={(e) => setEditStatus(e.target.value as SupportTicketRow["status"])}
                  className="w-full px-3 py-2 border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white font-semibold"
                >
                  <option value="OPEN">OPEN</option>
                  <option value="IN_PROGRESS">IN_PROGRESS</option>
                  <option value="RESOLVED">RESOLVED</option>
                  <option value="CLOSED">CLOSED</option>
                </select>
              </label>

              <label className="block space-y-1">
                <span className="font-semibold text-[#010440] block">Owner Resolution Notes</span>
                <textarea
                  rows={3}
                  value={ownerNotes}
                  onChange={(e) => setOwnerNotes(e.target.value)}
                  placeholder="Private fix notes..."
                  className="w-full px-3 py-2 border border-slate-200 focus:border-[#3B4FBF] rounded-lg bg-white"
                />
              </label>

              <button
                type="submit"
                disabled={saving}
                className="inline-flex items-center gap-1.5 px-4 py-2 rounded-lg bg-[#010440] hover:bg-[#3B4FBF] text-white border-0 font-bold btn-tactile"
              >
                <CheckCircle2 className="w-3.5 h-3.5" />
                {saving ? "Saving..." : "Update Ticket"}
              </button>
            </form>
          </div>
        )}
      </SideDrawer>

      <ConfirmActionModal
        open={Boolean(confirmDeleteTicket)}
        title="Delete Support Ticket?"
        description={
          confirmDeleteTicket
            ? `Permanently delete ticket ${confirmDeleteTicket.ticket_code} (${confirmDeleteTicket.error_title})?`
            : ""
        }
        confirmLabel={deletingId !== null ? "Deleting..." : "Delete Ticket"}
        busy={deletingId !== null}
        tone="danger"
        onCancel={() => setConfirmDeleteTicket(null)}
        onConfirm={() => void handleConfirmDeleteTicket()}
      />
    </div>
  );
}
