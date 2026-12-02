<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\AnalyzeTranscriptJob;
use App\Jobs\GenerateMeetingSummaryPdfJob;
use App\Jobs\ImportLarkMeetingTranscriptJob;
use App\Jobs\SyncMeetingSummaryPdfToLarkBaseJob;
use App\Jobs\SyncTranscriptAnalysisToLarkBaseJob;
use App\Jobs\TranscribeMediaTranscriptJob;
use App\Models\LarkIntegration;
use App\Models\Lead;
use App\Models\LeadTranscript;
use App\Services\AuditService;
use App\Services\Lark\LarkMeetingUrlParser;
use App\Services\Sales\TranscriptFileExtractorService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Meeting transcripts and their AI evaluations for a lead.
 */
class LeadTranscriptController extends Controller
{
    public function __construct(
        private TranscriptFileExtractorService $fileExtractor
    ) {}

    /** GET /api/leads/{lead}/transcripts */
    public function getTranscripts(Lead $lead): JsonResponse
    {
        $transcripts = $lead->transcripts()
            ->with(['activity:id,activity_type,activity_date,description', 'documents', 'syncJobs'])
            ->orderByDesc('recorded_at')
            ->paginate(50);

        return response()->json($transcripts);
    }

    /** POST /api/leads/{lead}/transcripts */
    public function storeTranscript(Request $request, Lead $lead): JsonResponse
    {
        $data = $request->validate([
            'title' => 'nullable|string|max:255',
            'activity_id' => 'nullable|integer|exists:lead_activities,id',
            'source_type' => 'required|in:whatsapp,meeting,manual,call,audio,video,file,transcript,link',
            'transcript_text' => 'nullable|string',
            'transcript_file' => 'nullable|file|max:65536|extensions:txt,vtt,srt,docx,pdf,zip,mp3,wav,m4a,ogg,aac,flac,opus,amr,mp4,mov,webm,mkv',
            'source_id' => 'nullable|integer',
            'recorded_at' => 'nullable|date',
            'meeting_type' => 'nullable|string|max:100',
            'analyze_after_save' => 'nullable|boolean',
            'auto_transcribe' => 'nullable|boolean',
        ]);

        if (! empty($data['activity_id']) && ! $lead->activities()->whereKey($data['activity_id'])->exists()) {
            abort(422, 'Selected activity does not belong to this lead.');
        }

        $analyzeAfterSave = $request->has('analyze_after_save')
            ? $request->boolean('analyze_after_save')
            : true;
        $autoTranscribe = $request->has('auto_transcribe')
            ? $request->boolean('auto_transcribe')
            : true;

        $filePath = null;
        $fileName = null;
        $fileMime = null;
        $fileSize = null;
        $isMediaFile = false;
        $transcriptText = $this->fileExtractor->normalizePlainText((string) ($data['transcript_text'] ?? ''));

        if ($request->hasFile('transcript_file')) {
            $file = $request->file('transcript_file');
            $extension = strtolower($file->getClientOriginalExtension());
            $filePath = $file->store('lead-transcripts', 'public');
            $fileName = $file->getClientOriginalName();
            $fileMime = $file->getMimeType();
            $fileSize = $file->getSize();

            if (in_array($extension, TranscriptFileExtractorService::TEXT_EXTENSIONS, true)) {
                $extractedText = $this->fileExtractor->extractFromUploadedFile($file);
                if ($extractedText !== null) {
                    $transcriptText = trim($transcriptText ? "{$transcriptText}\n\n{$extractedText}" : $extractedText);
                } elseif (! $transcriptText) {
                    Storage::disk('public')->delete($filePath);
                    abort(422, 'File dokumen/transkrip kosong atau tidak berisi teks yang dapat dibaca. Pastikan file tidak kosong atau terproteksi password.');
                }
            } elseif (
                in_array($extension, TranscriptFileExtractorService::AUDIO_EXTENSIONS, true)
                || in_array($extension, TranscriptFileExtractorService::VIDEO_EXTENSIONS, true)
            ) {
                $isMediaFile = true;
            }
        }

        if (! $transcriptText && ! $filePath) {
            abort(422, 'Transcript text or a transcript file is required.');
        }

        $sourceType = $data['source_type'];
        $isMediaSource = $isMediaFile || in_array($sourceType, ['audio', 'video'], true);
        $shouldTranscribeMedia = $isMediaSource && $filePath && ! $transcriptText && $autoTranscribe;

        if ($shouldTranscribeMedia) {
            $importStatus = 'PENDING_TRANSCRIPTION';
            $evaluationStatus = 'pending';
        } elseif ($isMediaSource && ! $transcriptText) {
            $importStatus = 'MEDIA_ARCHIVED';
            $evaluationStatus = 'skipped';
        } elseif ($sourceType === 'link') {
            $importStatus = 'PENDING';
            $evaluationStatus = 'pending';
        } else {
            $importStatus = 'TRANSCRIPT_IMPORTED';
            $evaluationStatus = ($transcriptText && $analyzeAfterSave) ? 'pending' : 'skipped';
        }

        $transcript = $lead->transcripts()->create([
            'activity_id' => $data['activity_id'] ?? null,
            'title' => $data['title'] ?? ($fileName ? pathinfo($fileName, PATHINFO_FILENAME) : null),
            'source_type' => $sourceType,
            'transcript_text' => $transcriptText,
            'transcript_hash' => $transcriptText ? hash('sha256', $transcriptText) : null,
            'source_id' => $data['source_id'] ?? null,
            'file_path' => $filePath,
            'file_name' => $fileName,
            'file_mime' => $fileMime,
            'file_size' => $fileSize,
            'recorded_at' => $data['recorded_at'] ?? now(),
            'evaluation_status' => $evaluationStatus,
            'import_status' => $importStatus,
            'imported_at' => $transcriptText ? now() : null,
            'meeting_type' => $data['meeting_type'] ?? 'General',
        ]);

        AuditService::log('create_transcript', 'lead_transcripts', $transcript, null, [
            'source_type' => $sourceType,
            'auto_transcribe' => $shouldTranscribeMedia,
            'analyze_after_save' => $analyzeAfterSave,
        ]);

        if ($shouldTranscribeMedia) {
            TranscribeMediaTranscriptJob::dispatch($transcript->id, $analyzeAfterSave);
        } elseif (! empty($transcriptText) && $analyzeAfterSave) {
            $this->dispatchAnalysisPipeline($transcript->id);
        }

        return response()->json(['data' => $transcript->load('activity:id,activity_type,activity_date,description')], 201);
    }

