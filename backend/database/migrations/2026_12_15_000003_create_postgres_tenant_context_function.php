<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Prepares PostgreSQL session-context infrastructure for defense-in-depth
     * Row-Level Security (RLS) by creating `app_current_tenant_id()`, which
     * safely parses the `app.current_tenant_id` GUC set per-request by
     * `TenantDatabaseContextService`. Safe no-op on SQLite test connections.
     */
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION app_current_tenant_id()
            RETURNS BIGINT
            LANGUAGE SQL
            STABLE
            AS $$
                SELECT CASE
                    WHEN NULLIF(current_setting('app.current_tenant_id', true), '') ~ '^-?[0-9]+$'
                    THEN NULLIF(current_setting('app.current_tenant_id', true), '')::BIGINT
                    ELSE NULL
                END;
            $$;
        SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared('DROP FUNCTION IF EXISTS app_current_tenant_id();');
    }
};
