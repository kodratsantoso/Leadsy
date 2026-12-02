<?php

namespace App\Jobs;

use App\Models\LeadTranscript;
use App\Services\AI\AiSpeechToTextService;
use App\Services\AuditService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

class TranscribeMediaTranscriptJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 2;
    public $timeout = 240;
    public $backoff = [15, 45];

    public function __construct(
        public int $transcriptId,
        public bool $analyzeAfterSave = true
    ) {
        $this->onQueue('intelligence');
        $this->afterCommit();
    }

    public function handle(AiSpeechToTextService $sttService): void
    {
        $transcript = LeadTranscript::with('lead')->find($this->transcriptId);
        if (! $transcript || ! $transcript->lead) {
            Log::warning("TranscribeMediaTranscriptJob aborted: transcript {$this->transcriptId} or lead not found.");

            return;
        }

        if (empty($transcript->file_path)) {
            $this->markFailed($transcript, 'MEDIA_FILE_MISSING', 'File audio/video tidak ditemukan pada record transkrip.');

            return;
        }

        $transcript->update([
            'import_status' => 'TRANSCRIBING_MEDIA',
            'import_error_code' => null,
            'import_error_message' => null,
        ]);

        $tempFilePath = null;

        try {
            $localFilePath = $this->resolveReadableMediaPath($transcript, $tempFilePath);
            if (! $localFilePath) {
                $this->markFailed(
                    $transcript,
                    'MEDIA_FILE_UNREACHABLE',
                    'File audio/video tidak dapat diakses oleh worker. Silakan unggah ulang file atau tambahkan teks transkrip secara manual.'
                );

                return;
            }

            $result = $sttService->transcribe(
                $localFilePath,
                (string) ($transcript->file_mime ?? ''),
                $transcript->file_name,
                (string) ($transcript->source_type ?? 'audio')
            );

            if (! $result['success'] || empty(trim((string) $result['text']))) {
                $this->markFailed(
                    $transcript,
                    'MEDIA_TRANSCRIPTION_FAILED',
                    $result['error'] ?: 'AI Speech-to-Text gagal mengekstrak teks dari file media.'
                );

                return;
            }

            $transcriptText = trim((string) $result['text']);
            $existingText = trim((string) ($transcript->transcript_text ?? ''));
            $finalText = $existingText !== ''
                ? $existingText . "\n\n" . $transcriptText
                : $transcriptText;

            $transcript->update([
                'transcript_text' => $finalText,
                'transcript_hash' => hash('sha256', $finalText),
                'import_status' => 'TRANSCRIPT_IMPORTED',
                'import_error_code' => null,
                'import_error_message' => null,
                'imported_at' => now(),
                'evaluation_status' => $this->analyzeAfterSave ? 'analyzing' : 'skipped',
            ]);

            AuditService::log('transcribe_media_transcript', 'lead_transcripts', $transcript, null, [
                'source_type' => $transcript->source_type,
                'ai_provider' => $result['provider'],
                'ai_model' => $result['model'],
                'transcript_length' => strlen($finalText),
            ]);

            if ($this->analyzeAfterSave) {
                Bus::chain([
                    new AnalyzeTranscriptJob($transcript->id),
                    new SyncTranscriptAnalysisToLarkBaseJob($transcript->id),
                    new GenerateMeetingSummaryPdfJob($transcript->id),
                    new SyncMeetingSummaryPdfToLarkBaseJob($transcript->id),
                ])->dispatch();
            }
        } catch (\Throwable $e) {
            Log::error('TranscribeMediaTranscriptJob failed', [
                'transcript_id' => $this->transcriptId,
                'error' => $e->getMessage(),
            ]);

            $this->markFailed($transcript, 'MEDIA_TRANSCRIPTION_ERROR', 'Error saat transkripsi media: ' . $e->getMessage());
        } finally {
            if ($tempFilePath && file_exists($tempFilePath)) {
                @unlink($tempFilePath);
            }
        }
    }

    /**
     * Resolve media file locally first, or fetch via signed internal backend endpoint in multi-pod K3s deployments.
     */
    private function resolveReadableMediaPath(LeadTranscript $transcript, ?string &$tempFilePath): ?string
    {
        $disk = Storage::disk('public');
        if ($disk->exists($transcript->file_path)) {
            $path = $disk->path($transcript->file_path);
            if (is_readable($path)) {
                return $path;
            }
        }

        // Multi-pod K3s fallback: fetch file from leadsy-backend pod using cryptographically signed URL
        try {
            $signedRelative = URL::temporarySignedRoute(
                'api.transcripts.media-stream',
                now()->addMinutes(10),
                ['transcript' => $transcript->id],
                absolute: false
            );

            $candidateHosts = array_values(array_unique(array_filter([
                rtrim((string) env('INTERNAL_BACKEND_URL', 'http://backend-k8s:8000'), '/'),
                rtrim((string) config('app.url', ''), '/'),
            ])));

            $ext = pathinfo((string) ($transcript->file_name ?: $transcript->file_path), PATHINFO_EXTENSION) ?: 'bin';
            $targetTemp = sys_get_temp_dir() . '/leadsy-media-' . $transcript->id . '-' . uniqid() . '.' . $ext;

            foreach ($candidateHosts as $host) {
                $url = $host . $signedRelative;
                try {
                    $response = Http::timeout(60)->connectTimeout(10)->sink($targetTemp)->get($url);
                    if ($response->successful() && file_exists($targetTemp) && filesize($targetTemp) > 0) {
                        $tempFilePath = $targetTemp;

                        return $targetTemp;
                    }
                    if (file_exists($targetTemp)) {
                        @unlink($targetTemp);
                    }
                } catch (\Throwable $e) {
                    Log::warning('TranscribeMediaTranscriptJob remote media fetch attempt failed', [
                        'host' => $host,
                        'transcript_id' => $transcript->id,
                        'error' => $e->getMessage(),
                    ]);
                    if (file_exists($targetTemp)) {
                        @unlink($targetTemp);
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::error('TranscribeMediaTranscriptJob failed to build signed media URL', [
                'transcript_id' => $transcript->id,
                'error' => $e->getMessage(),
            ]);
        }

        return null;
    }

    public function failed(?\Throwable $exception): void
    {
        $transcript = LeadTranscript::find($this->transcriptId);
        if (! $transcript) {
            return;
        }

        if (! in_array($transcript->import_status, ['TRANSCRIPT_IMPORTED', 'COMPLETED', 'FAILED'], true)) {
            $message = $exception
                ? 'Proses transkripsi audio/video gagal atau timeout: ' . $exception->getMessage()
                : 'Proses transkripsi audio/video terhenti. Silakan klik Retry Transcribe.';

            $this->markFailed($transcript, 'MEDIA_TRANSCRIPTION_TIMEOUT', $message);
        }
    }

    private function markFailed(LeadTranscript $transcript, string $code, string $message): void
    {
        $transcript->update([
            'import_status' => 'FAILED',
            'import_error_code' => $code,
            'import_error_message' => $message,
            'evaluation_status' => 'failed',
        ]);

        AuditService::log('transcribe_media_transcript_failed', 'lead_transcripts', $transcript, null, [
            'error_code' => $code,
            'error_message' => $message,
        ]);
    }
}
