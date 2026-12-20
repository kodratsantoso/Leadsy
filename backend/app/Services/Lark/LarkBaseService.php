<?php

namespace App\Services\Lark;

use App\Models\FunnelStage;
use App\Models\LarkBaseRecordMapping;
use App\Models\LarkBaseTable;
use App\Models\LarkSync;
use App\Models\Lead;
use App\Models\User;
use App\Support\TenantContext;
use Exception;
use Illuminate\Support\Facades\Log;

class LarkBaseService extends LarkService
{
    public const DEFAULT_LEAD_FIELD_MAPPING = [
        'leadsy_id' => 'Leadsy ID',
        'external_id' => 'External ID',
        'company_name' => 'Company Name',
        'website' => 'Website',
        'email' => 'Email',
        'phone' => 'Phone',
        'address' => 'Address',
        'business_category' => 'Business Category',
        'lead_score' => 'Lead Score',
        'qualification_status' => 'Status',
        'funnel_stage' => 'Funnel Stage',
        'owner' => 'Owner/Sales',
        'presales_owner' => 'Presales',
        'csm_owner' => 'CSM',
        'am_owner' => 'Account Manager',
        'external_place_id' => 'External Place ID',
        'contact_name' => 'Contact Name',
        'contact_phone' => 'Contact Phone Number',
        'meeting_link' => 'Meeting Link',
        'budget' => 'Budget',
        'authority' => 'Authority',
        'needs' => 'Needs',
        'timeline' => 'Timeline',
        'competitor' => 'Competitor',
        'eligibility_status' => 'Eligibility Status',
        'confidentiality_score' => 'Confidentiality Score',
        'eligibility_reason' => 'Eligibility Reason',
        'presales_analysis' => 'Presales Analysis',
        'presales_recommendation' => 'Presales Recommendation',
        'general_meeting_summary' => 'General Meeting Summary',
        'general_meeting_attachment' => 'General Meeting Attachment',
        'discovery_meeting_summary' => 'Discovery Meeting Summary',
        'discovery_meeting_attachment' => 'Discovery Meeting Attachment',
        'demo_meeting_summary' => 'Demo Meeting Summary',
        'demo_meeting_attachment' => 'Demo Meeting Attachment',
        'follow_up_meeting_summary' => 'Follow Up Meeting Summary',
        'follow_up_meeting_attachment' => 'Follow Up Meeting Attachment',
        'proposal_discussion_summary' => 'Proposal Discussion Summary',
        'proposal_discussion_attachment' => 'Proposal Discussion Attachment',
        'closing_discussion_summary' => 'Closing Discussion Summary',
        'closing_discussion_attachment' => 'Closing Discussion Attachment',
        'handover_to_csm_summary' => 'Handover to CSM Summary',
        'handover_to_csm_attachment' => 'Handover to CSM Attachment',
    ];