    /** PUT /api/leads/{lead}/transcripts/{transcript} */
    public function updateTranscript(Request $request, Lead $lead, $transcriptId): JsonResponse
    {
        $transcript = $lead->transcripts()->findOrFail($transcriptId);

        $data = $request->validate([
            'title' => 'nullable|string|max:255',
            'recorded_at' => 'nullable|date',
            'meeting_type' => 'nullable|string|max:100',
            'transcript_text' => 'nullable|string',
            'analyze_after_save' => 'nullable|boolean',
        ]);

        $updateData = [];
        if (array_key_exists('title', $data)) {
            $updateData['title'] = $data['title'];
        }
        if (array_key_exists('recorded_at', $data)) {
            $updateData['recorded_at'] = $data['recorded_at'] ? Carbon::parse($data['recorded_at']) : null;
        }
        if (array_key_exists('meeting_type', $data)) {
            $updateData['meeting_type'] = $data['meeting_type'];
        }
        if (array_key_exists('transcript_text', $data)) {
            $cleanText = $this->fileExtractor->normalizePlainText((string) ($data['transcript_text'] ?? ''));
            $updateData['transcript_text'] = $cleanText;
            $updateData['transcript_hash'] = $cleanText ? hash('sha256', $cleanText) : null;
            if ($cleanText && in_array($transcript->import_status, ['MEDIA_ARCHIVED', 'FAILED', 'PENDING'], true)) {
                $updateData['import_status'] = 'TRANSCRIPT_IMPORTED';
                $updateData['import_error_code'] = null;
                $updateData['import_error_message'] = null;
                $updateData['imported_at'] = now();
            }
        }

        $shouldAnalyze = $request->boolean('analyze_after_save', false)
            && ! empty($updateData['transcript_text'] ?? $transcript->transcript_text);

        if ($shouldAnalyze) {
            $updateData['evaluation_status'] = 'pending';
            $updateData['import_error_message'] = null;
        }

        $transcript->update($updateData);

        if ($shouldAnalyze) {
            $this->dispatchAnalysisPipeline($transcript->id);
        }

        AuditService::log('update_transcript', 'lead_transcripts', $transcript, null, $updateData);

        return response()->json(['data' => $transcript->fresh(['activity:id,activity_type,activity_date,description', 'documents', 'syncJobs'])]);
    }

