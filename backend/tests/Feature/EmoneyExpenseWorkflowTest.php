<?php

namespace Tests\Feature;

use App\Models\EmoneyCard;
use App\Models\EmoneyTransaction;
use App\Models\Lead;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmoneyExpenseWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $salesUser;
    protected User $managerUser;
    protected User $financeUser;
    protected Lead $lead;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['name' => 'Prasetia Test', 'slug' => 'prasetia-test']);

        $salesRole = Role::firstOrCreate(['name' => 'sales'], ['display_name' => 'Sales']);
        $managerRole = Role::firstOrCreate(['name' => 'sales_manager'], ['display_name' => 'Sales Manager']);
        $financeRole = Role::firstOrCreate(['name' => 'finance'], ['display_name' => 'Finance']);

        $this->managerUser = User::create([
            'tenant_id' => $this->tenant->id,
            'role_id' => $managerRole->id,
            'name' => 'Budi Manager',
            'email' => 'manager@example.com',
            'password' => bcrypt('password123'),
            'is_active' => true,
        ]);

        $this->salesUser = User::create([
            'tenant_id' => $this->tenant->id,
            'role_id' => $salesRole->id,
            'direct_manager_id' => $this->managerUser->id,
            'name' => 'Andi Sales',
            'email' => 'sales@example.com',
            'password' => bcrypt('password123'),
            'is_active' => true,
        ]);

        $this->financeUser = User::create([
            'tenant_id' => $this->tenant->id,
            'role_id' => $financeRole->id,
            'name' => 'Siti Finance',
            'email' => 'finance@example.com',
            'password' => bcrypt('password123'),
            'is_active' => true,
        ]);

        $this->lead = Lead::create([
            'tenant_id' => $this->tenant->id,
            'company_name' => 'PT Mutiara Gemilang',
            'contact_name' => 'Pak Hendra',
            'stage' => 'qualified',
        ]);
    }

    public function test_nfc_tap_deduplicates_transactions_prevents_double_claim_and_runs_2_stage_approval()
    {
        // 1. Tap Mandiri e-Money personal card via NFC bridge
        $tapPayload = [
            'card_number' => '6032981234567890',
            'card_uid' => '04A1B2C3D4E5F6',
            'issuer_bank' => 'mandiri',
            'ownership_type' => 'personal',
            'balance_idr' => 175000,
            'tap_context' => 'clock_in',
            'lead_id' => $this->lead->id,
            'device_platform' => 'android',
            'transactions' => [
                [
                    'tx_type' => 'debit',
                    'amount_idr' => 10500,
                    'balance_after_idr' => 185500,
                    'occurred_at' => '2026-12-04 08:30:00',
                    'terminal_code' => 'TOL-JORR-01',
                    'merchant_hint' => 'Tol JORR Kebon Jeruk',
                ],
                [
                    'tx_type' => 'debit',
                    'amount_idr' => 15000,
                    'balance_after_idr' => 175000,
                    'occurred_at' => '2026-12-04 09:10:00',
                    'terminal_code' => 'PRK-SCBD-02',
                    'merchant_hint' => 'Parkir Gedung SCBD',
                ],
            ],
        ];

        $tapRes = $this->actingAs($this->salesUser)->postJson('/api/emoney/tap', $tapPayload);
        $tapRes->assertStatus(201);
        $tapData = $tapRes->json('data');

        $this->assertEquals('6032 **** **** 7890', $tapData['card']['card_number_masked']);
        $this->assertEquals(2, $tapData['new_transactions_count']);
        $this->assertCount(2, $tapData['unclaimed_transactions']);

        // Re-tapping same card with same history should NOT create duplicate transaction rows
        $tapRes2 = $this->actingAs($this->salesUser)->postJson('/api/emoney/tap', $tapPayload);
        $tapRes2->assertStatus(201);
        $this->assertEquals(0, $tapRes2->json('data.new_transactions_count'));

        $txIds = array_column($tapData['unclaimed_transactions'], 'id');

        // 2. Sales creates Reimbursement claim from the 2 NFC transactions
        $claimRes = $this->actingAs($this->salesUser)->postJson('/api/emoney/claims', [
            'title' => 'Tol & Parkir Visit PT Mutiara Gemilang',
            'category' => 'sales_visit',
            'lead_id' => $this->lead->id,
            'emoney_card_id' => $tapData['card']['id'],
            'emoney_transaction_ids' => $txIds,
            'submit_now' => true,
        ]);

        $claimRes->assertStatus(201);
        $claim = $claimRes->json('data');
        $this->assertEquals('reimbursement', $claim['claim_type']);
        $this->assertEquals('nfc_emoney_tx_log', $claim['verification_source']);
        $this->assertEquals(25500, $claim['total_amount_idr']);
        $this->assertEquals('submitted', $claim['status']);
        $this->assertEquals('manager', $claim['current_step']);
        $this->assertEquals($this->managerUser->id, $claim['manager_id']);

        // 3. Anti-double-claim: trying to claim the same transaction IDs again MUST fail 422
        $dupClaim = $this->actingAs($this->salesUser)->postJson('/api/emoney/claims', [
            'title' => 'Duplicate Claim Attempt',
            'category' => 'sales_visit',
            'emoney_transaction_ids' => $txIds,
        ]);
        $dupClaim->assertStatus(422);

        // 4. Finance CANNOT skip Manager step
        $skipRes = $this->actingAs($this->financeUser)
            ->postJson("/api/emoney/claims/{$claim['id']}/approve-finance");
        $skipRes->assertStatus(422);

        // 5. Direct Manager approves (Step 1 -> advances to Finance)
        $mgrRes = $this->actingAs($this->managerUser)
            ->postJson("/api/emoney/claims/{$claim['id']}/approve-manager", [
                'notes' => 'Sesuai jadwal visit klien.',
            ]);
        $mgrRes->assertStatus(200);
        $this->assertEquals('manager_approved', $mgrRes->json('data.status'));
        $this->assertEquals('finance', $mgrRes->json('data.current_step'));

        // 6. Finance approves & settles (Step 2 -> Paid)
        $finRes = $this->actingAs($this->financeUser)
            ->postJson("/api/emoney/claims/{$claim['id']}/approve-finance", [
                'notes' => 'Transfer reimburse batch Jumat.',
                'settle_immediately' => true,
            ]);
        $finRes->assertStatus(200);
        $this->assertEquals('paid', $finRes->json('data.status'));
        $this->assertEquals('completed', $finRes->json('data.current_step'));
        $this->assertCount(3, $finRes->json('data.approval_logs'));
    }

    public function test_company_card_delta_daily_operational_and_rejection_releases_transactions()
    {
        // Register company operational card (e.g. BRI BRIZZI with no history log)
        $cardRes = $this->actingAs($this->financeUser)->postJson('/api/emoney/cards', [
            'label' => 'BRIZZI Operasional Kantor #1',
            'issuer_bank' => 'bri_brizzi',
            'ownership_type' => 'company_operational',
            'card_number' => '6013500011112222',
            'holder_user_id' => $this->salesUser->id,
            'last_known_balance' => 150000,
            'low_balance_threshold' => 100000,
        ]);
        $cardRes->assertStatus(201);

        // Tap 1: Start daily operational trip (Rp 150.000)
        $tapStart = $this->actingAs($this->salesUser)->postJson('/api/emoney/tap', [
            'card_number' => '6013500011112222',
            'issuer_bank' => 'bri_brizzi',
            'balance_idr' => 150000,
            'tap_context' => 'trip_start',
            'device_platform' => 'android',
        ]);
        $tapStart->assertStatus(201);
        $startTapId = $tapStart->json('data.tap_log.id');

        // Tap 2: After returning from document delivery (Rp 82.000 -> delta Rp 68.000 + low balance alert!)
        $tapEnd = $this->actingAs($this->salesUser)->postJson('/api/emoney/tap', [
            'card_number' => '6013500011112222',
            'issuer_bank' => 'bri_brizzi',
            'balance_idr' => 82000,
            'tap_context' => 'standalone_check',
            'device_platform' => 'android',
        ]);
        $tapEnd->assertStatus(201);
        $this->assertEquals(68000, $tapEnd->json('data.detected_spend_idr'));
        $this->assertTrue($tapEnd->json('data.low_balance_alert'));
        $endTapId = $tapEnd->json('data.tap_log.id');

        // Daily operational non-visit settlement claim via Before-After Delta
        $claimRes = $this->actingAs($this->salesUser)->postJson('/api/emoney/claims', [
            'title' => 'Antar Kontrak Fisik ke Notaris',
            'category' => 'daily_operational',
            'operational_purpose' => 'Antar Dokumen',
            'start_tap_log_id' => $startTapId,
            'end_tap_log_id' => $endTapId,
            'submit_now' => true,
        ]);
        $claimRes->assertStatus(201);
        $claim = $claimRes->json('data');
        $this->assertEquals('company_card_settlement', $claim['claim_type']);
        $this->assertEquals('daily_operational', $claim['category']);
        $this->assertEquals('nfc_emoney_delta', $claim['verification_source']);
        $this->assertEquals(68000, $claim['total_amount_idr']);

        // Manager rejects -> status becomes rejected
        $rejRes = $this->actingAs($this->managerUser)
            ->postJson("/api/emoney/claims/{$claim['id']}/reject", [
                'reason' => 'Mohon lengkapi nama penerima dokumen.',
            ]);
        $rejRes->assertStatus(200);
        $this->assertEquals('rejected', $rejRes->json('data.status'));
    }
}
