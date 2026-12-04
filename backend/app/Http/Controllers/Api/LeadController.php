<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Lead\BulkImportLeadsRequest;
use App\Http\Requests\Lead\StoreLeadRequest;
use App\Http\Requests\LeadActivity\StoreLeadActivityRequest;
use App\Http\Requests\LeadActivity\UpdateLeadActivityRequest;
use App\Http\Requests\Lead\UpdateLeadRequest;
use App\Jobs\EnrichLeadContactsJob;
use App\Jobs\RunLeadIntelligenceJob;
use App\Jobs\ScoreLeadJob;
use App\Models\FunnelStage;
use App\Models\Lead;
use App\Models\LeadBantcQuestionGuide;
use App\Models\LeadChannelType;
use App\Models\LeadContact;
use App\Models\LeadOutcome;
use App\Models\LeadSourceType;
use App\Models\User;
use App\Services\AuditService;
use App\Services\DeduplicationService;
use App\Services\Lead\HumanVerificationWorkflowService;
use App\Services\Lead\LeadAIAnalysisService;
use App\Services\Lead\LeadDiscoveryService;
use App\Services\Lead\LeadProductMatchingService;
use App\Services\Lead\LeadQualificationService;
use App\Services\Lead\LeadScoringService;
use App\Services\LeadBantcQuestionGenerationService;
use App\Services\Revenue\ConversionPredictionService;
use App\Services\Revenue\ICPMatchingService;
use App\Services\Revenue\PrescriptiveEngineService;
use App\Services\Revenue\RevenueIntelligenceAnalysisService;
use App\Services\Revenue\RevenueRuleEngineService;
use App\Services\Sales\LeadEvaluationService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LeadController extends Controller
{
    public function __construct(
        private readonly DeduplicationService $dedup,
        private readonly LeadDiscoveryService $discovery,
    ) {}

    /**
     * Shared filter set for the leads list and CSV export — keeps them from
     * silently drifting apart (export used to only understand 3 of these).
     */
    private function applyLeadFilters($query, Request $request): void
    {
        if ($request->get('industry_id') === 'unassigned') {
            $query->whereNull('industry_id');
        } elseif ($request->filled('industry_id')) {
            $query->where('industry_id', $request->industry_id);
        }
        if ($request->filled('funnel_stage_id')) {
            $query->where('funnel_stage_id', $request->funnel_stage_id);
        }
        if ($request->get('pipeline_status') === 'active') {
            $query->whereHas('funnelStage', fn ($stageQuery) => $stageQuery->whereNotIn('name', ['Won', 'Lost']));
        }
        if ($request->filled('funnel_min_sequence')) {
            $minimumSequence = (int) $request->funnel_min_sequence;
            $query->whereHas('funnelStage', fn ($stageQuery) => $stageQuery
                ->where('sequence', '>=', $minimumSequence)
                ->where('name', '!=', 'Nurture / Hold'));
        }
        if ($request->filled('qualification_status')) {
            if ($request->qualification_status === 'unassessed') {
                $query->where(function ($q) {
                    $q->whereNull('qualification_status')
                        ->orWhere('qualification_status', 'pending')
                        ->orWhereNull('lead_score');
                })->whereNotIn('qualification_status', ['not_eligible', 'disqualified']);
            } else {
                $query->where('qualification_status', $request->qualification_status);
            }
        }
        if ($request->get('product_id') === 'unassigned') {
            $query->whereNull('product_id')
                ->whereDoesntHave('outcomes', fn ($outcomeQuery) => $outcomeQuery->whereNotNull('product_id'));
        } elseif ($request->filled('product_id')) {
            $productId = $request->product_id;
            $query->where(function ($productQuery) use ($productId) {
                $productQuery
                    ->where('product_id', $productId)
                    ->orWhereHas('outcomes', fn ($outcomeQuery) => $outcomeQuery->where('product_id', $productId));
            });
        }
        if ($request->filled('territory_id')) {
            $query->where('territory_id', $request->territory_id);
        }
        if ($request->get('duplicate_status') === 'duplicates') {
            $query->where('duplicate_status', '!=', 'new');
        } elseif ($request->filled('duplicate_status')) {
            $query->where('duplicate_status', $request->duplicate_status);
        }
        $roleFieldMap = [
            'owner_id' => 'sales',
            'presales_owner_id' => 'presales',
            'am_owner_id' => 'account_manager',
            'csm_owner_id' => 'csm',
        ];

        foreach ($roleFieldMap as $ownerField => $roleType) {
            if ($request->filled($ownerField)) {
                $val = $request->$ownerField;
                if ($val === 'unassigned') {
                    $query->where(function ($q) use ($ownerField, $roleType) {
                        $q->whereNull($ownerField)
                            ->whereDoesntHave('roleAssignments', function ($rq) use ($roleType) {
                                $rq->where('role_type', $roleType)
                                   ->where('assignment_status', 'active');
                            });
                    });
                } else {
                    $ids = is_array($val) ? $val : array_map('trim', explode(',', $val));
                    $query->where(function ($q) use ($ownerField, $ids, $roleType) {
                        $q->whereIn($ownerField, $ids)
                            ->orWhereHas('roleAssignments', function ($rq) use ($ids, $roleType) {
                                $rq->where('role_type', $roleType)
                                   ->whereIn('user_id', $ids)
                                   ->where('assignment_status', 'active');
                            });
                    });
                }
            }
        }
        if ($request->filled('source_type')) {
            $query->whereHas('sources', fn ($sourceQuery) => $sourceQuery->where('source_type', $request->source_type));
        }
        if ($request->filled('channel_type_id')) {
            $query->whereHas('sources', fn ($sourceQuery) => $sourceQuery->where('channel_type_id', (int) $request->channel_type_id));
        }
        if ($request->filled('min_score')) {
            $query->where('lead_score', '>=', (int) $request->min_score);
        }
        if ($request->filled('max_score')) {
            $query->where('lead_score', '<=', (int) $request->max_score);
        }
        if ($request->filled('grade')) {
            $grade = strtolower($request->grade);
            if ($grade === 'hot' || $grade === 'a') {
                $query->where('lead_score', '>=', 80);
            } elseif ($grade === 'warm' || $grade === 'b') {
                $query->whereBetween('lead_score', [60, 79]);
            } elseif ($grade === 'cold' || $grade === 'c') {
                $query->where('lead_score', '<', 60)->whereNotNull('lead_score');
            } elseif ($grade === 'unscored' || $grade === 'none' || $grade === 'unassessed') {
                $query->whereNull('lead_score');
            }
        }
        if ($request->get('filter') === 'prospects') {
            $query->whereIn('qualification_status', ['eligible', 'potential']);
        }
        if ($request->filled('outcome')) {
            $query->whereHas('outcomes', fn ($outcomeQuery) => $outcomeQuery->where('outcome', $request->outcome));
        }
        if ($request->filled('closed_from') || $request->filled('closed_to')) {
            $query->whereHas('outcomes', function ($outcomeQuery) use ($request) {
                if ($request->filled('outcome')) {
                    $outcomeQuery->where('outcome', $request->outcome);
                }
                if ($request->filled('closed_from')) {
                    $outcomeQuery->whereDate('closed_at', '>=', $request->date('closed_from')->toDateString());
                }
                if ($request->filled('closed_to')) {
                    $outcomeQuery->whereDate('closed_at', '<=', $request->date('closed_to')->toDateString());
                }
            });
        }
        if ($request->filled('parent_lead_id')) {
            if ($request->parent_lead_id === 'standalone') {
                $query->whereNull('parent_lead_id');
            } else {
                $query->where('parent_lead_id', $request->parent_lead_id);
            }
        }
        if ($request->filled('search')) {
            $s = '%'.$request->search.'%';
            $query->where(function ($q) use ($s) {
                $q->where('company_name', 'ilike', $s)
                    ->orWhere('brand', 'ilike', $s)
                    ->orWhere('address', 'ilike', $s)
                    ->orWhere('email', 'ilike', $s)
                    ->orWhere('phone', 'ilike', $s);
            });
        }
    }

    /** GET /api/leads */
    public function index(Request $request): JsonResponse
    {
        $query = Lead::visibleTo($request->user())
            ->with([
                'industry', 'subIndustry', 'businessCategory', 'funnelStage',
                'owner', 'presalesOwner', 'amOwner', 'csmOwner',
                'territory', 'product', 'sources.channelType',
                'parentLead:id,company_name',
                'contacts' => fn ($q) => $q->orderByDesc('is_primary')->orderBy('id'),
            ]);

        // Filters
        $this->applyLeadFilters($query, $request);

        // Sorting
        $sortField = $request->get('sort', 'created_at');
        $sortDir = strtolower($request->get('dir', 'desc')) === 'asc' ? 'asc' : 'desc';

        switch ($sortField) {
            case 'company':
            case 'company_name':
                $query->orderBy('leads.company_name', $sortDir);
                break;
            case 'industry':
                $query->leftJoin('industries', 'industries.id', '=', 'leads.industry_id')
                    ->orderBy('industries.name', $sortDir)
                    ->select('leads.*');
                break;
            case 'location':
            case 'address':
                $query->orderBy('leads.address', $sortDir);
                break;
            case 'score':
            case 'lead_score':
                $query->orderBy('leads.lead_score', $sortDir);
                break;
            case 'qualification':
            case 'qualification_status':
                $query->orderBy('leads.qualification_status', $sortDir);
                break;
            case 'owner':
                $query->leftJoin('users as lead_owners', 'lead_owners.id', '=', 'leads.owner_id')
                    ->orderBy('lead_owners.name', $sortDir)
                    ->select('leads.*');
                break;
            case 'stage':
                $query->leftJoin('funnel_stages', 'funnel_stages.id', '=', 'leads.funnel_stage_id')
                    ->orderBy('funnel_stages.sequence', $sortDir)
                    ->select('leads.*');
                break;
            case 'created_at':
            default:
                $query->orderBy('leads.created_at', $sortDir);
                break;
        }

        $leads = $query->paginate($request->get('per_page', 25));

        return response()->json($leads);
    }

    /**
     * Leads grouped by industry, for the "Leads by Industry" browsing page —
     * one row per active industry that has at least one lead, plus a synthetic
     * "Un-Identified" bucket for leads with no industry_id set.
     */
    public function industrySummary(Request $request): JsonResponse
    {
        $base = Lead::visibleTo($request->user());

        $counts = (clone $base)
            ->select('industry_id', DB::raw('count(*) as total'))
            ->whereNotNull('industry_id')
            ->groupBy('industry_id')
            ->with('industry:id,name')
            ->get()
            ->filter(fn ($row) => $row->industry !== null)
            ->map(fn ($row) => [
                'industry_id' => $row->industry_id,
                'name' => $row->industry->name,
                'count' => $row->total,
            ])
            ->sortBy('name')
            ->values();

        $unidentifiedCount = (clone $base)->whereNull('industry_id')->count();

        return response()->json([
            'data' => [
                ...$counts,
                [
                    'industry_id' => null,
                    'name' => 'Un-Identified',
                    'count' => $unidentifiedCount,
                ],
            ],
        ]);
    }

    public function assignableUsers(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = User::query()
            ->with('role:id,name,display_name')
            ->where('is_active', true)
            ->orderBy('name');

        if ($user && ! $user->isSuperAdmin()) {
            $query->whereIn('id', $user->hierarchyUserIds());
        }

        return response()->json([
            'data' => $query->get(['id', 'name', 'email', 'role_id']),
        ]);
    }

    public function show(Lead $lead): JsonResponse
    {
        if (! Lead::visibleTo(request()->user())->whereKey($lead->id)->exists()) {
            abort(403);
        }

        $lead->load([
            'industry', 'subIndustry', 'businessCategory', 'funnelStage', 'owner', 'presalesOwner', 'amOwner', 'csmOwner',
            'territory', 'product', 'contacts.contactSource',
            'sources.channelType', 'funnelHistory.fromStage', 'funnelHistory.toStage',
            'funnelHistory.movedBy', 'creator',
            'scores', 'qualifications', 'productMatches', 'aiAnalyses',
            'activities', 'meetings', 'transcripts', 'aiEvaluations', 'followUps',
            'outcomes.product',
            'qualificationWorkflowReviews.workflow.stages',
            'qualificationWorkflowReviews.requester',
            'qualificationWorkflowReviews.reviewer',
            'bantcQuestionGuide',
            'parentLead:id,company_name',
            'subsidiaries:id,company_name,address,qualification_status,lead_score',
            'discoveryRecord',
            'officeLocations',
        ]);

        return response()->json(['data' => $lead]);
    }

    public function getBantcQuestions(Lead $lead): JsonResponse
    {
        if (! Lead::visibleTo(request()->user())->whereKey($lead->id)->exists()) {
            abort(403);
        }

        $guide = $lead->bantcQuestionGuide;

        return response()->json([
            'data' => [
                'questions' => $guide?->questions ?? [],
                'ai_generated' => $guide?->ai_generated ?? false,
                'ai_model' => $guide?->ai_model ?? null,
                'updated_at' => $guide?->updated_at?->toIso8601String(),
                // A draft left by the screening pipeline, still awaiting review.
                'draft_questions' => $guide?->draft_questions,
                'draft_ai_model' => $guide?->draft_ai_model,
                'draft_generated_at' => $guide?->draft_generated_at?->toIso8601String(),
            ],
        ]);
    }

    public function generateBantcQuestions(Request $request, Lead $lead): JsonResponse
    {
        // Generating a draft is gated by the route's permission:leads.edit and the
        // visibility check below — the same bar as saving one. It used to be
        // superadmin-only while saving was not, so a sales rep saw the Generate
        // button, clicked it, and got a 403 on the feature meant for them.
        if (! Lead::visibleTo($request->user())->whereKey($lead->id)->exists()) {
            abort(403);
        }

        $result = app(LeadBantcQuestionGenerationService::class)->generate($lead);

        if (! $result['success']) {
            return response()->json(['error' => $result['error']], 422);
        }

        AuditService::log(
            'ai_lead_bantc_questions_generated',
            'leads',
            $lead,
            null,
            ['ai_model' => $result['ai_model'], 'count' => count($result['questions'])],
        );

        return response()->json([
            'data' => $result['questions'],
            'ai_model' => $result['ai_model'],
        ]);
    }

    public function saveBantcQuestions(Request $request, Lead $lead): JsonResponse
    {
        if (! Lead::visibleTo($request->user())->whereKey($lead->id)->exists()) {
            abort(403);
        }

        $validated = $request->validate([
            'questions' => 'required|array',
            'questions.*.id' => 'required|string|max:64',
            'questions.*.text' => 'required|string|max:1000',
            'questions.*.category' => 'required|string|max:100',
            'questions.*.order' => 'required|integer|min:1',
            'ai_generated' => 'boolean',
            'ai_model' => 'nullable|string|max:200',
        ]);

        $guide = LeadBantcQuestionGuide::updateOrCreate(
            ['lead_id' => $lead->id],
            [
                'questions' => $validated['questions'],
                'ai_generated' => $validated['ai_generated'] ?? false,
                'ai_model' => $validated['ai_model'] ?? null,
                'updated_by' => $request->user()?->id,
                // Saving IS the review, so the pending draft is spent.
                'draft_questions' => null,
                'draft_ai_model' => null,
                'draft_generated_at' => null,
            ],
        );

        AuditService::logUpdated('lead_bantc_question_guides', $guide, []);

        return response()->json([
            'data' => [
                'questions' => $guide->questions,
                'ai_generated' => $guide->ai_generated,
                'ai_model' => $guide->ai_model,
                'updated_at' => $guide->updated_at?->toIso8601String(),
            ],
        ]);
    }

    /** POST /api/leads */
    public function store(StoreLeadRequest $request): JsonResponse
    {
        $data = $request->validated();
        $sourceType = $data['source_type'] ?? 'manual';
        $channelTypeId = $data['channel_type_id'] ?? null;
        $officeLocations = $data['office_locations'] ?? null;
        $aiProfilingOutputId = isset($data['ai_profiling_output_id']) ? (int) $data['ai_profiling_output_id'] : null;
        unset($data['source_type'], $data['channel_type_id'], $data['office_locations'], $data['ai_profiling_output_id']);

        // Extract website domain for dedup
        if (! empty($data['website'])) {
            $data['website_domain'] = parse_url($data['website'], PHP_URL_HOST);
        }

        $data['created_by'] = $request->user()?->id;
        $data['tenant_id'] = $request->user()?->tenant_id;

        // Auto-assign owner to the user who creates it
        $data['owner_id'] = $request->user()?->id;

        // Auto-assign to first funnel stage ("New Lead") when none is provided
        if (empty($data['funnel_stage_id'])) {
            $firstStage = FunnelStage::orderBy('sequence')->first();
            if ($firstStage) {
                $data['funnel_stage_id'] = $firstStage->id;
            }
        }

        // Synchronous dedup check before creation
        $dedupResult = $this->dedup->check($data);
        if ($dedupResult->status === 'exact_duplicate') {
            return response()->json([
                'message' => 'Exact duplicate detected',
                'duplicate' => $dedupResult->toArray(),
            ], 409);
        }

        $data['duplicate_status'] = $dedupResult->status;
        $data['duplicate_of_id'] = $dedupResult->matchedLeadId;

        $lead = Lead::create($data);
        $this->syncLeadSource($lead, $sourceType, $channelTypeId);

        if (! empty($data['ai_profile_json']) || ! empty($officeLocations) || $aiProfilingOutputId) {
            app(\App\Services\Lead\AiLeadProfilingService::class)->hydrateLeadFromProfile(
                $lead,
                is_array($data['ai_profile_json'] ?? null) ? $data['ai_profile_json'] : [],
                $aiProfilingOutputId,
                $request->user()?->id,
                false,
                is_array($officeLocations) ? $officeLocations : null
            );
        }

        AuditService::logCreated('leads', $lead);

        // Commercial Team assignment: Auto assign as 'sales' (Sales / BD Executive)
        $creator = $request->user();
        if ($creator) {
            \App\Models\LeadRoleAssignment::create([
                'lead_id' => $lead->id,
                'user_id' => $creator->id,
                'role_type' => 'sales',
                'assigned_by' => $creator->id,
                'assigned_at' => now(),
                'assignment_status' => 'active',
            ]);

            // Ensure owner_id is set
            if (empty($lead->owner_id)) {
                $lead->update(['owner_id' => $creator->id]);
            }
        }

        // Trigger the new Enrichment Service
        app(\App\Services\Enrichment\LeadEnrichmentTriggerService::class)->trigger($lead, 'manual_creation');

        // Note: the full Pre-Meeting AI pipeline (enrichment, verification,
        // strategy, ICP matching, scoring, qualification, analysis, product
        // matching, BANTC questions) is dispatched from inside EnrichLeadJob via
        // RunLeadAiPipelineJob — see PreMeetingAiScreeningOrchestratorService.

        return response()->json([
            'data' => $lead->load(['industry', 'funnelStage', 'sources.channelType']),
            'duplicate' => $dedupResult->toArray(),
        ], 201);
    }








    /** PUT /api/leads/{lead} */
    public function update(UpdateLeadRequest $request, Lead $lead): JsonResponse
    {
        if (! Lead::visibleTo($request->user())->whereKey($lead->id)->exists()) {
            abort(403);
        }

        $original = $lead->getAttributes();

        $data = $request->validated();
        $sourceType = $data['source_type'] ?? null;
        $channelTypeId = $data['channel_type_id'] ?? null;
        $officeLocations = $data['office_locations'] ?? null;
        $aiProfilingOutputId = isset($data['ai_profiling_output_id']) ? (int) $data['ai_profiling_output_id'] : null;
        unset($data['source_type'], $data['channel_type_id'], $data['office_locations'], $data['ai_profiling_output_id']);

        if (isset($data['website'])) {
            $data['website_domain'] = parse_url($data['website'], PHP_URL_HOST);
        }

        if (
            isset($data['funnel_stage_id']) &&
            $data['funnel_stage_id'] != $lead->funnel_stage_id
        ) {
            $this->ensureLeadReadyForPipeline($request, $lead);
        }

        // One transaction for the whole save.
        //
        // Without it these four writes were independent: the lead was committed first,
        // and a failure in any later step — a unique violation while syncing the source
        // row, an audit insert that could not complete — surfaced as an error while the
        // edit had already been stored. The user saw "Another record already uses this
        // …", reopened the lead, and found their change applied after all. An error that
        // is wrong about whether anything was saved is worse than no error, because it
        // teaches people to distrust every message the system shows them.
        //
        // Now the save either happens completely or not at all, which is also what the
        // 500 copy in ApiErrorTranslator promises.
        DB::transaction(function () use ($request, $lead, $data, $original, $sourceType, $channelTypeId, $officeLocations, $aiProfilingOutputId) {
            if (isset($data['funnel_stage_id']) && $data['funnel_stage_id'] != $lead->funnel_stage_id) {
                $lead->funnelHistory()->create([
                    'from_stage_id' => $lead->funnel_stage_id,
                    'to_stage_id' => $data['funnel_stage_id'],
                    'moved_by' => $request->user()?->id,
                ]);
            }

            $lead->update($data);
            $this->syncLeadSource($lead, $sourceType, $channelTypeId);

            if (! empty($data['ai_profile_json']) || ! empty($officeLocations) || $aiProfilingOutputId) {
                app(\App\Services\Lead\AiLeadProfilingService::class)->hydrateLeadFromProfile(
                    $lead,
                    is_array($data['ai_profile_json'] ?? null) ? $data['ai_profile_json'] : (is_array($lead->ai_profile_json) ? $lead->ai_profile_json : []),
                    $aiProfilingOutputId,
                    $request->user()?->id,
                    false,
                    is_array($officeLocations) ? $officeLocations : null
                );
            }

            AuditService::logUpdated('leads', $lead, $original);
        });

        return response()->json(['data' => $lead->fresh(['industry', 'funnelStage', 'sources.channelType', 'officeLocations'])]);
    }

    public function claim(Request $request, Lead $lead): JsonResponse
    {
        if (! Lead::visibleTo($request->user())->whereKey($lead->id)->exists()) {
            abort(403);
        }

        if ($lead->owner_id) {
            return response()->json(['message' => 'Lead is already assigned.'], 422);
        }

        $original = $lead->getAttributes();
        $claimer = $request->user();
        
        if ($claimer) {
            $lead->update(['owner_id' => $claimer->id]);

            $existingRole = \App\Models\LeadRoleAssignment::where('lead_id', $lead->id)
                ->where('user_id', $claimer->id)
                ->first();
            
            if (!$existingRole) {
                \App\Models\LeadRoleAssignment::create([
                    'lead_id' => $lead->id,
                    'user_id' => $claimer->id,
                    'role_type' => 'sales',
                    'assigned_by' => $claimer->id,
                    'assigned_at' => now(),
                    'assignment_status' => 'active',
                ]);
            } elseif ($existingRole->role_type !== 'sales') {
                $existingRole->update(['role_type' => 'sales']);
            }
        }

        AuditService::log(
            'lead_claimed',
            'leads',
            $lead,
            ['owner_id' => $original['owner_id'] ?? null],
            ['owner_id' => $lead->owner_id],
        );

        return response()->json([
            'data' => $lead->fresh(['industry', 'funnelStage', 'owner', 'sources.channelType']),
        ]);
    }

    public function assign(Request $request, Lead $lead): JsonResponse
    {
        if (! Lead::visibleTo($request->user())->whereKey($lead->id)->exists()) {
            abort(403);
        }

        $data = $request->validate([
            'owner_id' => 'nullable|exists:users,id',
        ]);

        $ownerId = $data['owner_id'] ?? null;

        if ($ownerId) {
            $assignableIds = $request->user()?->isSuperAdmin()
                ? User::where('is_active', true)->pluck('id')->all()
                : $request->user()?->hierarchyUserIds() ?? [];

            if (! in_array((int) $ownerId, $assignableIds, true)) {
                return response()->json(['message' => 'Selected owner is outside your assignable team.'], 422);
            }
        }

        $original = $lead->getAttributes();
        $lead->update(['owner_id' => $ownerId]);

        AuditService::log(
            'lead_assigned',
            'leads',
            $lead,
            ['owner_id' => $original['owner_id'] ?? null],
            ['owner_id' => $lead->owner_id],
        );

        return response()->json([
            'data' => $lead->fresh(['industry', 'funnelStage', 'owner', 'sources.channelType']),
        ]);
    }

    private function syncLeadSource(Lead $lead, ?string $sourceType, ?int $channelTypeId = null): void
    {
        if (! $sourceType && ! $channelTypeId) {
            return;
        }

        $channel = $channelTypeId ? LeadChannelType::with('sourceType')->find($channelTypeId) : null;
        $sourceType = $channel?->sourceType?->slug
            ?? LeadSourceType::where('slug', $sourceType)->value('slug')
            ?? 'other';

        $payload = [
            'source_type' => $sourceType,
            'channel_type_id' => $channel?->id,
            'confidence' => 'medium',
            'last_verified_at' => now()->toDateString(),
        ];

        // lead_sources carries a unique index on
        // (lead_id, source_type, COALESCE(source_ref, '')). This used to always update
        // whichever row happened to be first, so re-pointing that row at a source_type
        // another row already held collided with the index — and the save failed with a
        // duplicate-key error naming a field ("Sources Identity") that appears on no
        // form. Prefer the row that already holds the target type; only then fall back
        // to the primary row, which by definition cannot now collide.
        $existing = $lead->sources()->where('source_type', $sourceType)->first();

        if ($existing) {
            $existing->update($payload);

            return;
        }

        $primary = $lead->sources()->orderBy('id')->first();

        if ($primary) {
            $primary->update($payload);

            return;
        }

        $lead->sources()->create($payload);
    }


    /** POST /api/leads/{lead}/push-to-funnel */
    public function pushToFunnel(Request $request, Lead $lead): JsonResponse
    {
        $data = $request->validate([
            'funnel_stage_id' => 'required|exists:funnel_stages,id',
        ]);

        $this->ensureLeadReadyForPipeline($request, $lead);

        $lead->funnelHistory()->create([
            'from_stage_id' => $lead->funnel_stage_id,
            'to_stage_id' => $data['funnel_stage_id'],
            'moved_by' => $request->user()?->id,
        ]);

        $lead->update(['funnel_stage_id' => $data['funnel_stage_id']]);

        AuditService::log('funnel_push', 'leads', $lead, null, $data);

        return response()->json(['data' => $lead->fresh('funnelStage')]);
    }

    /** POST /api/leads/{lead}/rescore */
    public function rescore(Request $request, Lead $lead): JsonResponse
    {
        abort_unless($request->user()->isSuperAdmin(), 403, 'Unauthorized. Superadmin only.');

        // Run scoring synchronously — no dedicated queue worker in this deployment.
        // ScoreLeadJob is preserved for background use; manual rescore executes inline.
        try {
            $lead->update(['ai_processing_status' => 'processing']);
            
            // 1. Scoring
            $service = app(LeadScoringService::class);
            $result = $service->scoreLead($lead);
            
            // 2. ICP Match
            $icpResult = app(ICPMatchingService::class)->matchLead($lead);
            AuditService::log('icp_match', 'leads', $lead, null, $icpResult);
            
            // 3. Qualification
            $qualResult = app(LeadQualificationService::class)->qualifyLead($lead, useAi: true);
            // Ambiguous ("need_review") cases used to route through the Human
            // Verification Queue (decommissioned 2026-09-12; see markEligible()).
            AuditService::log('qualify', 'leads', $lead, $lead->toArray(), [
                'qualified' => $qualResult->qualified,
                'business_type' => $qualResult->business_type,
            ]);

            $lead->update(['ai_processing_status' => 'completed']);

            AuditService::log('rescore', 'leads', $lead, null, [
                'score' => $result->score,
                'grade' => $result->grade,
            ]);

            return response()->json([
                'message' => 'Lead rescored, ICP matched, and qualified successfully',
                'data' => $result,
            ]);
        } catch (\Throwable $e) {
            $lead->update(['ai_processing_status' => 'failed']);

            return response()->json(['message' => 'Scoring failed: '.$e->getMessage()], 500);
        }
    }



    /** POST /api/leads/{lead}/contacts/{contact}/set-primary */
    public function setPrimaryContact(Lead $lead, LeadContact $contact): JsonResponse
    {
        if ($contact->lead_id !== $lead->id) {
            abort(403);
        }

        $lead->contacts()->update(['is_primary' => false]);
        $contact->update(['is_primary' => true]);

        return response()->json(['message' => 'Primary contact updated', 'data' => $contact]);
    }

    /** POST /api/leads/{lead}/contacts */
    public function addContact(Request $request, Lead $lead): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string',
            'title' => 'nullable|string',
            'email' => 'nullable|email',
            'phone' => 'nullable|string',
            'linkedin_url' => 'nullable|string|max:500',
        ]);

        if (! empty($data['linkedin_url'])) {
            $data['linkedin_url'] = $this->normalizeLinkedinUrl($data['linkedin_url']);
        }

        $data['source'] = 'manual';
        $data['confidence'] = 'high';
        $data['confidence_score'] = 100;

        $contact = $lead->contacts()->create($data);

        return response()->json(['data' => $contact], 201);
    }

    /** PUT /api/leads/{lead}/contacts/{contact} */
    public function updateContact(Request $request, Lead $lead, LeadContact $contact): JsonResponse
    {
        if ($contact->lead_id !== $lead->id) {
            abort(403);
        }

        $data = $request->validate([
            'name' => 'sometimes|string',
            'title' => 'nullable|string',
            'email' => 'nullable|email',
            'phone' => 'nullable|string',
            'linkedin_url' => 'nullable|string|max:500',
        ]);

        if (array_key_exists('linkedin_url', $data) && ! empty($data['linkedin_url'])) {
            $data['linkedin_url'] = $this->normalizeLinkedinUrl($data['linkedin_url']);
        }

        // If manual update happens, we mark the confidence as explicitly upgraded
        $data['source'] = 'manual';
        $data['confidence'] = 'high';
        $data['confidence_score'] = 100;

        $contact->update($data);

        return response()->json(['data' => $contact]);
    }

    private function normalizeLinkedinUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }

        if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
            return $url;
        }

        if (str_starts_with($url, 'linkedin.com') || str_starts_with($url, 'www.linkedin.com')) {
            return 'https://'.$url;
        }

        return 'https://www.linkedin.com/in/'.ltrim($url, '@/');
    }

    /** POST /api/leads/discover — Map-based lead discovery */
    public function discover(Request $request): JsonResponse
    {
        $data = $request->validate([
            'lat' => 'required|numeric|between:-90,90',
            'lng' => 'required|numeric|between:-180,180',
            'radius' => 'required|integer|min:100|max:50000',
            'keyword' => 'nullable|string|max:255',
            'type' => 'nullable|string|max:100',
        ]);

        $results = $this->discovery->discoverNearby(
            $data['lat'],
            $data['lng'],
            $data['radius'],
            $data['keyword'] ?? '',
            $data['type'] ?? 'establishment',
        );

        // Run dedup check on each result
        $enrichedResults = collect($results['results'])->map(function ($place) {
            $dedupResult = $this->dedup->check($place);
            $place['dedup'] = $dedupResult->toArray();

            return $place;
        });

        return response()->json([
            'data' => $enrichedResults,
            'next_page_token' => $results['next_page_token'] ?? null,
            'error' => $results['error'] ?? null,
        ]);
    }

    /** POST /api/leads/bulk-import — Import discovered leads into database */
    public function bulkImport(BulkImportLeadsRequest $request): JsonResponse
    {
        $data = $request->validated();

        $created = [];
        $skipped = [];
        $aiMode = $data['ai_mode'] ?? 'manual';
        $createdContacts = 0;

        $defaultStageId = FunnelStage::orderBy('sequence')->value('id');

        foreach ($data['leads'] as $leadData) {
            $contacts = $leadData['contacts'] ?? [];
            $sourceType = $leadData['source_type'] ?? $data['source_type'] ?? 'csv_import';
            $channelTypeId = $leadData['channel_type_id'] ?? $data['channel_type_id'] ?? null;
            unset($leadData['contacts'], $leadData['source_type'], $leadData['channel_type_id']);

            // Domain extraction
            if (! empty($leadData['website'])) {
                $leadData['website_domain'] = parse_url($leadData['website'], PHP_URL_HOST);
            }

            // Dedup
            $dedupResult = $this->dedup->check($leadData);
            if ($dedupResult->status === 'exact_duplicate') {
                $skipped[] = [
                    'company_name' => $leadData['company_name'],
                    'reason' => "Duplicate of #{$dedupResult->matchedLeadId}",
                ];

                continue;
            }

            $leadData['territory_id'] = $leadData['territory_id'] ?? $data['territory_id'] ?? null;
            $leadData['product_id'] = $leadData['product_id'] ?? $data['product_id'] ?? null;
            $leadData['ai_mode'] = $aiMode;
            $leadData['duplicate_status'] = $dedupResult->status;
            $leadData['duplicate_of_id'] = $dedupResult->matchedLeadId;
            $leadData['created_by'] = $request->user()?->id;
            $leadData['tenant_id'] = $request->user()?->tenant_id;
            $leadData['funnel_stage_id'] = $leadData['funnel_stage_id'] ?? $defaultStageId;
            $leadData['qualification_status'] = $leadData['qualification_status'] ?? 'pending';

            $lead = Lead::create($leadData);
            $this->syncLeadSource($lead, $sourceType, $channelTypeId ? (int) $channelTypeId : null);

            foreach ($contacts as $index => $contactData) {
                if (empty($contactData['name'])) {
                    continue;
                }

                $lead->contacts()->create([
                    'name' => $contactData['name'],
                    'title' => $contactData['title'] ?? null,
                    'email' => $contactData['email'] ?? null,
                    'phone' => $contactData['phone'] ?? null,
                    'linkedin_url' => $contactData['linkedin_url'] ?? null,
                    'confidence' => $contactData['confidence'] ?? 'medium',
                    'is_primary' => (bool) ($contactData['is_primary'] ?? $index === 0),
                    'do_not_contact' => (bool) ($contactData['do_not_contact'] ?? false),
                    'source' => 'import',
                    'confidence_score' => ($contactData['confidence'] ?? 'medium') === 'high' ? 90 : 70,
                ]);
                $createdContacts++;
            }

            app(\App\Services\Enrichment\LeadEnrichmentTriggerService::class)->trigger($lead, 'import');

            $created[] = $lead;
        }

        AuditService::log('bulk_import', 'leads', null, null, [
            'created' => count($created),
            'skipped' => count($skipped),
            'contacts' => $createdContacts,
        ]);

        return response()->json([
            'created' => count($created),
            'contacts_created' => $createdContacts,
            'skipped' => $skipped,
            'leads' => collect($created)->map->only(['id', 'company_name', 'duplicate_status']),
        ], 201);
    }

    /** GET /api/leads/export — CSV or Full JSON Dataset for Multi-Sheet Excel */
    public function export(Request $request): StreamedResponse|JsonResponse
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(180);
        }

        $scope = $request->get('scope', 'filtered');
        $format = strtolower((string) $request->get('format', 'csv'));

        $requestedSheets = $this->parseExportSheets($request);

        $query = Lead::visibleTo($request->user());

        // Apply filters only if scope is not 'all'
        if ($scope !== 'all' && ! $request->boolean('all')) {
            $this->applyLeadFilters($query, $request);
        }

        // Portable NULLS-LAST descending lead_score order (PostgreSQL + SQLite safe)
        $query->orderByRaw('CASE WHEN lead_score IS NULL THEN 1 ELSE 0 END ASC, lead_score DESC, id DESC');

        if ($format === 'json') {
            return $this->exportJsonDataset($query, $scope, $requestedSheets);
        }

        return $this->exportCsvStream($query, $scope);
    }

    /**
     * Parse optional `sheets` query parameter (comma-separated: leads,ai,contacts,activities).
     * Defaults to all four sheets for backward compatibility.
     *
     * @return array<string, bool>
     */
    private function parseExportSheets(Request $request): array
    {
        $raw = $request->get('sheets');
        if (empty($raw)) {
            return [
                'leads' => true,
                'ai' => true,
                'contacts' => true,
                'activities' => true,
            ];
        }

        $parts = is_array($raw)
            ? $raw
            : array_filter(array_map(fn ($v) => strtolower(trim((string) $v)), explode(',', (string) $raw)));

        $set = array_flip($parts);

        return [
            'leads' => isset($set['leads']),
            'ai' => isset($set['ai']) || isset($set['ai_intelligence']),
            'contacts' => isset($set['contacts']),
            'activities' => isset($set['activities']),
        ];
    }

    /**
     * Safely coerce any value (including JSONB arrays/objects) into an Excel-safe
     * scalar string: strips illegal OpenXML control chars and clamps length below
     * Excel's hard 32,767-character cell limit.
     */
    private function formatExportText(mixed $value, string $fallback = '-', int $maxLength = 32000): string
    {
        if ($value === null || $value === '' || $value === []) {
            return $fallback;
        }

        if (is_bool($value)) {
            return $value ? 'Ya' : 'Tidak';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if (is_array($value)) {
            $text = $this->flattenExportArray($value);
        } elseif (is_object($value)) {
            if (method_exists($value, '__toString')) {
                $text = (string) $value;
            } else {
                $text = $this->flattenExportArray((array) $value);
            }
        } else {
            $text = (string) $value;
        }

        // Remove ASCII control chars forbidden in OpenXML (keep \t, \n, \r)
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? $text;
        $text = trim($text);

        if ($text === '') {
            return $fallback;
        }

        if (mb_strlen($text, 'UTF-8') > $maxLength) {
            $text = mb_substr($text, 0, $maxLength - 16, 'UTF-8').' ... [truncated]';
        }

        return $text;
    }

    /**
     * Flatten nested arrays/JSONB structures (e.g. meeting summaries, AI profile arrays)
     * into readable single-cell text instead of raw JSON objects that break SheetJS.
     */
    private function flattenExportArray(array $data): string
    {
        if ($data === []) {
            return '';
        }

        // Structured meeting summary objects commonly carry executive_summary / summary / key_points
        $summaryKeys = ['executive_summary', 'summary', 'overview', 'highlights', 'key_points', 'key_takeaways', 'action_items', 'next_steps'];
        $hasSummaryShape = false;
        foreach ($summaryKeys as $key) {
            if (array_key_exists($key, $data)) {
                $hasSummaryShape = true;
                break;
            }
        }

        if ($hasSummaryShape) {
            $segments = [];
            foreach ($summaryKeys as $key) {
                if (empty($data[$key])) {
                    continue;
                }
                $label = ucwords(str_replace('_', ' ', $key));
                $val = $data[$key];
                if (is_array($val)) {
                    $flatItems = [];
                    foreach ($val as $item) {
                        if (is_scalar($item)) {
                            $flatItems[] = trim((string) $item);
                        } elseif (is_array($item)) {
                            $flatItems[] = trim((string) ($item['text'] ?? $item['task'] ?? $item['title'] ?? $item['summary'] ?? json_encode($item, JSON_UNESCAPED_UNICODE)));
                        }
                    }
                    $flatItems = array_values(array_filter($flatItems, fn ($s) => $s !== ''));
                    if (! empty($flatItems)) {
                        $segments[] = "{$label}: ".implode('; ', $flatItems);
                    }
                } elseif (is_scalar($val)) {
                    $segments[] = "{$label}: ".trim((string) $val);
                }
            }

            if (! empty($segments)) {
                return implode(' | ', $segments);
            }
        }

        // List of scalars -> join cleanly
        if (array_is_list($data)) {
            $items = [];
            foreach ($data as $item) {
                if (is_scalar($item)) {
                    $items[] = trim((string) $item);
                } elseif (is_array($item)) {
                    $candidate = $item['question'] ?? $item['text'] ?? $item['name'] ?? $item['title'] ?? $item['summary'] ?? null;
                    $items[] = is_scalar($candidate)
                        ? trim((string) $candidate)
                        : (json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');
                }
            }

            return implode('; ', array_values(array_filter($items, fn ($s) => $s !== '')));
        }

        // Associative array -> key: value pairs
        $pairs = [];
        foreach ($data as $k => $v) {
            if ($v === null || $v === '' || $v === []) {
                continue;
            }
            $formatted = is_array($v)
                ? $this->flattenExportArray($v)
                : (is_bool($v) ? ($v ? 'Ya' : 'Tidak') : trim((string) $v));
            if ($formatted !== '') {
                $pairs[] = ucwords(str_replace('_', ' ', (string) $k)).': '.$formatted;
            }
        }

        return implode(' | ', $pairs);
    }

    /**
     * Extract up to 3 readable BANTC discovery questions regardless of whether
     * `lead_bantc_question_guides.questions` is stored as a list or grouped by category.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function extractBantcQuestionsForExport(mixed $rawQuestions): array
    {
        if (is_string($rawQuestions)) {
            $rawQuestions = json_decode($rawQuestions, true) ?: [];
        }

        if (! is_array($rawQuestions) || empty($rawQuestions)) {
            return ['-', '-', '-'];
        }

        $extracted = [];
        $walker = function (array $items) use (&$extracted, &$walker): void {
            foreach ($items as $item) {
                if (count($extracted) >= 3) {
                    return;
                }
                if (is_string($item) && trim($item) !== '') {
                    $extracted[] = trim($item);
                } elseif (is_array($item)) {
                    if (isset($item['question']) && is_string($item['question']) && trim($item['question']) !== '') {
                        $extracted[] = trim($item['question']);
                    } elseif (isset($item['text']) && is_string($item['text']) && trim($item['text']) !== '') {
                        $extracted[] = trim($item['text']);
                    } else {
                        $walker($item);
                    }
                }
            }
        };

        $walker($rawQuestions);

        return [
            $this->formatExportText($extracted[0] ?? null),
            $this->formatExportText($extracted[1] ?? null),
            $this->formatExportText($extracted[2] ?? null),
        ];
    }

    /**
     * Builds structured data arrays for Multi-Sheet Excel export:
     * Sheet 1: Master Leads Detail
     * Sheet 2: AI Intelligence & Scoring
     * Sheet 3: Contact Persons
     * Sheet 4: Activity & Interaction History
     *
     * Uses selective column projection, only loads relations required by the requested sheets,
     * and processes leads in chunks so 1,000+ lead exports stay fast and well within PHP memory limits.
     */
    private function exportJsonDataset($query, string $scope, array $requestedSheets): JsonResponse
    {
        $includeLeads = (bool) ($requestedSheets['leads'] ?? true);
        $includeAi = (bool) ($requestedSheets['ai'] ?? true);
        $includeContacts = (bool) ($requestedSheets['contacts'] ?? true);
        $includeActivities = (bool) ($requestedSheets['activities'] ?? true);

        // Select only columns actually required for the requested sheets (omits unused heavy JSONB blobs)
        $columns = ['id', 'company_name', 'lead_score'];
        if ($includeLeads) {
            $columns = array_merge($columns, [
                'brand', 'industry_id', 'sub_industry_id', 'business_category_id',
                'address', 'website', 'phone', 'email', 'qualification_status',
                'funnel_stage_id', 'product_id', 'owner_id', 'presales_owner_id',
                'am_owner_id', 'csm_owner_id', 'estimated_closing_amount',
                'realized_closing_amount', 'duplicate_status', 'created_at',
            ]);
        }
        if ($includeAi) {
            $columns = array_merge($columns, [
                'qualification_status', 'product_id', 'budget', 'authority', 'needs',
                'timeline', 'competitor', 'company_size_estimate', 'ai_profile_json',
                'ai_explanation', 'ai_processing_status',
            ]);
        }
        if ($includeActivities) {
            $columns = array_merge($columns, [
                'general_meeting_summary', 'discovery_meeting_summary', 'demo_meeting_summary',
            ]);
        }

        $query->select(array_values(array_unique($columns)));

        $relations = [];
        if ($includeLeads) {
            $relations = array_merge($relations, [
                'industry:id,name',
                'subIndustry:id,name',
                'businessCategory:id,name',
                'funnelStage:id,name',
                'product:id,name',
                'owner:id,name,email',
                'presalesOwner:id,name',
                'amOwner:id,name',
                'csmOwner:id,name',
                'sources:id,lead_id,source_type,channel_type_id',
                'sources.channelType:id,name',
            ]);
            if (! $includeContacts) {
                $query->withCount('contacts');
            }
        }
        if ($includeAi) {
            $relations['product'] = fn ($q) => $q->select('id', 'name');
            $relations['productMatches'] = fn ($q) => $q->select(
                'id', 'lead_id', 'product_id', 'match_score', 'match_level', 'match_reason', 'recommended_approach'
            );
            $relations['productMatches.product'] = fn ($q) => $q->select('id', 'name');
            $relations['aiAnalyses'] = fn ($q) => $q->select(
                'id', 'lead_id', 'company_summary', 'potential_use_case', 'suggested_approach', 'risk_insight', 'urgency_level'
            );
            $relations['bantcQuestionGuide'] = fn ($q) => $q->select('id', 'lead_id', 'questions');
        }
        if ($includeContacts) {
            $relations['contacts'] = fn ($q) => $q->select(
                'id', 'lead_id', 'name', 'title', 'department', 'seniority_level',
                'email', 'phone', 'is_primary', 'email_verified', 'linkedin_url',
                'confidence_score', 'do_not_contact', 'created_at'
            );
        }
        if ($includeActivities) {
            $relations['activities'] = fn ($q) => $q->select(
                'id', 'lead_id', 'activity_type', 'description', 'outcome',
                'activity_date', 'next_follow_up_date', 'user_id', 'created_at'
            )->orderByDesc('activity_date')->orderByDesc('id');
            $relations['activities.user'] = fn ($q) => $q->select('id', 'name');
        }

        if (! empty($relations)) {
            $query->with($relations);
        }

        $sheetLeads = [];
        $sheetAi = [];
        $sheetContacts = [];
        $sheetActivities = [];
        $totalLeads = 0;

        $query->chunk(200, function ($leads) use (
            $includeLeads,
            $includeAi,
            $includeContacts,
            $includeActivities,
            &$sheetLeads,
            &$sheetAi,
            &$sheetContacts,
            &$sheetActivities,
            &$totalLeads
        ) {
            foreach ($leads as $lead) {
                $totalLeads++;

                if ($includeLeads) {
                    $primarySource = $lead->sources->first();
                    $contactsCount = $includeContacts
                        ? $lead->contacts->count()
                        : (int) ($lead->contacts_count ?? 0);

                    // 1. Master Leads Sheet
                    $sheetLeads[] = [
                        'Lead ID' => $lead->id,
                        'Nama Perusahaan' => $this->formatExportText($lead->company_name),
                        'Brand / Merek' => $this->formatExportText($lead->brand),
                        'Industri' => $this->formatExportText($lead->industry?->name, 'Unassigned'),
                        'Sub Industri' => $this->formatExportText($lead->subIndustry?->name),
                        'Kategori Bisnis' => $this->formatExportText($lead->businessCategory?->name),
                        'Lokasi / Wilayah' => $this->formatExportText($this->extractLocationForExport($lead->address)),
                        'Alamat Lengkap' => $this->formatExportText($lead->address),
                        'Website' => $this->formatExportText($lead->website),
                        'Telepon Kantor' => $this->formatExportText($lead->phone),
                        'Email Kantor' => $this->formatExportText($lead->email),
                        'Skor Lead (0-100)' => $lead->lead_score ?? 0,
                        'Grade' => self::gradeForScoreExport($lead->lead_score) ?? '-',
                        'Status Kualifikasi' => $this->formatExportText($lead->qualification_status, 'unassessed'),
                        'Funnel Stage' => $this->formatExportText($lead->funnelStage?->name, 'Discovery'),
                        'Produk Tertarik' => $this->formatExportText($lead->product?->name, 'General'),
                        'Sales Owner' => $this->formatExportText($lead->owner?->name, 'Unassigned'),
                        'Sales Owner Email' => $this->formatExportText($lead->owner?->email),
                        'Presales Owner' => $this->formatExportText($lead->presalesOwner?->name),
                        'Account Manager (AM)' => $this->formatExportText($lead->amOwner?->name),
                        'CSM Owner' => $this->formatExportText($lead->csmOwner?->name),
                        'Estimasi Closing (IDR)' => $lead->estimated_closing_amount ? (float) $lead->estimated_closing_amount : 0,
                        'Realisasi Closing (IDR)' => $lead->realized_closing_amount ? (float) $lead->realized_closing_amount : 0,
                        'Sumber Prospek' => $this->formatExportText($primarySource?->source_type),
                        'Kanal Sumber' => $this->formatExportText($primarySource?->channelType?->name),
                        'Status Duplikasi' => $this->formatExportText($lead->duplicate_status, 'clean'),
                        'Jumlah Kontak Terdaftar' => $contactsCount,
                        'Tanggal Dibuat' => $lead->created_at?->format('Y-m-d H:i:s') ?: '-',
                    ];
                }

                if ($includeAi) {
                    $topMatch = $lead->productMatches->sortByDesc('match_score')->first();
                    $aiAnalysis = $lead->aiAnalyses->last();
                    $aiProfile = is_array($lead->ai_profile_json)
                        ? $lead->ai_profile_json
                        : (json_decode((string) ($lead->ai_profile_json ?? '[]'), true) ?: []);

                    [$q1, $q2, $q3] = $this->extractBantcQuestionsForExport($lead->bantcQuestionGuide?->questions);

                    // 2. AI Intelligence Sheet
                    $sheetAi[] = [
                        'Lead ID' => $lead->id,
                        'Nama Perusahaan' => $this->formatExportText($lead->company_name),
                        'Lead Score' => $lead->lead_score ?? 0,
                        'Grade' => self::gradeForScoreExport($lead->lead_score) ?? '-',
                        'Status Kualifikasi' => $this->formatExportText($lead->qualification_status, 'unassessed'),
                        'BANT - Anggaran (Budget)' => $this->formatExportText($lead->budget),
                        'BANT - Otoritas (Authority)' => $this->formatExportText($lead->authority),
                        'BANT - Kebutuhan (Needs)' => $this->formatExportText($lead->needs),
                        'BANT - Timeline' => $this->formatExportText($lead->timeline),
                        'Kompetitor Disebut' => $this->formatExportText($lead->competitor),
                        'AI Profiling - Model Bisnis' => $this->formatExportText($aiProfile['business_model'] ?? $aiAnalysis?->company_summary),
                        'AI Profiling - Target Pasar' => $this->formatExportText($aiProfile['target_market'] ?? $aiAnalysis?->potential_use_case),
                        'AI Profiling - Skala Karyawan' => $this->formatExportText($lead->company_size_estimate ?: ($aiProfile['company_size'] ?? null)),
                        'Produk Fit (Top Match)' => $this->formatExportText($topMatch?->product?->name ?: $lead->product?->name),
                        'Skor Fit Produk (%)' => $topMatch?->match_score ? "{$topMatch->match_score}%" : '-',
                        'Level Kecocokan' => $this->formatExportText($topMatch?->match_level),
                        'Alasan Kecocokan Produk' => $this->formatExportText($topMatch?->match_reason),
                        'AI Rekomendasi Pendekatan' => $this->formatExportText($aiAnalysis?->suggested_approach ?: $topMatch?->recommended_approach),
                        'AI Risiko Insight' => $this->formatExportText($aiAnalysis?->risk_insight),
                        'AI Urgensi' => $this->formatExportText($aiAnalysis?->urgency_level),
                        'AI Question Guide 1' => $q1,
                        'AI Question Guide 2' => $q2,
                        'AI Question Guide 3' => $q3,
                        'AI Penjelasan Kualifikasi' => $this->formatExportText($lead->ai_explanation),
                        'AI Processing Status' => $this->formatExportText($lead->ai_processing_status, 'ready'),
                    ];
                }

                if ($includeContacts) {
                    // 3. Contacts Sheet
                    foreach ($lead->contacts as $contact) {
                        $sheetContacts[] = [
                            'Lead ID' => $lead->id,
                            'Nama Perusahaan' => $this->formatExportText($lead->company_name),
                            'Nama Lengkap PIC' => $this->formatExportText($contact->name),
                            'Jabatan / Title' => $this->formatExportText($contact->title),
                            'Departemen' => $this->formatExportText($contact->department),
                            'Seniority Level' => $this->formatExportText($contact->seniority_level),
                            'Email' => $this->formatExportText($contact->email),
                            'No. Telepon / WhatsApp' => $this->formatExportText($contact->phone),
                            'Primary Contact' => $contact->is_primary ? 'Ya' : 'Tidak',
                            'Email Verified' => $contact->email_verified ? 'Verified' : 'Unverified',
                            'LinkedIn URL' => $this->formatExportText($contact->linkedin_url),
                            'Confidence Score' => $contact->confidence_score ? "{$contact->confidence_score}%" : '-',
                            'Do Not Contact' => $contact->do_not_contact ? 'Ya' : 'Tidak',
                            'Tanggal Didaftarkan' => $contact->created_at?->format('Y-m-d H:i:s') ?: '-',
                        ];
                    }
                }

                if ($includeActivities) {
                    $rawMeetingSummary = $lead->general_meeting_summary
                        ?: ($lead->discovery_meeting_summary ?: $lead->demo_meeting_summary);
                    $formattedMeetingSummary = $this->formatExportText($rawMeetingSummary, '-', 8000);

                    // 4. Activities Sheet (uses real lead_activities columns: activity_type, description, outcome, user)
                    if ($lead->activities->isNotEmpty()) {
                        foreach ($lead->activities as $idx => $activity) {
                            $activityType = $activity->activity_type ?: 'Activity';
                            $sheetActivities[] = [
                                'Lead ID' => $lead->id,
                                'Nama Perusahaan' => $this->formatExportText($lead->company_name),
                                'Tipe Aktivitas' => ucfirst((string) $activityType),
                                'Hasil / Outcome' => $this->formatExportText($activity->outcome),
                                'PIC / Input Oleh' => $this->formatExportText($activity->user?->name),
                                'Tanggal Aktivitas' => $activity->activity_date?->format('Y-m-d H:i') ?: ($activity->created_at?->format('Y-m-d') ?: '-'),
                                'Tindak Lanjut Berikutnya' => $activity->next_follow_up_date?->format('Y-m-d') ?: '-',
                                'Catatan Notulen' => $this->formatExportText($activity->description, '-', 16000),
                                // Only attach the lead-level AI meeting summary on the latest activity row to prevent JSON payload bloat
                                'Rangkuman Rapat AI' => $idx === 0 ? $formattedMeetingSummary : '-',
                                'Waktu Input' => $activity->created_at?->format('Y-m-d H:i:s') ?: '-',
                            ];
                        }
                    } elseif ($formattedMeetingSummary !== '-') {
                        $sheetActivities[] = [
                            'Lead ID' => $lead->id,
                            'Nama Perusahaan' => $this->formatExportText($lead->company_name),
                            'Tipe Aktivitas' => 'AI Meeting Summary',
                            'Hasil / Outcome' => '-',
                            'PIC / Input Oleh' => 'AI Engine',
                            'Tanggal Aktivitas' => '-',
                            'Tindak Lanjut Berikutnya' => '-',
                            'Catatan Notulen' => '-',
                            'Rangkuman Rapat AI' => $formattedMeetingSummary,
                            'Waktu Input' => '-',
                        ];
                    }
                }
            }
        });

        try {
            AuditService::log('export', 'leads', null, null, [
                'count' => $totalLeads,
                'scope' => $scope,
                'format' => 'json',
                'sheets' => array_keys(array_filter($requestedSheets)),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Audit log failed during lead JSON export', ['error' => $e->getMessage()]);
        }

        return response()->json([
            'success' => true,
            'total_leads' => $totalLeads,
            'scope' => $scope,
            'exported_at' => now()->format('Y-m-d H:i:s'),
            'data' => [
                'leads' => $sheetLeads,
                'ai_intelligence' => $sheetAi,
                'contacts' => $sheetContacts,
                'activities' => $sheetActivities,
            ],
        ]);
    }

    /**
     * Enhanced Streamed CSV export with consolidated primary contact and AI intelligence columns.
     * Streams rows in chunks to keep memory usage flat even on large databases.
     */
    private function exportCsvStream($query, string $scope): StreamedResponse
    {
        $query->select([
            'id', 'company_name', 'brand', 'industry_id', 'sub_industry_id', 'business_category_id',
            'address', 'website', 'phone', 'email', 'lead_score', 'qualification_status',
            'budget', 'authority', 'needs', 'timeline', 'funnel_stage_id', 'product_id',
            'owner_id', 'presales_owner_id', 'am_owner_id', 'csm_owner_id',
            'duplicate_status', 'estimated_closing_amount', 'realized_closing_amount', 'created_at',
        ])->with([
            'industry:id,name',
            'subIndustry:id,name',
            'businessCategory:id,name',
            'funnelStage:id,name',
            'product:id,name',
            'owner:id,name,email',
            'presalesOwner:id,name',
            'amOwner:id,name',
            'csmOwner:id,name',
            'sources:id,lead_id,source_type,channel_type_id',
            'sources.channelType:id,name',
            'contacts:id,lead_id,name,title,phone,email,is_primary',
            'productMatches:id,lead_id,product_id,match_score',
            'productMatches.product:id,name',
        ]);

        $totalCount = (clone $query)->toBase()->getCountForPagination();

        try {
            AuditService::log('export', 'leads', null, null, [
                'count' => $totalCount,
                'scope' => $scope,
                'format' => 'csv',
            ]);
        } catch (\Throwable $e) {
            Log::warning('Audit log failed during lead CSV export', ['error' => $e->getMessage()]);
        }

        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="leads_export_'.now()->format('Ymd_His').'.csv"',
        ];

        return response()->stream(function () use ($query) {
            $out = fopen('php://output', 'w');
            // UTF-8 BOM for clean Excel compatibility
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, [
                'ID', 'Company', 'Brand', 'Industry', 'Sub Industry', 'Business Category',
                'Location', 'Address', 'Website', 'Phone', 'Email',
                'Score', 'Grade', 'Qualification Status',
                'BANT Budget', 'BANT Authority', 'BANT Needs', 'BANT Timeline',
                'Funnel Stage', 'Product', 'Top Matched Product', 'Product Match Score',
                'Owner Name', 'Owner Email', 'Presales Owner', 'AM Owner', 'CSM Owner',
                'Primary Contact Name', 'Primary Contact Title', 'Primary Contact Phone', 'Primary Contact Email',
                'Source', 'Channel', 'Duplicate Status',
                'Estimated Closing Amount', 'Realized Closing Amount', 'Created',
            ]);

            $query->chunk(200, function ($leads) use ($out) {
                foreach ($leads as $lead) {
                    $primarySource = $lead->sources->first();
                    $primaryContact = $lead->contacts->firstWhere('is_primary', true) ?: $lead->contacts->first();
                    $topMatch = $lead->productMatches->sortByDesc('match_score')->first();

                    fputcsv($out, [
                        $lead->id,
                        $this->formatExportText($lead->company_name, ''),
                        $this->formatExportText($lead->brand, ''),
                        $this->formatExportText($lead->industry?->name, ''),
                        $this->formatExportText($lead->subIndustry?->name, ''),
                        $this->formatExportText($lead->businessCategory?->name, ''),
                        $this->formatExportText($this->extractLocationForExport($lead->address), ''),
                        $this->formatExportText($lead->address, ''),
                        $this->formatExportText($lead->website, ''),
                        $this->formatExportText($lead->phone, ''),
                        $this->formatExportText($lead->email, ''),
                        $lead->lead_score,
                        self::gradeForScoreExport($lead->lead_score),
                        $this->formatExportText($lead->qualification_status, ''),
                        $this->formatExportText($lead->budget, ''),
                        $this->formatExportText($lead->authority, ''),
                        $this->formatExportText($lead->needs, ''),
                        $this->formatExportText($lead->timeline, ''),
                        $this->formatExportText($lead->funnelStage?->name, ''),
                        $this->formatExportText($lead->product?->name, ''),
                        $this->formatExportText($topMatch?->product?->name, ''),
                        $topMatch?->match_score ? "{$topMatch->match_score}%" : '',
                        $this->formatExportText($lead->owner?->name, ''),
                        $this->formatExportText($lead->owner?->email, ''),
                        $this->formatExportText($lead->presalesOwner?->name, ''),
                        $this->formatExportText($lead->amOwner?->name, ''),
                        $this->formatExportText($lead->csmOwner?->name, ''),
                        $this->formatExportText($primaryContact?->name, ''),
                        $this->formatExportText($primaryContact?->title, ''),
                        $this->formatExportText($primaryContact?->phone, ''),
                        $this->formatExportText($primaryContact?->email, ''),
                        $this->formatExportText($primarySource?->source_type, ''),
                        $this->formatExportText($primarySource?->channelType?->name, ''),
                        $this->formatExportText($lead->duplicate_status, ''),
                        $lead->estimated_closing_amount,
                        $lead->realized_closing_amount,
                        $lead->created_at?->toDateTimeString(),
                    ]);
                }
            });

            fclose($out);
        }, 200, $headers);
    }

    /**
     * Best-effort "City, Province" from a free-text address — mirrors
     * extractLocation() in frontend/app/leads/LeadsPageContent.tsx so the
     * exported Location column matches what the Leads table shows.
     */
    private function extractLocationForExport(?string $address): ?string
    {
        if (empty($address)) {
            return null;
        }

        $parts = array_values(array_filter(array_map('trim', explode(',', $address)), fn ($p) => $p !== ''));
        if (empty($parts)) {
            return null;
        }

        $last = count($parts) - 1;
        if (strtolower($parts[$last]) === 'indonesia') {
            array_pop($parts);
            $last--;
        }
        if ($last >= 0) {
            $parts[$last] = trim(preg_replace('/\s*\d{4,6}$/', '', $parts[$last]));
        }
        if (empty($parts)) {
            return null;
        }

        $province = end($parts);
        $city = null;
        foreach (array_reverse($parts) as $part) {
            if (preg_match('/^(kota|kabupaten)\s+(.+)$/i', $part, $m)) {
                $city = $m[2];
                break;
            }
        }

        if ($city && strcasecmp($city, $province) !== 0) {
            return "{$city}, {$province}";
        }

        return $province;
    }

    private static function gradeForScoreExport(?int $score): ?string
    {
        if ($score === null) {
            return null;
        }

        return match (true) {
            $score >= 80 => 'Hot',
            $score >= 60 => 'Warm',
            default => 'Cold',
        };
    }

    /* ═══════════════════════════════════════════════════════════ */
    /*  MODULE A: Lead Intelligence Engine */
    /* ═══════════════════════════════════════════════════════════ */

    /** POST /api/leads/{lead}/qualify — Qualify lead */
    public function qualify(Lead $lead): JsonResponse
    {
        $service = app(LeadQualificationService::class);
        $result = $service->qualifyLead($lead, useAi: true);

        // Ambiguous ("need_review") cases used to route through the Human
        // Verification Queue. That queue is decommissioned (2026-09-12) in
        // favor of the lead owner's Direct Manager (or a super admin) marking
        // the lead Eligible directly — see LeadController::markEligible().
        AuditService::log('qualify', 'leads', $lead, $lead->toArray(), [
            'qualified' => $result->qualified,
            'business_type' => $result->business_type,
        ]);

        return response()->json(['data' => $result], 201);
    }

    /**
     * POST /api/leads/{lead}/mark-eligible
     *
     * Replaces the decommissioned Human Verification Queue: instead of an
     * ambiguous ("need_review") lead sitting in a shared queue for any
     * reviewer, only the lead owner's Direct Manager — or a super admin,
     * who always has full access — can override its qualification status
     * straight to "eligible".
     */
    public function markEligible(Request $request, Lead $lead): JsonResponse
    {
        $actor = $request->user();
        $isDirectManager = $actor && $lead->owner && $lead->owner->direct_manager_id === $actor->id;

        abort_unless(
            $actor?->isSuperAdmin() || $isDirectManager,
            403,
            "Only this lead owner's direct manager or a super admin can mark it as Eligible."
        );

        $original = $lead->getAttributes();
        $lead->update(['qualification_status' => 'eligible']);

        AuditService::logUpdated('leads', $lead, $original);

        return response()->json(['data' => $lead->fresh(['owner', 'funnelStage'])]);
    }

    /** POST /api/leads/{lead}/analyze — Analyze lead with AI */
    public function analyze(Lead $lead): JsonResponse
    {
        $service = app(LeadAIAnalysisService::class);
        $result = $service->analyzeLead($lead);

        AuditService::log('analyze', 'leads', $lead, null, [
            'relevance_score' => $result->relevance_score,
            'urgency_level' => $result->urgency_level,
            'risk_insight' => $result->risk_insight,
        ]);

        return response()->json(['data' => $result], 201);
    }

    /** POST /api/leads/{lead}/match-products — Match lead to products (BANT + Competitor AI) */
    public function matchProducts(Request $request, Lead $lead): JsonResponse
    {
        $service = app(LeadProductMatchingService::class);
        $matches = $service->matchLeadToProducts($lead, $request->user()?->id);

        // Reload with product relation for response
        $lead->loadMissing('productMatches.product');
        $enriched = $lead->productMatches()
            ->with('product')
            ->orderByDesc('match_score')
            ->get();

        AuditService::log('match_products', 'leads', $lead, null, [
            'matches_count' => count($matches),
            'recommended_count' => $enriched->where('is_recommended', true)->count(),
        ]);

        return response()->json([
            'data' => $enriched,
            'summary' => [
                'total_evaluated' => $enriched->count(),
                'recommended' => $enriched->where('is_recommended', true)->count(),
                'top_match' => $enriched->first()?->product?->name,
                'top_match_score' => $enriched->first()?->match_score,
                'top_match_level' => $enriched->first()?->match_level,
            ],
        ], 201);
    }

    /** POST /api/leads/{lead}/run-profiling-strategy — Consolidated AI Profiling and Strategy */
    public function runProfilingStrategy(Request $request, Lead $lead): JsonResponse
    {
        abort_unless($request->user()->isSuperAdmin(), 403, 'Unauthorized. Superadmin only.');

        $service = app(\App\Services\Lead\LeadProfilingAndStrategyService::class);
        $result = $service->profileAndStrategize($lead, $request->user()?->id);

        if (!$result['success']) {
            return response()->json(['message' => $result['message']], 400);
        }

        // Reload relationships for response
        $lead->loadMissing(['productMatches.product', 'aiAnalyses']);
        
        $enrichedProducts = $lead->productMatches()
            ->with('product')
            ->orderByDesc('match_score')
            ->get();

        AuditService::log('run_profiling_strategy', 'leads', $lead, null, [
            'matches_count' => $enrichedProducts->count(),
            'recommended_count' => $enrichedProducts->where('is_recommended', true)->count(),
        ]);

        return response()->json([
            'analysis' => $result['analysis'],
            'product_matches' => $enrichedProducts,
            'summary' => [
                'total_evaluated' => $enrichedProducts->count(),
                'recommended' => $enrichedProducts->where('is_recommended', true)->count(),
                'top_match' => $enrichedProducts->first()?->product?->name,
            ],
        ], 201);
    }

    /** GET /api/leads/{lead}/intelligence — Get all lead intelligence */
    public function intelligence(Lead $lead): JsonResponse
    {
        $lead->load([
            'scores' => fn ($q) => $q->latest()->limit(1),
            'qualifications' => fn ($q) => $q->latest()->limit(1),
            'productMatches' => fn ($q) => $q->with('product')->orderByDesc('match_score')->limit(5),
            'aiAnalyses' => fn ($q) => $q->latest()->limit(1),
            'qualificationWorkflowReviews' => fn ($q) => $q->with(['workflow.stages', 'requester', 'reviewer'])->latest()->limit(1),
        ]);

        return response()->json([
            'lead_id' => $lead->id,
            'latest_score' => $lead->scores->first(),
            'latest_qualification' => $lead->qualifications->first(),
            'recommended_products' => $lead->productMatches,
            'latest_analysis' => $lead->aiAnalyses->first(),
            'latest_verification_review' => $lead->qualificationWorkflowReviews->first(),
        ]);
    }

    public function requestVerificationReview(Request $request, Lead $lead): JsonResponse
    {
        $data = $request->validate([
            'justification' => 'nullable|string',
            'recommended_status' => 'nullable|in:pending,eligible,potential,not_eligible',
        ]);

        $review = app(HumanVerificationWorkflowService::class)->requestReview($lead, $request->user(), $data);

        return response()->json(['data' => $review], 201);
    }

    public function verificationStatus(Lead $lead): JsonResponse
    {
        $snapshot = app(HumanVerificationWorkflowService::class)->verificationSnapshot($lead);

        return response()->json(['data' => $snapshot]);
    }

















    /** DELETE /api/leads/{lead}/contacts/{contact} */
    public function deleteContact(Lead $lead, LeadContact $contact): JsonResponse
    {
        if ($contact->lead_id !== $lead->id) {
            abort(403, 'Contact does not belong to this lead');
        }

        AuditService::log('delete_contact', 'lead_contacts', $contact, $contact->toArray());

        $contact->payloads()->delete();
        $contact->delete();

        return response()->json(['message' => 'Contact deleted']);
    }

    /** POST /api/leads/{lead}/enrich-contacts — Manually trigger contact enrichment */
    public function triggerContactEnrichment(Lead $lead): JsonResponse
    {
        if (empty($lead->company_name) && empty($lead->website_domain)) {
            return response()->json(['message' => 'Lead must have company name or domain to enrich contacts'], 422);
        }

        EnrichLeadContactsJob::dispatch($lead->id)->onQueue('enrichment');

        AuditService::log('trigger_contact_enrichment', 'leads', $lead, null, [
            'triggered_by' => request()->user()?->id,
        ]);

        return response()->json(['message' => 'Contact enrichment queued']);
    }

    /* ═══════════════════════════════════════════════════════════ */
    /*  MODULE D: Revenue Intelligence Engine */
    /* ═══════════════════════════════════════════════════════════ */

    /** POST /api/leads/{lead}/icp-match */
    public function icpMatch(Lead $lead, ICPMatchingService $service): JsonResponse
    {
        $result = $service->matchLead($lead);
        AuditService::log('icp_match', 'leads', $lead, null, $result);

        return response()->json(['data' => $result]);
    }

    /** POST /api/leads/{lead}/predict-conversion */
    public function predictConversion(Lead $lead, ConversionPredictionService $service): JsonResponse
    {
        $result = $service->predict($lead);
        AuditService::log('predict_conversion', 'leads', $lead, null, [
            'probability' => $result['probability_to_close'],
            'slippage_risk' => $result['slippage_risk'] ?? 'low',
        ]);

        return response()->json(['data' => $result]);
    }

    /** GET /api/leads/{lead}/deal-slippage */
    public function dealSlippage(Lead $lead, ConversionPredictionService $service): JsonResponse
    {
        $latest = $lead->conversionPredictions()->latest()->first();

        // If prediction exists and is recent (< 24h), return it with slippage factors
        if ($latest && $latest->created_at && $latest->created_at->diffInHours(now()) < 24) {
            $factors = $latest->prediction_factors ?? [];
            return response()->json(['data' => array_merge($latest->toArray(), [
                'slippage_risk' => $factors['slippage_assessment']['risk'] ?? 'low',
                'is_slipping' => $factors['slippage_assessment']['is_slipping'] ?? false,
                'slippage_reasons' => $factors['slippage_assessment']['reasons'] ?? [],
                'recovery_action' => $factors['slippage_assessment']['recovery_action'] ?? null,
                'days_in_stage' => $factors['velocity_telemetry']['days_in_stage'] ?? 0,
                'days_since_activity' => $factors['velocity_telemetry']['days_since_activity'] ?? 0,
            ])]);
        }

        $fresh = $service->predict($lead);
        return response()->json(['data' => $fresh]);
    }

    /** POST /api/leads/{lead}/copilot */
    public function copilot(Request $request, Lead $lead, \App\Services\AI\SalesCopilotService $service): JsonResponse
    {
        $validated = $request->validate([
            'message' => 'nullable|string|max:1000',
            'prompt' => 'nullable|string|max:1000',
            'history' => 'nullable|array',
        ]);

        $query = $validated['prompt'] ?? $validated['message'] ?? 'Berikan rekomendasi strategi closing untuk lead ini.';
        $result = $service->chat($lead, $query, $validated['history'] ?? []);

        return response()->json([
            'success' => true,
            'data' => $result,
        ]);
    }

    /** POST /api/leads/{lead}/check-in (Offline-First Field Sales Sync) */
    public function fieldCheckin(Request $request, Lead $lead, \App\Services\Sales\LeadActivityService $activityService): JsonResponse
    {
        $validated = $request->validate([
            'latitude' => 'required|numeric',
            'longitude' => 'required|numeric',
            'accuracy_meters' => 'nullable|numeric',
            'location_name' => 'nullable|string|max:255',
            'notes' => 'required|string|max:2000',
            'meeting_outcome' => 'nullable|string|max:100',
            'check_in_time' => 'nullable|string',
        ]);

        $locationDesc = $validated['location_name'] ?: "Koordinat: {$validated['latitude']}, {$validated['longitude']}";
        $outcomeDesc = !empty($validated['meeting_outcome']) ? " [Hasil: {$validated['meeting_outcome']}]" : "";
        $description = "Sales Field Visit di {$locationDesc}{$outcomeDesc}.\n\nCatatan: " . $validated['notes'];

        $activity = $activityService->logActivity(
            $lead,
            'Field Visit Check-In',
            $description,
            $request->user()?->id,
            [
                'type' => 'field_visit',
                'lat' => $validated['latitude'],
                'lng' => $validated['longitude'],
                'accuracy_meters' => $validated['accuracy_meters'] ?? null,
                'location_name' => $validated['location_name'] ?? null,
                'outcome' => $validated['meeting_outcome'] ?? null,
                'check_in_time' => $validated['check_in_time'] ?? now()->toIso8601String(),
            ]
        );

        if (!$lead->lat || !$lead->lng) {
            $lead->update([
                'lat' => $validated['latitude'],
                'lng' => $validated['longitude'],
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => "Check-in kunjungan lapangan untuk {$lead->company_name} berhasil disimpan.",
            'data' => $activity,
        ]);
    }

    /** POST /api/leads/{lead}/prescribe */
    public function prescribe(Lead $lead, PrescriptiveEngineService $service): JsonResponse
    {
        $result = $service->prescribe($lead);
        AuditService::log('prescribe', 'leads', $lead, null, [
            'next_action' => $result['next_best_action'],
            'priority' => $result['priority_score'],
        ]);

        return response()->json(['data' => $result]);
    }

    /** GET /api/leads/{lead}/revenue-check */
    public function revenueCheck(Lead $lead, RevenueRuleEngineService $service): JsonResponse
    {
        $result = $service->evaluate($lead);

        return response()->json(['data' => $result]);
    }

    /** POST /api/leads/{lead}/outcome — Record won/lost feedback */
    public function recordOutcome(Request $request, Lead $lead): JsonResponse
    {
        $data = $request->validate([
            'outcome' => 'required|in:won,lost,churned,disqualified',
            'product_id' => 'nullable|exists:products,id',
            'sale_type' => 'nullable|in:new_sales,upsales',
            'deal_size' => 'nullable|numeric|min:0',
            'loss_reason' => 'nullable|string|max:255',
            'loss_category' => 'nullable|in:price,timing,competition,no_budget,no_need,other',
            'feedback_notes' => 'nullable|string',
            'closed_at' => 'nullable|date',
        ]);

        $data['lead_id'] = $lead->id;
        $data['closed_by'] = $request->user()->id;
        $data['closed_at'] = $data['closed_at'] ?? now();
        $data['sale_type'] = $data['sale_type']
            ?? ($lead->outcomes()->where('outcome', 'won')->exists() ? 'upsales' : 'new_sales');

        $outcome = LeadOutcome::create($data);

        // Update lead qualification status to reflect outcome
        $leadUpdates = [];
        if ($data['outcome'] === 'won') {
            $leadUpdates['qualification_status'] = 'eligible';
            if (! $lead->product_id && ! empty($data['product_id']) && $data['sale_type'] === 'new_sales') {
                $leadUpdates['product_id'] = $data['product_id'];
            }
        } elseif (in_array($data['outcome'], ['lost', 'disqualified'])) {
            $leadUpdates['qualification_status'] = 'not_eligible';
        }

        if ($leadUpdates !== []) {
            $lead->update($leadUpdates);
        }

        AuditService::log('record_outcome', 'leads', $lead, null, [
            'outcome' => $data['outcome'],
            'product_id' => $data['product_id'] ?? null,
            'sale_type' => $data['sale_type'],
            'deal_size' => $data['deal_size'] ?? null,
        ]);

        return response()->json(['data' => $outcome->load('product')], 201);
    }

    /** POST /api/leads/{lead}/revenue-analysis — Run Revenue Intelligence Analyst AI */
    public function runRevenueAnalysis(Request $request, Lead $lead, RevenueIntelligenceAnalysisService $service): JsonResponse
    {
        abort_unless($request->user()->isSuperAdmin(), 403, 'Unauthorized. Superadmin only.');

        $analysis = $service->analyze($lead);

        AuditService::log('revenue_analysis', 'leads', $lead, null, [
            'intent_level' => $analysis->intent_level,
            'probability_to_close' => $analysis->probability_to_close,
            'confidence' => $analysis->confidence,
            'status' => $analysis->status,
        ]);

        return response()->json(['data' => $analysis], 201);
    }

    /** GET /api/leads/{lead}/revenue-analysis — Latest revenue analysis */
    public function getRevenueAnalysis(Lead $lead): JsonResponse
    {
        $analysis = $lead->revenueAnalyses()->latest()->first();

        return response()->json(['data' => $analysis]);
    }

    /** GET /api/leads/{lead}/revenue-intelligence — Full Revenue Intel snapshot */
    public function revenueIntelligence(
        Lead $lead,
        ICPMatchingService $icpService,
        ConversionPredictionService $convService,
        PrescriptiveEngineService $prescService,
        RevenueRuleEngineService $ruleService
    ): JsonResponse {
        $lead->loadMissing('contacts', 'activities', 'funnelStage', 'industry', 'product', 'owner');
        $latestIcpMatch = $lead->icpMatches()->with('icpProfile')->latest()->first();

        return response()->json(['data' => [
            'lead_id' => $lead->id,
            'icp_match' => $latestIcpMatch ? [
                'id' => $latestIcpMatch->id,
                'matched' => true,
                'icp_profile' => $latestIcpMatch->icpProfile?->name,
                'icp_profile_id' => $latestIcpMatch->icp_profile_id,
                'icp_profile_detail' => $latestIcpMatch->icpProfile,
                'match_score' => $latestIcpMatch->match_score,
                'match_level' => $latestIcpMatch->match_level,
                'score_breakdown' => $latestIcpMatch->score_breakdown,
                'evaluated_at' => $latestIcpMatch->evaluated_at,
            ] : null,
            'latest_prediction' => $lead->conversionPredictions()->latest()->first(),
            'latest_prescription' => $lead->prescriptions()->with('recommendedOwner')->latest()->first(),
            'revenue_check' => $ruleService->evaluate($lead),
            'latest_outcome' => $lead->outcomes()->with('product')->latest('id')->first(),
            'latest_analysis' => $lead->revenueAnalyses()->latest()->first(),
        ]]);
    }

    private function ensureLeadReadyForPipeline(Request $request, Lead $lead): void
    {
        // The human-verification gate (HumanVerificationWorkflowService) was
        // decommissioned 2026-09-12 — it already unconditionally reported
        // "not blocked" since v1.22.0, so removing it changes no behavior.
        // The revenue rule engine (score/qualification gate) remains active.
        $revenueCheck = app(RevenueRuleEngineService::class)->evaluate($lead);

        if (! $revenueCheck['blocked']) {
            return;
        }

        abort(response()->json([
            'message' => $revenueCheck['summary'],
            'revenue_check' => $revenueCheck,
        ], 422));
    }

    /** POST /api/leads/{lead}/run-intelligence */
    public function runIntelligence(Lead $lead): JsonResponse
    {
        RunLeadIntelligenceJob::dispatch($lead->id);

        return response()->json([
            'message' => 'AI Intelligence analysis running in background.',
        ]);
    }

    /** POST /api/leads/bulk-intelligence */
    public function bulkIntelligence(Request $request): JsonResponse
    {
        $data = $request->validate([
            'lead_ids' => 'required|array',
            'lead_ids.*' => 'exists:leads,id',
        ]);

        foreach ($data['lead_ids'] as $leadId) {
            RunLeadIntelligenceJob::dispatch((int) $leadId);
        }

        return response()->json([
            'message' => 'Bulk AI Intelligence analysis running in background for ' . count($data['lead_ids']) . ' leads.',
        ]);
    }

    /** GET /api/leads/{lead}/duplicates */
    public function getDuplicates(Request $request, Lead $lead): JsonResponse
    {
        if (! Lead::visibleTo($request->user())->whereKey($lead->id)->exists()) {
            abort(403, 'Unauthorized access to lead.');
        }

        $duplicates = $this->dedup->findDuplicatesForLead($lead);

        return response()->json([
            'success' => true,
            'lead_id' => $lead->id,
            'duplicates' => $duplicates,
        ]);
    }

    /** POST /api/leads/{lead}/merge */
    public function mergeLead(Request $request, Lead $lead): JsonResponse
    {
        if (! Lead::visibleTo($request->user())->whereKey($lead->id)->exists()) {
            abort(403, 'Unauthorized access to primary lead.');
        }

        $validated = $request->validate([
            'secondary_lead_id' => 'required|integer|exists:leads,id',
            'field_overrides' => 'nullable|array',
            'field_overrides.*' => 'string',
        ]);

        $secondaryLead = Lead::findOrFail($validated['secondary_lead_id']);

        if (! Lead::visibleTo($request->user())->whereKey($secondaryLead->id)->exists()) {
            abort(403, 'Unauthorized access to secondary lead.');
        }

        if ($lead->id === $secondaryLead->id) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot merge a lead into itself.',
            ], 422);
        }

        $result = $this->dedup->mergeLeads(
            $lead,
            $secondaryLead,
            $validated['field_overrides'] ?? [],
            $request->user()?->id
        );

        return response()->json([
            'success' => true,
            'message' => 'Duplicate lead successfully merged into primary record.',
            'data' => $result,
        ]);
    }

    /**
     * GET /api/leads/{lead}/next-best-actions
     * Retrieve AI-prioritized Next Best Action recommendations for this lead.
     */
    public function getNextBestActions(
        Request $request,
        Lead $lead,
        \App\Services\Revenue\LeadNextBestActionService $nbaService
    ): JsonResponse {
        if (! Lead::visibleTo($request->user())->whereKey($lead->id)->exists()) {
            abort(403, 'Unauthorized access to lead.');
        }

        $recommendations = $nbaService->generateRecommendations($lead);

        return response()->json([
            'success' => true,
            'data' => $recommendations,
        ]);
    }

    /**
     * GET /api/leads-duplicates/summary
     * Retrieve global duplicate clusters for RevOps review and bulk merge.
     */
    public function getDuplicatesSummary(Request $request): JsonResponse
    {
        $limit = min((int) $request->input('limit', 25), 50);
        $clusters = $this->dedup->getGlobalDuplicateClusters($request->user()?->id, $limit);

        return response()->json([
            'success' => true,
            'total_clusters' => count($clusters),
            'data' => $clusters,
        ]);
    }

    /**
     * GET /api/leads/{lead}/recommend-bundles
     * Generate smart complementary product bundling packages with simulated margin analysis.
     */
    public function recommendBundles(
        Request $request,
        Lead $lead,
        \App\Services\Revenue\ProductBundlingRecommendationService $bundlingService
    ): JsonResponse {
        if (! Lead::visibleTo($request->user())->whereKey($lead->id)->exists()) {
            abort(403, 'Unauthorized access to lead.');
        }

        $recommendations = $bundlingService->generateBundlingRecommendations($lead);

        return response()->json([
            'success' => true,
            'data' => $recommendations,
        ]);
    }
}
