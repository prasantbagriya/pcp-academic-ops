import type { Metadata, Viewport } from "next";
import { Geist, Geist_Mono } from "next/font/google";
import { BiometricAppLockGate } from "@/components/BiometricAppLockGate";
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
    "Unified Academic Operations platform for PCP – Prince Eduhub, Sikar: OCS Matrix Grids, Teacher DPR PWA, Floor Incharge Monitoring, and Executive Audits.",
  manifest: "/manifest.json",
  icons: {
    icon: [
      { url: "/icon-192.png", sizes: "192x192", type: "image/png" },
      { url: "/icon-512.png", sizes: "512x512", type: "image/png" },
      { url: "/icon.svg", type: "image/svg+xml" },
    ],
    apple: [{ url: "/apple-touch-icon.png", sizes: "180x180", type: "image/png" }],
  },
  appleWebApp: {
    capable: true,
    statusBarStyle: "black-translucent",
    title: "PCP Ops",
  },
};

export const viewport: Viewport = {
  themeColor: "#010440",
  width: "device-width",
  initialScale: 1,
  viewportFit: "cover",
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
        <BiometricAppLockGate>
          <SupportDeskMount>{children}</SupportDeskMount>
        </BiometricAppLockGate>
      </body>
    </html>
  );
}
