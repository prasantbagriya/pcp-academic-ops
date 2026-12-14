import type { NextConfig } from "next";

const isStaticExport = process.env.NEXT_EXPORT === "true";

const nextConfig: NextConfig = {
  ...(isStaticExport
    ? {
        output: "export",
        images: { unoptimized: true },
        env: {
          NEXT_PUBLIC_STATIC_EXPORT: "true",
          NEXT_PUBLIC_API_URL: process.env.NEXT_PUBLIC_EXPORT_API_URL ?? "/api/v1",
        },
      }
    : {}),
  turbopack: {
    rules: {
      "*.css": {
        loaders: ["@tailwindcss/turbopack"],
        as: "*.css",
      },
    },
  },
};

export default nextConfig;
