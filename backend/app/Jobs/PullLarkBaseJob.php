<?php

namespace App\Jobs;

use App\Models\LarkBaseTable;
use App\Models\LarkIntegration;
use App\Services\Lark\LarkBaseService;
use App\Support\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class PullLarkBaseJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Stay safely under Horizon supervisor timeout (240s) & Redis retry_after (300s).
     * Large tables automatically paginate across chained continuation jobs.
     */
    public int $timeout = 220;

    public int $tries = 2;

    protected int $baseTableId;

    protected int $limit;

    protected ?string $startPageToken;

    protected int $processedSoFar;

    public function __construct(int $baseTableId, int $limit = 10000, ?string $startPageToken = null, int $processedSoFar = 0)
    {
        $this->baseTableId = $baseTableId;
        $this->limit = $limit;
        $this->startPageToken = $startPageToken;
        $this->processedSoFar = $processedSoFar;
    }

    public function handle(): void
    {
        $startedAt = microtime(true);
        $baseTable = TenantContext::withoutTenantScope(fn () => LarkBaseTable::find($this->baseTableId));
        if (! $baseTable || ! $baseTable->is_active || ! $baseTable->allowsPull()) {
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
            $pageToken = $this->startPageToken;
            $processed = $this->processedSoFar;
            $writebackQueue = [];

            do {
                $remaining = max(1, $this->limit - $processed);
                $records = $service->searchRecords(
                    $baseTable->app_token,
                    $baseTable->table_id,
                    [],
                    [
                        'page_size' => min(200, $remaining),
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
                    try {
                        // Defer leadsy_id feedback writes so we can batch-update them instead of N individual PUTs
                        $res = $service->syncRecordToLeadWithResult($baseTable, $recordId, $record, pushBackLeadsyId: false);
                        if (($res['action'] ?? null) === 'skipped' || ($res['action'] ?? null) === 'failed') {
                            Log::warning('PullLarkBaseJob skipped or failed record', [
                                'tenant_id' => $baseTable->tenant_id,
                                'table_id' => $baseTable->id,
                                'record_id' => $recordId,
                                'action' => $res['action'] ?? 'unknown',
                                'lead_id' => $res['lead_id'] ?? null,
                                'reason' => $res['reason'] ?? null,
                            ]);
                        }
                        if (! empty($res['needs_leadsy_id_writeback']) && ! empty($res['leadsy_id_field']) && ! empty($res['lead_id'])) {
                            $writebackQueue[] = [
                                'record_id' => $recordId,
                                'fields' => (object) [$res['leadsy_id_field'] => (string) $res['lead_id']],
                            ];
                        }
                    } catch (\Throwable $exception) {
                        Log::error('PullLarkBaseJob failed to sync record', [
                            'tenant_id' => $baseTable->tenant_id,
                            'record_id' => $recordId,
                            'error' => $exception->getMessage(),
                        ]);
                    }
                    $processed++;
                    if ($processed >= $this->limit) {
                        break;
                    }
                }

                // Flush batched leadsy_id feedback updates per page (1 API call instead of up to 200)
                if (! empty($writebackQueue)) {
                    foreach (array_chunk($writebackQueue, 100) as $wbChunk) {
                        try {
                            $service->batchUpdateRecords($baseTable->app_token, $baseTable->table_id, $wbChunk);
                        } catch (\Throwable $wbErr) {
                            Log::warning('PullLarkBaseJob batch leadsy_id writeback failed', [
                                'table_id' => $baseTable->id,
                                'count' => count($wbChunk),
                                'error' => $wbErr->getMessage(),
                            ]);
                        }
                    }
                    $writebackQueue = [];
                }

                // Time-budget guard: hand off remaining pages to a fresh job before Horizon timeout (240s)
                if ($pageToken && $hasMore && $processed < $this->limit && (microtime(true) - $startedAt) >= 165.0) {
                    $baseTable->update(['last_pull_at' => now()]);
                    self::dispatch($baseTable->id, $this->limit, $pageToken, $processed);

                    return;
                }
            } while ($pageToken && $hasMore && $processed < $this->limit);

            $baseTable->update(['last_pull_at' => now()]);
        });
    }
}
