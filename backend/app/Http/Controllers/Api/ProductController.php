<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Industry;
use App\Models\Product;
use App\Models\ProductQuestion;
use App\Jobs\GenerateProductMetadataJob;
use App\Services\AuditService;
use App\Services\ProductMetadataGenerationService;
use App\Services\ProductQuestionGenerationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ProductController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Product::with('tiers')->orderBy('name');

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('category')) {
            $query->where('category', $request->input('category'));
        }

        $products = $query->get();

        $categories = Product::whereNotNull('category')
            ->where('category', '!=', '')
            ->distinct()
            ->orderBy('category')
            ->pluck('category')
            ->values();

        return response()->json([
            'data' => $products,
            'categories' => $categories,
        ]);
    }

    public function show(Product $product): JsonResponse
    {
        return response()->json(['data' => $product->load('tiers')]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'website_url' => 'nullable|url|max:2048',
            'category' => 'nullable|string|max:255',
            'description' => 'nullable|string',
            'target_industry' => 'nullable|string|max:255',
            'target_company_size' => 'nullable|string|max:255',
            'target_pain_points' => 'nullable|string',
            'target_buyer_persona' => 'nullable|string',
            'ideal_company_profile' => 'nullable|string',
            'ai_reference_material' => 'nullable|string',
            'supported_regions' => 'nullable|string|max:500',
            'budget_range' => 'nullable|string|max:255',
            'use_cases' => 'nullable|array',
            'competitor_notes' => 'nullable|string',
            'keywords' => 'nullable|array',
            'status' => 'nullable|in:active,inactive',
            'tiers' => 'nullable|array',
            'tiers.*.name' => 'required|string|max:255',
            'tiers.*.price' => 'required|numeric|min:0',
            'tiers.*.pricing_type' => 'required|string|in:flat_rate,per_user,usage_based,custom_quote,per_license,per_package,per_mandays,custom,flat_monthly,per_user_monthly,tiered_volume,one_time_license',
            'tiers.*.billing_period' => 'required|string|in:monthly,yearly,quarterly,one_time,custom,annual,annually,one_off,lifetime',
            'tiers.*.subscription_duration_value' => 'required|integer|min:1',
            'tiers.*.subscription_duration_unit' => 'required|string|in:day,month,year,lifetime',
            'tiers.*.features' => 'nullable|array',
            'tiers.*.features.*' => 'required|string|max:500',
            'tiers.*.differentiator' => 'nullable|string',
            'tiers.*.status' => 'nullable|in:active,inactive',
        ]);

        $productData = collect($data)->except('tiers')->toArray();
        $productData['created_by'] = $request->user()?->id;
        $productData['tenant_id'] = $request->user()?->tenant_id;

        $product = Product::create($productData);

        $tiersData = $data['tiers'] ?? [];
        foreach ($tiersData as $tierData) {
            $tierData = $this->normalizeTierPayload($tierData);
            $product->tiers()->create($tierData);
        }

        AuditService::logCreated('products', $product);

        return response()->json(['data' => $product->load('tiers')], 201);
    }

    public function update(Request $request, Product $product): JsonResponse
    {
        $original = $product->toArray();

        $data = $request->validate([
            'name' => 'required|string|max:255',
            'website_url' => 'nullable|url|max:2048',
            'category' => 'nullable|string|max:255',
            'description' => 'nullable|string',
            'target_industry' => 'nullable|string|max:255',
            'target_pain_points' => 'nullable|string',
            'target_buyer_persona' => 'nullable|string',
            'ideal_company_profile' => 'nullable|string',
            'ai_reference_material' => 'nullable|string',
            'supported_regions' => 'nullable|string|max:1000',
            'budget_range' => 'nullable|string|max:255',
            'target_company_size' => 'nullable|string|max:255',
            'use_cases' => 'nullable|array',
            'competitor_notes' => 'nullable|string',
            'keywords' => 'nullable|array',
            'status' => 'nullable|in:active,inactive',
            'default_terms_conditions' => 'nullable|string',
            'quotation_terms_conditions' => 'nullable|string',
            'sales_order_terms_conditions' => 'nullable|string',
            'tiers' => 'nullable|array',
            'tiers.*.id' => 'nullable|integer',
            'tiers.*.name' => 'required|string|max:255',
            'tiers.*.price' => 'required|numeric|min:0',
            'tiers.*.pricing_type' => 'required|string|in:flat_rate,per_user,usage_based,custom_quote,per_license,per_package,per_mandays,custom,flat_monthly,per_user_monthly,tiered_volume,one_time_license',
            'tiers.*.billing_period' => 'required|string|in:monthly,yearly,quarterly,one_time,custom,annual,annually,one_off,lifetime',
            'tiers.*.subscription_duration_value' => 'required|integer|min:1',
            'tiers.*.subscription_duration_unit' => 'required|string|in:day,month,year,lifetime',
            'tiers.*.features' => 'nullable|array',
            'tiers.*.features.*' => 'required|string|max:500',
            'tiers.*.differentiator' => 'nullable|string',
            'tiers.*.status' => 'nullable|in:active,inactive',
        ]);

        $productData = collect($data)->except('tiers')->toArray();
        $product->update($productData);

        $tiersData = $data['tiers'] ?? [];
        $keepIds = [];
        foreach ($tiersData as $tierData) {
            $tierData = $this->normalizeTierPayload($tierData);
            if (isset($tierData['id'])) {
                $tier = $product->tiers()->findOrFail($tierData['id']);
                $tier->update($tierData);
                $keepIds[] = $tier->id;
            } else {
                $newTier = $product->tiers()->create($tierData);
                $keepIds[] = $newTier->id;
            }
        }
        $product->tiers()->whereNotIn('id', $keepIds)->delete();

        AuditService::logUpdated('products', $product, $original);

        return response()->json(['data' => $product->load('tiers')]);
    }

    public function destroy(Product $product): JsonResponse
    {
        AuditService::logDeleted('products', $product);
        $product->delete();

        return response()->json(null, 204);
    }

    /**
     * POST /api/products/ai-generate
     *
     * Three source modes (mutually exclusive, in priority order):
     *   1. pdf_file   — multipart file upload, AI analyses extracted PDF text
     *   2. reference_url — AI fetches and analyses website content
     *   3. product_name  — AI generates metadata from product name alone (original)
     *
     * product_name is always accepted alongside url/pdf as an optional name hint.
     */
    public function aiGenerate(Request $request): JsonResponse
    {
        $request->validate([
            'product_name' => 'nullable|string|max:255',
            'reference_url' => 'nullable|url|max:2048',
            'pdf_file' => 'nullable|file|mimes:pdf|max:10240', // 10 MB
        ]);

        $productName = trim($request->input('product_name', ''));
        $referenceUrl = trim($request->input('reference_url', ''));
        $pdfFile = $request->file('pdf_file');

        // At least one source must be provided
        if (! $pdfFile && ! $referenceUrl && ! $productName) {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => [
                    'code' => 'VALIDATION_FAILED',
                    'message' => 'Provide at least one of: product_name, reference_url, or pdf_file.',
                ],
                'message' => 'Provide at least one of: product_name, reference_url, or pdf_file.',
            ], 422);
        }

        $availableCategories = $this->loadAvailableCategories();

        /** @var ProductMetadataGenerationService $service */
        $service = app(ProductMetadataGenerationService::class);

        // Determine source and call appropriate method
        if ($pdfFile) {
            $result = $service->generateFromPdf($pdfFile->getRealPath(), $productName, $availableCategories);
            $auditSource = 'pdf';
        } elseif ($referenceUrl) {
            $result = $service->generateFromUrl($referenceUrl, $productName, $availableCategories);
            $auditSource = 'url';
        } else {
            $result = $service->generate($productName, $availableCategories);
            $auditSource = 'name';
        }

        if (! $result['success']) {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => [
                    'code' => 'AI_GENERATION_FAILED',
                    'message' => $result['error'] ?? 'AI generation failed. Please try again.',
                ],
                'message' => $result['error'] ?? 'AI generation failed. Please try again.',
            ], 422);
        }

        AuditService::log(
            'ai_product_metadata_generated',
            'products',
            null,
            null,
            [
                'product_name' => $productName ?: null,
                'source' => $auditSource,
                'reference_url' => $referenceUrl ?: null,
                'ai_model' => $result['ai_model'],
                'user_id' => $request->user()?->id,
            ],
        );

        return response()->json([
            'data' => $result['data'],
            'ai_model' => $result['ai_model'],
            'source' => $auditSource,
        ]);
    }

    /**
     * POST /api/products/ai-generate/dispatch
     *
     * Queues an asynchronous background job to generate product metadata.
     * Prevents reverse proxy and Cloudflare timeouts on heavy scraping/LLM queries.
     */
    public function aiGenerateDispatch(Request $request): JsonResponse
    {
        $request->validate([
            'product_name' => 'nullable|string|max:255',
            'reference_url' => 'nullable|url|max:2048',
            'pdf_file' => 'nullable|file|mimes:pdf|max:10240', // 10 MB
        ]);

        $productName = trim($request->input('product_name', ''));
        $referenceUrl = trim($request->input('reference_url', ''));
        $pdfFile = $request->file('pdf_file');

        if (! $pdfFile && ! $referenceUrl && ! $productName) {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => [
                    'code' => 'VALIDATION_FAILED',
                    'message' => 'Provide at least one of: product_name, reference_url, or pdf_file.',
                ],
                'message' => 'Provide at least one of: product_name, reference_url, or pdf_file.',
            ], 422);
        }

        $availableCategories = $this->loadAvailableCategories();
        $jobId = (string) Str::uuid();

        $pdfPath = null;
        if ($pdfFile) {
            $pdfBytes = file_get_contents($pdfFile->getRealPath());
            if ($pdfBytes !== false) {
                Cache::put("product_ai_pdf_{$jobId}", base64_encode($pdfBytes), 900);
            }
            $pdfPath = $pdfFile->store('temp_ai_uploads', 'local');
        }

        Cache::put("product_ai_job_{$jobId}", [
            'status' => 'processing',
            'job_id' => $jobId,
            'product_name' => $productName ?: null,
            'source' => $pdfFile ? 'pdf' : ($referenceUrl ? 'url' : 'name'),
            'started_at' => now()->toIso8601String(),
        ], 900);

        GenerateProductMetadataJob::dispatch(
            $jobId,
            $productName,
            $referenceUrl,
            $pdfPath,
            $availableCategories,
            $request->user()?->id
        );

        return response()->json([
            'success' => true,
            'job_id' => $jobId,
            'status' => 'processing',
            'message' => 'Product AI profiling job dispatched to background worker.',
        ]);
    }

    /**
     * GET /api/products/ai-generate/status/{jobId}
     *
     * Retrieves the status and result of a queued product AI profiling job.
     */
    public function aiGenerateStatus(Request $request, string $jobId): JsonResponse
    {
        $cached = Cache::get("product_ai_job_{$jobId}");

        if (! $cached) {
            return response()->json([
                'success' => false,
                'status' => 'not_found',
                'message' => 'Profiling job not found or expired.',
            ], 404);
        }

        return response()->json($cached);
    }

    // ── Question Guide ──────────────────────────────────────────────────────

    /**
     * GET /api/products/{product}/questions
     * Returns the saved question guide for the product (or empty list).
     */
    public function getQuestions(Product $product): JsonResponse
    {
        $guide = $product->questionGuide;

        return response()->json([
            'data' => [
                'questions' => $guide?->questions ?? [],
                'ai_generated' => $guide?->ai_generated ?? false,
                'ai_model' => $guide?->ai_model ?? null,
                'updated_at' => $guide?->updated_at?->toIso8601String(),
            ],
        ]);
    }

    /**
     * POST /api/products/{product}/questions/generate
     * Uses AI to generate a question guide based on the product metadata.
     * Does NOT save — the client previews and edits first.
     */
    public function generateQuestions(Request $request, Product $product): JsonResponse
    {
        /** @var ProductQuestionGenerationService $service */
        $service = app(ProductQuestionGenerationService::class);

        $result = $service->generate($product);

        if (! $result['success']) {
            return response()->json(['error' => $result['error']], 422);
        }

        AuditService::log(
            'ai_product_questions_generated',
            'products',
            $product,
            null,
            ['ai_model' => $result['ai_model'], 'count' => count($result['questions'])],
        );

        return response()->json([
            'data' => $result['questions'],
            'ai_model' => $result['ai_model'],
        ]);
    }

    /**
     * PUT /api/products/{product}/questions
     * Saves the (possibly edited) question guide for the product.
     * Idempotent — creates or replaces the single guide record.
     */
    public function saveQuestions(Request $request, Product $product): JsonResponse
    {
        $validated = $request->validate([
            'questions' => 'required|array',
            'questions.*.id' => 'required|string|max:64',
            'questions.*.text' => 'required|string|max:1000',
            'questions.*.category' => 'required|string|max:100',
            'questions.*.order' => 'required|integer|min:1',
            'ai_generated' => 'boolean',
            'ai_model' => 'nullable|string|max:200',
        ]);

        $guide = ProductQuestion::updateOrCreate(
            ['product_id' => $product->id],
            [
                'questions' => $validated['questions'],
                'ai_generated' => $validated['ai_generated'] ?? false,
                'ai_model' => $validated['ai_model'] ?? null,
                'updated_by' => $request->user()?->id,
            ],
        );

        AuditService::logUpdated('product_questions', $guide, []);

        return response()->json([
            'data' => [
                'questions' => $guide->questions,
                'ai_generated' => $guide->ai_generated,
                'ai_model' => $guide->ai_model,
                'updated_at' => $guide->updated_at?->toIso8601String(),
            ],
        ]);
    }

    /**
     * POST /api/products/{product}/logo
     */
    public function uploadLogo(Request $request, Product $product): JsonResponse
    {
        $request->validate([
            'logo' => 'required|image|mimes:png,jpg,jpeg,webp|max:2048'
        ]);

        if ($product->logo_path) {
            Storage::disk('public')->delete($product->logo_path);
        }

        $path = $request->file('logo')->store('product_branding/logos', 'public');
        
        $original = $product->toArray();
        $product->update(['logo_path' => $path]);

        AuditService::logUpdated('product_branding', $product, $original);

        return response()->json([
            'success' => true,
            'logo_url' => "/api/products/{$product->id}/logo?v=" . urlencode($path),
            'data' => $product,
            'message' => 'Product logo uploaded successfully.'
        ]);
    }

    /**
     * DELETE /api/products/{product}/logo
     */
    public function deleteLogo(Product $product): JsonResponse
    {
        if ($product->logo_path) {
            Storage::disk('public')->delete($product->logo_path);
            $original = $product->toArray();
            $product->update(['logo_path' => null]);
            AuditService::logUpdated('product_branding', $product, $original);
        }

        return response()->json([
            'success' => true,
            'data' => $product,
            'message' => 'Product logo removed successfully.'
        ]);
    }

    /**
     * GET /api/products/{product}/logo
     * Direct streaming of product logo to avoid symlink/CORS/APP_URL issues in any environment.
     */
    public function getLogo(int $product)
    {
        $productRecord = Product::withoutGlobalScopes()->find($product);

        if (!$productRecord || !$productRecord->logo_path || !Storage::disk('public')->exists($productRecord->logo_path)) {
            return response()->noContent(404);
        }

        $content = Storage::disk('public')->get($productRecord->logo_path);
        $mime = Storage::disk('public')->mimeType($productRecord->logo_path) ?: 'image/png';

        return response($content, 200, [
            'Content-Type' => $mime,
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }

    /**
     * PUT /api/products/{product}/document-settings
     */
    public function updateDocumentSettings(Request $request, Product $product): JsonResponse
    {
        $validated = $request->validate([
            'default_terms_conditions' => 'nullable|string',
            'quotation_terms_conditions' => 'nullable|string',
            'sales_order_terms_conditions' => 'nullable|string',
        ]);

        $original = $product->toArray();
        $product->update($validated);

        AuditService::logUpdated('product_document_settings', $product, $original);

        return response()->json([
            'success' => true,
            'data' => $product,
            'message' => 'Product document settings updated successfully.'
        ]);
    }

    private function loadAvailableCategories(): array
    {
        $existingCategories = Product::whereNotNull('category')
            ->where('category', '!=', '')
            ->distinct()
            ->pluck('category')
            ->flatMap(fn ($c) => array_map('trim', explode(',', $c)))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $industryNames = Industry::where('is_active', true)
            ->pluck('name')
            ->values()
            ->all();

        return array_values(array_unique(array_merge($existingCategories, $industryNames)));
    }

    private function normalizeTierPayload(array $tierData): array
    {
        $pricingTypeMap = [
            'flat_monthly' => 'flat_rate',
            'one_time_license' => 'flat_rate',
            'per_user_monthly' => 'per_user',
            'tiered_volume' => 'usage_based',
        ];
        if (isset($pricingTypeMap[$tierData['pricing_type'] ?? ''])) {
            $tierData['pricing_type'] = $pricingTypeMap[$tierData['pricing_type']];
        }

        $billingPeriodMap = [
            'annual' => 'yearly',
            'annually' => 'yearly',
            'one_off' => 'one_time',
            'lifetime' => 'one_time',
        ];
        if (isset($billingPeriodMap[$tierData['billing_period'] ?? ''])) {
            $tierData['billing_period'] = $billingPeriodMap[$tierData['billing_period']];
        }

        return $tierData;
    }
}
