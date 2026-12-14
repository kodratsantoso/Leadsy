<?php

namespace App\Jobs;

use App\Models\LarkBaseTable;
use App\Models\LarkIntegration;
use App\Models\Lead;
use App\Services\Lark\LarkBaseService;
use App\Support\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SyncLeadToLarkBaseJob implements ShouldQueue
{
    use Queueable;

    protected $leadId;

    /**
     * Create a new job instance.
     */
    public function __construct($leadId)
    {
        $this->leadId = $leadId;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $lead = TenantContext::withoutTenantScope(fn () => Lead::find($this->leadId));
        if (! $lead || ! $lead->tenant_id) {
            return;
        }

        TenantContext::withTenant((int) $lead->tenant_id, function () use ($lead) {
            $integration = LarkIntegration::where('tenant_id', $lead->tenant_id)->where('is_active', true)->first();
            if (! $integration) {
                return;
            }

            $larkBaseService = new LarkBaseService($integration);
            $baseTables = LarkBaseTable::where('tenant_id', $lead->tenant_id)->where('is_active', true)->get();

            foreach ($baseTables as $baseTable) {
                if (! $baseTable->allowsPush()) {
                    continue;
                }
                $fieldDefinitions = [];
                try {
                    $fieldDefinitions = $larkBaseService->listFields($baseTable->app_token, $baseTable->table_id)['items'] ?? [];
                } catch (\Exception $e) {
                    // proceed without exact definitions
                }
                $larkBaseService->upsertLeadWithResult($lead, $baseTable, $fieldDefinitions);
            }
        });
    }
}
