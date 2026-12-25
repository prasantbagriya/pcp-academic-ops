"use client";

import { useEffect, useMemo, useRef } from "react";
import {
  Bold,
  Heading3,
  Italic,
  List,
  ListOrdered,
  Quote,
  RemoveFormatting,
  Sparkles,
  Underline,
} from "lucide-react";

const TOKEN_CHIPS: Array<{ token: string; label: string }> = [
  { token: "{{faculty_name}}", label: "Teacher Name" },
  { token: "{{faculty_code}}", label: "Code" },
  { token: "{{department}}", label: "Department" },
  { token: "{{campus_name}}", label: "Campus" },
  { token: "{{campus_code}}", label: "Wing" },
  { token: "{{notice_date_dot}}", label: "Date (DD.MM.YYYY)" },
  { token: "{{batch_name}}", label: "Batch" },
  { token: "{{slot_window}}", label: "Slot Window" },
  { token: "{{late_minutes}}", label: "Late Min" },
];

export function stripHtmlToText(html: string): string {
  if (!html) return "";
  return html
    .replace(/<\s*br\s*\/?>/gi, "\n")
    .replace(/<\s*\/\s*(p|div|h3|h4|blockquote)\s*>/gi, "\n\n")
    .replace(/<\s*li[^>]*>/gi, "- ")
    .replace(/<\s*\/\s*li\s*>/gi, "\n")
    .replace(/<[^>]+>/g, "")
    .replace(/&nbsp;/gi, " ")
    .replace(/&amp;/gi, "&")
    .replace(/&lt;/gi, "<")
    .replace(/&gt;/gi, ">")
    .replace(/&quot;/gi, '"')
    .replace(/&apos;|&#0*39;/gi, "'")
    .replace(/&#(\d+);/g, (_, dec) => {
      const code = Number(dec);
      return Number.isFinite(code) && code > 0 && code <= 0x10ffff ? String.fromCodePoint(code) : "";
    })
    .replace(/\n{3,}/g, "\n\n")
    .trim();
}

const ALLOWED_EDITOR_TAGS = new Set([
  "p",
  "br",
  "b",
  "strong",
  "i",
  "em",
  "u",
  "s",
  "strike",
  "h1",
  "h2",
  "h3",
  "h4",
  "ul",
  "ol",
  "li",
  "blockquote",
  "div",
  "span",
  "hr",
]);

function sanitizeNoticeEditorHtml(rawHtml: string): string {
  const input = (rawHtml || "").trim();
  if (!input) return "";
  if (typeof window === "undefined" || typeof DOMParser === "undefined") {
    return escapeHtml(stripHtmlToText(input));
  }
  const doc = new DOMParser().parseFromString(`<div>${input}</div>`, "text/html");
  const root = doc.body.firstElementChild;
  if (!root) return "";

  const cleanNode = (node: Node): Node | null => {
    if (node.nodeType === Node.TEXT_NODE) {
      return doc.createTextNode(node.textContent || "");
    }
    if (node.nodeType !== Node.ELEMENT_NODE) {
      return null;
    }
    const el = node as HTMLElement;
    const tag = el.tagName.toLowerCase();
    if (["script", "style", "iframe", "object", "embed", "svg", "math", "form", "link", "meta"].includes(tag)) {
      return null;
    }
    if (!ALLOWED_EDITOR_TAGS.has(tag)) {
      const frag = doc.createDocumentFragment();
      Array.from(el.childNodes).forEach((child) => {
        const cleaned = cleanNode(child);
        if (cleaned) frag.appendChild(cleaned);
      });
      return frag;
    }
    const out = doc.createElement(tag);
    Array.from(el.childNodes).forEach((child) => {
      const cleaned = cleanNode(child);
      if (cleaned) out.appendChild(cleaned);
    });
    return out;
  };

  const outWrap = doc.createElement("div");
  Array.from(root.childNodes).forEach((child) => {
    const cleaned = cleanNode(child);
    if (cleaned) outWrap.appendChild(cleaned);
  });
  return outWrap.innerHTML;
}

