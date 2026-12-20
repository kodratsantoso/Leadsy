<?php

use App\Http\Controllers\Api\AiFeatureRouteController;
use App\Http\Controllers\Api\AiLeadProfilingController;
use App\Http\Controllers\LarkBaseMappingController;
use App\Http\Controllers\MeetingSummaryPdfController;
use App\Http\Controllers\Api\AiSettingsController;
use App\Http\Controllers\Api\AnalyticsController;
use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BackupController;
use App\Http\Controllers\Api\EmailIntegrationController;
use App\Http\Controllers\Api\ContactEnrichmentController;
use App\Http\Controllers\Api\CurrencySettingController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\TeamPerformanceDashboardController;
use App\Http\Controllers\Api\ConfidentialityDashboardController;
use App\Http\Controllers\Api\KpiSettingsController;
use App\Http\Controllers\Api\FunnelController;
use App\Http\Controllers\Api\IcpProfileController;
use App\Http\Controllers\Api\IndustryController;
use App\Http\Controllers\Api\IntegrationConfigController;
use App\Http\Controllers\Api\IntegrationPlatformController;
use App\Http\Controllers\Api\LarkController;
use App\Http\Controllers\Api\LeadChannelTypeController;
use App\Http\Controllers\Api\LeadController;
use App\Http\Controllers\Api\LeadActivityController;
use App\Http\Controllers\Api\LeadTrashController;
use App\Http\Controllers\Api\LeadTranscriptController;
use App\Http\Controllers\Api\LeadSourceTypeController;
use App\Http\Controllers\Api\MapDiscoveryController;
use App\Http\Controllers\Api\OpenSearchController;
use App\Http\Controllers\Api\PreMeetingBriefController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\QualificationController;
use App\Http\Controllers\Api\QualificationParameterSetController;
use App\Http\Controllers\Api\QualificationWorkflowController;
use App\Http\Controllers\Api\QualificationWorkflowReviewController;
use App\Http\Controllers\Api\RevenueRuleController;
use App\Http\Controllers\Api\SalesVisitController;
use App\Http\Controllers\Api\TargetConfigController;
use App\Http\Controllers\Api\TerritoryController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\WhatsAppController;
use App\Http\Controllers\Api\WhatsAppWebhookController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes — Leadsy Platform
|--------------------------------------------------------------------------
| BRD-aligned API surface. All protected routes require Sanctum auth.
| RBAC enforced via 'permission' middleware on sensitive endpoints.
*/

/*
 * Route model binding keys are always integers, so constrain them here.
 *
 * Without this, `leads/{lead}/progress` (registered earlier in this file) happily
 * matches `GET /api/leads/ai-screening/progress` with {lead} = "ai-screening". Binding
 * then asks PostgreSQL for a lead whose id is that string, which fails with SQLSTATE
 * 22P02 — so the AI Screening Monitor answered 500 on every load and the page could
 * never come up. Laravel matches in registration order, so any literal path that shares
 * a shape with an earlier wildcard is shadowed; a pattern fixes the whole class of
 * collision rather than one ordering at a time.
 */
foreach (['lead', 'activity', 'contact'] as $numericParam) {
    Route::pattern($numericParam, '[0-9]+');
}

// ── Health Check (Public) ──
Route::get('health', function () {
    return response()->json(['status' => 'ok', 'timestamp' => now()->toIso8601String()]);
});

// ── Version (Public) ──
Route::get('version', function () {
    return response()->json([
        'version' => config('version.version', '1.0.0'),
        'released_at' => config('version.released_at'),
        'type' => config('version.type'),
        'notes' => config('version.notes'),
    ]);
});

// ── Internal Signed Media Stream (used by Horizon worker in multi-pod K3s deployments) ──
Route::get('transcripts/{transcript}/media-stream', [LeadTranscriptController::class, 'streamMediaSigned'])
    ->name('api.transcripts.media-stream')
    ->middleware('signed:relative');

// ── Auth (public with strict rate limiting) ──
Route::prefix('auth')->group(function () {
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:5,1');
    Route::post('send-otp', [AuthController::class, 'sendOtp'])->middleware('throttle:3,1');
    Route::post('register', [AuthController::class, 'register'])->middleware('throttle:3,1');
    Route::post('forgot-password/send-otp', [AuthController::class, 'sendPasswordResetOtp'])->middleware('throttle:5,1');
    Route::post('forgot-password/verify-and-reset', [AuthController::class, 'verifyOtpAndResetPassword'])->middleware('throttle:5,1');
    Route::get('lark/tenants', [AuthController::class, 'getLarkTenants']);
    Route::get('lark/auth-url', [AuthController::class, 'getLarkAuthUrl']);
    Route::post('lark/callback', [AuthController::class, 'handleLarkCallback']);
    Route::post('lark/register-app/start', [LarkController::class, 'startAppRegistration']);
    Route::post('lark/register-app/poll', [LarkController::class, 'pollAppRegistration']);
});

// ── Public Integrations & Brand Assets (e.g. Browser Maps Key, Product Logos) ──
Route::get('settings/public', [IntegrationConfigController::class, 'publicSettings']);
Route::get('products/{product}/logo', [\App\Http\Controllers\Api\ProductController::class, 'getLogo']);

// ── Webhooks (Must be outside Sanctum) ──
Route::prefix('webhooks')->group(function () {
    Route::post('whatsapp', [WhatsAppWebhookController::class, 'handle']);
});

