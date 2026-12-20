import localFont from "next/font/local";

/**
 * Leadsy Centralized Typography Architecture
 * Single Source of Truth (SSOT) for font loading across the application.
 *
 * 1. Display Typography: Plus Jakarta Sans (Headlines, Page Titles, Section Headings, Marketing)
 * 2. Interface Typography: Geist Sans (Application Body, Navigation, Tables, Forms, Buttons, Dialogs)
 * 3. Technical Typography: Geist Mono (IDs, Endpoints, Code, JSON Payloads, Logs, Webhooks)
 *
 * All fonts are self-hosted via Next.js `next/font/local` (variable WOFF2 assets in
 * `frontend/app/fonts/`) so builds are 100% deterministic, zero-CLS, and immune to
 * upstream Google Fonts CDN / `@next/font` loader flakes in CI/Docker.
 */

export const displayFont = localFont({
  src: "../app/fonts/PlusJakartaSans-Variable.woff2",
  weight: "200 800",
  style: "normal",
  variable: "--font-plus-jakarta",
  display: "swap",
  fallback: ["system-ui", "-apple-system", "BlinkMacSystemFont", "Segoe UI", "sans-serif"],
});

export const interfaceFont = localFont({
  src: "../app/fonts/Geist-Variable.woff2",
  weight: "100 900",
  style: "normal",
  variable: "--font-geist-sans",
  display: "swap",
  fallback: ["system-ui", "-apple-system", "BlinkMacSystemFont", "Segoe UI", "sans-serif"],
});

export const technicalFont = localFont({
  src: "../app/fonts/GeistMono-Variable.woff2",
  weight: "100 900",
  style: "normal",
  variable: "--font-geist-mono",
  display: "swap",
  fallback: ["ui-monospace", "SFMono-Regular", "Menlo", "Monaco", "Consolas", "monospace"],
});

/**
 * Combined CSS variable class names to inject on the root layout <html> or <body> element.
 */
export const fontVariables = `${displayFont.variable} ${interfaceFont.variable} ${technicalFont.variable}`;
