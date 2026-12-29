"use client";

import React from "react";
import type {
  AuthUser,
  BootstrapData,
  Campus,
  NoticeStructuredTable,
  StaffNoticeRecipient,
} from "@/lib/types";

export interface NoticeTokenContextInput {
  faculty?: BootstrapData["faculty"][number] | null;
  staffRecipient?: StaffNoticeRecipient | null;
  campuses?: BootstrapData["campuses"];
  wingCampus?: Campus | null;
  issuer?: AuthUser | null;
  noticeDate: string;
  signatoryDesignation?: string;
  batchName?: string;
  slotWindow?: string;
  startTime12h?: string;
  endTime12h?: string;
  lateMinutes?: string;
}

export function buildClientNoticeTokens(input: NoticeTokenContextInput): Record<string, string> {
  const fac = input.faculty;
  const staff = input.staffRecipient;
  const dateParts = (input.noticeDate || "").split("-");
  const dd = dateParts[2] || "01";
  const mm = dateParts[1] || "01";
  const yyyy = dateParts[0] || "2026";
  const matchedCampus =
    input.wingCampus ||
    input.campuses?.find((c) => c.id === (staff?.campus_id ?? fac?.home_campus_id)) ||
    null;
  const campusCode = matchedCampus?.code || staff?.campus_code || fac?.home_campus_code || "PCP";
  const campusName = matchedCampus?.name || staff?.campus_name || campusCode || "PCP Sikar";
  const wingAddress = matchedCampus?.wing_address || "Prince Eduhub, Sikar (Rajasthan)";
  const wingEmail = matchedCampus?.wing_contact_email || "pcpsikar@gmail.com";
  const wingWebsite = matchedCampus?.wing_website || "www.pcpsikar.com";
  const ahName = matchedCampus?.academic_head_name || input.issuer?.name || "Academic Head";
  const ahPhone = matchedCampus?.academic_head_phone || "";
  const dept = staff ? staff.role_label : fac?.subject || "Academic";
  const buildingName = staff?.building_code
    ? `${staff.building_code}${staff.building_name ? ` — ${staff.building_name}` : ""}`
    : campusName;
  const assignedFloor = staff?.assigned_floor || "All Assigned Floors";
  const defaultDesig =
    input.signatoryDesignation?.trim() ||
    (input.issuer?.is_super_admin ? `Academic Head (${campusCode}) Campus` : "Academic Coordinator");

  return {
    "{{recipient_name}}": staff?.name || fac?.name || "Staff Member",
    "{{recipient_role}}": staff?.role_label || "Teacher (Faculty)",
    "{{building_name}}": buildingName,
    "{{assigned_floor}}": assignedFloor,
    "{{faculty_name}}": staff?.name || fac?.name || "Faculty Name",
    "{{faculty_code}}": staff ? staff.role.replace(/_/g, "-") : fac?.faculty_code || "CODE",
    "{{emp_code}}": fac?.emp_code || "",
    "{{department}}": dept,
    "{{subject}}": fac?.subject || dept,
    "{{campus_code}}": campusCode,
    "{{campus_name}}": campusName,
    "{{wing_address}}": wingAddress,
    "{{wing_email}}": wingEmail,
    "{{wing_website}}": wingWebsite,
    "{{ah_name}}": ahName,
    "{{ah_phone}}": ahPhone,
    "{{date}}": input.noticeDate,
    "{{notice_date_slash}}": `${dd}/${mm}/${yyyy}`,
    "{{notice_date_dot}}": `${dd}.${mm}.${yyyy}`,
    "{{issuer_name}}": input.issuer?.name || ahName || "Academic Head",
    "{{issuer_designation}}": defaultDesig,
    "{{batch_name}}": input.batchName?.trim() || "Batch",
    "{{slot_window}}": input.slotWindow?.trim() || "09:00 AM - 11:00 AM",
    "{{start_time_12h}}": input.startTime12h?.trim() || "1:00 PM",
    "{{end_time_12h}}": input.endTime12h?.trim() || "3:00 PM",
    "{{late_minutes}}": input.lateMinutes?.trim() || "15",
  };
}

