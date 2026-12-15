<?php

namespace App\Services\Security;

use Illuminate\Support\Facades\DB;

/**
 * Synchronizes the active PHP TenantContext into PostgreSQL's session GUC
 * (`app.current_tenant_id`) as a defense-in-depth foundation for database
 * Row-Level Security (RLS) policies and SQL-level audit diagnostics.
 *
 * Safe no-op on non-PostgreSQL drivers (such as SQLite in-memory tests).
 */
class TenantDatabaseContextService
{
    public const GUC_NAME = 'app.current_tenant_id';

    public static function apply(?int $tenantId): void
    {
        try {
            if (! app()->bound('db')) {
                return;
            }

            $connection = DB::connection();
            if ($connection->getDriverName() !== 'pgsql') {
                return;
            }

            $value = $tenantId !== null ? (string) $tenantId : '';
            $connection->select("SELECT set_config(?, ?, false)", [self::GUC_NAME, $value]);
        } catch (\Throwable) {
            // Never disrupt request flow if DB connection is unavailable or bootstrapping
        }
    }

    public static function clear(): void
    {
        static::apply(null);
    }
}
