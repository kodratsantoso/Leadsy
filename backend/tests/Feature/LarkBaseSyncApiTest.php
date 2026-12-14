<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckPermission;
use App\Jobs\PullLarkBaseJob;
use App\Models\FunnelStage;
use App\Models\LarkBaseRecordMapping;
use App\Models\LarkBaseTable;
use App\Models\LarkIntegration;
use App\Models\LarkSsoUser;
use App\Models\Lead;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Lark\LarkBaseService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class LarkBaseSyncApiTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    public function test_push_to_lark_strictly_isolates_tenant_and_uses_valid_lark_bitable_field_formats(): void
    {
        $this->withoutMiddleware(CheckPermission::class);
        Http::preventStrayRequests();

        $capturedBatchCreate = [];
        $capturedBatchUpdate = [];

        Http::fake(function (Request $request) use (&$capturedBatchCreate, &$capturedBatchUpdate) {
            $url = $request->url();

            if (str_contains($url, '/auth/v3/tenant_access_token/internal')) {
                return Http::response([
                    'code' => 0,
                    'tenant_access_token' => 'tenant-token',
                ]);
            }

            if (str_contains($url, '/bitable/v1/apps/app-token/tables/table-id/fields')) {
                return Http::response([
                    'code' => 0,
                    'data' => [
                        'items' => [
                            ['field_name' => 'Leadsy ID', 'type' => 1, 'ui_type' => 'Text'],
                            ['field_name' => 'Company Name', 'type' => 1, 'ui_type' => 'Text'],
                            ['field_name' => 'Lead Score', 'type' => 2, 'ui_type' => 'Number'],
                            ['field_name' => 'Status', 'type' => 3, 'ui_type' => 'SingleSelect'],
                            ['field_name' => 'Business Category', 'type' => 4, 'ui_type' => 'MultiSelect'],
                            ['field_name' => 'Owner/Sales', 'type' => 11, 'ui_type' => 'User'],
                            ['field_name' => 'Computed Formula', 'type' => 20, 'ui_type' => 'Formula'],
                        ],
                    ],
                ]);
            }

            if ($request->method() === 'POST' && str_contains($url, '/records/batch_update')) {
                $records = $request->data()['records'] ?? [];
                $capturedBatchUpdate = $records;

                return Http::response([
                    'code' => 0,
                    'data' => [
                        'records' => array_map(fn ($r) => ['record_id' => $r['record_id']], $records),
                    ],
                ]);
            }

            if ($request->method() === 'POST' && str_contains($url, '/records/batch_create')) {
                $records = $request->data()['records'] ?? [];
                $capturedBatchCreate = $records;

                return Http::response([
                    'code' => 0,
                    'data' => [
                        'records' => array_map(fn ($_, $idx) => ['record_id' => 'rec-new-' . $idx], $records, array_keys($records)),
                    ],
                ]);
            }

            return Http::response(['code' => -1, 'msg' => 'Unexpected Lark test URL: ' . $url], 500);
        });

        $tenantA = Tenant::create(['name' => 'Tenant Alpha', 'slug' => 'tenant-alpha', 'status' => 'active']);
        $tenantB = Tenant::create(['name' => 'Tenant Beta', 'slug' => 'tenant-beta', 'status' => 'active']);

        $userA = User::create([
            'tenant_id' => $tenantA->id,
            'name' => 'Lark Admin A',
            'email' => 'lark-admin-a@example.com',
            'password' => bcrypt('password'),
            'is_active' => true,
        ]);

        LarkSsoUser::create([
            'tenant_id' => $tenantA->id,
            'user_id' => $userA->id,
            'lark_user_id' => 'ou_lark_user_a',
            'lark_email' => $userA->email,
            'lark_name' => $userA->name,
        ]);

        $integration = LarkIntegration::create([
            'tenant_id' => $tenantA->id,
            'app_id' => 'cli_test',
            'app_secret_encrypted' => encrypt('secret'),
            'enabled_modules' => ['base' => true],
            'is_active' => true,
        ]);

        $baseTable = LarkBaseTable::create([
            'tenant_id' => $tenantA->id,
            'lark_integration_id' => $integration->id,
            'app_token' => 'app-token',
            'table_id' => 'table-id',
            'table_name' => 'Leads Management',
            'leadsy_entity_type' => 'lead',
            'sync_direction' => 'two_way',
            'field_mapping' => [
                'leadsy_id' => 'Leadsy ID',
                'company_name' => 'Company Name',
                'lead_score' => 'Lead Score',
                'qualification_status' => 'Status',
                'business_category' => 'Business Category',
                'owner' => 'Owner/Sales',
            ],
            'is_active' => true,
        ]);

        // Tenant A existing mapped lead (should update)
        $tenantALead1 = Lead::withoutEvents(fn () => Lead::create([
            'tenant_id' => $tenantA->id,
            'company_name' => 'Tenant A Existing',
            'lead_score' => 72,
            'qualification_status' => 'potential',
            'business_category' => 'Manufacturing, Retail',
            'owner_id' => $userA->id,
        ]));

        // Tenant A brand-new lead (should create)
        $tenantALead2 = Lead::withoutEvents(fn () => Lead::create([
            'tenant_id' => $tenantA->id,
            'company_name' => 'Tenant A New',
            'lead_score' => 88,
            'qualification_status' => 'eligible',
        ]));

        // Tenant B lead & legacy null-tenant lead MUST NEVER be pushed by Tenant A
        Lead::withoutEvents(fn () => Lead::create([
            'tenant_id' => $tenantB->id,
            'company_name' => 'Tenant B Secret Lead',
            'lead_score' => 99,
            'qualification_status' => 'eligible',
        ]));
        Lead::withoutEvents(fn () => Lead::create([
            'tenant_id' => null,
            'company_name' => 'Unowned Null Tenant Lead',
            'lead_score' => 61,
            'qualification_status' => 'potential',
        ]));

        LarkBaseRecordMapping::create([
            'tenant_id' => $tenantA->id,
            'lark_base_table_id' => $baseTable->id,
            'leadsy_entity_type' => 'lead',
            'leadsy_entity_id' => (string) $tenantALead1->id,
            'lark_record_id' => 'rec-tenant-a-1',
            'last_sync_source' => 'leadsy',
        ]);

        $response = $this->actingAs($userA, 'sanctum')
            ->postJson("/api/lark/base/mappings/{$baseTable->id}/sync", [
                'direction' => 'push',
                'limit' => 50,
            ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('attempted_count', 2)
            ->assertJsonPath('synced_count', 2)
            ->assertJsonPath('added_count', 1)
            ->assertJsonPath('updated_count', 1)
            ->assertJsonPath('failed_count', 0);

        // Verify Lark Bitable v1 field formats on updated record
        $this->assertCount(1, $capturedBatchUpdate);
        $updatedFields = (array) $capturedBatchUpdate[0]['fields'];
        $this->assertSame('potential', $updatedFields['Status']); // Single Select -> plain string
        $this->assertSame(['Manufacturing', 'Retail'], $updatedFields['Business Category']); // Multi Select -> string[]
        $this->assertSame([['id' => 'ou_lark_user_a']], $updatedFields['Owner/Sales']); // Person -> [{id: open_id}]
        $this->assertEquals(72.0, $updatedFields['Lead Score']);

        // Verify only Tenant A's new lead was created
        $this->assertCount(1, $capturedBatchCreate);
        $createdFields = (array) $capturedBatchCreate[0]['fields'];
        $this->assertSame('Tenant A New', $createdFields['Company Name']);
        $this->assertDatabaseHas('lark_base_record_mappings', [
            'lark_base_table_id' => $baseTable->id,
            'leadsy_entity_id' => (string) $tenantALead2->id,
            'lark_record_id' => 'rec-new-0',
        ]);
    }

    public function test_pull_validates_direction_preflight_and_normalizes_bantc_stage_and_tenant_owner(): void
    {
        $this->withoutMiddleware(CheckPermission::class);
        Http::preventStrayRequests();
        Queue::fake();

        Http::fake(function (Request $request) {
            $url = $request->url();
            if (str_contains($url, '/auth/v3/tenant_access_token/internal')) {
                return Http::response(['code' => 0, 'tenant_access_token' => 'tenant-token']);
            }
            if (str_contains($url, '/bitable/v1/apps/app-pull/tables/tbl-pull/fields')) {
                return Http::response(['code' => 0, 'data' => ['items' => []]]);
            }

            return Http::response(['code' => 0, 'data' => []]);
        });

        $tenantA = Tenant::create(['name' => 'Pull Tenant A', 'slug' => 'pull-tenant-a', 'status' => 'active']);
        $tenantB = Tenant::create(['name' => 'Pull Tenant B', 'slug' => 'pull-tenant-b', 'status' => 'active']);

        $ownerA = User::create([
            'tenant_id' => $tenantA->id,
            'name' => 'Sales Alpha',
            'email' => 'sales-alpha@example.com',
            'password' => bcrypt('password'),
            'is_active' => true,
        ]);
        User::create([
            'tenant_id' => $tenantB->id,
            'name' => 'Sales Beta Only',
            'email' => 'sales-beta@example.com',
            'password' => bcrypt('password'),
            'is_active' => true,
        ]);

        $stage = FunnelStage::create([
            'name' => 'Qualification',
            'sequence' => 2,
            'color' => '#3b82f6',
            'probability' => 30,
            'is_active' => true,
        ]);

        $integration = LarkIntegration::create([
            'tenant_id' => $tenantA->id,
            'app_id' => 'cli_pull',
            'app_secret_encrypted' => encrypt('secret'),
            'enabled_modules' => ['base' => true],
            'is_active' => true,
        ]);

        // Push-only mapping MUST reject pull with 400
        $pushOnlyTable = LarkBaseTable::create([
            'tenant_id' => $tenantA->id,
            'lark_integration_id' => $integration->id,
            'app_token' => 'app-pull',
            'table_id' => 'tbl-push-only',
            'table_name' => 'Push Only',
            'leadsy_entity_type' => 'lead',
            'sync_direction' => 'leadsy_to_lark',
            'is_active' => true,
        ]);

        $this->actingAs($ownerA, 'sanctum')
            ->postJson("/api/lark/base/mappings/{$pushOnlyTable->id}/sync", ['direction' => 'pull'])
            ->assertStatus(400);

        // Two-way mapping pre-flights & dispatches PullLarkBaseJob
        $twoWayTable = LarkBaseTable::create([
            'tenant_id' => $tenantA->id,
            'lark_integration_id' => $integration->id,
            'app_token' => 'app-pull',
            'table_id' => 'tbl-pull',
            'table_name' => 'Two Way Table',
            'leadsy_entity_type' => 'lead',
            'sync_direction' => 'two_way',
            'is_active' => true,
        ]);

        $this->actingAs($ownerA, 'sanctum')
            ->postJson("/api/lark/base/mappings/{$twoWayTable->id}/sync", ['direction' => 'pull'])
            ->assertOk()
            ->assertJsonPath('success', true);

        Queue::assertPushed(PullLarkBaseJob::class);

        // Verify syncRecordToLeadWithResult handles non-numeric leadsy_id, empty arrays, URL objects, BANTC, stage, and tenant-scoped owners
        $service = new LarkBaseService($integration);
        $result = $service->syncRecordToLeadWithResult($twoWayTable, 'rec-pull-1', [
            'record_id' => 'rec-pull-1',
            'fields' => [
                'Leadsy ID' => 'NOT-A-NUMBER',
                'Company Name' => [['text' => 'PT Pull Nusantara', 'type' => 'text']],
                'Website' => ['link' => 'https://pull.co.id', 'text' => 'Website'],
                'Phone' => [], // empty array MUST normalize to null, never "[]"
                'Business Category' => ['Enterprise', 'Cloud'],
                'Funnel Stage' => 'Qualification',
                'Owner/Sales' => [['email' => 'sales-alpha@example.com', 'name' => 'Sales Alpha']],
                'Presales' => [['email' => 'sales-beta@example.com', 'name' => 'Sales Beta Only']], // Other tenant -> MUST NOT assign!
                'Budget' => 'Rp 1 Miliar',
                'Needs' => 'CRM Automation',
            ],
        ], pushBackLeadsyId: false);

        $this->assertSame('added', $result['action']);
        $lead = $result['lead']->fresh();
        $this->assertSame($tenantA->id, $lead->tenant_id);
        $this->assertSame('PT Pull Nusantara', $lead->company_name);
        $this->assertSame('https://pull.co.id', $lead->website);
        $this->assertNull($lead->phone);
        $this->assertSame('Enterprise, Cloud', $lead->business_category);
        $this->assertSame($stage->id, $lead->funnel_stage_id);
        $this->assertSame($ownerA->id, $lead->owner_id);
        $this->assertNull($lead->presales_owner_id); // Tenant B user MUST NOT be linked!
        $this->assertSame('Rp 1 Miliar', $lead->budget);
        $this->assertSame('CRM Automation', $lead->needs);
    }

    public function test_save_base_mapping_extracts_app_token_from_full_lark_url(): void
    {
        $this->withoutMiddleware(CheckPermission::class);

        $tenant = Tenant::create(['name' => 'URL Tenant', 'slug' => 'url-tenant', 'status' => 'active']);
        $user = User::create([
            'tenant_id' => $tenant->id,
            'name' => 'Admin',
            'email' => 'admin-url@example.com',
            'password' => bcrypt('password'),
            'is_active' => true,
        ]);
        LarkIntegration::create([
            'tenant_id' => $tenant->id,
            'app_id' => 'cli_url',
            'app_secret_encrypted' => encrypt('secret'),
            'enabled_modules' => ['base' => true],
            'is_active' => true,
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/lark/base/mappings', [
                'app_token' => 'https://prasetia.sg.larksuite.com/base/FMEFb23gYaAOKssYZrDuULT4sJd?table=tbl123',
                'table_id' => 'tbl123',
                'table_name' => 'CRM Table',
                'sync_direction' => 'two_way',
                'is_active' => true,
            ]);

        $response->assertOk()
            ->assertJsonPath('data.app_token', 'FMEFb23gYaAOKssYZrDuULT4sJd');
    }
}
