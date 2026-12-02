'use client';

import React, { useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { Input } from '@/components/ui/input';
import { Select } from '@/components/ui/select';
import { Modal } from '@/components/ui/modal';
import DateTimePicker from '@/components/ui/date-time-picker';
import { AnalysisReportDialog } from '@/components/leads/reports/AnalysisReportDialog';
import { apiFetch } from '@/lib/apiFetch';
import { useToast } from '@/components/ui/toast';
import {
  Loader2,
  RefreshCw,
  Plus,
  CheckCircle,
  AlertCircle,
  Trash2,
  FileText,
  Sparkles,
  FileDown,
  Link as LinkIcon,
  Printer,
  Target,
  Mic,
  Play,
  Download,
  Pencil,
  Clock,
} from 'lucide-react';

export const TRANSCRIPT_SOURCES: Record<string, string> = {
  manual: 'Manual / Copy-Paste',
  link: 'Lark Meeting / Minutes Link',
  whatsapp: 'WhatsApp Conversation',
  audio: 'Audio File (AI Speech-to-Text)',
  video: 'Video File (AI Speech-to-Text)',
  transcript: 'Transcript File (.txt, .vtt, .srt, .docx, .pdf)',
};

const ACTIVE_IMPORT_STATUSES = [
  'VALIDATING_LINK',
  'RESOLVING_RECORDING',
  'EXPORTING_TRANSCRIPT',
  'PROCESSING_IN_LARK',
  'PENDING_TRANSCRIPTION',
  'TRANSCRIBING_MEDIA',
];

const STALLED_THRESHOLD_MS = 3 * 60 * 1000; // 3 minutes

function isTimestampStalled(isoDate?: string | null): boolean {
  if (!isoDate) return false;
  const parsed = Date.parse(isoDate);
  if (Number.isNaN(parsed)) return false;
  return Date.now() - parsed > STALLED_THRESHOLD_MS;
}

function formatFileSize(bytes?: number | null): string {
  if (!bytes || bytes <= 0) return '';
  if (bytes < 1024) return `${bytes} B`;
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
  return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

function getFileAcceptForSource(sourceType: string): string {
  switch (sourceType) {
    case 'whatsapp':
      return '.txt,.zip';
    case 'audio':
      return '.mp3,.wav,.m4a,.ogg,.aac,.flac,.opus,.amr,audio/*';
    case 'video':
      return '.mp4,.mov,.webm,.mkv,video/*';
    case 'transcript':
      return '.txt,.vtt,.srt,.docx,.pdf';
    default:
      return '.txt,.vtt,.srt,.docx,.pdf,audio/*,video/*';
  }
}

interface TranscriptsTabProps {
  leadData: any;
  lead: any;
  transcriptsList: any[];
  evaluationsList: any[];
  activitiesList: any[];
  expandedEvalId: number | string | null;
  setExpandedEvalId: React.Dispatch<React.SetStateAction<number | null>> | ((id: any) => void);
  evaluatingTranscriptId: number | string | null;
  setEvaluatingTranscriptId: React.Dispatch<React.SetStateAction<number | null>> | ((id: any) => void);
  evaluateTranscriptMutation: any;
  fetchTranscriptLinkMutation: any;
  retryImportTranscriptMutation?: any;
  generateMeetingSummaryPdfMutation: any;
  deleteTranscriptMutation: any;
  storeTranscriptMutation: any;
  updateTranscriptMutation?: any;
  showTranscriptForm: boolean;
  setShowTranscriptForm: React.Dispatch<React.SetStateAction<boolean>>;
  transcriptForm: any;
  setTranscriptForm: React.Dispatch<React.SetStateAction<any>>;
  transcriptFeedback: { type: 'success' | 'error'; msg: string } | null;
  setPdfPreviewUrl: (url: string | null) => void;
  setShowPdfModal: (show: boolean) => void;
}

export function TranscriptsTab({
  leadData,
  lead,
  transcriptsList,
  evaluationsList,
  activitiesList,
  expandedEvalId,
  setExpandedEvalId,
  evaluatingTranscriptId,
  setEvaluatingTranscriptId,
  evaluateTranscriptMutation,
  fetchTranscriptLinkMutation,
  retryImportTranscriptMutation,
  generateMeetingSummaryPdfMutation,
  deleteTranscriptMutation,
  storeTranscriptMutation,
  updateTranscriptMutation,
  showTranscriptForm,
  setShowTranscriptForm,
  transcriptForm,
  setTranscriptForm,
  transcriptFeedback,
  setPdfPreviewUrl,
  setShowPdfModal,
}: TranscriptsTabProps) {
  const toast = useToast();
  const leadId = leadData?.id ?? lead?.data?.id;

  // Inline media preview blob URLs keyed by transcript ID
  const [mediaPreviews, setMediaPreviews] = useState<Record<number, { url: string; mime: string }>>({});
  const [loadingMediaId, setLoadingMediaId] = useState<number | null>(null);

  // Edit / Paste transcript text modal state
  const [editingTranscript, setEditingTranscript] = useState<any | null>(null);
  const [editTitle, setEditTitle] = useState('');
  const [editMeetingType, setEditMeetingType] = useState('General');
  const [editText, setEditText] = useState('');

  // Revoke any created media blob URLs on unmount
  useEffect(() => {
    return () => {
      Object.values(mediaPreviews).forEach((entry) => {
        window.URL.revokeObjectURL(entry.url);
      });
    };
  }, [mediaPreviews]);

  const handleLoadMedia = async (tr: any, mode: 'play' | 'download') => {
    if (!leadId) return;
    setLoadingMediaId(tr.id);
    try {
      const res = await apiFetch(`/leads/${leadId}/transcripts/${tr.id}/media`);
      if (!res.ok) {
        const err = await res.json().catch(() => ({}));
        toast.fromError(err, 'File media tidak dapat dimuat dari storage.');
        return;
      }
      const blob = await res.blob();
      const objectUrl = window.URL.createObjectURL(blob);

      if (mode === 'download') {
        const a = document.createElement('a');
        a.href = objectUrl;
        a.download = tr.file_name || `transcript-${tr.id}`;
        document.body.appendChild(a);
        a.click();
        a.remove();
        window.URL.revokeObjectURL(objectUrl);
      } else {
        setMediaPreviews((prev) => {
          if (prev[tr.id]) {
            window.URL.revokeObjectURL(prev[tr.id].url);
          }
          return {
            ...prev,
            [tr.id]: {
              url: objectUrl,
              mime: tr.file_mime || blob.type || (tr.source_type === 'video' ? 'video/mp4' : 'audio/mpeg'),
            },
          };
        });
      }
    } catch {
      toast.error('Gagal mengambil file rekaman media.');
    } finally {
      setLoadingMediaId(null);
    }
  };

  const openEditModal = (tr: any) => {
    setEditingTranscript(tr);
    setEditTitle(tr.title || '');
    setEditMeetingType(tr.meeting_type || 'General');
    setEditText(tr.transcript_text || '');
  };

  const handleSaveEdit = (analyzeAfterSave: boolean) => {
    if (!editingTranscript || !updateTranscriptMutation) return;
    updateTranscriptMutation.mutate(
      {
        transcriptId: editingTranscript.id,
        title: editTitle.trim() || undefined,
        meeting_type: editMeetingType,
        transcript_text: editText,
        analyze_after_save: analyzeAfterSave,
      },
      {
        onSuccess: () => {
          setEditingTranscript(null);
        },
      }
    );
  };

  const isMediaSourceSelected = ['audio', 'video'].includes(transcriptForm.source_type);

  return (
    <div className="space-y-4">
      {/* Action bar */}
      <div className="flex items-center justify-between">
        <p className="text-sm text-muted-foreground">
          {transcriptsList.length > 0
            ? `${transcriptsList.length} transcript${transcriptsList.length !== 1 ? 's' : ''}`
            : 'No transcripts yet'}
        </p>
        <div className="flex gap-2">
          {leadData?.meeting_link && (
            <Button
              size="sm"
              variant="outline"
              onClick={() => fetchTranscriptLinkMutation.mutate(leadData.meeting_link)}
              disabled={fetchTranscriptLinkMutation.isPending}
            >
              {fetchTranscriptLinkMutation.isPending ? (
                <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" />
              ) : (
                <RefreshCw className="mr-1.5 h-3.5 w-3.5" />
              )}
              Fetch from Lark
            </Button>
          )}
          <Button size="sm" onClick={() => setShowTranscriptForm((v) => !v)}>
            <Plus className="h-3.5 w-3.5 mr-1.5" />
            {showTranscriptForm ? 'Cancel' : 'Add Transcript'}
          </Button>
        </div>
      </div>

      {/* Feedback banner */}
      {transcriptFeedback && (
        <div
          className={`flex items-center gap-2 rounded-xl px-4 py-3 text-sm font-medium ${
            transcriptFeedback.type === 'success'
              ? 'bg-[color-mix(in_oklch,var(--status-success)_10%,transparent)] text-[var(--status-success)]'
              : 'bg-[color-mix(in_oklch,var(--status-danger)_10%,transparent)] text-[var(--status-danger)]'
          }`}
        >
          {transcriptFeedback.type === 'success' ? (
            <CheckCircle className="h-4 w-4 shrink-0" />
          ) : (
            <AlertCircle className="h-4 w-4 shrink-0" />
          )}
          {transcriptFeedback.msg}
        </div>
      )}

      {/* Add Transcript Form */}
      {showTranscriptForm && (
        <div className="rounded-xl border border-border bg-card p-5 space-y-4">
          <h4 className="font-semibold text-sm text-foreground">New Transcript</h4>
          <div className="grid gap-4 sm:grid-cols-2">
            <div>
              <label className="mb-1.5 block text-xs font-medium text-muted-foreground">Title</label>
              <Input
                value={transcriptForm.title}
                onChange={(e) => setTranscriptForm((f: any) => ({ ...f, title: e.target.value }))}
                placeholder="e.g. Discovery meeting transcript"
              />
            </div>
            <div>
              <label className="mb-1.5 block text-xs font-medium text-muted-foreground">Meeting Type</label>
              <Select
                value={transcriptForm.meeting_type}
                onChange={(e) => setTranscriptForm((f: any) => ({ ...f, meeting_type: e.target.value }))}
              >
                <option value="General">General</option>
                <option value="Discovery">Discovery</option>
                <option value="Demo">Demo</option>
                <option value="Follow-up">Follow-up</option>
                <option value="Proposal Discussion">Proposal Discussion</option>
                <option value="Closing Discussion">Closing Discussion</option>
                <option value="Handover to CSM">Handover to CSM</option>
              </Select>
            </div>
            <div>
              <label className="mb-1.5 block text-xs font-medium text-muted-foreground">Related Activity</label>
              <Select
                value={transcriptForm.activity_id}
                onChange={(e) => setTranscriptForm((f: any) => ({ ...f, activity_id: e.target.value }))}
                placeholder="— Not linked —"
              >
                {activitiesList.map((activity: any) => (
                  <option key={activity.id} value={String(activity.id)}>
                    {activity.activity_type} · {new Date(activity.activity_date).toLocaleDateString()}
                  </option>
                ))}
              </Select>
            </div>
            <div>
              <label className="mb-1.5 block text-xs font-medium text-muted-foreground">Source Type</label>
              <Select
                value={transcriptForm.source_type}
                onChange={(e) =>
                  setTranscriptForm((f: any) => ({
                    ...f,
                    source_type: e.target.value,
                    transcript_file: null,
                  }))
                }
              >
                {Object.entries(TRANSCRIPT_SOURCES).map(([val, label]) => (
                  <option key={val} value={val}>
                    {label}
                  </option>
                ))}
              </Select>
            </div>
            <div>
              <label className="mb-1.5 block text-xs font-medium text-muted-foreground">Recorded At</label>
              <DateTimePicker
                value={transcriptForm.recorded_at}
                onChange={(d: Date | null) =>
                  setTranscriptForm((f: any) => ({ ...f, recorded_at: d ? d.toISOString() : '' }))
                }
              />
              <p className="mt-1 text-[11px] text-muted-foreground">
                Format: DD/MM/YYYY, HH:mm. Kosongkan untuk memakai waktu saat disimpan.
              </p>
            </div>

            {['video', 'audio', 'transcript', 'whatsapp'].includes(transcriptForm.source_type) && (
              <div className="sm:col-span-2">
                <label className="mb-1.5 block text-xs font-medium text-muted-foreground">
                  {transcriptForm.source_type === 'whatsapp'
                    ? 'File Export WhatsApp (.txt atau .zip opsional)'
                    : transcriptForm.source_type === 'audio'
                      ? 'File Audio Rekaman (.mp3, .wav, .m4a, .ogg, .aac, .flac — maks 64MB)'
                      : transcriptForm.source_type === 'video'
                        ? 'File Video Rekaman (.mp4, .mov, .webm, .mkv — maks 64MB)'
                        : 'File Transkrip (.txt, .vtt, .srt, .docx, .pdf — maks 64MB)'}
                </label>
                <Input
                  key={transcriptForm.source_type}
                  type="file"
                  accept={getFileAcceptForSource(transcriptForm.source_type)}
                  onChange={(e) => {
                    const file = e.target.files?.[0] ?? null;
                    if (file && file.size > 64 * 1024 * 1024) {
                      toast.error('Ukuran file melebihi batas maksimal 64MB.');
                      e.target.value = '';
                      return;
                    }
                    setTranscriptForm((f: any) => ({
                      ...f,
                      transcript_file: file,
                    }));
                  }}
                />
                {transcriptForm.transcript_file && (
                  <p className="mt-1 text-[11px] text-muted-foreground">
                    Dipilih: <span className="font-medium text-foreground">{transcriptForm.transcript_file.name}</span>{' '}
                    ({formatFileSize(transcriptForm.transcript_file.size)})
                  </p>
                )}
              </div>
            )}

            {transcriptForm.source_type === 'link' && (
              <div className="sm:col-span-2 space-y-1.5">
                <label className="block text-xs font-medium text-muted-foreground">
                  Lark Minutes / Meeting Recording Link
                </label>
                <Input
                  value={transcriptForm.meeting_link}
                  onChange={(e) => setTranscriptForm((f: any) => ({ ...f, meeting_link: e.target.value }))}
                  placeholder="https://company.larksuite.com/minutes/obcn... atau https://company.larkoffice.com/minutes/..."
                />
                <p className="text-[11px] text-muted-foreground leading-relaxed">
                  Mendukung domain <span className="font-medium text-foreground">*.larksuite.com</span>,{' '}
                  <span className="font-medium text-foreground">*.larkoffice.com</span>, dan{' '}
                  <span className="font-medium text-foreground">*.feishu.cn</span> (link Lark Minutes{' '}
                  <code>/minutes/...</code> maupun link Meeting ID <code>?meetingId=...</code> / <code>/j/...</code>).
                  Pastikan file Lark Minutes sudah selesai diproses &amp; dapat diakses oleh Leadsy Lark App.
                </p>
              </div>
            )}
          </div>

          {isMediaSourceSelected && (
            <div className="rounded-xl border border-border bg-muted/40 p-3.5 space-y-2 text-xs">
              <div className="flex items-start gap-2">
                <Mic className="h-4 w-4 shrink-0 text-[var(--brand)] mt-0.5" />
                <div>
                  <p className="font-semibold text-foreground">
                    AI Speech-to-Text Otomatis (AI Engine Leadsy)
                  </p>
                  <p className="mt-0.5 text-muted-foreground leading-relaxed">
                    File {transcriptForm.source_type === 'audio' ? 'audio' : 'video'} yang diunggah akan otomatis ditranskrip menjadi teks oleh AI Engine Leadsy (Google Gemini / OpenAI yang aktif di AI Defaults), lalu dilanjutkan ke analisa Meeting Summary &amp; BANTC.
                  </p>
                </div>
              </div>
              <label className="flex items-center gap-2 pt-1 text-xs font-medium text-foreground cursor-pointer">
                <input
                  type="checkbox"
                  checked={transcriptForm.auto_transcribe !== false}
                  onChange={(e) => setTranscriptForm((f: any) => ({ ...f, auto_transcribe: e.target.checked }))}
                  className="h-4 w-4 rounded border-border"
                />
                Transkrip otomatis ke teks menggunakan AI Speech-to-Text setelah diunggah
              </label>
            </div>
          )}

          {['manual', 'whatsapp'].includes(transcriptForm.source_type) && (
            <div>
              <label className="mb-1.5 block text-xs font-medium text-muted-foreground">
                {transcriptForm.source_type === 'whatsapp' ? 'Chat WhatsApp / Percakapan' : 'Transcript Text / Notes'}
              </label>
              <textarea
                value={transcriptForm.transcript_text}
                onChange={(e) => setTranscriptForm((f: any) => ({ ...f, transcript_text: e.target.value }))}
                rows={8}
                placeholder={
                  transcriptForm.source_type === 'whatsapp'
                    ? 'Paste riwayat percakapan WhatsApp atau unggah file export WhatsApp (.txt / .zip) di atas...'
                    : 'Paste your meeting notes, call transcript, or conversation here...'
                }
                className="min-h-[160px] w-full rounded-xl border border-input bg-background px-3 py-2.5 text-sm text-foreground shadow-xs outline-none transition placeholder:text-muted-foreground focus-visible:border-[var(--brand)] focus-visible:ring-3 focus-visible:ring-[color:var(--brand)]/15"
              />
            </div>
          )}

          {transcriptForm.source_type !== 'link' && (
            <label className="flex items-center gap-2 text-xs text-muted-foreground cursor-pointer">
              <input
                type="checkbox"
                checked={transcriptForm.analyze_after_save}
                onChange={(e) => setTranscriptForm((f: any) => ({ ...f, analyze_after_save: e.target.checked }))}
                className="h-4 w-4 rounded border-border"
              />
              Jalankan analisa AI Meeting Summary &amp; BANTC otomatis setelah teks transkrip tersedia
            </label>
          )}

          <div className="flex justify-end gap-2">
            <Button variant="outline" onClick={() => setShowTranscriptForm(false)}>
              Cancel
            </Button>
            <Button
              onClick={() => {
                if (transcriptForm.source_type === 'link') {
                  fetchTranscriptLinkMutation.mutate({
                    meeting_link: transcriptForm.meeting_link,
                    title: transcriptForm.title,
                    meeting_type: transcriptForm.meeting_type,
                    activity_id: transcriptForm.activity_id,
                    recorded_at: transcriptForm.recorded_at,
                  });
                } else {
                  storeTranscriptMutation.mutate(transcriptForm);
                }
              }}
              disabled={
                storeTranscriptMutation.isPending ||
                fetchTranscriptLinkMutation.isPending ||
                (transcriptForm.source_type === 'manual' && !transcriptForm.transcript_text?.trim()) ||
                (transcriptForm.source_type === 'whatsapp' && !transcriptForm.transcript_text?.trim() && !transcriptForm.transcript_file) ||
                (['video', 'audio', 'transcript'].includes(transcriptForm.source_type) &&
                  !transcriptForm.transcript_file) ||
                (transcriptForm.source_type === 'link' && !transcriptForm.meeting_link?.trim())
              }
            >
              {(storeTranscriptMutation.isPending || fetchTranscriptLinkMutation.isPending) && (
                <Loader2 className="h-3.5 w-3.5 animate-spin mr-1.5" />
              )}
              {transcriptForm.source_type === 'link'
                ? 'Import & Analyze'
                : isMediaSourceSelected && transcriptForm.auto_transcribe !== false
                  ? 'Upload & Transcribe'
                  : 'Save Transcript'}
            </Button>
          </div>
        </div>
      )}

      {/* Transcript list */}
      {transcriptsList.length === 0 && !showTranscriptForm ? (
        <div className="flex flex-col items-center justify-center rounded-xl border border-dashed border-border bg-card py-16 text-center">
          <FileText className="mb-3 h-8 w-8 text-muted-foreground/40" />
          <p className="text-sm font-medium text-muted-foreground">No transcripts yet</p>
          <p className="mt-1 text-xs text-muted-foreground">
            Paste meeting notes, link Lark Minutes, or upload audio/video recordings for AI transcription &amp; analysis.
          </p>
        </div>
      ) : (
        <div className="space-y-4">
          {transcriptsList.map((tr: any) => {
            const evaluation = evaluationsList.find(
              (ev: any) => ev.source_id === tr.id && ev.source_type?.endsWith('LeadTranscript')
            );
            const isExpanded = expandedEvalId === tr.id;
            const hasText = Boolean(tr.transcript_text?.trim());
            const isMediaRecord = ['audio', 'video'].includes(tr.source_type);
            const isLinkRecord = tr.source_type === 'link';
            const isActivelyImporting = ACTIVE_IMPORT_STATUSES.includes(tr.import_status);
            const isTranscribing = ['PENDING_TRANSCRIPTION', 'TRANSCRIBING_MEDIA'].includes(tr.import_status);
            const isStalled =
              (isActivelyImporting || tr.evaluation_status === 'analyzing' || (tr.evaluation_status === 'pending' && (hasText || isLinkRecord || isTranscribing))) &&
              isTimestampStalled(tr.updated_at || tr.created_at);

            const evalBadgeVariant =
              tr.evaluation_status === 'evaluated'
                ? 'success'
                : tr.evaluation_status === 'failed'
                  ? 'danger'
                  : tr.evaluation_status === 'skipped'
                    ? 'neutral'
                    : 'warning';

            const evalBadgeLabel =
              tr.evaluation_status === 'pending'
                ? isTranscribing
                  ? 'Waiting STT'
                  : 'Queued'
                : tr.evaluation_status === 'analyzing'
                  ? 'Analyzing...'
                  : tr.evaluation_status === 'skipped'
                    ? 'Not Analyzed'
                    : tr.evaluation_status;

            return (
              <div key={tr.id} className="rounded-xl border border-border bg-card overflow-hidden">
                {/* Header */}
                <div className="flex flex-wrap items-start justify-between gap-3 p-4">
                  <div className="space-y-1 min-w-0 flex-1">
                    {tr.title && <p className="text-sm font-semibold text-foreground">{tr.title}</p>}
                    <div className="flex items-center gap-2 flex-wrap">
                      {tr.meeting_type && <Badge variant="info">{tr.meeting_type}</Badge>}
                      {tr.meeting_type &&
                        ![
                          'general',
                          'discovery',
                          'demo',
                          'follow-up',
                          'proposal discussion',
                          'closing discussion',
                          'handover to csm',
                        ].includes(tr.meeting_type.toLowerCase()) && (
                          <Badge variant="warning" className="text-xs">
                            ⚠️ Unsupported: using General
                          </Badge>
                        )}
                      <Badge variant="neutral">{TRANSCRIPT_SOURCES[tr.source_type] ?? tr.source_type}</Badge>

                      {/* Import / Transcription status badge */}
                      {tr.import_status &&
                        !['COMPLETED', 'TRANSCRIPT_IMPORTED'].includes(tr.import_status) && (
                          <Badge
                            variant={
                              tr.import_status === 'FAILED'
                                ? 'danger'
                                : tr.import_status === 'MEDIA_ARCHIVED'
                                  ? 'neutral'
                                  : 'warning'
                            }
                          >
                            {tr.import_status === 'FAILED'
                              ? isMediaRecord
                                ? 'Transcription Failed'
                                : 'Import Failed'
                              : tr.import_status === 'MEDIA_ARCHIVED'
                                ? 'Media Archived'
                                : tr.import_status === 'PENDING_TRANSCRIPTION'
                                  ? 'STT Queued'
                                  : tr.import_status === 'TRANSCRIBING_MEDIA'
                                    ? 'Transcribing...'
                                    : tr.import_status === 'PROCESSING_IN_LARK'
                                      ? 'Waiting Lark AI'
                                      : `Importing: ${tr.import_status}`}
                          </Badge>
                        )}

                      {/* Evaluation status badge */}
                      <Badge variant={evalBadgeVariant}>{evalBadgeLabel}</Badge>

                      {isStalled && (
                        <Badge variant="danger" className="gap-1">
                          <Clock className="h-3 w-3" />
                          Proses Lama / Stalled
                        </Badge>
                      )}

                      {tr.documents?.length > 0 && (
                        <Badge variant={tr.documents[0].generation_status === 'success' ? 'success' : 'neutral'}>
                          PDF: {tr.documents[0].generation_status}
                        </Badge>
                      )}
                      {tr.syncJobs?.length > 0 && (
                        <Badge
                          variant={
                            tr.syncJobs[0].status === 'success'
                              ? 'success'
                              : tr.syncJobs[0].status === 'failed'
                                ? 'danger'
                                : 'neutral'
                          }
                        >
                          Lark Sync: {tr.syncJobs[0].status}
                        </Badge>
                      )}
                      {tr.activity && (
                        <Badge variant="info" className="text-[10px]">
                          Linked: {tr.activity.activity_type}
                        </Badge>
                      )}
                    </div>
                    <p className="text-xs text-muted-foreground">
                      {new Date(tr.recorded_at ?? tr.created_at).toLocaleString()}
                      {tr.file_name ? ` · ${tr.file_name}` : ''}
                      {tr.file_size ? ` (${formatFileSize(tr.file_size)})` : ''}
                    </p>
                    {tr.evaluation_status === 'failed' && tr.import_error_message && hasText && (
                      <p className="mt-1.5 text-xs text-[var(--status-danger)] bg-[color-mix(in_oklch,var(--status-danger)_10%,transparent)] border border-[color-mix(in_oklch,var(--status-danger)_25%,transparent)] px-2.5 py-1.5 rounded-lg leading-relaxed">
                        <span className="font-semibold">AI Error:</span> {tr.import_error_message}
                      </p>
                    )}
                  </div>

                  {/* Action Buttons */}
                  <div className="flex shrink-0 flex-wrap items-center gap-1">
                    {/* Media play & download buttons when media file exists */}
                    {isMediaRecord && tr.file_path && (
                      <>
                        <Button
                          variant="outline"
                          size="xs"
                          onClick={() => handleLoadMedia(tr, 'play')}
                          disabled={loadingMediaId === tr.id}
                          title="Putar rekaman audio/video"
                        >
                          {loadingMediaId === tr.id ? (
                            <Loader2 className="h-3 w-3 animate-spin mr-1" />
                          ) : (
                            <Play className="h-3 w-3 mr-1" />
                          )}
                          Play
                        </Button>
                        <Button
                          variant="ghost"
                          size="xs"
                          onClick={() => handleLoadMedia(tr, 'download')}
                          disabled={loadingMediaId === tr.id}
                          title="Unduh file media"
                        >
                          <Download className="h-3 w-3" />
                        </Button>
                      </>
                    )}

                    {/* Edit / Paste transcript text button */}
                    {updateTranscriptMutation && (
                      <Button
                        variant="ghost"
                        size="xs"
                        onClick={() => openEditModal(tr)}
                        title={hasText ? 'Edit teks transkrip' : 'Tambahkan teks transkrip secara manual'}
                      >
                        <Pencil className="h-3 w-3 mr-1" />
                        {hasText ? 'Edit' : 'Tambah Teks'}
                      </Button>
                    )}

                    {/* Link or Media-STT importing/transcribing state when text is not ready yet */}
                    {(isLinkRecord || (isMediaRecord && tr.file_path)) && !hasText ? (
                      tr.import_status === 'FAILED' ? (
                        <Button
                          variant="outline"
                          size="xs"
                          onClick={() => retryImportTranscriptMutation?.mutate(tr.id)}
                          disabled={retryImportTranscriptMutation?.isPending}
                        >
                          {retryImportTranscriptMutation?.isPending ? (
                            <Loader2 className="h-3 w-3 animate-spin mr-1" />
                          ) : (
                            <RefreshCw className="h-3 w-3 mr-1" />
                          )}
                          {isMediaRecord ? 'Retry Transcribe' : 'Retry Import'}
                        </Button>
                      ) : isMediaRecord && tr.import_status === 'MEDIA_ARCHIVED' ? (
                        <Button
                          variant="outline"
                          size="xs"
                          onClick={() => retryImportTranscriptMutation?.mutate(tr.id)}
                          disabled={retryImportTranscriptMutation?.isPending}
                          title="Jalankan AI Speech-to-Text untuk file ini"
                        >
                          {retryImportTranscriptMutation?.isPending ? (
                            <Loader2 className="h-3 w-3 animate-spin mr-1" />
                          ) : (
                            <Mic className="h-3 w-3 mr-1" />
                          )}
                          Transcribe with AI
                        </Button>
                      ) : (
                        <div className="flex items-center gap-1">
                          <Button variant="outline" size="xs" disabled>
                            <Loader2 className="h-3 w-3 animate-spin mr-1" />
                            {isMediaRecord ? 'Transcribing...' : 'Importing...'}
                          </Button>
                          <Button
                            variant={isStalled ? 'outline' : 'ghost'}
                            size="xs"
                            title={isMediaRecord ? 'Ulangi AI Speech-to-Text jika macet' : 'Ulangi import jika macet'}
                            onClick={() => retryImportTranscriptMutation?.mutate(tr.id)}
                            disabled={retryImportTranscriptMutation?.isPending}
                          >
                            <RefreshCw className="h-3 w-3" />
                            {isStalled && <span className="ml-1">Retry</span>}
                          </Button>
                        </div>
                      )
                    ) : tr.evaluation_status !== 'evaluated' ? (
                      <Button
                        variant="outline"
                        size="xs"
                        onClick={() => {
                          setEvaluatingTranscriptId(tr.id);
                          evaluateTranscriptMutation.mutate(tr.id);
                        }}
                        disabled={
                          !hasText ||
                          (!isStalled &&
                            ((evaluateTranscriptMutation.isPending && evaluatingTranscriptId === tr.id) ||
                              tr.evaluation_status === 'analyzing' ||
                              tr.evaluation_status === 'pending'))
                        }
                        title={
                          !hasText
                            ? 'Tambahkan teks transkrip sebelum menjalankan analisa AI'
                            : isStalled
                              ? 'Proses terdeteksi lama — klik untuk menjalankan ulang analisa AI'
                              : tr.evaluation_status === 'pending'
                                ? 'Analisa AI sedang dalam antrean worker'
                                : undefined
                        }
                      >
                        {!isStalled &&
                        ((evaluateTranscriptMutation.isPending && evaluatingTranscriptId === tr.id) ||
                          tr.evaluation_status === 'analyzing' ||
                          tr.evaluation_status === 'pending') ? (
                          <Loader2 className="h-3 w-3 animate-spin mr-1" />
                        ) : (
                          <Sparkles className="h-3 w-3 mr-1" />
                        )}
                        {isStalled
                          ? 'Retry Analysis'
                          : (evaluateTranscriptMutation.isPending && evaluatingTranscriptId === tr.id) ||
                              tr.evaluation_status === 'analyzing'
                            ? 'Analysing...'
                            : tr.evaluation_status === 'pending'
                              ? 'AI Queued...'
                              : tr.evaluation_status === 'failed'
                                ? 'Retry Analysis'
                                : 'Analyse with AI'}
                      </Button>
                    ) : null}

                    {evaluation && (
                      <>
                        <Button
                          variant="outline"
                          size="xs"
                          onClick={() => {
                            setEvaluatingTranscriptId(tr.id);
                            evaluateTranscriptMutation.mutate(tr.id);
                          }}
                          disabled={
                            !hasText ||
                            (!isStalled &&
                              ((evaluateTranscriptMutation.isPending && evaluatingTranscriptId === tr.id) ||
                                tr.evaluation_status === 'analyzing'))
                          }
                          title="Re-run AI Analysis"
                        >
                          {!isStalled &&
                          ((evaluateTranscriptMutation.isPending && evaluatingTranscriptId === tr.id) ||
                            tr.evaluation_status === 'analyzing') ? (
                            <Loader2 className="h-3 w-3 animate-spin mr-1" />
                          ) : (
                            <RefreshCw className="h-3 w-3 mr-1" />
                          )}
                          {!isStalled &&
                          ((evaluateTranscriptMutation.isPending && evaluatingTranscriptId === tr.id) ||
                            tr.evaluation_status === 'analyzing')
                            ? 'Analysing...'
                            : 'Re-analyse'}
                        </Button>
                        <Button
                          variant="ghost"
                          size="xs"
                          onClick={() => setExpandedEvalId(isExpanded ? null : tr.id)}
                        >
                          <span className="flex items-center gap-1">
                            <span className="h-2 w-2 rounded-full bg-[var(--status-success)]"></span>
                            {isExpanded ? 'Hide' : 'View'} Image Analysis
                          </span>
                        </Button>

                        <Button
                          variant="ghost"
                          size="xs"
                          onClick={async (e) => {
                            e.preventDefault();
                            try {
                              const res = await apiFetch(`/transcripts/${tr.id}/meeting-summary/download`);
                              if (!res.ok) {
                                const err = await res.json().catch(() => ({}));
                                toast.fromError(
                                  err,
                                  'The PDF could not be opened. It may not have been generated yet.'
                                );
                                return;
                              }
                              const blob = await res.blob();
                              const url = window.URL.createObjectURL(blob);
                              setPdfPreviewUrl(url);
                              setShowPdfModal(true);
                            } catch {
                              toast.error('The PDF preview could not be loaded.');
                            }
                          }}
                        >
                          <span className="flex items-center gap-1 text-[var(--status-danger)] hover:opacity-80">
                            <FileDown className="h-3.5 w-3.5" />
                            View PDF Analysis
                          </span>
                        </Button>

                        {tr.lark_doc_url ? (
                          <Button
                            variant="ghost"
                            size="xs"
                            onClick={() => window.open(tr.lark_doc_url, '_blank')}
                          >
                            <span className="flex items-center gap-1 text-primary hover:opacity-80">
                              <LinkIcon className="h-3.5 w-3.5" />
                              View Lark Docs Link
                            </span>
                          </Button>
                        ) : (
                          <Button
                            variant="ghost"
                            size="xs"
                            disabled
                            title="Lark Doc has not been created or synced yet"
                          >
                            <span className="flex items-center gap-1 text-muted-foreground opacity-60">
                              <LinkIcon className="h-3.5 w-3.5" />
                              Lark Docs (Not Synced)
                            </span>
                          </Button>
                        )}

                        <Button
                          variant="ghost"
                          size="xs"
                          disabled={
                            generateMeetingSummaryPdfMutation.isPending && evaluatingTranscriptId === tr.id
                          }
                          onClick={() => {
                            setEvaluatingTranscriptId(tr.id);
                            generateMeetingSummaryPdfMutation.mutate({
                              transcriptId: tr.id,
                              evaluationId: evaluation.id,
                            });
                          }}
                          title="Regenerate summary PDF, render image, build Lark Docs, and push all attachments to Lark Base."
                        >
                          <span className="flex items-center gap-1 text-primary hover:opacity-80">
                            {generateMeetingSummaryPdfMutation.isPending && evaluatingTranscriptId === tr.id ? (
                              <Loader2 className="h-3.5 w-3.5 animate-spin" />
                            ) : (
                              <RefreshCw className="h-3.5 w-3.5" />
                            )}
                            Sync &amp; Push to Lark
                          </span>
                        </Button>
                      </>
                    )}
                    <button
                      onClick={() => deleteTranscriptMutation.mutate(tr.id)}
                      disabled={deleteTranscriptMutation.isPending}
                      className="rounded p-1 text-muted-foreground hover:bg-[color-mix(in_oklch,var(--status-danger)_10%,transparent)] hover:text-[var(--status-danger)]"
                      title="Delete transcript"
                    >
                      <Trash2 className="h-3.5 w-3.5" />
                    </button>
                  </div>
                </div>

                {/* Inline Media Player (when Play is clicked) */}
                {mediaPreviews[tr.id] && (
                  <div className="border-t border-border px-4 py-3 bg-muted/30">
                    {tr.source_type === 'video' ? (
                      <video
                        controls
                        className="w-full max-h-72 rounded-lg bg-black"
                        src={mediaPreviews[tr.id].url}
                      />
                    ) : (
                      <audio controls className="w-full" src={mediaPreviews[tr.id].url} />
                    )}
                  </div>
                )}

                {/* Transcript text preview / live progress */}
                <div className="border-t border-border px-4 py-3 bg-muted/20">
                  {hasText ? (
                    <p className="text-xs text-muted-foreground line-clamp-3 whitespace-pre-wrap">
                      {tr.transcript_text}
                    </p>
                  ) : tr.import_status === 'FAILED' ? (
                    <div className="flex items-start gap-1.5 text-xs text-[var(--status-danger)]">
                      <AlertCircle className="h-3.5 w-3.5 shrink-0 mt-0.5" />
                      <span>
                        {isMediaRecord ? 'Gagal mentranskrip media' : 'Gagal mengimpor transkrip'}
                        {tr.import_error_message ? `: ${tr.import_error_message}` : '.'}{' '}
                        Klik tombol &quot;{isMediaRecord ? 'Retry Transcribe' : 'Retry Import'}&quot; atau tambahkan teks secara manual.
                      </span>
                    </div>
                  ) : ACTIVE_IMPORT_STATUSES.includes(tr.import_status) ? (
                    <div className="flex items-start gap-1.5 text-xs text-[var(--status-warning)]">
                      <Loader2 className="h-3.5 w-3.5 animate-spin shrink-0 mt-0.5" />
                      <span>
                        {tr.import_status === 'VALIDATING_LINK' && 'Sedang memvalidasi tautan meeting Lark...'}
                        {tr.import_status === 'RESOLVING_RECORDING' && 'Sedang menghubungkan rekaman dan Lark Minutes...'}
                        {tr.import_status === 'EXPORTING_TRANSCRIPT' && 'Sedang mengekstrak teks transkrip dari Lark Minutes...'}
                        {tr.import_status === 'PROCESSING_IN_LARK' &&
                          (tr.import_error_message || 'Transkrip masih diproses oleh AI Lark. Akan dicoba ulang otomatis...')}
                        {tr.import_status === 'PENDING_TRANSCRIPTION' &&
                          'File media masuk antrean AI Speech-to-Text (AI Engine Leadsy)...'}
                        {tr.import_status === 'TRANSCRIBING_MEDIA' &&
                          'Sedang mentranskrip audio/video menggunakan AI Engine Leadsy...'}
                        {isStalled && ' (Terdeteksi berjalan lebih dari 3 menit — klik tombol Retry di kanan jika macet.)'}
                      </span>
                    </div>
                  ) : isLinkRecord ? (
                    <p className="text-xs text-muted-foreground">
                      Menunggu pengambilan transkrip dari tautan meeting Lark.
                    </p>
                  ) : tr.source_type === 'whatsapp' ? (
                    <p className="text-xs text-muted-foreground">
                      Percakapan WhatsApp tersimpan. Tambahkan teks atau file ekspor chat untuk dianalisis AI.
                    </p>
                  ) : (
                    <p className="text-xs text-muted-foreground">
                      File media tersimpan sebagai arsip rekaman. Klik &quot;Transcribe with AI&quot; untuk transkripsi otomatis atau &quot;Tambah Teks&quot; untuk input manual.
                    </p>
                  )}
                </div>

                {/* BANTC Extracted Preview */}
                {(tr.bantc_json || evaluation?.bantc_extracted) && (
                  <div className="border-t border-border px-4 py-3 bg-muted/10">
                    <div className="flex items-center justify-between mb-2">
                      <span className="text-[11px] font-semibold text-foreground/85 flex items-center gap-1.5">
                        <Target className="h-3.5 w-3.5 text-primary" />
                        Extracted Meeting BANTC Qualification:
                      </span>
                      <span className="text-[10px] text-muted-foreground">
                        Synchronized to Discovery Workspace
                      </span>
                    </div>
                    <div className="grid grid-cols-2 sm:grid-cols-5 gap-2 text-xs">
                      {(() => {
                        const b = tr.bantc_json || evaluation?.bantc_extracted || {};
                        return [
                          { label: 'Budget', val: b.budget, icon: '💰' },
                          { label: 'Authority', val: b.authority, icon: '👑' },
                          { label: 'Needs', val: b.needs, icon: '🎯' },
                          { label: 'Timeline', val: b.timeline, icon: '📅' },
                          { label: 'Competitor', val: b.competitor, icon: '⚔️' },
                        ].map((item) => (
                          <div key={item.label} className="p-2 rounded border border-border/60 bg-card">
                            <span className="text-[10px] text-muted-foreground font-semibold flex items-center gap-1">
                              <span>{item.icon}</span> {item.label}
                            </span>
                            <p
                              className="text-[11px] font-medium mt-0.5 line-clamp-2 text-foreground"
                              title={item.val || 'Not mentioned'}
                            >
                              {item.val || <span className="text-muted-foreground/50 italic">Not mentioned</span>}
                            </p>
                          </div>
                        ));
                      })()}
                    </div>
                  </div>
                )}

                {/* Evaluation result */}
                {isExpanded && evaluation && (
                  <div className="border-t border-border bg-[color-mix(in_oklch,var(--brand)_4%,transparent)] p-4 space-y-4">
                    <div className="flex items-center gap-2">
                      <Sparkles className="h-4 w-4 text-[var(--brand)]" />
                      <h4 className="font-semibold text-sm text-foreground">AI Transcript Analysis</h4>
                    </div>

                    <AnalysisReportDialog
                      open={isExpanded}
                      onOpenChange={(open: boolean) => setExpandedEvalId(open ? tr.id : null)}
                      transcript={tr}
                      lead={lead?.data}
                    />

                    {tr.syncJobs?.length > 0 && (
                      <div className="border-t border-border pt-4">
                        <p className="text-xs font-semibold uppercase tracking-wide text-muted-foreground mb-3">
                          Lark Base Sync Status
                        </p>
                        <div className="space-y-3">
                          {tr.syncJobs.map((job: any) => {
                            const isSuccess = job.status === 'success';
                            const isFailed = job.status === 'failed';
                            const responseStr = job.response_json || '{}';
                            let response: any = {};
                            try {
                              response = JSON.parse(responseStr);
                            } catch {
                              response = {};
                            }

                            return (
                              <div key={job.id} className="text-sm p-3 border rounded-lg bg-card shadow-sm">
                                <div className="flex items-center gap-2 mb-2">
                                  <Badge variant={isSuccess ? 'success' : isFailed ? 'danger' : 'warning'}>
                                    {job.sync_type} - {job.status}
                                  </Badge>
                                  <span className="text-xs text-muted-foreground">
                                    {new Date(job.created_at).toLocaleString()}
                                  </span>
                                </div>

                                {!isSuccess && job.error_message && (
                                  <p className="text-xs text-[var(--status-danger)] mt-2 font-medium">
                                    {job.error_message}
                                  </p>
                                )}
                                {response.action === 'skipped' && (
                                  <p className="text-xs text-muted-foreground mt-2 italic">
                                    Skipped: {response.reason}
                                  </p>
                                )}

                                {!isSuccess && !job.lark_record_id && (
                                  <p className="text-xs text-[var(--status-warning)] mt-2 italic">
                                    Warning: Missing Lark Record ID or Field Mappings. Ensure lead is synced first.
                                  </p>
                                )}

                                {response.payload && Object.keys(response.payload).length > 0 && (
                                  <div className="mt-3 bg-muted/30 p-2 rounded">
                                    <p className="text-[10px] font-bold text-muted-foreground mb-2 uppercase tracking-wider">
                                      Synced Fields Payload
                                    </p>
                                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-x-4 gap-y-2 text-xs">
                                      {Object.entries(response.payload).map(([k, v]) => (
                                        <div key={k} className="flex flex-col">
                                          <span className="font-semibold text-foreground/80">{k}</span>
                                          <span
                                            className="text-muted-foreground line-clamp-2"
                                            title={typeof v === 'object' ? JSON.stringify(v) : String(v)}
                                          >
                                            {typeof v === 'object' ? JSON.stringify(v) : String(v)}
                                          </span>
                                        </div>
                                      ))}
                                    </div>
                                  </div>
                                )}
                              </div>
                            );
                          })}
                        </div>
                      </div>
                    )}

                    <div className="mt-4 flex flex-wrap items-center justify-between gap-4 pt-4 border-t border-border">
                      <p className="text-[10px] text-muted-foreground">
                        Analysed {new Date(evaluation.evaluated_at ?? evaluation.created_at).toLocaleString()}
                      </p>
                      <div className="flex flex-wrap gap-2">
                        <Button
                          variant="outline"
                          size="sm"
                          disabled={generateMeetingSummaryPdfMutation.isPending}
                          onClick={() => {
                            setEvaluatingTranscriptId(tr.id);
                            generateMeetingSummaryPdfMutation.mutate({
                              transcriptId: tr.id,
                              evaluationId: evaluation.id,
                            });
                          }}
                        >
                          {generateMeetingSummaryPdfMutation.isPending &&
                          evaluatingTranscriptId === tr.id ? (
                            <Loader2 className="mr-2 h-4 w-4 animate-spin" />
                          ) : (
                            <Printer className="mr-2 h-4 w-4" />
                          )}
                          Generate Summary PDF
                        </Button>
                        <Button
                          variant="default"
                          size="sm"
                          onClick={async (e) => {
                            e.preventDefault();
                            try {
                              const res = await apiFetch(`/transcripts/${tr.id}/meeting-summary/download`);
                              if (!res.ok) {
                                const err = await res.json().catch(() => ({}));
                                toast.fromError(
                                  err,
                                  'The PDF could not be downloaded. It may not have been generated yet.'
                                );
                                return;
                              }
                              const blob = await res.blob();
                              const url = window.URL.createObjectURL(blob);
                              const a = document.createElement('a');
                              a.href = url;
                              let filename = 'meeting-summary.pdf';
                              const disposition = res.headers.get('Content-Disposition');
                              if (disposition && disposition.indexOf('attachment') !== -1) {
                                const matches = /filename[^;=\n]*=((['"]).*?\2|[^;\n]*)/.exec(disposition);
                                if (matches != null && matches[1]) {
                                  filename = matches[1].replace(/['"]/g, '');
                                }
                              }
                              a.download = filename;
                              document.body.appendChild(a);
                              a.click();
                              a.remove();
                              window.URL.revokeObjectURL(url);
                            } catch {
                              toast.error('The PDF could not be downloaded.');
                            }
                          }}
                        >
                          <FileDown className="mr-2 h-4 w-4" />
                          Download PDF
                        </Button>
                      </div>
                    </div>
                  </div>
                )}
              </div>
            );
          })}
        </div>
      )}

      {/* Edit / Add Transcript Text Modal */}
      <Modal
        open={Boolean(editingTranscript)}
        onOpenChange={(open) => !open && setEditingTranscript(null)}
        title={editingTranscript?.transcript_text?.trim() ? 'Edit Meeting Transcript' : 'Tambahkan Teks Transkrip'}
        description="Perbarui judul, tipe meeting, atau tempelkan teks transkrip secara manual untuk dianalisa AI."
        size="lg"
        footer={
          <>
            <Button variant="outline" onClick={() => setEditingTranscript(null)}>
              Batal
            </Button>
            <Button
              variant="outline"
              onClick={() => handleSaveEdit(false)}
              disabled={updateTranscriptMutation?.isPending}
            >
              Simpan Saja
            </Button>
            <Button
              onClick={() => handleSaveEdit(true)}
              disabled={updateTranscriptMutation?.isPending || !editText.trim()}
            >
              {updateTranscriptMutation?.isPending ? (
                <Loader2 className="h-3.5 w-3.5 animate-spin mr-1.5" />
              ) : (
                <Sparkles className="h-3.5 w-3.5 mr-1.5" />
              )}
              Simpan &amp; Analisa AI
            </Button>
          </>
        }
      >
        <div className="space-y-4">
          <div className="grid gap-3 sm:grid-cols-2">
            <div>
              <label className="mb-1.5 block text-xs font-medium text-muted-foreground">Title</label>
              <Input value={editTitle} onChange={(e) => setEditTitle(e.target.value)} placeholder="Meeting title" />
            </div>
            <div>
              <label className="mb-1.5 block text-xs font-medium text-muted-foreground">Meeting Type</label>
              <Select value={editMeetingType} onChange={(e) => setEditMeetingType(e.target.value)}>
                <option value="General">General</option>
                <option value="Discovery">Discovery</option>
                <option value="Demo">Demo</option>
                <option value="Follow-up">Follow-up</option>
                <option value="Proposal Discussion">Proposal Discussion</option>
                <option value="Closing Discussion">Closing Discussion</option>
                <option value="Handover to CSM">Handover to CSM</option>
              </Select>
            </div>
          </div>
          <div>
            <label className="mb-1.5 block text-xs font-medium text-muted-foreground">Transcript Text</label>
            <textarea
              value={editText}
              onChange={(e) => setEditText(e.target.value)}
              rows={12}
              placeholder="Tempelkan atau edit isi transkrip percakapan meeting di sini..."
              className="min-h-[240px] w-full rounded-xl border border-input bg-background px-3 py-2.5 text-sm text-foreground shadow-xs outline-none transition placeholder:text-muted-foreground focus-visible:border-[var(--brand)] focus-visible:ring-3 focus-visible:ring-[color:var(--brand)]/15"
            />
          </div>
        </div>
      </Modal>
    </div>
  );
}
