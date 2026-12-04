<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EmoneyCard;
use App\Models\ExpenseClaim;
use App\Services\Finance\EmoneyExpenseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class EmoneyExpenseController extends Controller
{
    public function __construct(
        private EmoneyExpenseService $service
    ) {}

    /** GET /api/emoney/overview */
    public function overview(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = (int) $user->tenant_id;

        $myPendingCount = ExpenseClaim::where('tenant_id', $tenantId)
            ->where('user_id', $user->id)
            ->whereIn('status', ['draft', 'submitted', 'manager_approved', 'finance_approved'])
            ->count();

        $myMonthTotal = (int) ExpenseClaim::where('tenant_id', $tenantId)
            ->where('user_id', $user->id)
            ->where('status', '!=', 'rejected')
            ->whereMonth('created_at', now()->month)
            ->whereYear('created_at', now()->year)
            ->sum('total_amount_idr');

        $managerQueueCount = 0;
        if ($user->isManagerLevel() || $user->isSuperAdmin() || $user->isExecutive()) {
            $q = ExpenseClaim::where('tenant_id', $tenantId)
                ->where('status', 'submitted')
                ->where('current_step', 'manager');
            if (! $user->isSuperAdmin() && ! $user->isExecutive()) {
                $subordinates = $user->hierarchyUserIds();
                $q->where(function ($sub) use ($user, $subordinates) {
                    $sub->where('manager_id', $user->id)
                        ->orWhereIn('user_id', array_diff($subordinates, [$user->id]));
                });
            }
            $managerQueueCount = $q->count();
        }

        $financeQueueCount = 0;
        if ($this->service->canActAsFinance($user)) {
            $financeQueueCount = ExpenseClaim::where('tenant_id', $tenantId)
                ->whereIn('status', ['manager_approved', 'finance_approved'])
                ->count();
        }

        $companyCards = EmoneyCard::with('holder:id,name,email')
            ->where('tenant_id', $tenantId)
            ->where('ownership_type', 'company_operational')
            ->where('is_active', true)
            ->get();

        $lowBalanceCards = $companyCards->filter(fn (EmoneyCard $c) => $c->is_low_balance)->values();

        return response()->json([
            'data' => [
                'my_pending_claims' => $myPendingCount,
                'my_month_total_idr' => $myMonthTotal,
                'manager_queue_count' => $managerQueueCount,
                'finance_queue_count' => $financeQueueCount,
                'can_approve_manager' => $user->isManagerLevel() || $user->isSuperAdmin() || $user->isExecutive(),
                'can_approve_finance' => $this->service->canActAsFinance($user),
                'company_cards_count' => $companyCards->count(),
                'company_cards_total_balance_idr' => (int) $companyCards->sum('last_known_balance'),
                'low_balance_cards' => $lowBalanceCards,
            ],
        ]);
    }

    /** GET /api/emoney/cards */
    public function listCards(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = (int) $user->tenant_id;

        $query = EmoneyCard::with('holder:id,name,email')
            ->withCount(['transactions as unclaimed_transactions_count' => function ($q) {
                $q->where('tx_type', 'debit')->whereNull('expense_claim_item_id');
            }])
            ->where('tenant_id', $tenantId);

        if (! $this->service->canActAsFinance($user) && ! $user->isManagerLevel()) {
            $query->where(function ($q) use ($user) {
                $q->where('holder_user_id', $user->id)
                    ->orWhere('ownership_type', 'company_operational');
            });
        }

        if ($request->filled('ownership_type')) {
            $query->where('ownership_type', $request->string('ownership_type')->toString());
        }

        return response()->json([
            'data' => $query->orderByDesc('last_tapped_at')->orderByDesc('id')->get(),
        ]);
    }

    /** POST /api/emoney/cards */
    public function storeCard(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'label' => 'required|string|max:120',
            'issuer_bank' => 'required|in:mandiri,bca_flazz,bni_tapcash,bri_brizzi,other',
            'ownership_type' => 'required|in:personal,company_operational',
            'card_number' => 'required|string|min:4|max:32',
            'card_uid' => 'nullable|string|max:64',
            'holder_user_id' => 'nullable|integer|exists:users,id',
            'last_known_balance' => 'nullable|integer|min:0',
            'low_balance_threshold' => 'nullable|integer|min:0',
        ]);

        if ($data['ownership_type'] === 'company_operational' && ! $this->service->canActAsFinance($user) && ! $user->isManagerLevel()) {
            abort(403, 'Hanya Manager atau Finance/Admin yang dapat mendaftarkan Kartu Operasional Perusahaan.');
        }

        $tenantId = (int) $user->tenant_id;
        $hash = $this->service->hashCardIdentifier($tenantId, $data['card_number']);

        $card = EmoneyCard::updateOrCreate(
            ['tenant_id' => $tenantId, 'card_hash' => $hash],
            [
                'holder_user_id' => $data['holder_user_id'] ?? $user->id,
                'label' => trim($data['label']),
                'issuer_bank' => $data['issuer_bank'],
                'ownership_type' => $data['ownership_type'],
                'card_uid' => $data['card_uid'] ?? null,
                'card_number_masked' => $this->service->maskCardNumber($data['card_number']),
                'last_known_balance' => (int) ($data['last_known_balance'] ?? 0),
                'low_balance_threshold' => (int) ($data['low_balance_threshold'] ?? 100000),
                'is_active' => true,
            ]
        );

        return response()->json(['data' => $card->load('holder:id,name,email')], 201);
    }

    /** PUT /api/emoney/cards/{card} */
    public function updateCard(Request $request, EmoneyCard $card): JsonResponse
    {
        $user = $request->user();
        if ((int) $card->tenant_id !== (int) $user->tenant_id) {
            abort(404);
        }

        if ($card->holder_user_id !== $user->id && ! $this->service->canActAsFinance($user) && ! $user->isManagerLevel()) {
            abort(403, 'Tidak memiliki izin untuk mengubah kartu ini.');
        }

        $data = $request->validate([
            'label' => 'sometimes|string|max:120',
            'issuer_bank' => 'sometimes|in:mandiri,bca_flazz,bni_tapcash,bri_brizzi,other',
            'ownership_type' => 'sometimes|in:personal,company_operational',
            'holder_user_id' => 'nullable|integer|exists:users,id',
            'low_balance_threshold' => 'sometimes|integer|min:0',
            'is_active' => 'sometimes|boolean',
        ]);

        $card->update($data);

        return response()->json(['data' => $card->fresh('holder:id,name,email')]);
    }

    /** POST /api/emoney/tap */
    public function recordTap(Request $request): JsonResponse
    {
        $data = $request->validate([
            'card_number' => 'nullable|string|max:40',
            'card_uid' => 'nullable|string|max:64',
            'issuer_bank' => 'nullable|in:mandiri,bca_flazz,bni_tapcash,bri_brizzi,other',
            'ownership_type' => 'nullable|in:personal,company_operational',
            'label' => 'nullable|string|max:120',
            'balance_idr' => 'required|integer|min:0',
            'tap_context' => 'nullable|in:trip_start,clock_in,clock_out,standalone_check,topup_verify',
            'lead_id' => 'nullable|integer|exists:leads,id',
            'sales_visit_id' => 'nullable|integer|exists:sales_visits,id',
            'lat' => 'nullable|numeric|between:-90,90',
            'lng' => 'nullable|numeric|between:-180,180',
            'device_platform' => 'nullable|in:android,ios,web',
            'tapped_at' => 'nullable|date',
            'raw_apdu_meta' => 'nullable|array',
            'transactions' => 'nullable|array|max:40',
            'transactions.*.tx_type' => 'nullable|in:debit,topup,unknown',
            'transactions.*.amount_idr' => 'required_with:transactions|integer|min:0',
            'transactions.*.balance_after_idr' => 'nullable|integer|min:0',
            'transactions.*.occurred_at' => 'nullable|date',
            'transactions.*.terminal_code' => 'nullable|string|max:64',
            'transactions.*.merchant_hint' => 'nullable|string|max:120',
        ]);

        $result = $this->service->recordTap($request->user(), $data);

        return response()->json(['data' => $result], 201);
    }

    /** GET /api/emoney/cards/{card}/transactions */
    public function cardTransactions(Request $request, EmoneyCard $card): JsonResponse
    {
        $user = $request->user();
        if ((int) $card->tenant_id !== (int) $user->tenant_id) {
            abort(404);
        }

        $unclaimedOnly = $request->boolean('unclaimed_only', false);

        $txQuery = $card->transactions()
            ->when($unclaimedOnly, fn ($q) => $q->whereNull('expense_claim_item_id')->where('tx_type', 'debit'))
            ->orderByDesc('occurred_at')
            ->orderByDesc('id');

        $recentTaps = $card->tapLogs()
            ->with(['lead:id,company_name', 'user:id,name'])
            ->orderByDesc('tapped_at')
            ->limit(15)
            ->get();

        return response()->json([
            'data' => [
                'card' => $card->load('holder:id,name,email'),
                'transactions' => $txQuery->limit(50)->get(),
                'recent_taps' => $recentTaps,
            ],
        ]);
    }

    /** GET /api/emoney/claims */
    public function listClaims(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = (int) $user->tenant_id;
        $scope = $request->string('scope', 'mine')->toString();

        $query = ExpenseClaim::with([
            'requester:id,name,email',
            'manager:id,name,email',
            'card:id,label,issuer_bank,ownership_type,card_number_masked,last_known_balance',
            'lead:id,company_name',
            'items',
            'approvalLogs.actor:id,name,email',
        ])->where('tenant_id', $tenantId);

        if ($scope === 'manager_queue') {
            $query->where('status', 'submitted')->where('current_step', 'manager');
            if (! $user->isSuperAdmin() && ! $user->isExecutive()) {
                $subordinates = $user->hierarchyUserIds();
                $query->where(function ($sub) use ($user, $subordinates) {
                    $sub->where('manager_id', $user->id)
                        ->orWhereIn('user_id', array_diff($subordinates, [$user->id]));
                });
            }
        } elseif ($scope === 'finance_queue') {
            if (! $this->service->canActAsFinance($user)) {
                return response()->json(['data' => []]);
            }
            $query->whereIn('status', ['manager_approved', 'finance_approved']);
        } elseif ($scope === 'all') {
            if (! $this->service->canActAsFinance($user) && ! $user->isSuperAdmin() && ! $user->isExecutive()) {
                $allowedIds = $user->isManagerLevel() ? $user->hierarchyUserIds() : [$user->id];
                $query->whereIn('user_id', $allowedIds);
            }
        } else {
            // default: mine
            $query->where('user_id', $user->id);
        }

        if ($request->filled('status') && $request->string('status')->toString() !== 'all') {
            $query->where('status', $request->string('status')->toString());
        }
        if ($request->filled('category') && $request->string('category')->toString() !== 'all') {
            $query->where('category', $request->string('category')->toString());
        }
        if ($request->filled('claim_type') && $request->string('claim_type')->toString() !== 'all') {
            $query->where('claim_type', $request->string('claim_type')->toString());
        }

        return response()->json($query->orderByDesc('created_at')->paginate(30));
    }

    /** POST /api/emoney/claims */
    public function storeClaim(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title' => 'required|string|max:200',
            'category' => 'required|in:sales_visit,daily_operational',
            'claim_type' => 'nullable|in:reimbursement,company_card_settlement',
            'operational_purpose' => 'nullable|string|max:120',
            'notes' => 'nullable|string|max:2000',
            'emoney_card_id' => 'nullable|integer|exists:emoney_cards,id',
            'lead_id' => 'nullable|integer|exists:leads,id',
            'sales_visit_id' => 'nullable|integer|exists:sales_visits,id',
            'submit_now' => 'nullable',
            'emoney_transaction_ids' => 'nullable|array',
            'emoney_transaction_ids.*' => 'integer',
            'start_tap_log_id' => 'nullable|integer|exists:emoney_tap_logs,id',
            'end_tap_log_id' => 'nullable|integer|exists:emoney_tap_logs,id',
            'delta_description' => 'nullable|string|max:255',
            'expense_type' => 'nullable|in:toll,parking,fuel,transport,meal,other',
            'items' => 'nullable|array',
            'items.*.expense_type' => 'nullable|in:toll,parking,fuel,transport,meal,other',
            'items.*.description' => 'required_with:items|string|max:255',
            'items.*.amount_idr' => 'required_with:items|integer|min:1',
            'items.*.occurred_at' => 'nullable|date',
            'receipt_file' => 'nullable|file|max:10240|mimes:jpg,jpeg,png,webp,pdf',
        ]);

        $receiptPath = null;
        $receiptName = null;
        if ($request->hasFile('receipt_file')) {
            $file = $request->file('receipt_file');
            $receiptPath = $file->store('expense-receipts', 'public');
            $receiptName = $file->getClientOriginalName();
        }

        $claim = $this->service->createClaim($request->user(), $data, $receiptPath, $receiptName);

        return response()->json(['data' => $claim], 201);
    }

    /** GET /api/emoney/claims/{claim} */
    public function showClaim(Request $request, ExpenseClaim $claim): JsonResponse
    {
        $user = $request->user();
        if ((int) $claim->tenant_id !== (int) $user->tenant_id) {
            abort(404);
        }

        $canView = $claim->user_id === $user->id
            || $this->service->canActAsManager($claim, $user)
            || $this->service->canActAsFinance($user);

        if (! $canView) {
            abort(403, 'Tidak memiliki izin melihat klaim ini.');
        }

        return response()->json([
            'data' => $claim->load([
                'requester:id,name,email',
                'manager:id,name,email',
                'managerApprover:id,name,email',
                'financeApprover:id,name,email',
                'rejector:id,name,email',
                'card:id,label,issuer_bank,ownership_type,card_number_masked,last_known_balance',
                'lead:id,company_name,address',
                'items',
                'approvalLogs.actor:id,name,email',
            ]),
        ]);
    }

    /** POST /api/emoney/claims/{claim}/submit */
    public function submitClaim(Request $request, ExpenseClaim $claim): JsonResponse
    {
        $this->ensureTenant($request, $claim);
        $data = $request->validate(['notes' => 'nullable|string|max:1000']);
        $updated = $this->service->submitClaim($claim, $request->user(), $data['notes'] ?? null);

        return response()->json(['data' => $updated->load('approvalLogs.actor:id,name,email')]);
    }

    /** POST /api/emoney/claims/{claim}/approve-manager */
    public function approveManager(Request $request, ExpenseClaim $claim): JsonResponse
    {
        $this->ensureTenant($request, $claim);
        $data = $request->validate(['notes' => 'nullable|string|max:1000']);
        $updated = $this->service->approveByManager($claim, $request->user(), $data['notes'] ?? null);

        return response()->json(['data' => $updated->load('approvalLogs.actor:id,name,email')]);
    }

    /** POST /api/emoney/claims/{claim}/approve-finance */
    public function approveFinance(Request $request, ExpenseClaim $claim): JsonResponse
    {
        $this->ensureTenant($request, $claim);
        $data = $request->validate([
            'notes' => 'nullable|string|max:1000',
            'settle_immediately' => 'nullable|boolean',
        ]);
        $updated = $this->service->approveByFinance(
            $claim,
            $request->user(),
            $data['notes'] ?? null,
            (bool) ($data['settle_immediately'] ?? false)
        );

        return response()->json(['data' => $updated->load('approvalLogs.actor:id,name,email')]);
    }

    /** POST /api/emoney/claims/{claim}/settle */
    public function settleClaim(Request $request, ExpenseClaim $claim): JsonResponse
    {
        $this->ensureTenant($request, $claim);
        $data = $request->validate(['notes' => 'nullable|string|max:1000']);
        $updated = $this->service->settleClaim($claim, $request->user(), $data['notes'] ?? null);

        return response()->json(['data' => $updated->load('approvalLogs.actor:id,name,email')]);
    }

    /** POST /api/emoney/claims/{claim}/reject */
    public function rejectClaim(Request $request, ExpenseClaim $claim): JsonResponse
    {
        $this->ensureTenant($request, $claim);
        $data = $request->validate(['reason' => 'required|string|min:3|max:1000']);
        $updated = $this->service->rejectClaim($claim, $request->user(), $data['reason']);

        return response()->json(['data' => $updated->load('approvalLogs.actor:id,name,email')]);
    }

    /** GET /api/emoney/claims/{claim}/receipt */
    public function downloadReceipt(Request $request, ExpenseClaim $claim)
    {
        $this->ensureTenant($request, $claim);
        if (! $claim->receipt_file_path || ! Storage::disk('public')->exists($claim->receipt_file_path)) {
            return response()->json(['message' => 'Receipt file not found.'], 404);
        }

        return Storage::disk('public')->response($claim->receipt_file_path, $claim->receipt_file_name ?: basename($claim->receipt_file_path));
    }

    private function ensureTenant(Request $request, ExpenseClaim $claim): void
    {
        if ((int) $claim->tenant_id !== (int) $request->user()->tenant_id) {
            abort(404);
        }
    }
}
