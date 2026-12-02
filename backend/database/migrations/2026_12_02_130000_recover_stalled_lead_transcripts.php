<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Non-destructive recovery for legacy transcripts that were permanently stuck
     * in importing / analyzing / pending states prior to the worker timeout & STT fixes.
     */
    public function up(): void
    {
        $staleCutoff = now()->subMinutes(15);

        // 1. Mark stalled Lark link imports (> 15 min without transcript text) as FAILED so users can click Retry Import
        DB::table('lead_transcripts')
            ->where('source_type', 'link')
            ->whereIn('import_status', ['VALIDATING_LINK', 'RESOLVING_RECORDING', 'EXPORTING_TRANSCRIPT', 'PROCESSING_IN_LARK', 'PENDING'])
            ->where(function ($q) {
                $q->whereNull('transcript_text')->orWhere('transcript_text', '');
            })
            ->where('updated_at', '<', $staleCutoff)
            ->update([
                'import_status' => 'FAILED',
                'import_error_code' => 'LARK_IMPORT_STALLED_RECOVERED',
                'import_error_message' => 'Proses import Lark sebelumnya terhenti sebelum pembaruan worker. Klik "Retry Import" untuk menjalankan ulang.',
                'evaluation_status' => 'failed',
                'updated_at' => now(),
            ]);

        // 2. Mark stalled AI analyses stuck in 'analyzing' > 15 min as 'failed' so Retry Analysis unlocks
        DB::table('lead_transcripts')
            ->where('evaluation_status', 'analyzing')
            ->where('updated_at', '<', $staleCutoff)
            ->update([
                'evaluation_status' => 'failed',
                'import_error_message' => 'Analisa AI sebelumnya timeout/terhenti. Klik "Retry Analysis" untuk mencoba ulang.',
                'updated_at' => now(),
            ]);

        // 3. Fix legacy audio/video records without text that were stuck on evaluation_status='pending'
        DB::table('lead_transcripts')
            ->whereIn('source_type', ['audio', 'video'])
            ->where('evaluation_status', 'pending')
            ->where(function ($q) {
                $q->whereNull('transcript_text')->orWhere('transcript_text', '');
            })
            ->where(function ($q) {
                $q->whereNull('import_status')->orWhereNotIn('import_status', ['PENDING_TRANSCRIPTION', 'TRANSCRIBING_MEDIA']);
            })
            ->update([
                'import_status' => 'MEDIA_ARCHIVED',
                'evaluation_status' => 'skipped',
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        // Non-destructive operational recovery; no rollback needed.
    }
};