    /**
     * Get Base details
     */
    public function getBase(string $baseId): ?array
    {
        try {
            $response = $this->request('GET', "/bitable/v1/apps/{$baseId}");

            return $response;
        } catch (Exception $e) {
            Log::error('Failed to get Lark Base', [
                'base_id' => $baseId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    public function listTables(string $appToken, array $query = []): array
    {
        return $this->request('GET', "/bitable/v1/apps/{$appToken}/tables", [], array_merge([
            'page_size' => 100,
        ], $query));
    }

    public function listFields(string $appToken, string $tableId, array $query = []): array
    {
        return $this->request('GET', "/bitable/v1/apps/{$appToken}/tables/{$tableId}/fields", [], array_merge([
            'page_size' => 100,
        ], $query));
    }

    /**
     * Fetch all field definitions across all pages (handles tables with >100 fields).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listAllFields(string $appToken, string $tableId): array
    {
        $items = [];
        $pageToken = null;
        $maxPages = 20;

        for ($page = 0; $page < $maxPages; $page++) {
            $query = ['page_size' => 100];
            if ($pageToken) {
                $query['page_token'] = $pageToken;
            }

            $response = $this->listFields($appToken, $tableId, $query);
            $pageItems = $response['items'] ?? [];
            if (is_array($pageItems)) {
                $items = array_merge($items, $pageItems);
            }

            $hasMore = (bool) ($response['has_more'] ?? false);
            $pageToken = $response['page_token'] ?? null;
            if (! $hasMore || ! $pageToken) {
                break;
            }
        }

        return $items;
    }

    /**
     * Detect the Lark user_id_type required by Person (User) field values in a fields map.
     * Lark Bitable defaults to `open_id` (`ou_...`), whereas LarkSsoService often stores
     * tenant `user_id` values. Passing the matching `user_id_type` prevents UserFieldConvFail.
     */
    public static function detectUserIdTypeFromFields(array $fields): ?string
    {
        $counts = ['open_id' => 0, 'union_id' => 0, 'user_id' => 0];

        foreach ($fields as $value) {
            if (! is_array($value) || ! isset($value[0]) || ! is_array($value[0]) || ! array_key_exists('id', $value[0])) {
                continue;
            }

            foreach ($value as $person) {
                $id = is_array($person) ? trim((string) ($person['id'] ?? '')) : '';
                if ($id === '') {
                    continue;
                }
                $counts[self::classifyLarkUserIdType($id)]++;
            }
        }

        arsort($counts);
        $topType = array_key_first($counts);

        return ($topType !== null && $counts[$topType] > 0) ? $topType : null;
    }

    /**
     * Detect the dominant Lark user_id_type across a batch of records and strip any
     * incompatible mixed-type Person entries so one mismatched user never fails a batch.
     *
     * @return array{0: array<int, array<string, mixed>>, 1: ?string}
     */
    public static function alignBatchRecordsUserIdType(array $records): array
    {
        $counts = ['open_id' => 0, 'union_id' => 0, 'user_id' => 0];

        foreach ($records as $record) {
            $fields = is_object($record['fields'] ?? null)
                ? (array) $record['fields']
                : (is_array($record['fields'] ?? null) ? $record['fields'] : []);

            foreach ($fields as $value) {
                if (! is_array($value) || ! isset($value[0]) || ! is_array($value[0]) || ! array_key_exists('id', $value[0])) {
                    continue;
                }
                foreach ($value as $person) {
                    $id = is_array($person) ? trim((string) ($person['id'] ?? '')) : '';
                    if ($id !== '') {
                        $counts[self::classifyLarkUserIdType($id)]++;
                    }
                }
            }
        }

        arsort($counts);
        $dominantType = array_key_first($counts);
        if ($dominantType === null || $counts[$dominantType] === 0) {
            return [$records, null];
        }

        $hasMixed = count(array_filter($counts, fn (int $c) => $c > 0)) > 1;
        if (! $hasMixed) {
            return [$records, $dominantType];
        }

        // Remove only incompatible minority Person entries so the batch stays valid
        foreach ($records as &$record) {
            $wasObject = is_object($record['fields'] ?? null);
            $fields = $wasObject ? (array) $record['fields'] : (array) ($record['fields'] ?? []);

            foreach ($fields as $fieldName => $value) {
                if (! is_array($value) || ! isset($value[0]) || ! is_array($value[0]) || ! array_key_exists('id', $value[0])) {
                    continue;
                }
                $filtered = array_values(array_filter($value, function ($person) use ($dominantType) {
                    $id = is_array($person) ? trim((string) ($person['id'] ?? '')) : '';

                    return $id !== '' && self::classifyLarkUserIdType($id) === $dominantType;
                }));
                if (empty($filtered)) {
                    unset($fields[$fieldName]);
                } else {
                    $fields[$fieldName] = $filtered;
                }
            }

            $record['fields'] = $wasObject ? (object) $fields : $fields;
        }
        unset($record);

        return [$records, $dominantType];
    }

    private static function classifyLarkUserIdType(string $id): string
    {
        if (str_starts_with($id, 'ou_')) {
            return 'open_id';
        }
        if (str_starts_with($id, 'on_')) {
            return 'union_id';
        }

        return 'user_id';
    }

    /**
     * Create record in Lark Base table
     */
    public function createRecord(
        string $baseId,
        string $tableId,
        array $fields,
        string $leadsyEntityType,
        string $leadsyEntityId
    ): LarkSync {
        $sync = LarkSync::create([
            'tenant_id' => $this->integration->tenant_id,
            'lark_integration_id' => $this->integration->id,
            'module' => 'base',
            'action' => 'create_record',
            'lark_entity_type' => 'record',
            'leadsy_entity_type' => $leadsyEntityType,
            'leadsy_entity_id' => $leadsyEntityId,
            'status' => 'pending',
            'request_data' => $fields,
        ]);

        try {
            $payload = [
                'fields' => $fields,
            ];
            $userIdType = self::detectUserIdTypeFromFields($fields);
            $query = $userIdType ? ['user_id_type' => $userIdType] : [];

            $response = $this->request('POST', "/bitable/v1/apps/{$baseId}/tables/{$tableId}/records", $payload, $query);

            $sync->update([
                'lark_entity_id' => $response['record']['record_id'] ?? null,
                'response_data' => $response,
            ]);

            $sync->markSuccessful($response);

            Log::info('Lark Base record created', [
                'base_id' => $baseId,
                'table_id' => $tableId,
                'record_id' => $response['record']['record_id'] ?? null,
                'sync_id' => $sync->id,
            ]);

            return $sync;
        } catch (Exception $e) {
            $sync->markFailed($e->getMessage());
            Log::error('Failed to create Lark Base record', [
                'base_id' => $baseId,
                'table_id' => $tableId,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * Update record in Lark Base table
     */
    public function updateRecord(
        string $baseId,
        string $tableId,
        string $recordId,
        array $fields
    ): LarkSync {
        $sync = LarkSync::create([
            'tenant_id' => $this->integration->tenant_id,
            'lark_integration_id' => $this->integration->id,
            'module' => 'base',
            'action' => 'update_record',
            'lark_entity_type' => 'record',
            'lark_entity_id' => $recordId,
            'status' => 'pending',
            'request_data' => $fields,
        ]);

        try {
            $payload = [
                'fields' => $fields,
            ];
            $userIdType = self::detectUserIdTypeFromFields($fields);
            $query = $userIdType ? ['user_id_type' => $userIdType] : [];

            $response = $this->request('PUT', "/bitable/v1/apps/{$baseId}/tables/{$tableId}/records/{$recordId}", $payload, $query);

            $sync->markSuccessful($response);

            Log::info('Lark Base record updated', [
                'base_id' => $baseId,
                'table_id' => $tableId,
                'record_id' => $recordId,
                'sync_id' => $sync->id,
            ]);

            return $sync;
        } catch (Exception $e) {
            $sync->markFailed($e->getMessage());
            Log::error('Failed to update Lark Base record', [
                'base_id' => $baseId,
                'table_id' => $tableId,
                'record_id' => $recordId,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * Delete record in Lark Base table
     */
    public function deleteRecord(
        string $baseId,
        string $tableId,
        string $recordId
    ): LarkSync {
        $sync = LarkSync::create([
            'tenant_id' => $this->integration->tenant_id,
            'lark_integration_id' => $this->integration->id,
            'module' => 'base',
            'action' => 'delete_record',
            'lark_entity_type' => 'record',
            'lark_entity_id' => $recordId,
            'status' => 'pending',
        ]);

        try {
            $response = $this->request('DELETE', "/bitable/v1/apps/{$baseId}/tables/{$tableId}/records/{$recordId}");

            $sync->markSuccessful($response);

            Log::info('Lark Base record deleted', [
                'base_id' => $baseId,
                'table_id' => $tableId,
                'record_id' => $recordId,
                'sync_id' => $sync->id,
            ]);

            return $sync;
        } catch (Exception $e) {
            $sync->markFailed($e->getMessage());
            Log::error('Failed to delete Lark Base record', [
                'base_id' => $baseId,
                'table_id' => $tableId,
                'record_id' => $recordId,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * Get records from Lark Base table
     */
    public function getRecords(
        string $baseId,
        string $tableId,
        array $query = []
    ): ?array {
        $params = array_merge([
            'page_size' => 100,
            'page_token' => null,
        ], $query);

        $response = $this->request('GET', "/bitable/v1/apps/{$baseId}/tables/{$tableId}/records", [], $params);

        return $response;
    }

    /**
     * Upload an attachment for Bitable
     */
    public function uploadAttachment(string $appToken, string $filePath, string $fileName): string
    {
        if (! $this->accessToken) {
            throw new Exception('Access token not available');
        }

        $url = $this->baseUrl . '/drive/v1/medias/upload_all';
        
        if (!file_exists($filePath)) {
            throw new Exception("File not found: {$filePath}");
        }
        
        $fileContents = file_get_contents($filePath);
        $fileSize = filesize($filePath);

        $response = \Illuminate\Support\Facades\Http::withHeaders([
            'Authorization' => 'Bearer ' . $this->accessToken,
        ])->attach(
            'file', $fileContents, $fileName
        )->attach(
            'file_name', $fileName
        )->attach(
            'parent_type', 'bitable_file'
        )->attach(
            'parent_node', $appToken
        )->attach(
            'size', (string) $fileSize
        )->post($url);

        if (! $response->successful()) {
            throw new Exception('Lark Media Upload error: ' . $response->body());
        }

        $result = $response->json();

        if (($result['code'] ?? 1) !== 0) {
            throw new Exception('Lark Media Upload API returned error: ' . ($result['msg'] ?? 'Unknown error'));
        }

        return $result['data']['file_token'] ?? '';
    }

    /**
     * Search records from Lark Base table
     */
    public function searchRecords(
        string $baseId,
        string $tableId,
        array $payload = [],
        array $query = [],
        bool $throwOnError = false
    ): ?array {
        try {
            $params = array_merge([
                'page_size' => 100,
                'page_token' => null,
            ], $query);

            $response = $this->request('POST', "/bitable/v1/apps/{$baseId}/tables/{$tableId}/records/search", $payload, $params);

            return $response;
        } catch (Exception $e) {
            // If POST /records/search fails on empty filter payload (e.g. legacy scope/endpoint error),
            // attempt safe fallback to GET /records so Pull remains resilient across Lark API versions.
            if (empty($payload)) {
                try {
                    Log::warning('Lark /records/search failed; attempting GET /records fallback', [
                        'base_id' => $baseId,
                        'table_id' => $tableId,
                        'search_error' => $e->getMessage(),
                    ]);

                    return $this->getRecords($baseId, $tableId, $query);
                } catch (Exception $fallbackErr) {
                    Log::error('Lark GET /records fallback also failed', [
                        'base_id' => $baseId,
                        'table_id' => $tableId,
                        'error' => $fallbackErr->getMessage(),
                    ]);
                }
            }

            Log::error('Failed to search Lark Base records', [
                'base_id' => $baseId,
                'table_id' => $tableId,
                'error' => $e->getMessage(),
            ]);

            if ($throwOnError) {
                throw $e;
            }

            return null;
        }
    }

    /**
     * Batch create records in Lark Base table
     * $records array format: [['fields' => [...]], ['fields' => [...]]]
     */
    public function batchCreateRecords(
        string $baseId,
        string $tableId,
        array $records
    ): array {
        try {
            [$alignedRecords, $userIdType] = self::alignBatchRecordsUserIdType($records);
            $payload = ['records' => $alignedRecords];
            $query = $userIdType ? ['user_id_type' => $userIdType] : [];
            $response = $this->request('POST', "/bitable/v1/apps/{$baseId}/tables/{$tableId}/records/batch_create", $payload, $query);
            return $response;
        } catch (Exception $e) {
            Log::error('Failed to batch create Lark Base records', [
                'base_id' => $baseId,
                'table_id' => $tableId,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * Batch update records in Lark Base table
     * $records array format: [['record_id' => '...', 'fields' => [...]], ...]
     */
    public function batchUpdateRecords(
        string $baseId,
        string $tableId,
        array $records
    ): array {
        try {
            [$alignedRecords, $userIdType] = self::alignBatchRecordsUserIdType($records);
            $payload = ['records' => $alignedRecords];
            $query = $userIdType ? ['user_id_type' => $userIdType] : [];
            $response = $this->request('POST', "/bitable/v1/apps/{$baseId}/tables/{$tableId}/records/batch_update", $payload, $query);
            return $response;
        } catch (Exception $e) {
            Log::error('Failed to batch update Lark Base records', [
                'base_id' => $baseId,
                'table_id' => $tableId,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    public function upsertLead(Lead $lead, LarkBaseTable $baseTable): ?LarkBaseRecordMapping
    {
        return $this->upsertLeadWithResult($lead, $baseTable)['mapping'];
    }

    public function upsertLeadWithResult(Lead $lead, LarkBaseTable $baseTable, array $fieldDefinitions = []): array
    {
        if (! $baseTable->allowsPush()) {
            return [
                'action' => 'skipped',
                'mapping' => null,
                'record_id' => null,
                'reason' => 'Push is not allowed for this mapping direction.',
            ];
        }

        // Strict multi-tenant isolation: never push a lead belonging to another tenant
        if ((int) $lead->tenant_id !== (int) $baseTable->tenant_id) {
            return [
                'action' => 'skipped',
                'mapping' => null,
                'record_id' => null,
                'reason' => 'Tenant mismatch: lead does not belong to this Lark Base mapping tenant.',
            ];
        }

        return TenantContext::withTenant((int) $baseTable->tenant_id, function () use ($lead, $baseTable, $fieldDefinitions) {
            try {
                $lead->loadMissing([
                    'industry', 'funnelStage',
                    'owner.larkSsoUser', 'presalesOwner.larkSsoUser', 'csmOwner.larkSsoUser', 'amOwner.larkSsoUser',
                    'contacts', 'activities', 'aiEvaluations', 'confidentialityAssessment',
                ]);

                if (empty($fieldDefinitions)) {
                    try {
                        $fieldDefinitions = $this->listAllFields($baseTable->app_token, $baseTable->table_id);
                    } catch (\Exception $e) {
                        Log::warning('Failed to list Lark Base fields during upsert', ['error' => $e->getMessage()]);
                    }
                }

                $fields = self::mapLeadToBaseFields(
                    $lead,
                    $baseTable->field_mapping ?: self::DEFAULT_LEAD_FIELD_MAPPING,
                    $fieldDefinitions
                );

                if (empty($fields)) {
                    return [
                        'action' => 'skipped',
                        'mapping' => null,
                        'record_id' => null,
                        'reason' => 'No mapped Lark Base fields have non-empty values for this lead.',
                    ];
                }
                $mapping = LarkBaseRecordMapping::where('lark_base_table_id', $baseTable->id)
                    ->where('leadsy_entity_type', 'lead')
                    ->where('leadsy_entity_id', (string) $lead->id)
                    ->first();

                // Only reuse $lead->external_id if it actually belongs to THIS Lark Base table
                $sameTableExternalId = ($lead->lark_base_id === $baseTable->app_token && $lead->lark_table_id === $baseTable->table_id)
                    ? $lead->external_id
                    : null;
                $recordId = $mapping ? $mapping->lark_record_id : $sameTableExternalId;

                if ($recordId) {
                    try {
                        $this->updateRecord($baseTable->app_token, $baseTable->table_id, $recordId, $fields);
                        $action = 'updated';

                        if (! $mapping) {
                            $mapping = LarkBaseRecordMapping::create([
                                'tenant_id' => $baseTable->tenant_id,
                                'lark_base_table_id' => $baseTable->id,
                                'leadsy_entity_type' => 'lead',
                                'leadsy_entity_id' => (string) $lead->id,
                                'lark_record_id' => $recordId,
                            ]);
                        }
                    } catch (\Exception $updateErr) {
                        $errMsg = strtolower($updateErr->getMessage());
                        $recordMissing = str_contains($errMsg, 'recordidnotfound')
                            || str_contains($errMsg, 'notexist')
                            || str_contains($errMsg, 'not found');

                        if (! $recordMissing) {
                            throw $updateErr;
                        }

                        // Record was deleted in Lark Base — recreate cleanly and update mapping
                        $sync = $this->createRecord($baseTable->app_token, $baseTable->table_id, $fields, 'lead', (string) $lead->id);
                        $action = 'added';

                        if ($mapping) {
                            $mapping->update(['lark_record_id' => $sync->lark_entity_id]);
                        } else {
                            $mapping = LarkBaseRecordMapping::create([
                                'tenant_id' => $baseTable->tenant_id,
                                'lark_base_table_id' => $baseTable->id,
                                'leadsy_entity_type' => 'lead',
                                'leadsy_entity_id' => (string) $lead->id,
                                'lark_record_id' => $sync->lark_entity_id,
                            ]);
                        }

                        Lead::withoutEvents(function () use ($lead, $sync, $baseTable) {
                            $lead->update([
                                'external_id' => $sync->lark_entity_id,
                                'lark_base_id' => $baseTable->app_token,
                                'lark_table_id' => $baseTable->table_id,
                            ]);
                        });
                    }
                } else {
                    $sync = $this->createRecord($baseTable->app_token, $baseTable->table_id, $fields, 'lead', (string) $lead->id);
                    $action = 'added';

                    $mapping = LarkBaseRecordMapping::create([
                        'tenant_id' => $baseTable->tenant_id,
                        'lark_base_table_id' => $baseTable->id,
                        'leadsy_entity_type' => 'lead',
                        'leadsy_entity_id' => (string) $lead->id,
                        'lark_record_id' => $sync->lark_entity_id,
                    ]);

                    Lead::withoutEvents(function () use ($lead, $sync, $baseTable) {
                        $lead->update([
                            'external_id' => $sync->lark_entity_id,
                            'lark_base_id' => $baseTable->app_token,
                            'lark_table_id' => $baseTable->table_id,
                        ]);
                    });
                }

                $mapping->update([
                    'last_leadsy_updated_at' => now(),
                    'last_sync_source' => 'leadsy',
                ]);

                $baseTable->update(['last_push_at' => now()]);

                return [
                    'action' => $action,
                    'mapping' => $mapping,
                    'record_id' => $mapping->lark_record_id,
                    'reason' => null,
                    'payload' => $fields,
                ];
            } catch (\Exception $e) {
                Log::error('Failed to push lead to Lark', [
                    'lead_id' => $lead->id,
                    'error' => $e->getMessage(),
                ]);

                return [
                    'action' => 'failed',
                    'mapping' => null,
                    'record_id' => null,
                    'reason' => 'Push failed: ' . $e->getMessage(),
                    'payload' => $fields ?? [],
                ];
            }
        });
    }

    public function syncRecordToLead(LarkBaseTable $baseTable, string $recordId, ?array $record = null): ?Lead
    {
        return $this->syncRecordToLeadWithResult($baseTable, $recordId, $record)['lead'];
    }

    public function syncRecordToLeadWithResult(LarkBaseTable $baseTable, string $recordId, ?array $record = null, bool $pushBackLeadsyId = true): array
    {
        if (! $baseTable->allowsPull()) {
            return [
                'action' => 'skipped',
                'lead' => null,
                'lead_id' => null,
                'reason' => 'Pull is not allowed for this mapping direction.',
            ];
        }

        return TenantContext::withTenant((int) $baseTable->tenant_id, function () use ($baseTable, $recordId, $record, $pushBackLeadsyId) {
            try {
                $record ??= $this->getRecord($baseTable->app_token, $baseTable->table_id, $recordId);
                $fields = $record['fields'] ?? [];
                $fields['Record ID'] = $record['record_id'] ?? $recordId;
                $attributes = self::mapBaseFieldsToLead($fields, $baseTable->field_mapping ?: self::DEFAULT_LEAD_FIELD_MAPPING);
                $originalLeadsyId = $attributes['leadsy_id'] ?? null;

                if (trim((string) ($attributes['company_name'] ?? '')) === '') {
                    Log::warning('Skipping Lark Base record without company name', [
                        'base_table_id' => $baseTable->id,
                        'record_id' => $recordId,
                    ]);

                    return [
                        'action' => 'skipped',
                        'lead' => null,
                        'lead_id' => null,
                        'reason' => 'Lark Base record does not contain a mapped company name.',
                    ];
                }

                $mapping = LarkBaseRecordMapping::where('lark_base_table_id', $baseTable->id)
                    ->where('lark_record_id', $recordId)
                    ->first();

                $lead = $mapping
                    ? Lead::where('tenant_id', $baseTable->tenant_id)->find($mapping->leadsy_entity_id)
                    : null;

                // Validate leadsy_id is a strict positive integer before querying Postgres bigint column
                if (! $lead && ! empty($attributes['leadsy_id'])) {
                    $rawLeadsyId = trim((string) $attributes['leadsy_id']);
                    if (ctype_digit($rawLeadsyId) && (int) $rawLeadsyId > 0) {
                        $lead = Lead::where('tenant_id', $baseTable->tenant_id)->find((int) $rawLeadsyId);
                    }
                }

                if (! $lead && ! empty($attributes['external_id'])) {
                    $lead = Lead::where('tenant_id', $baseTable->tenant_id)
                        ->where('external_id', trim((string) $attributes['external_id']))
                        ->first();
                }

                if (! $lead) {
                    $lead = Lead::where('tenant_id', $baseTable->tenant_id)
                        ->where('external_id', $recordId)
                        ->first();
                }

                $contactName = $attributes['contact_name'] ?? null;
                $contactPhone = $attributes['contact_phone'] ?? null;
                $funnelStageName = $attributes['funnel_stage'] ?? null;
                $ownerRef = $attributes['owner'] ?? null;
                $presalesOwnerRef = $attributes['presales_owner'] ?? null;
                $amOwnerRef = $attributes['am_owner'] ?? null;
                $csmOwnerRef = $attributes['csm_owner'] ?? null;

                if (! $lead) {
                    $normalizedIncomingCompany = self::normalizeCompanyNameForDedupe($attributes['company_name'] ?? null);
                    $normalizedIncomingBrand = self::normalizeCompanyNameForDedupe($attributes['brand'] ?? null);

                    $lead = Lead::where('tenant_id', $baseTable->tenant_id)
                        ->where(function ($query) use ($attributes, $contactPhone) {
                            $hasCondition = false;

                            if (! empty($attributes['brand'])) {
                                $brandLower = mb_strtolower(trim((string) $attributes['brand']));
                                $query->orWhereRaw('LOWER(TRIM(brand)) = ?', [$brandLower]);
                                $hasCondition = true;
                            }

                            if (! empty($attributes['company_name'])) {
                                $nameLower = mb_strtolower(trim((string) $attributes['company_name']));
                                $query->orWhereRaw('LOWER(TRIM(company_name)) = ?', [$nameLower]);
                                $hasCondition = true;
                            }

                            if (! empty($attributes['phone'])) {
                                $query->orWhere('phone', trim((string) $attributes['phone']));
                                $hasCondition = true;
                            }

                            if (! empty($contactPhone)) {
                                $query->orWhereHas('contacts', function ($contactQuery) use ($contactPhone) {
                                    $contactQuery->where('phone', trim((string) $contactPhone));
                                });
                                $hasCondition = true;
                            }

                            if (! $hasCondition) {
                                $query->whereRaw('1 = 0');
                            }
                        })
                        ->first();

                    // Secondary fuzzy dedupe: match company_name/brand ignoring legal entity prefixes/suffixes (PT, CV, UD, Tbk, etc.)
                    if (! $lead && $normalizedIncomingCompany !== '') {
                        $tokens = array_values(array_filter(explode(' ', $normalizedIncomingCompany), fn ($t) => mb_strlen($t) >= 3));
                        $anchorToken = $tokens[0] ?? $normalizedIncomingCompany;
                        if (mb_strlen($anchorToken) >= 3) {
                            $candidates = Lead::where('tenant_id', $baseTable->tenant_id)
                                ->where(function ($q) use ($anchorToken) {
                                    $q->whereRaw('LOWER(company_name) LIKE ?', ['%' . $anchorToken . '%'])
                                        ->orWhereRaw('LOWER(brand) LIKE ?', ['%' . $anchorToken . '%']);
                                })
                                ->limit(25)
                                ->get();

                            foreach ($candidates as $candidate) {
                                $candCompany = self::normalizeCompanyNameForDedupe($candidate->company_name);
                                $candBrand = self::normalizeCompanyNameForDedupe($candidate->brand);
                                if ($candCompany === $normalizedIncomingCompany
                                    || ($normalizedIncomingBrand !== '' && ($candBrand === $normalizedIncomingBrand || $candCompany === $normalizedIncomingBrand))) {
                                    $lead = $candidate;
                                    break;
                                }
                            }
                        }
                    }
                }

                $action = $lead ? 'updated' : 'added';
                $wasModified = false;

                unset(
                    $attributes['leadsy_id'],
                    $attributes['funnel_stage'],
                    $attributes['owner'],
                    $attributes['presales_owner'],
                    $attributes['am_owner'],
                    $attributes['csm_owner'],
                    $attributes['contact_name'],
                    $attributes['contact_phone']
                );

                // Sanitize lead_score to integer 0..100 or drop invalid values
                if (array_key_exists('lead_score', $attributes)) {
                    if ($attributes['lead_score'] === null || $attributes['lead_score'] === '' || ! is_numeric($attributes['lead_score'])) {
                        unset($attributes['lead_score']);
                    } else {
                        $attributes['lead_score'] = max(0, min(100, (int) round((float) $attributes['lead_score'])));
                    }
                }

                // Sanitize qualification_status to PostgreSQL CHECK constraint enum values
                // ('pending', 'eligible', 'potential', 'not_eligible') so arbitrary Lark labels never crash Pull
                if (array_key_exists('qualification_status', $attributes)) {
                    $normalizedStatus = self::normalizeQualificationStatus($attributes['qualification_status']);
                    if ($normalizedStatus !== null) {
                        $attributes['qualification_status'] = $normalizedStatus;
                    } else {
                        unset($attributes['qualification_status']);
                    }
                }

                // Enforce PostgreSQL VARCHAR length limits safely (leads.phone is VARCHAR(30), others VARCHAR(255))
                if (isset($attributes['phone']) && is_scalar($attributes['phone'])) {
                    $attributes['phone'] = mb_substr(trim((string) $attributes['phone']), 0, 30);
                }
                foreach (['company_name', 'brand', 'website', 'email', 'business_category', 'external_place_id'] as $strCol) {
                    if (isset($attributes[$strCol]) && is_scalar($attributes[$strCol])) {
                        $attributes[$strCol] = mb_substr(trim((string) $attributes[$strCol]), 0, 255);
                    }
                }

                // Resolve Funnel Stage by name (case-insensitive)
                if (! empty($funnelStageName)) {
                    $stageLower = mb_strtolower(trim((string) $funnelStageName));
                    $stage = FunnelStage::where('is_active', true)
                        ->whereRaw('LOWER(TRIM(name)) = ?', [$stageLower])
                        ->first();
                    if ($stage) {
                        $attributes['funnel_stage_id'] = $stage->id;
                    }
                }

                // Resolve Owners STRICTLY within $baseTable->tenant_id (prevents cross-tenant assignment)
                foreach ([
                    'owner_id' => $ownerRef,
                    'presales_owner_id' => $presalesOwnerRef,
                    'am_owner_id' => $amOwnerRef,
                    'csm_owner_id' => $csmOwnerRef,
                ] as $column => $ref) {
                    $resolvedUserId = self::resolveTenantUserId((int) $baseTable->tenant_id, $ref);
                    if ($resolvedUserId !== null) {
                        $attributes[$column] = $resolvedUserId;
                    }
                }

                // Drop null/empty values on update so empty Lark cells do not wipe existing Leadsy data
                $cleanAttributes = array_filter($attributes, fn ($v) => $v !== null && $v !== '');

                if ($lead) {
                    // Check if this lead is already mapped to a DIFFERENT Lark record in this table.
                    $existingMapping = LarkBaseRecordMapping::where('lark_base_table_id', $baseTable->id)
                        ->where('leadsy_entity_type', 'lead')
                        ->where('leadsy_entity_id', (string) $lead->id)
                        ->first();

                    if ($existingMapping && $existingMapping->lark_record_id !== $recordId) {
                        // Data-quality warning (two Lark rows share one Leadsy ID), not a sync failure:
                        // the first linked record stays authoritative, the duplicate row is skipped.
                        return [
                            'action' => 'skipped',
                            'lead' => $lead,
                            'lead_id' => $lead->id,
                            'reason' => "Duplikat di Lark Base: Lead Leadsy ID {$lead->id} sudah terhubung ke record {$existingMapping->lark_record_id}; record {$recordId} dilewati. Hapus/merge baris duplikat di Lark Base.",
                        ];
                    }

                    $cleanAttributes['external_id'] = $recordId;
                    $cleanAttributes['lark_base_id'] = $baseTable->app_token;
                    $cleanAttributes['lark_table_id'] = $baseTable->table_id;
                    Lead::withoutEvents(fn () => $lead->update($cleanAttributes));
                    $wasModified = $lead->wasChanged();

                    [$sourceType, $channelType] = self::resolveMappingSourceAndChannel($baseTable);

                    // Identity must match the DB unique index (lead_id, source_type, COALESCE(source_ref,'')).
                    // Lark tokens are attributes, not identity, otherwise a lead pulled from a second
                    // table/mapping violates lead_sources_identity_unique.
                    \App\Models\LeadSource::updateOrCreate([
                        'lead_id' => $lead->id,
                        'source_type' => $sourceType->slug,
                        'source_ref' => null,
                    ], [
                        'tenant_id' => $baseTable->tenant_id,
                        'lark_app_token' => $baseTable->app_token,
                        'lark_table_id' => $baseTable->table_id,
                        'channel_type_id' => $channelType?->id,
                        'confidence' => 'high',
                        'last_verified_at' => now(),
                    ]);
                } else {
                    $lead = Lead::withoutEvents(fn () => Lead::create(array_merge($cleanAttributes, [
                        'tenant_id' => $baseTable->tenant_id,
                        'qualification_status' => $cleanAttributes['qualification_status'] ?? 'pending',
                        'duplicate_status' => 'new',
                        'ai_mode' => 'manual',
                        'external_id' => $recordId,
                        'lark_base_id' => $baseTable->app_token,
                        'lark_table_id' => $baseTable->table_id,
                    ])));

                    [$sourceType, $channelType] = self::resolveMappingSourceAndChannel($baseTable);

                    // Identity must match the DB unique index (lead_id, source_type, COALESCE(source_ref,'')).
                    // Lark tokens are attributes, not identity, otherwise a lead pulled from a second
                    // table/mapping violates lead_sources_identity_unique.
                    \App\Models\LeadSource::updateOrCreate([
                        'lead_id' => $lead->id,
                        'source_type' => $sourceType->slug,
                        'source_ref' => null,
                    ], [
                        'tenant_id' => $baseTable->tenant_id,
                        'lark_app_token' => $baseTable->app_token,
                        'lark_table_id' => $baseTable->table_id,
                        'channel_type_id' => $channelType?->id,
                        'confidence' => 'high',
                        'last_verified_at' => now(),
                    ]);
                }

                if ($contactName || $contactPhone) {
                    $contactAttributes = [];
                    if ($contactPhone) {
                        $contactPhone = substr(trim((string) $contactPhone), 0, 30);
                        $contactAttributes['phone'] = $contactPhone;
                    }
                    if ($contactName) {
                        $contactName = substr(trim((string) $contactName), 0, 255);
                        $contactAttributes['name'] = $contactName;
                        $lead->contacts()->updateOrCreate(
                            ['name' => $contactName],
                            $contactAttributes
                        );
                    } elseif ($contactPhone) {
                        $contactAttributes['name'] = 'Contact (' . $contactPhone . ')';
                        $lead->contacts()->updateOrCreate(
                            ['phone' => $contactPhone],
                            $contactAttributes
                        );
                    }
                }

                LarkBaseRecordMapping::updateOrCreate(
                    [
                        'lark_base_table_id' => $baseTable->id,
                        'lark_record_id' => $recordId,
                    ],
                    [
                        'tenant_id' => $baseTable->tenant_id,
                        'leadsy_entity_type' => 'lead',
                        'leadsy_entity_id' => (string) $lead->id,
                        'last_lark_updated_at' => now(),
                        'last_leadsy_updated_at' => $lead->fresh()?->updated_at ?? now(),
                        'last_sync_source' => 'lark',
                    ]
                );

                $baseTable->update(['last_pull_at' => now()]);

                $fieldMap = $baseTable->field_mapping ?: self::DEFAULT_LEAD_FIELD_MAPPING;
                $needsLeadsyIdWriteback = ! empty($fieldMap['leadsy_id'])
                    && $baseTable->allowsPush()
                    && (empty($originalLeadsyId) || (string) $originalLeadsyId !== (string) $lead->id);

                if ($pushBackLeadsyId && $needsLeadsyIdWriteback) {
                    try {
                        $this->updateRecord($baseTable->app_token, $baseTable->table_id, $recordId, [
                            $fieldMap['leadsy_id'] => (string) $lead->id,
                        ]);
                    } catch (\Exception $e) {
                        Log::warning('Failed to push leadsy_id feedback to Lark Base', [
                            'record_id' => $recordId,
                            'lead_id' => $lead->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }

                if ($action === 'added' || $wasModified) {
                    app(\App\Services\Enrichment\LeadEnrichmentTriggerService::class)->trigger($lead, 'lark_sync');
                }

                return [
                    'action' => $action,
                    'lead' => $lead,
                    'lead_id' => $lead->id,
                    'reason' => null,
                    'needs_leadsy_id_writeback' => $needsLeadsyIdWriteback,
                    'leadsy_id_field' => $fieldMap['leadsy_id'] ?? null,
                ];
            } catch (\Exception $e) {
                Log::error('Failed to pull Lark record to lead', [
                    'record_id' => $recordId,
                    'error' => $e->getMessage(),
                ]);

                $reason = $e->getMessage();
                if (str_contains($reason, 'duplicate key value violates unique constraint')) {
                    $reason = 'Database duplicate constraint violated: ' . preg_replace('/.*DETAIL:\s*/', '', $reason);
                }

                return [
                    'action' => 'failed',
                    'lead' => null,
                    'lead_id' => null,
                    'reason' => 'Pull failed: ' . $reason,
                ];
            }
        });
    }

    /**
     * Resolve a Lark user reference (name or email) strictly inside the given tenant.
     */
    private static function resolveTenantUserId(int $tenantId, mixed $ref): ?int
    {
        if (! is_scalar($ref)) {
            return null;
        }
        $value = trim((string) $ref);
        if ($value === '') {
            return null;
        }

        // If multi-person string ("Alice, Bob"), take the primary (first) person
        if (str_contains($value, ',')) {
            $value = trim(explode(',', $value)[0]);
        }

        $lower = mb_strtolower($value);

        $user = User::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->where(function ($q) use ($lower) {
                $q->whereRaw('LOWER(TRIM(email)) = ?', [$lower])
                    ->orWhereRaw('LOWER(TRIM(name)) = ?', [$lower]);
            })
            ->first(['id']);

        return $user?->id;
    }

    public function getRecord(string $baseId, string $tableId, string $recordId): array
    {
        return $this->request('GET', "/bitable/v1/apps/{$baseId}/tables/{$tableId}/records/{$recordId}");
    }

    /**
     * Map Leadsy lead to Lark Base record fields
     */
    public static function mapLeadToBaseFields(Lead $lead, array $fieldMapping = self::DEFAULT_LEAD_FIELD_MAPPING, array $fieldDefinitions = []): array
    {
        $latestAiEvaluation = $lead->aiEvaluations->first();

        $values = [
            'leadsy_id' => (string) $lead->id,
            'external_id' => $lead->external_id,
            'company_name' => $lead->company_name,
            'brand' => $lead->brand,
            'website' => $lead->website,
            'email' => $lead->email,
            'phone' => $lead->phone,
            'address' => $lead->address,
            'business_category' => $lead->business_category ?: $lead->businessCategory?->name,
            'lead_score' => $lead->lead_score,
            'qualification_status' => $lead->qualification_status,
            'funnel_stage' => $lead->funnelStage?->name,
            'owner' => $lead->owner,
            'presales_owner' => $lead->presalesOwner,
            'csm_owner' => $lead->csmOwner,
            'am_owner' => $lead->amOwner,
            'external_place_id' => $lead->external_place_id,
            'contact_name' => $lead->contacts?->first()?->name,
            'contact_phone' => $lead->contacts?->first()?->phone,
            'meeting_link' => $lead->meeting_link,
            'budget' => $lead->budget,
            'authority' => $lead->authority,
            'needs' => $lead->needs,
            'timeline' => $lead->timeline,
            'competitor' => $lead->competitor,
            'meeting_summary_attachment' => config('app.url') . "/api/leads/{$lead->id}/meeting-summary/pdf",
            'eligibility_status' => $lead->qualification_status,
            'confidentiality_score' => $lead->confidentialityAssessment?->score,
            'eligibility_reason' => $latestAiEvaluation?->eligibility_reason,
            'presales_analysis' => $latestAiEvaluation?->presales_analysis,
            'presales_recommendation' => $latestAiEvaluation?->presales_recommendation,
            'general_meeting_summary' => self::stringifyMeetingSummaryForBase($lead->general_meeting_summary),
            'discovery_meeting_summary' => self::stringifyMeetingSummaryForBase($lead->discovery_meeting_summary),
            'demo_meeting_summary' => self::stringifyMeetingSummaryForBase($lead->demo_meeting_summary),
            'follow_up_meeting_summary' => self::stringifyMeetingSummaryForBase($lead->follow_up_meeting_summary),
            'proposal_discussion_summary' => self::stringifyMeetingSummaryForBase($lead->proposal_discussion_summary),
            'closing_discussion_summary' => self::stringifyMeetingSummaryForBase($lead->closing_discussion_summary),
            'handover_to_csm_summary' => self::stringifyMeetingSummaryForBase($lead->handover_to_csm_summary),
        ];

        return collect($fieldMapping)
            ->filter(fn ($larkField) => !empty($larkField) && strcasecmp((string) $larkField, 'Record ID') !== 0)
            ->mapWithKeys(fn ($larkField, $leadsyField) => [$larkField => $values[$leadsyField] ?? null])
            ->map(fn ($value, string $larkField) => self::normalizeLeadValueForBaseField(
                $value,
                self::findBaseFieldDefinition($larkField, $fieldDefinitions),
                !empty($fieldDefinitions)
            ))
            ->filter(fn ($value): bool => $value !== null)
            ->all();
    }

    private static function stringifyMeetingSummaryForBase(mixed $summary): ?string
    {
        if (empty($summary)) {
            return null;
        }
        if (is_string($summary)) {
            return trim($summary) !== '' ? trim($summary) : null;
        }
        if (is_array($summary)) {
            $parts = [];
            foreach (['executive_summary', 'summary', 'overview', 'key_points', 'action_items'] as $key) {
                if (empty($summary[$key])) {
                    continue;
                }
                $val = $summary[$key];
                if (is_string($val)) {
                    $parts[] = trim($val);
                } elseif (is_array($val)) {
                    $flat = array_filter(array_map(fn ($item) => is_scalar($item) ? trim((string) $item) : (is_array($item) ? trim((string) ($item['text'] ?? $item['task'] ?? $item['title'] ?? '')) : ''), $val));
                    if (! empty($flat)) {
                        $parts[] = implode('; ', $flat);
                    }
                }
            }

            return ! empty($parts) ? implode("\n", $parts) : self::stringifyBaseScalar($summary);
        }

        return self::stringifyBaseScalar($summary);
    }

    private static function findBaseFieldDefinition(string $larkField, array $fieldDefinitions): ?array
    {
        if (isset($fieldDefinitions[$larkField]) && is_array($fieldDefinitions[$larkField])) {
            return $fieldDefinitions[$larkField];
        }

        foreach ($fieldDefinitions as $fieldDefinition) {
            if (($fieldDefinition['field_name'] ?? null) === $larkField) {
                return $fieldDefinition;
            }
        }

        return null;
    }

    private static function normalizeLeadValueForBaseField($value, ?array $fieldDefinition, bool $hasFieldDefinitions = false)
    {
        if ($value === null || $value === '' || $value === []) {
            return null;
        }

        // If field definitions are available and this field is not in the Lark table, skip it to prevent FieldNameNotFound error
        if ($hasFieldDefinitions && $fieldDefinition === null) {
            return null;
        }

        $type = (int) ($fieldDefinition['type'] ?? 1);
        $uiType = (string) ($fieldDefinition['ui_type'] ?? '');

        // Skip read-only / system-computed Lark Bitable fields (Lookup, Formula, CreatedTime, ModifiedTime, CreatedUser, ModifiedUser, AutoNumber)
        if (in_array($type, [19, 20, 1001, 1002, 1003, 1004, 1005], true)
            || in_array($uiType, ['Formula', 'Lookup', 'CreatedTime', 'ModifiedTime', 'CreatedUser', 'ModifiedUser', 'AutoNumber'], true)) {
            return null;
        }

        if ($type === 11 || $uiType === 'User') {
            if ($value instanceof \App\Models\User) {
                $larkUserId = $value->larkSsoUser?->lark_user_id;
                if (! empty($larkUserId)) {
                    return [['id' => (string) $larkUserId]];
                }

                // Skip Person field if user is not linked to a Lark user ID (avoids UserFieldConvFail on email)
                return null;
            }

            return null;
        }

        if ($value instanceof \App\Models\User) {
            $value = $value->name;
        }

        if (is_bool($value)) {
            return $type === 7 ? $value : ($value ? 'Yes' : 'No');
        }

        if ($type === 2) {
            return is_numeric($value) ? (float) $value : null;
        }

        if ($type === 3 || $uiType === 'SingleSelect') {
            // Lark Bitable Open API v1 requires a plain string for Single Select
            $str = trim(self::stringifyBaseScalar($value));

            return $str !== '' ? $str : null;
        }

        if ($type === 4 || $uiType === 'MultiSelect') {
            // Lark Bitable Open API v1 requires an array of plain strings for Multi Select
            $arr = is_array($value) ? array_values($value) : array_map('trim', explode(',', self::stringifyBaseScalar($value)));
            $clean = array_values(array_filter(array_map(fn ($v) => trim(self::stringifyBaseScalar($v)), $arr), fn ($s) => $s !== ''));

            return ! empty($clean) ? $clean : null;
        }

        if ($type === 5) {
            if (is_numeric($value)) {
                return (int) $value;
            }

            $timestamp = strtotime((string) $value);

            return $timestamp ? $timestamp * 1000 : null;
        }

        if ($type === 7) {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN);
        }

        if ($type === 15 || $uiType === 'Url') {
            $url = trim(self::stringifyBaseScalar($value));
            if ($url === '' || in_array(mb_strtolower($url), ['-', 'n/a', 'na', 'none', 'null'], true)) {
                return null;
            }

            // Lark Bitable strictly requires an http:// or https:// scheme on Url fields (avoids URLFieldConvFail)
            if (! preg_match('#^https?://#i', $url)) {
                if (preg_match('#^[a-z0-9.-]+\.[a-z]{2,}(/.*)?$#i', $url)) {
                    $url = 'https://' . $url;
                } else {
                    return null;
                }
            }

            if (! filter_var($url, FILTER_VALIDATE_URL)) {
                return null;
            }

            return [
                'link' => $url,
                'text' => $url,
            ];
        }

        if ($type === 13 || $uiType === 'Phone') {
            $phone = trim(self::stringifyBaseScalar($value));

            return $phone !== '' ? $phone : null;
        }

        if ($type === 17 || $uiType === 'Attachment') {
            return null; // Attachments are handled separately (e.g. SyncMeetingSummaryPdfToLarkBaseJob)
        }

        return self::stringifyBaseScalar($value);
    }

    /**
     * Resolve which Lead Source / Lead Channel a lead pulled through this
     * mapping should be tagged with.
     *
     * If the admin picked a source/channel on the mapping (Settings ->
     * Integrations -> Lark Base -> Add/Edit Mapping), use that. Otherwise,
     * fall back to the legacy behavior: a generic "Lark" source with a
     * channel auto-named after the Base table, so older mappings that
     * predate this setting keep working unchanged.
     *
     * @return array{0: \App\Models\LeadSourceType, 1: \App\Models\LeadChannelType|null}
     */
    private static function resolveMappingSourceAndChannel(\App\Models\LarkBaseTable $baseTable): array
    {
        if ($baseTable->default_source_type) {
            $sourceType = \App\Models\LeadSourceType::where('slug', $baseTable->default_source_type)->first();

            if ($sourceType) {
                $channelType = $baseTable->default_channel_type_id
                    ? \App\Models\LeadChannelType::find($baseTable->default_channel_type_id)
                    : null;

                return [$sourceType, $channelType];
            }
        }

        $sourceType = \App\Models\LeadSourceType::firstOrCreate(
            ['slug' => 'lark'],
            [
                'name' => 'Lark',
                'description' => 'Lark Base sync',
                'sort_order' => 50,
                'is_active' => true,
            ]
        );

        $channelSlug = \Illuminate\Support\Str::slug($baseTable->table_name);
        if (empty($channelSlug)) {
            $channelSlug = 'lark-table-' . strtolower($baseTable->table_id);
        }

        $channelType = \App\Models\LeadChannelType::firstOrCreate(
            ['slug' => $channelSlug],
            [
                'lead_source_type_id' => $sourceType->id,
                'name' => $baseTable->table_name,
                'description' => 'Synced from Lark Base',
                'sort_order' => 10,
                'is_active' => true,
            ]
        );

        return [$sourceType, $channelType];
    }

    private static function stringifyBaseScalar($value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        if (is_array($value)) {
            // Check if it's a flat array of scalars
            $isFlat = true;
            foreach ($value as $item) {
                if (!is_scalar($item)) {
                    $isFlat = false;
                    break;
                }
            }
            if ($isFlat) {
                return implode(', ', $value);
            }
        }

        return json_encode($value);
    }

    public static function mapBaseFieldsToLead(array $fields, array $fieldMapping = self::DEFAULT_LEAD_FIELD_MAPPING): array
    {
        // Build safe reverse lookup: larkFieldName -> list of leadsyField keys (avoids array_flip crash on null/empty)
        $reverse = [];
        foreach ($fieldMapping as $leadsyField => $larkField) {
            if (! is_string($larkField) || trim($larkField) === '') {
                continue;
            }
            $reverse[$larkField][] = (string) $leadsyField;
        }

        $attributes = [];

        foreach ($fields as $larkField => $value) {
            $leadsyFields = $reverse[$larkField] ?? [];
            if (empty($leadsyFields)) {
                continue;
            }

            $normalized = self::normalizeBaseValue($value);
            foreach ($leadsyFields as $leadsyField) {
                if (! array_key_exists($leadsyField, $attributes) || $attributes[$leadsyField] === null || $attributes[$leadsyField] === '') {
                    $attributes[$leadsyField] = $normalized;
                }
            }
        }

        return collect($attributes)
            ->only([
                'leadsy_id',
                'external_id',
                'company_name',
                'brand',
                'website',
                'email',
                'phone',
                'address',
                'business_category',
                'lead_score',
                'qualification_status',
                'external_place_id',
                'funnel_stage',
                'owner',
                'presales_owner',
                'am_owner',
                'csm_owner',
                'contact_name',
                'contact_phone',
                'meeting_link',
                'budget',
                'authority',
                'needs',
                'timeline',
                'competitor',
            ])
            ->all();
    }

    public static function normalizeCompanyNameForDedupe(?string $name): string
    {
        if ($name === null) {
            return '';
        }

        $clean = mb_strtolower(trim($name));
        if ($clean === '') {
            return '';
        }

        // Replace punctuation with spaces
        $clean = preg_replace('/[.,\/\-_()]+/u', ' ', $clean) ?? $clean;
        // Strip common Indonesian/international legal entity prefixes & suffixes
        $clean = preg_replace('/\b(pt|cv|ud|fa|pd|tbk|ltd|inc|llc|corp|co|gmbh|yayasan|koperasi)\b/u', ' ', $clean) ?? $clean;
        $clean = preg_replace('/\s+/u', ' ', trim($clean)) ?? trim($clean);

        return $clean;
    }

    /**
     * Normalize arbitrary Lark Base status labels to PostgreSQL's strict
     * leads.qualification_status enum ('pending', 'eligible', 'potential', 'not_eligible').
     */
    private static function normalizeQualificationStatus(mixed $raw): ?string
    {
        if (! is_scalar($raw)) {
            return null;
        }

        $key = preg_replace('/[\s\-]+/', '_', mb_strtolower(trim((string) $raw)));
        if ($key === '' || $key === null) {
            return null;
        }

        return match ($key) {
            'pending', 'new', 'open', 'draft', 'unqualified', 'baru' => 'pending',
            'eligible', 'qualified', 'approved', 'yes', 'pass', 'passed', 'layak' => 'eligible',
            'potential', 'warm', 'hot', 'follow_up', 'followup', 'contacted', 'proposal', 'negotiation', 'need_review', 'review', 'potensial' => 'potential',
            'not_eligible', 'noteligible', 'ineligible', 'disqualified', 'rejected', 'lost', 'no', 'invalid', 'tidak_layak' => 'not_eligible',
            default => null,
        };
    }

    private static function normalizeBaseValue($value)
    {
        if ($value === null || $value === '' || $value === []) {
            return null;
        }

        if (is_array($value)) {
            // Lark /records/search wraps Formula & Lookup fields as {"type": 1, "value": [...]}
            if (array_key_exists('value', $value) && (array_key_exists('type', $value) || count($value) <= 2)) {
                return self::normalizeBaseValue($value['value']);
            }

            // Lark URL object: { "link": "https://...", "text": "..." }
            if (array_key_exists('link', $value) && is_string($value['link']) && trim($value['link']) !== '') {
                return trim($value['link']);
            }

            if (array_key_exists('text', $value)) {
                return is_scalar($value['text']) ? trim((string) $value['text']) : null;
            }

            // Lark Person object: { "email": "...", "name": "...", "id": "..." }
            if (array_key_exists('email', $value) && is_string($value['email']) && trim($value['email']) !== '') {
                return trim($value['email']);
            }

            if (array_key_exists('name', $value) && is_string($value['name']) && trim($value['name']) !== '') {
                return trim($value['name']);
            }

            // List of rich-text segments (Lark /records/search returns [{"text": "...", "type": "text"}])
            if (isset($value[0]) && is_array($value[0])) {
                if (array_key_exists('link', $value[0])) {
                    $joined = collect($value)->pluck('link')->filter(fn ($v) => is_scalar($v) && trim((string) $v) !== '')->implode(', ');

                    return $joined !== '' ? $joined : null;
                }

                if (array_key_exists('text', $value[0])) {
                    $joined = collect($value)->pluck('text')->filter(fn ($v) => is_scalar($v))->implode('');

                    return trim($joined) !== '' ? trim($joined) : null;
                }

                if (array_key_exists('email', $value[0])) {
                    $joined = collect($value)->pluck('email')->filter(fn ($v) => is_scalar($v) && trim((string) $v) !== '')->implode(', ');

                    return $joined !== '' ? $joined : null;
                }

                if (array_key_exists('name', $value[0])) {
                    $joined = collect($value)->pluck('name')->filter(fn ($v) => is_scalar($v) && trim((string) $v) !== '')->implode(', ');

                    return $joined !== '' ? $joined : null;
                }
            }

            // Flat list of scalars (e.g. Multi-Select ["Option A", "Option B"])
            if (array_is_list($value)) {
                $scalars = array_values(array_filter(
                    array_map(fn ($v) => is_scalar($v) ? trim((string) $v) : '', $value),
                    fn ($s) => $s !== ''
                ));

                return ! empty($scalars) ? implode(', ', $scalars) : null;
            }

            return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return is_string($value) ? (trim($value) !== '' ? trim($value) : null) : $value;
    }
}
