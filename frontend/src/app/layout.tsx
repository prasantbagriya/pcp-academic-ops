import type { Metadata, Viewport } from "next";
import { Geist, Geist_Mono } from "next/font/google";
import { SupportDeskMount } from "@/support-desk/SupportDeskMount";
import "./globals.css";

const geistSans = Geist({
  variable: "--font-geist-sans",
  subsets: ["latin"],
});

const geistMono = Geist_Mono({
  variable: "--font-geist-mono",
  subsets: ["latin"],
});

export const metadata: Metadata = {
  title: "PCP Academic Ops — OCS, DPR & Faculty Monitoring",
  description:
    "Unified Academic Operations platform for PCP – Prince Eduhub, Sikar: 7 OCS Matrix Grids, Teacher DPR PWA, Floor Incharge Monitoring, and Executive Audits.",
  manifest: "/manifest.json",
};

export const viewport: Viewport = {
  themeColor: "#0f2942",
  width: "device-width",
  initialScale: 1,
};

export default function RootLayout({
  children,
}: Readonly<{
  children: React.ReactNode;
}>) {
  return (
    <html
      lang="en"
      className={`${geistSans.variable} ${geistMono.variable} h-full antialiased`}
    >
      <body className="min-h-full bg-slate-50 text-slate-900 flex flex-col">
        <SupportDeskMount>{children}</SupportDeskMount>
      </body>
    </html>
  );
}
