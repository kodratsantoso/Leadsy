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
                return Http::response(['code' => 0, 'data' => ['items' => [], 'has_more' => false]]);
            }
            if (str_contains($url, '/bitable/v1/apps/app-pull/tables/tbl-pull/records/search')) {
                static $pageCounter = 0;
                $pageCounter++;
                $reqPageSize = 1;
                if (preg_match('/page_size=(\d+)/', $url, $m)) {
                    $reqPageSize = (int) $m[1];
                }
                $items = [];
                if ($pageCounter === 1) {
                    $items[] = [
                        'record_id' => 'rec-pull-page1',
                        'fields' => [
                            'Company Name' => [['text' => 'PT Halaman Satu', 'type' => 'text']],
                            'Status' => 'Qualified',
                            'Phone' => '+62 812-3456-7890 / +62 811-9988-7766-5544',
                        ],
                    ];
                } else {
                    for ($i = 0; $i < min($reqPageSize, 100); $i++) {
                        $items[] = [
                            'record_id' => "rec-pull-p{$pageCounter}-{$i}",
                            'fields' => [
                                'Company Name' => [['text' => "PT Batch {$pageCounter}-{$i}", 'type' => 'text']],
                            ],
                        ];
                    }
                }

                return Http::response([
                    'code' => 0,
                    'data' => [
                        'has_more' => true,
                        'page_token' => 'next-page-token-' . ($pageCounter + 1),
                        'items' => $items,
                    ],
                ]);
            }
            if (str_contains($url, '/bitable/v1/apps/app-pull/tables/tbl-pull/records/batch_update')) {
                return Http::response(['code' => 0, 'data' => ['records' => []]]);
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
            ->postJson("/api/lark/base/mappings/{$twoWayTable->id}/sync", ['direction' => 'pull', 'limit' => 1])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('added_count', 1)
            ->assertJsonPath('synced_count', 1);

        // Verify PostgreSQL-safe normalization on immediate pull: Status "Qualified" -> "eligible", Phone truncated to 30 chars
        $pulledPage1 = Lead::where('tenant_id', $tenantA->id)->where('company_name', 'PT Halaman Satu')->first();
        $this->assertNotNull($pulledPage1);
        $this->assertSame('eligible', $pulledPage1->qualification_status);
        $this->assertLessThanOrEqual(30, mb_strlen((string) $pulledPage1->phone));

        // When limit > synchronous window (200) & has_more = true, continuation PullLarkBaseJob is dispatched
        $this->actingAs($ownerA, 'sanctum')
            ->postJson("/api/lark/base/mappings/{$twoWayTable->id}/sync", ['direction' => 'pull', 'limit' => 500])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('background_continuing', true);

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

    public function test_push_sets_user_id_type_for_tenant_user_ids_normalizes_urls_and_deduplicates_updates(): void
    {
        $this->withoutMiddleware(CheckPermission::class);
        Http::preventStrayRequests();

        $capturedCreateUrls = [];
        $capturedCreateRecords = [];
        $capturedUpdateRecords = [];

        Http::fake(function (Request $request) use (&$capturedCreateUrls, &$capturedCreateRecords, &$capturedUpdateRecords) {
            $url = $request->url();

            if (str_contains($url, '/auth/v3/tenant_access_token/internal')) {
                return Http::response(['code' => 0, 'tenant_access_token' => 'tenant-token']);
            }

            if (str_contains($url, '/fields')) {
                return Http::response([
                    'code' => 0,
                    'data' => [
                        'has_more' => false,
                        'items' => [
                            ['field_name' => 'Company Name', 'type' => 1, 'ui_type' => 'Text'],
                            ['field_name' => 'Website', 'type' => 15, 'ui_type' => 'Url'],
                            ['field_name' => 'Owner/Sales', 'type' => 11, 'ui_type' => 'User'],
                        ],
                    ],
                ]);
            }

            if (str_contains($url, '/records/batch_create')) {
                $capturedCreateUrls[] = $url;
                $records = $request->data()['records'] ?? [];
                $capturedCreateRecords = array_merge($capturedCreateRecords, $records);

                return Http::response([
                    'code' => 0,
                    'data' => [
                        'records' => array_map(fn ($_, $i) => ['record_id' => 'rec-cr-' . $i], $records, array_keys($records)),
                    ],
                ]);
            }

            if (str_contains($url, '/records/batch_update')) {
                $records = $request->data()['records'] ?? [];
                $capturedUpdateRecords = array_merge($capturedUpdateRecords, $records);

                return Http::response([
                    'code' => 0,
                    'data' => [
                        'records' => array_map(fn ($r) => ['record_id' => $r['record_id']], $records),
                    ],
                ]);
            }

            return Http::response(['code' => 0, 'data' => []]);
        });

        $tenant = Tenant::create(['name' => 'Push Fix Tenant', 'slug' => 'push-fix-tenant', 'status' => 'active']);
        $user = User::create([
            'tenant_id' => $tenant->id,
            'name' => 'Sales User',
            'email' => 'sales-fix@example.com',
            'password' => bcrypt('password'),
            'is_active' => true,
        ]);

        // LarkSsoService stores tenant user_id (non-ou_ prefix)
        LarkSsoUser::create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'lark_user_id' => '8f3c2a1b',
            'lark_email' => $user->email,
            'lark_name' => $user->name,
        ]);

        $integration = LarkIntegration::create([
            'tenant_id' => $tenant->id,
            'app_id' => 'cli_push_fix',
            'app_secret_encrypted' => encrypt('secret'),
            'enabled_modules' => ['base' => true],
            'is_active' => true,
        ]);

        $baseTable = LarkBaseTable::create([
            'tenant_id' => $tenant->id,
            'lark_integration_id' => $integration->id,
            'app_token' => 'app-fix',
            'table_id' => 'tbl-fix',
            'table_name' => 'CRM Fix',
            'leadsy_entity_type' => 'lead',
            'sync_direction' => 'two_way',
            'field_mapping' => [
                'company_name' => 'Company Name',
                'website' => 'Website',
                'owner' => 'Owner/Sales',
            ],
            'is_active' => true,
        ]);

        // Lead 1: schemeless website + owner with tenant user_id + existing record_id
        Lead::withoutEvents(fn () => Lead::create([
            'tenant_id' => $tenant->id,
            'company_name' => 'PT URL Tanpa HTTPS',
            'website' => 'www.tanpahttps.co.id',
            'owner_id' => $user->id,
            'external_id' => 'rec-shared-1',
            'lark_base_id' => 'app-fix',
            'lark_table_id' => 'tbl-fix',
        ]));

        // Lead 2: invalid placeholder website ("-") + duplicate stale external_id (must NOT duplicate in batch_update)
        Lead::withoutEvents(fn () => Lead::create([
            'tenant_id' => $tenant->id,
            'company_name' => 'PT Invalid URL',
            'website' => '-',
            'owner_id' => $user->id,
            'external_id' => 'rec-shared-1',
            'lark_base_id' => 'app-fix',
            'lark_table_id' => 'tbl-fix',
        ]));

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/lark/base/mappings/{$baseTable->id}/sync", ['direction' => 'push'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('synced_count', 2)
            ->assertJsonPath('updated_count', 1)
            ->assertJsonPath('added_count', 1);

        // batch_create must include user_id_type=user_id because lark_user_id is non-ou_
        $this->assertNotEmpty($capturedCreateUrls);
        $this->assertStringContainsString('user_id_type=user_id', $capturedCreateUrls[0]);

        // Lead 1 URL auto-prefixed with https://
        $this->assertCount(1, $capturedUpdateRecords);
        $updatedFields = (array) $capturedUpdateRecords[0]['fields'];
        $this->assertSame('https://www.tanpahttps.co.id', $updatedFields['Website']['link'] ?? null);

        // Lead 2 invalid "-" URL dropped instead of causing URLFieldConvFail
        $this->assertCount(1, $capturedCreateRecords);
        $createdFields = (array) $capturedCreateRecords[0]['fields'];
        $this->assertArrayNotHasKey('Website', $createdFields);
    }

    public function test_push_eager_load_columns_exist_in_schema_and_pull_into_second_table_reuses_lead_source(): void
    {
        // SQLite silently treats unknown double-quoted columns as strings, so assert real column names
        // explicitly (a wrong morph column name caused a production PostgreSQL 500 on Push).
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumns('confidentiality_assessments', ['entity_type', 'entity_id', 'score']));
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumns('lead_ai_evaluations', ['lead_id', 'eligibility_reason', 'presales_analysis', 'presales_recommendation']));
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumns('lark_sso_users', ['user_id', 'lark_user_id']));

        $this->withoutMiddleware(CheckPermission::class);
        Queue::fake();

        $tenant = Tenant::create(['name' => 'Multi Table Tenant', 'slug' => 'multi-table-tenant', 'status' => 'active']);
        $user = User::create([
            'tenant_id' => $tenant->id,
            'name' => 'Admin Multi',
            'email' => 'multi-table@example.com',
            'password' => bcrypt('password'),
            'is_active' => true,
        ]);
        $integration = LarkIntegration::create([
            'tenant_id' => $tenant->id,
            'app_id' => 'cli_multi',
            'app_secret_encrypted' => encrypt('secret'),
            'enabled_modules' => ['base' => true],
            'is_active' => true,
        ]);

        $tableA = LarkBaseTable::create([
            'tenant_id' => $tenant->id, 'lark_integration_id' => $integration->id,
            'app_token' => 'app-multi', 'table_id' => 'tbl-a', 'table_name' => 'Table A',
            'leadsy_entity_type' => 'lead', 'sync_direction' => 'lark_to_leadsy', 'is_active' => true,
        ]);
        $tableB = LarkBaseTable::create([
            'tenant_id' => $tenant->id, 'lark_integration_id' => $integration->id,
            'app_token' => 'app-multi', 'table_id' => 'tbl-b', 'table_name' => 'Table B',
            'leadsy_entity_type' => 'lead', 'sync_direction' => 'lark_to_leadsy', 'is_active' => true,
        ]);

        Http::fake(['*' => Http::response(['code' => 0, 'tenant_access_token' => 't', 'data' => []])]);
        $service = new LarkBaseService($integration);

        $first = $service->syncRecordToLeadWithResult($tableA, 'rec-a-1', [
            'record_id' => 'rec-a-1',
            'fields' => ['Company Name' => 'PT Shared Lead'],
        ], pushBackLeadsyId: false);
        $this->assertSame('added', $first['action']);

        // Same company pulled from a second table must NOT violate lead_sources_identity_unique
        $second = $service->syncRecordToLeadWithResult($tableB, 'rec-b-1', [
            'record_id' => 'rec-b-1',
            'fields' => ['Company Name' => 'PT Shared Lead'],
        ], pushBackLeadsyId: false);
        $this->assertContains($second['action'], ['updated', 'skipped']);
        $this->assertNotSame('failed', $second['action']);

        // Two Lark rows for the same Leadsy lead in ONE table: duplicate is skipped (warning), not failed
        $dup = $service->syncRecordToLeadWithResult($tableA, 'rec-a-dup', [
            'record_id' => 'rec-a-dup',
            'fields' => ['Company Name' => 'PT Shared Lead', 'Leadsy ID' => (string) $first['lead_id']],
        ], pushBackLeadsyId: false);
        $this->assertSame('skipped', $dup['action']);
        $this->assertStringContainsString('Duplikat', (string) $dup['reason']);
    }

    public function test_pull_unwraps_formula_lookup_values_and_falls_back_to_get_records_on_search_error(): void
    {
        $this->withoutMiddleware(CheckPermission::class);
        Http::preventStrayRequests();
        Queue::fake();

        Http::fake(function (Request $request) {
            $url = $request->url();
            if (str_contains($url, '/auth/v3/tenant_access_token/internal')) {
                return Http::response(['code' => 0, 'tenant_access_token' => 'tenant-token']);
            }
            if (str_contains($url, '/fields')) {
                return Http::response(['code' => 0, 'data' => ['items' => [], 'has_more' => false]]);
            }
            // Simulate /records/search failing -> must fall back to GET /records
            if (str_contains($url, '/records/search')) {
                return Http::response(['code' => 99991663, 'msg' => 'search not supported'], 400);
            }
            if ($request->method() === 'GET' && str_contains($url, '/records')) {
                return Http::response([
                    'code' => 0,
                    'data' => [
                        'has_more' => false,
                        'items' => [
                            [
                                'record_id' => 'rec-formula-1',
                                'fields' => [
                                    'Company Name' => ['type' => 1, 'value' => [['text' => 'PT Formula Lookup', 'type' => 'text']]],
                                    'Status' => 'Follow Up',
                                    'Email' => ['type' => 1, 'value' => [['text' => 'info@formula.co.id', 'type' => 'text']]],
                                ],
                            ],
                        ],
                    ],
                ]);
            }

            return Http::response(['code' => 0, 'data' => []]);
        });

        $tenant = Tenant::create(['name' => 'Formula Tenant', 'slug' => 'formula-tenant', 'status' => 'active']);
        $user = User::create([
            'tenant_id' => $tenant->id,
            'name' => 'Formula User',
            'email' => 'formula@example.com',
            'password' => bcrypt('password'),
            'is_active' => true,
        ]);
        $integration = LarkIntegration::create([
            'tenant_id' => $tenant->id,
            'app_id' => 'cli_formula',
            'app_secret_encrypted' => encrypt('secret'),
            'enabled_modules' => ['base' => true],
            'is_active' => true,
        ]);
        $baseTable = LarkBaseTable::create([
            'tenant_id' => $tenant->id,
            'lark_integration_id' => $integration->id,
            'app_token' => 'app-formula',
            'table_id' => 'tbl-formula',
            'table_name' => 'Formula Table',
            'leadsy_entity_type' => 'lead',
            'sync_direction' => 'lark_to_leadsy',
            'is_active' => true,
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/lark/base/mappings/{$baseTable->id}/sync", ['direction' => 'pull'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('added_count', 1);

        $lead = Lead::where('tenant_id', $tenant->id)->where('company_name', 'PT Formula Lookup')->first();
        $this->assertNotNull($lead);
        $this->assertSame('info@formula.co.id', $lead->email);
        $this->assertSame('potential', $lead->qualification_status);
    }

    public function test_push_dispatches_background_continuation_job_when_pending_leads_exceed_immediate_batch(): void
    {
        $this->withoutMiddleware(CheckPermission::class);
        Http::preventStrayRequests();
        Queue::fake();

        Http::fake(function (Request $request) {
            $url = $request->url();
            if (str_contains($url, '/auth/v3/tenant_access_token/internal')) {
                return Http::response(['code' => 0, 'tenant_access_token' => 'tenant-token']);
            }
            if (str_contains($url, '/fields')) {
                return Http::response([
                    'code' => 0,
                    'data' => [
                        'has_more' => false,
                        'items' => [
                            ['field_name' => 'Company Name', 'type' => 1, 'ui_type' => 'Text'],
                        ],
                    ],
                ]);
            }
            if (str_contains($url, '/records/batch_create')) {
                $records = $request->data()['records'] ?? [];

                return Http::response([
                    'code' => 0,
                    'data' => [
                        'records' => array_map(fn ($_, $i) => ['record_id' => 'rec-bg-' . uniqid() . '-' . $i], $records, array_keys($records)),
                    ],
                ]);
            }

            return Http::response(['code' => 0, 'data' => []]);
        });

        $tenant = Tenant::create(['name' => 'BG Push Tenant', 'slug' => 'bg-push-tenant', 'status' => 'active']);
        $user = User::create([
            'tenant_id' => $tenant->id,
            'name' => 'BG Push User',
            'email' => 'bg-push@example.com',
            'password' => bcrypt('password'),
            'is_active' => true,
        ]);
        $integration = LarkIntegration::create([
            'tenant_id' => $tenant->id,
            'app_id' => 'cli_bg_push',
            'app_secret_encrypted' => encrypt('secret'),
            'enabled_modules' => ['base' => true],
            'is_active' => true,
        ]);
        $baseTable = LarkBaseTable::create([
            'tenant_id' => $tenant->id,
            'lark_integration_id' => $integration->id,
            'app_token' => 'app-bg-push',
            'table_id' => 'tbl-bg-push',
            'table_name' => 'BG Push Table',
            'leadsy_entity_type' => 'lead',
            'sync_direction' => 'two_way',
            'field_mapping' => ['company_name' => 'Company Name'],
            'is_active' => true,
        ]);

        // Create 105 pending leads (>100 immediate batch limit)
        for ($i = 1; $i <= 105; $i++) {
            Lead::withoutEvents(fn () => Lead::create([
                'tenant_id' => $tenant->id,
                'company_name' => "PT BG Push {$i}",
            ]));
        }

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/lark/base/mappings/{$baseTable->id}/sync", ['direction' => 'push', 'limit' => 500])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('background_continuing', true)
            ->assertJsonPath('added_count', 100);

        Queue::assertPushed(\App\Jobs\PushLarkBaseJob::class);

        // Execute the queued background job and verify remaining 5 leads are pushed
        (new \App\Jobs\PushLarkBaseJob($baseTable->id, 500, 100))->handle();
        $this->assertSame(105, LarkBaseRecordMapping::where('lark_base_table_id', $baseTable->id)->count());
    }
}
