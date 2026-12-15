<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Permission;
use App\Models\Role;
use App\Models\TaxCode;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class MultiTenantZeroTrustAuditTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Explicit, reviewed allowlist of models that reference `tenant_id`
     * without attaching the `BelongsToTenant` or `ScopesTaxonomyToTenant` trait.
     *
     * Every entry MUST have a strict architectural justification:
     * - Platform / auth bootstrap / webhook models queried before session exists
     * - Read-only global template fallback models (`tenant_id IS NULL`) guarded in controllers
     * - Cross-tenant membership resolution (`TenantMembership`) queried by IdentifyTenant
     *
     * @var list<string>
     */
    private const UNSCOPED_TENANT_MODEL_ALLOWLIST = [
        'AuditLog.php',
        'CurrencySetting.php',
        'ItemSetting.php',
        'LarkEvent.php',
        'LarkIntegration.php',
        'LarkSsoUser.php',
        'LeadIcpConfig.php',
        'QualificationParameterSet.php',
        'SecuritySetting.php',
        'TaxCode.php',
        'TenantMembership.php',
        'TenantSsoConfig.php',
        'WithholdingTaxCode.php',
    ];

    public function test_every_tenant_model_uses_tenant_scoping_or_is_explicitly_allowlisted(): void
    {
        $modelFiles = File::glob(app_path('Models/*.php'));
        $violations = [];

        foreach ($modelFiles as $path) {
            $basename = basename($path);
            $contents = File::get($path);

            if (! str_contains($contents, 'tenant_id')) {
                continue;
            }

            $hasScopeTrait = str_contains($contents, 'BelongsToTenant')
                || str_contains($contents, 'ScopesTaxonomyToTenant');

            if (! $hasScopeTrait && ! in_array($basename, self::UNSCOPED_TENANT_MODEL_ALLOWLIST, true)) {
                $violations[] = $basename;
            }
        }

        $this->assertSame(
            [],
            $violations,
            'Found models referencing tenant_id without BelongsToTenant/ScopesTaxonomyToTenant (and not in explicit allowlist): '.implode(', ', $violations)
        );
    }

    public function test_no_controller_contains_hardcoded_tenant_id_fallback_to_one(): void
    {
        $controllerFiles = File::allFiles(app_path('Http/Controllers'));
        $violations = [];

        foreach ($controllerFiles as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $contents = File::get($file->getPathname());
            if (preg_match('/tenant_id\s*(\?\?|\?:)\s*1\b/', $contents)) {
                $violations[] = $file->getRelativePathname();
            }
        }

        $this->assertSame(
            [],
            $violations,
            'Controllers must never fall back to tenant_id ?? 1 (use TenantContext::requireTenantId()): '.implode(', ', $violations)
        );
    }

    public function test_unassigned_saas_admin_fails_closed_on_document_numbering_o2c_and_newsletter(): void
    {
        $superAdmin = $this->createSuperAdmin(tenantId: null, email: 'unassigned-saas@platform.test');

        $this->actingAs($superAdmin)
            ->getJson('/api/settings/document-numbering')
            ->assertStatus(403);

        $this->actingAs($superAdmin)
            ->getJson('/api/settings/o2c/tax-codes')
            ->assertStatus(403);

        $this->actingAs($superAdmin)
            ->getJson('/api/lead-generator/newsletter')
            ->assertStatus(403);
    }

    public function test_o2c_settings_blocks_mutation_of_global_or_cross_tenant_tax_codes(): void
    {
        $tenantA = Tenant::create(['name' => 'Tenant Alpha', 'slug' => 'tenant-alpha', 'status' => 'active']);
        $tenantB = Tenant::create(['name' => 'Tenant Beta', 'slug' => 'tenant-beta', 'status' => 'active']);

        $userA = $this->createTenantAdmin($tenantA, 'admin-a@alpha.test');

        $globalTax = TaxCode::create([
            'tenant_id' => null,
            'tax_code' => 'PPN-GLOBAL',
            'tax_name' => 'Global PPN 11%',
            'tax_type' => 'VAT',
            'rate_percentage' => 11,
            'is_active' => true,
        ]);

        $tenantBTax = TaxCode::create([
            'tenant_id' => $tenantB->id,
            'tax_code' => 'PPN-BETA',
            'tax_name' => 'Beta Tax 12%',
            'tax_type' => 'VAT',
            'rate_percentage' => 12,
            'is_active' => true,
        ]);

        // Tenant A cannot mutate or delete a global (tenant_id = null) template
        $this->actingAs($userA)
            ->putJson("/api/settings/o2c/tax-codes/{$globalTax->id}", ['tax_name' => 'Hijacked Global'])
            ->assertStatus(403);

        $this->actingAs($userA)
            ->deleteJson("/api/settings/o2c/tax-codes/{$globalTax->id}")
            ->assertStatus(403);

        // Tenant A cannot mutate or delete Tenant B's tax code
        $this->actingAs($userA)
            ->putJson("/api/settings/o2c/tax-codes/{$tenantBTax->id}", ['tax_name' => 'Hijacked Beta'])
            ->assertStatus(403);

        $this->actingAs($userA)
            ->deleteJson("/api/settings/o2c/tax-codes/{$tenantBTax->id}")
            ->assertStatus(403);
    }

    public function test_tenant_membership_grants_explicit_cross_tenant_access_and_revocation_blocks_immediately(): void
    {
        $tenantA = Tenant::create(['name' => 'Workspace A', 'slug' => 'workspace-a', 'status' => 'active']);
        $tenantB = Tenant::create(['name' => 'Workspace B', 'slug' => 'workspace-b', 'status' => 'active']);

        $saasAdmin = $this->createSuperAdmin(tenantId: null, email: 'ops-admin@saas-platform.test');
        $tenantBUser = $this->createTenantAdmin($tenantB, 'owner@workspace-b.test');

        $leadA = Lead::create(['tenant_id' => $tenantA->id, 'company_name' => 'PT Rahasia Alpha']);
        $leadB = Lead::create(['tenant_id' => $tenantB->id, 'company_name' => 'PT Rahasia Beta']);

        // 1. Before membership: SaaS Admin is strictly denied access to Tenant B operational data & account controls
        $this->actingAs($saasAdmin)
            ->withHeader('X-Tenant-ID', (string) $tenantB->id)
            ->getJson('/api/leads')
            ->assertStatus(403);
        $this->flushHeaders();

        $this->actingAs($saasAdmin)
            ->postJson("/api/platform/tenants/{$tenantB->id}/impersonate")
            ->assertStatus(403);

        $this->actingAs($saasAdmin)
            ->getJson("/api/platform/tenants/{$tenantB->id}/export")
            ->assertStatus(403);

        $this->actingAs($saasAdmin)
            ->postJson("/api/platform/tenants/{$tenantB->id}/users/{$tenantBUser->id}/reset-password")
            ->assertStatus(403);

        $this->actingAs($saasAdmin)
            ->postJson("/api/platform/tenants/{$tenantB->id}/users/{$tenantBUser->id}/toggle-active")
            ->assertStatus(403);

        $this->actingAs($saasAdmin)
            ->getJson("/api/platform/tenants/{$tenantB->id}/deep")
            ->assertOk()
            ->assertJsonPath('data.data_access_restricted', true)
            ->assertJsonPath('data.has_tenant_access', false)
            ->assertJsonCount(0, 'data.users')
            ->assertJsonCount(0, 'data.recent_logs');

        // 2. Grant explicit active TenantMembership on Tenant B
        $membership = TenantMembership::create([
            'user_id' => $saasAdmin->id,
            'tenant_id' => $tenantB->id,
            'status' => TenantMembership::STATUS_ACTIVE,
            'invited_by' => $tenantBUser->id,
            'granted_at' => now(),
        ]);

        $this->assertTrue($saasAdmin->hasRegisteredEmailInTenant($tenantB->id));
        $this->assertFalse($saasAdmin->hasRegisteredEmailInTenant($tenantA->id));

        // Can now inspect Tenant B leads via X-Tenant-ID, and ONLY Tenant B leads (never Tenant A)
        $leadsResp = $this->actingAs($saasAdmin)
            ->withHeader('X-Tenant-ID', (string) $tenantB->id)
            ->getJson('/api/leads')
            ->assertOk();
        $this->flushHeaders();

        $leadsResp->assertSee('PT Rahasia Beta');
        $leadsResp->assertDontSee('PT Rahasia Alpha');

        // Still denied on Tenant A
        $this->actingAs($saasAdmin)
            ->withHeader('X-Tenant-ID', (string) $tenantA->id)
            ->getJson('/api/leads')
            ->assertStatus(403);
        $this->flushHeaders();

        // Tenant Deep now unlocks for Tenant B
        $this->actingAs($saasAdmin)
            ->getJson("/api/platform/tenants/{$tenantB->id}/deep")
            ->assertOk()
            ->assertJsonPath('data.data_access_restricted', false)
            ->assertJsonPath('data.has_tenant_access', true);

        // Impersonate now succeeds for Tenant B
        $this->actingAs($saasAdmin)
            ->postJson("/api/platform/tenants/{$tenantB->id}/impersonate")
            ->assertOk()
            ->assertJsonPath('success', true);

        // 3. Revoke TenantMembership -> access immediately revoked
        $membership->update([
            'status' => TenantMembership::STATUS_REVOKED,
            'revoked_at' => now(),
        ]);

        $this->assertFalse($saasAdmin->hasRegisteredEmailInTenant($tenantB->id));

        $this->actingAs($saasAdmin)
            ->withHeader('X-Tenant-ID', (string) $tenantB->id)
            ->getJson('/api/leads')
            ->assertStatus(403);
        $this->flushHeaders();

        $this->actingAs($saasAdmin)
            ->getJson("/api/platform/tenants/{$tenantB->id}/deep")
            ->assertOk()
            ->assertJsonPath('data.data_access_restricted', true)
            ->assertJsonCount(0, 'data.users');

        // Keep unused variable assertion explicit
        $this->assertNotNull($leadA->id);
        $this->assertNotNull($leadB->id);
    }

    public function test_identify_tenant_middleware_clears_static_tenant_context_after_request(): void
    {
        $tenant = Tenant::create(['name' => 'Context Cleanup Tenant', 'slug' => 'context-cleanup', 'status' => 'active']);
        $user = $this->createTenantAdmin($tenant, 'cleanup@tenant.test');

        $this->assertNull(TenantContext::getTenantId());

        $this->actingAs($user)
            ->getJson('/api/leads')
            ->assertOk();

        // Static TenantContext must be restored to null after the request completes
        $this->assertNull(TenantContext::getTenantId());
    }

    public function test_non_destructive_backfill_migration_populates_null_child_tenant_ids(): void
    {
        $tenantA = Tenant::create(['name' => 'Backfill Alpha', 'slug' => 'backfill-alpha', 'status' => 'active']);
        $tenantB = Tenant::create(['name' => 'Backfill Beta', 'slug' => 'backfill-beta', 'status' => 'active']);

        $leadA = Lead::create(['tenant_id' => $tenantA->id, 'company_name' => 'PT Backfill Alpha']);
        $leadB = Lead::create(['tenant_id' => $tenantB->id, 'company_name' => 'PT Backfill Beta']);

        $nullLogId = \Illuminate\Support\Facades\DB::table('lead_analysis_logs')->insertGetId([
            'tenant_id' => null,
            'lead_id' => $leadA->id,
            'analysis_type' => 'company_profile',
            'result_json' => json_encode(['summary' => 'ok']),
            'created_at' => now(),
        ]);

        $existingLogId = \Illuminate\Support\Facades\DB::table('lead_analysis_logs')->insertGetId([
            'tenant_id' => $tenantB->id,
            'lead_id' => $leadB->id,
            'analysis_type' => 'company_profile',
            'result_json' => json_encode(['summary' => 'existing']),
            'created_at' => now(),
        ]);

        $migration = require database_path('migrations/2026_12_15_000002_backfill_null_tenant_ids_safely.php');
        $migration->up();

        $this->assertDatabaseHas('lead_analysis_logs', [
            'id' => $nullLogId,
            'tenant_id' => $tenantA->id,
        ]);

        $this->assertDatabaseHas('lead_analysis_logs', [
            'id' => $existingLogId,
            'tenant_id' => $tenantB->id,
        ]);
    }

    private function createSuperAdmin(?int $tenantId, string $email): User
    {
        $role = Role::firstOrCreate(
            ['name' => 'superadmin'],
            ['display_name' => 'Superadmin', 'is_active' => true]
        );
        $this->attachCorePermissions($role);

        return User::factory()->create([
            'role_id' => $role->id,
            'tenant_id' => $tenantId,
            'email' => $email,
            'is_active' => true,
        ]);
    }

    private function createTenantAdmin(Tenant $tenant, string $email): User
    {
        $role = Role::firstOrCreate(
            ['name' => 'admin'],
            ['display_name' => 'Admin', 'is_active' => true]
        );
        $this->attachCorePermissions($role);

        return User::factory()->create([
            'role_id' => $role->id,
            'tenant_id' => $tenant->id,
            'email' => $email,
            'is_active' => true,
        ]);
    }

    private function attachCorePermissions(Role $role): void
    {
        $permNames = ['leads.view', 'leads.edit', 'settings.view', 'settings.edit'];
        $ids = [];
        foreach ($permNames as $name) {
            $ids[] = Permission::firstOrCreate(
                ['name' => $name],
                ['module' => explode('.', $name)[0], 'display_name' => $name]
            )->id;
        }
        $role->permissions()->syncWithoutDetaching($ids);
    }
}