    /** POST /api/leads/{lead}/transcripts/fetch-link */
    public function fetchTranscriptFromLink(Request $request, Lead $lead): JsonResponse
    {
        $data = $request->validate([
            'meeting_link' => 'required|url',
            'title' => 'nullable|string|max:255',
            'meeting_type' => 'nullable|string|max:100',
            'activity_id' => 'nullable|integer',
            'recorded_at' => 'nullable|date',
        ]);

        $url = trim($data['meeting_link']);

        $integration = LarkIntegration::where('tenant_id', $lead->tenant_id)->where('is_active', true)->first();
        if (! $integration) {
            abort(400, 'No active Lark integration found for this tenant.');
        }

        // Validate URL immediately before updating lead or creating records
        $parsed = LarkMeetingUrlParser::parse($url);
        if (! $parsed['valid']) {
            $reason = match ($parsed['error']) {
                'UNSUPPORTED_LARK_HOST' => 'URL tidak didukung. Fitur Link saat ini khusus untuk tautan Lark Minutes / Lark Meeting (*.larksuite.com, *.larkoffice.com, *.feishu.cn).',
                'MEETING_ID_NOT_FOUND' => 'Token Lark Minutes atau Meeting ID tidak ditemukan di URL tersebut. Pastikan Anda menyalin tautan Lark Minutes (/minutes/...) atau link meeting Lark.',
                default => 'Invalid Lark Meeting URL.',
            };
            abort(400, $reason);
        }

        // Use updateQuietly so LeadObserver does not fire a competing duplicate import job
        if (! $lead->meeting_link) {
            $lead->updateQuietly(['meeting_link' => $url]);
        }

        $meetingId = $parsed['type'] === 'meetingId' ? $parsed['id'] : null;
        $minuteToken = $parsed['type'] === 'minuteToken' ? $parsed['id'] : null;

        // Application-level duplicate check for meetingId or minuteToken
        if ($meetingId) {
            $existing = LeadTranscript::where('meeting_id', $meetingId)
                ->whereHas('lead', function ($q) use ($lead) {
                    $q->where('tenant_id', $lead->tenant_id);
                })->first();

            if ($existing) {
                if ($existing->lead_id === $lead->id && empty($existing->transcript_text)) {
                    $existing->update([
                        'title' => ! empty($data['title']) ? $data['title'] : $existing->title,
                        'meeting_type' => ! empty($data['meeting_type']) ? $data['meeting_type'] : $existing->meeting_type,
                        'activity_id' => ! empty($data['activity_id']) ? $data['activity_id'] : $existing->activity_id,
                        'source_url' => $url,
                        'import_status' => 'VALIDATING_LINK',
                        'import_error_code' => null,
                        'import_error_message' => null,
                        'evaluation_status' => 'pending',
                    ]);
                    ImportLarkMeetingTranscriptJob::dispatch($existing->id);

                    return response()->json([
                        'data' => $existing->load('activity:id,activity_type,activity_date,description'),
                        'message' => 'Transcript import restarted successfully.',
                    ], 200);
                }

                return response()->json([
                    'message' => 'Transcript already imported on lead: ' . $existing->lead_id,
                    'duplicate' => true,
                    'existing_id' => $existing->id,
                    'lead_id' => $existing->lead_id,
                ], 409);
            }
        } elseif ($minuteToken) {
            $existing = LeadTranscript::where('minute_token', $minuteToken)
                ->whereHas('lead', function ($q) use ($lead) {
                    $q->where('tenant_id', $lead->tenant_id);
                })->first();

            if ($existing) {
                if ($existing->lead_id === $lead->id && empty($existing->transcript_text)) {
                    $existing->update([
                        'title' => ! empty($data['title']) ? $data['title'] : $existing->title,
                        'meeting_type' => ! empty($data['meeting_type']) ? $data['meeting_type'] : $existing->meeting_type,
                        'activity_id' => ! empty($data['activity_id']) ? $data['activity_id'] : $existing->activity_id,
                        'source_url' => $url,
                        'import_status' => 'VALIDATING_LINK',
                        'import_error_code' => null,
                        'import_error_message' => null,
                        'evaluation_status' => 'pending',
                    ]);
                    ImportLarkMeetingTranscriptJob::dispatch($existing->id);

                    return response()->json([
                        'data' => $existing->load('activity:id,activity_type,activity_date,description'),
                        'message' => 'Transcript import restarted successfully.',
                    ], 200);
                }

                return response()->json([
                    'message' => 'Transcript already imported on lead: ' . $existing->lead_id,
                    'duplicate' => true,
                    'existing_id' => $existing->id,
                    'lead_id' => $existing->lead_id,
                ], 409);
            }
        }

        // Create pending transcript with metadata and identifiers preserved upfront
        $transcript = $lead->transcripts()->create([
            'title' => ! empty($data['title']) ? $data['title'] : 'Lark Meeting Transcript',
            'meeting_type' => ! empty($data['meeting_type']) ? $data['meeting_type'] : 'General',
            'activity_id' => ! empty($data['activity_id']) ? $data['activity_id'] : null,
            'meeting_id' => $meetingId,
            'minute_token' => $minuteToken,
            'source_type' => 'link',
            'source_provider' => 'LARK',
            'source_url' => $url,
            'transcript_text' => '',
            'recorded_at' => ! empty($data['recorded_at']) ? Carbon::parse($data['recorded_at']) : now(),
            'evaluation_status' => 'pending',
            'import_status' => 'VALIDATING_LINK',
        ]);

        AuditService::log('create_transcript', 'lead_transcripts', $transcript, null, [
            'source_type' => 'link',
            'fetch_source' => 'lark_link',
            'meeting_type' => $transcript->meeting_type,
        ]);

        ImportLarkMeetingTranscriptJob::dispatch($transcript->id);

        return response()->json([
            'data' => $transcript->load('activity:id,activity_type,activity_date,description'),
            'message' => 'Transcript import job started successfully.',
        ], 201);
    }

