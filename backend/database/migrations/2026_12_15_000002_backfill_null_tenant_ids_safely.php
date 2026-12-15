<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Strictly additive and non-destructive backfill: populates NULL tenant_id
     * values on operational child records by inheriting tenant_id from their
     * authoritative parent record (leads, lark_base_tables, qualification_workflows).
     * Never deletes, truncates, or drops any rows or columns.
     */
    public function up(): void
    {
        if (Schema::hasTable('leads') && Schema::hasColumn('leads', 'tenant_id')) {
            $leadChildTables = [
                'lead_activities',
                'lead_sources',
                'lead_scores',
                'lead_score_breakdowns',
                'lead_qualifications',
                'lead_analysis_logs',
                'lead_company_news',
                'lead_business_signals',
                'lead_news_intelligence_analyses',
                'lead_cadence_enrollments',
                'lead_contacts',
            ];

            foreach ($leadChildTables as $table) {
                $this->backfillFromParent($table, 'lead_id', 'leads');
            }
        }

        if (Schema::hasTable('lark_base_tables') && Schema::hasColumn('lark_base_tables', 'tenant_id')) {
            $this->backfillFromParent('lark_base_record_mappings', 'lark_base_table_id', 'lark_base_tables');
        }

        if (Schema::hasTable('qualification_workflows') && Schema::hasColumn('qualification_workflows', 'tenant_id')) {
            $this->backfillFromParent('qualification_workflow_reviews', 'workflow_id', 'qualification_workflows');
        }

        if (Schema::hasTable('leads') && Schema::hasColumn('leads', 'tenant_id')) {
            $this->backfillFromParent('qualification_workflow_reviews', 'lead_id', 'leads');
        }
    }

    /**
     * Intentionally a no-op so rolling back migrations never wipes tenant ownership.
     */
    public function down(): void
    {
        // Non-destructive: do not clear backfilled tenant_id values.
    }

    private function backfillFromParent(string $childTable, string $foreignKey, string $parentTable): void
    {
        if (
            ! Schema::hasTable($childTable)
            || ! Schema::hasColumn($childTable, 'tenant_id')
            || ! Schema::hasColumn($childTable, $foreignKey)
        ) {
            return;
        }

        DB::statement("
            UPDATE {$childTable}
            SET tenant_id = (
                SELECT {$parentTable}.tenant_id
                FROM {$parentTable}
                WHERE {$parentTable}.id = {$childTable}.{$foreignKey}
            )
            WHERE {$childTable}.tenant_id IS NULL
              AND {$childTable}.{$foreignKey} IS NOT NULL
              AND EXISTS (
                  SELECT 1
                  FROM {$parentTable}
                  WHERE {$parentTable}.id = {$childTable}.{$foreignKey}
                    AND {$parentTable}.tenant_id IS NOT NULL
              )
        ");
    }
};
