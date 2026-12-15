<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Strictly additive & non-destructive: introduces explicit multi-tenant
     * memberships so an existing login email can be explicitly granted or
     * revoked access to additional tenant workspaces without loosening
     * users.email global uniqueness or weakening zero-trust isolation.
     */
    public function up(): void
    {
        if (Schema::hasTable('tenant_memberships')) {
            return;
        }

        Schema::create('tenant_memberships', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('role_id')->nullable()->constrained('roles')->nullOnDelete();
            $table->string('status', 24)->default('active');
            $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('granted_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'tenant_id'], 'tenant_memberships_user_tenant_unique');
            $table->index(['tenant_id', 'status'], 'tenant_memberships_tenant_status_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tenant_memberships');
    }
};