    /** DELETE /api/leads/{lead}/transcripts/{transcript} */
    public function deleteTranscript(Lead $lead, $transcriptId): JsonResponse
    {
        $transcript = $lead->transcripts()->findOrFail($transcriptId);
        if ($transcript->file_path) {
            Storage::disk('public')->delete($transcript->file_path);
        }
        $transcript->delete();

        AuditService::log('delete_transcript', 'lead_transcripts', $transcript, $transcript->toArray());

        return response()->json(['message' => 'Transcript deleted']);
    }

    /** POST /api/leads/{lead}/transcripts/{transcript}/evaluate */
    public function evaluateTranscript(Lead $lead, $transcriptId): JsonResponse
    {
        $transcript = $lead->transcripts()->findOrFail($transcriptId);

        if (! trim((string) $transcript->transcript_text)) {
            return response()->json([
                'message' => 'This transcript has no text content yet. Add/paste transcript text or transcribe the media file before running AI analysis.',
            ], 422);
        }

        $transcript->update([
            'evaluation_status' => 'pending',
            'import_error_message' => null,
        ]);

        $this->dispatchAnalysisPipeline($transcript->id);

        return response()->json(['message' => 'Evaluation queued', 'data' => $transcript->fresh()], 202);
    }

    /** POST /api/leads/{lead}/transcripts/{transcript}/retry-import */
    public function retryImportTranscript(Lead $lead, $transcriptId): JsonResponse
    {
        $transcript = $lead->transcripts()->findOrFail($transcriptId);

        // Support retrying AI Speech-to-Text for audio/video uploads
        if (in_array($transcript->source_type, ['audio', 'video'], true) && ! empty($transcript->file_path)) {
            $transcript->update([
                'import_status' => 'PENDING_TRANSCRIPTION',
                'import_error_code' => null,
                'import_error_message' => null,
                'evaluation_status' => 'pending',
            ]);

            TranscribeMediaTranscriptJob::dispatch($transcript->id, true);

            return response()->json([
                'data' => $transcript->load('activity:id,activity_type,activity_date,description'),
                'message' => 'AI Speech-to-Text transcription restarted successfully.',
            ], 200);
        }

        if ($transcript->source_type !== 'link' && empty($transcript->source_url)) {
            return response()->json([
                'message' => 'Only link-sourced or audio/video transcripts can be re-imported/re-transcribed.',
            ], 422);
        }

        $transcript->update([
            'import_status' => 'VALIDATING_LINK',
            'import_error_code' => null,
            'import_error_message' => null,
            'evaluation_status' => 'pending',
        ]);

        ImportLarkMeetingTranscriptJob::dispatch($transcript->id);

        return response()->json([
            'data' => $transcript->load('activity:id,activity_type,activity_date,description'),
            'message' => 'Transcript import restarted successfully.',
        ], 200);
    }

