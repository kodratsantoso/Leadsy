import type { NextConfig } from "next";

const internalBackendUrl =
  process.env.API_INTERNAL_URL || "http://backend:8000";

const nextConfig: NextConfig = {
  reactStrictMode: false,
  experimental: {
    proxyTimeout: 120_000,
  },
  async rewrites() {
    return [
      {
        source: "/api/:path*",
        destination: `${internalBackendUrl.replace(/\/$/, "")}/api/:path*`,
      },
      {
        source: "/storage/:path*",
        destination: `${internalBackendUrl.replace(/\/$/, "")}/storage/:path*`,
      },
    ];
  },
  async redirects() {
    return [
      {
        source: "/:path*",
        has: [
          {
            type: "host",
            value: "leadsy.virtuenet.space",
          },
        ],
        destination: "https://leadsy.tech/:path*",
        permanent: true,
      },
      {
        source: "/:path*",
        has: [
          {
            type: "host",
            value: "leadgen.virtuenet.space",
          },
        ],
        destination: "https://leadsy.tech/:path*",
        permanent: true,
      },
      {
        source: "/settings/kpi-targets",
        destination: "/settings/targets/kpi",
        permanent: true,
      },
      {
        source: "/settings/email",
        destination: "/settings/integrations?tab=email",
        permanent: true,
      },
      {
        source: "/settings/integrations/digital-signature",
        destination: "/settings/integrations?tab=mekari_sign",
        permanent: true,
      },
      {
        source: "/settings/integrations/mekari-sign",
        destination: "/settings/integrations?tab=mekari_sign",
        permanent: true,
      },
      {
        source: "/settings/webhooks",
        destination: "/settings/integrations?tab=webhooks",
        permanent: true,
      },
      {
        source: "/whatsapp/local",
        destination: "/inbox?channel=whatsapp&engine=local",
        permanent: true,
      },
      {
        source: "/whatsapp",
        destination: "/inbox?channel=whatsapp",
        permanent: true,
      },
      {
        source: "/whatsapp/qontak",
        destination: "/inbox?channel=whatsapp&engine=qontak",
        permanent: true,
      },
    ];
  },
  async headers() {
    return [
      {
        source: "/sw.js",
        headers: [
          {
            key: "Cache-Control",
            value: "public, max-age=0, must-revalidate",
          },
          {
            key: "Service-Worker-Allowed",
            value: "/",
          },
        ],
      },
      {
        source: "/:path*",
        headers: [
          {
            key: "X-DNS-Prefetch-Control",
            value: "on",
          },
          {
            key: "Strict-Transport-Security",
            value: "max-age=63072000; includeSubDomains; preload",
          },
          {
            key: "X-XSS-Protection",
            value: "1; mode=block",
          },
          {
            key: "X-Frame-Options",
            value: "SAMEORIGIN",
          },
          {
            key: "X-Content-Type-Options",
            value: "nosniff",
          },
          {
            key: "Referrer-Policy",
            value: "strict-origin-when-cross-origin",
          },
          {
            key: "Permissions-Policy",
            value: "camera=(), microphone=(), geolocation=(self)",
          },
          {
            key: "Content-Security-Policy",
            value: "default-src 'self'; script-src 'self' 'unsafe-inline' 'unsafe-eval' https://maps.googleapis.com https://s3.tradingview.com https://*.tradingview.com https://*.tradingview-widget.com; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; img-src 'self' data: blob: https:; media-src 'self' blob: data:; font-src 'self' data: https://fonts.gstatic.com; connect-src 'self' https: wss:; frame-src 'self' https://*.tradingview.com https://*.tradingview-widget.com; frame-ancestors 'self'; object-src 'none'; base-uri 'self';",
          },
          {
            key: "Cross-Origin-Opener-Policy",
            value: "same-origin-allow-popups",
          },
          {
            key: "Cross-Origin-Resource-Policy",
            value: "same-origin",
          },
        ],
      },
    ];
  },
};

export default nextConfig;
