<?php

namespace App\Services\AI;

use App\Models\AuditLog;
use App\Models\Lead;
use App\Models\LeadQuotation;
use App\Models\LeadSalesOrder;
use App\Models\Product;
use App\Models\ProductTier;
use App\Support\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AiSmartImportService
{
    public const SUPPORTED_ENTITIES = [
        'products',
        'leads',
        'quotations',
        'sales_orders',
    ];

    public function __construct(private AiOrchestrationService $ai)
    {
    }

    /**
     * Target schema definitions (field => label + description + synonyms) per entity.
     *
     * @return array<string, array{label: string, required: bool, type: string, synonyms: list<string>}>
     */
    public function getSchema(string $entityType): array
    {
        return match ($entityType) {
            'products' => [
                'name' => ['label' => 'Product Name', 'required' => true, 'type' => 'string', 'synonyms' => ['name', 'product name', 'nama produk', 'produk', 'product', 'solution', 'service name', 'item name', 'title']],
                'category' => ['label' => 'Category', 'required' => false, 'type' => 'string', 'synonyms' => ['category', 'kategori', 'product category', 'group', 'type', 'jenis']],
                'description' => ['label' => 'Description', 'required' => false, 'type' => 'text', 'synonyms' => ['description', 'deskripsi', 'keterangan', 'detail', 'summary', 'overview', 'notes']],
                'website_url' => ['label' => 'Website URL', 'required' => false, 'type' => 'url', 'synonyms' => ['website', 'website url', 'url', 'link', 'landing page', 'product url']],
                'target_industry' => ['label' => 'Target Industry', 'required' => false, 'type' => 'string', 'synonyms' => ['target industry', 'industry', 'industri', 'sektor', 'vertical']],
                'target_company_size' => ['label' => 'Target Company Size', 'required' => false, 'type' => 'string', 'synonyms' => ['company size', 'target company size', 'ukuran perusahaan', 'segment', 'segmen']],
                'target_pain_points' => ['label' => 'Target Pain Points', 'required' => false, 'type' => 'text', 'synonyms' => ['pain points', 'masalah', 'problems', 'challenges']],
                'target_buyer_persona' => ['label' => 'Buyer Persona', 'required' => false, 'type' => 'string', 'synonyms' => ['buyer persona', 'persona', 'target pic', 'decision maker']],
                'supported_regions' => ['label' => 'Supported Regions', 'required' => false, 'type' => 'string', 'synonyms' => ['region', 'regions', 'wilayah', 'area', 'coverage']],
                'budget_range' => ['label' => 'Budget Range', 'required' => false, 'type' => 'string', 'synonyms' => ['budget', 'budget range', 'kisaran harga', 'price range']],
                'competitor_notes' => ['label' => 'Competitor Notes', 'required' => false, 'type' => 'text', 'synonyms' => ['competitor', 'kompetitor', 'pesaing']],
                'status' => ['label' => 'Status', 'required' => false, 'type' => 'enum:active,inactive', 'synonyms' => ['status', 'state', 'aktif', 'active']],
                'tier_name' => ['label' => 'Tier / Package Name', 'required' => false, 'type' => 'string', 'synonyms' => ['tier', 'tier name', 'package', 'paket', 'plan', 'sku', 'variant']],
                'price' => ['label' => 'Price', 'required' => false, 'type' => 'number', 'synonyms' => ['price', 'harga', 'unit price', 'rate', 'amount', 'tarif', 'biaya', 'mrc', 'otc']],
                'pricing_type' => ['label' => 'Pricing Type', 'required' => false, 'type' => 'string', 'synonyms' => ['pricing type', 'tipe harga', 'skema harga', 'model harga']],
                'billing_period' => ['label' => 'Billing Period', 'required' => false, 'type' => 'string', 'synonyms' => ['billing period', 'periode', 'cycle', 'billing cycle', 'siklus']],
            ],
            'leads' => [
                'company_name' => ['label' => 'Company Name', 'required' => true, 'type' => 'string', 'synonyms' => ['company name', 'company', 'nama perusahaan', 'perusahaan', 'pt', 'client', 'customer', 'account name', 'organization', 'lead name']],
                'brand' => ['label' => 'Brand', 'required' => false, 'type' => 'string', 'synonyms' => ['brand', 'merek', 'brand name', 'nama brand']],
                'website' => ['label' => 'Website', 'required' => false, 'type' => 'url', 'synonyms' => ['website', 'web', 'url', 'domain', 'site']],
                'email' => ['label' => 'Company Email', 'required' => false, 'type' => 'email', 'synonyms' => ['email', 'company email', 'email perusahaan', 'e-mail', 'office email']],
                'phone' => ['label' => 'Company Phone', 'required' => false, 'type' => 'phone', 'synonyms' => ['phone', 'telp', 'telepon', 'no telp', 'office phone', 'phone number', 'nomor telepon']],
                'address' => ['label' => 'Address', 'required' => false, 'type' => 'text', 'synonyms' => ['address', 'alamat', 'lokasi', 'location', 'street', 'kota', 'city']],
                'business_category' => ['label' => 'Business Category', 'required' => false, 'type' => 'string', 'synonyms' => ['business category', 'category', 'kategori bisnis', 'industry', 'industri', 'bidang usaha', 'sektor']],
                'company_size_estimate' => ['label' => 'Company Size', 'required' => false, 'type' => 'string', 'synonyms' => ['company size', 'employees', 'jumlah karyawan', 'size', 'skala']],
                'lead_score' => ['label' => 'Lead Score', 'required' => false, 'type' => 'integer', 'synonyms' => ['score', 'lead score', 'skor', 'nilai']],
                'qualification_status' => ['label' => 'Qualification Status', 'required' => false, 'type' => 'enum:pending,eligible,potential,not_eligible', 'synonyms' => ['status', 'qualification', 'qualification status', 'kualifikasi', 'stage', 'lead status']],
                'estimated_closing_amount' => ['label' => 'Estimated Deal Value', 'required' => false, 'type' => 'number', 'synonyms' => ['deal value', 'estimated value', 'nilai', 'amount', 'budget', 'estimasi', 'revenue', 'pipeline value']],
                'needs' => ['label' => 'Needs / Notes', 'required' => false, 'type' => 'text', 'synonyms' => ['needs', 'kebutuhan', 'notes', 'catatan', 'requirement', 'remarks', 'description']],
                'timeline' => ['label' => 'Timeline', 'required' => false, 'type' => 'string', 'synonyms' => ['timeline', 'target date', 'jadwal', 'waktu']],
                'competitor' => ['label' => 'Competitor', 'required' => false, 'type' => 'string', 'synonyms' => ['competitor', 'kompetitor', 'existing vendor']],
                'contact_name' => ['label' => 'PIC / Contact Name', 'required' => false, 'type' => 'string', 'synonyms' => ['contact name', 'pic', 'nama pic', 'contact person', 'person', 'cp', 'full name', 'nama kontak']],
                'contact_phone' => ['label' => 'PIC Phone / WA', 'required' => false, 'type' => 'phone', 'synonyms' => ['contact phone', 'pic phone', 'no hp', 'hp', 'whatsapp', 'wa', 'mobile', 'handphone']],
                'contact_email' => ['label' => 'PIC Email', 'required' => false, 'type' => 'email', 'synonyms' => ['contact email', 'pic email', 'personal email']],
                'contact_title' => ['label' => 'PIC Title / Role', 'required' => false, 'type' => 'string', 'synonyms' => ['title', 'jabatan', 'role', 'position', 'job title', 'pic title']],
            ],
            'quotations' => [
                'quotation_number' => ['label' => 'Quotation / Opp No.', 'required' => false, 'type' => 'string', 'synonyms' => ['quotation number', 'quote no', 'no penawaran', 'opp id', 'opportunity id', 'deal id', 'reference', 'nomor']],
                'customer_name' => ['label' => 'Customer / Company', 'required' => true, 'type' => 'string', 'synonyms' => ['customer', 'customer name', 'company', 'company name', 'nama pelanggan', 'perusahaan', 'client', 'account']],
                'quotation_status' => ['label' => 'Status', 'required' => false, 'type' => 'enum:draft,sent,accepted,rejected,expired', 'synonyms' => ['status', 'stage', 'opp stage', 'quote status']],
                'quotation_date' => ['label' => 'Quotation Date', 'required' => false, 'type' => 'date', 'synonyms' => ['date', 'quotation date', 'created date', 'tanggal']],
                'valid_until' => ['label' => 'Valid Until', 'required' => false, 'type' => 'date', 'synonyms' => ['valid until', 'expiry', 'expired date', 'berlaku sampai']],
                'expected_close_date' => ['label' => 'Expected Close Date', 'required' => false, 'type' => 'date', 'synonyms' => ['close date', 'expected close', 'target closing', 'est close']],
                'probability' => ['label' => 'Probability (%)', 'required' => false, 'type' => 'integer', 'synonyms' => ['probability', 'prob', 'win rate', 'peluang']],
                'currency' => ['label' => 'Currency', 'required' => false, 'type' => 'string', 'synonyms' => ['currency', 'mata uang', 'curr']],
                'subtotal_amount' => ['label' => 'Subtotal', 'required' => false, 'type' => 'number', 'synonyms' => ['subtotal', 'sub total', 'dpp']],
                'discount_amount' => ['label' => 'Discount', 'required' => false, 'type' => 'number', 'synonyms' => ['discount', 'diskon', 'potongan']],
                'tax_amount' => ['label' => 'Tax (PPN)', 'required' => false, 'type' => 'number', 'synonyms' => ['tax', 'ppn', 'vat', 'pajak']],
                'total_amount' => ['label' => 'Total Amount', 'required' => false, 'type' => 'number', 'synonyms' => ['total', 'total amount', 'grand total', 'amount', 'nilai', 'deal value', 'nominal']],
                'payment_terms' => ['label' => 'Payment Terms', 'required' => false, 'type' => 'string', 'synonyms' => ['payment terms', 'terms', 'termin', 'top']],
                'notes' => ['label' => 'Notes / Scope', 'required' => false, 'type' => 'text', 'synonyms' => ['notes', 'catatan', 'scope', 'description', 'keterangan']],
            ],
            'sales_orders' => [
                'sales_order_number' => ['label' => 'Sales Order No.', 'required' => false, 'type' => 'string', 'synonyms' => ['sales order number', 'so number', 'so no', 'no so', 'order number', 'order id', 'nomor so']],
                'customer_name' => ['label' => 'Customer / Company', 'required' => true, 'type' => 'string', 'synonyms' => ['customer', 'customer name', 'company', 'company name', 'nama pelanggan', 'perusahaan', 'client', 'account']],
                'order_status' => ['label' => 'Order Status', 'required' => false, 'type' => 'enum:draft,confirmed,in_progress,fulfilled,closed,cancelled', 'synonyms' => ['status', 'order status', 'so status']],
                'order_date' => ['label' => 'Order Date', 'required' => false, 'type' => 'date', 'synonyms' => ['order date', 'date', 'tanggal', 'tgl order', 'so date']],
                'contract_start_date' => ['label' => 'Contract Start', 'required' => false, 'type' => 'date', 'synonyms' => ['start date', 'contract start', 'mulai kontrak']],
                'contract_end_date' => ['label' => 'Contract End', 'required' => false, 'type' => 'date', 'synonyms' => ['end date', 'contract end', 'akhir kontrak']],
                'currency' => ['label' => 'Currency', 'required' => false, 'type' => 'string', 'synonyms' => ['currency', 'mata uang', 'curr']],
                'subtotal_amount' => ['label' => 'Subtotal', 'required' => false, 'type' => 'number', 'synonyms' => ['subtotal', 'sub total', 'dpp']],
                'discount_amount' => ['label' => 'Discount', 'required' => false, 'type' => 'number', 'synonyms' => ['discount', 'diskon']],
                'tax_amount' => ['label' => 'Tax (PPN)', 'required' => false, 'type' => 'number', 'synonyms' => ['tax', 'ppn', 'vat', 'pajak']],
                'total_amount' => ['label' => 'Total Amount', 'required' => false, 'type' => 'number', 'synonyms' => ['total', 'total amount', 'grand total', 'amount', 'nilai', 'nominal']],
                'recurring_amount' => ['label' => 'Recurring (MRC)', 'required' => false, 'type' => 'number', 'synonyms' => ['recurring', 'mrc', 'monthly fee', 'langganan']],
                'customer_po_number' => ['label' => 'Customer PO No.', 'required' => false, 'type' => 'string', 'synonyms' => ['po', 'po number', 'customer po', 'no po']],
                'spk_number' => ['label' => 'SPK Number', 'required' => false, 'type' => 'string', 'synonyms' => ['spk', 'spk number', 'no spk', 'contract number']],
                'payment_terms' => ['label' => 'Payment Terms', 'required' => false, 'type' => 'string', 'synonyms' => ['payment terms', 'terms', 'termin', 'top']],
                'industry' => ['label' => 'Industry', 'required' => false, 'type' => 'string', 'synonyms' => ['industry', 'industri', 'sektor']],
                'notes' => ['label' => 'Notes', 'required' => false, 'type' => 'text', 'synonyms' => ['notes', 'catatan', 'keterangan', 'remarks']],
            ],
            default => throw new \InvalidArgumentException("Unsupported entity type: {$entityType}"),
        };
    }

    /**
     * Analyze uploaded Excel/CSV headers & sample rows using Leadsy's configured AI Engine
     * (with deterministic synonym fallback) and produce an upsert preview.
     */
    public function analyzeAndPreview(
        string $entityType,
        array $headers,
        array $rows,
        int $tenantId,
        ?int $userId = null
    ): array {
        $schema = $this->getSchema($entityType);
        $cleanHeaders = array_values(array_filter(array_map(fn ($h) => trim((string) $h), $headers), fn ($h) => $h !== ''));
        $sampleRows = array_slice($rows, 0, 5);

        [$mapping, $aiUsed, $aiModel] = $this->resolveMappingWithAi($entityType, $schema, $cleanHeaders, $sampleRows, $tenantId, $userId);

        // Fill any obvious unmapped fields via deterministic synonym fallback
        $heuristicMapping = $this->heuristicMap($schema, $cleanHeaders);
        $usedHeaders = array_values(array_filter($mapping));
        foreach ($heuristicMapping as $targetField => $sourceHeader) {
            if (empty($mapping[$targetField]) && ! in_array($sourceHeader, $usedHeaders, true)) {
                $mapping[$targetField] = $sourceHeader;
                $usedHeaders[] = $sourceHeader;
            }
        }

        $preview = $this->buildPreview($entityType, $schema, $rows, $mapping, $tenantId);

        return [
            'entity_type' => $entityType,
            'schema' => collect($schema)->map(fn ($meta, $key) => [
                'key' => $key,
                'label' => $meta['label'],
                'required' => $meta['required'],
                'type' => $meta['type'],
            ])->values()->all(),
            'headers' => $cleanHeaders,
            'mapping' => $mapping,
            'ai_used' => $aiUsed,
            'ai_model' => $aiModel,
            'summary' => $preview['summary'],
            'preview_rows' => $preview['preview_rows'],
        ];
    }

    /**
     * Commit mapped rows into PostgreSQL/SQLite strictly inside the tenant scope.
     */
    public function commitImport(
        string $entityType,
        array $rows,
        array $mapping,
        int $tenantId,
        ?int $userId = null
    ): array {
        $schema = $this->getSchema($entityType);

        return TenantContext::withTenant($tenantId, function () use ($entityType, $schema, $rows, $mapping, $tenantId, $userId) {
            $created = 0;
            $updated = 0;
            $skipped = 0;
            $errors = [];

            DB::transaction(function () use ($entityType, $schema, $rows, $mapping, $tenantId, $userId, &$created, &$updated, &$skipped, &$errors) {
                foreach ($rows as $index => $rawRow) {
                    if (! is_array($rawRow)) {
                        $skipped++;
                        continue;
                    }

                    $normalized = $this->extractNormalizedRow($entityType, $schema, $rawRow, $mapping);
                    $validationError = $this->validateNormalizedRow($entityType, $schema, $normalized);
                    if ($validationError !== null) {
                        $skipped++;
                        if (count($errors) < 10) {
                            $errors[] = ['row' => $index + 1, 'message' => $validationError];
                        }
                        continue;
                    }

                    try {
                        $outcome = match ($entityType) {
                            'products' => $this->upsertProduct($normalized, $tenantId, $userId),
                            'leads' => $this->upsertLead($normalized, $tenantId, $userId),
                            'quotations' => $this->upsertQuotation($normalized, $tenantId, $userId),
                            'sales_orders' => $this->upsertSalesOrder($normalized, $tenantId, $userId),
                        };

                        if ($outcome === 'created') {
                            $created++;
                        } elseif ($outcome === 'updated') {
                            $updated++;
                        } else {
                            $skipped++;
                        }
                    } catch (\Throwable $e) {
                        $skipped++;
                        if (count($errors) < 10) {
                            $errors[] = ['row' => $index + 1, 'message' => $e->getMessage()];
                        }
                    }
                }
            });

            AuditLog::create([
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'action' => "ai_smart_import.{$entityType}",
                'module' => $entityType,
                'status' => 'success',
                'after_value' => [
                    'total_rows' => count($rows),
                    'created' => $created,
                    'updated' => $updated,
                    'skipped' => $skipped,
                ],
            ]);

            return [
                'entity_type' => $entityType,
                'total_rows' => count($rows),
                'created_count' => $created,
                'updated_count' => $updated,
                'skipped_count' => $skipped,
                'errors' => $errors,
            ];
        });
    }

    /**
     * @return array{0: array<string, string>, 1: bool, 2: ?string}
     */
    private function resolveMappingWithAi(
        string $entityType,
        array $schema,
        array $headers,
        array $sampleRows,
        int $tenantId,
        ?int $userId
    ): array {
        if (empty($headers)) {
            return [[], false, null];
        }

        $targetFields = collect($schema)
            ->map(fn ($meta, $key) => "- {$key} ({$meta['label']}, type: {$meta['type']}" . ($meta['required'] ? ', REQUIRED' : '') . ')')
            ->implode("\n");

        $prompt = [
            'system' => 'You are a precise CRM/ERP data migration AI assistant. Map uploaded spreadsheet column headers to the target database schema. Return ONLY valid JSON with key "mapping" mapping target_field -> exact_source_header (or null if unmapped). Never invent column names.',
            'user' => json_encode([
                'entity_type' => $entityType,
                'target_fields' => $targetFields,
                'source_headers' => $headers,
                'sample_rows' => $sampleRows,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];

        try {
            $res = $this->ai->call('ai_smart_import', $prompt, [
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'entity_type' => $entityType,
            ]);

            if (! ($res['success'] ?? false) || empty($res['content'])) {
                return [[], false, null];
            }

            $content = trim((string) $res['content']);
            if (preg_match('/```(?:json)?\s*([\s\S]*?)```/i', $content, $m)) {
                $content = trim($m[1]);
            }

            $decoded = json_decode($content, true);
            $rawMap = is_array($decoded['mapping'] ?? null) ? $decoded['mapping'] : (is_array($decoded) ? $decoded : []);

            $validHeaders = array_flip($headers);
            $cleanMap = [];
            foreach ($schema as $targetKey => $_meta) {
                $candidate = $rawMap[$targetKey] ?? null;
                if (is_string($candidate) && isset($validHeaders[$candidate])) {
                    $cleanMap[$targetKey] = $candidate;
                }
            }

            return [$cleanMap, true, $res['model'] ?? null];
        } catch (\Throwable) {
            return [[], false, null];
        }
    }

    private function heuristicMap(array $schema, array $headers): array
    {
        $mapping = [];
        $used = [];
        $norm = fn (string $s): string => preg_replace('/[^a-z0-9]/', '', mb_strtolower($s)) ?? '';

        $normalizedHeaders = [];
        foreach ($headers as $h) {
            $normalizedHeaders[$h] = $norm($h);
        }

        // Pass 1: exact normalized match against field key or synonym
        foreach ($schema as $field => $meta) {
            $candidates = array_merge([$field, $meta['label']], $meta['synonyms']);
            $normalizedCandidates = array_map($norm, $candidates);

            foreach ($normalizedHeaders as $orig => $normH) {
                if (isset($used[$orig]) || $normH === '') {
                    continue;
                }
                if (in_array($normH, $normalizedCandidates, true)) {
                    $mapping[$field] = $orig;
                    $used[$orig] = true;
                    break;
                }
            }
        }

        // Pass 2: substring match for unmapped fields
        foreach ($schema as $field => $meta) {
            if (isset($mapping[$field])) {
                continue;
            }
            $candidates = array_map($norm, array_merge([$field, $meta['label']], $meta['synonyms']));
            foreach ($normalizedHeaders as $orig => $normH) {
                if (isset($used[$orig]) || mb_strlen($normH) < 3) {
                    continue;
                }
                foreach ($candidates as $cand) {
                    if (mb_strlen($cand) >= 4 && (str_contains($normH, $cand) || str_contains($cand, $normH))) {
                        $mapping[$field] = $orig;
                        $used[$orig] = true;
                        break 2;
                    }
                }
            }
        }

        return $mapping;
    }

    private function buildPreview(string $entityType, array $schema, array $rows, array $mapping, int $tenantId): array
    {
        return TenantContext::withTenant($tenantId, function () use ($entityType, $schema, $rows, $mapping, $tenantId) {
            $existingLookup = $this->loadExistingLookup($entityType, $tenantId);
            $createCount = 0;
            $updateCount = 0;
            $invalidCount = 0;
            $previewRows = [];

            foreach ($rows as $idx => $rawRow) {
                if (! is_array($rawRow)) {
                    $invalidCount++;
                    continue;
                }

                $normalized = $this->extractNormalizedRow($entityType, $schema, $rawRow, $mapping);
                $error = $this->validateNormalizedRow($entityType, $schema, $normalized);

                if ($error !== null) {
                    $invalidCount++;
                    $op = 'invalid';
                } elseif ($this->matchesExisting($entityType, $normalized, $existingLookup)) {
                    $updateCount++;
                    $op = 'update';
                } else {
                    $createCount++;
                    $op = 'create';
                }

                if (count($previewRows) < 50) {
                    $previewRows[] = [
                        'row' => $idx + 1,
                        'operation' => $op,
                        'error' => $error,
                        'data' => $normalized,
                    ];
                }
            }

            return [
                'summary' => [
                    'total_rows' => count($rows),
                    'create_count' => $createCount,
                    'update_count' => $updateCount,
                    'invalid_count' => $invalidCount,
                ],
                'preview_rows' => $previewRows,
            ];
        });
    }

    private function loadExistingLookup(string $entityType, int $tenantId): array
    {
        return match ($entityType) {
            'products' => Product::where('tenant_id', $tenantId)->pluck('name')
                ->map(fn ($v) => mb_strtolower(trim((string) $v)))->flip()->all(),
            'leads' => Lead::where('tenant_id', $tenantId)->pluck('company_name')
                ->map(fn ($v) => mb_strtolower(trim((string) $v)))->flip()->all(),
            'quotations' => LeadQuotation::whereHas('lead', fn ($q) => $q->where('tenant_id', $tenantId))
                ->pluck('quotation_number')
                ->map(fn ($v) => mb_strtolower(trim((string) $v)))->flip()->all(),
            'sales_orders' => LeadSalesOrder::whereHas('lead', fn ($q) => $q->where('tenant_id', $tenantId))
                ->pluck('sales_order_number')
                ->map(fn ($v) => mb_strtolower(trim((string) $v)))->flip()->all(),
            default => [],
        };
    }

    private function matchesExisting(string $entityType, array $normalized, array $lookup): bool
    {
        $key = match ($entityType) {
            'products' => $normalized['name'] ?? null,
            'leads' => $normalized['company_name'] ?? null,
            'quotations' => $normalized['quotation_number'] ?? null,
            'sales_orders' => $normalized['sales_order_number'] ?? null,
            default => null,
        };

        if (! is_string($key) || trim($key) === '') {
            return false;
        }

        return isset($lookup[mb_strtolower(trim($key))]);
    }

    private function extractNormalizedRow(string $entityType, array $schema, array $rawRow, array $mapping): array
    {
        $out = [];
        foreach ($schema as $field => $meta) {
            $sourceHeader = $mapping[$field] ?? null;
            if (! $sourceHeader || ! array_key_exists($sourceHeader, $rawRow)) {
                continue;
            }
            $val = $rawRow[$sourceHeader];
            if ($val === null || (is_string($val) && trim($val) === '')) {
                continue;
            }

            $out[$field] = $this->castValue($field, $meta['type'], $val);
        }

        return array_filter($out, fn ($v) => $v !== null && $v !== '');
    }

    private function castValue(string $field, string $type, mixed $val): mixed
    {
        $str = is_scalar($val) ? trim((string) $val) : '';
        if ($str === '') {
            return null;
        }

        if ($type === 'number') {
            return $this->parseNumber($str);
        }

        if ($type === 'integer') {
            $num = $this->parseNumber($str);

            return $num !== null ? (int) round($num) : null;
        }

        if ($type === 'date') {
            try {
                if (is_numeric($str) && (float) $str > 25000 && (float) $str < 90000) {
                    // Excel serial date
                    return Carbon::create(1899, 12, 30)->addDays((int) $str)->toDateString();
                }

                return Carbon::parse($str)->toDateString();
            } catch (\Throwable) {
                return null;
            }
        }

        if ($type === 'url') {
            if (in_array(mb_strtolower($str), ['-', 'n/a', 'na', 'none'], true)) {
                return null;
            }
            if (! preg_match('#^https?://#i', $str) && str_contains($str, '.')) {
                $str = 'https://' . $str;
            }

            return filter_var($str, FILTER_VALIDATE_URL) ? mb_substr($str, 0, 2048) : null;
        }

        if ($type === 'phone') {
            return mb_substr($str, 0, 30);
        }

        if ($type === 'email') {
            $lower = mb_strtolower($str);

            return filter_var($lower, FILTER_VALIDATE_EMAIL) ? $lower : null;
        }

        if (str_starts_with($type, 'enum:')) {
            $allowed = explode(',', substr($type, 5));
            $key = preg_replace('/[\s\-]+/', '_', mb_strtolower($str)) ?? '';
            if (in_array($key, $allowed, true)) {
                return $key;
            }
            // Common synonyms
            if ($field === 'status') {
                return in_array($key, ['1', 'true', 'yes', 'aktif', 'enabled', 'published'], true) ? 'active' : 'inactive';
            }
            if ($field === 'qualification_status') {
                return match ($key) {
                    'qualified', 'approved', 'yes' => 'eligible',
                    'warm', 'hot', 'follow_up', 'review' => 'potential',
                    'rejected', 'disqualified', 'no' => 'not_eligible',
                    default => 'pending',
                };
            }

            return $allowed[0] ?? null;
        }

        return $type === 'text' ? $str : mb_substr($str, 0, 255);
    }

    private function parseNumber(string $raw): ?float
    {
        $clean = preg_replace('/[^0-9,.\-]/', '', $raw);
        if ($clean === null || $clean === '' || $clean === '-') {
            return null;
        }
        // Handle Indonesian formatting like 1.500.000 or 1.500.000,50
        if (preg_match('/^\d{1,3}(\.\d{3})+(,\d+)?$/', $clean)) {
            $clean = str_replace('.', '', $clean);
            $clean = str_replace(',', '.', $clean);
        } else {
            $clean = str_replace(',', '', $clean);
        }

        return is_numeric($clean) ? (float) $clean : null;
    }

    private function validateNormalizedRow(string $entityType, array $schema, array $normalized): ?string
    {
        foreach ($schema as $field => $meta) {
            if ($meta['required'] && empty($normalized[$field])) {
                return "Kolom wajib '{$meta['label']}' kosong.";
            }
        }

        return null;
    }

    private function upsertProduct(array $data, int $tenantId, ?int $userId): string
    {
        $name = trim((string) $data['name']);
        $tierData = [];
        foreach (['tier_name', 'price', 'pricing_type', 'billing_period'] as $tk) {
            if (array_key_exists($tk, $data)) {
                $tierData[$tk] = $data[$tk];
                unset($data[$tk]);
            }
        }

        $product = Product::where('tenant_id', $tenantId)
            ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($name)])
            ->first();

        $action = $product ? 'updated' : 'created';

        if ($product) {
            $product->update($data);
        } else {
            $product = Product::create(array_merge($data, [
                'tenant_id' => $tenantId,
                'status' => $data['status'] ?? 'active',
                'created_by' => $userId,
            ]));
        }

        if (isset($tierData['price']) || isset($tierData['tier_name'])) {
            $tierName = trim((string) ($tierData['tier_name'] ?? 'Standard'));
            $tier = ProductTier::where('product_id', $product->id)
                ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($tierName)])
                ->first();

            $tierPayload = [
                'name' => $tierName,
                'price' => $tierData['price'] ?? ($tier?->price ?? 0),
                'pricing_type' => $this->normalizePricingType($tierData['pricing_type'] ?? ($tier?->pricing_type ?? 'flat_rate')),
                'billing_period' => $this->normalizeBillingPeriod($tierData['billing_period'] ?? ($tier?->billing_period ?? 'monthly')),
                'subscription_duration_value' => $tier?->subscription_duration_value ?? 1,
                'subscription_duration_unit' => $tier?->subscription_duration_unit ?? 'month',
                'status' => 'active',
            ];

            if ($tier) {
                $tier->update($tierPayload);
            } else {
                $product->tiers()->create($tierPayload);
            }
        }

        return $action;
    }

    private function upsertLead(array $data, int $tenantId, ?int $userId): string
    {
        $contactData = [];
        foreach (['contact_name', 'contact_phone', 'contact_email', 'contact_title'] as $ck) {
            if (array_key_exists($ck, $data)) {
                $contactData[$ck] = $data[$ck];
                unset($data[$ck]);
            }
        }

        $companyName = trim((string) $data['company_name']);
        $lead = Lead::where('tenant_id', $tenantId)
            ->whereRaw('LOWER(TRIM(company_name)) = ?', [mb_strtolower($companyName)])
            ->first();

        $action = $lead ? 'updated' : 'created';

        if ($lead) {
            Lead::withoutEvents(fn () => $lead->update($data));
        } else {
            $lead = Lead::withoutEvents(fn () => Lead::create(array_merge($data, [
                'tenant_id' => $tenantId,
                'qualification_status' => $data['qualification_status'] ?? 'pending',
                'duplicate_status' => 'new',
                'ai_mode' => 'manual',
                'created_by' => $userId,
                'owner_id' => $userId,
            ])));
        }

        if (! empty($contactData['contact_name']) || ! empty($contactData['contact_phone']) || ! empty($contactData['contact_email'])) {
            $cName = $contactData['contact_name'] ?? 'Primary Contact';
            $lead->contacts()->updateOrCreate(
                ['name' => $cName],
                array_filter([
                    'name' => $cName,
                    'phone' => $contactData['contact_phone'] ?? null,
                    'email' => $contactData['contact_email'] ?? null,
                    'title' => $contactData['contact_title'] ?? null,
                ], fn ($v) => $v !== null && $v !== '')
            );
        }

        return $action;
    }

    private function upsertQuotation(array $data, int $tenantId, ?int $userId): string
    {
        $customerName = trim((string) $data['customer_name']);
        $lead = $this->findOrCreateLeadForCustomer($customerName, $tenantId, $userId);

        $number = trim((string) ($data['quotation_number'] ?? ''));
        $existing = $number !== ''
            ? LeadQuotation::whereHas('lead', fn ($q) => $q->where('tenant_id', $tenantId))
                ->where('quotation_number', $number)
                ->first()
            : null;

        if (! $existing && $number === '') {
            $number = 'QT-' . now()->format('Ym') . '-' . strtoupper(Str::random(5));
        }

        $total = $data['total_amount'] ?? ($data['subtotal_amount'] ?? 0);
        $subtotal = $data['subtotal_amount'] ?? $total;

        $payload = array_merge($data, [
            'lead_id' => $lead->id,
            'quotation_number' => $number,
            'customer_name' => $customerName,
            'quotation_status' => $data['quotation_status'] ?? 'draft',
            'quotation_date' => $data['quotation_date'] ?? now()->toDateString(),
            'currency' => strtoupper((string) ($data['currency'] ?? 'IDR')),
            'subtotal_amount' => $subtotal,
            'total_amount' => $total,
        ]);

        if ($existing) {
            $existing->update($payload);

            return 'updated';
        }

        $payload['created_by'] = $userId;
        LeadQuotation::create($payload);

        return 'created';
    }

    private function upsertSalesOrder(array $data, int $tenantId, ?int $userId): string
    {
        $customerName = trim((string) $data['customer_name']);
        $lead = $this->findOrCreateLeadForCustomer($customerName, $tenantId, $userId);

        $number = trim((string) ($data['sales_order_number'] ?? ''));
        $existing = $number !== ''
            ? LeadSalesOrder::whereHas('lead', fn ($q) => $q->where('tenant_id', $tenantId))
                ->where('sales_order_number', $number)
                ->first()
            : null;

        if (! $existing && $number === '') {
            $number = 'SO-' . now()->format('Ym') . '-' . strtoupper(Str::random(5));
        }

        $total = $data['total_amount'] ?? ($data['subtotal_amount'] ?? 0);
        $subtotal = $data['subtotal_amount'] ?? $total;

        $payload = array_merge($data, [
            'lead_id' => $lead->id,
            'sales_order_number' => $number,
            'customer_name' => $customerName,
            'order_status' => $data['order_status'] ?? 'draft',
            'order_date' => $data['order_date'] ?? now()->toDateString(),
            'currency' => strtoupper((string) ($data['currency'] ?? 'IDR')),
            'subtotal_amount' => $subtotal,
            'total_amount' => $total,
        ]);

        if ($existing) {
            $existing->update($payload);

            return 'updated';
        }

        $payload['created_by'] = $userId;
        LeadSalesOrder::create($payload);

        return 'created';
    }

    private function findOrCreateLeadForCustomer(string $customerName, int $tenantId, ?int $userId): Lead
    {
        $lead = Lead::where('tenant_id', $tenantId)
            ->whereRaw('LOWER(TRIM(company_name)) = ?', [mb_strtolower($customerName)])
            ->first();

        if ($lead) {
            return $lead;
        }

        return Lead::withoutEvents(fn () => Lead::create([
            'tenant_id' => $tenantId,
            'company_name' => $customerName,
            'qualification_status' => 'eligible',
            'duplicate_status' => 'new',
            'ai_mode' => 'manual',
            'created_by' => $userId,
            'owner_id' => $userId,
        ]));
    }

    private function normalizePricingType(string $raw): string
    {
        $key = preg_replace('/[\s\-]+/', '_', mb_strtolower(trim($raw))) ?? '';
        $allowed = ['flat_rate', 'per_user', 'usage_based', 'custom_quote', 'per_license', 'per_package', 'per_mandays', 'custom', 'flat_monthly', 'per_user_monthly', 'tiered_volume', 'one_time_license'];

        return in_array($key, $allowed, true) ? $key : 'flat_rate';
    }

    private function normalizeBillingPeriod(string $raw): string
    {
        $key = preg_replace('/[\s\-]+/', '_', mb_strtolower(trim($raw))) ?? '';
        $allowed = ['monthly', 'yearly', 'quarterly', 'one_time', 'custom', 'annual', 'annually', 'one_off', 'lifetime'];

        return in_array($key, $allowed, true) ? $key : 'monthly';
    }
}
