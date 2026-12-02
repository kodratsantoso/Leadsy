<?php

namespace App\Jobs;

use App\Models\LeadTranscript;
use App\Models\LarkIntegration;
use App\Services\Lark\LarkMeetingService;
use App\Services\Lark\LarkMeetingUrlParser;
use App\Services\AuditService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ImportLarkMeetingTranscriptJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 6;
    public $timeout = 120;
    public $backoff = [10, 30, 60];

    protected $transcriptId;

    /**
     * Create a new job instance.
     */
    public function __construct(int $transcriptId)
    {
        $this->transcriptId = $transcriptId;
        $this->onQueue('intelligence');
        $this->afterCommit();
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $transcript = LeadTranscript::with('lead')->find($this->transcriptId);
        if (!$transcript) {
            Log::warning('ImportLarkMeetingTranscriptJob: transcript record not found yet, retrying', ['transcript_id' => $this->transcriptId]);
            throw new \RuntimeException("Transcript ID {$this->transcriptId} not found");
        }

        $lead = $transcript->lead;
        if (!$lead) {
            $this->failImport($transcript, 'LEAD_NOT_FOUND', 'Associated lead record not found.');
            return;
        }

        try {
            // 1. Resolve Integration
            $integration = LarkIntegration::where('tenant_id', $lead->tenant_id)->where('is_active', true)->first();
            if (!$integration) {
                // Fallback to any active integration if tenant_id matches global
                $integration = LarkIntegration::where('is_active', true)->first();
            }
            if (!$integration) {
                $this->failImport($transcript, 'LARK_INTEGRATION_NOT_CONFIGURED', 'Lark integration has not been configured or is inactive.');
                return;
            }

            $larkService = new LarkMeetingService($integration);

            // 2. Parse URL
            $url = $transcript->source_url;
            $parsed = LarkMeetingUrlParser::parse($url);

            if (!$parsed['valid']) {
                $this->failImport($transcript, $parsed['error'], 'The provided URL is not a valid Lark meeting link.');
                return;
            }

            $minuteToken = null;
            $meetingId = null;

            // 3. Resolve Minute Token
            $transcript->update(['import_status' => 'RESOLVING_RECORDING']);

            if ($parsed['type'] === 'minuteToken') {
                $minuteToken = $parsed['id'];
            } elseif ($parsed['type'] === 'meetingId') {
                $meetingId = $parsed['id'];
                
                // Application-level duplicate check for meetingId (only if other record has actual transcript text)
                $existing = LeadTranscript::where('meeting_id', $meetingId)
                    ->where('id', '!=', $transcript->id)
                    ->whereHas('lead', function($q) use ($lead) {
                        $q->where('tenant_id', $lead->tenant_id);
                    })
                    ->whereNotNull('transcript_text')
                    ->where('transcript_text', '!=', '')
                    ->first();
                
                if ($existing) {
                    $this->failImport($transcript, 'TRANSCRIPT_ALREADY_IMPORTED', 'This meeting transcript has already been imported on lead: ' . $existing->lead_id);
                    return;
                }

                $recordingInfo = $larkService->getMeetingRecording($meetingId);
                $recordingUrl = $recordingInfo['recording']['url'] ?? $recordingInfo['url'] ?? null;
                if (!$recordingInfo || empty($recordingUrl)) {
                    $this->failImport($transcript, 'LARK_RECORDING_NOT_AVAILABLE', 'No recording or minutes is available for this meeting in Lark. Ensure cloud recording has finished processing.');
                    return;
                }

                // URL from recording info is usually a minutes URL
                $transcript->update([
                    'meeting_id' => $meetingId,
                    'recording_url' => $recordingUrl
                ]);
                
                // Extract minute token from recording url
                $parsedRec = LarkMeetingUrlParser::parse($recordingUrl);
                if ($parsedRec['type'] === 'minuteToken') {
                    $minuteToken = $parsedRec['id'];
                } else {
                    $this->failImport($transcript, 'LARK_MINUTES_URL_NOT_FOUND', 'Lark Minutes could not be resolved from meeting recording URL.');
                    return;
                }
            }

            // 4. Validate duplicate by Minute Token (only if other record has actual transcript text)
            $transcript->update(['minute_token' => $minuteToken]);
            
            $existingByToken = LeadTranscript::where('minute_token', $minuteToken)
                ->where('id', '!=', $transcript->id)
                ->whereHas('lead', function($q) use ($lead) {
                    $q->where('tenant_id', $lead->tenant_id);
                })
                ->whereNotNull('transcript_text')
                ->where('transcript_text', '!=', '')
                ->first();
                
            if ($existingByToken) {
                $this->failImport($transcript, 'TRANSCRIPT_ALREADY_IMPORTED', 'This meeting transcript has already been imported on lead: ' . $existingByToken->lead_id);
                return;
            }

            // 5. Export Transcript
            $transcript->update(['import_status' => 'EXPORTING_TRANSCRIPT']);
            
            try {
                $transcriptText = $larkService->exportTranscript($minuteToken);
            } catch (\Throwable $e) {
                $errCode = (int) $e->getCode();
                $errMsg = $e->getMessage();

                if ($errCode === 2091003 || str_contains($errMsg, '2091003')) {
                    if ($this->attempts() < 5) {
                        $transcript->update([
                            'import_status' => 'PROCESSING_IN_LARK',
                            'import_error_message' => 'Transkrip masih diproses oleh AI Lark. Sistem akan mencoba ulang otomatis dalam 60 detik (percobaan ' . $this->attempts() . '/4)...',
                        ]);
                        $this->release(60);
                        return;
                    }
                    $this->failImport($transcript, 'LARK_MINUTES_NOT_READY', 'Transkrip Lark Minutes masih belum selesai diproses di sisi Lark setelah beberapa kali percobaan. Silakan klik "Retry Import" beberapa menit lagi.');
                    return;
                }

                if ($errCode === 2091002 || str_contains($errMsg, '2091002')) {
                    $this->failImport($transcript, 'LARK_MINUTES_NOT_FOUND', 'Lark Minutes tidak ditemukan atau App/Bot belum diberi akses melihat file Minutes ini. Pastikan link benar dan Minutes sudah dibagikan ke organisasi / Leadsy App.');
                    return;
                }

                if ($errCode === 2091004 || str_contains($errMsg, '2091004')) {
                    $this->failImport($transcript, 'LARK_MINUTES_DELETED', 'File Lark Minutes ini sudah dihapus di Lark.');
                    return;
                }

                if (in_array($errCode, [403, 99991672, 2091005], true) || stripos($errMsg, 'permission') !== false || stripos($errMsg, 'no authority') !== false || stripos($errMsg, '99991672') !== false) {
                    $this->failImport($transcript, 'LARK_PERMISSION_DENIED', 'Akses ditolak oleh Lark API. Pastikan Leadsy Lark App memiliki scope "minutes:minutes.transcript:export" dan rekaman Minutes dapat diakses oleh organisasi/App. Detail: ' . $errMsg);
                    return;
                }

                throw $e;
            }
            
            if (!$transcriptText || trim($transcriptText) === '') {
                $this->failImport($transcript, 'LARK_TRANSCRIPT_EMPTY', 'The exported meeting transcript is empty.');
                return;
            }

            $hash = hash('sha256', $transcriptText);

            $transcript->update([
                'transcript_text' => $transcriptText,
                'transcript_hash' => $hash,
                'import_status' => 'TRANSCRIPT_IMPORTED',
                'import_error_code' => null,
                'import_error_message' => null,
                'imported_at' => now(),
            ]);

            AuditService::log('import_transcript', 'lead_transcripts', $transcript, null, [
                'source_type' => 'meeting',
                'fetch_source' => 'lark_link',
                'minute_token' => $minuteToken
            ]);

            // 6. Trigger Comprehensive AI Analysis & Post-Processing Pipeline
            $transcript->update([
                'evaluation_status' => 'analyzing'
            ]);
            
            \Illuminate\Support\Facades\Bus::chain([
                new \App\Jobs\AnalyzeTranscriptJob($transcript->id),
                new \App\Jobs\SyncTranscriptAnalysisToLarkBaseJob($transcript->id),
                new \App\Jobs\GenerateMeetingSummaryPdfJob($transcript->id),
                new \App\Jobs\SyncMeetingSummaryPdfToLarkBaseJob($transcript->id),
            ])->dispatch();

        } catch (\Throwable $e) {
            Log::error('ImportLarkMeetingTranscriptJob failed', [
                'transcript_id' => $this->transcriptId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            $this->failImport($transcript, 'LARK_PROVIDER_ERROR', 'An unexpected error occurred during import: ' . $e->getMessage());
        }
    }

    /**
     * Guarantee stalled/timed-out jobs never leave transcripts stuck in an importing state.
     */
    public function failed(?\Throwable $exception): void
    {
        $transcript = LeadTranscript::find($this->transcriptId);
        if (!$transcript) {
            return;
        }

        if (!in_array($transcript->import_status, ['TRANSCRIPT_IMPORTED', 'COMPLETED', 'FAILED'], true)) {
            $message = $exception
                ? 'Proses import Lark terhenti karena timeout atau melebihi batas percobaan: ' . $exception->getMessage()
                : 'Proses import Lark terhenti secara tidak terduga. Silakan klik Retry Import.';

            $this->failImport($transcript, 'LARK_IMPORT_TIMEOUT', $message);
        }
    }

    protected function failImport(LeadTranscript $transcript, string $code, string $message): void
    {
        $transcript->update([
            'import_status' => 'FAILED',
            'import_error_code' => $code,
            'import_error_message' => $message,
            'evaluation_status' => 'failed'
        ]);
        
        AuditService::log('import_transcript_failed', 'lead_transcripts', $transcript, null, [
            'error_code' => $code,
            'error_message' => $message,
        ]);
    }
}
