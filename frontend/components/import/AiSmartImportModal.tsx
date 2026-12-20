"use client";

import { useState, useRef } from "react";
import * as XLSX from "xlsx";
import {
  Sparkles,
  Upload,
  FileSpreadsheet,
  CheckCircle2,
  AlertTriangle,
  Loader2,
  ArrowRight,
  RefreshCw,
} from "lucide-react";
import { Modal } from "@/components/ui/modal";
import { Button } from "@/components/ui/button";
import { Badge } from "@/components/ui/badge";
import { Select } from "@/components/ui/select";
import { apiFetch } from "@/lib/apiFetch";

export type AiImportEntityType = "products" | "leads" | "quotations" | "sales_orders";

const ENTITY_LABELS: Record<AiImportEntityType, string> = {
  products: "Products & Pricing Tiers",
  leads: "Leads & Contacts",
  quotations: "Opportunities / Quotations",
  sales_orders: "Sales Orders",
};

interface SchemaField {
  key: string;
  label: string;
  required: boolean;
  type: string;
}

interface PreviewRow {
  row: number;
  operation: "create" | "update" | "invalid";
  error: string | null;
  data: Record<string, unknown>;
}

interface AnalyzeResult {
  entity_type: AiImportEntityType;
  schema: SchemaField[];
  headers: string[];
  mapping: Record<string, string>;
  ai_used: boolean;
  ai_model: string | null;
  summary: {
    total_rows: number;
    create_count: number;
    update_count: number;
    invalid_count: number;
  };
  preview_rows: PreviewRow[];
}

interface CommitResult {
  entity_type: AiImportEntityType;
  total_rows: number;
  created_count: number;
  updated_count: number;
  skipped_count: number;
  errors: { row: number; message: string }[];
}

interface AiSmartImportModalProps {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  defaultEntity: AiImportEntityType;
  allowedEntities?: AiImportEntityType[];
  onImported?: () => void;
}