// ── Protected routes ──
// session.timeout must run BEFORE auth:sanctum — see EnforceSessionTimeout's
// class docblock for why order matters here.
Route::middleware(['session.timeout', 'auth:sanctum'])->group(function () {

    // Auth
    Route::post('auth/logout', [AuthController::class, 'logout']);
    Route::get('auth/me', [AuthController::class, 'me']);
    Route::put('auth/password', [AuthController::class, 'changePassword']);
    Route::post('auth/token/generate', [AuthController::class, 'generateApiToken']);
    Route::get('auth/token/status', [AuthController::class, 'getApiTokenStatus']);

    // 2FA (with brute-force defense)
    Route::post('auth/login/2fa', [\App\Http\Controllers\Api\TwoFactorAuthController::class, 'verifyLogin'])->middleware('throttle:5,1');
    Route::post('auth/2fa/generate', [\App\Http\Controllers\Api\TwoFactorAuthController::class, 'generate']);
    Route::post('auth/2fa/enable', [\App\Http\Controllers\Api\TwoFactorAuthController::class, 'enable']);
    Route::post('auth/2fa/disable', [\App\Http\Controllers\Api\TwoFactorAuthController::class, 'disable']);

    // Global Search & Protected OpenSearch (Rate Limited)
    Route::get('search', [\App\Http\Controllers\Api\GlobalSearchController::class, 'search']);
    Route::get('opensearch/contacts', [OpenSearchController::class, 'searchContacts'])->middleware('throttle:20,1');

    // AI Usage is now served from the AI Defaults "Usage & Health" tab
    // (AiSettingsController::index -> AIUsageLogService, backed by ai_requests).
    // The old ai_usage_logs-backed endpoint was retired 2026-09-12; the
    // ai_usage_logs table/model are kept for historical data only.

    // Custom Workflow Engine — gated on users.manage (admin-level process config).
    // Was fully unguarded (2026-09-13 audit).
    Route::middleware('permission:users.manage')->group(function () {
        Route::get('workflows', [\App\Http\Controllers\Api\WorkflowDefinitionController::class, 'index']);
        Route::post('workflows', [\App\Http\Controllers\Api\WorkflowDefinitionController::class, 'store']);
        Route::get('workflows/{workflow}', [\App\Http\Controllers\Api\WorkflowDefinitionController::class, 'show']);
        Route::put('workflows/{workflow}', [\App\Http\Controllers\Api\WorkflowDefinitionController::class, 'update']);
        Route::delete('workflows/{workflow}', [\App\Http\Controllers\Api\WorkflowDefinitionController::class, 'destroy']);
        Route::post('workflows/{workflow}/activate', [\App\Http\Controllers\Api\WorkflowDefinitionController::class, 'activate']);
    });
    
    // Custom Workflow Engine for Quotations
    Route::get('quotations/{quotation}/workflow-transitions', [\App\Http\Controllers\Api\QuotationWorkflowController::class, 'getTransitions']);
    Route::post('quotations/{quotation}/workflow-transitions', [\App\Http\Controllers\Api\QuotationWorkflowController::class, 'executeTransition']);

    // Maps — Lead Discovery + Geo Product Fit Intelligence
    Route::prefix('maps')->middleware('permission:maps.view')->group(function () {
        Route::get('categories', [MapDiscoveryController::class, 'categories']);
        Route::get('geocode', [MapDiscoveryController::class, 'geocode']);
        Route::get('search', [MapDiscoveryController::class, 'search']);
        Route::get('place-details/{placeId}', [MapDiscoveryController::class, 'placeDetails']);
        Route::post('add-to-leads', [MapDiscoveryController::class, 'addToLeads']);
        Route::post('bulk-add-to-leads', [MapDiscoveryController::class, 'bulkAddToLeads']);
        Route::get('search-history', [MapDiscoveryController::class, 'searchHistory']);
        // Geo Product Fit Intelligence
        Route::post('geo-product-fit/analyze', [MapDiscoveryController::class, 'analyzeProductFit']);
        Route::get('geo-product-fit/results', [MapDiscoveryController::class, 'productFitResults']);
    });

    // Lead Generator - IDX
    Route::prefix('lead-generator/idx-companies')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\LeadGeneratorIdxController::class, 'index']);
        Route::get('/filters', [\App\Http\Controllers\Api\LeadGeneratorIdxController::class, 'filters']);
        Route::post('import', [\App\Http\Controllers\Api\LeadGeneratorIdxController::class, 'import']);
        Route::get('/{code}', [\App\Http\Controllers\Api\LeadGeneratorIdxController::class, 'show']);
    });

    // Lead Generator - Industry Intelligence Newsletter
    Route::prefix('lead-generator/newsletter')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\LeadGeneratorNewsletterController::class, 'index']);
        Route::get('/industries', [\App\Http\Controllers\Api\LeadGeneratorNewsletterController::class, 'industries']);
        Route::post('/sync', [\App\Http\Controllers\Api\LeadGeneratorNewsletterController::class, 'sync']);
        Route::get('/sync/{id}/status', [\App\Http\Controllers\Api\LeadGeneratorNewsletterController::class, 'syncStatus']);
        Route::post('/convert', [\App\Http\Controllers\Api\LeadGeneratorNewsletterController::class, 'convert']);
    });

    // Lead Generator - Social & Platform Integrations
    Route::get('lead-generator/platforms', [IntegrationPlatformController::class, 'configuredPlatforms']);

    // Dashboard
    Route::get('/dashboard', [DashboardController::class, 'index']);
    Route::get('/dashboard/team-performance', [TeamPerformanceDashboardController::class, 'index']);
    Route::get('/dashboard/team-performance/drilldown', [TeamPerformanceDashboardController::class, 'drilldown']);
    
    // Confidentiality Dashboard
    Route::get('/dashboard/confidentiality', [ConfidentialityDashboardController::class, 'index']);
    Route::get('/dashboard/confidentiality/drilldown', [ConfidentialityDashboardController::class, 'drilldown']);
    Route::get('/confidentiality/assessments/{entityType}/{entityId}', [ConfidentialityDashboardController::class, 'show']);
    Route::post('/confidentiality/assessments/{entityType}/{entityId}/recalculate', [ConfidentialityDashboardController::class, 'recalculate']);
    Route::post('/confidentiality/assessments/{id}/approve', [ConfidentialityDashboardController::class, 'approve']);
    Route::get('/dashboard/confidentiality-matrix', [DashboardController::class, 'confidentialityMatrix']);
    Route::post('/dashboard/ai-insight', [DashboardController::class, 'aiInsight']);
    
    // AI Governance (Outputs & Highlights)
    Route::get('/ai-outputs/{id}/history', [\App\Http\Controllers\Api\AiOutputController::class, 'history']);
    Route::put('/ai-outputs/{id}', [\App\Http\Controllers\Api\AiOutputController::class, 'update']);
    Route::post('/ai-outputs/{id}/approve', [\App\Http\Controllers\Api\AiOutputController::class, 'approve']);
    
    Route::get('/ai-highlights', [\App\Http\Controllers\Api\AiHighlightController::class, 'index']);
    Route::post('/ai-highlights/{id}/resolve', [\App\Http\Controllers\Api\AiHighlightController::class, 'resolve']);

    // Product Specifications & Scrape
    Route::post('/products/{product}/scrape-and-compare', [\App\Http\Controllers\Api\ProductSpecificationController::class, 'scrapeAndCompare']);
    Route::get('/products/{product}/latest-comparison', [\App\Http\Controllers\Api\ProductSpecificationController::class, 'latestComparison']);
    Route::post('/products/{product}/comparisons/{comparison}/approve', [\App\Http\Controllers\Api\ProductSpecificationController::class, 'approve']);
    Route::post('/products/{product}/comparisons/{comparison}/reject', [\App\Http\Controllers\Api\ProductSpecificationController::class, 'reject']);

    // KPI Settings
    Route::get('/kpi-settings/definitions', [KpiSettingsController::class, 'getDefinitions']);
    Route::get('/kpi-settings/targets/{userId}', [KpiSettingsController::class, 'getTargets']);
    Route::post('/kpi-settings/targets/{userId}', [KpiSettingsController::class, 'saveTargets']);

    // Leads — CRUD + Discovery + Export
    Route::get('leads/export', [LeadController::class, 'export'])->middleware('permission:leads.export');
    Route::post('leads/discover', [LeadController::class, 'discover'])->middleware('permission:leads.create');
    Route::post('leads/bulk-import', [LeadController::class, 'bulkImport'])->middleware('permission:leads.create');
    Route::post('leads/batch-delete', [LeadTrashController::class, 'batchDelete']);
    Route::get('leads/trash', [LeadTrashController::class, 'trash'])->middleware('permission:leads.view');
    Route::post('leads/batch-restore', [LeadTrashController::class, 'batchRestore'])->middleware('permission:leads.edit');
    Route::post('leads/batch-force-delete', [LeadTrashController::class, 'batchForceDelete'])->middleware('permission:leads.edit');
    Route::post('leads/purge-expired', [LeadTrashController::class, 'purgeExpired'])->middleware('permission:leads.edit');
    Route::post('leads/{id}/restore', [LeadTrashController::class, 'restore'])->middleware('permission:leads.edit');
    Route::delete('leads/{id}/force-delete', [LeadTrashController::class, 'forceDelete'])->middleware('permission:leads.edit');
    Route::post('leads/ai-profiling/start', [AiLeadProfilingController::class, 'start'])->middleware('permission:leads.ai_profiling');
    Route::get('leads/ai-profiling/{id}/status', [AiLeadProfilingController::class, 'status'])->middleware('permission:leads.ai_profiling');
    Route::post('leads/{lead}/ai-profiling/run', [AiLeadProfilingController::class, 'runForLead'])->middleware('permission:leads.edit');
    Route::post('leads/{lead}/ai-profiling/sync-playbook', [AiLeadProfilingController::class, 'syncPlaybook'])->middleware('permission:leads.edit');
    Route::post('leads/{lead}/office-locations', [AiLeadProfilingController::class, 'storeOfficeLocation'])->middleware('permission:leads.edit');
    Route::delete('leads/{lead}/office-locations/{location}', [AiLeadProfilingController::class, 'destroyOfficeLocation'])->middleware('permission:leads.edit');
    Route::get('leads/assignable-users', [LeadController::class, 'assignableUsers'])->middleware('permission:leads.edit');
    Route::get('leads/industry-summary', [LeadController::class, 'industrySummary'])->middleware('permission:leads.view');
    // Split from Route::apiResource() so each verb carries its own permission —
    // the resource previously had no permission gate at all (2026-09-13 audit).
    Route::get('leads', [LeadController::class, 'index'])->middleware('permission:leads.view');
    Route::post('leads', [LeadController::class, 'store'])->middleware('permission:leads.create');
    Route::get('leads/{lead}', [LeadController::class, 'show'])->middleware('permission:leads.view');
    Route::put('leads/{lead}', [LeadController::class, 'update'])->middleware('permission:leads.edit');
    Route::patch('leads/{lead}', [LeadController::class, 'update'])->middleware('permission:leads.edit');
    Route::delete('leads/{lead}', [LeadTrashController::class, 'destroy'])->middleware('permission:leads.delete');
    // business-categories: same gap — read stays open (matches the funnel/stages
    // reference-data precedent), writes require leads.edit.
    Route::get('business-categories', [\App\Http\Controllers\Api\BusinessCategoryController::class, 'index']);
    Route::get('business-categories/{business_category}', [\App\Http\Controllers\Api\BusinessCategoryController::class, 'show']);
    Route::post('business-categories', [\App\Http\Controllers\Api\BusinessCategoryController::class, 'store'])->middleware('permission:leads.edit');
    Route::put('business-categories/{business_category}', [\App\Http\Controllers\Api\BusinessCategoryController::class, 'update'])->middleware('permission:leads.edit');
    Route::delete('business-categories/{business_category}', [\App\Http\Controllers\Api\BusinessCategoryController::class, 'destroy'])->middleware('permission:leads.edit');
    Route::get('settings/taxonomy-presets', [\App\Http\Controllers\Api\TaxonomyPresetController::class, 'index']);
    Route::post('settings/taxonomy-presets/apply', [\App\Http\Controllers\Api\TaxonomyPresetController::class, 'apply'])->middleware('permission:leads.edit');
    // Unified AI Triggers
    Route::post('leads/bulk-intelligence', [LeadController::class, 'bulkIntelligence'])->middleware('permission:leads.edit');
    Route::post('leads/{lead}/run-intelligence', [LeadController::class, 'runIntelligence'])->middleware('permission:leads.edit');

    Route::post('leads/{lead}/enrich', [\App\Http\Controllers\Api\LeadEnrichmentController::class, 'enrich'])->middleware('permission:leads.edit');
    Route::post('leads/{lead}/enrich/retry', [\App\Http\Controllers\Api\LeadEnrichmentController::class, 'retry'])->middleware('permission:leads.edit');

    // Company News & Business Signals Intelligence
    Route::get('leads/{lead}/company-news', [\App\Http\Controllers\Api\CompanyNewsController::class, 'index'])->middleware('permission:leads.view');
    Route::post('leads/{lead}/company-news/discover', [\App\Http\Controllers\Api\CompanyNewsController::class, 'discover'])->middleware('permission:leads.edit');
    Route::post('leads/{lead}/company-news/analyze', [\App\Http\Controllers\Api\CompanyNewsController::class, 'analyze'])->middleware('permission:leads.edit');
    Route::patch('leads/{lead}/company-news/{news}/relevance', [\App\Http\Controllers\Api\CompanyNewsController::class, 'updateRelevance'])->middleware('permission:leads.edit');
    Route::post('leads/{lead}/company-news/apply-to-brief', [\App\Http\Controllers\Api\CompanyNewsController::class, 'applyToBrief'])->middleware('permission:leads.edit');
    Route::get('settings/lead-sources', [LeadSourceTypeController::class, 'index'])->middleware('permission:leads.view');
    Route::apiResource('settings/lead-sources', LeadSourceTypeController::class)->except(['index', 'show'])->middleware('permission:leads.edit');
    Route::get('settings/lead-channels', [LeadChannelTypeController::class, 'index'])->middleware('permission:leads.view');
    Route::apiResource('settings/lead-channels', LeadChannelTypeController::class)->except(['index', 'show'])->middleware('permission:leads.edit');
    Route::get('settings/currency-format', [CurrencySettingController::class, 'format']);
    Route::get('settings/currency', [CurrencySettingController::class, 'index'])->middleware('permission:integrations.manage');
    Route::put('settings/currency', [CurrencySettingController::class, 'update'])->middleware('permission:integrations.manage');
    Route::get('settings/security', [\App\Http\Controllers\Api\SecuritySettingsController::class, 'index'])->middleware('permission:integrations.manage');
    Route::put('settings/security', [\App\Http\Controllers\Api\SecuritySettingsController::class, 'update'])->middleware('permission:integrations.manage');
    Route::post('settings/currency/sync-rates', [CurrencySettingController::class, 'syncRates'])->middleware('permission:integrations.manage');

    // Active Sessions & Remote Device Management
    Route::get('settings/sessions', [\App\Http\Controllers\Api\SessionManagementController::class, 'index']);
    Route::delete('settings/sessions/{id}', [\App\Http\Controllers\Api\SessionManagementController::class, 'destroy'])->middleware('permission:users.manage');
    Route::post('settings/sessions/terminate-idle', [\App\Http\Controllers\Api\SessionManagementController::class, 'terminateIdle'])->middleware('permission:users.manage');
    
    // Document Numbering Sequences (Tenant Configurable)
    Route::get('settings/document-numbering', [\App\Http\Controllers\Api\DocumentNumberingController::class, 'index']);
    Route::put('settings/document-numbering/{documentType}', [\App\Http\Controllers\Api\DocumentNumberingController::class, 'update']);
    Route::post('settings/document-numbering/preview', [\App\Http\Controllers\Api\DocumentNumberingController::class, 'preview']);

    // Tenant Workspace AI Credits & Usage
    Route::get('tenant/ai-credits', [\App\Http\Controllers\Api\TenantAiCreditController::class, 'show']);
    Route::post('tenant/ai-credits/top-up-request', [\App\Http\Controllers\Api\TenantAiCreditController::class, 'requestTopUp']);

    // Targets & KPI (Granular RBAC: targets.view, targets.edit, targets.manage, users.manage)
    Route::get('targets/config', [TargetConfigController::class, 'config'])
        ->middleware('permission:targets.view,targets.edit,targets.manage,users.manage');
    
    Route::middleware('permission:targets.view,targets.edit,targets.manage,users.manage')->group(function () {
        Route::get('revenue-targets', [\App\Http\Controllers\Api\RevenueTargetController::class, 'index']);
        Route::get('revenue-targets/{revenue_target}', [\App\Http\Controllers\Api\RevenueTargetController::class, 'show']);
        Route::get('kpi-targets', [\App\Http\Controllers\Api\KpiTargetController::class, 'index']);
        Route::get('kpi-targets/{kpi_target}', [\App\Http\Controllers\Api\KpiTargetController::class, 'show']);
    });

    Route::middleware('permission:targets.edit,targets.manage,users.manage')->group(function () {
        Route::post('revenue-targets', [\App\Http\Controllers\Api\RevenueTargetController::class, 'store']);
        Route::put('revenue-targets/{revenue_target}', [\App\Http\Controllers\Api\RevenueTargetController::class, 'update']);
        Route::post('kpi-targets/bulk', [\App\Http\Controllers\Api\KpiTargetController::class, 'bulkStore']);
        Route::post('kpi-targets', [\App\Http\Controllers\Api\KpiTargetController::class, 'store']);
        Route::put('kpi-targets/{kpi_target}', [\App\Http\Controllers\Api\KpiTargetController::class, 'update']);
    });

    Route::middleware('permission:targets.manage,users.manage')->group(function () {
        Route::delete('revenue-targets/{revenue_target}', [\App\Http\Controllers\Api\RevenueTargetController::class, 'destroy']);
        Route::post('revenue-targets/{id}/cascade', [\App\Http\Controllers\Api\RevenueTargetController::class, 'cascade']);
        Route::delete('kpi-targets/{kpi_target}', [\App\Http\Controllers\Api\KpiTargetController::class, 'destroy']);
    });
    Route::post('leads/{lead}/push-to-funnel', [LeadController::class, 'pushToFunnel'])->middleware('permission:leads.edit');
    Route::post('leads/{lead}/claim', [LeadController::class, 'claim'])->middleware('permission:leads.edit');
    Route::post('leads/{lead}/assign', [LeadController::class, 'assign'])->middleware('permission:leads.edit');
    Route::post('leads/{lead}/rescore', [LeadController::class, 'rescore'])->middleware('permission:leads.edit');
    Route::get('leads/{lead}/duplicates', [LeadController::class, 'getDuplicates'])->middleware('permission:leads.view');
    Route::post('leads/{lead}/merge', [LeadController::class, 'mergeLead'])->middleware('permission:leads.edit');
    Route::get('leads/{lead}/next-best-actions', [LeadController::class, 'getNextBestActions'])->middleware('permission:leads.view');
    Route::get('leads-duplicates/summary', [LeadController::class, 'getDuplicatesSummary'])->middleware('permission:leads.view');
    Route::get('leads/{lead}/recommend-bundles', [LeadController::class, 'recommendBundles'])->middleware('permission:leads.view');
    
    // Phase 7: Commercial Invoices & Milestone Billing (FIN-001)
    Route::get('leads/{lead}/invoices', [\App\Http\Controllers\Api\CommercialInvoiceController::class, 'index'])->middleware('permission:leads.view');
    Route::post('leads/{lead}/invoices/from-bast/{document}', [\App\Http\Controllers\Api\CommercialInvoiceController::class, 'storeFromBast'])->middleware('permission:leads.edit');
    Route::get('invoices/{id}', [\App\Http\Controllers\Api\CommercialInvoiceController::class, 'show'])->middleware('permission:leads.view');
    Route::get('invoices/{id}/download', [\App\Http\Controllers\Api\CommercialInvoiceController::class, 'download']);
    Route::patch('invoices/{id}/payment-status', [\App\Http\Controllers\Api\CommercialInvoiceController::class, 'recordPayment'])->middleware('permission:leads.edit');

    // Sprint 2: Engagement Hardening Routes (G2.2, G2.4, G2.3)
    Route::get('deals/stalled', [\App\Http\Controllers\Api\Sprint2EngagementController::class, 'getStalledDeals'])->middleware('permission:leads.view');
    Route::post('deals/stalled/check', [\App\Http\Controllers\Api\Sprint2EngagementController::class, 'runStalledDealCheck'])->middleware('permission:leads.edit');
    Route::get('leads/{lead}/stage-recommendation', [\App\Http\Controllers\Api\Sprint2EngagementController::class, 'getStageRecommendation'])->middleware('permission:leads.view');
    Route::post('leads/{lead}/apply-stage-recommendation', [\App\Http\Controllers\Api\Sprint2EngagementController::class, 'applyStageRecommendation'])->middleware('permission:leads.edit');
    Route::get('leads/{lead}/battle-cards', [\App\Http\Controllers\Api\Sprint2EngagementController::class, 'getBattleCards'])->middleware('permission:leads.view');
    Route::post('leads/{lead}/battle-cards/generate', [\App\Http\Controllers\Api\Sprint2EngagementController::class, 'generateBattleCard'])->middleware('permission:leads.edit');

    // Sprint 3: Customer Success Foundation Routes (G3.1, G3.3, G3.2)
    Route::get('customer-success/health-scores', [\App\Http\Controllers\Api\Sprint3CustomerSuccessController::class, 'getHealthScores'])->middleware('permission:leads.view');
    Route::get('leads/{lead}/health-score', [\App\Http\Controllers\Api\Sprint3CustomerSuccessController::class, 'getLeadHealthScore'])->middleware('permission:leads.view');
    Route::post('leads/{lead}/health-score/recalculate', [\App\Http\Controllers\Api\Sprint3CustomerSuccessController::class, 'recalculateHealthScore'])->middleware('permission:leads.edit');
    Route::get('leads/{lead}/onboarding-milestones', [\App\Http\Controllers\Api\Sprint3CustomerSuccessController::class, 'getOnboardingMilestones'])->middleware('permission:leads.view');
    Route::post('leads/{lead}/onboarding/generate', [\App\Http\Controllers\Api\Sprint3CustomerSuccessController::class, 'generateOnboardingWorkflow'])->middleware('permission:leads.edit');
    Route::put('onboarding-milestones/{milestone}', [\App\Http\Controllers\Api\Sprint3CustomerSuccessController::class, 'updateMilestone'])->middleware('permission:leads.edit');
    Route::get('customer-success/churn-risks', [\App\Http\Controllers\Api\Sprint3CustomerSuccessController::class, 'getChurnRisks'])->middleware('permission:leads.view');

    // Sprint 4: Customer Success Advanced Routes (G3.4, G3.5, G3.6)
    Route::get('customer-success/renewals', [\App\Http\Controllers\Api\Sprint4CustomerSuccessAdvancedController::class, 'getRenewalOpportunities'])->middleware('permission:leads.view');
    Route::get('leads/{lead}/renewal-intelligence', [\App\Http\Controllers\Api\Sprint4CustomerSuccessAdvancedController::class, 'getLeadRenewalIntelligence'])->middleware('permission:leads.view');
    Route::post('leads/{lead}/feedbacks', [\App\Http\Controllers\Api\Sprint4CustomerSuccessAdvancedController::class, 'recordFeedback'])->middleware('permission:leads.edit');
    Route::get('leads/{lead}/feedbacks', [\App\Http\Controllers\Api\Sprint4CustomerSuccessAdvancedController::class, 'getFeedbacks'])->middleware('permission:leads.view');
    Route::get('customer-success/proactive-alerts', [\App\Http\Controllers\Api\Sprint4CustomerSuccessAdvancedController::class, 'getProactiveAlerts'])->middleware('permission:leads.view');

    // Sprint 5: Polish & Source Quality Routes (G3.7, G3.8, G1.2)
    Route::post('leads/{lead}/account-review/generate', [\App\Http\Controllers\Api\Sprint5PolishController::class, 'generateAccountReview'])->middleware('permission:leads.view');
    Route::post('leads/{lead}/cs-playbook/generate', [\App\Http\Controllers\Api\Sprint5PolishController::class, 'generateCsPlaybook'])->middleware('permission:leads.view');
    Route::get('analytics/lead-source-quality', [\App\Http\Controllers\Api\Sprint5PolishController::class, 'getLeadSourceQualityReport'])->middleware('permission:leads.view');

    Route::post('leads/{lead}/activities', [LeadActivityController::class, 'logActivity'])->middleware('permission:leads.edit');
    Route::post('leads/{lead}/meetings', [LeadActivityController::class, 'logMeeting'])->middleware('permission:leads.edit');
    Route::post('leads/{lead}/contacts', [LeadController::class, 'addContact'])->middleware('permission:leads.edit');
    Route::put('leads/{lead}/contacts/{contact}', [LeadController::class, 'updateContact'])->middleware('permission:leads.edit');
    Route::delete('leads/{lead}/contacts/{contact}', [LeadController::class, 'deleteContact'])->middleware('permission:leads.edit');
    Route::post('leads/{lead}/contacts/{contact}/set-primary', [LeadController::class, 'setPrimaryContact'])->middleware('permission:leads.edit');
    Route::post('leads/{lead}/enrich-contacts', [LeadController::class, 'triggerContactEnrichment'])->middleware('permission:leads.edit');
    Route::get('leads/{lead}/contact-enrichment/google-linkedin/candidates', [ContactEnrichmentController::class, 'googleCandidates'])->middleware('permission:leads.view');
    Route::post('leads/{lead}/contact-enrichment/google-linkedin/search', [ContactEnrichmentController::class, 'searchGoogleLinkedin'])->middleware('permission:leads.edit');
    Route::post('leads/{lead}/contact-enrichment/google-linkedin/candidates/{candidate}/add-contact', [ContactEnrichmentController::class, 'addGoogleCandidateToContact'])->middleware('permission:leads.edit');
    Route::get('leads/{lead}/contact-enrichment/lusha/candidates', [ContactEnrichmentController::class, 'lushaCandidates'])->middleware('permission:leads.view');
    Route::post('leads/{lead}/contact-enrichment/lusha/search', [ContactEnrichmentController::class, 'searchLusha'])->middleware('permission:leads.edit');
    Route::post('leads/{lead}/contact-enrichment/lusha/candidates/{candidate}/reveal-phone', [ContactEnrichmentController::class, 'revealLushaPhone'])->middleware('permission:leads.edit');
    Route::post('leads/{lead}/contacts/{contact}/lusha-reveal-phone', [ContactEnrichmentController::class, 'directRevealContactPhone'])->middleware('permission:leads.edit');
    Route::get('leads/{lead}/contact-enrichment/linkedin/candidates', [ContactEnrichmentController::class, 'linkedinCandidates'])->middleware('permission:leads.view');
    Route::post('leads/{lead}/contact-enrichment/linkedin/search', [ContactEnrichmentController::class, 'searchLinkedin'])->middleware('permission:leads.edit');
    Route::post('leads/{lead}/contact-enrichment/linkedin/candidates/{candidate}/add-contact', [ContactEnrichmentController::class, 'addLinkedinCandidateToContact'])->middleware('permission:leads.edit');

    // Deep Search by Google (scraping)
    Route::get('leads/{lead}/contact-enrichment/google-deep/candidates', [ContactEnrichmentController::class, 'deepSearchCandidates'])->middleware('permission:leads.view');
    Route::post('leads/{lead}/contact-enrichment/google-deep/search', [ContactEnrichmentController::class, 'deepSearchGoogle'])->middleware('permission:leads.edit');
    Route::post('leads/{lead}/contact-enrichment/google-deep/candidates/{candidate}/add-contact', [ContactEnrichmentController::class, 'addDeepSearchCandidateToContact'])->middleware('permission:leads.edit');


    // Lead Role Assignments
    Route::get('leads/{lead}/role-assignments', [\App\Http\Controllers\Api\LeadRoleAssignmentController::class, 'index'])->middleware('permission:leads.view');
    Route::post('leads/{lead}/role-assignments', [\App\Http\Controllers\Api\LeadRoleAssignmentController::class, 'store'])->middleware('permission:leads.edit');
    Route::put('leads/{lead}/role-assignments/{assignmentId}', [\App\Http\Controllers\Api\LeadRoleAssignmentController::class, 'update'])->middleware('permission:leads.edit');
    Route::delete('leads/{lead}/role-assignments/{assignmentId}', [\App\Http\Controllers\Api\LeadRoleAssignmentController::class, 'destroy'])->middleware('permission:leads.edit');

    // Company Intelligence & Verification API Routes
    Route::get('leads/{lead}/verification', [\App\Http\Controllers\Api\CompanyIntelligenceController::class, 'getVerification'])->middleware('permission:leads.view');
    Route::post('leads/{lead}/verification/run', [\App\Http\Controllers\Api\CompanyIntelligenceController::class, 'runVerification'])->middleware('permission:leads.edit');
    Route::get('leads/{lead}/financials', [\App\Http\Controllers\Api\CompanyIntelligenceController::class, 'getFinancials'])->middleware('permission:leads.view');
    Route::post('leads/{lead}/verification/resolve-conflict', [\App\Http\Controllers\Api\CompanyIntelligenceController::class, 'resolveConflict'])->middleware('permission:leads.edit');

    // Lead Order-to-Cash (Quotations)
    Route::get('leads/{lead}/quotations', [\App\Http\Controllers\Api\LeadOrderToCashController::class, 'getQuotations'])->middleware('permission:leads.view');
    Route::post('leads/{lead}/quotations', [\App\Http\Controllers\Api\LeadOrderToCashController::class, 'storeQuotation'])->middleware('permission:leads.edit');
    Route::get('quotations/{quotation}', [\App\Http\Controllers\Api\LeadOrderToCashController::class, 'showQuotation'])->middleware('permission:leads.view');
    Route::put('quotations/{quotation}', [\App\Http\Controllers\Api\LeadOrderToCashController::class, 'updateQuotation'])->middleware('permission:leads.edit');
    Route::delete('quotations/{quotation}', [\App\Http\Controllers\Api\LeadOrderToCashController::class, 'destroyQuotation'])->middleware('permission:leads.edit');
    Route::post('quotations/{quotation}/accept', [\App\Http\Controllers\Api\LeadOrderToCashController::class, 'acceptQuotation'])->middleware('permission:leads.edit');
    Route::post('quotations/{quotation}/reject', [\App\Http\Controllers\Api\LeadOrderToCashController::class, 'rejectQuotation'])->middleware('permission:leads.edit');
    Route::post('quotations/{quotation}/status', [\App\Http\Controllers\Api\LeadOrderToCashController::class, 'updateQuotationStatus'])->middleware('permission:leads.edit');
    Route::post('quotations/{quotation}/convert', [\App\Http\Controllers\Api\LeadOrderToCashController::class, 'convertToSalesOrder'])->middleware('permission:leads.edit');
    Route::post('quotations/{quotation}/convert-to-sales-order', [\App\Http\Controllers\Api\LeadOrderToCashController::class, 'convertToSalesOrder'])->middleware('permission:leads.edit');
    Route::post('quotations/{quotation}/generate-pdf', [\App\Http\Controllers\Api\LeadOrderToCashController::class, 'generatePdf'])->middleware('permission:leads.edit');
    Route::get('quotations/{quotation}/preview-pdf', [\App\Http\Controllers\Api\LeadOrderToCashController::class, 'previewPdf'])->middleware('permission:leads.view');
    Route::get('quotations/{quotation}/download-pdf', [\App\Http\Controllers\Api\LeadOrderToCashController::class, 'downloadPdf'])->middleware('permission:leads.view');

    // Lead Order-to-Cash (Sales Orders)
    Route::get('leads/{lead}/sales-orders', [\App\Http\Controllers\Api\LeadOrderToCashController::class, 'getSalesOrders'])->middleware('permission:leads.view');
    Route::post('leads/{lead}/sales-orders', [\App\Http\Controllers\Api\LeadOrderToCashController::class, 'storeSalesOrder'])->middleware('permission:leads.edit');
    Route::get('sales-orders/{order}', [\App\Http\Controllers\Api\LeadOrderToCashController::class, 'showSalesOrder'])->middleware('permission:leads.view');
    Route::put('sales-orders/{order}', [\App\Http\Controllers\Api\LeadOrderToCashController::class, 'updateSalesOrder'])->middleware('permission:leads.edit');
    Route::delete('sales-orders/{order}', [\App\Http\Controllers\Api\LeadOrderToCashController::class, 'destroySalesOrder'])->middleware('permission:leads.edit');
    Route::post('sales-orders/{order}/confirm', [\App\Http\Controllers\Api\LeadOrderToCashController::class, 'confirmSalesOrder'])->middleware('permission:leads.edit');
    Route::post('sales-orders/{order}/cancel', [\App\Http\Controllers\Api\LeadOrderToCashController::class, 'cancelSalesOrder'])->middleware('permission:leads.edit');
    Route::post('sales-orders/{order}/close', [\App\Http\Controllers\Api\LeadOrderToCashController::class, 'closeSalesOrder'])->middleware('permission:leads.edit');
    Route::post('sales-orders/{order}/renew', [\App\Http\Controllers\Api\LeadOrderToCashController::class, 'createRenewalQuotation'])->middleware('permission:leads.edit');
    Route::post('sales-orders/{order}/generate-pdf', [\App\Http\Controllers\Api\LeadOrderToCashController::class, 'generatePdfSo'])->middleware('permission:leads.edit');
    Route::get('sales-orders/{order}/preview-pdf', [\App\Http\Controllers\Api\LeadOrderToCashController::class, 'previewPdfSo'])->middleware('permission:leads.view');
    Route::get('sales-orders/{order}/download-pdf', [\App\Http\Controllers\Api\LeadOrderToCashController::class, 'downloadPdfSo'])->middleware('permission:leads.view');

    // Sales Order Billing Schedules & Termin
    Route::get('sales-orders/{salesOrder}/billing-schedules', [\App\Http\Controllers\Api\FinanceHubController::class, 'getSalesOrderSchedules'])->middleware('permission:leads.view');
    Route::post('sales-orders/{salesOrder}/billing-schedules/sync', [\App\Http\Controllers\Api\FinanceHubController::class, 'syncSalesOrderSchedules'])->middleware('permission:leads.edit');

    // Payment Terms Master Setup
    Route::get('finance/payment-terms', [\App\Http\Controllers\Api\PaymentTermController::class, 'index']);
    Route::post('finance/payment-terms', [\App\Http\Controllers\Api\PaymentTermController::class, 'store'])->middleware('permission:leads.edit');
    Route::put('finance/payment-terms/{paymentTerm}', [\App\Http\Controllers\Api\PaymentTermController::class, 'update'])->middleware('permission:leads.edit');
    Route::delete('finance/payment-terms/{paymentTerm}', [\App\Http\Controllers\Api\PaymentTermController::class, 'destroy'])->middleware('permission:leads.edit');

    // Finance Hub Management Console Endpoints
    Route::get('finance/overview', [\App\Http\Controllers\Api\FinanceHubController::class, 'getOverview']);
    Route::get('finance/invoices', [\App\Http\Controllers\Api\FinanceHubController::class, 'getInvoices']);
    Route::get('finance/invoices/{invoice}', [\App\Http\Controllers\Api\FinanceHubController::class, 'getInvoiceDetails']);
    Route::get('finance/invoices/{invoice}/preview-pdf', [\App\Http\Controllers\Api\FinanceHubController::class, 'previewInvoicePdf']);
    Route::post('finance/invoices/{invoice}/generate-faktur', [\App\Http\Controllers\Api\FinanceHubController::class, 'generateFakturPajak'])->middleware('permission:leads.edit');
    Route::post('finance/invoices/{invoice}/payment', [\App\Http\Controllers\Api\FinanceHubController::class, 'recordPayment'])->middleware('permission:leads.edit');
    Route::post('finance/invoices/{invoice}/send-email', [\App\Http\Controllers\Api\FinanceHubController::class, 'sendInvoiceEmail'])->middleware('permission:leads.edit');
    Route::get('finance/faktur-pajak', [\App\Http\Controllers\Api\FinanceHubController::class, 'getFakturPajaks']);
    Route::get('finance/faktur-pajak/{faktur}/preview-pdf', [\App\Http\Controllers\Api\FinanceHubController::class, 'previewFakturPajakPdf']);
    Route::get('finance/faktur-pajak-export/djp-csv', [\App\Http\Controllers\Api\FinanceHubController::class, 'exportDjpCsv']);
    Route::get('finance/nsfp-pool', [\App\Http\Controllers\Api\FinanceHubController::class, 'getNsfpPools']);
    Route::post('finance/nsfp-pool', [\App\Http\Controllers\Api\FinanceHubController::class, 'storeNsfpPool'])->middleware('permission:leads.edit');
    Route::post('finance/run-scheduler', [\App\Http\Controllers\Api\FinanceHubController::class, 'runSchedulerManual'])->middleware('permission:leads.edit');
    Route::post('finance/mekari-sign/send', [\App\Http\Controllers\Api\FinanceHubController::class, 'sendMekariSign'])->middleware('permission:leads.edit');

    // e-Money NFC & Field Expense Claims (Visit + Daily Operational, 2-Stage Manager -> Finance Approval)
    Route::prefix('emoney')->group(function () {
        Route::get('overview', [\App\Http\Controllers\Api\EmoneyExpenseController::class, 'overview']);
        Route::get('cards', [\App\Http\Controllers\Api\EmoneyExpenseController::class, 'listCards']);
        Route::post('cards', [\App\Http\Controllers\Api\EmoneyExpenseController::class, 'storeCard']);
        Route::put('cards/{card}', [\App\Http\Controllers\Api\EmoneyExpenseController::class, 'updateCard']);
        Route::post('tap', [\App\Http\Controllers\Api\EmoneyExpenseController::class, 'recordTap']);
        Route::get('cards/{card}/transactions', [\App\Http\Controllers\Api\EmoneyExpenseController::class, 'cardTransactions']);
        Route::get('claims', [\App\Http\Controllers\Api\EmoneyExpenseController::class, 'listClaims']);
        Route::post('claims', [\App\Http\Controllers\Api\EmoneyExpenseController::class, 'storeClaim']);
        Route::get('claims/{claim}', [\App\Http\Controllers\Api\EmoneyExpenseController::class, 'showClaim']);
        Route::post('claims/{claim}/submit', [\App\Http\Controllers\Api\EmoneyExpenseController::class, 'submitClaim']);
        Route::post('claims/{claim}/approve-manager', [\App\Http\Controllers\Api\EmoneyExpenseController::class, 'approveManager']);
        Route::post('claims/{claim}/approve-finance', [\App\Http\Controllers\Api\EmoneyExpenseController::class, 'approveFinance']);
        Route::post('claims/{claim}/settle', [\App\Http\Controllers\Api\EmoneyExpenseController::class, 'settleClaim']);
        Route::post('claims/{claim}/reject', [\App\Http\Controllers\Api\EmoneyExpenseController::class, 'rejectClaim']);
        Route::get('claims/{claim}/receipt', [\App\Http\Controllers\Api\EmoneyExpenseController::class, 'downloadReceipt']);
    });

    // Product document branding
    Route::post('products/{product}/logo', [\App\Http\Controllers\Api\ProductController::class, 'uploadLogo'])->middleware('permission:products.edit');
    Route::delete('products/{product}/logo', [\App\Http\Controllers\Api\ProductController::class, 'deleteLogo'])->middleware('permission:products.edit');
    Route::put('products/{product}/document-settings', [\App\Http\Controllers\Api\ProductController::class, 'updateDocumentSettings'])->middleware('permission:products.edit');

    // Company Settings & Brand
    Route::get('settings/company', [\App\Http\Controllers\Api\CompanySettingsController::class, 'show'])->middleware('permission:integrations.manage');
    Route::put('settings/company', [\App\Http\Controllers\Api\CompanySettingsController::class, 'update'])->middleware('permission:integrations.manage');
    Route::post('settings/company/logo', [\App\Http\Controllers\Api\CompanySettingsController::class, 'uploadLogo'])->middleware('permission:integrations.manage');
    Route::delete('settings/company/logo', [\App\Http\Controllers\Api\CompanySettingsController::class, 'deleteLogo'])->middleware('permission:integrations.manage');
    Route::post('settings/company/signatory', [\App\Http\Controllers\Api\CompanySettingsController::class, 'uploadSignatoryImage'])->middleware('permission:integrations.manage');

    // Company Bank Accounts
    Route::apiResource('settings/company/bank-accounts', \App\Http\Controllers\Api\CompanyBankAccountController::class)->middleware('permission:integrations.manage');
    Route::post('settings/company/bank-accounts/{id}/set-default', [\App\Http\Controllers\Api\CompanyBankAccountController::class, 'setDefault'])->middleware('permission:integrations.manage');

    /* ── Professional Services Master Data ── */
    Route::group(['prefix' => 'settings/professional-services', 'middleware' => 'permission:professional_services.view'], function () {
        Route::apiResource('service-categories', \App\Http\Controllers\Api\PsServiceCategoryController::class);
        
        Route::apiResource('roles', \App\Http\Controllers\Api\PsRoleController::class);
        Route::post('roles/{id}/rate-cards', [\App\Http\Controllers\Api\PsRoleController::class, 'storeRateCard']);
        Route::put('roles/{id}/rate-cards/{rateCardId}', [\App\Http\Controllers\Api\PsRoleController::class, 'updateRateCard']);
        Route::delete('roles/{id}/rate-cards/{rateCardId}', [\App\Http\Controllers\Api\PsRoleController::class, 'destroyRateCard']);
        
        Route::get('complexity/levels', [\App\Http\Controllers\Api\PsComplexityController::class, 'indexLevels']);
        Route::post('complexity/levels', [\App\Http\Controllers\Api\PsComplexityController::class, 'storeLevel']);
        Route::put('complexity/levels/{id}', [\App\Http\Controllers\Api\PsComplexityController::class, 'updateLevel']);
        Route::delete('complexity/levels/{id}', [\App\Http\Controllers\Api\PsComplexityController::class, 'destroyLevel']);
        
        Route::get('complexity/dimensions', [\App\Http\Controllers\Api\PsComplexityController::class, 'indexDimensions']);
        Route::post('complexity/dimensions', [\App\Http\Controllers\Api\PsComplexityController::class, 'storeDimension']);
        Route::put('complexity/dimensions/{id}', [\App\Http\Controllers\Api\PsComplexityController::class, 'updateDimension']);
        Route::delete('complexity/dimensions/{id}', [\App\Http\Controllers\Api\PsComplexityController::class, 'destroyDimension']);
        
        Route::apiResource('templates', \App\Http\Controllers\Api\PsEstimationTemplateController::class);
    });

    /* ── Professional Services Estimator ── */
    Route::group(['prefix' => 'professional-services', 'middleware' => 'permission:professional_services.view'], function () {

        // Estimations
        Route::get('config', [App\Http\Controllers\Api\ProfessionalServiceController::class, 'config']);
        
        // Estimations
        Route::get('estimations', [App\Http\Controllers\Api\ProfessionalServiceController::class, 'indexEstimations']);
        Route::get('estimations/{id}', [App\Http\Controllers\Api\ProfessionalServiceController::class, 'showEstimation']);
        Route::post('estimations', [App\Http\Controllers\Api\ProfessionalServiceController::class, 'storeEstimation'])->middleware('permission:professional_services.create');
        Route::put('estimations/{id}', [App\Http\Controllers\Api\ProfessionalServiceController::class, 'updateEstimation'])->middleware('permission:professional_services.edit');
        Route::post('estimations/{id}/duplicate', [App\Http\Controllers\Api\ProfessionalServiceController::class, 'duplicateEstimation']);
        Route::post('estimations/{id}/review', [App\Http\Controllers\Api\ProfessionalServiceController::class, 'reviewEstimation'])
            ->middleware('permission:professional_services.review');
        Route::post('estimations/{id}/submit-approval', [App\Http\Controllers\Api\ProfessionalServiceController::class, 'submitApproval']);
        Route::post('estimations/{id}/approve', [App\Http\Controllers\Api\ProfessionalServiceController::class, 'approveEstimation'])
            ->middleware('permission:professional_services.approve');
        Route::post('estimations/{id}/reject', [App\Http\Controllers\Api\ProfessionalServiceController::class, 'rejectEstimation'])
            ->middleware('permission:professional_services.approve');
        Route::post('estimations/{id}/request-revision', [App\Http\Controllers\Api\ProfessionalServiceController::class, 'requestRevision']);
        Route::post('estimations/{id}/create-revision', [App\Http\Controllers\Api\ProfessionalServiceController::class, 'createRevision']);
        
        Route::get('estimations/{id}/blockers', [App\Http\Controllers\Api\ProfessionalServiceController::class, 'blockers']);
        Route::get('estimations/{id}/versions', [App\Http\Controllers\Api\ProfessionalServiceController::class, 'versions']);
        
        // Governance Rules
        Route::get('governance-rules', [App\Http\Controllers\Api\PsGovernanceRuleController::class, 'index']);
        Route::post('governance-rules', [App\Http\Controllers\Api\PsGovernanceRuleController::class, 'store']);
        Route::put('governance-rules/{id}', [App\Http\Controllers\Api\PsGovernanceRuleController::class, 'update']);
        
        // Task Breakdown routes
        Route::get('estimations/{id}/quotation-preview', [App\Http\Controllers\Api\ProfessionalServiceController::class, 'quotationPreview'])->middleware('permission:professional_services.edit');
        Route::post('/professional-services/estimations/{id}/convert-to-quotation', [App\Http\Controllers\Api\ProfessionalServiceController::class, 'convertToQuotation']);

        // Phase 5: Documents
        Route::get('/professional-services/estimations/{id}/documents', [App\Http\Controllers\Api\ProfessionalServiceDocumentController::class, 'index']);
        Route::post('/professional-services/estimations/{id}/documents/generate', [App\Http\Controllers\Api\ProfessionalServiceDocumentController::class, 'generate']);
        Route::get('/professional-services/documents/{id}', [App\Http\Controllers\Api\ProfessionalServiceDocumentController::class, 'show']);
        Route::get('/professional-services/documents/{id}/download', [App\Http\Controllers\Api\ProfessionalServiceDocumentController::class, 'download']);
        Route::post('/professional-services/documents/{id}/convert-to-project-plan', [App\Http\Controllers\Api\ProfessionalServiceDocumentController::class, 'convertToProjectPlan']);
        Route::delete('/professional-services/documents/{id}', [App\Http\Controllers\Api\ProfessionalServiceDocumentController::class, 'destroy']);
        
        // Phase 5: Digital Signature
        Route::post('/professional-services/documents/{id}/send-signature', [App\Http\Controllers\Api\DigitalSignatureController::class, 'sendForSignature']);
        Route::post('/professional-services/documents/{id}/refresh-signature-status', [App\Http\Controllers\Api\DigitalSignatureController::class, 'refreshStatus']);

        Route::apiResource('settings/digital-signature', App\Http\Controllers\Api\DigitalSignatureSettingsController::class);

        // Phase 7: Project Planning Lite
        Route::get('/project-plans', [\App\Http\Controllers\Api\PsProjectPlanController::class, 'index']);
        Route::get('/project-plans/{id}', [\App\Http\Controllers\Api\PsProjectPlanController::class, 'show']);
        Route::post('/estimations/{id}/create-project-plan', [\App\Http\Controllers\Api\PsProjectPlanController::class, 'createFromEstimation']);
        Route::put('/project-plans/{id}', [\App\Http\Controllers\Api\PsProjectPlanController::class, 'update']);
        Route::put('/project-plans/{id}/status', [\App\Http\Controllers\Api\PsProjectPlanController::class, 'updateStatus']);

        // Phase 8: PSA Lite Execution & Enterprise Resource Governance
        Route::get('/psa-dashboard', [\App\Http\Controllers\Api\PsPsaDashboardController::class, 'index']);
        Route::get('/psa-dashboard/resource-matrix', [\App\Http\Controllers\Api\PsPsaDashboardController::class, 'resourceMatrix']);
        Route::post('/psa-dashboard/recommend-staff', [\App\Http\Controllers\Api\PsPsaDashboardController::class, 'recommendStaff']);
        
        Route::get('/settings/psa', [\App\Http\Controllers\Api\PsPsaSettingsController::class, 'show']);
        Route::put('/settings/psa', [\App\Http\Controllers\Api\PsPsaSettingsController::class, 'update']);
        
        Route::get('/work-logs', [\App\Http\Controllers\Api\PsWorkLogController::class, 'index']);
        Route::post('/work-logs', [\App\Http\Controllers\Api\PsWorkLogController::class, 'store']);
        Route::post('/work-logs/{id}/approve', [\App\Http\Controllers\Api\PsWorkLogController::class, 'approve']);
        Route::post('/work-logs/{id}/reject', [\App\Http\Controllers\Api\PsWorkLogController::class, 'reject']);
        
        Route::get('/change-requests', [\App\Http\Controllers\Api\PsChangeRequestController::class, 'index']);
        Route::post('/change-requests', [\App\Http\Controllers\Api\PsChangeRequestController::class, 'store']);
        Route::post('/change-requests/{id}/approve', [\App\Http\Controllers\Api\PsChangeRequestController::class, 'approve']);
        Route::post('/change-requests/{id}/reject', [\App\Http\Controllers\Api\PsChangeRequestController::class, 'reject']);
        
        Route::get('/bast', [\App\Http\Controllers\Api\PsBastController::class, 'index']);
        Route::post('/project-plans/{id}/generate-bast', [\App\Http\Controllers\Api\PsBastController::class, 'generate']);

        // Task Breakdown routes
        Route::get('estimations/{id}/tasks', [App\Http\Controllers\Api\ProfessionalServiceController::class, 'getTasks']);
        Route::post('estimations/{id}/tasks', [App\Http\Controllers\Api\ProfessionalServiceController::class, 'storeTask'])->middleware('permission:professional_services.edit');
        Route::put('estimations/{id}/tasks/{taskId}', [App\Http\Controllers\Api\ProfessionalServiceController::class, 'updateTask'])->middleware('permission:professional_services.edit');
        Route::delete('estimations/{id}/tasks/{taskId}', [App\Http\Controllers\Api\ProfessionalServiceController::class, 'deleteTask'])->middleware('permission:professional_services.edit');
        Route::post('estimations/{id}/tasks/reorder', [App\Http\Controllers\Api\ProfessionalServiceController::class, 'reorderTasks'])->middleware('permission:professional_services.edit');
        Route::post('estimations/{id}/tasks/recalculate', [App\Http\Controllers\Api\ProfessionalServiceController::class, 'recalculateTasks'])->middleware('permission:professional_services.edit');
        Route::post('estimations/{id}/generate-task-breakdown', [App\Http\Controllers\Api\ProfessionalServiceController::class, 'generateTaskBreakdown'])->middleware('permission:professional_services.edit');
        Route::post('estimations/{id}/apply-task-breakdown', [App\Http\Controllers\Api\ProfessionalServiceController::class, 'applyTaskBreakdown'])->middleware('permission:professional_services.edit');
        
        // Templates
        Route::get('templates', [App\Http\Controllers\Api\ProfessionalServiceController::class, 'indexTemplates']);
        Route::get('templates/{id}', [App\Http\Controllers\Api\ProfessionalServiceController::class, 'showTemplate']);
        // Simplified templates CRUD mapping (Phase 1 focus is the estimator workflow)
    });

    // Lead Commissions
    Route::get('leads/{lead}/commissions', [\App\Http\Controllers\Api\LeadCommissionController::class, 'index'])->middleware('permission:leads.view');
    Route::post('leads/{lead}/commissions/generate', [\App\Http\Controllers\Api\LeadCommissionController::class, 'generateDraft'])->middleware('permission:leads.edit');

    // Collaborative Incentive Management
    Route::prefix('incentives')->group(function () {
        // Settings & Simulation
        Route::get('settings', [\App\Http\Controllers\Api\IncentiveSettingController::class, 'getSettings']);
        Route::put('settings', [\App\Http\Controllers\Api\IncentiveSettingController::class, 'updateSettings']);
        Route::post('calculate-preview', [\App\Http\Controllers\Api\IncentiveSettingController::class, 'previewCalculation']);

        // Pools & Workspaces
        Route::get('pools', [\App\Http\Controllers\Api\IncentivePoolController::class, 'index']);
        Route::get('pools/{id}', [\App\Http\Controllers\Api\IncentivePoolController::class, 'show']);
        Route::post('pools/generate-from-order/{orderId}', [\App\Http\Controllers\Api\IncentivePoolController::class, 'generateFromOrder']);
        Route::post('pools/{id}/recalculate', [\App\Http\Controllers\Api\IncentivePoolController::class, 'recalculate']);
        Route::post('pools/{id}/contributors', [\App\Http\Controllers\Api\IncentivePoolController::class, 'addContributor']);
        Route::delete('pools/{id}/contributors/{contributorId}', [\App\Http\Controllers\Api\IncentivePoolController::class, 'removeContributor']);
        Route::post('pools/{id}/approve-dept', [\App\Http\Controllers\Api\IncentivePoolController::class, 'approveDept']);
        Route::post('pools/{id}/approve-finance', [\App\Http\Controllers\Api\IncentivePoolController::class, 'approveFinance']);

        // Personal Summary & Analytics
        Route::get('my-summary', [\App\Http\Controllers\Api\IncentivePoolController::class, 'mySummary']);
        Route::get('analytics', [\App\Http\Controllers\Api\IncentivePoolController::class, 'analytics']);
    });
    // Lead Intelligence Routes (Module A — Lead Scoring, Qualification, Product Matching, AI Analysis)
    Route::post('qualification/evaluate', [QualificationController::class, 'evaluate'])->middleware('permission:leads.view');
    Route::apiResource('qualification/parameter-sets', QualificationParameterSetController::class)->middleware('permission:leads.edit');
    Route::post('qualification/parameter-sets/{qualificationParameterSet}/activate', [QualificationParameterSetController::class, 'activate'])->middleware('permission:leads.edit');
    Route::apiResource('qualification/workflows', QualificationWorkflowController::class)->middleware('permission:leads.edit');
    Route::get('qualification/reviews', [QualificationWorkflowReviewController::class, 'index'])->middleware('permission:leads.view');
    Route::post('qualification/reviews', [QualificationWorkflowReviewController::class, 'store'])->middleware('permission:leads.edit');
    Route::put('qualification/reviews/{qualificationWorkflowReview}', [QualificationWorkflowReviewController::class, 'update'])->middleware('permission:leads.edit');
    Route::post('qualification/reviews/{qualificationWorkflowReview}/decision', [QualificationWorkflowReviewController::class, 'decide'])->middleware('permission:leads.edit');
    Route::post('leads/{lead}/qualify', [LeadController::class, 'qualify'])->middleware('permission:leads.edit');
    Route::post('leads/{lead}/mark-eligible', [LeadController::class, 'markEligible'])->middleware('permission:leads.edit');
    Route::post('leads/{lead}/analyze', [LeadController::class, 'analyze'])->middleware('permission:leads.edit');
    Route::post('leads/{lead}/match-products', [LeadController::class, 'matchProducts'])->middleware('permission:leads.edit');
    Route::post('leads/{lead}/run-profiling-strategy', [LeadController::class, 'runProfilingStrategy'])->middleware('permission:leads.edit');
    Route::get('leads/{lead}/intelligence', [LeadController::class, 'intelligence'])->middleware('permission:leads.view');
    // Route::get('leads/{lead}/verification', [LeadController::class, 'verificationStatus'])->middleware('permission:leads.view');
    Route::post('leads/{lead}/verification/request', [LeadController::class, 'requestVerificationReview'])->middleware('permission:leads.edit');
    Route::get('leads/{lead}/activities', [LeadActivityController::class, 'getActivities'])->middleware('permission:leads.view');
    Route::get('leads/{lead}/progress', [LeadActivityController::class, 'getProgress'])->middleware('permission:leads.view');
    Route::get('leads/{lead}/bantc-questions', [LeadController::class, 'getBantcQuestions'])->middleware('permission:leads.view');
    Route::post('leads/{lead}/bantc-questions/generate', [LeadController::class, 'generateBantcQuestions'])->middleware('permission:leads.edit');
    Route::put('leads/{lead}/bantc-questions', [LeadController::class, 'saveBantcQuestions'])->middleware('permission:leads.edit');

    // Presales Discovery Workspace Routes
    Route::get('leads/{lead}/discovery', [\App\Http\Controllers\Api\LeadDiscoveryController::class, 'show'])->middleware('permission:leads.view');
    Route::put('leads/{lead}/discovery', [\App\Http\Controllers\Api\LeadDiscoveryController::class, 'update'])->middleware('permission:leads.edit');
    Route::post('leads/{lead}/discovery/validate', [\App\Http\Controllers\Api\LeadDiscoveryController::class, 'validateCompleteness'])->middleware('permission:leads.view');

    // Revenue Intelligence Routes (Module D — ICP, Conversion, Prescriptive, Rules, Feedback)
    Route::post('leads/{lead}/icp-match', [LeadController::class, 'icpMatch'])->middleware('permission:leads.edit');
    Route::post('leads/{lead}/predict-conversion', [LeadController::class, 'predictConversion'])->middleware('permission:leads.edit');
    Route::get('leads/{lead}/deal-slippage', [LeadController::class, 'dealSlippage'])->middleware('permission:leads.view');
    Route::post('leads/{lead}/prescribe', [LeadController::class, 'prescribe'])->middleware('permission:leads.edit');
    Route::get('leads/{lead}/revenue-check', [LeadController::class, 'revenueCheck'])->middleware('permission:leads.view');
    Route::post('leads/{lead}/outcome', [LeadController::class, 'recordOutcome'])->middleware('permission:leads.edit');
    Route::get('leads/{lead}/revenue-intelligence', [LeadController::class, 'revenueIntelligence'])->middleware('permission:leads.view');
    Route::get('leads/{lead}/revenue-analysis', [LeadController::class, 'getRevenueAnalysis'])->middleware('permission:leads.view');

    // Sales Cadence & Multi-Touch Sequence Routes (Sprint 3)
    Route::get('sales-cadences', [\App\Http\Controllers\Api\SalesCadenceController::class, 'index'])->middleware('permission:leads.view');
    Route::post('sales-cadences', [\App\Http\Controllers\Api\SalesCadenceController::class, 'store'])->middleware('permission:leads.edit');
    Route::get('sales-cadences/{id}', [\App\Http\Controllers\Api\SalesCadenceController::class, 'show'])->middleware('permission:leads.view');
    Route::put('sales-cadences/{id}', [\App\Http\Controllers\Api\SalesCadenceController::class, 'update'])->middleware('permission:leads.edit');
    Route::delete('sales-cadences/{id}', [\App\Http\Controllers\Api\SalesCadenceController::class, 'destroy'])->middleware('permission:leads.edit');
    Route::post('leads/{lead}/enroll-cadence', [\App\Http\Controllers\Api\SalesCadenceController::class, 'enrollLead'])->middleware('permission:leads.edit');
    Route::get('leads/{lead}/cadence-enrollments', [\App\Http\Controllers\Api\SalesCadenceController::class, 'leadEnrollments'])->middleware('permission:leads.view');
    Route::post('leads/{lead}/copilot', [LeadController::class, 'copilot'])->middleware('permission:leads.view');
    Route::post('leads/{lead}/check-in', [LeadController::class, 'fieldCheckin'])->middleware('permission:leads.edit');

    // Lead Activity & Evaluation Routes (Module B — Activities, Meetings, Transcripts, Evaluations)
    Route::put('leads/{lead}/activities/{activity}', [LeadActivityController::class, 'updateActivity'])->middleware('permission:leads.edit');
    Route::delete('leads/{lead}/activities/{activity}', [LeadActivityController::class, 'deleteActivity'])->middleware('permission:leads.edit');
    Route::get('leads/{lead}/meetings', [LeadActivityController::class, 'getMeetings'])->middleware('permission:leads.view');
    Route::put('leads/{lead}/meetings/{meeting}', [LeadActivityController::class, 'updateMeeting'])->middleware('permission:leads.edit');
    Route::delete('leads/{lead}/meetings/{meeting}', [LeadActivityController::class, 'deleteMeeting'])->middleware('permission:leads.edit');
    Route::get('leads/{lead}/transcripts', [LeadTranscriptController::class, 'getTranscripts'])->middleware('permission:leads.view');
    Route::post('leads/{lead}/transcripts', [LeadTranscriptController::class, 'storeTranscript'])->middleware('permission:leads.edit');
    Route::put('leads/{lead}/transcripts/{transcript}', [LeadTranscriptController::class, 'updateTranscript'])->middleware('permission:leads.edit');
    Route::post('leads/{lead}/transcripts/fetch-link', [LeadTranscriptController::class, 'fetchTranscriptFromLink'])->middleware('permission:leads.edit');
    Route::delete('leads/{lead}/transcripts/{transcript}', [LeadTranscriptController::class, 'deleteTranscript'])->middleware('permission:leads.edit');
    Route::post('leads/{lead}/transcripts/{transcript}/evaluate', [LeadTranscriptController::class, 'evaluateTranscript'])->middleware('permission:leads.edit');
    Route::post('leads/{lead}/transcripts/{transcript}/retry-import', [LeadTranscriptController::class, 'retryImportTranscript'])->middleware('permission:leads.edit');
    Route::get('leads/{lead}/transcripts/{transcript}/media', [LeadTranscriptController::class, 'downloadMedia'])->middleware('permission:leads.view');
    Route::get('leads/{lead}/evaluations', [LeadTranscriptController::class, 'getEvaluations'])->middleware('permission:leads.view');
    Route::get('leads/{lead}/follow-ups', [LeadActivityController::class, 'getFollowUps'])->middleware('permission:leads.view');
    Route::post('leads/{lead}/sync-lark', [\App\Http\Controllers\Api\LarkController::class, 'syncSingleLead'])->middleware('permission:leads.edit');
    
    // Meeting Summary PDFs
    Route::post('transcripts/meeting-summary/generate', [MeetingSummaryPdfController::class, 'generate'])->middleware('permission:leads.edit');
    Route::get('transcripts/{transcript}/meeting-summary/download', [MeetingSummaryPdfController::class, 'download'])->middleware('permission:leads.view');
    
    // Pre-Meeting AI Screening & Qualification (Superadmin)
    Route::get('leads/ai-screening/unassessed-count', [\App\Http\Controllers\Api\AiPreMeetingScreeningController::class, 'unassessedCount']);
    Route::get('leads/ai-screening/scheduler-heartbeat', [\App\Http\Controllers\Api\AiPreMeetingScreeningController::class, 'schedulerHeartbeat']);
    Route::get('leads/ai-screening/progress', [\App\Http\Controllers\Api\AiScreeningMonitorController::class, 'progress']);
    Route::get('leads/ai-screening/recent-runs', [\App\Http\Controllers\Api\AiScreeningMonitorController::class, 'recentRuns']);
    Route::get('leads/ai-screening/stats', [\App\Http\Controllers\Api\AiPreMeetingScreeningController::class, 'stats']);
    Route::get('leads/ai-screening/pending-leads', [\App\Http\Controllers\Api\AiPreMeetingScreeningController::class, 'pendingLeads']);
    Route::post('leads/ai-screening/run-backfill', [\App\Http\Controllers\Api\AiPreMeetingScreeningController::class, 'runBackfillNow']);
    Route::post('leads/ai-screening/bulk-unassessed', [\App\Http\Controllers\Api\AiPreMeetingScreeningController::class, 'screenAllUnassessed']);
    Route::post('leads/ai-screening/bulk-selected', [\App\Http\Controllers\Api\AiPreMeetingScreeningController::class, 'screenSelected']);
    Route::post('leads/{lead}/ai-screening/dispatch', [\App\Http\Controllers\Api\AiPreMeetingScreeningController::class, 'dispatchSingle']);
    Route::get('leads/{lead}/ai-screening/status', [\App\Http\Controllers\Api\AiPreMeetingScreeningController::class, 'statusSingle']);
    Route::get('leads/{lead}/ai-screening/stream', [\App\Http\Controllers\Api\AiPreMeetingScreeningController::class, 'streamSingle']);
    Route::post('leads/{lead}/ai-screening', [\App\Http\Controllers\Api\AiPreMeetingScreeningController::class, 'screenSingle']);

    Route::get('/leads/{lead}/pre-meeting-brief', [\App\Http\Controllers\Api\PreMeetingBriefController::class, 'show'])->middleware('permission:leads.view');
    Route::get('/leads/{lead}/pre-meeting-brief/available-products', [\App\Http\Controllers\Api\PreMeetingBriefController::class, 'availableProducts'])->middleware('permission:leads.view');
    Route::post('/leads/{lead}/pre-meeting-brief/generate', [\App\Http\Controllers\Api\PreMeetingBriefController::class, 'generate'])->middleware('permission:leads.edit');

    Route::get('/leads/{lead}/customer-journey', [\App\Http\Controllers\Api\CustomerJourneyController::class, 'show'])->middleware('permission:leads.view');
    Route::post('/leads/{lead}/customer-journey/story', [\App\Http\Controllers\Api\CustomerJourneyController::class, 'generateStory'])->middleware('permission:leads.edit');

    // Mobile field sales visits
    Route::get('sales-visits', [SalesVisitController::class, 'index'])->middleware('permission:leads.view');
    Route::post('leads/{lead}/sales-visits/clock-in', [SalesVisitController::class, 'clockIn'])->middleware('permission:leads.edit');
    Route::post('sales-visits/{visit}/clock-out', [SalesVisitController::class, 'clockOut'])->middleware('permission:leads.edit');
    Route::post('sales-visits/{visit}/media', [SalesVisitController::class, 'uploadMedia'])->middleware('permission:leads.edit');

    // Territories — no dedicated permission exists; gated on maps.view (2026-09-13, was fully unguarded).
    Route::get('territories', [TerritoryController::class, 'index'])->middleware('permission:maps.view');
    Route::get('territories/{territory}', [TerritoryController::class, 'show'])->middleware('permission:maps.view');
    Route::post('territories', [TerritoryController::class, 'store'])->middleware('permission:maps.view');
    Route::put('territories/{territory}', [TerritoryController::class, 'update'])->middleware('permission:maps.view');
    Route::delete('territories/{territory}', [TerritoryController::class, 'destroy'])->middleware('permission:maps.view');

    // AI Smart Import Assistant (Products, Leads, Quotations, Sales Orders)
    Route::post('ai-import/analyze', [\App\Http\Controllers\Api\AiSmartImportController::class, 'analyze']);
    Route::post('ai-import/commit', [\App\Http\Controllers\Api\AiSmartImportController::class, 'commit']);

    // Products — ai-generate must stay before the read/write split to avoid {product} collision.
    Route::post('products/ai-generate', [ProductController::class, 'aiGenerate'])->middleware('permission:products.edit');
    Route::post('products/ai-generate/dispatch', [ProductController::class, 'aiGenerateDispatch'])->middleware('permission:products.edit');
    Route::get('products/ai-generate/status/{jobId}', [ProductController::class, 'aiGenerateStatus'])->middleware('permission:products.edit');
    // Split from Route::apiResource() — was fully unguarded (2026-09-13 audit).
    Route::get('products', [ProductController::class, 'index'])->middleware('permission:products.view');
    Route::get('products/{product}', [ProductController::class, 'show'])->middleware('permission:products.view');
    Route::post('products', [ProductController::class, 'store'])->middleware('permission:products.edit');
    Route::put('products/{product}', [ProductController::class, 'update'])->middleware('permission:products.edit');
    Route::delete('products/{product}', [ProductController::class, 'destroy'])->middleware('permission:products.edit');
 
    // Product Tiers
    Route::get('products/{product}/tiers', [\App\Http\Controllers\Api\ProductTierController::class, 'getTiers']);
    Route::post('products/{product}/tiers', [\App\Http\Controllers\Api\ProductTierController::class, 'storeTier'])->middleware('permission:products.edit');
    Route::put('product-tiers/{id}', [\App\Http\Controllers\Api\ProductTierController::class, 'updateTier'])->middleware('permission:products.edit');
    Route::delete('product-tiers/{id}', [\App\Http\Controllers\Api\ProductTierController::class, 'destroyTier'])->middleware('permission:products.edit');

    // Product Question Guide
    Route::prefix('products/{product}/questions')->group(function () {
        Route::get('/', [ProductController::class, 'getQuestions'])->middleware('permission:products.view');
        Route::post('/generate', [ProductController::class, 'generateQuestions'])->middleware('permission:products.edit');
        Route::put('/', [ProductController::class, 'saveQuestions'])->middleware('permission:products.edit');
    });

    // Industries
    // Split from Route::apiResource() — was fully unguarded (2026-09-13 audit).
    // Read stays open (matches the funnel/stages reference-data precedent), writes require leads.edit.
    Route::get('industries', [IndustryController::class, 'index']);
    Route::post('industries', [IndustryController::class, 'store'])->middleware('permission:leads.edit');
    Route::put('industries/{industry}', [IndustryController::class, 'update'])->middleware('permission:leads.edit');
    Route::delete('industries/{industry}', [IndustryController::class, 'destroy'])->middleware('permission:leads.edit');
    // Same gap as the parent industries resource above (2026-09-13 audit) — also unguarded.
    Route::post('industries/{industry}/sub-industries', [IndustryController::class, 'storeSub'])->middleware('permission:leads.edit');
    Route::put('industries/{industry}/sub-industries/{sub}', [IndustryController::class, 'updateSub'])->middleware('permission:leads.edit');
    Route::delete('industries/{industry}/sub-industries/{sub}', [IndustryController::class, 'destroySub'])->middleware('permission:leads.edit');

    // O2C Settings: Tax, WHT, and Item settings
    Route::prefix('settings/o2c')->group(function () {
        Route::get('tax-codes', [\App\Http\Controllers\Api\O2CSettingsController::class, 'getTaxCodes']);
        Route::post('tax-codes', [\App\Http\Controllers\Api\O2CSettingsController::class, 'storeTaxCode']);
        Route::put('tax-codes/{id}', [\App\Http\Controllers\Api\O2CSettingsController::class, 'updateTaxCode']);
        Route::delete('tax-codes/{id}', [\App\Http\Controllers\Api\O2CSettingsController::class, 'destroyTaxCode']);
        
        Route::get('withholding-tax-codes', [\App\Http\Controllers\Api\O2CSettingsController::class, 'getWithholdingTaxCodes']);
        Route::post('withholding-tax-codes', [\App\Http\Controllers\Api\O2CSettingsController::class, 'storeWithholdingTaxCode']);
        Route::put('withholding-tax-codes/{id}', [\App\Http\Controllers\Api\O2CSettingsController::class, 'updateWithholdingTaxCode']);
        Route::delete('withholding-tax-codes/{id}', [\App\Http\Controllers\Api\O2CSettingsController::class, 'destroyWithholdingTaxCode']);
        
        Route::get('item-settings', [\App\Http\Controllers\Api\O2CSettingsController::class, 'getItemSettings']);
        Route::put('item-settings', [\App\Http\Controllers\Api\O2CSettingsController::class, 'updateItemSettings']);
    });
 
    // Funnel
    Route::get('funnel/stages', [FunnelController::class, 'stages']);
    Route::post('funnel/stages', [FunnelController::class, 'storeStage'])->middleware('permission:leads.edit');
    Route::put('funnel/stages/{stage}', [FunnelController::class, 'updateStage'])->middleware('permission:leads.edit');
    Route::delete('funnel/stages/{stage}', [FunnelController::class, 'destroyStage'])->middleware('permission:leads.edit');
    Route::get('funnel/dashboard', [FunnelController::class, 'dashboard']);

    // The legacy `ai-providers` / `ai-model-routes` API (AiProviderController) was retired
    // 2026-09-12: it was a dead/unused duplicate of Settings → AI Defaults
    // (AiSettingsController), which is now the single source of truth for
    // provider, model, and routing management.

    // AI Feature Routing (Priority Engine)
    Route::apiResource('ai-feature-routes', AiFeatureRouteController::class)->except(['show', 'update'])->middleware('permission:ai.manage');

    // Consolidated AI Settings Control Center
    Route::prefix('settings/ai-default')->middleware('permission:ai.manage')->group(function () {
        Route::get('/', [AiSettingsController::class, 'index']);
        Route::post('providers', [AiSettingsController::class, 'storeProvider']);
        Route::put('providers/{aiProvider}', [AiSettingsController::class, 'updateProvider']);
        Route::delete('providers/{aiProvider}', [AiSettingsController::class, 'destroyProvider']);
        Route::post('providers/{aiProvider}/test', [AiSettingsController::class, 'testProvider']);
        Route::post('providers/{aiProvider}/reveal-key', [AiSettingsController::class, 'revealKey']);
        Route::post('providers/{aiProvider}/copy-key-audit', [AiSettingsController::class, 'auditCopyKey']);
        Route::post('providers/{aiProvider}/models', [AiSettingsController::class, 'storeModel']);
        Route::put('providers/{aiProvider}/models/{model}', [AiSettingsController::class, 'updateModel']);
        Route::delete('providers/{aiProvider}/models/{model}', [AiSettingsController::class, 'destroyModel']);
        Route::get('providers/{aiProvider}/available-models', [AiSettingsController::class, 'discoverModels']);
        Route::put('feature-routes/{featureName}', [AiSettingsController::class, 'saveFeatureRoutes']);
        Route::get('prompt-templates', [AiSettingsController::class, 'promptTemplates']);
        Route::post('prompt-templates/versions', [AiSettingsController::class, 'createPromptVersion']);
        Route::post('prompt-templates/versions/{version}/activate', [AiSettingsController::class, 'activatePromptVersion']);
        Route::post('prompt-templates/preview', [AiSettingsController::class, 'previewPrompt']);
    });

    // Integration Configurations (settings)
    Route::get('settings/environment-info', [IntegrationConfigController::class, 'environmentInfo'])->middleware('permission:integrations.manage');
    Route::get('settings/tenant-modules', [IntegrationConfigController::class, 'tenantModules'])->middleware('permission:integrations.manage');
    Route::get('settings/integrations', [IntegrationConfigController::class, 'index'])->middleware('permission:integrations.manage');
    Route::get('settings/integrations/google/permissions', [IntegrationConfigController::class, 'googlePermissions'])->middleware('permission:integrations.manage');
    Route::post('settings/integrations', [IntegrationConfigController::class, 'store'])->middleware('permission:integrations.manage');
    Route::post('settings/integrations/search-engines/test', [IntegrationConfigController::class, 'testSearchEngine'])->middleware('permission:integrations.manage');
    Route::delete('settings/integrations/{integrationConfig}', [IntegrationConfigController::class, 'destroy'])->middleware('permission:integrations.manage');
    Route::get('settings/integration-platforms', [IntegrationPlatformController::class, 'registry'])->middleware('permission:integrations.manage');
    Route::post('settings/integration-platforms/{platform}/oauth-url', [IntegrationPlatformController::class, 'oauthUrl'])->middleware('permission:integrations.manage');
    Route::post('settings/integration-platforms/{platform}/test', [IntegrationPlatformController::class, 'test'])->middleware('permission:integrations.manage');
    Route::get('settings/integration-platforms/{platform}/preview', [IntegrationPlatformController::class, 'preview'])->middleware('permission:integrations.manage');

    // Email Integration (SMTP & IMAP)
    Route::get('settings/email', [EmailIntegrationController::class, 'getConfig'])->middleware('permission:integrations.manage');
    Route::post('settings/email', [EmailIntegrationController::class, 'saveConfig'])->middleware('permission:integrations.manage');
    Route::post('settings/email/test', [EmailIntegrationController::class, 'testConnection'])->middleware('permission:integrations.manage');
    Route::post('settings/email/sync', [EmailIntegrationController::class, 'syncEmails'])->middleware('permission:integrations.manage');

    // Mekari Sign & e-Meterai Peruri Tenant Settings
    Route::get('settings/integrations/mekari-sign', [\App\Http\Controllers\Api\MekariSignSettingController::class, 'getSettings'])->middleware('permission:integrations.manage');
    Route::put('settings/integrations/mekari-sign', [\App\Http\Controllers\Api\MekariSignSettingController::class, 'updateSettings'])->middleware('permission:integrations.manage');
    Route::post('settings/integrations/mekari-sign/test', [\App\Http\Controllers\Api\MekariSignSettingController::class, 'testConnection'])->middleware('permission:integrations.manage');

    // Database Backups
    Route::get('settings/backups', [BackupController::class, 'index'])->middleware('permission:integrations.manage');
    // We name the file download route segment carefully to avoid any route naming collisions
    Route::post('settings/backups', [BackupController::class, 'backup'])->middleware('permission:integrations.manage');
    Route::get('settings/backups/{filename}/download', [BackupController::class, 'download'])->middleware('permission:integrations.manage');
    Route::delete('settings/backups/{filename}', [BackupController::class, 'destroy'])->middleware('permission:integrations.manage');

    // WhatsApp — Session (Personal)
    Route::post('whatsapp/session/init', [WhatsAppController::class, 'initSession'])->middleware('permission:whatsapp.personal');
    Route::get('whatsapp/session/status', [WhatsAppController::class, 'status'])->middleware('permission:whatsapp.personal');
    Route::post('whatsapp/session/refresh-qr', [WhatsAppController::class, 'refreshQr'])->middleware('permission:whatsapp.personal');
    Route::post('whatsapp/session/disconnect', [WhatsAppController::class, 'disconnect'])->middleware('permission:whatsapp.personal');

    // WhatsApp — Direct Messaging (Personal)
    Route::post('whatsapp/messages/send', [WhatsAppController::class, 'sendMessage'])->middleware('permission:whatsapp.personal');

    // WhatsApp — Conversations (Personal)
    Route::get('whatsapp/conversations', [WhatsAppController::class, 'getConversations'])->middleware('permission:whatsapp.personal');
    Route::get('whatsapp/conversations/{id}/messages', [WhatsAppController::class, 'getConversationMessages'])->middleware('permission:whatsapp.personal');
    Route::post('whatsapp/conversations/{id}/analyze', [WhatsAppController::class, 'analyzeConversation'])->middleware('permission:whatsapp.personal');
    Route::post('whatsapp/conversations/{id}/convert-to-lead', [WhatsAppController::class, 'convertToLead'])->middleware('permission:whatsapp.personal');
    Route::put('whatsapp/conversations/{id}/meta', [WhatsAppController::class, 'updateMeta'])->middleware('permission:whatsapp.personal,whatsapp.qontak');

    // WhatsApp — Settings / Active Users Monitor
    Route::get('settings/whatsapp/active-users', [WhatsAppController::class, 'activeUsers'])->middleware('permission:integrations.manage');
    Route::post('settings/whatsapp/active-users/{userId}/disconnect', [WhatsAppController::class, 'disconnectUser'])->middleware('permission:integrations.manage');

    // WhatsApp — Broadcast Campaigns (Qontak)
    Route::get('whatsapp/campaigns', [WhatsAppController::class, 'listCampaigns'])->middleware('permission:whatsapp.qontak');
    Route::post('whatsapp/campaigns', [WhatsAppController::class, 'createCampaign'])->middleware('permission:whatsapp.qontak');
    Route::post('whatsapp/campaigns/{campaign}/execute', [WhatsAppController::class, 'executeCampaign'])->middleware('permission:whatsapp.qontak');
    Route::put('whatsapp/campaigns/{campaign}', [WhatsAppController::class, 'updateCampaign'])->middleware('permission:whatsapp.qontak');
    Route::delete('whatsapp/campaigns/{campaign}', [WhatsAppController::class, 'destroyCampaign'])->middleware('permission:whatsapp.qontak');

    // WhatsApp — Sync Rules (Qontak)
    Route::get('whatsapp/sync-rules', [WhatsAppController::class, 'getSyncRules'])->middleware('permission:whatsapp.personal');
    Route::post('whatsapp/sync-rules', [WhatsAppController::class, 'updateSyncRules'])->middleware('permission:whatsapp.personal');

    // Users & Roles — restricted to admin
    Route::post('users/{user}/unlock', [UserController::class, 'unlock'])->middleware('permission:users.manage');
    Route::apiResource('users', UserController::class)->middleware('permission:users.manage');
    Route::post('users/{user}/signature', [UserController::class, 'uploadSignature'])->middleware('permission:users.manage');
    Route::delete('users/{user}/signature', [UserController::class, 'deleteSignature'])->middleware('permission:users.manage');
    // Was unguarded (2026-09-13 audit) — leaked every role's full permission set to any authenticated user.
    Route::get('roles', [UserController::class, 'roles'])->middleware('permission:users.manage');
    Route::get('permissions', [UserController::class, 'permissions'])->middleware('permission:users.manage');
    Route::post('roles', [UserController::class, 'storeRole'])->middleware('permission:users.manage');
    Route::put('roles/{role}', [UserController::class, 'updateRole'])->middleware('permission:users.manage');
    Route::delete('roles/{role}', [UserController::class, 'destroyRole'])->middleware('permission:users.manage');

    // Audit Logs — restricted
    Route::get('audit-logs', [AuditLogController::class, 'index'])->middleware('permission:audit.view');
    Route::get('audit-logs/{auditLog}', [AuditLogController::class, 'show'])->middleware('permission:audit.view');

    // Revenue Intelligence — ICP Profiles
    Route::post('icp-profiles/generate', [IcpProfileController::class, 'generate'])->middleware('permission:leads.edit');
    Route::apiResource('icp-profiles', IcpProfileController::class);
    Route::post('icp-profiles/{icpProfile}/batch-match', [IcpProfileController::class, 'batchMatch'])->middleware('permission:leads.edit');

    // Revenue Intelligence — Revenue Rules
    Route::get('revenue-rules', [RevenueRuleController::class, 'index']);
    Route::post('revenue-rules', [RevenueRuleController::class, 'store'])->middleware('permission:leads.edit');
    Route::put('revenue-rules/{revenueRule}', [RevenueRuleController::class, 'update'])->middleware('permission:leads.edit');
    Route::delete('revenue-rules/{revenueRule}', [RevenueRuleController::class, 'destroy'])->middleware('permission:leads.edit');

    // Revenue Intelligence — Analytics
    Route::get('analytics/pipeline-quality', [AnalyticsController::class, 'pipelineQuality'])->middleware('permission:leads.view');
    Route::get('analytics/source-quality', [AnalyticsController::class, 'sourceQuality'])->middleware('permission:leads.view');

    // Lark Integration
    Route::prefix('lark')->group(function () {
        Route::get('config', [LarkController::class, 'getConfig']);
        Route::post('config', [LarkController::class, 'saveConfig'])->middleware('permission:integrations.manage');
        Route::post('test-connection', [LarkController::class, 'testConnection'])->middleware('permission:integrations.manage');
        Route::post('toggle-module', [LarkController::class, 'toggleModule'])->middleware('permission:integrations.manage');
        Route::post('register-app/start', [LarkController::class, 'startAppRegistration'])->middleware('permission:integrations.manage');
        Route::post('register-app/poll', [LarkController::class, 'pollAppRegistration'])->middleware('permission:integrations.manage');
        Route::get('status', [LarkController::class, 'getStatus']);
        Route::get('sync-history', [LarkController::class, 'getSyncHistory'])->middleware('permission:audit.view');
        Route::get('event-log', [LarkController::class, 'getEventLog'])->middleware('permission:audit.view');
        Route::get('base/tables', [LarkController::class, 'listBaseTables'])->middleware('permission:integrations.manage');
        Route::get('base/fields', [LarkController::class, 'listBaseFields'])->middleware('permission:integrations.manage');
        Route::get('base/records/preview', [LarkController::class, 'previewBaseRecords'])->middleware('permission:integrations.manage');
        
        // Advanced Mapping Routes
        Route::get('base/mappings', [LarkController::class, 'getBaseMappings'])->middleware('permission:integrations.manage');
        Route::post('base/mappings', [LarkController::class, 'saveBaseMapping'])->middleware('permission:integrations.manage');
        Route::post('base/mappings/{baseTable}/sync', [LarkController::class, 'syncBaseMapping'])->middleware('permission:integrations.manage');
        Route::delete('base/mappings/{baseTable}', [LarkController::class, 'deleteBaseMapping'])->middleware('permission:integrations.manage');

        // Meeting Summary Output Mappings
        Route::get('meeting-summary/mapping', [LarkController::class, 'getMeetingSummaryMapping'])->middleware('permission:integrations.manage');
        Route::post('meeting-summary/mapping', [LarkController::class, 'saveMeetingSummaryMapping'])->middleware('permission:integrations.manage');
        Route::post('meeting-summary/mapping/test', [LarkController::class, 'testMeetingSummaryMapping'])->middleware('permission:integrations.manage');
    });
});

