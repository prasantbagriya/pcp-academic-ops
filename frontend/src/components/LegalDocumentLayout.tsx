import Link from "next/link";
import { ArrowLeft, CalendarRange, FileText, Headset, ShieldCheck, Trash2 } from "lucide-react";

export interface LegalSection {
  id: string;
  title: string;
  paragraphs: string[];
  bullets?: string[];
}

interface LegalDocumentLayoutProps {
  activePage: "privacy" | "terms" | "delete" | "support";
  title: string;
  subtitle: string;
  lastUpdated: string;
  sections: LegalSection[];
  children?: React.ReactNode;
}

export function LegalDocumentLayout({
  activePage,
  title,
  subtitle,
  lastUpdated,
  sections,
  children,
}: LegalDocumentLayoutProps) {
  return (
    <div className="min-h-screen bg-[#F6F8FA] text-[#010440] flex flex-col">
      <header className="bg-white/95 backdrop-blur-sm text-[#010440] border-b border-[#CCD3D9]/55 sticky top-0 z-20">
        <div className="max-w-4xl mx-auto px-4 sm:px-6 py-3 flex flex-col sm:flex-row sm:items-center justify-between gap-2.5">
          <div className="flex items-center justify-between gap-2 min-w-0">
            <Link href="/login" className="flex items-center gap-2.5 min-w-0">
              <span className="h-8 w-8 rounded-xl bg-[#010440] flex items-center justify-center shrink-0">
                <CalendarRange className="h-4 w-4 text-[#99A637]" />
              </span>
              <span className="min-w-0">
                <span className="block text-sm font-semibold tracking-[-0.01em] text-[#010440] truncate">
                  PCP Academic Ops
                </span>
                <span className="block text-[11px] text-slate-500 truncate">
                  Prince Eduhub, Sikar · scheduler.coachingsinsikar.com
                </span>
              </span>
            </Link>
            <Link
              href="/login"
              className="sm:hidden inline-flex items-center gap-1 px-3 py-1.5 rounded-lg bg-[#3B4FBF] text-white hover:bg-[#010440] text-xs font-semibold shrink-0"
            >
              <ArrowLeft className="h-3.5 w-3.5" />
              <span>Sign In</span>
            </Link>
          </div>

          <nav className="flex flex-nowrap overflow-x-auto no-scrollbar sm:flex-wrap items-center gap-1 text-xs font-medium">
            <Link
              href="/privacy-policy"
              className={`px-3 py-1.5 rounded-lg whitespace-nowrap shrink-0 transition-colors ${
                activePage === "privacy"
                  ? "bg-[#3B4FBF]/[0.09] text-[#010440] font-semibold"
                  : "text-slate-600 hover:bg-[#F1F4F7] hover:text-[#010440]"
              }`}
            >
              Privacy
            </Link>
            <Link
              href="/terms-of-service"
              className={`px-3 py-1.5 rounded-lg whitespace-nowrap shrink-0 transition-colors ${
                activePage === "terms"
                  ? "bg-[#3B4FBF]/[0.09] text-[#010440] font-semibold"
                  : "text-slate-600 hover:bg-[#F1F4F7] hover:text-[#010440]"
              }`}
            >
              Terms
            </Link>
            <Link
              href="/support"
              className={`px-3 py-1.5 rounded-lg whitespace-nowrap shrink-0 transition-colors ${
                activePage === "support"
                  ? "bg-[#3B4FBF]/[0.09] text-[#010440] font-semibold"
                  : "text-slate-600 hover:bg-[#F1F4F7] hover:text-[#010440]"
              }`}
            >
              Support
            </Link>
            <Link
              href="/delete-account"
              className={`px-3 py-1.5 rounded-lg whitespace-nowrap shrink-0 transition-colors ${
                activePage === "delete"
                  ? "bg-[#3B4FBF]/[0.09] text-[#010440] font-semibold"
                  : "text-slate-600 hover:bg-[#F1F4F7] hover:text-[#010440]"
              }`}
            >
              Delete Account
            </Link>
            <Link
              href="/login"
              className="hidden sm:inline-flex items-center gap-1 px-3 py-1.5 rounded-lg bg-[#3B4FBF] text-white hover:bg-[#010440] font-semibold ml-1 shrink-0"
            >
              <ArrowLeft className="h-3.5 w-3.5" />
              <span>Sign In</span>
            </Link>
          </nav>
        </div>
      </header>

      <main className="flex-1 max-w-4xl w-full mx-auto px-4 sm:px-6 py-8 sm:py-10 space-y-6">
        <section className="card-clean rounded-2xl p-6 sm:p-8 space-y-3">
          <div className="flex flex-wrap items-center justify-between gap-2">
            <span className="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-[#3B4FBF]/[0.08] text-[11px] font-semibold text-[#3B4FBF]">
              {activePage === "privacy" ? (
                <ShieldCheck className="h-3.5 w-3.5" />
              ) : activePage === "support" ? (
                <Headset className="h-3.5 w-3.5" />
              ) : activePage === "delete" ? (
                <Trash2 className="h-3.5 w-3.5" />
              ) : (
                <FileText className="h-3.5 w-3.5" />
              )}
              <span>
                {activePage === "support"
                  ? "Institutional Support Guide"
                  : activePage === "delete"
                    ? "Account Deletion Request"
                    : "Official Institutional Policy"}
              </span>
            </span>
            <span className="text-xs font-medium text-slate-500">
              Effective Date: {lastUpdated}
            </span>
          </div>

          <h1 className="text-xl sm:text-2xl font-semibold tracking-[-0.015em] text-[#010440] heading-balance">
            {title}
          </h1>
          <p className="text-sm text-slate-600 leading-relaxed text-pretty">{subtitle}</p>

          <div className="pt-3 border-t border-[#CCD3D9]/50 grid grid-cols-1 sm:grid-cols-3 gap-2 text-xs text-slate-600">
            <div>
              <span className="font-semibold text-[#010440]">Operator:</span> Prince Eduhub (PCP),
              Sikar
            </div>
            <div>
              <span className="font-semibold text-[#010440]">Platform:</span>{" "}
              scheduler.coachingsinsikar.com
            </div>
            <div>
              <span className="font-semibold text-[#010440]">App Identifier:</span> scheduler.app
            </div>
          </div>
        </section>

        <div className="card-clean rounded-2xl divide-y divide-[#CCD3D9]/45">
          {sections.map((section, idx) => (
            <section
              key={section.id}
              id={section.id}
              className="p-5 sm:p-6 space-y-2.5"
            >
              <h2 className="text-base font-bold text-[#010440] flex items-baseline gap-2">
                <span className="text-xs font-mono font-semibold text-[#3B4FBF]">
                  {String(idx + 1).padStart(2, "0")}.
                </span>
                <span>{section.title}</span>
              </h2>
              {section.paragraphs.map((para, pIdx) => (
                <p key={pIdx} className="text-sm text-slate-700 leading-relaxed">
                  {para}
                </p>
              ))}
              {section.bullets && section.bullets.length > 0 && (
                <ul className="list-disc pl-5 space-y-1.5 text-sm text-slate-700 leading-relaxed pt-1">
                  {section.bullets.map((item, bIdx) => (
                    <li key={bIdx}>{item}</li>
                  ))}
                </ul>
              )}
            </section>
          ))}
        </div>
        {children}
      </main>

      <footer className="bg-white border-t border-slate-200">
        <div className="max-w-4xl mx-auto px-4 sm:px-6 py-4 flex flex-wrap items-center justify-between gap-3 text-xs text-slate-500">
          <span>
            &copy; {new Date().getFullYear()} Prince Eduhub (PCP Academic Ops), Sikar. All rights
            reserved.
          </span>
          <div className="flex flex-wrap items-center gap-4 font-medium">
            <Link href="/privacy-policy" className="text-[#3B4FBF] hover:underline">
              Privacy Policy
            </Link>
            <Link href="/terms-of-service" className="text-[#3B4FBF] hover:underline">
              Terms of Service
            </Link>
            <Link href="/support" className="text-[#3B4FBF] hover:underline">
              Support
            </Link>
            <Link href="/delete-account" className="text-[#3B4FBF] hover:underline">
              Delete Account
            </Link>
            <Link href="/login" className="text-[#010440] hover:underline">
              Portal Sign In
            </Link>
          </div>
        </div>
      </footer>
    </div>
  );
}