export function AiSmartImportModal({
  open,
  onOpenChange,
  defaultEntity,
  allowedEntities,
  onImported,
}: AiSmartImportModalProps) {
  const fileInputRef = useRef<HTMLInputElement | null>(null);
  const entityOptions = allowedEntities && allowedEntities.length > 0 ? allowedEntities : [defaultEntity];

  const [entityType, setEntityType] = useState<AiImportEntityType>(defaultEntity);
  const [fileName, setFileName] = useState("");
  const [headers, setHeaders] = useState<string[]>([]);
  const [rows, setRows] = useState<Record<string, unknown>[]>([]);
  const [analyzing, setAnalyzing] = useState(false);
  const [committing, setCommitting] = useState(false);
  const [errorMsg, setErrorMsg] = useState<string | null>(null);
  const [preview, setPreview] = useState<AnalyzeResult | null>(null);
  const [mapping, setMapping] = useState<Record<string, string>>({});
  const [commitResult, setCommitResult] = useState<CommitResult | null>(null);

  const resetState = () => {
    setFileName("");
    setHeaders([]);
    setRows([]);
    setAnalyzing(false);
    setCommitting(false);
    setErrorMsg(null);
    setPreview(null);
    setMapping({});
    setCommitResult(null);
    if (fileInputRef.current) {
      fileInputRef.current.value = "";
    }
  };

  const handleClose = (nextOpen: boolean) => {
    if (!nextOpen) {
      resetState();
    }
    onOpenChange(nextOpen);
  };

  const handleFileChange = async (file: File | undefined) => {
    if (!file) return;
    setErrorMsg(null);
    setCommitResult(null);
    setFileName(file.name);

    try {
      const buffer = await file.arrayBuffer();
      const workbook = XLSX.read(buffer, { type: "array" });
      const firstSheet = workbook.SheetNames[0];
      if (!firstSheet) {
        setErrorMsg("File tidak memiliki sheet yang valid.");
        return;
      }

      const sheet = workbook.Sheets[firstSheet];
      const parsedRows = XLSX.utils.sheet_to_json<Record<string, unknown>>(sheet, { defval: "" });
      if (parsedRows.length === 0) {
        setErrorMsg("File kosong (tidak ada baris data).");
        return;
      }

      const limitedRows = parsedRows.slice(0, 1000);
      const detectedHeaders = Array.from(
        new Set(limitedRows.flatMap((r) => Object.keys(r)).filter((k) => k && !k.startsWith("__EMPTY")))
      );

      if (detectedHeaders.length === 0) {
        setErrorMsg("Header kolom tidak ditemukan pada baris pertama file.");
        return;
      }

      setHeaders(detectedHeaders);
      setRows(limitedRows);
      await runAnalyze(entityType, detectedHeaders, limitedRows);
    } catch (err: any) {
      setErrorMsg(err?.message || "Gagal membaca file Excel / CSV.");
    }
  };

  const runAnalyze = async (
    targetEntity: AiImportEntityType,
    hdrs: string[],
    rawRows: Record<string, unknown>[]
  ) => {
    setAnalyzing(true);
    setErrorMsg(null);
    try {
      const res = await apiFetch("/api/ai-import/analyze", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({
          entity_type: targetEntity,
          headers: hdrs,
          rows: rawRows,
        }),
      });
      const json = await res.json().catch(() => ({}));
      if (!res.ok || !json?.data) {
        throw new Error(json?.message || "Gagal menganalisis kolom dengan AI.");
      }

      setPreview(json.data as AnalyzeResult);
      setMapping(json.data.mapping || {});
    } catch (err: any) {
      setErrorMsg(err?.message || "Terjadi kesalahan saat AI Auto-Mapping.");
    } finally {
      setAnalyzing(false);
    }
  };

  const handleCommit = async () => {
    if (!preview || rows.length === 0) return;
    setCommitting(true);
    setErrorMsg(null);
    try {
      const res = await apiFetch("/api/ai-import/commit", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({
          entity_type: entityType,
          rows,
          mapping,
        }),
      });
      const json = await res.json().catch(() => ({}));
      if (!res.ok || !json?.data) {
        throw new Error(json?.message || "Gagal menyimpan data import ke database.");
      }
      setCommitResult(json.data as CommitResult);
      onImported?.();
    } catch (err: any) {
      setErrorMsg(err?.message || "Gagal memproses import.");
    } finally {
      setCommitting(false);
    }
  };

  const mappedCount = Object.values(mapping).filter(Boolean).length;

  return (
    <Modal
      open={open}
      onOpenChange={handleClose}
      title="AI Smart Import (Excel / CSV)"
      description="Upload file Excel atau CSV tanpa mapping manual — AI otomatis mengenali kolom dan melakukan Upsert (update existing / tambah baru)."
      size="xl"
    >
      <div className="space-y-5">
        {/* Entity Selector (if multiple allowed, e.g. Finance Hub) */}
        {entityOptions.length > 1 && !commitResult && (
          <div className="flex flex-wrap items-center gap-3">
            <span className="text-xs font-medium text-muted-foreground">Target Modul:</span>
            <div className="w-64">
              <Select
                value={entityType}
                onChange={(e) => {
                  const next = e.target.value as AiImportEntityType;
                  setEntityType(next);
                  if (headers.length > 0 && rows.length > 0) {
                    runAnalyze(next, headers, rows);
                  }
                }}
              >
                {entityOptions.map((opt) => (
                  <option key={opt} value={opt}>
                    {ENTITY_LABELS[opt]}
                  </option>
                ))}
              </Select>
            </div>
          </div>
        )}

        {errorMsg && (
          <div className="flex items-start gap-2 rounded-xl border border-destructive/30 bg-destructive/10 p-3 text-xs text-destructive">
            <AlertTriangle className="h-4 w-4 shrink-0 mt-0.5" />
            <span>{errorMsg}</span>
          </div>
        )}

        {/* Step 1: Upload File */}
        {!preview && !commitResult && (
          <div
            onClick={() => !analyzing && fileInputRef.current?.click()}
            className="flex cursor-pointer flex-col items-center justify-center rounded-2xl border-2 border-dashed border-border bg-muted/20 p-10 text-center transition hover:border-primary/50 hover:bg-muted/40"
          >
            <input
              ref={fileInputRef}
              type="file"
              accept=".xlsx,.xls,.csv"
              className="hidden"
              onChange={(e) => handleFileChange(e.target.files?.[0])}
            />
            {analyzing ? (
              <>
                <Loader2 className="h-10 w-10 animate-spin text-primary mb-3" />
                <p className="text-sm font-semibold text-foreground">
                  AI sedang memetakan kolom & menganalisis data...
                </p>
                <p className="mt-1 text-xs text-muted-foreground">
                  {fileName} ({rows.length} baris, {headers.length} kolom)
                </p>
              </>
            ) : (
              <>
                <div className="mb-3 flex h-12 w-12 items-center justify-center rounded-2xl bg-primary/10 text-primary">
                  <Sparkles className="h-6 w-6" />
                </div>
                <p className="text-sm font-semibold text-foreground">
                  Klik untuk pilih file Excel (.xlsx, .xls) atau CSV
                </p>
                <p className="mt-1 max-w-md text-xs text-muted-foreground">
                  Target: <span className="font-medium text-foreground">{ENTITY_LABELS[entityType]}</span>. Maksimal 1.000 baris per upload. Header kolom akan otomatis dipetakan AI.
                </p>
                <Button type="button" variant="outline" size="sm" className="mt-4 gap-1.5">
                  <Upload className="h-3.5 w-3.5" />
                  Pilih File
                </Button>
              </>
            )}
          </div>
        )}

        {/* Step 2: AI Auto-Mapping & Upsert Preview */}
        {preview && !commitResult && (
          <div className="space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-border bg-muted/30 px-4 py-3">
              <div className="flex items-center gap-2 text-xs">
                <FileSpreadsheet className="h-4 w-4 text-primary" />
                <span className="font-semibold text-foreground">{fileName}</span>
                <Badge variant="outline">{preview.summary.total_rows} baris</Badge>
                <Badge variant="info">
                  {preview.ai_used ? `AI Mapped (${preview.ai_model || "Auto"})` : "Smart Heuristic"}: {mappedCount} kolom
                </Badge>
              </div>
              <Button
                type="button"
                variant="ghost"
                size="sm"
                onClick={resetState}
                className="h-7 text-xs gap-1"
              >
                <RefreshCw className="h-3 w-3" /> Ganti File
              </Button>
            </div>

            {/* Upsert Counters */}
            <div className="grid grid-cols-3 gap-3">
              <div className="rounded-xl border border-emerald-500/25 bg-emerald-500/5 p-3">
                <div className="text-xs text-muted-foreground">Tambah Baru</div>
                <div className="text-xl font-bold text-emerald-600 dark:text-emerald-400">
                  {preview.summary.create_count}
                </div>
              </div>
              <div className="rounded-xl border border-blue-500/25 bg-blue-500/5 p-3">
                <div className="text-xs text-muted-foreground">Update Existing</div>
                <div className="text-xl font-bold text-blue-600 dark:text-blue-400">
                  {preview.summary.update_count}
                </div>
              </div>
              <div className="rounded-xl border border-amber-500/25 bg-amber-500/5 p-3">
                <div className="text-xs text-muted-foreground">Dilewati (Invalid)</div>
                <div className="text-xl font-bold text-amber-600 dark:text-amber-400">
                  {preview.summary.invalid_count}
                </div>
              </div>
            </div>

            {/* Editable AI Column Mapping */}
            <div className="rounded-xl border border-border p-3 space-y-2">
              <div className="flex items-center justify-between">
                <span className="text-xs font-semibold text-foreground">
                  Hasil Pemetaan Kolom Otomatis (bisa disesuaikan jika perlu)
                </span>
                <span className="text-[11px] text-muted-foreground">Kolom Leadsy ← Kolom File</span>
              </div>
              <div className="grid max-h-44 grid-cols-1 gap-2 overflow-y-auto pr-1 sm:grid-cols-2">
                {preview.schema.map((field) => (
                  <div key={field.key} className="flex items-center justify-between gap-2 rounded-lg bg-muted/20 px-2.5 py-1.5">
                    <span className="truncate text-xs font-medium text-foreground">
                      {field.label}
                      {field.required && <span className="ml-0.5 text-destructive">*</span>}
                    </span>
                    <select
                      value={mapping[field.key] || ""}
                      onChange={(e) =>
                        setMapping((prev) => ({
                          ...prev,
                          [field.key]: e.target.value,
                        }))
                      }
                      className="h-7 max-w-[170px] rounded-md border border-input bg-background px-2 text-xs text-foreground"
                    >
                      <option value="">— Abaikan —</option>
                      {preview.headers.map((h) => (
                        <option key={`${field.key}-${h}`} value={h}>
                          {h}
                        </option>
                      ))}
                    </select>
                  </div>
                ))}
              </div>
            </div>

            {/* Sample Data Preview */}
            <div className="overflow-hidden rounded-xl border border-border">
              <div className="border-b border-border bg-muted/30 px-3 py-2 text-xs font-semibold text-foreground">
                Preview Data ({Math.min(preview.preview_rows.length, 50)} baris pertama)
              </div>
              <div className="max-h-56 overflow-auto">
                <table className="w-full text-left text-xs">
                  <thead className="sticky top-0 bg-card border-b border-border">
                    <tr>
                      <th className="px-3 py-2">#</th>
                      <th className="px-3 py-2">Aksi</th>
                      <th className="px-3 py-2">Ringkasan Data</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-border/60">
                    {preview.preview_rows.slice(0, 25).map((r) => (
                      <tr key={r.row}>
                        <td className="px-3 py-2 font-mono text-muted-foreground">{r.row}</td>
                        <td className="px-3 py-2">
                          <Badge
                            variant={
                              r.operation === "create"
                                ? "success"
                                : r.operation === "update"
                                ? "info"
                                : "warning"
                            }
                          >
                            {r.operation === "create" ? "Baru" : r.operation === "update" ? "Update" : "Invalid"}
                          </Badge>
                        </td>
                        <td className="px-3 py-2 text-muted-foreground">
                          {r.error ? (
                            <span className="text-destructive">{r.error}</span>
                          ) : (
                            <span className="line-clamp-1 font-mono text-[11px] text-foreground">
                              {Object.entries(r.data)
                                .slice(0, 4)
                                .map(([k, v]) => `${k}: ${String(v)}`)
                                .join(" · ")}
                            </span>
                          )}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </div>

            <div className="flex justify-end gap-2 pt-2">
              <Button type="button" variant="outline" onClick={() => handleClose(false)} disabled={committing}>
                Batal
              </Button>
              <Button type="button" onClick={handleCommit} disabled={committing || mappedCount === 0} className="gap-1.5">
                {committing ? <Loader2 className="h-4 w-4 animate-spin" /> : <ArrowRight className="h-4 w-4" />}
                {committing ? "Menyimpan ke Database..." : "Konfirmasi Import & Update"}
              </Button>
            </div>
          </div>
        )}

        {/* Step 3: Commit Result */}
        {commitResult && (
          <div className="space-y-4">
            <div className="flex items-center gap-2 text-emerald-600 dark:text-emerald-400">
              <CheckCircle2 className="h-5 w-5" />
              <span className="text-sm font-semibold">Import & Update Berhasil Disimpan ke Database</span>
            </div>

            <div className="grid grid-cols-3 gap-3">
              <div className="rounded-xl border border-border p-3">
                <div className="text-xs text-muted-foreground">Ditambahkan</div>
                <div className="text-2xl font-bold">{commitResult.created_count}</div>
              </div>
              <div className="rounded-xl border border-border p-3">
                <div className="text-xs text-muted-foreground">Diperbarui</div>
                <div className="text-2xl font-bold">{commitResult.updated_count}</div>
              </div>
              <div className="rounded-xl border border-border p-3">
                <div className="text-xs text-muted-foreground">Dilewati</div>
                <div className="text-2xl font-bold">{commitResult.skipped_count}</div>
              </div>
            </div>

            {commitResult.errors.length > 0 && (
              <div className="rounded-xl border border-amber-500/30 bg-amber-500/10 p-3 text-xs text-amber-800 dark:text-amber-200">
                <p className="font-semibold mb-1">Catatan baris yang dilewati:</p>
                <ul className="list-disc list-inside space-y-0.5">
                  {commitResult.errors.map((e, i) => (
                    <li key={i}>
                      Baris {e.row}: {e.message}
                    </li>
                  ))}
                </ul>
              </div>
            )}

            <div className="flex justify-end">
              <Button type="button" onClick={() => handleClose(false)}>
                Tutup
              </Button>
            </div>
          </div>
        )}
      </div>
    </Modal>
  );
}