    /** GET /api/leads/{lead}/transcripts/{transcript}/media */
    public function downloadMedia(Lead $lead, $transcriptId): StreamedResponse|JsonResponse
    {
        $transcript = $lead->transcripts()->findOrFail($transcriptId);

        if (empty($transcript->file_path) || ! Storage::disk('public')->exists($transcript->file_path)) {
            return response()->json(['message' => 'Media file not found on storage.'], 404);
        }

        $mime = $transcript->file_mime ?: Storage::disk('public')->mimeType($transcript->file_path) ?: 'application/octet-stream';
        $filename = $transcript->file_name ?: basename($transcript->file_path);

        return Storage::disk('public')->response($transcript->file_path, $filename, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline; filename="' . addslashes($filename) . '"',
        ]);
    }

    /**
     * GET /api/transcripts/{transcript}/media-stream (Signed internal route for multi-pod K3s worker)
     */
    public function streamMediaSigned($transcriptId): StreamedResponse|JsonResponse
    {
        $transcript = LeadTranscript::findOrFail($transcriptId);

        if (empty($transcript->file_path) || ! Storage::disk('public')->exists($transcript->file_path)) {
            return response()->json(['message' => 'Media file not found.'], 404);
        }

        $mime = $transcript->file_mime ?: 'application/octet-stream';

        return Storage::disk('public')->response($transcript->file_path, $transcript->file_name ?: basename($transcript->file_path), [
            'Content-Type' => $mime,
        ]);
    }

    /** GET /api/leads/{lead}/evaluations */
    public function getEvaluations(Lead $lead): JsonResponse
    {
        $evaluations = $lead->aiEvaluations()
            ->orderByDesc('evaluated_at')
            ->paginate(50);

        return response()->json($evaluations);
    }

    private function dispatchAnalysisPipeline(int $transcriptId): void
    {
        Bus::chain([
            new AnalyzeTranscriptJob($transcriptId),
            new SyncTranscriptAnalysisToLarkBaseJob($transcriptId),
            new GenerateMeetingSummaryPdfJob($transcriptId),
            new SyncMeetingSummaryPdfToLarkBaseJob($transcriptId),
        ])->dispatch();
    }
}
