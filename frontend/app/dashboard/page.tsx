"use client";

import { useEffect, useMemo, useState } from "react";
import { APIProvider, AdvancedMarker, InfoWindow, Map, useApiIsLoaded, useMap } from "@vis.gl/react-google-maps";
import { Building2, TrendingUp, AlertTriangle, Target, ArrowUpRight, ArrowRight, BarChart3, Loader2, ShieldCheck, Zap, Activity, Sparkles, MapPin, Search, BrainCircuit, RefreshCw, CheckCircle2, Clock, Users, Trophy, Award, DollarSign, Percent, HelpCircle, Maximize2, Minimize2, ExternalLink, ZoomIn, RotateCcw, Compass } from "lucide-react";
import { useQuery } from "@tanstack/react-query";
import { apiFetch } from "@/lib/apiFetch";
import { cn } from "@/lib/utils";
import { Tabs } from "@/components/ui/tabs";

import { AILoader } from "@/components/ui/ai-loader";
import { ProgressiveFluxLoader } from "@/components/ui/progressive-flux-loader";
import Link from "next/link";
import { resolveStageColor } from "@/lib/stage-colors";
import { useNumberFormat } from "@/lib/hooks/use-number-format";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { Modal } from "@/components/ui/modal";
import { Table, TableBody, TableCell, TableEmpty, TableHead, TableHeaderCell, TableRow, TableShell } from "@/components/ui/table";
import { useGoogleMapsTheme } from "@/lib/maps-theme";
import dynamic from "next/dynamic";
import Highcharts from "highcharts";

// Dynamically import chart libraries to bypass Next.js SSR document reference errors
const Chart = dynamic(() => import("react-apexcharts"), { ssr: false });
const HighchartsReact = dynamic(() => import("highcharts-react-official"), { ssr: false });

const DEFAULT_CENTER = { lat: -0.7893, lng: 113.9213 }; // Titik Tengah Geografis Negara Indonesia (Seluruh Teritori)
const DEFAULT_ZOOM = 5;

interface ProvinceConfig {
  id: string;
  name: string;
  aliases: string[];
  center: { lat: number; lng: number };
  zoom: number;
}

const INDONESIA_PROVINCES: ProvinceConfig[] = [
  { id: "dki-jakarta", name: "DKI Jakarta", aliases: ["jakarta", "dki jakarta", "daerah khusus ibukota jakarta", "jaksel", "jakbar", "jakpus", "jaktim", "jakut", "kuningan", "setiabudi"], center: { lat: -6.2088, lng: 106.8456 }, zoom: 11 },
  { id: "jawa-timur", name: "Jawa Timur", aliases: ["jawa timur", "east java", "surabaya", "malang", "sidoarjo", "gresik", "pasuruan", "kediri", "banyuwangi", "jember", "mojokerto"], center: { lat: -7.5361, lng: 112.2384 }, zoom: 9 },
  { id: "jawa-barat", name: "Jawa Barat", aliases: ["jawa barat", "west java", "bekasi", "cikarang", "bogor", "bandung", "depok", "karawang", "cirebon", "sukabumi", "tasikmalaya", "cimahi"], center: { lat: -6.9175, lng: 107.6191 }, zoom: 10 },
  { id: "banten", name: "Banten", aliases: ["banten", "tangerang", "tangsel", "serang", "cilegon", "pandeglang", "lebak"], center: { lat: -6.4058, lng: 106.0640 }, zoom: 10 },
  { id: "bali", name: "Bali", aliases: ["bali", "denpasar", "badung", "kuta", "seminyak", "ubud", "gianyar", "buleleng"], center: { lat: -8.4095, lng: 115.1889 }, zoom: 10 },
  { id: "jawa-tengah", name: "Jawa Tengah", aliases: ["jawa tengah", "central java", "semarang", "solo", "surakarta", "magelang", "pekalongan", "kudus", "cilacap", "banyumas", "purwokerto"], center: { lat: -7.1510, lng: 110.1403 }, zoom: 10 },
  { id: "di-yogyakarta", name: "DI Yogyakarta", aliases: ["yogyakarta", "jogja", "sleman", "bantul", "gunungkidul", "kulon progo"], center: { lat: -7.7956, lng: 110.3695 }, zoom: 11 },
  { id: "sulawesi-selatan", name: "Sulawesi Selatan", aliases: ["sulawesi selatan", "sulsel", "south sulawesi", "makassar", "gowa", "maros", "parepare", "palopo"], center: { lat: -5.1477, lng: 119.4327 }, zoom: 9 },
  { id: "sumatera-utara", name: "Sumatera Utara", aliases: ["sumatera utara", "sumut", "north sumatra", "medan", "deli serdang", "siantar", "binjai"], center: { lat: 3.5952, lng: 98.6722 }, zoom: 9 },
  { id: "kalimantan-timur", name: "Kalimantan Timur", aliases: ["kalimantan timur", "kaltim", "east kalimantan", "samarinda", "balikpapan", "nusantara", "ikn", "kutai"], center: { lat: -1.2379, lng: 116.8529 }, zoom: 9 },
];

function identifyProvince(point: DashboardMapPoint): string {
  const addr = (point.address || "").toLowerCase();
  for (const prov of INDONESIA_PROVINCES) {
    if (prov.aliases.some((alias) => addr.includes(alias))) {
      return prov.id;
    }
  }
  return "lainnya";
}

type DashboardMapPoint = {
  id: number;
  company_name: string;
  address?: string | null;
  lat: number;
  lng: number;
  lead_score?: number | null;
  qualification_status?: string | null;
  funnel_stage?: { id: number; name: string; color?: string | null } | null;
};

type TrackingFunnelStep = {
  id?: number | string;
  label: string;
  value: number;
  percentage?: number;
  estimated_amount?: number;
  estimated_percentage?: number;
  color: string;
  href: string;
};

type DrilldownState = {
  title?: string;
  description?: string;
  href?: string;
  block_key?: string;
  role?: string;
  user_id?: number | string;
  stage?: string;
  confidentiality_filter?: string;
  confidentiality_level?: string;
  month?: string;
} | null;

type DrilldownLead = {
  id: number;
  company_name: string;
  address?: string | null;
  lead_score?: number | null;
  qualification_status?: string | null;
  estimated_closing_amount?: number | string | null;
  realized_closing_amount?: number | string | null;
  funnel_stage?: { name?: string | null } | null;
  funnelStage?: { name?: string | null } | null;
  owner?: { name?: string | null } | null;
};

type PaginatedLeads = {
  data: DrilldownLead[];
  current_page: number;
  last_page: number;
  total: number;
};

type ProductAggregate = {
  label: string;
  value: number;
  count?: number;
  estimated_volume?: number;
  href: string;
};

type SourceChannelAggregate = {
  label: string;
  value: number;
  href: string;
  source_label?: string | null;
  source_type?: string | null;
  channel_type_id?: number | null;
};

/**
 * Whether a metric's change is good news. Most metrics improve as they rise,
 * but some (duplicate rate) improve as they fall — colouring those by direction
 * alone told the reader a worsening number was an improvement.
 * Returns null when there is nothing to judge.
 */
function deltaIsGood(change?: string | null, lowerIsBetter?: boolean): boolean | null {
  if (!change) return null;
  const rising = change.startsWith("+");
  const falling = change.startsWith("-");
  if (!rising && !falling) return null;
  return lowerIsBetter ? falling : rising;
}

function deltaToneClass(change?: string | null, lowerIsBetter?: boolean): string {
  const good = deltaIsGood(change, lowerIsBetter);
  if (good === null) return "text-muted-foreground";
  return good ? "text-[var(--status-success)]" : "text-[var(--status-danger)]";
}

function PipelineHealthBadge({ health }: { health?: string }) {
  const cfg = {
    healthy: "bg-[color-mix(in_oklch,var(--status-success)_15%,transparent)] text-[var(--status-success)] border-[var(--status-success)]/40",
    warning: "bg-[color-mix(in_oklch,var(--status-warning)_15%,transparent)] text-[var(--status-warning)] border-[var(--status-warning)]/40",
    critical: "bg-[color-mix(in_oklch,var(--status-danger)_15%,transparent)] text-[var(--status-danger)] border-[var(--status-danger)]/40",
  }[health ?? "critical"] ?? "bg-muted text-muted-foreground border-border";
  return (
    <span className={`inline-flex items-center gap-1 rounded-full border px-2.5 py-0.5 text-xs font-semibold uppercase ${cfg}`}>
      <ShieldCheck className="h-3 w-3" />{health ?? "—"}
    </span>
  );
}

function ScoreMeter({ value, max = 100, color }: { value: number; max?: number; color: string }) {
  const pct = Math.max(0, Math.min(100, (value / max) * 100));
  return (
    <div className="h-2 w-full rounded-full bg-muted/50 overflow-hidden">
      <div className="h-full rounded-full transition-all duration-700" style={{ width: `${pct}%`, backgroundColor: color }} />
    </div>
  );
}

function leadsApiPathFromHref(href: string, page: number, search: string): string {
  const url = new URL(href, "https://leadsy.local");
  const params = new URLSearchParams(url.search);
  params.set("per_page", "10");
  params.set("page", String(page));
  params.set("sort", "created_at");
  params.set("dir", "desc");

  if (search.trim()) {
    params.set("search", search.trim());
  } else {
    params.delete("search");
  }

  return `/leads?${params.toString()}`;
}

function hrefWithParam(href: string, key: string, value: string): string {
  const url = new URL(href, "https://leadsy.local");
  url.searchParams.set(key, value);

  return `${url.pathname}${url.search}`;
}

function CountdownWidget() {
  const [timeLeft, setTimeLeft] = useState({ days: 0, hours: 0, minutes: 0, seconds: 0 });

  useEffect(() => {
    const calculateTimeLeft = () => {
      const now = new Date();
      const year = now.getFullYear();
      const month = now.getMonth(); // 0-indexed
      let endMonth;

      if (month >= 0 && month <= 2) {
        endMonth = 2; // March
      } else if (month >= 3 && month <= 5) {
        endMonth = 5; // June
      } else if (month >= 6 && month <= 8) {
        endMonth = 8; // September
      } else {
        endMonth = 11; // December
      }

      const endOfQuarter = new Date(year, endMonth + 1, 0, 23, 59, 59, 999);
      const diff = endOfQuarter.getTime() - now.getTime();

      if (diff <= 0) {
        return { days: 0, hours: 0, minutes: 0, seconds: 0 };
      }

      return {
        days: Math.floor(diff / (1000 * 60 * 60 * 24)),
        hours: Math.floor((diff / (1000 * 60 * 60)) % 24),
        minutes: Math.floor((diff / (1000 * 60)) % 60),
        seconds: Math.floor((diff / 1000) % 60),
      };
    };

    setTimeLeft(calculateTimeLeft());
    const timer = setInterval(() => {
      setTimeLeft(calculateTimeLeft());
    }, 1000);

    return () => clearInterval(timer);
  }, []);

  const formatNum = (n: number) => String(n).padStart(2, "0");
  const quarterNum = Math.floor(new Date().getMonth() / 3) + 1;

  return (
    <div className="flex items-center gap-2 rounded-lg border border-[var(--brand)]/20 bg-[color-mix(in_oklch,var(--brand)_5%,transparent)] px-3 py-1.5 backdrop-blur-sm shadow-sm">
      <Clock className="h-4 w-4 text-[color:var(--brand)] animate-pulse" />
      <span className="text-xs font-semibold text-muted-foreground mr-1">Q{quarterNum} Ends:</span>
      <div className="flex items-center gap-1 font-mono text-xs font-bold text-[color:var(--brand)]">
        <span>{formatNum(timeLeft.days)}</span>
        <span className="text-muted-foreground font-sans font-medium text-[10px]">d</span>
        <span className="text-muted-foreground/50">:</span>
        <span>{formatNum(timeLeft.hours)}</span>
        <span className="text-muted-foreground font-sans font-medium text-[10px]">h</span>
        <span className="text-muted-foreground/50">:</span>
        <span>{formatNum(timeLeft.minutes)}</span>
        <span className="text-muted-foreground font-sans font-medium text-[10px]">m</span>
        <span className="text-muted-foreground/50">:</span>
        <span className="text-[var(--status-danger)]">{formatNum(timeLeft.seconds)}</span>
        <span className="text-muted-foreground font-sans font-medium text-[10px]">s</span>
      </div>
    </div>
  );
}

