<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessLarkWebhookEvent;
use App\Models\LarkBaseTable;
use App\Models\LarkEvent;
use App\Models\LarkIntegration;
use App\Models\LarkSync;
use App\Models\Lead;
use App\Services\Lark\LarkAppRegistrationService;
use App\Services\Lark\LarkBaseService;
use App\Services\Lark\LarkDriveService;
use App\Services\Lark\LarkService;
use App\Support\TenantContext;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class LarkController extends Controller
{
    /**
     * Get Lark integration config
     */
    public function getConfig(Request $request)
    {
        $tenantId = $this->resolveTenantId();

        $integration = LarkIntegration::where('tenant_id', $tenantId)->first();

        if (! $integration) {
            return response()->json([
                'configured' => false,
                'message' => 'Lark integration not configured',
            ]);
        }

        return response()->json([
            'configured' => true,
            'is_active' => $integration->is_active,
            'app_id' => $integration->app_id,
            'has_app_secret' => (bool) $integration->app_secret_encrypted,
            'has_verification_token' => (bool) $integration->verification_token_encrypted,
            'has_encrypt_key' => (bool) $integration->encrypt_key_encrypted,
            'base_url' => $integration->base_url,
            'enabled_modules' => $integration->enabled_modules ?? [],
            'last_sync_at' => $integration->last_sync_at,
        ]);
    }

    /**
     * Start One-Click Lark App Registration via Device Flow
     */
    public function startAppRegistration(Request $request, LarkAppRegistrationService $service)
    {
        $user = Auth::user();
        $brand = $request->input('brand', 'lark');
        $appName = $request->input('app_name', 'Leadsy AI');
        $appDesc = $request->input('app_desc', 'AI-Powered Sales Intelligence & CRM Engine');

        try {
            $result = $service->initiateRegistration([
                'brand' => $brand,
                'name' => $appName,
                'desc' => $appDesc,
                'tenant_id' => $user?->tenant_id,
                'user_id' => $user?->id,
            ]);

            return response()->json($result);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to initiate Lark app registration: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Poll One-Click Lark App Registration Status
     */
    public function pollAppRegistration(Request $request, LarkAppRegistrationService $service)
    {
        $request->validate([
            'device_code' => 'required|string',
        ]);

        try {
            $result = $service->pollStatus($request->device_code);
            return response()->json($result);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 'failed',
                'message' => 'Poll failed: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Save Lark integration config
     */
    public function saveConfig(Request $request)
    {
        $request->validate([
            'app_id' => 'required|string',
            'app_secret' => 'nullable|string',
            'verification_token' => 'nullable|string',
            'encrypt_key' => 'nullable|string',
            'base_url' => 'nullable|url',
            'enabled_modules' => 'array',
        ]);

        $tenantId = $this->resolveTenantId();

        $existingIntegration = LarkIntegration::where('tenant_id', $tenantId)->first();

        if (! $existingIntegration && ! $request->filled('app_secret')) {
            return response()->json([
                'success' => false,
                'message' => 'App Secret is required when creating Lark configuration.',
            ], 400);
        }

        $appSecretEncrypted = $request->filled('app_secret')
            ? encrypt($request->app_secret)
            : ($existingIntegration?->app_secret_encrypted ?? null);

        try {
            $integration = LarkIntegration::updateOrCreate(
                ['tenant_id' => $tenantId],
                [
                    'app_id' => $request->app_id,
                    'app_secret_encrypted' => $appSecretEncrypted,
                    'verification_token_encrypted' => $request->verification_token
                        ? encrypt($request->verification_token)
                        : ($existingIntegration?->verification_token_encrypted ?? null),
                    'encrypt_key_encrypted' => $request->encrypt_key
                        ? encrypt($request->encrypt_key)
                        : ($existingIntegration?->encrypt_key_encrypted ?? null),
                    'base_url' => $request->base_url,
                    'enabled_modules' => $request->enabled_modules ?? ($existingIntegration->enabled_modules ?? []),
                ]
            );

            // Test connection
            $larkService = new LarkService($integration);
            $testResult = $larkService->testConnection();

            if ($testResult['success']) {
                $integration->update(['is_active' => true]);

                return response()->json([
                    'success' => true,
                    'message' => 'Lark integration configured and verified',
                    'integration' => $integration,
                ]);
            } else {
                $error = $testResult['error'] ?? 'Unknown Lark connection error';

                return response()->json([
                    'success' => false,
                    'message' => 'Connection test failed: '.$error,
                    'error' => $error,
                ], 400);
            }
        } catch (Exception $e) {
            Log::error('Failed to save Lark config', [
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to save Lark integration: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Test Lark connection
     */
    public function testConnection(Request $request)
    {
        $tenantId = $this->resolveTenantId();

        $integration = LarkIntegration::where('tenant_id', $tenantId)->first();

        if (! $integration) {
            return response()->json([
                'success' => false,
                'message' => 'Lark integration not configured',
            ], 400);
        }

        try {
            $larkService = new LarkService($integration);
            $result = $larkService->testConnection();

            return response()->json($result);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Enable/disable Lark module
     */
    public function toggleModule(Request $request)
    {
        $request->validate([
            'module' => 'required|in:messenger,meeting,calendar,task,base,sso',
            'enabled' => 'required|boolean',
        ]);

        $tenantId = $this->resolveTenantId();

        $integration = LarkIntegration::where('tenant_id', $tenantId)->firstOrFail();

        if ($request->enabled) {
            $integration->enableModule($request->module);
        } else {
            $integration->disableModule($request->module);
        }

        Log::info('Lark module toggled', [
            'module' => $request->module,
            'enabled' => $request->enabled,
        ]);

        return response()->json([
            'success' => true,
            'message' => ucfirst($request->module).' module '.($request->enabled ? 'enabled' : 'disabled'),
            'enabled_modules' => $integration->enabled_modules,
        ]);
    }

    /**
     * Get Lark sync history
     */
    public function getSyncHistory(Request $request)
    {
        $tenantId = $this->resolveTenantId();

        $syncs = LarkSync::where('tenant_id', $tenantId)
            ->orderBy('created_at', 'desc')
            ->paginate(50);

        return response()->json([
            'data' => $syncs,
        ]);
    }

    /**
     * Get Lark event log
     */
    public function getEventLog(Request $request)
    {
        $tenantId = $this->resolveTenantId();

        $events = LarkEvent::where('tenant_id', $tenantId)
            ->orderBy('created_at', 'desc')
            ->paginate(50);

        return response()->json([
            'data' => $events,
        ]);
    }

    /**
     * Webhook endpoint for Lark events
     */
    public function handleWebhook(Request $request)
    {
        try {
            $payload = $request->all();

            if (isset($payload['challenge'])) {
                return response()->json(['challenge' => $payload['challenge']]);
            }

            Log::info('Received Lark webhook', [
                'payload' => $payload,
            ]);

            // Find integration by app_id
            $appId = $payload['header']['app_id'] ?? $payload['app_id'] ?? null;
            $integration = LarkIntegration::where('app_id', $appId)->firstOrFail();
            $eventPayload = $payload['event'] ?? [];
            $recordId = $eventPayload['record_id'] ?? $eventPayload['record']['record_id'] ?? null;
            $appToken = $eventPayload['app_token'] ?? $eventPayload['base_id'] ?? null;
            $tableId = $eventPayload['table_id'] ?? null;

            // Create event record
            $event = LarkEvent::create([
                'tenant_id' => $integration->tenant_id,
                'lark_integration_id' => $integration->id,
                'event_type' => $payload['header']['event_type'] ?? $payload['type'] ?? 'unknown',
                'lark_entity_type' => $eventPayload['entity_type'] ?? ($recordId ? 'bitable_record' : null),
                'lark_entity_id' => $eventPayload['entity_id'] ?? $recordId,
                'event_data' => array_merge($eventPayload, [
                    '_app_token' => $appToken,
                    '_table_id' => $tableId,
                    '_raw' => $payload,
                ]),
                'status' => 'received',
            ]);

            // Dispatch to queue for processing
            ProcessLarkWebhookEvent::dispatch($event);

            return response()->json([
                'code' => 0,
                'msg' => 'success',
            ]);
        } catch (Exception $e) {
            Log::error('Lark webhook handling failed', [
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'code' => -1,
                'msg' => 'error',
            ], 500);
        }
    }

    /**
     * Get Lark integration status
     */
    public function getStatus(Request $request)
    {
        $tenantId = $this->resolveTenantId();

        $integration = LarkIntegration::where('tenant_id', $tenantId)->first();

        if (! $integration) {
            return response()->json([
                'configured' => false,
            ]);
        }

        return response()->json([
            'configured' => true,
            'is_active' => $integration->is_active,
            'enabled_modules' => $integration->enabled_modules ?? [],
            'last_sync_at' => $integration->last_sync_at,
            'sync_status' => $integration->sync_status,
        ]);
    }

    public function listBaseTables(Request $request)
    {
        $request->validate([
            'app_token' => 'required|string',
        ]);

        try {
            $service = new LarkBaseService($this->tenantIntegration());
            return response()->json($service->listTables($request->app_token));
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Failed to list tables: ' . $this->enhanceErrorMessage($e->getMessage())], 500);
        }
    }

    public function listBaseFields(Request $request)
    {
        $request->validate([
            'app_token' => 'required|string',
            'table_id' => 'required|string',
        ]);

        try {
            $service = new LarkBaseService($this->tenantIntegration());
            return response()->json(['items' => $service->listAllFields($request->app_token, $request->table_id)]);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Failed to list fields: ' . $this->enhanceErrorMessage($e->getMessage())], 500);
        }
    }

    public function previewBaseRecords(Request $request)
    {
        $request->validate([
            'app_token' => 'required|string',
            'table_id' => 'required|string',
            'page_size' => 'nullable|integer|min:1|max:500',
            'page_token' => 'nullable|string',
        ]);

        try {
            $service = new LarkBaseService($this->tenantIntegration());
            return response()->json($service->searchRecords(
                $request->app_token,
                $request->table_id,
                [],
                $request->only(['page_size', 'page_token'])
            ));
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Failed to preview records: ' . $this->enhanceErrorMessage($e->getMessage())], 500);
        }
    }

    public function getBaseMappings(Request $request)
    {
        $tenantId = $this->resolveTenantId();

        return response()->json([
            'data' => LarkBaseTable::where('tenant_id', $tenantId)
                ->withCount('recordMappings')
                ->orderBy('created_at', 'desc')
                ->get(),
            'default_field_mapping' => LarkBaseService::DEFAULT_LEAD_FIELD_MAPPING,
        ]);
    }

    public function saveBaseMapping(Request $request)
    {
        $request->validate([
            'app_token' => 'required|string',
            'table_id' => 'required|string',
            'table_name' => 'nullable|string',
            'sync_direction' => 'required|in:leadsy_to_lark,lark_to_leadsy,two_way',
            'field_mapping' => 'nullable|array',
            'default_source_type' => 'nullable|string|exists:lead_source_types,slug',
            'default_channel_type_id' => ['nullable', 'integer', 'exists:lead_channel_types,id', function ($attribute, $value, $fail) use ($request) {
                if (! $value || ! $request->default_source_type) {
                    return;
                }
                $channel = \App\Models\LeadChannelType::with('sourceType')->find($value);
                if ($channel && $channel->sourceType?->slug !== $request->default_source_type) {
                    $fail('The selected channel does not belong to the selected lead source.');
                }
            }],
            'is_active' => 'boolean',
        ]);

        $integration = $this->tenantIntegration();

        // Normalize full Lark Base URL (e.g. https://xxx.larksuite.com/base/<app_token>) to raw app_token
        $appToken = trim((string) $request->app_token);
        if (str_contains($appToken, 'http') && preg_match('#/base/([A-Za-z0-9_-]+)#', $appToken, $m)) {
            $appToken = $m[1];
        }

        $table = LarkBaseTable::updateOrCreate(
            [
                'tenant_id' => $integration->tenant_id,
                'app_token' => $appToken,
                'table_id' => trim((string) $request->table_id),
            ],
            [
                'lark_integration_id' => $integration->id,
                'table_name' => $request->table_name,
                'leadsy_entity_type' => 'lead',
                'sync_direction' => $request->sync_direction,
                'field_mapping' => $request->field_mapping ?: LarkBaseService::DEFAULT_LEAD_FIELD_MAPPING,
                'default_source_type' => $request->default_source_type,
                'default_channel_type_id' => $request->default_channel_type_id,
                'is_active' => $request->boolean('is_active', true),
            ]
        );

        // When mapping is updated, force resync of all records on next push
        if ($table->wasChanged('field_mapping')) {
            \App\Models\LarkBaseRecordMapping::where('lark_base_table_id', $table->id)
                ->update(['last_leadsy_updated_at' => null]);
        }

        return response()->json([
            'success' => true,
            'data' => $table->fresh()->loadCount('recordMappings'),
        ]);
    }

    public function deleteBaseMapping(Request $request, LarkBaseTable $baseTable)
    {
        $this->authorizeTenantTable($baseTable);

        $baseTable->recordMappings()->delete();
        $baseTable->delete();

        return response()->json([
            'success' => true,
            'message' => 'Base mapping deleted successfully',
        ]);
    }

    public function syncBaseMapping(Request $request, LarkBaseTable $baseTable)
    {
        $this->authorizeTenantTable($baseTable);

        $request->validate([
            'direction' => 'required|in:push,pull',
            'limit' => 'nullable|integer|min:1|max:3000',
        ]);

        $service = new LarkBaseService($this->tenantIntegration());
        $count = 0;
        $attempted = 0;
        $skipped = 0;
        $added = 0;
        $updated = 0;
        $deleted = 0;
        $errors = [];
        $results = [];

        if ($request->direction === 'push') {
            if (! $baseTable->allowsPush()) {
                return response()->json(['success' => false, 'message' => 'Push is not allowed for this mapping direction.'], 400);
            }

            $startedAt = microtime(true);
            $timeBudgetSeconds = 70.0; // Stay safely under Cloudflare 100s & Next.js 120s proxy timeout

            if (function_exists('set_time_limit')) {
                @set_time_limit(180);
            }

            try {
                $fieldDefinitions = $service->listAllFields($baseTable->app_token, $baseTable->table_id);
            } catch (\Throwable $e) {
                return response()->json(['success' => false, 'message' => 'Failed to fetch base fields: ' . $this->enhanceErrorMessage($e->getMessage())], 500);
            }

            $limit = min($request->integer('limit', 500), 3000);

            // Strict multi-tenant isolation: ONLY push leads belonging to this mapping's tenant.
            // Lean eager-loading (no unused activities/industry; narrow column select on contacts/aiEvaluations)
            // prevents PHP memory exhaustion on 1,000+ lead pushes.
            $leads = Lead::where('tenant_id', $baseTable->tenant_id)
                ->where(function ($query) use ($baseTable) {
                    $query->whereNotExists(function ($q) use ($baseTable) {
                        $q->select(\Illuminate\Support\Facades\DB::raw(1))
                            ->from('lark_base_record_mappings')
                            ->whereRaw('lark_base_record_mappings.leadsy_entity_id = CAST(leads.id AS VARCHAR)')
                            ->where('lark_base_record_mappings.leadsy_entity_type', 'lead')
                            ->where('lark_base_table_id', $baseTable->id);
                    })
                        ->orWhereExists(function ($q) use ($baseTable) {
                            $q->select(\Illuminate\Support\Facades\DB::raw(1))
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
                    'confidentialityAssessment:id,assessable_type,assessable_id,score',
                ])
                ->limit($limit)
                ->get();

            // Pre-load existing mappings for this table to avoid N+1 queries
            $existingMappingsByLeadId = \App\Models\LarkBaseRecordMapping::where('lark_base_table_id', $baseTable->id)
                ->where('leadsy_entity_type', 'lead')
                ->whereIn('leadsy_entity_id', $leads->pluck('id')->map(fn ($id) => (string) $id)->all())
                ->get()
                ->keyBy('leadsy_entity_id');

            $creates = [];
            $updates = [];
            $leadsByLarkRecordId = [];
            $leadsForCreate = [];

            foreach ($leads as $lead) {
                $attempted++;
                try {
                    $fields = LarkBaseService::mapLeadToBaseFields($lead, $baseTable->field_mapping ?: LarkBaseService::DEFAULT_LEAD_FIELD_MAPPING, $fieldDefinitions);

                    if (empty($fields)) {
                        $skipped++;
                        continue;
                    }

                    $mapping = $existingMappingsByLeadId->get((string) $lead->id);
                    $sameTableExternalId = ($lead->lark_base_id === $baseTable->app_token && $lead->lark_table_id === $baseTable->table_id)
                        ? $lead->external_id
                        : null;
                    $recordId = $mapping ? $mapping->lark_record_id : $sameTableExternalId;

                    // Prevent DuplicateRecordId in Lark batch_update if two leads share a stale external_id
                    if ($recordId && isset($leadsByLarkRecordId[$recordId])) {
                        $recordId = null;
                    }

                    if ($recordId) {
                        $updates[] = [
                            'record_id' => $recordId,
                            'fields' => (object) $fields,
                        ];
                        $leadsByLarkRecordId[$recordId] = ['lead' => $lead, 'mapping' => $mapping];
                    } else {
                        $creates[] = [
                            'fields' => (object) $fields,
                        ];
                        $leadsForCreate[] = $lead;
                    }
                } catch (\Exception $exception) {
                    $enhancedMessage = $this->enhanceErrorMessage($exception->getMessage());
                    $errors[] = [
                        'lead_id' => $lead->id,
                        'company_name' => $lead->company_name,
                        'message' => $enhancedMessage,
                    ];
                }
            }

            $timeBudgetExceeded = false;
            $systemicErrorMessage = null;
            $batchChunkSize = 100;

            // Batch Create in chunks of 100 with bounded per-record fallback & systemic fast-abort
            foreach (array_chunk($creates, $batchChunkSize) as $chunkIndex => $chunk) {
                if ($systemicErrorMessage !== null || (microtime(true) - $startedAt) >= $timeBudgetSeconds) {
                    $timeBudgetExceeded = $systemicErrorMessage === null;
                    break;
                }

                $chunkLeads = array_slice($leadsForCreate, $chunkIndex * $batchChunkSize, count($chunk));
                try {
                    $response = $service->batchCreateRecords($baseTable->app_token, $baseTable->table_id, array_values($chunk));
                    $createdRecords = $response['records'] ?? [];

                    foreach ($createdRecords as $index => $record) {
                        $recordId = $record['record_id'] ?? null;
                        if (! $recordId || ! isset($chunkLeads[$index])) {
                            continue;
                        }

                        $lead = $chunkLeads[$index];

                        \App\Models\LarkBaseRecordMapping::updateOrCreate(
                            [
                                'lark_base_table_id' => $baseTable->id,
                                'leadsy_entity_type' => 'lead',
                                'leadsy_entity_id' => (string) $lead->id,
                            ],
                            [
                                'tenant_id' => $baseTable->tenant_id,
                                'lark_record_id' => $recordId,
                                'last_leadsy_updated_at' => now(),
                                'last_sync_source' => 'leadsy',
                            ]
                        );

                        Lead::withoutEvents(function () use ($lead, $recordId, $baseTable) {
                            $lead->update([
                                'external_id' => $recordId,
                                'lark_base_id' => $baseTable->app_token,
                                'lark_table_id' => $baseTable->table_id,
                            ]);
                        });

                        $added++;
                        $count++;
                        $results[] = [
                            'status' => 'success',
                            'action' => 'added',
                            'lead_id' => $lead->id,
                            'company_name' => $lead->company_name,
                            'lark_record_id' => $recordId,
                            'reason' => null,
                        ];
                    }
                } catch (\Throwable $e) {
                    if ($this->isSystemicLarkError($e->getMessage())) {
                        $systemicErrorMessage = $this->enhanceErrorMessage($e->getMessage());
                        $errors[] = [
                            'lead_id' => $chunkLeads[0]->id ?? null,
                            'company_name' => $chunkLeads[0]->company_name ?? null,
                            'message' => $systemicErrorMessage,
                        ];
                        break;
                    }

                    // Bounded per-record fallback so 1 bad lead isolates cleanly without triggering 504 timeout
                    $consecutiveFailures = 0;
                    foreach ($chunkLeads as $lead) {
                        if ((microtime(true) - $startedAt) >= $timeBudgetSeconds) {
                            $timeBudgetExceeded = true;
                            break;
                        }

                        $single = $service->upsertLeadWithResult($lead, $baseTable, $fieldDefinitions);
                        if ($single['action'] === 'added' || $single['action'] === 'updated') {
                            $consecutiveFailures = 0;
                            $single['action'] === 'added' ? $added++ : $updated++;
                            $count++;
                            $results[] = [
                                'status' => 'success',
                                'action' => $single['action'],
                                'lead_id' => $lead->id,
                                'company_name' => $lead->company_name,
                                'lark_record_id' => $single['record_id'],
                                'reason' => null,
                            ];
                        } else {
                            $consecutiveFailures++;
                            $errText = (string) ($single['reason'] ?? $e->getMessage());
                            $errors[] = [
                                'lead_id' => $lead->id,
                                'company_name' => $lead->company_name,
                                'message' => $this->enhanceErrorMessage($errText),
                            ];
                            $skipped++;

                            if ($this->isSystemicLarkError($errText) || $consecutiveFailures >= 5) {
                                $systemicErrorMessage = $this->enhanceErrorMessage($errText);
                                break;
                            }
                        }
                    }
                }
            }

            // Batch Update in chunks of 100 with bounded per-record fallback (handles deleted Lark records via auto-recreate)
            foreach (array_chunk($updates, $batchChunkSize) as $chunk) {
                if ($systemicErrorMessage !== null || (microtime(true) - $startedAt) >= $timeBudgetSeconds) {
                    $timeBudgetExceeded = $systemicErrorMessage === null;
                    break;
                }

                try {
                    $response = $service->batchUpdateRecords($baseTable->app_token, $baseTable->table_id, $chunk);
                    $updatedRecords = $response['records'] ?? [];

                    foreach ($updatedRecords as $record) {
                        $recordId = $record['record_id'] ?? null;
                        if (! $recordId || ! isset($leadsByLarkRecordId[$recordId])) {
                            continue;
                        }

                        $data = $leadsByLarkRecordId[$recordId];
                        $lead = $data['lead'];
                        $mapping = $data['mapping'];

                        if (! $mapping) {
                            $mapping = \App\Models\LarkBaseRecordMapping::create([
                                'tenant_id' => $baseTable->tenant_id,
                                'lark_base_table_id' => $baseTable->id,
                                'leadsy_entity_type' => 'lead',
                                'leadsy_entity_id' => (string) $lead->id,
                                'lark_record_id' => $recordId,
                            ]);
                        }

                        $mapping->update([
                            'last_leadsy_updated_at' => now(),
                            'last_sync_source' => 'leadsy',
                        ]);

                        $updated++;
                        $count++;
                        $results[] = [
                            'status' => 'success',
                            'action' => 'updated',
                            'lead_id' => $lead->id,
                            'company_name' => $lead->company_name,
                            'lark_record_id' => $recordId,
                            'reason' => null,
                        ];
                    }
                } catch (\Throwable $e) {
                    if ($this->isSystemicLarkError($e->getMessage())) {
                        $systemicErrorMessage = $this->enhanceErrorMessage($e->getMessage());
                        $errors[] = [
                            'lead_id' => null,
                            'company_name' => null,
                            'message' => $systemicErrorMessage,
                        ];
                        break;
                    }

                    // Bounded per-record fallback so a single deleted/invalid record_id does not fail the whole batch or timeout
                    $consecutiveFailures = 0;
                    foreach ($chunk as $item) {
                        if ((microtime(true) - $startedAt) >= $timeBudgetSeconds) {
                            $timeBudgetExceeded = true;
                            break;
                        }

                        $recId = $item['record_id'] ?? null;
                        $lead = $recId && isset($leadsByLarkRecordId[$recId]) ? $leadsByLarkRecordId[$recId]['lead'] : null;
                        if (! $lead) {
                            continue;
                        }
                        $single = $service->upsertLeadWithResult($lead, $baseTable, $fieldDefinitions);
                        if ($single['action'] === 'added' || $single['action'] === 'updated') {
                            $consecutiveFailures = 0;
                            $single['action'] === 'added' ? $added++ : $updated++;
                            $count++;
                            $results[] = [
                                'status' => 'success',
                                'action' => $single['action'],
                                'lead_id' => $lead->id,
                                'company_name' => $lead->company_name,
                                'lark_record_id' => $single['record_id'],
                                'reason' => null,
                            ];
                        } else {
                            $consecutiveFailures++;
                            $errText = (string) ($single['reason'] ?? $e->getMessage());
                            $errors[] = [
                                'lead_id' => $lead->id,
                                'company_name' => $lead->company_name,
                                'message' => $this->enhanceErrorMessage($errText),
                            ];
                            $skipped++;

                            if ($this->isSystemicLarkError($errText) || $consecutiveFailures >= 5) {
                                $systemicErrorMessage = $this->enhanceErrorMessage($errText);
                                break;
                            }
                        }
                    }
                }
            }

            $baseTable->update(['last_push_at' => now()]);

            $pushMessage = $timeBudgetExceeded
                ? "Sebagian batch ({$count} dari {$attempted} leads) berhasil di-push. Klik Push lagi untuk melanjutkan sisa leads."
                : ($errors === []
                    ? "Berhasil push {$count} leads ke Lark Base ({$added} baru, {$updated} diperbarui)."
                    : "Push selesai dengan " . count($errors) . " error ({$count} berhasil di-push).");

            return response()->json([
                'success' => $errors === [],
                'message' => $pushMessage,
                'partial' => $timeBudgetExceeded,
                'synced_count' => $count,
                'attempted_count' => $attempted,
                'skipped_count' => $skipped,
                'added_count' => $added,
                'updated_count' => $updated,
                'deleted_count' => $deleted,
                'failed_count' => count($errors),
                'error_count' => count($errors),
                'errors' => array_slice($errors, 0, 10),
                'results' => array_slice($results, 0, 100),
            ]);
        } else {
            if (! $baseTable->allowsPull()) {
                return response()->json(['success' => false, 'message' => 'Pull is not allowed for this mapping direction.'], 400);
            }

            if (function_exists('set_time_limit')) {
                @set_time_limit(180);
            }

            // Pre-flight connectivity & permission check before pulling
            try {
                $service->listAllFields($baseTable->app_token, $baseTable->table_id);
            } catch (\Throwable $e) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to connect to Lark Base before pull: ' . $this->enhanceErrorMessage($e->getMessage()),
                ], 502);
            }

            $limit = min($request->integer('limit', 3000), 3000);
            $startedAt = microtime(true);
            $syncWindowSeconds = 35.0; // Pull initial pages immediately so UI gets real counts & real errors
            $syncMaxRecords = min($limit, 200);
            $pageToken = null;
            $hasMore = false;
            $writebackQueue = [];
            $backgroundContinuing = false;

            try {
                do {
                    $remaining = max(1, $syncMaxRecords - $attempted);
                    $records = $service->searchRecords(
                        $baseTable->app_token,
                        $baseTable->table_id,
                        [],
                        [
                            'page_size' => min(100, $remaining),
                            'page_token' => $pageToken,
                        ],
                        throwOnError: true
                    );

                    $fetchedItems = $records['items'] ?? [];
                    $nextPageToken = $records['page_token'] ?? null;
                    $hasMore = (bool) ($records['has_more'] ?? false) && $nextPageToken !== $pageToken;
                    $pageToken = $nextPageToken;

                    foreach ($fetchedItems as $record) {
                        $recordId = $record['record_id'] ?? null;
                        if (! $recordId) {
                            continue;
                        }

                        $attempted++;
                        $res = $service->syncRecordToLeadWithResult($baseTable, $recordId, $record, pushBackLeadsyId: false);

                        if ($res['action'] === 'added' || $res['action'] === 'updated') {
                            $res['action'] === 'added' ? $added++ : $updated++;
                            $count++;
                            $results[] = [
                                'status' => 'success',
                                'action' => $res['action'],
                                'lead_id' => $res['lead_id'],
                                'record_id' => $recordId,
                                'company_name' => $res['lead']?->company_name,
                                'reason' => null,
                            ];

                            if (! empty($res['needs_leadsy_id_writeback']) && ! empty($res['leadsy_id_field']) && ! empty($res['lead_id'])) {
                                $writebackQueue[] = [
                                    'record_id' => $recordId,
                                    'fields' => (object) [$res['leadsy_id_field'] => (string) $res['lead_id']],
                                ];
                            }
                        } elseif ($res['action'] === 'skipped') {
                            $skipped++;
                            $results[] = [
                                'status' => 'skipped',
                                'action' => 'skipped',
                                'lead_id' => $res['lead_id'],
                                'record_id' => $recordId,
                                'company_name' => null,
                                'reason' => $res['reason'],
                            ];
                        } else {
                            $errors[] = [
                                'record_id' => $recordId,
                                'lead_id' => $res['lead_id'] ?? null,
                                'company_name' => $res['lead']?->company_name,
                                'message' => $this->enhanceErrorMessage((string) ($res['reason'] ?? 'Failed to pull record')),
                            ];
                        }

                        if ($attempted >= $syncMaxRecords) {
                            break;
                        }
                    }

                    // Flush batched leadsy_id feedback writes
                    if (! empty($writebackQueue)) {
                        foreach (array_chunk($writebackQueue, 100) as $wbChunk) {
                            try {
                                $service->batchUpdateRecords($baseTable->app_token, $baseTable->table_id, $wbChunk);
                            } catch (\Throwable $wbErr) {
                                Log::warning('Lark Base sync pull leadsy_id writeback failed', [
                                    'table_id' => $baseTable->id,
                                    'count' => count($wbChunk),
                                    'error' => $wbErr->getMessage(),
                                ]);
                            }
                        }
                        $writebackQueue = [];
                    }

                    if ($hasMore && $pageToken && ($attempted >= $syncMaxRecords || (microtime(true) - $startedAt) >= $syncWindowSeconds)) {
                        if ($attempted < $limit) {
                            \App\Jobs\PullLarkBaseJob::dispatch($baseTable->id, $limit, $pageToken, $attempted);
                            $backgroundContinuing = true;
                        }
                        break;
                    }
                } while ($hasMore && $pageToken && $attempted < $syncMaxRecords);
            } catch (\Throwable $e) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to pull records from Lark Base: ' . $this->enhanceErrorMessage($e->getMessage()),
                    'synced_count' => $count,
                    'attempted_count' => $attempted,
                    'skipped_count' => $skipped,
                    'added_count' => $added,
                    'updated_count' => $updated,
                    'deleted_count' => $deleted,
                    'failed_count' => count($errors) + 1,
                    'error_count' => count($errors) + 1,
                    'errors' => array_slice(array_merge($errors, [['message' => $this->enhanceErrorMessage($e->getMessage())]]), 0, 10),
                    'results' => array_slice($results, 0, 100),
                ], 502);
            }

            $baseTable->update(['last_pull_at' => now()]);

            $pullMessage = $backgroundContinuing
                ? "Batch awal ({$count} leads: {$added} baru, {$updated} diperbarui) selesai di-pull. Sisa halaman sedang dilanjutkan otomatis di background."
                : ($attempted === 0
                    ? 'Tidak ada record yang ditemukan pada tabel Lark Base ini.'
                    : ($errors === []
                        ? "Pull selesai: {$count} leads tersinkron ({$added} baru, {$updated} diperbarui, {$skipped} dilewati)."
                        : "Pull selesai dengan " . count($errors) . " error ({$count} berhasil, {$skipped} dilewati)."));

            return response()->json([
                'success' => $errors === [],
                'message' => $pullMessage,
                'background_continuing' => $backgroundContinuing,
                'synced_count' => $count,
                'attempted_count' => $attempted,
                'skipped_count' => $skipped,
                'added_count' => $added,
                'updated_count' => $updated,
                'deleted_count' => $deleted,
                'failed_count' => count($errors),
                'error_count' => count($errors),
                'errors' => array_slice($errors, 0, 10),
                'results' => array_slice($results, 0, 100),
            ]);
        }
    }

    public function getMeetingSummaryMapping(Request $request)
    {
        $integration = $this->tenantIntegration();
        return response()->json([
            'success' => true,
            'mapping' => $integration->meeting_summary_mapping ?? [],
        ]);
    }

    public function saveMeetingSummaryMapping(Request $request)
    {
        $request->validate([
            'app_token' => 'required|string',
            'table_id' => 'required|string',
            'shared_folder_token' => 'required|string',
            'pdf_field_id' => 'nullable|string',
            'pdf_field_name' => 'nullable|string',
            'image_field_id' => 'nullable|string',
            'image_field_name' => 'nullable|string',
            'doc_field_id' => 'nullable|string',
            'doc_field_name' => 'nullable|string',
        ]);

        $integration = $this->tenantIntegration();
        $integration->update([
            'meeting_summary_mapping' => [
                'app_token' => $request->app_token,
                'table_id' => $request->table_id,
                'shared_folder_token' => $request->shared_folder_token,
                'pdf_field_id' => $request->pdf_field_id,
                'pdf_field_name' => $request->pdf_field_name,
                'image_field_id' => $request->image_field_id,
                'image_field_name' => $request->image_field_name,
                'doc_field_id' => $request->doc_field_id,
                'doc_field_name' => $request->doc_field_name,
            ],
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Meeting summary mapping saved successfully.',
            'mapping' => $integration->meeting_summary_mapping,
        ]);
    }

    public function testMeetingSummaryMapping(Request $request)
    {
        $request->validate([
            'app_token' => 'required|string',
            'table_id' => 'required|string',
            'shared_folder_token' => 'required|string',
            'pdf_field_id' => 'nullable|string',
            'image_field_id' => 'nullable|string',
            'doc_field_id' => 'nullable|string',
        ]);

        try {
            $integration = $this->tenantIntegration();
            $baseService = new LarkBaseService($integration);

            // 1. Verify app_token & table_id
            try {
                $fields = $baseService->listFields($request->app_token, $request->table_id)['items'] ?? [];
            } catch (\Throwable $e) {
                return response()->json([
                    'success' => false,
                    'status' => 'Table Not Found',
                    'message' => 'Failed to access table: ' . $e->getMessage(),
                ]);
            }

            // Map field list by ID
            $fieldsById = collect($fields)->keyBy('field_id')->all();

            // 2. Validate PDF Mapping (Type 17 = Attachment)
            if ($request->pdf_field_id) {
                if (!isset($fieldsById[$request->pdf_field_id])) {
                    return response()->json([
                        'success' => false,
                        'status' => 'Field Not Found',
                        'message' => 'PDF field ID ' . $request->pdf_field_id . ' not found in Lark Base.',
                    ]);
                }
                $pdfField = $fieldsById[$request->pdf_field_id];
                if ((int)($pdfField['type'] ?? 0) !== 17) {
                    return response()->json([
                        'success' => false,
                        'status' => 'Invalid Field',
                        'message' => 'PDF Field (' . $pdfField['field_name'] . ') must be an Attachment type.',
                    ]);
                }
            }

            // 3. Validate Image Mapping (Type 17 = Attachment)
            if ($request->image_field_id) {
                if (!isset($fieldsById[$request->image_field_id])) {
                    return response()->json([
                        'success' => false,
                        'status' => 'Field Not Found',
                        'message' => 'Image field ID ' . $request->image_field_id . ' not found in Lark Base.',
                    ]);
                }
                $imgField = $fieldsById[$request->image_field_id];
                if ((int)($imgField['type'] ?? 0) !== 17) {
                    return response()->json([
                        'success' => false,
                        'status' => 'Invalid Field',
                        'message' => 'Image Field (' . $imgField['field_name'] . ') must be an Attachment type.',
                    ]);
                }
            }

            // 4. Validate Doc Mapping (Type 15 = Url, or Type 1 = Text)
            if ($request->doc_field_id) {
                if (!isset($fieldsById[$request->doc_field_id])) {
                    return response()->json([
                        'success' => false,
                        'status' => 'Field Not Found',
                        'message' => 'Doc field ID ' . $request->doc_field_id . ' not found in Lark Base.',
                    ]);
                }
                $docField = $fieldsById[$request->doc_field_id];
                $type = (int)($docField['type'] ?? 0);
                if ($type !== 15 && $type !== 1) {
                    return response()->json([
                        'success' => false,
                        'status' => 'Invalid Field',
                        'message' => 'Doc Field (' . $docField['field_name'] . ') must be a URL or Text type.',
                    ]);
                }
            }

            // 5. Verify shared folder token
            try {
                $driveService = new LarkDriveService($integration);
                $driveService->request('GET', "/drive/v1/files", [], [
                    'folder_token' => $request->shared_folder_token,
                    'page_size' => 1
                ]);
            } catch (\Throwable $e) {
                return response()->json([
                    'success' => false,
                    'status' => 'Permission Denied',
                    'message' => 'Failed to access Shared Folder token: ' . $e->getMessage() . '. Please verify permissions.',
                ]);
            }

            return response()->json([
                'success' => true,
                'status' => 'Connected',
                'message' => 'Configuration is valid and all fields matched successfully.',
            ]);

        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'status' => 'Permission Denied',
                'message' => 'Validation failed: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function syncSingleLead(Request $request, Lead $lead)
    {
        $this->authorize('view', $lead);
        \App\Jobs\SyncLeadToLarkBaseJob::dispatchSync($lead->id);
        
        return response()->json([
            'message' => 'Lark Base sync completed for the lead.'
        ]);
    }

    private function resolveTenantId(): int
    {
        return TenantContext::requireTenantId(Auth::user());
    }

    private function tenantIntegration(): LarkIntegration
    {
        $tenantId = $this->resolveTenantId();

        return LarkIntegration::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->firstOrFail();
    }

    private function authorizeTenantTable(LarkBaseTable $baseTable): void
    {
        abort_unless((int) $baseTable->tenant_id === $this->resolveTenantId(), 404);
    }

    private function isSystemicLarkError(string $message): bool
    {
        $msg = strtolower($message);
        foreach ([
            'permission',
            'unauthorized',
            'forbidden',
            'access token',
            'notexist',
            'app_token',
            'table not found',
            'fieldnamenotfound',
            'userfieldconvfail',
            'rolepermnotallow',
        ] as $needle) {
            if (str_contains($msg, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function enhanceErrorMessage(string $message): string
    {
        $msg = strtolower($message);
        $suggestion = '';

        if (str_contains($msg, 'field') || str_contains($msg, 'invalid') || str_contains($msg, 'type') || str_contains($msg, 'format')) {
            $suggestion = ' Saran: Periksa kembali Field Mapping Anda. Pastikan tipe data kolom di Lark Base (misalnya Text, Number, Single Select) sesuai dengan tipe data dari Leadsy.';
        } elseif (str_contains($msg, 'permission') || str_contains($msg, 'unauthorized') || str_contains($msg, 'forbidden')) {
            $suggestion = ' Saran: Pastikan aplikasi Leadsy memiliki akses (permission) penuh ke Lark Base Table tersebut melalui pengaturan "Add Apps" di Base.';
        } elseif (str_contains($msg, 'not found') || str_contains($msg, 'notexist')) {
            $suggestion = ' Saran: Record atau tabel mungkin telah dihapus di Lark Base, atau pastikan Base App Token / Table ID valid.';
        } elseif (str_contains($msg, 'timeout') || str_contains($msg, 'time out')) {
            $suggestion = ' Saran: Terjadi gangguan jaringan ke server Lark. Silakan coba kembali beberapa saat lagi.';
        }

        return $message . $suggestion;
    }
}