function escapeHtml(text: string): string {
  return text
    .replace(/&/g, "&amp;")
    .replace(/</g, "&lt;")
    .replace(/>/g, "&gt;")
    .replace(/"/g, "&quot;");
}

function normalizeSentenceSpacing(input: string): string {
  return input
    .replace(/[ \t]+/g, " ")
    .replace(/,([A-Za-z])/g, ", $1")
    .replace(/\.([A-Z])/g, ". $1")
    .replace(/\s+([.,!?;:])/g, "$1")
    .trim();
}

export function NoticeRichEditor({
  value,
  onChange,
  placeholder = "Write formatted notice paragraphs here...",
}: {
  value: string;
  onChange: (nextHtml: string) => void;
  placeholder?: string;
}) {
  const editorRef = useRef<HTMLDivElement | null>(null);
  const lastRawPropRef = useRef<string | null>(null);

  useEffect(() => {
    const el = editorRef.current;
    if (!el) return;
    if (value !== lastRawPropRef.current) {
      const sanitized = sanitizeNoticeEditorHtml(value || "");
      if (el.innerHTML !== sanitized) {
        el.innerHTML = sanitized;
      }
      lastRawPropRef.current = value;
    }
  }, [value]);

  const plainStats = useMemo(() => {
    const text = stripHtmlToText(value);
    const words = text ? text.split(/\s+/).filter(Boolean).length : 0;
    return { chars: text.length, words };
  }, [value]);

  function syncFromDom() {
    const el = editorRef.current;
    if (!el) return;
    const html = sanitizeNoticeEditorHtml(el.innerHTML);
    lastRawPropRef.current = html;
    onChange(html);
  }

  function handlePaste(e: React.ClipboardEvent<HTMLDivElement>) {
    e.preventDefault();
    const html = e.clipboardData.getData("text/html");
    const text = e.clipboardData.getData("text/plain");
    const clean = html ? sanitizeNoticeEditorHtml(html) : escapeHtml(text).replace(/\r?\n/g, "<br />");
    if (clean) {
      document.execCommand("insertHTML", false, clean);
      syncFromDom();
    }
  }

  function applyCommand(cmd: string, arg?: string) {
    const el = editorRef.current;
    if (!el) return;
    el.focus();
    document.execCommand(cmd, false, arg);
    syncFromDom();
  }

  function insertToken(token: string) {
    const el = editorRef.current;
    if (!el) return;
    el.focus();
    const ok = document.execCommand("insertText", false, token);
    if (!ok) {
      el.appendChild(document.createTextNode(token));
    }
    syncFromDom();
  }

  function runTextOptimize(mode: "clean" | "bullets" | "formal" | "concise") {
    const currentHtml = editorRef.current?.innerHTML ?? value;
    const plain = stripHtmlToText(currentHtml);
    if (!plain) return;

    const lines = plain
      .split(/\n+/)
      .map((l) => normalizeSentenceSpacing(l.replace(/^[-*•]\s*/, "")))
      .filter(Boolean);
    if (lines.length === 0) return;

    let nextHtml = "";
    if (mode === "clean") {
      nextHtml = lines.map((line) => `<p>${escapeHtml(line)}</p>`).join("\n");
    } else if (mode === "bullets") {
      const items = lines
        .flatMap((line) =>
          lines.length === 1
            ? line
                .split(/(?<=[.!?])\s+/)
                .map((s) => s.trim())
                .filter(Boolean)
            : [line]
        )
        .map((s) => `<li>${escapeHtml(s)}</li>`)
        .join("");
      nextHtml = `<ul>${items}</ul>`;
    } else if (mode === "formal") {
      const lead = lines[0] || "";
      const rest = lines.slice(1);
      const bodyParts = [`<p>I hope this message finds you well.</p>`];
      if (rest.length > 1) {
        bodyParts.push(`<p>${escapeHtml(lead)}</p>`);
        bodyParts.push(`<ul>${rest.map((r) => `<li>${escapeHtml(r)}</li>`).join("")}</ul>`);
      } else {
        bodyParts.push(`<p>${escapeHtml(lines.join(" "))}</p>`);
      }
      bodyParts.push(
        `<p>Your immediate attention and strict compliance are requested to maintain institutional academic standards. Thank you for your cooperation.</p>`
      );
      nextHtml = bodyParts.join("\n");
    } else {
      const joined = normalizeSentenceSpacing(lines.join(" "));
      const sentences = joined
        .split(/(?<=[.!?])\s+/)
        .map((s) => s.trim())
        .filter(Boolean);
      const chunks: string[] = [];
      for (let i = 0; i < sentences.length; i += 2) {
        chunks.push(`<p>${escapeHtml(sentences.slice(i, i + 2).join(" "))}</p>`);
      }
      nextHtml = chunks.join("\n");
    }

    if (editorRef.current) {
      editorRef.current.innerHTML = nextHtml;
    }
    lastRawPropRef.current = nextHtml;
    onChange(nextHtml);
  }

  return (
    <div className="border border-slate-200 rounded-[4px] bg-white overflow-hidden">
      {/* Formatting Toolbar */}
      <div className="px-2 py-1.5 bg-[#F6F8FA] border-b border-slate-200 flex flex-wrap items-center gap-1">
        <button
          type="button"
          onClick={() => applyCommand("formatBlock", "<h3>")}
          title="Section Heading"
          className="px-2 py-1 rounded-[4px] border border-slate-200 bg-white hover:border-[#3B4FBF]/50 text-[#010440] text-[11px] font-semibold inline-flex items-center gap-1"
        >
          <Heading3 className="w-3.5 h-3.5" />
        </button>
        <button
          type="button"
          onClick={() => applyCommand("bold")}
          title="Bold"
          className="px-2 py-1 rounded-[4px] border border-slate-200 bg-white hover:border-[#3B4FBF]/50 text-[#010440]"
        >
          <Bold className="w-3.5 h-3.5" />
        </button>
        <button
          type="button"
          onClick={() => applyCommand("italic")}
          title="Italic"
          className="px-2 py-1 rounded-[4px] border border-slate-200 bg-white hover:border-[#3B4FBF]/50 text-[#010440]"
        >
          <Italic className="w-3.5 h-3.5" />
        </button>
        <button
          type="button"
          onClick={() => applyCommand("underline")}
          title="Underline"
          className="px-2 py-1 rounded-[4px] border border-slate-200 bg-white hover:border-[#3B4FBF]/50 text-[#010440]"
        >
          <Underline className="w-3.5 h-3.5" />
        </button>
        <button
          type="button"
          onClick={() => applyCommand("insertUnorderedList")}
          title="Bullet List"
          className="px-2 py-1 rounded-[4px] border border-slate-200 bg-white hover:border-[#3B4FBF]/50 text-[#010440]"
        >
          <List className="w-3.5 h-3.5" />
        </button>
        <button
          type="button"
          onClick={() => applyCommand("insertOrderedList")}
          title="Numbered List"
          className="px-2 py-1 rounded-[4px] border border-slate-200 bg-white hover:border-[#3B4FBF]/50 text-[#010440]"
        >
          <ListOrdered className="w-3.5 h-3.5" />
        </button>
        <button
          type="button"
          onClick={() => applyCommand("formatBlock", "<blockquote>")}
          title="Highlight Callout Quote"
          className="px-2 py-1 rounded-[4px] border border-slate-200 bg-white hover:border-[#3B4FBF]/50 text-[#010440]"
        >
          <Quote className="w-3.5 h-3.5" />
        </button>
        <button
          type="button"
          onClick={() => applyCommand("removeFormat")}
          title="Clear Formatting"
          className="px-2 py-1 rounded-[4px] border border-slate-200 bg-white hover:border-[#3B4FBF]/50 text-slate-600"
        >
          <RemoveFormatting className="w-3.5 h-3.5" />
        </button>

        <span className="h-4 w-px bg-slate-200 mx-0.5 hidden sm:inline-block" />

        {/* Text Optimization Actions */}
        <div className="flex flex-wrap items-center gap-1">
          <span className="text-[10px] font-bold uppercase text-[#3B4FBF] inline-flex items-center gap-0.5 px-1">
            <Sparkles className="w-3 h-3" /> Optimize:
          </span>
          <button
            type="button"
            onClick={() => runTextOptimize("clean")}
            className="px-2 py-0.5 rounded-[4px] border border-[#3B4FBF]/30 bg-[#EEF2FF] hover:bg-[#3B4FBF] hover:text-white text-[#010440] text-[10px] font-semibold"
          >
            Clean Spacing
          </button>
          <button
            type="button"
            onClick={() => runTextOptimize("bullets")}
            className="px-2 py-0.5 rounded-[4px] border border-[#3B4FBF]/30 bg-[#EEF2FF] hover:bg-[#3B4FBF] hover:text-white text-[#010440] text-[10px] font-semibold"
          >
            Bullets
          </button>
          <button
            type="button"
            onClick={() => runTextOptimize("formal")}
            className="px-2 py-0.5 rounded-[4px] border border-[#99A637]/60 bg-[#F3F5E4] hover:bg-[#99A637] text-[#010440] text-[10px] font-semibold"
          >
            Formal Frame
          </button>
          <button
            type="button"
            onClick={() => runTextOptimize("concise")}
            className="px-2 py-0.5 rounded-[4px] border border-slate-200 bg-white hover:border-[#3B4FBF]/50 text-[#010440] text-[10px] font-semibold"
          >
            Concise
          </button>
        </div>
      </div>

      {/* Smart Variable Chips */}
      <div className="px-2.5 py-1.5 bg-white border-b border-slate-100 flex flex-wrap items-center gap-1">
        <span className="text-[10px] font-semibold text-slate-500 mr-1">Insert Field:</span>
        {TOKEN_CHIPS.map((c) => (
          <button
            key={c.token}
            type="button"
            onClick={() => insertToken(c.token)}
            className="px-1.5 py-0.5 rounded-[4px] bg-[#F6F8FA] hover:bg-[#EEF2FF] border border-slate-200 hover:border-[#3B4FBF]/40 text-[10px] font-mono text-[#010440]"
          >
            {c.label}
          </button>
        ))}
      </div>

      {/* Editable Content Surface */}
      <div
        ref={editorRef}
        contentEditable
        suppressContentEditableWarning
        onInput={syncFromDom}
        onBlur={syncFromDom}
        onPaste={handlePaste}
        data-placeholder={placeholder}
        className="min-h-[190px] max-h-[340px] overflow-y-auto ocs-scroll px-3 py-2.5 text-xs text-[#010440] leading-relaxed focus:outline-none [&_p]:mb-2 [&_h3]:text-sm [&_h3]:font-bold [&_h3]:mb-1 [&_ul]:list-disc [&_ul]:pl-5 [&_ul]:mb-2 [&_ol]:list-decimal [&_ol]:pl-5 [&_ol]:mb-2 [&_blockquote]:border-l-2 [&_blockquote]:border-[#99A637] [&_blockquote]:pl-2.5 [&_blockquote]:py-1 [&_blockquote]:bg-[#F6F8FA] [&_blockquote]:my-1.5 empty:before:content-[attr(data-placeholder)] empty:before:text-slate-400"
      />

      <div className="px-2.5 py-1 bg-[#F6F8FA] border-t border-slate-200 flex items-center justify-between text-[10px] text-slate-500 font-mono tabular-nums">
        <span>Supports rich paragraphs, headings, lists &amp; live fields</span>
        <span>
          {plainStats.words} words · {plainStats.chars} chars
        </span>
      </div>
    </div>
  );
}
