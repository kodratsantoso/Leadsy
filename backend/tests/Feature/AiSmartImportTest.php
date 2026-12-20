<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\LeadQuotation;
use App\Models\LeadSalesOrder;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductTier;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AI\AiOrchestrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class AiSmartImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_products_ai_smart_import_analyzes_and_upserts_products_and_tiers(): void
    {
        $tenantA = Tenant::create(['name' => 'Tenant Alpha', 'slug' => 'alpha-import', 'status' => 'active']);
        $tenantB = Tenant::create(['name' => 'Tenant Beta', 'slug' => 'beta-import', 'status' => 'active']);

        $userA = $this->createUserWithPermissions($tenantA, ['products.edit'], 'prod-admin@alpha.test');

        $existingProduct = Product::create([
            'tenant_id' => $tenantA->id,
            'name' => 'Leadsy CRM',
            'category' => 'Legacy CRM',
            'status' => 'active',
        ]);

        // Same product name in Tenant B MUST NOT be touched
        $tenantBProduct = Product::create([
            'tenant_id' => $tenantB->id,
            'name' => 'Leadsy CRM',
            'category' => 'Beta Untouched',
            'status' => 'active',
        ]);

        $mockAi = Mockery::mock(AiOrchestrationService::class);
        $mockAi->shouldReceive('call')
            ->once()
            ->andReturn([
                'success' => true,
                'model' => 'gpt-4o-mini',
                'content' => json_encode([
                    'mapping' => [
                        'name' => 'Nama Produk',
                        'category' => 'Kategori',
                        'price' => 'Harga Bulanan',
                        'billing_period' => 'Siklus',
                    ],
                ]),
            ]);
        $this->app->instance(AiOrchestrationService::class, $mockAi);

        $rows = [
            ['Nama Produk' => 'Leadsy CRM', 'Kategori' => 'AI Sales Suite', 'Harga Bulanan' => 'Rp 1.500.000', 'Siklus' => 'monthly'],
            ['Nama Produk' => 'Field Force NFC', 'Kategori' => 'Mobile App', 'Harga Bulanan' => '2500000', 'Siklus' => 'yearly'],
            ['Nama Produk' => '', 'Kategori' => 'Invalid Empty', 'Harga Bulanan' => '100', 'Siklus' => 'monthly'],
        ];

        $analyzeResp = $this->actingAs($userA, 'sanctum')
            ->postJson('/api/ai-import/analyze', [
                'entity_type' => 'products',
                'headers' => ['Nama Produk', 'Kategori', 'Harga Bulanan', 'Siklus'],
                'rows' => $rows,
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.ai_used', true)
            ->assertJsonPath('data.summary.create_count', 1)
            ->assertJsonPath('data.summary.update_count', 1)
            ->assertJsonPath('data.summary.invalid_count', 1);

        $mapping = $analyzeResp->json('data.mapping');

        $this->actingAs($userA, 'sanctum')
            ->postJson('/api/ai-import/commit', [
                'entity_type' => 'products',
                'rows' => $rows,
                'mapping' => $mapping,
            ])
            ->assertOk()
            ->assertJsonPath('data.created_count', 1)
            ->assertJsonPath('data.updated_count', 1)
            ->assertJsonPath('data.skipped_count', 1);

        $this->assertSame('AI Sales Suite', $existingProduct->fresh()->category);
        $this->assertSame('Beta Untouched', $tenantBProduct->fresh()->category);

        $newProduct = Product::where('tenant_id', $tenantA->id)->where('name', 'Field Force NFC')->first();
        $this->assertNotNull($newProduct);
        $tier = ProductTier::where('product_id', $newProduct->id)->first();
        $this->assertNotNull($tier);
        $this->assertEquals(2500000.0, (float) $tier->price);
    }

    public function test_leads_quotations_and_sales_orders_smart_import_upsert_within_tenant(): void
    {
        $tenant = Tenant::create(['name' => 'O2C Import Tenant', 'slug' => 'o2c-import', 'status' => 'active']);
        $user = $this->createUserWithPermissions($tenant, ['leads.create', 'leads.edit'], 'ops@o2c.test');

        $mockAi = Mockery::mock(AiOrchestrationService::class);
        $mockAi->shouldReceive('call')->andReturn(['success' => false, 'content' => null]); // exercises heuristic fallback cleanly
        $this->app->instance(AiOrchestrationService::class, $mockAi);

        // 1. Leads import
        $leadRows = [
            ['Company Name' => 'PT Nusantara Jaya', 'Email' => 'halo@nusantara.co.id', 'PIC' => 'Budi', 'WhatsApp' => '+628123456789'],
        ];
        $leadAnalyze = $this->actingAs($user, 'sanctum')
            ->postJson('/api/ai-import/analyze', [
                'entity_type' => 'leads',
                'headers' => ['Company Name', 'Email', 'PIC', 'WhatsApp'],
                'rows' => $leadRows,
            ])
            ->assertOk()
            ->assertJsonPath('data.summary.create_count', 1);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/ai-import/commit', [
                'entity_type' => 'leads',
                'rows' => $leadRows,
                'mapping' => $leadAnalyze->json('data.mapping'),
            ])
            ->assertOk()
            ->assertJsonPath('data.created_count', 1);

        $this->assertDatabaseHas('leads', ['tenant_id' => $tenant->id, 'company_name' => 'PT Nusantara Jaya']);

        // 2. Quotations / Opportunities import
        $quoteRows = [
            ['Quote No' => 'QT-EXT-001', 'Customer' => 'PT Nusantara Jaya', 'Total Amount' => '15000000', 'Status' => 'sent'],
        ];
        $quoteAnalyze = $this->actingAs($user, 'sanctum')
            ->postJson('/api/ai-import/analyze', [
                'entity_type' => 'quotations',
                'headers' => ['Quote No', 'Customer', 'Total Amount', 'Status'],
                'rows' => $quoteRows,
            ])
            ->assertOk();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/ai-import/commit', [
                'entity_type' => 'quotations',
                'rows' => $quoteRows,
                'mapping' => $quoteAnalyze->json('data.mapping'),
            ])
            ->assertOk()
            ->assertJsonPath('data.errors', [])
            ->assertJsonPath('data.created_count', 1);

        $this->assertSame(1, LeadQuotation::whereHas('lead', fn ($q) => $q->where('tenant_id', $tenant->id))->where('quotation_number', 'QT-EXT-001')->count());

        // 3. Sales Orders import (create + upsert)
        $soRows = [
            ['SO Number' => 'SO-EXT-99', 'Customer Name' => 'PT Baru Maju', 'Grand Total' => '25000000', 'Order Status' => 'confirmed'],
        ];
        $soAnalyze = $this->actingAs($user, 'sanctum')
            ->postJson('/api/ai-import/analyze', [
                'entity_type' => 'sales_orders',
                'headers' => ['SO Number', 'Customer Name', 'Grand Total', 'Order Status'],
                'rows' => $soRows,
            ])
            ->assertOk();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/ai-import/commit', [
                'entity_type' => 'sales_orders',
                'rows' => $soRows,
                'mapping' => $soAnalyze->json('data.mapping'),
            ])
            ->assertOk()
            ->assertJsonPath('data.created_count', 1);

        // Re-importing same SO number updates instead of duplicating
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/ai-import/commit', [
                'entity_type' => 'sales_orders',
                'rows' => [['SO Number' => 'SO-EXT-99', 'Customer Name' => 'PT Baru Maju', 'Grand Total' => '30000000', 'Order Status' => 'fulfilled']],
                'mapping' => $soAnalyze->json('data.mapping'),
            ])
            ->assertOk()
            ->assertJsonPath('data.updated_count', 1)
            ->assertJsonPath('data.created_count', 0);

        $so = LeadSalesOrder::whereHas('lead', fn ($q) => $q->where('tenant_id', $tenant->id))->where('sales_order_number', 'SO-EXT-99')->first();
        $this->assertNotNull($so);
        $this->assertEquals(30000000.0, (float) $so->total_amount);
    }

    public function test_unassigned_saas_admin_fails_closed_on_ai_smart_import(): void
    {
        $role = Role::firstOrCreate(['name' => 'superadmin'], ['display_name' => 'Superadmin', 'is_active' => true]);
        $unassignedAdmin = User::factory()->create([
            'role_id' => $role->id,
            'tenant_id' => null,
            'is_active' => true,
        ]);

        $this->actingAs($unassignedAdmin, 'sanctum')
            ->postJson('/api/ai-import/analyze', [
                'entity_type' => 'products',
                'headers' => ['Name'],
                'rows' => [['Name' => 'Test']],
            ])
            ->assertStatus(403);
    }

    private function createUserWithPermissions(Tenant $tenant, array $permNames, string $email): User
    {
        $role = Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin', 'is_active' => true]);
        $ids = [];
        foreach ($permNames as $permName) {
            $ids[] = Permission::firstOrCreate(
                ['name' => $permName],
                ['module' => explode('.', $permName)[0], 'display_name' => $permName]
            )->id;
        }
        $role->permissions()->syncWithoutDetaching($ids);

        return User::factory()->create([
            'tenant_id' => $tenant->id,
            'role_id' => $role->id,
            'email' => $email,
            'is_active' => true,
        ]);
    }
}
