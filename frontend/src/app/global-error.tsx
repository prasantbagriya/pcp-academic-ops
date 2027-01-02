"use client";

export default function GlobalError({
  error,
  reset,
}: {
  error: Error & { digest?: string };
  reset: () => void;
}) {
  return (
    <html lang="en">
      <body className="min-h-screen bg-[#F6F8FA] text-slate-900 flex items-center justify-center p-6">
        <div className="max-w-md w-full rounded-xl bg-white border border-slate-200 p-5 shadow-sm space-y-3 text-xs">
          <div className="font-bold text-sm text-[#010440]">
            Something went wrong while loading the app
          </div>
          <p className="text-slate-600">
            {error?.message || "An unexpected error occurred. Please retry or reload the page."}
          </p>
          <div className="flex gap-2">
            <button
              type="button"
              onClick={() => reset()}
              className="px-4 py-2 rounded-lg bg-[#010440] text-white font-semibold"
            >
              Try Again
            </button>
            <button
              type="button"
              onClick={() => window.location.reload()}
              className="px-4 py-2 rounded-lg border border-slate-300 text-slate-700 font-semibold"
            >
              Reload Page
            </button>
          </div>
        </div>
      </body>
    </html>
  );
}