export function resolveClientNoticeTokens(text: string, tokens: Record<string, string>): string {
  if (!text || !text.includes("{{")) return text;
  let out = text;
  for (const [key, val] of Object.entries(tokens)) {
    if (out.includes(key)) {
      out = out.split(key).join(val);
    }
  }
  return out;
}

export function resolveTableTokensClient(
  table: NoticeStructuredTable | null,
  tokens: Record<string, string>
): NoticeStructuredTable | null {
  if (!table || !Array.isArray(table.columns) || table.columns.length === 0) return null;
  return {
    columns: table.columns.map((c) => resolveClientNoticeTokens(c, tokens)),
    rows: (table.rows || []).map((row) =>
      row.map((cell) => resolveClientNoticeTokens(cell, tokens))
    ),
  };
}

function renderDomNode(node: ChildNode, key: string): React.ReactNode {
  if (node.nodeType === Node.TEXT_NODE) {
    return node.textContent;
  }
  if (node.nodeType !== Node.ELEMENT_NODE) {
    return null;
  }

  const el = node as Element;
  const tag = el.tagName.toLowerCase();
  const children = Array.from(el.childNodes).map((child, idx) =>
    renderDomNode(child, `${key}-${idx}`)
  );

  switch (tag) {
    case "br":
      return <br key={key} />;
    case "hr":
      return <hr key={key} className="my-2 border-slate-200" />;
    case "b":
    case "strong":
      return (
        <strong key={key} className="font-bold text-[#010440]">
          {children}
        </strong>
      );
    case "i":
    case "em":
      return (
        <em key={key} className="italic">
          {children}
        </em>
      );
    case "u":
      return (
        <u key={key} className="underline">
          {children}
        </u>
      );
    case "h3":
    case "h4":
      return (
        <h4
          key={key}
          className="text-xs font-bold text-[#010440] border-b border-slate-200 pb-0.5 mt-2 mb-1"
        >
          {children}
        </h4>
      );
    case "ul":
      return (
        <ul key={key} className="list-disc pl-5 mb-2 space-y-0.5">
          {children}
        </ul>
      );
    case "ol":
      return (
        <ol key={key} className="list-decimal pl-5 mb-2 space-y-0.5">
          {children}
        </ol>
      );
    case "li":
      return <li key={key}>{children}</li>;
    case "blockquote":
      return (
        <blockquote
          key={key}
          className="border-l-2 border-[#99A637] bg-[#F6F8FA] pl-2.5 py-1 my-1.5 text-slate-700"
        >
          {children}
        </blockquote>
      );
    case "p":
    case "div":
      return (
        <p key={key} className="mb-1.5 last:mb-0">
          {children}
        </p>
      );
    default:
      return <React.Fragment key={key}>{children}</React.Fragment>;
  }
}

export function SafeNoticeHtml({ html, fallbackText }: { html?: string | null; fallbackText?: string }) {
  const source = (html || "").trim();
  if (!source) {
    if (!fallbackText) return null;
    return <p className="whitespace-pre-line">{fallbackText}</p>;
  }

  if (typeof window === "undefined" || typeof DOMParser === "undefined") {
    return <p className="whitespace-pre-line">{fallbackText || source.replace(/<[^>]+>/g, " ")}</p>;
  }

  const parsed = new DOMParser().parseFromString(`<div>${source}</div>`, "text/html");
  const root = parsed.body.firstElementChild;
  if (!root) {
    return <p className="whitespace-pre-line">{fallbackText}</p>;
  }

  return (
    <div className="text-xs leading-relaxed text-slate-800">
      {Array.from(root.childNodes).map((node, idx) => renderDomNode(node, `n-${idx}`))}
    </div>
  );
}