function MapCameraHandler({
  targetCenter,
  targetZoom,
  onZoomChange,
}: {
  targetCenter: { lat: number; lng: number } | null;
  targetZoom: number | null;
  onZoomChange: (zoom: number) => void;
}) {
  const map = useMap();

  useEffect(() => {
    if (!map) return;
    if (targetCenter && typeof targetZoom === "number") {
      map.panTo(targetCenter);
      map.setZoom(targetZoom);
    }
  }, [map, targetCenter, targetZoom]);

  useEffect(() => {
    if (!map) return;
    const listener = map.addListener("zoom_changed", () => {
      const z = map.getZoom();
      if (typeof z === "number") {
        onZoomChange(z);
      }
    });
    return () => {
      listener.remove();
    };
  }, [map, onZoomChange]);

  return null;
}

function MapMarkersAndInfo({
  mapPoints,
  selectedMapPoint,
  setSelectedMapPoint,
  currentZoom,
  provinceSummaries,
  onSelectProvince,
}: {
  mapPoints: DashboardMapPoint[];
  selectedMapPoint: DashboardMapPoint | null;
  setSelectedMapPoint: (point: DashboardMapPoint | null) => void;
  currentZoom: number;
  provinceSummaries: {
    id: string;
    name: string;
    center: { lat: number; lng: number };
    zoom: number;
    count: number;
  }[];
  onSelectProvince: (prov: { id: string; name: string; center: { lat: number; lng: number }; zoom: number }) => void;
}) {
  const apiIsLoaded = useApiIsLoaded();
  if (!apiIsLoaded) return null;

  const isZoomedIn = currentZoom >= 8;

  return (
    <>
      {/* 1. Mode Nasional / Zoom Out (currentZoom < 8): POI individual disembunyikan, tampilkan Cluster Provinsi */}
      {!isZoomedIn &&
        provinceSummaries.map((prov) => (
          <AdvancedMarker
            key={`cluster-${prov.id}`}
            position={prov.center}
            onClick={() => onSelectProvince(prov)}
          >
            <div className="group relative flex flex-col items-center cursor-pointer select-none transition-all duration-300 hover:scale-110 active:scale-95">
              <div className="relative flex items-center gap-2 rounded-full border-2 border-white bg-slate-900/90 dark:bg-card/95 px-3 py-1.5 text-white shadow-xl backdrop-blur-md transition-shadow group-hover:shadow-2xl">
                <span className="flex h-5 w-5 items-center justify-center rounded-full bg-brand text-[11px] font-bold text-white shadow-xs">
                  {prov.count}
                </span>
                <span className="text-xs font-semibold tracking-tight text-white pr-1">
                  {prov.name}
                </span>
              </div>
              <div className="mt-1 flex items-center gap-1 rounded-md bg-white/95 dark:bg-slate-900/95 px-2 py-0.5 text-[10px] font-semibold text-foreground shadow-xs border border-border">
                <ZoomIn className="h-3 w-3 text-brand" />
                <span>Klik untuk Zoom</span>
              </div>
            </div>
          </AdvancedMarker>
        ))}

      {/* 2. Mode Wilayah / Zoom In (currentZoom >= 8): Tampilkan Titik POI Individual Leads */}
      {isZoomedIn &&
        mapPoints.map((point) => (
          <AdvancedMarker
            key={point.id}
            position={{ lat: Number(point.lat), lng: Number(point.lng) }}
            onClick={() => setSelectedMapPoint(point)}
          >
            <div className="flex flex-col items-center">
              <div
                className="flex h-8 w-8 items-center justify-center rounded-full border-2 border-background text-white shadow-lg transition-all duration-300 hover:scale-125 active:scale-95 cursor-pointer animate-fade-in"
                style={{ backgroundColor: resolveStageColor(point.funnel_stage?.color) }}
                title={`${point.company_name} (${point.funnel_stage?.name ?? "Lead"})`}
              >
                <MapPin className="h-4 w-4" />
              </div>
            </div>
          </AdvancedMarker>
        ))}

      {/* InfoWindow saat POI diklik */}
      {selectedMapPoint && isZoomedIn ? (
        <InfoWindow
          position={{ lat: Number(selectedMapPoint.lat), lng: Number(selectedMapPoint.lng) }}
          onCloseClick={() => setSelectedMapPoint(null)}
        >
          <div className="min-w-56 space-y-2 text-sm text-foreground p-1">
            <p className="font-bold text-base leading-snug">{selectedMapPoint.company_name}</p>
            <p className="text-xs text-muted-foreground leading-relaxed line-clamp-2">
              {selectedMapPoint.address || "Lokasi terdaftar di Indonesia"}
            </p>
            <div className="flex items-center justify-between gap-2 border-t border-border pt-2 mt-1 text-xs">
              <span
                className="font-medium flex items-center gap-1.5 px-2 py-0.5 rounded-full text-white text-[11px]"
                style={{ backgroundColor: resolveStageColor(selectedMapPoint.funnel_stage?.color) }}
              >
                {selectedMapPoint.funnel_stage?.name ?? "Lead Terdaftar"}
              </span>
              <span className="text-muted-foreground bg-muted font-medium px-2 py-0.5 rounded text-[11px]">
                Score {selectedMapPoint.lead_score ?? "—"}
              </span>
            </div>
            <div className="pt-1.5 border-t border-border/50">
              <Link
                href={`/leads?search=${encodeURIComponent(selectedMapPoint.company_name)}`}
                className="block text-center text-xs font-semibold text-brand hover:underline"
              >
                Buka Detail Lead →
              </Link>
            </div>
          </div>
        </InfoWindow>
      ) : null}
    </>
  );
}