// ── SaaS Platform Admin Console (Superadmin Only) ──
Route::prefix('platform')->middleware(['auth:sanctum', 'superadmin'])->group(function () {
    Route::get('metrics', [\App\Http\Controllers\Api\PlatformAdminController::class, 'metrics']);
    Route::get('tenants', [\App\Http\Controllers\Api\PlatformAdminController::class, 'indexTenants']);
    Route::post('tenants', [\App\Http\Controllers\Api\PlatformAdminController::class, 'storeTenant']);
    Route::get('tenants/{id}', [\App\Http\Controllers\Api\PlatformAdminController::class, 'showTenant']);
    Route::put('tenants/{id}', [\App\Http\Controllers\Api\PlatformAdminController::class, 'updateTenant']);
    Route::patch('tenants/{id}/toggle-status', [\App\Http\Controllers\Api\PlatformAdminController::class, 'toggleStatus']);
    Route::post('tenants/{id}/impersonate', [\App\Http\Controllers\Api\PlatformAdminController::class, 'impersonate']);

    // Extended Control Plane modules
    Route::get('infrastructure', [\App\Http\Controllers\Api\PlatformAdminController::class, 'infrastructure']);
    Route::post('infrastructure/retry-job/{id}', [\App\Http\Controllers\Api\PlatformAdminController::class, 'retryFailedJob']);
    Route::post('infrastructure/retry-all-jobs', [\App\Http\Controllers\Api\PlatformAdminController::class, 'retryAllFailedJobs']);
    Route::delete('infrastructure/failed-jobs/{id}', [\App\Http\Controllers\Api\PlatformAdminController::class, 'deleteFailedJob']);
    Route::post('infrastructure/purge-failed-jobs', [\App\Http\Controllers\Api\PlatformAdminController::class, 'purgeFailedJobs']);
    Route::post('infrastructure/reset-semantic-cache', [\App\Http\Controllers\Api\PlatformAdminController::class, 'resetSemanticCacheStats']);
    Route::get('feature-flags', [\App\Http\Controllers\Api\PlatformAdminController::class, 'featureFlags']);
    Route::put('tenants/{id}/features', [\App\Http\Controllers\Api\PlatformAdminController::class, 'updateTenantFeatures']);
    Route::get('ai-telemetry', [\App\Http\Controllers\Api\PlatformAdminController::class, 'aiTelemetry']);
    Route::prefix('ai-settings')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\AiSettingsController::class, 'index']);
        Route::post('providers', [\App\Http\Controllers\Api\AiSettingsController::class, 'storeProvider']);
        Route::put('providers/{aiProvider}', [\App\Http\Controllers\Api\AiSettingsController::class, 'updateProvider']);
        Route::delete('providers/{aiProvider}', [\App\Http\Controllers\Api\AiSettingsController::class, 'destroyProvider']);
        Route::post('providers/{aiProvider}/test', [\App\Http\Controllers\Api\AiSettingsController::class, 'testProvider']);
        Route::post('providers/{aiProvider}/reveal-key', [\App\Http\Controllers\Api\AiSettingsController::class, 'revealKey']);
        Route::post('providers/{aiProvider}/models', [\App\Http\Controllers\Api\AiSettingsController::class, 'storeModel']);
        Route::put('providers/{aiProvider}/models/{model}', [\App\Http\Controllers\Api\AiSettingsController::class, 'updateModel']);
        Route::delete('providers/{aiProvider}/models/{model}', [\App\Http\Controllers\Api\AiSettingsController::class, 'destroyModel']);
        Route::get('providers/{aiProvider}/available-models', [\App\Http\Controllers\Api\AiSettingsController::class, 'discoverModels']);
        Route::put('feature-routes/{featureName}', [\App\Http\Controllers\Api\AiSettingsController::class, 'saveFeatureRoutes']);
    });
    // Plans & Packaging Management
    Route::get('plans', [\App\Http\Controllers\Api\PlatformAdminController::class, 'plans']);
    Route::post('plans', [\App\Http\Controllers\Api\PlatformAdminController::class, 'storePlan']);
    Route::put('plans/{id}', [\App\Http\Controllers\Api\PlatformAdminController::class, 'updatePlan']);
    Route::delete('plans/{id}', [\App\Http\Controllers\Api\PlatformAdminController::class, 'destroyPlan']);

    // Tenant 360° Management Console Endpoints
    Route::get('tenants/{id}/deep', [\App\Http\Controllers\Api\PlatformAdminController::class, 'tenantDeep']);
    Route::post('tenants/{id}/users/{userId}/reset-password', [\App\Http\Controllers\Api\PlatformAdminController::class, 'resetTenantUserPassword']);
    Route::post('tenants/{id}/users/{userId}/toggle-active', [\App\Http\Controllers\Api\PlatformAdminController::class, 'toggleTenantUserActive']);
    Route::patch('tenants/{id}/subscription', [\App\Http\Controllers\Api\PlatformAdminController::class, 'updateTenantSubscription']);
    Route::get('tenants/{id}/export', [\App\Http\Controllers\Api\PlatformAdminController::class, 'exportTenantData']);

    Route::get('audit-logs', [\App\Http\Controllers\Api\PlatformAdminController::class, 'platformAuditLogs']);
    Route::get('diagnostics', [\App\Http\Controllers\Api\PlatformAdminController::class, 'diagnostics']);
    Route::post('tenants/{id}/flush-cache', [\App\Http\Controllers\Api\PlatformAdminController::class, 'flushTenantCache']);

    // Enterprise SSO Federation Routes (Sprint 4)
    Route::get('tenants/{id}/sso-config', [\App\Http\Controllers\Api\EnterpriseSsoController::class, 'getConfig']);
    Route::post('tenants/{id}/sso-config', [\App\Http\Controllers\Api\EnterpriseSsoController::class, 'saveConfig']);
    Route::post('tenants/{id}/sso-config/test', [\App\Http\Controllers\Api\EnterpriseSsoController::class, 'testConnection']);
});

// ── Enterprise SSO Auth Routes (Public) ──
Route::get('auth/sso/{tenantSlug}/{provider}/login', [\App\Http\Controllers\Api\EnterpriseSsoController::class, 'getLoginUrl']);

// ── Webhooks (Public) ──
Route::prefix('webhooks')->group(function () {
    Route::post('lark', [LarkController::class, 'handleWebhook']);
    Route::post('digital-signature/{provider}', [\App\Http\Controllers\Api\DigitalSignatureController::class, 'handleWebhook']);
    Route::post('mekari-sign', [\App\Http\Controllers\Api\FinanceHubController::class, 'handleMekariWebhook']);
});


