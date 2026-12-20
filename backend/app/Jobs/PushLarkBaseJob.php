<?php

namespace App\Jobs;

use App\Models\LarkBaseRecordMapping;
use App\Models\LarkBaseTable;
use App\Models\LarkIntegration;
use App\Models\Lead;
use App\Services\Lark\LarkBaseService;
use App\Support\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PushLarkBaseJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Stay safely under Horizon supervisor timeout (240s) & Redis retry_after (300s).
     */
    public int $timeout = 220;

    public int $tries = 2;

    protected int $baseTableId;

    protected int $limit;

    protected int $processedSoFar;

    public function __construct(int $baseTableId, int $limit = 10000, int $processedSoFar = 0)
    {
        $this->baseTableId = $baseTableId;
        $this->limit = $limit;
        $this->processedSoFar = $processedSoFar;
    }

    public function handle(): void
    {
        $startedAt = microtime(true);
        $baseTable = TenantContext::withoutTenantScope(fn () => LarkBaseTable::find($this->baseTableId));
        if (! $baseTable || ! $baseTable->is_active || ! $baseTable->allowsPush()) {
            return;
        }

        $integration = LarkIntegration::where('tenant_id', $baseTable->tenant_id)
            ->where('is_active', true)
            ->first();

        if (! $integration) {
            return;
        }

        TenantContext::withTenant((int) $baseTable->tenant_id, function () use ($baseTable, $integration, $startedAt) {
            $service = new LarkBaseService($integration);
            $fieldDefinitions = $service->listAllFields($baseTable->app_token, $baseTable->table_id);

            $remainingBudget = max(0, $this->limit - $this->processedSoFar);
            if ($remainingBudget <= 0) {
                return;
            }

            $processed = $this->processedSoFar;
            $batchSize = min(100, $remainingBudget);
            $excludedLeadIds = [];

            while ($processed < $this->limit) {
                $query = self::pendingLeadsQuery($baseTable);
                if (! empty($excludedLeadIds)) {
                    $query->whereNotIn('leads.id', $excludedLeadIds);
                }
                $leads = $query->limit(min($batchSize, $this->limit - $processed))->get();

                if ($leads->isEmpty()) {
                    break;
                }

                $existingMappingsByLeadId = LarkBaseRecordMapping::where('lark_base_table_id', $baseTable->id)
                    ->where('leadsy_entity_type', 'lead')
                    ->whereIn('leadsy_entity_id', $leads->pluck('id')->map(fn ($id) => (string) $id)->all())
                    ->get()
                    ->keyBy('leadsy_entity_id');

                $creates = [];
                $updates = [];
                $leadsForCreate = [];
                $leadsByLarkRecordId = [];

                foreach ($leads as $lead) {
                    $processed++;
                    $fields = LarkBaseService::mapLeadToBaseFields(
                        $lead,
                        $baseTable->field_mapping ?: LarkBaseService::DEFAULT_LEAD_FIELD_MAPPING,
                        $fieldDefinitions
                    );

                    if (empty($fields)) {
                        // Mark as synced so an empty lead does not loop forever
                        $mapping = $existingMappingsByLeadId->get((string) $lead->id);
                        if ($mapping) {
                            $mapping->update([
                                'last_leadsy_updated_at' => $lead->updated_at ?? now(),
                                'last_sync_source' => 'leadsy',
                            ]);
                        }
                        continue;
                    }

                    $mapping = $existingMappingsByLeadId->get((string) $lead->id);
                    $sameTableExternalId = ($lead->lark_base_id === $baseTable->app_token && $lead->lark_table_id === $baseTable->table_id)
                        ? $lead->external_id
                        : null;
                    $recordId = $mapping ? $mapping->lark_record_id : $sameTableExternalId;

                    if ($recordId && isset($leadsByLarkRecordId[$recordId])) {
                        $recordId = null;
                    }

                    if ($recordId) {
                        $updates[] = ['record_id' => $recordId, 'fields' => (object) $fields];
                        $leadsByLarkRecordId[$recordId] = ['lead' => $lead, 'mapping' => $mapping];
                    } else {
                        $creates[] = ['fields' => (object) $fields];
                        $leadsForCreate[] = $lead;
                    }
                }

                foreach (array_chunk($creates, 50) as $chunkIndex => $chunk) {
                    $chunkLeads = array_slice($leadsForCreate, $chunkIndex * 50, count($chunk));
                    try {
                        $response = $service->batchCreateRecords($baseTable->app_token, $baseTable->table_id, array_values($chunk));
                        foreach (($response['records'] ?? []) as $idx => $record) {
                            $recordId = $record['record_id'] ?? null;
                            if (! $recordId || ! isset($chunkLeads[$idx])) {
                                continue;
                            }
                            $lead = $chunkLeads[$idx];
                            LarkBaseRecordMapping::updateOrCreate(
                                [
                                    'lark_base_table_id' => $baseTable->id,
                                    'leadsy_entity_type' => 'lead',
                                    'leadsy_entity_id' => (string) $lead->id,
                                ],
                                [
                                    'tenant_id' => $baseTable->tenant_id,
                                    'lark_record_id' => $recordId,
                                    'last_leadsy_updated_at' => $lead->updated_at ?? now(),
                                    'last_sync_source' => 'leadsy',
                                ]
                            );
                            Lead::withoutEvents(fn () => $lead->update([
                                'external_id' => $recordId,
                                'lark_base_id' => $baseTable->app_token,
                                'lark_table_id' => $baseTable->table_id,
                            ]));
                        }
                    } catch (\Throwable $e) {
                        foreach ($chunkLeads as $lead) {
                            $res = $service->upsertLeadWithResult($lead, $baseTable, $fieldDefinitions);
                            if (($res['action'] ?? null) === 'failed' || ($res['action'] ?? null) === 'skipped') {
                                $excludedLeadIds[] = $lead->id;
                                Log::warning('PushLarkBaseJob lead sync failed/skipped on create fallback', [
                                    'tenant_id' => $baseTable->tenant_id,
                                    'table_id' => $baseTable->id,
                                    'lead_id' => $lead->id,
                                    'company_name' => $lead->company_name,
                                    'action' => $res['action'] ?? 'unknown',
                                    'reason' => $res['reason'] ?? $e->getMessage(),
                                ]);
                            }
                        }
                    }
                }

                foreach (array_chunk($updates, 50) as $chunk) {
                    try {
                        $response = $service->batchUpdateRecords($baseTable->app_token, $baseTable->table_id, $chunk);
                        foreach (($response['records'] ?? []) as $record) {
                            $recordId = $record['record_id'] ?? null;
                            if (! $recordId || ! isset($leadsByLarkRecordId[$recordId])) {
                                continue;
                            }
                            $lead = $leadsByLarkRecordId[$recordId]['lead'];
                            $mapping = $leadsByLarkRecordId[$recordId]['mapping'];
                            if (! $mapping) {
                                $mapping = LarkBaseRecordMapping::create([
                                    'tenant_id' => $baseTable->tenant_id,
                                    'lark_base_table_id' => $baseTable->id,
                                    'leadsy_entity_type' => 'lead',
                                    'leadsy_entity_id' => (string) $lead->id,
                                    'lark_record_id' => $recordId,
                                ]);
                            }
                            $mapping->update([
                                'last_leadsy_updated_at' => $lead->updated_at ?? now(),
                                'last_sync_source' => 'leadsy',
                            ]);
                        }
                    } catch (\Throwable $e) {
                        foreach ($chunk as $item) {
                            $recId = $item['record_id'] ?? null;
                            $lead = $recId && isset($leadsByLarkRecordId[$recId]) ? $leadsByLarkRecordId[$recId]['lead'] : null;
                            if ($lead) {
                                $res = $service->upsertLeadWithResult($lead, $baseTable, $fieldDefinitions);
                                if (($res['action'] ?? null) === 'failed' || ($res['action'] ?? null) === 'skipped') {
                                    $excludedLeadIds[] = $lead->id;
                                    Log::warning('PushLarkBaseJob lead sync failed/skipped on update fallback', [
                                        'tenant_id' => $baseTable->tenant_id,
                                        'table_id' => $baseTable->id,
                                        'lead_id' => $lead->id,
                                        'company_name' => $lead->company_name,
                                        'record_id' => $recId,
                                        'action' => $res['action'] ?? 'unknown',
                                        'reason' => $res['reason'] ?? $e->getMessage(),
                                    ]);
                                }
                            }
                        }
                    }
                }

                $baseTable->update(['last_push_at' => now()]);

                if ((microtime(true) - $startedAt) >= 165.0 && $processed < $this->limit) {
                    self::dispatch($baseTable->id, $this->limit, $processed);

                    return;
                }
            }
        });
    }

    public static function pendingLeadsQuery(LarkBaseTable $baseTable)
    {
        return Lead::where('tenant_id', $baseTable->tenant_id)
            ->where(function ($query) use ($baseTable) {
                $query->whereNotExists(function ($q) use ($baseTable) {
                    $q->select(DB::raw(1))
                        ->from('lark_base_record_mappings')
                        ->whereRaw('lark_base_record_mappings.leadsy_entity_id = CAST(leads.id AS VARCHAR)')
                        ->where('lark_base_record_mappings.leadsy_entity_type', 'lead')
                        ->where('lark_base_table_id', $baseTable->id);
                })
                    ->orWhereExists(function ($q) use ($baseTable) {
                        $q->select(DB::raw(1))
                            ->from('lark_base_record_mappings')
                            ->whereRaw('lark_base_record_mappings.leadsy_entity_id = CAST(leads.id AS VARCHAR)')
                            ->where('lark_base_record_mappings.leadsy_entity_type', 'lead')
                            ->where('lark_base_table_id', $baseTable->id)
                            ->where(function ($sq) {
                                $sq->whereColumn('leads.updated_at', '>', 'lark_base_record_mappings.last_leadsy_updated_at')
                                    ->orWhereNull('lark_base_record_mappings.last_leadsy_updated_at');
                            });
                    });
            })
            ->with([
                'businessCategory:id,name',
                'funnelStage:id,name',
                'owner:id,name,email',
                'owner.larkSsoUser:id,user_id,lark_user_id',
                'presalesOwner:id,name,email',
                'presalesOwner.larkSsoUser:id,user_id,lark_user_id',
                'csmOwner:id,name,email',
                'csmOwner.larkSsoUser:id,user_id,lark_user_id',
                'amOwner:id,name,email',
                'amOwner.larkSsoUser:id,user_id,lark_user_id',
                'contacts:id,lead_id,name,phone',
                'aiEvaluations' => fn ($q) => $q->select('id', 'lead_id', 'eligibility_reason', 'presales_analysis', 'presales_recommendation')->latest('id'),
                'confidentialityAssessment:id,entity_type,entity_id,score',
            ])
            ->orderBy('leads.id');
    }
}
