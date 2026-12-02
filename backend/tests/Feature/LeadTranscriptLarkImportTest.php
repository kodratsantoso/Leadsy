<?php

namespace Tests\Feature;

use App\Jobs\ImportLarkMeetingTranscriptJob;
use App\Models\Lead;
use App\Models\LeadTranscript;
use App\Models\LarkIntegration;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class LeadTranscriptLarkImportTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $user;
    protected Lead $lead;
    protected LarkIntegration $integration;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        $role = Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin']);
        $perm = \App\Models\Permission::firstOrCreate(['name' => 'leads.edit'], ['module' => 'leads', 'display_name' => 'Edit Leads']);
        $role->permissions()->syncWithoutDetaching([$perm->id]);
        $this->tenant = Tenant::create(['name' => 'Test Tenant', 'slug' => 'test-tenant']);

        $this->user = User::create([
            'tenant_id' => $this->tenant->id,
            'role_id' => $role->id,
            'name' => 'Test User',
            'email' => 'user@example.com',
            'password' => bcrypt('password123'),
            'is_active' => true,
        ]);

        $this->lead = Lead::create([
            'tenant_id' => $this->tenant->id,
            'company_name' => 'Target Corp',
            'contact_name' => 'Jane Doe',
            'email' => 'jane@targetcorp.com',
            'stage' => 'qualified',
        ]);

        $this->integration = LarkIntegration::create([
            'tenant_id' => $this->tenant->id,
            'app_id' => 'cli_test_app_id',
            'app_secret' => 'test_app_secret',
            'is_active' => true,
        ]);
    }

    public function test_it_imports_lark_minutes_with_full_metadata_and_prevents_duplicate()
    {
        $payload = [
            'meeting_link' => 'https://company.larksuite.com/minutes/detail/obcn7m0x5544sxxxxxxxx',
            'title' => 'Closing Meeting with Target Corp',
            'meeting_type' => 'Closing Discussion',
            'recorded_at' => '2026-11-13 10:00:00',
        ];

        $response = $this->actingAs($this->user)
            ->postJson("/api/leads/{$this->lead->id}/transcripts/fetch-link", $payload);

        $response->assertStatus(201);
        $data = $response->json('data');

        $this->assertEquals('Closing Meeting with Target Corp', $data['title']);
        $this->assertEquals('Closing Discussion', $data['meeting_type']);
        $this->assertEquals('obcn7m0x5544sxxxxxxxx', $data['minute_token']);
        $this->assertEquals('link', $data['source_type']);

        Queue::assertPushed(ImportLarkMeetingTranscriptJob::class, function ($job) use ($data) {
            return true;
        });

        // When re-submitting the same link on the same lead with empty text, it restarts import (status 200)
        $restartResponse = $this->actingAs($this->user)
            ->postJson("/api/leads/{$this->lead->id}/transcripts/fetch-link", $payload);

        $restartResponse->assertStatus(200);
        $this->assertEquals('Transcript import restarted successfully.', $restartResponse->json('message'));

        // When another lead tries to import the same minute token, it returns 409 duplicate
        $lead2 = Lead::create([
            'tenant_id' => $this->tenant->id,
            'company_name' => 'Second Corp',
            'contact_name' => 'John Smith',
            'stage' => 'qualified',
        ]);

        $duplicateResponse = $this->actingAs($this->user)
            ->postJson("/api/leads/{$lead2->id}/transcripts/fetch-link", $payload);

        $duplicateResponse->assertStatus(409);
        $this->assertTrue($duplicateResponse->json('duplicate'));
    }

    public function test_it_allows_retrying_stalled_or_failed_transcript_import()
    {
        $transcript = $this->lead->transcripts()->create([
            'title' => 'Stalled Meeting',
            'source_type' => 'link',
            'source_provider' => 'LARK',
            'source_url' => 'https://company.larksuite.com/minutes/detail/obcn7m0x5544sxxxxxxxx',
            'minute_token' => 'obcn7m0x5544sxxxxxxxx',
            'import_status' => 'FAILED',
            'import_error_message' => 'Lark minutes transcription is currently being processed by Lark AI.',
            'evaluation_status' => 'failed',
            'recorded_at' => now(),
        ]);

        $response = $this->actingAs($this->user)
            ->postJson("/api/leads/{$this->lead->id}/transcripts/{$transcript->id}/retry-import");

        $response->assertStatus(200);
        $this->assertEquals('Transcript import restarted successfully.', $response->json('message'));

        $transcript->refresh();
        $this->assertEquals('VALIDATING_LINK', $transcript->import_status);
        $this->assertEquals('pending', $transcript->evaluation_status);
        $this->assertNull($transcript->import_error_message);

        Queue::assertPushed(ImportLarkMeetingTranscriptJob::class);
    }

    public function test_it_handles_save_transcript_analysis_with_json_query()
    {
        $transcript = $this->lead->transcripts()->create([
            'title' => 'Sample Meeting',
            'source_type' => 'manual',
            'transcript_text' => 'Customer is interested in CRM with 50 users.',
            'recorded_at' => now(),
            'evaluation_status' => 'pending',
            'meeting_type' => 'Demo',
        ]);

        \Illuminate\Support\Facades\DB::table('lead_analysis_logs')->insert([
            'tenant_id' => $this->tenant->id,
            'lead_id' => $this->lead->id,
            'analysis_type' => 'transcript_evaluation_raw',
            'result_json' => json_encode([
                'transcript_id' => $transcript->id,
                'raw_content' => json_encode([
                    'sentiment' => 'positive',
                    'intent_level' => 'high',
                    'interest_level' => 'high',
                    'summary' => 'Client expressed high interest in CRM implementation.',
                    'confidence' => 88,
                ]),
            ]),
            'created_at' => now(),
        ]);

        $job = new \App\Jobs\SaveTranscriptAnalysisJob($transcript->id);
        $job->handle();

        $transcript->refresh();
        $this->assertEquals('evaluated', $transcript->evaluation_status);

        $this->assertDatabaseHas('lead_ai_evaluations', [
            'lead_id' => $this->lead->id,
            'source_type' => LeadTranscript::class,
            'source_id' => $transcript->id,
            'sentiment' => 'positive',
        ]);
    }

    public function test_manual_respects_analyze_after_save_flag()
    {
        $response = $this->actingAs($this->user)
            ->postJson("/api/leads/{$this->lead->id}/transcripts", [
                'title' => 'Manual Draft Notes',
                'source_type' => 'manual',
                'transcript_text' => 'Client asked for a follow-up next week.',
                'analyze_after_save' => false,
            ]);

        $response->assertStatus(201);
        $data = $response->json('data');
        $this->assertEquals('skipped', $data['evaluation_status']);
        $this->assertEquals('TRANSCRIPT_IMPORTED', $data['import_status']);
        Queue::assertNothingPushed();
    }

    public function test_vtt_transcript_file_strips_timestamps_and_dispatches_ai()
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        \Illuminate\Support\Facades\Bus::fake();

        $vttContent = "WEBVTT\n\n1\n00:00:01.000 --> 00:00:04.500\n<v Budi>Halo, kami butuh solusi CRM.</v>\n\n2\n00:00:05.000 --> 00:00:08.000\n<v Budi>Budget kami sekitar 150 juta.</v>\n";
        $file = \Illuminate\Http\UploadedFile::fake()->createWithContent('meeting.vtt', $vttContent);

        $response = $this->actingAs($this->user)
            ->post("/api/leads/{$this->lead->id}/transcripts", [
                'title' => 'Discovery VTT',
                'source_type' => 'transcript',
                'transcript_file' => $file,
                'analyze_after_save' => '1',
            ]);

        $response->assertStatus(201);
        $data = $response->json('data');
        $this->assertStringContainsString('Budi: Halo, kami butuh solusi CRM.', $data['transcript_text']);
        $this->assertStringNotContainsString('-->', $data['transcript_text']);
        $this->assertStringNotContainsString('WEBVTT', $data['transcript_text']);
    }

    public function test_audio_upload_auto_transcribe_dispatches_stt_job_and_archive_mode_skips()
    {
        \Illuminate\Support\Facades\Storage::fake('public');

        $audioAuto = \Illuminate\Http\UploadedFile::fake()->create('call.mp3', 100, 'audio/mpeg');
        $resAuto = $this->actingAs($this->user)
            ->post("/api/leads/{$this->lead->id}/transcripts", [
                'title' => 'Recorded Call',
                'source_type' => 'audio',
                'transcript_file' => $audioAuto,
                'auto_transcribe' => '1',
                'analyze_after_save' => '1',
            ]);

        $resAuto->assertStatus(201);
        $this->assertEquals('PENDING_TRANSCRIPTION', $resAuto->json('data.import_status'));
        Queue::assertPushed(\App\Jobs\TranscribeMediaTranscriptJob::class);

        $audioArchive = \Illuminate\Http\UploadedFile::fake()->create('archive.mp3', 100, 'audio/mpeg');
        $resArchive = $this->actingAs($this->user)
            ->post("/api/leads/{$this->lead->id}/transcripts", [
                'title' => 'Archived Call',
                'source_type' => 'audio',
                'transcript_file' => $audioArchive,
                'auto_transcribe' => '0',
                'analyze_after_save' => '1',
            ]);

        $resArchive->assertStatus(201);
        $this->assertEquals('MEDIA_ARCHIVED', $resArchive->json('data.import_status'));
        $this->assertEquals('skipped', $resArchive->json('data.evaluation_status'));
    }

    public function test_failed_hooks_prevent_stuck_transcript_states()
    {
        $larkTr = $this->lead->transcripts()->create([
            'title' => 'Stuck Lark Link',
            'source_type' => 'link',
            'source_url' => 'https://prasetia.sg.larkoffice.com/minutes/obcn12345678',
            'import_status' => 'PROCESSING_IN_LARK',
            'evaluation_status' => 'pending',
            'recorded_at' => now(),
        ]);

        (new ImportLarkMeetingTranscriptJob($larkTr->id))->failed(new \RuntimeException('Max attempts exceeded'));
        $larkTr->refresh();
        $this->assertEquals('FAILED', $larkTr->import_status);
        $this->assertEquals('failed', $larkTr->evaluation_status);
        $this->assertStringContainsString('Max attempts exceeded', (string) $larkTr->import_error_message);

        $aiTr = $this->lead->transcripts()->create([
            'title' => 'Stuck AI Eval',
            'source_type' => 'manual',
            'transcript_text' => 'Long transcript text',
            'import_status' => 'TRANSCRIPT_IMPORTED',
            'evaluation_status' => 'analyzing',
            'recorded_at' => now(),
        ]);

        (new \App\Jobs\AnalyzeTranscriptJob($aiTr->id))->failed(new \RuntimeException('Job timed out'));
        $aiTr->refresh();
        $this->assertEquals('failed', $aiTr->evaluation_status);
        $this->assertStringContainsString('Job timed out', (string) $aiTr->import_error_message);
    }
}