export default function DashboardPage() {
  const { colorScheme: mapColorScheme, styles: mapStyles } = useGoogleMapsTheme();
  const { formatNumber, formatCurrency } = useNumberFormat();
  const [mapsApiKey, setMapsApiKey] = useState("");
  const [mapsEnabled, setMapsEnabled] = useState(true);
  const [selectedMapPoint, setSelectedMapPoint] = useState<DashboardMapPoint | null>(null);
  const [drilldown, setDrilldown] = useState<DrilldownState>(null);
  const [drilldownSearch, setDrilldownSearch] = useState("");
  const [drilldownPage, setDrilldownPage] = useState(1);
  const [hintModal, setHintModal] = useState<{ title: string; description: string; attention: string; action: string } | null>(null);
  const [isMapFullWidth, setIsMapFullWidth] = useState(true);
  const [currentZoom, setCurrentZoom] = useState(DEFAULT_ZOOM);
  const [cameraTarget, setCameraTarget] = useState<{ center: { lat: number; lng: number }; zoom: number } | null>(null);
  const [selectedProvinceId, setSelectedProvinceId] = useState<string | null>(null);

  const [colors, setColors] = useState({
    brand: "#8b5cf6",
    success: "#10b981",
    warning: "#f59e0b",
    danger: "#ef4444",
    info: "#3b82f6",
    mutedForeground: "#6b7280"
  });

  const getCSSVar = (name: string, fallback: string) => {
    if (typeof window === "undefined") return fallback;
    return getComputedStyle(document.documentElement).getPropertyValue(name).trim() || fallback;
  };

  useEffect(() => {
    const updateColors = () => {
      setColors({
        brand: getCSSVar("--brand", "#8b5cf6"),
        success: getCSSVar("--success", "#10b981"),
        warning: getCSSVar("--warning", "#f59e0b"),
        danger: getCSSVar("--danger", "#ef4444"),
        info: getCSSVar("--info", "#3b82f6"),
        mutedForeground: getCSSVar("--muted-foreground", "#6b7280"),
      });
    };
    updateColors();
    const observer = new MutationObserver(updateColors);
    observer.observe(document.documentElement, { attributes: true, attributeFilter: ["class"] });
    return () => observer.disconnect();
  }, []);

  const apiIsLoaded = useApiIsLoaded();
  const [aiModalOpen, setAiModalOpen] = useState(false);

  const [aiLoading, setAiLoading] = useState(false);
  const [aiData, setAiData] = useState<{
    explanation?: string;
    strategic_suggestions?: string[];
    critical_points?: string[];
  } | null>(null);
  const [aiError, setAiError] = useState("");

  const fetchAiInsight = async (refresh = false) => {
    setAiLoading(true);
    setAiError("");
    try {
      const res = await apiFetch(`/dashboard/ai-insight${refresh ? "?refresh=true" : ""}`, {
        method: "POST"
      });
      if (!res.ok) throw new Error("Gagal memuat insight");
      const json = await res.json();
      setAiData(json.data);
    } catch (err) {
      setAiError(describeThrown(err, "Gagal menghubungi server").title);
    } finally {
      setAiLoading(false);
    }
  };

  useEffect(() => {
    apiFetch("/settings/public")
      .then((res) => res.json())
      .then((json) => {
        const settings = json?.data ?? {};
        setMapsApiKey(settings.GOOGLE_MAPS_BROWSER_API_KEY || process.env.NEXT_PUBLIC_GOOGLE_MAPS_API_KEY || "");
        setMapsEnabled(settings.GOOGLE_MAPS_ENABLED === undefined || settings.GOOGLE_MAPS_ENABLED === true || settings.GOOGLE_MAPS_ENABLED === "true");
      })
      .catch(() => {
        setMapsApiKey(process.env.NEXT_PUBLIC_GOOGLE_MAPS_API_KEY ?? "");
        setMapsEnabled(true);
      });
  }, []);

  const [period, setPeriod] = useState("all");
  const [activeTab, setActiveTab] = useState<"pipeline" | "team" | "confidentiality">("pipeline");

  const { data, isLoading } = useQuery({
    queryKey: ["dashboard", period],
    queryFn: async () => { const r = await apiFetch(`/dashboard?period=${period}`); return r.json(); },
  });

  const { data: pqData } = useQuery({
    queryKey: ["pipeline-quality"],
    queryFn: async () => { const r = await apiFetch("/analytics/pipeline-quality"); return r.json(); },
  });

  const drilldownApiPath = drilldown && drilldown.href 
    ? leadsApiPathFromHref(drilldown.href, drilldownPage, drilldownSearch) 
    : drilldown && (drilldown.confidentiality_filter || drilldown.confidentiality_level || drilldown.month) 
      ? `/dashboard/confidentiality/drilldown?page=${drilldownPage}${drilldownSearch ? `&search=${drilldownSearch}` : ''}${drilldown.confidentiality_filter ? `&confidentiality_filter=${drilldown.confidentiality_filter}` : ''}${drilldown.confidentiality_level ? `&confidentiality_level=${drilldown.confidentiality_level}` : ''}${drilldown.month ? `&month=${drilldown.month}` : ''}`
    : drilldown && drilldown.block_key 
      ? `/dashboard/team-performance/drilldown?block_key=${drilldown.block_key}${drilldown.role ? `&role=${drilldown.role}` : ''}${drilldown.user_id ? `&user_id=${drilldown.user_id}` : ''}${drilldown.stage ? `&stage=${drilldown.stage}` : ''}&page=${drilldownPage}${drilldownSearch ? `&search=${drilldownSearch}` : ''}` 
    : null;
  const { data: drilldownData, isFetching: isDrilldownLoading } = useQuery({
    queryKey: ["dashboard-lead-drilldown", drilldownApiPath],
    enabled: Boolean(drilldownApiPath),
    queryFn: async () => {
      const response = await apiFetch(drilldownApiPath as string);
      return response.json();
    },
  });

  const pq = pqData?.data;
  const dashboard = data?.data || data || {};
  const mapPoints: DashboardMapPoint[] = dashboard.map_points ?? [];

  const provinceSummaries = useMemo(() => {
    const counts: Record<string, number> = {};
    const pointsMap: Record<string, DashboardMapPoint[]> = {};

    mapPoints.forEach((point) => {
      const provId = identifyProvince(point);
      counts[provId] = (counts[provId] || 0) + 1;
      if (!pointsMap[provId]) pointsMap[provId] = [];
      pointsMap[provId].push(point);
    });

    const list = INDONESIA_PROVINCES.map((prov) => ({
      id: prov.id,
      name: prov.name,
      center: prov.center,
      zoom: prov.zoom,
      count: counts[prov.id] || 0,
      points: pointsMap[prov.id] || [],
    })).filter((prov) => prov.count > 0);

    list.sort((a, b) => b.count - a.count);

    if (counts["lainnya"]) {
      list.push({
        id: "lainnya",
        name: "Lainnya",
        center: { lat: -2.5, lng: 118.0 },
        zoom: 6,
        count: counts["lainnya"],
        points: pointsMap["lainnya"] || [],
      });
    }

    return list;
  }, [mapPoints]);

  const handleSelectProvince = (prov: { id: string; name: string; center: { lat: number; lng: number }; zoom: number }) => {
    setSelectedProvinceId(prov.id);
    setCurrentZoom(prov.zoom);
    setCameraTarget({ center: prov.center, zoom: prov.zoom });
  };

  const handleResetToNational = () => {
    setSelectedProvinceId(null);
    setCurrentZoom(DEFAULT_ZOOM);
    setCameraTarget({ center: DEFAULT_CENTER, zoom: DEFAULT_ZOOM });
  };
  const salesAchievement = dashboard.sales_achievement ?? {};
  const salesFunnelTracking = dashboard.sales_funnel_tracking ?? {};
  const sourceChannelBreakdown = dashboard.source_channel_breakdown ?? {};
  const wonTrackingFunnel: TrackingFunnelStep[] = salesFunnelTracking.funnels?.won ?? salesFunnelTracking.funnel ?? [];
  const lostTrackingFunnel: TrackingFunnelStep[] = salesFunnelTracking.funnels?.lost ?? [];
  const salesVolume: ProductAggregate[] = salesFunnelTracking.sales_volume ?? [];
  const totalMarket: ProductAggregate[] = salesFunnelTracking.total_market ?? [];
  const salesVolumeRows = [...salesVolume].sort((a, b) => (Number(b.value) || 0) - (Number(a.value) || 0));
  const leadSources: SourceChannelAggregate[] = sourceChannelBreakdown.sources ?? [];
  const leadChannels: SourceChannelAggregate[] = sourceChannelBreakdown.channels ?? [];

  const stats = [
    {
      label: "Total Leads",
      value: dashboard.total_leads ?? "—",
      icon: Building2,
      change: dashboard.leads_change ?? null,
      href: "/leads",
      trend: dashboard.metrics_trends?.total_leads ?? [],
    },
    {
      label: "Qualified",
      value: dashboard.qualified_leads ?? "—",
      icon: Target,
      change: dashboard.qualified_change ?? null,
      href: "/leads?qualification_status=eligible",
      trend: dashboard.metrics_trends?.qualified_leads ?? [],
    },
    {
      label: "In Pipeline",
      value: dashboard.pipeline_leads ?? dashboard.total_leads ?? "—",
      icon: TrendingUp,
      change: dashboard.pipeline_change ?? null,
      href: "/leads?pipeline_status=active",
      trend: dashboard.metrics_trends?.pipeline_leads ?? [],
    },
    {
      label: "Duplicate Rate",
      value: dashboard.duplicate_rate ?? (dashboard.duplicate_ratio != null ? `${dashboard.duplicate_ratio}%` : "—"),
      icon: AlertTriangle,
      change: dashboard.duplicate_change ?? null,
      lowerIsBetter: true,
      href: "/leads?duplicate_status=duplicates",
      trend: dashboard.metrics_trends?.duplicate_rate ?? [],
    },
  ];

  const statusStats = [
    {
      label: "Pending",
      value: dashboard.by_status?.pending ?? 0,
      color: "text-[var(--status-warning)] bg-[var(--status-warning-soft)] border-[color:var(--status-warning)]/20",
      icon: RefreshCw,
      href: "/leads?qualification_status=pending"
    },
    {
      label: "Potential",
      value: dashboard.by_status?.potential ?? 0,
      color: "text-[var(--status-info)] bg-[var(--status-info-soft)] border-[color:var(--status-info)]/20",
      icon: Activity,
      href: "/leads?qualification_status=potential"
    },
    {
      label: "Eligible",
      value: dashboard.by_status?.eligible ?? 0,
      color: "text-[var(--status-success)] bg-[var(--status-success-soft)] border-[color:var(--status-success)]/20",
      icon: CheckCircle2,
      href: "/leads?qualification_status=eligible"
    },
    {
      label: "Not Eligible",
      value: dashboard.by_status?.not_eligible ?? 0,
      color: "text-[var(--status-danger)] bg-[var(--status-danger-soft)] border-[color:var(--status-danger)]/20",
      icon: AlertTriangle,
      href: "/leads?qualification_status=not_eligible"
    }
  ];

  const recentLeads = dashboard.recent_leads || [];
  const scoreDistribution = pq?.score_distribution ?? [];
  const qualityInsights: string[] = pq?.insights ?? [];
  const drilldownLeads: any = drilldownData?.data?.columns || drilldownData?.data?.records
    ? drilldownData.data
    : Array.isArray(drilldownData?.data)
      ? drilldownData
      : drilldownData?.data?.data
        ? drilldownData.data
        : { data: [], records: [], current_page: 1, last_page: 1, total: 0 };

  function openDrilldown(next: NonNullable<DrilldownState>) {
    setDrilldown(next);
    setDrilldownSearch("");
    setDrilldownPage(1);
  }

  const renderFunnelCard = (
    funnelKey: "won" | "lost",
    title: string,
    steps: TrackingFunnelStep[]
  ) => {
    const hasData = steps.length > 0;
    const chartOptions: ApexCharts.ApexOptions = {
      chart: {
        type: "bar",
        height: 380,
        toolbar: { show: false },
        events: {
          dataPointSelection: (event: any, chartContext: any, config: any) => {
            const stepIndex = config.dataPointIndex;
            const step = steps[stepIndex];
            if (step) {
              const tooltip = `${step.label}: ${formatNumber(step.value, { decimals: 0 })} leads, ${formatNumber(step.percentage ?? 0, { decimals: 1 })}% conversion.`;
              openDrilldown({
                title: `${title} · ${step.label}`,
                description: tooltip,
                href: step.href,
              });
            }
          }
        }
      },
      plotOptions: {
        bar: {
          horizontal: true,
          barHeight: "55%",
          distributed: true,
          borderRadius: 4,
        }
      },
      colors: funnelKey === "won"
        ? [colors.brand, "oklch(0.67 0.13 276)", "oklch(0.72 0.16 281)", "oklch(0.78 0.13 281)", "oklch(0.84 0.08 281)"]
        : [colors.danger, "oklch(0.75 0.14 24)", "oklch(0.8 0.12 24)", "oklch(0.85 0.1 24)", "oklch(0.9 0.08 24)"],
      dataLabels: {
        enabled: false,
      },
      grid: {
        borderColor: "var(--border)",
        xaxis: { lines: { show: false } },
        yaxis: { lines: { show: false } }
      },
      xaxis: {
        categories: steps.map(s => s.label),
        labels: {
          show: true,
          style: {
            colors: colors.mutedForeground,
          }
        },
        axisBorder: { show: false },
        axisTicks: { show: false }
      },
      yaxis: {
        labels: {
          show: true,
          style: {
            colors: colors.mutedForeground,
            fontSize: "12px",
          }
        }
      },
      tooltip: {
        theme: "dark",
        custom: function ({ series, seriesIndex, dataPointIndex, w }) {
          const step = steps[dataPointIndex];
          if (!step) return '';
          const totalLeads = formatNumber(step.value, { decimals: 0 });
          const conversionPct = formatNumber(step.percentage ?? 0, { decimals: 1 });
          const estAmount = formatCurrency(step.estimated_amount ?? 0);
          const estPct = formatNumber(step.estimated_percentage ?? 0, { decimals: 1 });

          return `
            <div class="p-3 bg-[var(--card)] border border-[var(--border)] rounded-lg shadow-xl text-[var(--card-foreground)] font-sans min-w-[220px]">
              <div class="font-semibold text-sm mb-2 pb-1 border-b border-[var(--border)]">${step.label}</div>
              <div class="space-y-1 text-xs">
                <div class="flex justify-between gap-4">
                  <span class="text-[var(--muted-foreground)]">Total Leads:</span>
                  <span class="font-medium">${totalLeads}</span>
                </div>
                <div class="flex justify-between gap-4">
                  <span class="text-[var(--muted-foreground)]">Presentase Konversi:</span>
                  <span class="font-medium">${conversionPct}%</span>
                </div>
                <div class="flex justify-between gap-4">
                  <span class="text-[var(--muted-foreground)]">Amount Estimated:</span>
                  <span class="font-medium">${estAmount} (${estPct}%)</span>
                </div>
              </div>
            </div>
          `;
        }
      },
      legend: { show: false }
    };

    const series = [{
      name: "Leads",
      data: steps.map(s => Number(s.value) || 0)
    }];

    return (
      <Card className="h-full bg-background">
        <div className="flex items-center justify-between p-5 pb-3">
          <div>
            <h3 className="text-base font-semibold">{title}</h3>
            <p className="text-xs text-muted-foreground">Conversion starts from Belum Di Klasifikasi. Click any bar to drill down.</p>
          </div>
          <Badge variant={funnelKey === "won" ? "success" : "danger"}>
            {funnelKey === "won" ? "Won" : "Lost"}
          </Badge>
        </div>
        <div className="px-5 pb-5 pt-2">
          {hasData ? (
            <div className="w-full min-h-[380px]">
              <Chart type="bar" options={chartOptions} series={series} height={380} />
            </div>
          ) : (
            <p className="rounded-lg bg-muted/30 p-4 text-sm text-muted-foreground">No tracking funnel data yet.</p>
          )}
        </div>
      </Card>
    );
  };

  const renderSourceChannelList = (
    items: SourceChannelAggregate[],
    maxValue: number,
    options?: { showSource?: boolean }
  ) => (
    <div className="space-y-3">
      {items.length > 0 ? items.map((item, index) => {
        const value = Number(item.value) || 0;
        const pct = value <= 0 ? 0 : Math.max(4, Math.min(100, (value / maxValue) * 100));
        const tooltip = `${item.label}: ${formatNumber(value, { decimals: 0 })} leads. Click to open filtered data.`;

        return (
          <button
            type="button"
            key={`${item.source_type ?? "source"}-${item.channel_type_id ?? "all"}-${item.href}-${item.label}-${index}`}
            onClick={() => openDrilldown({
              title: options?.showSource ? `Lead Channel · ${item.label}` : `Lead Source · ${item.label}`,
              description: tooltip,
              href: item.href,
            })}
            className="group block w-full rounded-lg border border-transparent p-2 text-left transition-colors hover:border-border hover:bg-muted/30"
            aria-label={tooltip}
            title={tooltip}
          >
            <div className="mb-2 flex items-start justify-between gap-3">
              <div className="min-w-0">
                <p className="truncate text-sm font-medium">{item.label}</p>
                {options?.showSource ? (
                  <p className="truncate text-xs text-muted-foreground">{item.source_label ?? "Unassigned Source"}</p>
                ) : null}
              </div>
              <span className="shrink-0 text-sm font-bold tabular-nums">{formatNumber(value, { decimals: 0 })}</span>
            </div>
            <ProgressiveFluxLoader layout="feature"
              value={pct}
              showLabel={false}
              barClassName="h-2"
              gradient="var(--status-info)"
            />
          </button>
        );
      }) : (
        <p className="rounded-lg bg-muted/30 p-4 text-sm text-muted-foreground">No lead origin data yet.</p>
      )}
    </div>
  );

  return (
    <div className="space-y-4 p-4 sm:space-y-6 sm:p-6">
      <div className="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
        <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:gap-6">
          <div>
            <h1 className="text-3xl font-bold tracking-tight">Dashboard</h1>
            <p className="text-sm text-muted-foreground">Overview of your lead intelligence pipeline</p>
          </div>
          <Tabs
            value={activeTab}
            onValueChange={setActiveTab}
            items={[
              { key: "pipeline", label: "My Pipeline", icon: Activity },
              { key: "team", label: "Team Performance", icon: Users },
              { key: "confidentiality", label: "Confidentiality Matrix", icon: ShieldCheck },
            ]}
          />
        </div>

        <div className="flex flex-wrap items-center gap-3">
          <CountdownWidget />

          <div className="flex items-center rounded-lg border border-border bg-background/50 p-1 backdrop-blur-sm shadow-sm">
            {["week", "biweekly", "month", "quarter", "year", "all"].map((p) => (
              <button
                key={p}
                type="button"
                onClick={() => setPeriod(p)}
                className={`px-3 py-1.5 text-xs font-semibold rounded-md transition-all cursor-pointer capitalize ${period === p
                    ? "bg-[color:var(--brand)] text-white shadow-sm"
                    : "text-muted-foreground hover:text-foreground"
                  }`}
              >
                {p === "biweekly" ? "Biweekly" : p === "all" ? "All" : p}
              </button>
            ))}
          </div>
        </div>
      </div>

      {activeTab === "pipeline" ? (
        isLoading ? (
          <div className="flex h-96 flex-col items-center justify-center py-20 text-muted-foreground select-none">
            <AILoader text="Loading" />
          </div>
        ) : (
          <>
          <div className="grid grid-cols-1 gap-6 md:grid-cols-12">
            {/* Key Metrics — each opens an in-dashboard filtered drilldown */}
            <div className="md:col-span-8" data-tour="dashboard-kpis">
              <Card className="h-full flex flex-col justify-between">
                <CardHeader>
                  <div className="flex items-center justify-between">
                    <div>
                      <CardTitle>Key Metrics</CardTitle>
                      <CardDescription>Core lead indicators with historical trends.</CardDescription>
                    </div>
                    <Button variant="ghost" size="icon-sm" className="h-6 w-6" onClick={() => setHintModal({title: 'Key Metrics', description: 'Indikator utama jumlah dan kualitas leads.', attention: 'Perhatikan jika nilai In Pipeline tidak sebanding dengan Total Leads.', action: 'Klik metrik untuk melihat detail leads yang termasuk.'})}>
                      <HelpCircle className="h-4 w-4 text-muted-foreground" />
                    </Button>
                  </div>
                </CardHeader>
                <CardContent className="flex-1 flex flex-col justify-center">
                  <div className="grid gap-4 sm:grid-cols-2">
                    {stats.map((s) => (
                      <button
                        key={s.label}
                        type="button"
                        onClick={() => openDrilldown({
                          title: s.label,
                          description: `${s.label} leads filtered from the dashboard metric.`,
                          href: s.href,
                        })}
                        className="group relative flex flex-col justify-between overflow-hidden rounded-xl border border-border bg-background p-4 text-left transition-all hover:border-[var(--brand)]/40 shadow-sm"
                      >
                        <div className="flex w-full items-start justify-between">
                          <div>
                            <p className="text-xs font-medium uppercase tracking-wide text-muted-foreground">{s.label}</p>
                            <p className="mt-1 text-2xl font-bold">{typeof s.value === "number" ? formatNumber(s.value, { decimals: 0 }) : s.value}</p>
                          </div>
                          <div className="flex h-9 w-9 items-center justify-center rounded-lg border border-border bg-muted/40 text-muted-foreground transition-colors group-hover:text-[var(--brand)]">
                            <s.icon className="h-4 w-4" />
                          </div>
                        </div>

                        {/* Sparkline & Deltas */}
                        <div className="mt-4 flex w-full items-center justify-between gap-4">
                          <div className="text-xs font-semibold">
                            {s.change ? (
                              <span className={deltaToneClass(s.change, s.lowerIsBetter)}>
                                {s.change}
                              </span>
                            ) : (
                              <span className="text-muted-foreground">—</span>
                            )}
                          </div>
                          {s.trend && s.trend.length > 0 ? (
                            <div className="h-10 w-24">
                              <Chart
                                type="area"
                                options={{
                                  chart: {
                                    sparkline: { enabled: true },
                                    animations: { enabled: false }
                                  },
                                  stroke: { curve: "smooth", width: 1.5 },
                                  fill: {
                                    type: "gradient",
                                    gradient: {
                                      shadeIntensity: 1,
                                      opacityFrom: 0.35,
                                      opacityTo: 0.05
                                    }
                                  },
                                  colors: [deltaIsGood(s.change, s.lowerIsBetter) === false ? "#ef4444" : "#10b981"],
                                  tooltip: { enabled: false }
                                }}
                                series={[{ data: s.trend }]}
                                height={40}
                                width={96}
                              />
                            </div>
                          ) : null}
                        </div>
                      </button>
                    ))}
                  </div>
                </CardContent>
              </Card>
            </div>

            {/* Qualification Status */}
            <div className="md:col-span-4" data-tour="dashboard-qualification">
              <Card className="h-full">
                <CardHeader>
                  <div className="flex items-center justify-between">
                    <div>
                      <CardTitle>Qualification Status</CardTitle>
                      <CardDescription>Pipeline distribution by validation status.</CardDescription>
                    </div>
                    <Button variant="ghost" size="icon-sm" className="h-6 w-6" onClick={() => setHintModal({title: 'Qualification Status', description: 'Status kualifikasi BANTC pada leads.', attention: 'Perhatikan jumlah Pending yang belum diproses.', action: 'Klik pada status untuk mem-filter leads terkait.'})}>
                      <HelpCircle className="h-4 w-4 text-muted-foreground" />
                    </Button>
                  </div>
                </CardHeader>
                <CardContent>
                  <div className="flex flex-col gap-3">
                    {statusStats.map((status) => (
                      <button
                        key={status.label}
                        type="button"
                        onClick={() => openDrilldown({
                          title: `${status.label} Leads`,
                          description: `Leads with qualification status: ${status.label.toLowerCase()}.`,
                          href: status.href,
                        })}
                        className="group relative flex items-center justify-between rounded-xl border border-border bg-background p-3 text-left transition-all hover:border-[var(--brand)]/40 hover:bg-muted/10"
                      >
                        <div className="flex items-center gap-3">
                          <div className={`flex h-9 w-9 items-center justify-center rounded-lg border ${status.color}`}>
                            <status.icon className="h-4.5 w-4.5" />
                          </div>
                          <div>
                            <p className="text-sm font-medium text-foreground">{status.label}</p>
                            <p className="text-xs text-muted-foreground">Click to view leads</p>
                          </div>
                        </div>
                        <p className="text-xl font-bold">{formatNumber(status.value, { decimals: 0 })}</p>
                      </button>
                    ))}
                  </div>
                </CardContent>
              </Card>
            </div>

            <div className="md:col-span-6" data-tour="dashboard-funnel">
              {renderFunnelCard("won", "Leads → Closed Won", wonTrackingFunnel)}
            </div>

            <div className="md:col-span-6">
              <Card className="h-full">
                <CardHeader>
                  <div className="flex items-center justify-between">
                    <div>
                      <CardTitle>Win Rate vs Lost Rate</CardTitle>
                      <CardDescription>Outcome distribution by percentage.</CardDescription>
                    </div>
                    <Button variant="ghost" size="icon-sm" className="h-6 w-6" onClick={() => setHintModal({title: 'Win Rate vs Lost Rate', description: 'Perbandingan rasio jumlah leads yang berstatus Won versus Lost.', attention: 'Peningkatan drastis pada Lost Rate menandakan ada yang salah di proses sales atau lead quality.', action: 'Evaluasi sumber leads jika Lost Rate terus meningkat.'})}>
                      <HelpCircle className="h-4 w-4 text-muted-foreground" />
                    </Button>
                  </div>
                </CardHeader>
                <CardContent>
                  {renderFunnelCard("lost", "Leads → Closed Lost", lostTrackingFunnel)}
                </CardContent>
              </Card>
            </div>

            <div className="md:col-span-6">
              <Card className="h-full">
                <CardHeader>
                  <div className="flex items-center justify-between">
                    <div>
                      <CardTitle>Sales Volume</CardTitle>
                      <CardDescription>Closed Won value grouped by product. Click columns to drill down.</CardDescription>
                    </div>
                    <Button variant="ghost" size="icon-sm" className="h-6 w-6" onClick={() => setHintModal({title: 'Sales Volume', description: 'Total nilai penjualan (Closed Won) dikategorikan berdasarkan produk.', attention: 'Perhatikan produk dengan nilai terendah, mungkin perlu insentif marketing.', action: 'Klik pada bar chart untuk melihat daftar leads Closed Won per produk.'})}>
                      <HelpCircle className="h-4 w-4 text-muted-foreground" />
                    </Button>
                  </div>
                  <Badge variant="info">Won value</Badge>
                </CardHeader>
                <CardContent>
                  {salesVolumeRows.length > 0 ? (
                    <div className="w-full">
                      <HighchartsReact
                        highcharts={Highcharts}
                        options={{
                          chart: {
                            type: 'column',
                            backgroundColor: 'transparent',
                            height: 300,
                            style: {
                              fontFamily: 'var(--font-sans)'
                            }
                          },
                          title: { text: null },
                          credits: { enabled: false },
                          xAxis: {
                            categories: salesVolumeRows.map(row => row.label),
                            labels: {
                              style: { color: colors.mutedForeground }
                            },
                            lineColor: 'var(--border)',
                            tickColor: 'var(--border)'
                          },
                          yAxis: {
                            title: {
                              text: 'Value (Rp)',
                              style: { color: colors.mutedForeground }
                            },
                            labels: {
                              style: { color: colors.mutedForeground },
                              formatter: function (this: Highcharts.AxisLabelsFormatterContextObject) {
                                return formatNumber(Number(this.value) / 1e6, { decimals: 0 }) + 'M';
                              }
                            },
                            gridLineColor: 'var(--border)'
                          },
                          legend: { enabled: false },
                          plotOptions: {
                            column: {
                              borderRadius: 5,
                              color: colors.info,
                              cursor: 'pointer',
                              point: {
                                events: {
                                  click: function (this: Highcharts.Point) {
                                    const idx = this.index;
                                    const item = salesVolumeRows[idx];
                                    if (item) {
                                      openDrilldown({
                                        title: `Sales Volume · ${item.label}`,
                                        description: `Closed Won leads for ${item.label}.`,
                                        href: hrefWithParam(item.href, "outcome", "won"),
                                      });
                                    }
                                  }
                                }
                              }
                            }
                          },
                          tooltip: {
                            formatter: function (this: any) {
                              return `<b>${this.key}</b><br/>Value: ${formatCurrency(this.y ?? 0)}`;
                            }
                          },
                          series: [{
                            name: 'Sales Volume',
                            data: salesVolumeRows.map(row => Number(row.value) || 0)
                          }]
                        }}
                      />
                    </div>
                  ) : (
                    <p className="py-6 text-center text-sm text-muted-foreground">No Closed Won sales volume yet.</p>
                  )}
                </CardContent>
              </Card>
            </div>

            <div className="md:col-span-6">
              <Card className="h-full">
                <CardHeader>
                  <div className="flex items-center justify-between">
                    <div>
                      <CardTitle>Total Market</CardTitle>
                      <CardDescription>Lead count grouped by product. Click columns to drill down.</CardDescription>
                    </div>
                    <Button variant="ghost" size="icon-sm" className="h-6 w-6" onClick={() => setHintModal({title: 'Total Market', description: 'Persebaran jumlah leads berdasarkan produk (Total Market).', attention: 'Perhatikan ketimpangan jumlah leads antar produk.', action: 'Klik pada bar chart untuk melihat leads per produk.'})}>
                      <HelpCircle className="h-4 w-4 text-muted-foreground" />
                    </Button>
                  </div>
                  <Badge variant="neutral">Lead count</Badge>
                </CardHeader>
                <CardContent>
                  {totalMarket.length > 0 ? (
                    <div className="w-full">
                      <HighchartsReact
                        highcharts={Highcharts}
                        options={{
                          chart: {
                            type: 'column',
                            backgroundColor: 'transparent',
                            height: 300,
                            style: {
                              fontFamily: 'var(--font-sans)'
                            }
                          },
                          title: { text: null },
                          credits: { enabled: false },
                          xAxis: {
                            categories: totalMarket.map(row => row.label),
                            labels: {
                              style: { color: colors.mutedForeground }
                            },
                            lineColor: 'var(--border)',
                            tickColor: 'var(--border)'
                          },
                          yAxis: {
                            title: {
                              text: 'Lead Count',
                              style: { color: colors.mutedForeground }
                            },
                            labels: {
                              style: { color: colors.mutedForeground }
                            },
                            gridLineColor: 'var(--border)'
                          },
                          legend: { enabled: false },
                          plotOptions: {
                            column: {
                              borderRadius: 5,
                              color: colors.brand,
                              cursor: 'pointer',
                              point: {
                                events: {
                                  click: function (this: Highcharts.Point) {
                                    const idx = this.index;
                                    const item = totalMarket[idx];
                                    if (item) {
                                      openDrilldown({
                                        title: `Total Market · ${item.label}`,
                                        description: `Leads grouped under ${item.label} (${formatCurrency(item.estimated_volume ?? 0)} est. volume)`,
                                        href: item.href,
                                      });
                                    }
                                  }
                                }
                              }
                            }
                          },
                          tooltip: {
                            formatter: function (this: any) {
                              const idx = this.point.index;
                              const item = totalMarket[idx];
                              return `<b>${this.key}</b><br/>Leads: ${formatNumber(this.y ?? 0, { decimals: 0 })}<br/>Est. Volume: ${formatCurrency(item?.estimated_volume ?? 0)}`;
                            }
                          },
                          series: [{
                            name: 'Total Market',
                            data: totalMarket.map(row => Number(row.value) || 0)
                          }]
                        }}
                      />
                    </div>
                  ) : (
                    <p className="py-6 text-center text-sm text-muted-foreground">No product market aggregate yet.</p>
                  )}
                </CardContent>
              </Card>
            </div>

            <div className="md:col-span-12" data-tour="dashboard-source-channel">
              <Card className="h-full">
                <CardHeader>
                  <div className="flex items-center justify-between">
                    <div>
                      <CardTitle>Lead Sources & Channels</CardTitle>
                      <CardDescription>Total leads grouped by source and channel, with drilldown. Click pie slices to filter.</CardDescription>
                    </div>
                    <Button variant="ghost" size="icon-sm" className="h-6 w-6" onClick={() => setHintModal({title: 'Lead Sources & Channels', description: 'Analisis dari mana leads berasal.', attention: 'Perhatikan channel dengan conversion rate tertinggi.', action: 'Klik pie slices untuk melihat leads spesifik dari channel tersebut.'})}>
                      <HelpCircle className="h-4 w-4 text-muted-foreground" />
                    </Button>
                  </div>
                  <Badge variant="info">Lead origin</Badge>
                </CardHeader>
                <CardContent>
                  <div className="grid gap-6 lg:grid-cols-2">
                    <div>
                      <div className="mb-4 flex items-center justify-between gap-3">
                        <div>
                          <p className="text-sm font-semibold">Lead Sources</p>
                          <p className="text-xs text-muted-foreground">Origin taxonomy from lead source records.</p>
                        </div>
                        <BarChart3 className="h-4 w-4 text-[color:var(--status-info)]" />
                      </div>
                      {leadSources.length > 0 ? (
                        <div className="w-full">
                          <HighchartsReact
                            highcharts={Highcharts}
                            options={{
                              chart: {
                                type: 'pie',
                                backgroundColor: 'transparent',
                                height: 300,
                                style: {
                                  fontFamily: 'var(--font-sans)'
                                }
                              },
                              title: { text: null },
                              credits: { enabled: false },
                              plotOptions: {
                                pie: {
                                  innerSize: '60%',
                                  cursor: 'pointer',
                                  dataLabels: {
                                    enabled: true,
                                    format: '<b>{point.name}</b>: {point.y}',
                                    style: {
                                      color: colors.mutedForeground,
                                      textOutline: 'none',
                                      fontSize: '11px'
                                    }
                                  },
                                  point: {
                                    events: {
                                      click: function (this: Highcharts.Point) {
                                        const idx = this.index;
                                        const item = leadSources[idx];
                                        if (item) {
                                          openDrilldown({
                                            title: `Lead Source · ${item.label}`,
                                            description: `${item.label}: ${formatNumber(item.value, { decimals: 0 })} leads.`,
                                            href: item.href,
                                          });
                                        }
                                      }
                                    }
                                  }
                                }
                              },
                              series: [{
                                name: 'Lead Sources',
                                colorByPoint: true,
                                data: leadSources.map(item => ({
                                  name: item.label,
                                  y: Number(item.value) || 0
                                }))
                              }]
                            }}
                          />
                        </div>
                      ) : (
                        <p className="rounded-lg bg-muted/30 p-4 text-sm text-muted-foreground">No lead source data yet.</p>
                      )}
                    </div>
                    <div>
                      <div className="mb-4 flex items-center justify-between gap-3">
                        <div>
                          <p className="text-sm font-semibold">Lead Channels</p>
                          <p className="text-xs text-muted-foreground">Channel detail under each lead source.</p>
                        </div>
                        <Activity className="h-4 w-4 text-[color:var(--brand)]" />
                      </div>
                      {leadChannels.length > 0 ? (
                        <div className="w-full">
                          <HighchartsReact
                            highcharts={Highcharts}
                            options={{
                              chart: {
                                type: 'pie',
                                backgroundColor: 'transparent',
                                height: 300,
                                style: {
                                  fontFamily: 'var(--font-sans)'
                                }
                              },
                              title: { text: null },
                              credits: { enabled: false },
                              plotOptions: {
                                pie: {
                                  innerSize: '60%',
                                  cursor: 'pointer',
                                  dataLabels: {
                                    enabled: true,
                                    format: '<b>{point.name}</b>: {point.y}',
                                    style: {
                                      color: colors.mutedForeground,
                                      textOutline: 'none',
                                      fontSize: '11px'
                                    }
                                  },
                                  point: {
                                    events: {
                                      click: function (this: Highcharts.Point) {
                                        const idx = this.index;
                                        const item = leadChannels[idx];
                                        if (item) {
                                          openDrilldown({
                                            title: `Lead Channel · ${item.label}`,
                                            description: `${item.label}: ${formatNumber(item.value, { decimals: 0 })} leads (Source: ${item.source_label ?? "Unassigned"}).`,
                                            href: item.href,
                                          });
                                        }
                                      }
                                    }
                                  }
                                }
                              },
                              series: [{
                                name: 'Lead Channels',
                                colorByPoint: true,
                                data: leadChannels.map(item => ({
                                  name: item.label,
                                  y: Number(item.value) || 0
                                }))
                              }]
                            }}
                          />
                        </div>
                      ) : (
                        <p className="rounded-lg bg-muted/30 p-4 text-sm text-muted-foreground">No lead channel data yet.</p>
                      )}
                    </div>
                  </div>
                </CardContent>
              </Card>
            </div>

            <div className="md:col-span-12">
              <Card className="h-full">
                <CardHeader>
                  <div className="flex items-center justify-between">
                    <div>
                      <CardTitle>Pipeline Health</CardTitle>
                      <CardDescription>Health indicators based on recent interactions.</CardDescription>
                    </div>
                    <Button variant="ghost" size="icon-sm" className="h-6 w-6" onClick={() => setHintModal({title: 'Pipeline Health', description: 'Indikator kesehatan leads (Healthy, Warning, Critical) berdasarkan status dan interaksi.', attention: 'Leads berstatus Critical berisiko hilang, perhatikan dan segera lakukan intervensi.', action: 'Pilih kategori kesehatan untuk melihat daftar leads.'})}>
                      <HelpCircle className="h-4 w-4 text-muted-foreground" />
                    </Button>
                  </div>
                  {pq ? <PipelineHealthBadge health={pq.pipeline_health} /> : null}
                </CardHeader>
                <CardContent>
                  {pq ? (
                    <div className="grid gap-4 lg:grid-cols-3">
                      <div className="rounded-xl border border-border bg-background p-5 flex flex-col justify-between">
                        <div>
                          <div className="flex items-center gap-2 mb-2">
                            <TrendingUp className="h-4 w-4 text-[var(--status-success)]" />
                            <p className="text-sm font-semibold">Average Score</p>
                          </div>
                          <p className="text-xs text-muted-foreground mb-4">
                            Average lead quality across the current database.
                          </p>
                        </div>
                        <div className="flex items-center justify-center py-2">
                          <Chart
                            type="radialBar"
                            options={{
                              chart: {
                                type: "radialBar",
                                height: 320,
                                sparkline: { enabled: true }
                              },
                              plotOptions: {
                                radialBar: {
                                  startAngle: -90,
                                  endAngle: 90,
                                  hollow: { size: "65%" },
                                  track: {
                                    background: 'var(--muted)',
                                    strokeWidth: '97%',
                                  },
                                  dataLabels: {
                                    name: {
                                      show: true,
                                      fontSize: "14px",
                                      color: colors.mutedForeground,
                                      offsetY: 45
                                    },
                                    value: {
                                      offsetY: -10,
                                      fontSize: "36px",
                                      fontWeight: "bold",
                                      color: getCSSVar("--foreground", "#000")
                                    }
                                  }
                                }
                              },
                              colors: [
                                pq.average_score >= 80 ? colors.success : pq.average_score >= 60 ? colors.warning : colors.danger
                              ],
                              labels: ["Avg Score"]
                            }}
                            series={[pq.average_score ?? 0]}
                            height={320}
                          />
                        </div>
                      </div>

                      <div className="rounded-xl border border-border bg-background p-5">
                        <div className="flex items-center gap-2 mb-2">
                          <BarChart3 className="h-4 w-4 text-[var(--status-info)]" />
                          <p className="text-sm font-semibold">Score Distribution</p>
                        </div>
                        <div className="w-full flex items-center justify-center">
                          <HighchartsReact
                            highcharts={Highcharts}
                            options={{
                              chart: {
                                type: 'pie',
                                backgroundColor: 'transparent',
                                height: 320,
                                style: {
                                  fontFamily: 'var(--font-sans)'
                                }
                              },
                              title: { text: null },
                              credits: { enabled: false },
                              plotOptions: {
                                pie: {
                                  innerSize: '60%',
                                  cursor: 'pointer',
                                  dataLabels: {
                                    enabled: true,
                                    format: '<b>{point.name}</b><br>{point.percentage:.0f}%',
                                    style: {
                                      color: colors.mutedForeground,
                                      textOutline: 'none',
                                      fontSize: '12px'
                                    }
                                  }
                                }
                              },
                              series: [{
                                name: 'Distribution',
                                data: scoreDistribution.map((item: any) => {
                                  let color = colors.info;
                                  if (item.band === "hot") color = colors.success;
                                  if (item.band === "warm") color = colors.warning;
                                  return {
                                    name: item.band.toUpperCase(),
                                    y: Number(item.count) || 0,
                                    color: color
                                  };
                                })
                              }]
                            }}
                          />
                        </div>
                      </div>

                      <div className="rounded-xl border border-border bg-background p-5">
                        <div className="flex items-center gap-2 mb-4">
                          <Sparkles className="h-4 w-4 text-[var(--brand)]" />
                          <p className="text-sm font-semibold">Quality Insights</p>
                        </div>
                        {qualityInsights.length > 0 ? (
                          <div className="space-y-3">
                            {qualityInsights.map((insight) => (
                              <div key={insight} className="rounded-lg bg-muted/30 p-3 text-sm text-muted-foreground">
                                {insight}
                              </div>
                            ))}
                          </div>
                        ) : (
                          <p className="text-sm text-muted-foreground">Insights will appear as lead quality data accumulates.</p>
                        )}
                      </div>
                    </div>
                  ) : (
                    <p className="rounded-lg bg-muted/30 p-4 text-sm text-muted-foreground">Pipeline quality data is still loading.</p>
                  )}
                </CardContent>
              </Card>
            </div>

            <div className={isMapFullWidth ? "md:col-span-12" : "md:col-span-8"} data-tour="dashboard-map">
              <Card className="flex h-full flex-col shadow-sm">
                <CardHeader className="pb-3">
                  <div className="flex flex-wrap items-center justify-between gap-3">
                    <div>
                      <div className="flex items-center gap-2">
                        <Compass className="h-5 w-5 text-brand" />
                        <CardTitle className="text-lg font-bold">Lead Geography (Peta Teritori Nasional)</CardTitle>
                      </div>
                      <CardDescription className="mt-1">
                        Menampilkan seluruh wilayah Indonesia. Titik POI lead tampil saat di-zoom; ringkasan per provinsi dapat diklik untuk eksplorasi langsung.
                      </CardDescription>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                      <Button
                        variant="outline"
                        size="sm"
                        onClick={handleResetToNational}
                        className="h-8 text-xs gap-1.5 cursor-pointer bg-background hover:bg-muted font-medium"
                        title="Tampilkan peta seluruh negara Indonesia (Zoom Out 5)"
                      >
                        <RotateCcw className="h-3.5 w-3.5 text-muted-foreground" />
                        <span>Reset Nasional</span>
                      </Button>
                      <Badge variant="info" className="h-7 text-xs px-2.5 font-semibold">
                        {formatNumber(mapPoints.length, { decimals: 0 })} Mapped Leads
                      </Badge>
                      <Button
                        variant="outline"
                        size="sm"
                        onClick={() => setIsMapFullWidth(!isMapFullWidth)}
                        className="h-8 text-xs gap-1.5 cursor-pointer"
                        title={isMapFullWidth ? "Tampilan Sebelahan (8 Kolom)" : "Perbesar ke Layar Penuh (12 Kolom)"}
                      >
                        {isMapFullWidth ? (
                          <>
                            <Minimize2 className="h-3.5 w-3.5" />
                            <span>8 Kolom</span>
                          </>
                        ) : (
                          <>
                            <Maximize2 className="h-3.5 w-3.5" />
                            <span>12 Kolom</span>
                          </>
                        )}
                      </Button>
                      <Link href="/map">
                        <Button variant="ghost" size="sm" className="h-8 text-xs gap-1.5 text-muted-foreground hover:text-foreground cursor-pointer">
                          <ExternalLink className="h-3.5 w-3.5" />
                          <span className="hidden sm:inline">Peta Teritori</span>
                        </Button>
                      </Link>
                    </div>
                  </div>

                  {/* Province Interactive Summary Bar */}
                  <div className="mt-4 pt-3 border-t border-border">
                    <div className="flex items-center justify-between mb-2">
                      <span className="text-xs font-semibold text-foreground flex items-center gap-1.5">
                        <Building2 className="h-3.5 w-3.5 text-brand" />
                        Ringkasan Lead per Provinsi (Klik untuk Zoom Wilayah):
                      </span>
                      <span className="text-[11px] text-muted-foreground">
                        {provinceSummaries.length} Provinsi Terdeteksi
                      </span>
                    </div>

                    <div className="flex items-center gap-2 overflow-x-auto pb-1.5 pt-0.5 scrollbar-thin">
                      <button
                        type="button"
                        onClick={handleResetToNational}
                        className={cn(
                          "shrink-0 inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold border transition-all cursor-pointer",
                          !selectedProvinceId && currentZoom < 8
                            ? "bg-brand text-white border-brand shadow-xs"
                            : "bg-muted/60 text-muted-foreground border-border hover:bg-muted hover:text-foreground"
                        )}
                      >
                        <span>🇮🇩 Seluruh Indonesia</span>
                        <span className="ml-1 px-1.5 py-0.2 rounded-full text-[10px] bg-black/20 text-white font-bold">
                          {mapPoints.length}
                        </span>
                      </button>

                      {provinceSummaries.map((prov) => {
                        const isActive = selectedProvinceId === prov.id;
                        return (
                          <button
                            key={prov.id}
                            type="button"
                            onClick={() => handleSelectProvince(prov)}
                            className={cn(
                              "shrink-0 inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg text-xs font-medium border transition-all cursor-pointer",
                              isActive
                                ? "bg-brand text-white border-brand shadow-xs font-semibold"
                                : "bg-card text-foreground border-border hover:border-brand/40 hover:bg-muted/40"
                            )}
                          >
                            <MapPin className={cn("h-3 w-3", isActive ? "text-white" : "text-brand")} />
                            <span>{prov.name}</span>
                            <span
                              className={cn(
                                "px-1.5 py-0.2 rounded-full text-[10px] font-bold",
                                isActive ? "bg-white/20 text-white" : "bg-muted text-muted-foreground"
                              )}
                            >
                              {prov.count}
                            </span>
                          </button>
                        );
                      })}
                    </div>

                    {/* Zoom Status Hint Banner */}
                    <div className="mt-2.5 flex items-center justify-between text-xs px-3 py-1.5 rounded-lg bg-muted/40 border border-border">
                      <div className="flex items-center gap-2">
                        {currentZoom < 8 ? (
                          <>
                            <span className="h-2 w-2 rounded-full bg-amber-500 animate-pulse" />
                            <span className="text-muted-foreground">
                              <strong>Mode Teritori Nasional (Zoom level: {currentZoom})</strong> — POI individual disembunyikan. Klik nama provinsi di atas atau pin cluster untuk zoom in.
                            </span>
                          </>
                        ) : (
                          <>
                            <span className="h-2 w-2 rounded-full bg-emerald-500 animate-pulse" />
                            <span className="text-foreground font-medium">
                              <strong>Mode Detail Wilayah (Zoom level: {currentZoom})</strong> — Titik POI lead individual aktif dengan warna funnel stage. Klik marker untuk info lead.
                            </span>
                          </>
                        )}
                      </div>
                      {currentZoom >= 8 && (
                        <button
                          type="button"
                          onClick={handleResetToNational}
                          className="text-[11px] text-brand hover:underline font-semibold cursor-pointer shrink-0 ml-2"
                        >
                          ← Kembali ke Nasional
                        </button>
                      )}
                    </div>
                  </div>
                </CardHeader>

                <CardContent className="min-h-0 flex-1 pt-0">
                  <div className="h-[580px] lg:h-[640px] w-full overflow-hidden rounded-xl border border-border bg-[color:var(--surface-subtle)] shadow-xs">
                    {mapsEnabled && mapsApiKey ? (
                      <APIProvider apiKey={mapsApiKey}>
                        <Map
                          key={mapColorScheme}
                          mapId={process.env.NEXT_PUBLIC_GOOGLE_MAPS_MAP_ID ?? "DEMO_MAP_ID"}
                          colorScheme={mapColorScheme}
                          styles={mapStyles}
                          defaultCenter={DEFAULT_CENTER}
                          defaultZoom={DEFAULT_ZOOM}
                          gestureHandling="greedy"
                          disableDefaultUI={false}
                        >
                          <MapCameraHandler
                            targetCenter={cameraTarget?.center ?? null}
                            targetZoom={cameraTarget?.zoom ?? null}
                            onZoomChange={(z) => setCurrentZoom(z)}
                          />
                          <MapMarkersAndInfo
                            mapPoints={mapPoints}
                            selectedMapPoint={selectedMapPoint}
                            setSelectedMapPoint={setSelectedMapPoint}
                            currentZoom={currentZoom}
                            provinceSummaries={provinceSummaries}
                            onSelectProvince={handleSelectProvince}
                          />
                        </Map>
                      </APIProvider>
                    ) : (
                      <div className="flex h-full items-center justify-center text-sm text-muted-foreground">
                        Maps are unavailable. Configure the public Google Maps browser key to enable this block.
                      </div>
                    )}
                  </div>
                </CardContent>
              </Card>
            </div>

            <div className={isMapFullWidth ? "md:col-span-12" : "md:col-span-4"}>
              {salesAchievement.tier_level === "PRESALES" ? (
                <Card className="h-full">
                  <CardHeader>
                    <div className="flex items-center gap-2">
                      <Zap className="h-4 w-4 text-[var(--brand)]" />
                      <div>
                        <CardTitle>Technical Trust Validation</CardTitle>
                        <CardDescription>Presales Solution Architect KPIs</CardDescription>
                      </div>
                    </div>
                  </CardHeader>
                  <CardContent>
                    <div className="space-y-4 flex flex-col justify-between h-full">
                      {/* 2x2 KPI Grid */}
                      <div className="grid grid-cols-2 gap-3">
                        <div className="rounded-lg bg-muted/40 p-3">
                          <p className="text-[10px] uppercase tracking-wider text-muted-foreground font-semibold">Technical Win Rate</p>
                          <p className="text-lg font-bold text-[color:var(--brand)]">{salesAchievement.technical_win_rate}%</p>
                        </div>
                        <div className="rounded-lg bg-muted/40 p-3">
                          <p className="text-[10px] uppercase tracking-wider text-muted-foreground font-semibold">POC Success Rate</p>
                          <p className="text-lg font-bold">{salesAchievement.poc_success_rate}%</p>
                        </div>
                        <div className="rounded-lg bg-muted/40 p-3">
                          <p className="text-[10px] uppercase tracking-wider text-muted-foreground font-semibold">Integration Fit</p>
                          <p className="text-lg font-bold">{salesAchievement.integration_fit_score}%</p>
                        </div>
                        <div className="rounded-lg bg-muted/40 p-3">
                          <p className="text-[10px] uppercase tracking-wider text-muted-foreground font-semibold">SLA Response</p>
                          <p className="text-lg font-bold">{salesAchievement.sla_response_time} hrs</p>
                        </div>
                      </div>

                      {/* Quota Progress */}
                      <div>
                        <div className="flex items-end justify-between gap-3">
                          <div>
                            <p className="text-xs uppercase text-muted-foreground">Opportunities Assigned</p>
                            <p className="text-xl font-bold">{formatNumber(salesAchievement.realized_revenue, { decimals: 0 })} Leads</p>
                          </div>
                          <p className="text-sm font-semibold text-[color:var(--brand)]">
                            {Number(salesAchievement.target_revenue ?? 0) > 0
                              ? `${formatNumber(salesAchievement.achievement_percentage ?? 0, { decimals: 1 })}%`
                              : "No target"}
                          </p>
                        </div>
                        <ProgressiveFluxLoader layout="feature"
                          value={Number(salesAchievement.target_revenue ?? 0) > 0 ? Math.min(100, Number(salesAchievement.achievement_percentage ?? 0)) : 0}
                          showLabel={false}
                          barClassName="h-2 mt-2"
                          gradient="var(--brand)"
                        />
                      </div>

                      <div className="rounded-lg bg-muted/40 p-3 flex justify-between items-center text-xs">
                        <span className="text-muted-foreground">Target Opportunities:</span>
                        <span className="font-semibold">{formatNumber(salesAchievement.target_revenue, { decimals: 0 })}</span>
                      </div>

                      {/* Opportunity Sourcing Trend */}
                      <div className="pt-2">
                        {(salesAchievement.trend ?? []).length > 0 ? (
                          <div>
                            <p className="text-xs font-medium text-muted-foreground mb-2">Assignment Intake Trend</p>
                            <Chart
                              type="area"
                              options={{
                                chart: {
                                  type: "area",
                                  height: 120,
                                  toolbar: { show: false },
                                  zoom: { enabled: false },
                                  animations: { enabled: false }
                                },
                                colors: [colors.brand],
                                fill: {
                                  type: "gradient",
                                  gradient: {
                                    shadeIntensity: 1,
                                    opacityFrom: 0.45,
                                    opacityTo: 0.05,
                                    stops: [0, 100]
                                  }
                                },
                                stroke: {
                                  curve: "smooth",
                                  width: 3
                                },
                                dataLabels: { enabled: false },
                                grid: {
                                  borderColor: "var(--border)",
                                  xaxis: { lines: { show: false } },
                                  yaxis: { lines: { show: true } }
                                },
                                xaxis: {
                                  categories: (salesAchievement.trend ?? []).slice(-6).map((item: any) => item.date),
                                  labels: {
                                    style: { colors: colors.mutedForeground, fontSize: '10px' }
                                  },
                                  axisBorder: { show: false },
                                  axisTicks: { show: false }
                                },
                                yaxis: {
                                  labels: {
                                    style: { colors: colors.mutedForeground, fontSize: '10px' },
                                    formatter: (val) => formatNumber(val, { decimals: 0 })
                                  }
                                },
                                tooltip: {
                                  theme: "dark",
                                  y: {
                                    formatter: (val) => formatNumber(val, { decimals: 0 }) + ' leads'
                                  }
                                }
                              }}
                              series={[{
                                name: "Opportunities",
                                data: (salesAchievement.trend ?? []).slice(-6).map((item: any) => Number(item.total) || 0)
                              }]}
                              height={120}
                            />
                          </div>
                        ) : (
                          <p className="rounded-lg bg-muted/30 p-3 text-sm text-muted-foreground">Assignment trend will appear here.</p>
                        )}
                      </div>
                    </div>
                  </CardContent>
                </Card>
              ) : (
                <Card className="h-full">
                  <CardHeader>
                    <div className="flex items-center gap-2">
                      <Target className="h-4 w-4 text-[color:var(--brand)]" />
                      <div>
                        <CardTitle>
                          {salesAchievement.target_type === "pipeline_value" ? "Pipeline Sourcing" : "Achievement Sales"}
                        </CardTitle>
                        <CardDescription className="capitalize">{salesAchievement.period ?? "monthly"} target</CardDescription>
                      </div>
                    </div>
                  </CardHeader>
                  <CardContent>
                    <div className="space-y-4 flex flex-col justify-between h-full">
                      <div>
                        <div className="flex items-end justify-between gap-3">
                          <div>
                            <p className="text-xs uppercase text-muted-foreground">
                              {salesAchievement.target_type === "pipeline_value" ? "Pipeline Sourced" : "Realisasi Revenue"}
                            </p>
                            <p className="text-2xl font-bold">{formatCurrency(salesAchievement.realized_revenue)}</p>
                          </div>
                          <p className="text-sm font-semibold text-[color:var(--brand)]">
                            {Number(salesAchievement.target_revenue ?? 0) > 0
                              ? `${formatNumber(salesAchievement.achievement_percentage ?? 0, { decimals: 1 })}%`
                              : "No target"}
                          </p>
                        </div>
                        <ProgressiveFluxLoader layout="feature"
                          value={Number(salesAchievement.target_revenue ?? 0) > 0 ? Math.min(100, Number(salesAchievement.achievement_percentage ?? 0)) : 0}
                          showLabel={false}
                          barClassName="h-2 mt-2"
                          gradient="var(--brand)"
                        />
                      </div>
                      <div className="grid grid-cols-2 gap-3">
                        <div className="rounded-lg bg-muted/40 p-3">
                          <p className="text-xs text-muted-foreground">
                            {salesAchievement.target_type === "pipeline_value" ? "Target Pipeline" : "Target Revenue"}
                          </p>
                          <p className="font-semibold text-xs sm:text-sm truncate">{formatCurrency(salesAchievement.target_revenue)}</p>
                        </div>
                        <button
                          type="button"
                          onClick={() => {
                            const params = new URLSearchParams();
                            if (salesAchievement.target_type === "pipeline_value") {
                              // SDR sourced leads list
                              params.set("created_by", String(dashboard.user?.id || ""));
                            } else {
                              params.set("outcome", "won");
                            }
                            if (salesAchievement.period_start) params.set("closed_from", salesAchievement.period_start);
                            if (salesAchievement.period_end) params.set("closed_to", salesAchievement.period_end);
                            openDrilldown({
                              title: salesAchievement.target_type === "pipeline_value" ? "SDR Sourced Leads" : "Achievement Sales · Closed Won",
                              description: salesAchievement.target_type === "pipeline_value" ? "Leads generated in the active target period." : "Closed Won leads inside the active target period.",
                              href: `/leads?${params.toString()}`,
                            });
                          }}
                          className="rounded-lg bg-muted/40 p-3 text-left transition-colors hover:bg-muted/70 cursor-pointer"
                        >
                          <p className="text-xs text-muted-foreground">
                            {salesAchievement.target_type === "pipeline_value" ? "Sourced Leads" : "Closed Won"}
                          </p>
                          <p className="font-semibold text-xs sm:text-sm">{formatNumber(salesAchievement.closed_won_count ?? 0, { decimals: 0 })} leads</p>
                        </button>
                      </div>
                      <div className="pt-2">
                        {(salesAchievement.trend ?? []).length > 0 ? (
                          <div>
                            <p className="text-xs font-medium text-muted-foreground mb-2">
                              {salesAchievement.target_type === "pipeline_value" ? "Pipeline Sourced Trend" : "Revenue Realization Trend"}
                            </p>
                            <Chart
                              type="area"
                              options={{
                                chart: {
                                  type: "area",
                                  height: 160,
                                  toolbar: { show: false },
                                  zoom: { enabled: false },
                                  animations: { enabled: false }
                                },
                                colors: [colors.brand],
                                fill: {
                                  type: "gradient",
                                  gradient: {
                                    shadeIntensity: 1,
                                    opacityFrom: 0.45,
                                    opacityTo: 0.05,
                                    stops: [0, 100]
                                  }
                                },
                                stroke: {
                                  curve: "smooth",
                                  width: 3
                                },
                                dataLabels: { enabled: false },
                                grid: {
                                  borderColor: "var(--border)",
                                  xaxis: { lines: { show: false } },
                                  yaxis: { lines: { show: true } }
                                },
                                xaxis: {
                                  categories: (salesAchievement.trend ?? []).slice(-6).map((item: any) => item.date),
                                  labels: {
                                    style: { colors: colors.mutedForeground, fontSize: '10px' }
                                  },
                                  axisBorder: { show: false },
                                  axisTicks: { show: false }
                                },
                                yaxis: {
                                  labels: {
                                    style: { colors: colors.mutedForeground, fontSize: '10px' },
                                    formatter: (val) => formatNumber(val / 1e6, { decimals: 0 }) + 'M'
                                  }
                                },
                                tooltip: {
                                  theme: "dark",
                                  y: {
                                    formatter: (val) => formatCurrency(val)
                                  }
                                }
                              }}
                              series={[{
                                name: "Revenue",
                                data: (salesAchievement.trend ?? []).slice(-6).map((item: any) => Number(item.total) || 0)
                              }]}
                              height={160}
                            />
                          </div>
                        ) : (
                          <p className="rounded-lg bg-muted/30 p-3 text-sm text-muted-foreground">Closed Won realization will appear here.</p>
                        )}
                      </div>
                    </div>
                  </CardContent>
                </Card>
              )}
            </div>

            {/* Quota Cascading & Team Breakdown for Manager/VP */}
            {(salesAchievement.tier_level === "VP" || salesAchievement.tier_level === "MANAGER") && (salesAchievement.team_breakdown ?? []).length > 0 ? (
              <div className="md:col-span-12">
                <Card className="h-full">
                  <CardHeader className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                      <CardTitle>Sales Quota Cascading & Target Accumulation</CardTitle>
                      <CardDescription>
                        Bottom-up target accumulation with a {salesAchievement.buffer_rate}% buffer protection.
                      </CardDescription>
                    </div>
                    <Badge variant="success">
                      Net Target Secured: {formatCurrency(salesAchievement.net_target)}
                    </Badge>
                  </CardHeader>
                  <CardContent className="space-y-6">
                    {/* Summary Cards */}
                    <div className="grid gap-4 sm:grid-cols-4">
                      <div className="rounded-xl border border-border bg-background p-4">
                        <p className="text-xs font-medium uppercase tracking-wide text-muted-foreground">Total Team Quota (Gross)</p>
                        <p className="mt-1 text-xl font-bold">{formatCurrency(salesAchievement.gross_target)}</p>
                      </div>
                      <div className="rounded-xl border border-border bg-background p-4">
                        <p className="text-xs font-medium uppercase tracking-wide text-muted-foreground">Expected Buffer Rate</p>
                        <p className="mt-1 text-xl font-bold">{salesAchievement.buffer_rate}%</p>
                      </div>
                      <div className="rounded-xl border border-border bg-background p-4">
                        <p className="text-xs font-medium uppercase tracking-wide text-muted-foreground">Company Target (Net)</p>
                        <p className="mt-1 text-xl font-bold">{formatCurrency(salesAchievement.net_target)}</p>
                      </div>
                      <div className="rounded-xl border border-border bg-background p-4">
                        <p className="text-xs font-medium uppercase tracking-wide text-muted-foreground">Total Realized Revenue</p>
                        <p className="mt-1 text-xl font-bold">{formatCurrency(salesAchievement.realized_revenue)}</p>
                      </div>
                    </div>

                    {/* Team Breakdown Table */}
                    <div className="rounded-lg border border-border overflow-hidden bg-background">
                      <TableShell>
                        <Table>
                          <TableHead>
                            <TableRow className="hover:bg-transparent">
                              <TableHeaderCell>Rep Name</TableHeaderCell>
                              <TableHeaderCell>Tier Level</TableHeaderCell>
                              <TableHeaderCell>Target Type</TableHeaderCell>
                              <TableHeaderCell>Quota Target</TableHeaderCell>
                              <TableHeaderCell>Realized Achievement</TableHeaderCell>
                              <TableHeaderCell className="text-right">Progress</TableHeaderCell>
                            </TableRow>
                          </TableHead>
                          <TableBody>
                            {salesAchievement.team_breakdown.map((rep: any) => {
                              const isSdr = rep.tier_level === "SDR";
                              const isPresales = rep.tier_level === "PRESALES";
                              const barColor = isSdr
                                ? "bg-[var(--status-info)]"
                                : isPresales
                                  ? "bg-[var(--status-success)]"
                                  : "bg-[color:var(--brand)]";
                              return (
                                <TableRow key={rep.id} className="hover:bg-muted/30">
                                  <TableCell>
                                    <div className="font-semibold text-sm">{rep.name}</div>
                                    <div className="text-xs text-muted-foreground">{rep.email}</div>
                                  </TableCell>
                                  <TableCell>
                                    <Badge className="capitalize" variant={
                                      rep.tier_level === "VP" ? "danger"
                                        : rep.tier_level === "MANAGER" ? "warning"
                                          : rep.tier_level === "SR_AE" ? "info"
                                            : rep.tier_level === "JR_AE" ? "success"
                                              : rep.tier_level === "PRESALES" ? "brand"
                                                : "neutral"
                                    }>
                                      {rep.tier_level.replace("_", " ")}
                                    </Badge>
                                  </TableCell>
                                  <TableCell className="text-xs font-medium uppercase">
                                    {rep.target_type === "pipeline_value" ? (
                                      <span className="text-[var(--status-info)] font-semibold">Pipeline Sourced</span>
                                    ) : rep.target_type === "opportunities" ? (
                                      <span className="text-[var(--status-warning)] font-semibold">Opportunities Assigned</span>
                                    ) : (
                                      <span className="text-[var(--status-success)] font-semibold">Closed-Won</span>
                                    )}
                                  </TableCell>
                                  <TableCell className="font-mono text-sm">
                                    {rep.target_type === "opportunities"
                                      ? `${formatNumber(rep.target_revenue, { decimals: 0 })} Leads`
                                      : formatCurrency(rep.target_revenue)}
                                  </TableCell>
                                  <TableCell className="font-mono text-sm">
                                    {rep.target_type === "opportunities"
                                      ? `${formatNumber(rep.realized_revenue, { decimals: 0 })} Leads`
                                      : formatCurrency(rep.realized_revenue)}
                                  </TableCell>
                                  <TableCell className="text-right min-w-[150px]">
                                    <button
                                      type="button"
                                      onClick={() => {
                                        const params = new URLSearchParams();
                                        if (isSdr) {
                                          params.set("created_by", rep.id);
                                        } else if (isPresales) {
                                          params.set("owner_id", rep.id);
                                        } else {
                                          params.set("outcome", "won");
                                          params.set("owner_id", rep.id);
                                        }
                                        if (salesAchievement.period_start) params.set("closed_from", salesAchievement.period_start);
                                        if (salesAchievement.period_end) params.set("closed_to", salesAchievement.period_end);

                                        openDrilldown({
                                          title: `${rep.name} · ${isSdr
                                              ? "Sourced Leads"
                                              : isPresales
                                                ? "Assigned Opportunities"
                                                : "Closed Won Leads"
                                            }`,
                                          description: `Leads contributed by ${rep.name} in the selected period.`,
                                          href: `/leads?${params.toString()}`,
                                        });
                                      }}
                                      className="block w-full text-left cursor-pointer group"
                                    >
                                      <div className="flex items-center justify-between text-xs font-bold mb-1">
                                        <span className="group-hover:text-[var(--brand)] transition-colors">
                                          {formatNumber(rep.achievement_percentage, { decimals: 1 })}%
                                        </span>
                                        <span className="text-muted-foreground group-hover:underline text-[10px]">Detail →</span>
                                      </div>
                                      <ProgressiveFluxLoader layout="feature"
                                        value={Math.min(100, rep.achievement_percentage)}
                                        showLabel={false}
                                        barClassName="h-1.5"
                                        gradient={`var(${barColor.replace('bg-[color:', '').replace(']', '')})`}
                                      />
                                    </button>
                                  </TableCell>
                                </TableRow>
                              );
                            })}
                          </TableBody>
                        </Table>
                      </TableShell>
                    </div>
                  </CardContent>
                </Card>
              </div>
            ) : null}

            <div className="md:col-span-12">
              <Card className="h-full">
                <CardHeader>
                  <div>
                    <CardTitle>Recent Leads</CardTitle>
                    <CardDescription>Latest leads in your accessible workspace.</CardDescription>
                  </div>
                  <Link href="/leads" className="text-xs text-[var(--brand)] hover:text-[var(--brand-light)]">View all →</Link>
                </CardHeader>
                <CardContent>
                  <div className="space-y-2">
                    {recentLeads.length > 0 ? recentLeads.map((lead: any) => (
                      <Link href={`/leads/${lead.id}`} key={lead.id} className="flex items-center justify-between rounded-lg border border-border/50 px-3 py-2.5 transition-colors hover:bg-accent/30">
                        <div className="min-w-0">
                          <p className="truncate text-sm font-medium">{lead.company_name}</p>
                          <p className="text-sm text-muted-foreground">{lead.created_at ? new Date(lead.created_at).toLocaleDateString() : ""}</p>
                        </div>
                        <div className="flex items-center gap-2">
                          <span className={`inline-flex items-center rounded-full px-2 py-0.5 text-xs font-semibold uppercase ${lead.qualification_status === "eligible" ? "bg-[color-mix(in_oklch,var(--status-success)_10%,transparent)] text-[var(--status-success)]"
                              : lead.qualification_status === "potential" ? "bg-[color-mix(in_oklch,var(--status-warning)_10%,transparent)] text-[var(--status-warning)]"
                                : "bg-[color-mix(in_oklch,var(--status-danger)_10%,transparent)] text-[var(--status-danger)]"
                            }`}>
                            {(lead.qualification_status || "pending").replace("_", " ")}
                          </span>
                          <span className="text-sm font-bold tabular-nums">{lead.lead_score ?? "—"}</span>
                        </div>
                      </Link>
                    )) : (
                      <p className="py-8 text-center text-xs text-muted-foreground">No recent leads.</p>
                    )}
                  </div>
                </CardContent>
              </Card>
            </div>
          </div>
          </>
        )
      ) : activeTab === "team" ? (
        <TeamPerformancePanel period={period} onDrilldown={openDrilldown} />
      ) : (
        <ConfidentialityDashboard onDrilldown={openDrilldown} />
      )}

      {/* ── HINT MODAL ── */}
      <Modal
        open={Boolean(hintModal)}
        onOpenChange={(val) => { if (!val) setHintModal(null); }}
        title={hintModal?.title || "Hint"}
      >
        <div className="p-6 space-y-5">
          <div>
            <h4 className="text-sm font-semibold flex items-center gap-2 mb-1.5 text-[var(--brand)]">
              <HelpCircle className="h-4 w-4" /> Maksud Data
            </h4>
            <p className="text-sm text-muted-foreground leading-relaxed">{hintModal?.description}</p>
          </div>
          <div className="p-4 rounded-xl border border-[var(--status-warning)]/20 bg-[var(--status-warning)]/5">
            <h4 className="text-sm font-semibold flex items-center gap-2 mb-1.5 text-[var(--status-warning)]">
              <AlertTriangle className="h-4 w-4" /> Perhatian
            </h4>
            <p className="text-sm text-muted-foreground leading-relaxed">{hintModal?.attention}</p>
          </div>
          <div className="p-4 rounded-xl border border-[var(--status-success)]/20 bg-[var(--status-success)]/5">
            <h4 className="text-sm font-semibold flex items-center gap-2 mb-1.5 text-[var(--status-success)]">
              <CheckCircle2 className="h-4 w-4" /> Action
            </h4>
            <p className="text-sm text-muted-foreground leading-relaxed">{hintModal?.action}</p>
          </div>
        </div>
      </Modal>

      {/* ── DRILLDOWN MODAL ── */}
      <Modal
        open={Boolean(drilldown)}
        onOpenChange={(open) => {
          if (!open) setDrilldown(null);
        }}
        title={drilldown?.title ?? "Lead Drilldown"}
        description={drilldown?.description}
        size="xl"
      >
        <div className="space-y-4">
          <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div>
              <p className="text-sm font-semibold">{formatNumber(drilldownLeads.total ?? drilldownLeads.records?.length ?? 0, { decimals: 0 })} filtered records</p>
              <p className="text-xs text-muted-foreground">Data is filtered directly from the dashboard condition you selected.</p>
            </div>
            <div className="relative w-full sm:max-w-xs">
              <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
              <Input
                hasIcon
                value={drilldownSearch}
                onChange={(event) => {
                  setDrilldownSearch(event.target.value);
                  setDrilldownPage(1);
                }}
                placeholder="Search filtered leads"
              />
            </div>
          </div>

          <TableShell>
            <Table>
              <TableHead>
                <TableRow>
                  {drilldownData?.data?.columns ? (
                    drilldownData.data.columns.map((col: any) => (
                      <TableHeaderCell key={col.key}>{col.label}</TableHeaderCell>
                    ))
                  ) : (
                    <>
                      <TableHeaderCell>Lead</TableHeaderCell>
                      <TableHeaderCell>Stage</TableHeaderCell>
                      <TableHeaderCell>Qualification</TableHeaderCell>
                      <TableHeaderCell>Score</TableHeaderCell>
                      <TableHeaderCell>Estimated</TableHeaderCell>
                      <TableHeaderCell>Owner</TableHeaderCell>
                    </>
                  )}
                </TableRow>
              </TableHead>
              <TableBody>
                {isDrilldownLoading ? (
                  <TableEmpty colSpan={drilldownData?.data?.columns ? drilldownData.data.columns.length : 6}>
                    <span className="inline-flex items-center gap-2">
                      <Loader2 className="h-4 w-4 animate-spin" />
                      Loading filtered leads...
                    </span>
                  </TableEmpty>
                ) : drilldownData?.data?.columns && drilldownData?.data?.records ? (
                  drilldownData.data.records.length > 0 ? (
                    drilldownData.data.records.map((row: any, i: number) => (
                      <TableRow key={i}>
                        {drilldownData.data.columns.map((col: any) => (
                          <TableCell key={col.key}>
                            {col.key === 'company_name' || col.key === 'lead_name' ? (
                              <Link href={`/leads/${row.id || row.lead_id || row.entity_id || '#'}`} className="font-medium text-[color:var(--brand)] hover:underline">
                                {row[col.key]}
                              </Link>
                            ) : typeof row[col.key] === 'number' && (col.key.includes('amount') || col.key.includes('contribution') || col.key.includes('deal_size')) ? (
                              formatCurrency(row[col.key])
                            ) : (
                              row[col.key] ?? "—"
                            )}
                          </TableCell>
                        ))}
                      </TableRow>
                    ))
                  ) : (
                    <TableEmpty colSpan={drilldownData.data.columns.length}>No data matches this dashboard condition.</TableEmpty>
                  )
                ) : drilldownLeads?.data?.length > 0 ? (
                  drilldownLeads.data.map((lead: any) => {
                    const stage = lead.funnel_stage ?? lead.funnelStage;
                    return (
                      <TableRow key={lead.id}>
                        <TableCell>
                          <Link href={`/leads/${lead.id}`} className="font-medium text-[color:var(--brand)] hover:underline">
                            {lead.company_name}
                          </Link>
                          <p className="mt-1 max-w-xs truncate text-xs text-muted-foreground">{lead.address ?? "No address"}</p>
                        </TableCell>
                        <TableCell>{stage?.name ?? "Unassigned"}</TableCell>
                        <TableCell>
                          <Badge variant={lead.qualification_status === "eligible" ? "success" : lead.qualification_status === "potential" ? "warning" : "neutral"}>
                            {(lead.qualification_status ?? "pending").replace("_", " ")}
                          </Badge>
                        </TableCell>
                        <TableCell className="font-semibold tabular-nums">{lead.lead_score ?? "—"}</TableCell>
                        <TableCell className="font-medium tabular-nums">{formatCurrency(lead.estimated_closing_amount ?? 0)}</TableCell>
                        <TableCell>{lead.owner?.name ?? "—"}</TableCell>
                      </TableRow>
                    );
                  })
                ) : (
                  <TableEmpty colSpan={6}>No leads match this dashboard condition.</TableEmpty>
                )}
              </TableBody>
            </Table>
          </TableShell>

          <div className="flex items-center justify-between gap-3">
            <Button
              variant="outline"
              disabled={drilldownPage <= 1 || isDrilldownLoading}
              onClick={() => setDrilldownPage((page) => Math.max(1, page - 1))}
            >
              Previous
            </Button>
            <span className="text-sm text-muted-foreground">
              {drilldownData?.data?.columns && !drilldownLeads?.last_page 
                ? 'Showing top records' 
                : `Page ${formatNumber(drilldownLeads?.current_page ?? 1, { decimals: 0 })} of ${formatNumber(drilldownLeads?.last_page ?? 1, { decimals: 0 })}`}
            </span>
            <Button
              variant="outline"
              disabled={isDrilldownLoading || (drilldownData?.data?.columns && !drilldownLeads?.last_page) || drilldownPage >= (drilldownLeads?.last_page ?? 1)}
              onClick={() => setDrilldownPage((page) => page + 1)}
            >
              Next
            </Button>
          </div>
        </div>
      </Modal>

      {/* Floating Action Button for AI Insights */}
      <button
        onClick={() => {
          setAiModalOpen(true);
          fetchAiInsight(false);
        }}
        className="fixed bottom-6 right-6 z-40 flex h-14 w-14 items-center justify-center rounded-full bg-[color:var(--brand)] text-white shadow-lg shadow-[color:var(--brand)]/30 hover:scale-110 active:scale-95 transition-all duration-300 group cursor-pointer"
        aria-label="AI Executive Insights"
        title="AI Executive Insights"
      >
        <span className="absolute inset-0 rounded-full bg-[color:var(--brand)]/20 animate-ping group-hover:animate-none" />
        <BrainCircuit className="h-6 w-6 relative z-10" />
      </button>

      {/* AI Executive Insights Modal */}
      <Modal
        open={aiModalOpen}
        onOpenChange={setAiModalOpen}
        title="AI Executive Insights"
        description={aiLoading ? "Generating real-time intelligence..." : "Automated pipeline analytics, strategic recommendations, and critical alerts"}
        size="xl"
      >
        {aiLoading ? (
          <div className="flex flex-col items-center justify-center py-16 space-y-4 text-center">
            <div className="relative flex h-20 w-20 items-center justify-center rounded-full bg-[color-mix(in_oklch,var(--brand)_15%,transparent)] text-[var(--brand)]">
              <span className="absolute inset-0 rounded-full bg-[color:var(--brand)]/10 animate-ping" />
              <BrainCircuit className="h-10 w-10 animate-pulse text-[var(--brand)]" />
            </div>
            <div className="space-y-1">
              <p className="text-base font-semibold text-foreground">AI is analyzing your sales funnel...</p>
              <p className="text-xs text-muted-foreground max-w-md">
                We are processing your latest lead statuses, estimated values, and conversion ratios to build strategic insights.
              </p>
            </div>
          </div>
        ) : aiError ? (
          <div className="flex flex-col items-center justify-center py-12 text-center text-sm">
            <AlertTriangle className="h-12 w-12 text-[var(--status-danger)] mb-3" />
            <p className="font-semibold text-foreground text-base">Gagal memuat AI Insight</p>
            <p className="text-xs text-muted-foreground mt-1 max-w-md">{aiError}</p>
            <Button
              variant="outline"
              size="sm"
              onClick={() => fetchAiInsight(false)}
              className="mt-4 h-9 px-4 text-xs cursor-pointer"
            >
              Coba Lagi
            </Button>
          </div>
        ) : aiData ? (
          <div className="space-y-6">
            <div className="grid gap-6 md:grid-cols-12">
              {/* Explanation / Maksud Angka */}
              <div className="md:col-span-5 space-y-2 md:border-r border-border/50 md:pr-6 last:border-0 last:pr-0">
                <h4 className="text-xs font-semibold uppercase tracking-wider text-muted-foreground flex items-center gap-1.5">
                  <Activity className="h-3.5 w-3.5 text-[var(--status-info)]" />
                  What the Numbers Mean
                </h4>
                <p className="text-sm leading-relaxed text-foreground/90 whitespace-pre-line">
                  {aiData.explanation || "No narrative explanation generated yet."}
                </p>
              </div>

              {/* Critical Points */}
              <div className="md:col-span-3 space-y-3 md:border-r border-border/50 md:pr-6 last:border-0 last:pr-0">
                <h4 className="text-xs font-semibold uppercase tracking-wider text-muted-foreground flex items-center gap-1.5">
                  <AlertTriangle className="h-3.5 w-3.5 text-[var(--status-danger)]" />
                  Critical Risks & Points
                </h4>
                {aiData.critical_points && aiData.critical_points.length > 0 ? (
                  <ul className="space-y-2">
                    {aiData.critical_points.map((pt, i) => (
                      <li key={i} className="flex items-start gap-2 text-xs text-foreground/90">
                        <span className="mt-1 flex h-1.5 w-1.5 shrink-0 rounded-full bg-[var(--status-danger)]" />
                        <span>{pt}</span>
                      </li>
                    ))}
                  </ul>
                ) : (
                  <p className="text-xs text-muted-foreground">No critical alerts detected in the current pipeline.</p>
                )}
              </div>

              {/* Strategic Suggestions */}
              <div className="md:col-span-4 space-y-3">
                <h4 className="text-xs font-semibold uppercase tracking-wider text-muted-foreground flex items-center gap-1.5">
                  <Sparkles className="h-3.5 w-3.5 text-[var(--brand)]" />
                  Strategic Recommendations
                </h4>
                {aiData.strategic_suggestions && aiData.strategic_suggestions.length > 0 ? (
                  <ul className="space-y-2">
                    {aiData.strategic_suggestions.map((sug, i) => (
                      <li key={i} className="flex items-start gap-2 text-xs text-foreground/90">
                        <span className="mt-1.5 flex h-1.5 w-1.5 shrink-0 rounded-full bg-[var(--brand)]" />
                        <span>{sug}</span>
                      </li>
                    ))}
                  </ul>
                ) : (
                  <p className="text-xs text-muted-foreground">No recommendations generated.</p>
                )}
              </div>
            </div>

            <div className="flex justify-between border-t border-border pt-4 mt-6">
              <Button
                variant="outline"
                size="sm"
                onClick={() => fetchAiInsight(true)}
                disabled={aiLoading}
                className="h-8 gap-1.5 text-xs text-muted-foreground hover:text-foreground cursor-pointer"
              >
                <RefreshCw className={`h-3.5 w-3.5 ${aiLoading ? "animate-spin" : ""}`} />
                Refresh Analytics
              </Button>
              <Button
                variant="ghost"
                size="sm"
                onClick={() => setAiModalOpen(false)}
                className="h-8 text-xs cursor-pointer"
              >
                Close
              </Button>
            </div>
          </div>
        ) : (
          <div className="flex flex-col items-center justify-center py-12 text-center text-sm">
            <BrainCircuit className="h-10 w-10 text-muted-foreground mb-2" />
            <p className="font-semibold text-foreground">No AI Insight loaded</p>
            <Button
              variant="outline"
              size="sm"
              onClick={() => fetchAiInsight(false)}
              className="mt-3 h-8 text-xs cursor-pointer"
            >
              Generate Insight
            </Button>
          </div>
        )}
      </Modal>
    </div>
  );
}

import { TeamPerformanceDashboard } from "@/components/dashboard/team/TeamPerformanceDashboard";

function TeamPerformancePanel({ 
  period,
  onDrilldown
}: { 
  period: string;
  onDrilldown: (d: NonNullable<DrilldownState>) => void;
}) {
  return (
    <TeamPerformanceDashboard period={period} onDrilldown={onDrilldown} />
  );
}

import { ConfidentialityDashboard } from "@/components/dashboard/confidentiality/ConfidentialityDashboard";
import { describeThrown } from "@/lib/apiError";

