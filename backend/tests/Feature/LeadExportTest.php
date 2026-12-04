<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadBantcQuestionGuide;
use App\Models\LeadContact;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LeadExportTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'name' => 'Test Tenant Export',
            'slug' => 'test-tenant-export',
        ]);

        $superRole = Role::create([
            'name' => 'super_admin',
            'display_name' => 'Super Admin',
        ]);

        $this->admin = User::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Export Admin',
            'email' => 'export-admin@example.com',
            'password' => bcrypt('password123'),
            'role_id' => $superRole->id,
            'is_super_admin' => true,
        ]);
    }

    public function test_json_export_flattens_jsonb_truncates_overlong_cells_and_uses_real_activity_columns(): void
    {
        Sanctum::actingAs($this->admin);

        $overlongText = str_repeat('Analisis AI yang sangat panjang ', 1500); // > 45,000 chars

        $lead = Lead::create([
            'tenant_id' => $this->tenant->id,
            'company_name' => 'PT Uji Export Nusantara',
            'address' => 'Jl. Sudirman No. 1, Kota Jakarta Selatan, DKI Jakarta 12190, Indonesia',
            'lead_score' => 86,
            'qualification_status' => 'eligible',
            'budget' => 'Rp 500 Juta',
            'ai_explanation' => $overlongText,
            'ai_profile_json' => [
                'business_model' => ['B2B SaaS', 'Enterprise Licensing'],
                'target_market' => ['Manufacture', 'Logistics'],
                'company_size' => '250-500 karyawan',
            ],
            'general_meeting_summary' => [
                'executive_summary' => 'Klien tertarik demo modul CRM dan integrasi ERP.',
                'key_points' => ['Target go-live Q2', 'Perlu SSO Lark'],
                'action_items' => [
                    ['task' => 'Kirim proposal harga', 'owner' => 'Sales'],
                ],
            ],
        ]);

        LeadBantcQuestionGuide::create([
            'lead_id' => $lead->id,
            'questions' => [
                ['category' => 'Budget', 'question' => 'Berapa alokasi anggaran tahun ini?'],
                ['category' => 'Authority', 'question' => 'Siapa pengambil keputusan akhir?'],
                ['category' => 'Timeline', 'question' => 'Kapan target implementasi dimulai?'],
            ],
            'ai_generated' => true,
        ]);

        LeadContact::create([
            'lead_id' => $lead->id,
            'name' => 'Budi Santoso',
            'title' => 'VP IT',
            'email' => 'budi@uji.co.id',
            'phone' => '081234567890',
            'is_primary' => true,
            'email_verified' => true,
            'confidence_score' => 92,
        ]);

        LeadActivity::create([
            'tenant_id' => $this->tenant->id,
            'lead_id' => $lead->id,
            'activity_type' => 'Demo',
            'description' => "Presentasi produk berjalan lancar\x00 dengan 5 peserta.",
            'outcome' => 'Positif - lanjut quotation',
            'activity_date' => now()->subDay(),
            'next_follow_up_date' => now()->addDays(3),
            'user_id' => $this->admin->id,
        ]);

        LeadActivity::create([
            'tenant_id' => $this->tenant->id,
            'lead_id' => $lead->id,
            'activity_type' => 'Call',
            'description' => 'Follow up jadwal meeting awal',
            'outcome' => 'Jadwal dikonfirmasi',
            'activity_date' => now()->subDays(5),
            'user_id' => $this->admin->id,
        ]);

        // Re-assert high score and overlong ai_explanation directly in DB after LeadContact::saved rescore hook runs
        Lead::whereKey($lead->id)->update([
            'lead_score' => 86,
            'ai_explanation' => $overlongText,
        ]);

        $response = $this->getJson('/api/leads/export?format=json&scope=all');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('total_leads', 1);

        $data = $response->json('data');

        // Sheet 1: Master Leads
        $this->assertCount(1, $data['leads']);
        $this->assertSame('PT Uji Export Nusantara', $data['leads'][0]['Nama Perusahaan']);
        $this->assertSame('Hot', $data['leads'][0]['Grade']);
        $this->assertSame(1, $data['leads'][0]['Jumlah Kontak Terdaftar']);

        // Sheet 2: AI Intelligence (arrays flattened, >32,767 chars clamped safely)
        $this->assertCount(1, $data['ai_intelligence']);
        $aiRow = $data['ai_intelligence'][0];
        $this->assertSame('B2B SaaS; Enterprise Licensing', $aiRow['AI Profiling - Model Bisnis']);
        $this->assertSame('Manufacture; Logistics', $aiRow['AI Profiling - Target Pasar']);
        $this->assertSame('Berapa alokasi anggaran tahun ini?', $aiRow['AI Question Guide 1']);
        $this->assertLessThanOrEqual(32000, mb_strlen($aiRow['AI Penjelasan Kualifikasi'], 'UTF-8'));
        $this->assertStringEndsWith('... [truncated]', $aiRow['AI Penjelasan Kualifikasi']);

        // Sheet 3: Contacts
        $this->assertCount(1, $data['contacts']);
        $this->assertSame('Budi Santoso', $data['contacts'][0]['Nama Lengkap PIC']);
        $this->assertSame('Ya', $data['contacts'][0]['Primary Contact']);

        // Sheet 4: Activities (real columns, flattened JSONB meeting summary only on latest row, control char stripped)
        $this->assertCount(2, $data['activities']);
        $latestActivity = $data['activities'][0];
        $olderActivity = $data['activities'][1];

        $this->assertSame('Demo', $latestActivity['Tipe Aktivitas']);
        $this->assertSame('Positif - lanjut quotation', $latestActivity['Hasil / Outcome']);
        $this->assertSame('Export Admin', $latestActivity['PIC / Input Oleh']);
        $this->assertStringNotContainsString("\x00", $latestActivity['Catatan Notulen']);
        $this->assertIsString($latestActivity['Rangkuman Rapat AI']);
        $this->assertStringContainsString('Executive Summary: Klien tertarik demo modul CRM', $latestActivity['Rangkuman Rapat AI']);
        $this->assertSame('-', $olderActivity['Rangkuman Rapat AI']);

        // Every cell across all sheets must be scalar (never nested array/object)
        foreach ($data as $sheetName => $rows) {
            foreach ($rows as $row) {
                foreach ($row as $col => $val) {
                    $this->assertTrue(
                        is_scalar($val) || $val === null,
                        "Non-scalar cell found in {$sheetName}.{$col}"
                    );
                }
            }
        }
    }

    public function test_json_export_respects_selected_sheets_and_scope_filter(): void
    {
        Sanctum::actingAs($this->admin);

        Lead::create([
            'tenant_id' => $this->tenant->id,
            'company_name' => 'PT Hot Prospect',
            'lead_score' => 90,
            'qualification_status' => 'eligible',
        ]);

        Lead::create([
            'tenant_id' => $this->tenant->id,
            'company_name' => 'PT Cold Prospect',
            'lead_score' => 30,
            'qualification_status' => 'disqualified',
        ]);

        $filtered = $this->getJson('/api/leads/export?format=json&scope=filtered&grade=hot&sheets=leads');
        $filtered->assertOk()
            ->assertJsonPath('total_leads', 1);

        $filteredData = $filtered->json('data');
        $this->assertCount(1, $filteredData['leads']);
        $this->assertSame('PT Hot Prospect', $filteredData['leads'][0]['Nama Perusahaan']);
        $this->assertCount(0, $filteredData['ai_intelligence']);
        $this->assertCount(0, $filteredData['contacts']);
        $this->assertCount(0, $filteredData['activities']);

        $all = $this->getJson('/api/leads/export?format=json&scope=all&grade=hot&sheets=leads');
        $all->assertOk()
            ->assertJsonPath('total_leads', 2);
    }

    public function test_csv_export_streams_utf8_bom_and_rows(): void
    {
        Sanctum::actingAs($this->admin);

        Lead::create([
            'tenant_id' => $this->tenant->id,
            'company_name' => 'PT CSV Sejahtera',
            'lead_score' => 72,
            'qualification_status' => 'potential',
        ]);

        $response = $this->get('/api/leads/export?format=csv&scope=all');
        $response->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('content-type'));

        $content = $response->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $content);
        $this->assertStringContainsString('PT CSV Sejahtera', $content);
        $this->assertStringContainsString('Warm', $content);
    }

    public function test_export_enforces_leads_export_permission(): void
    {
        $viewerRole = Role::create([
            'name' => 'viewer',
            'display_name' => 'Viewer',
        ]);

        $viewer = User::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Restricted User',
            'email' => 'viewer-export@example.com',
            'password' => bcrypt('password123'),
            'role_id' => $viewerRole->id,
            'is_super_admin' => false,
        ]);

        Sanctum::actingAs($viewer);

        $this->getJson('/api/leads/export?format=json&scope=all')
            ->assertForbidden();

        $perm = Permission::create([
            'name' => 'leads.export',
            'module' => 'leads',
            'display_name' => 'Export Leads',
        ]);
        $viewerRole->permissions()->attach($perm->id);

        $this->getJson('/api/leads/export?format=json&scope=all')
            ->assertOk()
            ->assertJsonPath('success', true);
    }
}
