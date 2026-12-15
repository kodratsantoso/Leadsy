<?php
 
namespace App\Http\Controllers\Api;
 
use App\Http\Controllers\Controller;
use App\Models\LeadQuotation;
use App\Models\WorkflowDefinition;
use App\Models\Lead;
use App\Models\LeadSalesOrder;
use App\Models\LeadActivity;
use App\Models\CurrencySetting;
use App\Models\User;
use App\Services\AuditService;
use App\Traits\CalculatesOrderTotals;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
 
class LeadOrderToCashController extends Controller
{
    use CalculatesOrderTotals;

    // === QUOTATION ===
 

 
    private function isValidQuotationTransition(string $current, string $target): bool
    {
        if ($current === $target) {
            return true;
        }
 
        $transitions = [
            'draft' => ['submitted', 'cancelled'],
            'submitted' => ['approved', 'rejected', 'cancelled'],
            'approved' => ['sent', 'converted', 'cancelled'],
            'sent' => ['accepted', 'expired', 'cancelled'],
            'accepted' => ['converted', 'cancelled'],
            'rejected' => ['cancelled'],
            'expired' => ['cancelled'],
            'converted' => [],
            'cancelled' => [],
        ];
 
        return in_array($target, $transitions[$current] ?? []);
    }

    private function isValidSalesOrderTransition(string $current, string $target): bool
    {
        if ($current === $target) {
            return true;
        }
 
        $transitions = [
            'draft' => ['confirmed', 'cancelled'],
            'confirmed' => ['fulfilled', 'cancelled'],
            'fulfilled' => ['closed'],
            'closed' => [],
            'cancelled' => [],
        ];
 
        return in_array($target, $transitions[$current] ?? []);
    }
 
    // === QUOTATION ===
    
    public function getQuotations($id)
    {
        $lead = Lead::findOrFail($id);
        return response()->json([
            'data' => $lead->quotations()
                ->with(['items', 'createdBy:id,name', 'approvedBy:id,name', 'contact', 'salesOwner', 'presalesOwner', 'workflowState.outgoingTransitions.destinationState'])
                ->orderByDesc('created_at')
                ->get()
        ]);
    }
 
    public function storeQuotation(Request $request, $id)
    {
        $lead = Lead::findOrFail($id);
        $currency = $this->getCurrencyOrError();
        
        $validated = $request->validate([
            'quotation_type' => 'required|string|in:new,renewal,expansion,upsell,cross-sell,add-on',
            'quotation_date' => 'required|date',
            'valid_until' => 'nullable|date|after_or_equal:quotation_date',
            'customer_name' => 'nullable|string',
            'billing_entity' => 'nullable|string',
            'notes' => 'nullable|string',
            'terms_conditions' => 'nullable|string',
            
            // New NetSuite fields
            'contact_id' => 'nullable|exists:lead_contacts,id',
            'sales_owner_id' => 'nullable|exists:users,id',
            'presales_owner_id' => 'nullable|exists:users,id',
            'payment_terms' => 'nullable|string',
            'billing_frequency' => 'nullable|string',
            'contract_start_date' => 'nullable|date',
            'contract_end_date' => 'nullable|date|after_or_equal:contract_start_date',
            'expected_close_date' => 'nullable|date',
            'probability' => 'nullable|integer|min:0|max:100',
            'forecast_type' => 'nullable|string|in:Omitted,Pipeline,Best Case,Commit',
            'tax_included' => 'nullable|boolean',
            'header_discount_type' => 'nullable|string|in:amount,percentage',
            'header_discount_value' => 'nullable|numeric|min:0',
            'other_cost' => 'nullable|numeric|min:0',
            'scope_of_work' => 'nullable|string',
            'exclusions' => 'nullable|string',
            'delivery_timeline' => 'nullable|string',
            'warranty_support_terms' => 'nullable|string',
            'customer_notes' => 'nullable|string',
            'internal_notes' => 'nullable|string',
            'approval_status' => 'nullable|string|in:not_required,pending,approved,rejected',
            'bank_account_id' => 'nullable|exists:company_bank_accounts,id',
 
            // Items validation
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'nullable|exists:products,id',
            'items.*.product_tier_id' => 'nullable|exists:product_tiers,id',
            'items.*.pricing_model' => 'nullable|string',
            'items.*.price_source' => 'nullable|string',
            'items.*.tax_code_id' => 'nullable|exists:tax_codes,id',
            'items.*.withholding_tax_code_id' => 'nullable|exists:withholding_tax_codes,id',
            'items.*.withholding_tax_rate' => 'nullable|numeric|min:0',
            'items.*.item_name' => 'required|string',
            'items.*.description' => 'nullable|string',
            'items.*.quantity' => 'required|numeric|min:0.01',
            'items.*.unit' => 'nullable|string',
            'items.*.unit_price' => 'required|numeric|min:0',
            'items.*.billing_period' => 'required|string|in:one_time,monthly,quarterly,yearly',
            'items.*.line_discount_type' => 'nullable|string|in:amount,percentage',
            'items.*.line_discount_value' => 'nullable|numeric|min:0',
            'items.*.tax_code' => 'nullable|string',
            'items.*.tax_rate' => 'nullable|numeric|min:0',
            'items.*.start_date' => 'nullable|date',
            'items.*.end_date' => 'nullable|date|after_or_equal:items.*.start_date',
            'items.*.duration_value' => 'nullable|integer',
            'items.*.duration_unit' => 'nullable|string',
            'items.*.sort_order' => 'nullable|integer',
        ]);
 
        // SaaS Product Tier validation check
        $requireTierSetting = \App\Models\ItemSetting::where('setting_key', 'require_product_tier_for_saas_product')->first();
        $requireTier = $requireTierSetting && isset($requireTierSetting->setting_value_json['enabled']) 
            ? (bool)$requireTierSetting->setting_value_json['enabled'] 
            : false;
 
        foreach ($validated['items'] as $item) {
            if ($item['product_id'] ?? null) {
                $product = \App\Models\Product::find($item['product_id']);
                if ($requireTier && $product && str_contains(strtolower($product->category ?? ''), 'saas')) {
                    if (empty($item['product_tier_id'])) {
                        return response()->json([
                            'message' => "Product Tier is required for SaaS product: {$product->name}."
                        ], 422);
                    }
                }
            }
        }
 
        try {
            $totals = $this->calculateTotals(
                $validated['items'], 
                $validated['header_discount_type'] ?? null, 
                (float)($validated['header_discount_value'] ?? 0),
                (float)($validated['other_cost'] ?? 0)
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
 
        return DB::transaction(function () use ($lead, $validated, $totals, $currency) {
            // Check for active workflow
            $tenantId = Auth::user()->tenant_id;
            $activeWorkflow = WorkflowDefinition::where('tenant_id', $tenantId)
                ->where('base_record_type', 'LeadQuotation')
                ->where('status', 'active')
                ->with(['versions' => function ($q) {
                    $q->where('is_active', true)->with(['states' => function ($sq) {
                        $sq->where('type', 'ENTRY');
                    }]);
                }])
                ->first();

            $entryStateId = null;
            if ($activeWorkflow && $activeWorkflow->versions->isNotEmpty()) {
                $activeVersion = $activeWorkflow->versions->first();
                $entryState = $activeVersion->states->first();
                if ($entryState) {
                    $entryStateId = $entryState->id;
                }
            }

            $quotationNumber = app(\App\Services\Setting\DocumentNumberingService::class)->getNextNumber('quotation', $tenantId);

            $quotation = $lead->quotations()->create([
                'quotation_number' => $quotationNumber,
                'quotation_type' => $validated['quotation_type'],
                'quotation_status' => 'draft',
                'workflow_state_id' => $entryStateId,
                'quotation_date' => $validated['quotation_date'],
                'valid_until' => $validated['valid_until'] ?? null,
                'customer_name' => $validated['customer_name'] ?? $lead->company_name,
                'billing_entity' => $validated['billing_entity'] ?? null,
                'currency' => $currency->code,
                'subtotal_amount' => $totals['subtotal'],
                'discount_amount' => $totals['header_discount_amount'],
                'tax_amount' => $totals['tax_amount'],
                'total_withholding_tax' => $totals['total_withholding_tax'],
                'grand_total_before_wht' => $totals['grand_total_before_wht'],
                'total_amount' => $totals['total'],
                'notes' => $validated['notes'] ?? null,
                'terms_conditions' => $validated['terms_conditions'] ?? null,
                'created_by' => Auth::id(),
 
                // Extended Fields
                'contact_id' => $validated['contact_id'] ?? null,
                'sales_owner_id' => $validated['sales_owner_id'] ?? $lead->owner_id ?? null,
                'presales_owner_id' => $validated['presales_owner_id'] ?? null,
                'payment_terms' => $validated['payment_terms'] ?? null,
                'billing_frequency' => $validated['billing_frequency'] ?? null,
                'contract_start_date' => $validated['contract_start_date'] ?? null,
                'contract_end_date' => $validated['contract_end_date'] ?? null,
                'expected_close_date' => $validated['expected_close_date'] ?? null,
                'probability' => $validated['probability'] ?? null,
                'forecast_type' => $validated['forecast_type'] ?? null,
                'tax_included' => $validated['tax_included'] ?? false,
                'header_discount_type' => $validated['header_discount_type'] ?? null,
                'header_discount_value' => $validated['header_discount_value'] ?? null,
                'header_discount_amount' => $totals['header_discount_amount'],
                'total_line_discount' => $totals['total_line_discount'],
                'other_cost' => $validated['other_cost'] ?? 0,
                'scope_of_work' => $validated['scope_of_work'] ?? null,
                'exclusions' => $validated['exclusions'] ?? null,
                'delivery_timeline' => $validated['delivery_timeline'] ?? null,
                'warranty_support_terms' => $validated['warranty_support_terms'] ?? null,
                'customer_notes' => $validated['customer_notes'] ?? null,
                'internal_notes' => $validated['internal_notes'] ?? null,
                'approval_status' => $validated['approval_status'] ?? 'not_required',
                'bank_account_id' => $validated['bank_account_id'] ?? null,
            ]);
 
            foreach ($totals['items'] as $item) {
                $quotation->items()->create([
                    'product_id' => $item['product_id'] ?? null,
                    'product_tier_id' => $item['product_tier_id'] ?? null,
                    'pricing_model' => $item['pricing_model'] ?? null,
                    'price_source' => $item['price_source'] ?? null,
                    'tax_code_id' => $item['tax_code_id'] ?? null,
                    'withholding_tax_code_id' => $item['withholding_tax_code_id'] ?? null,
                    'withholding_tax_rate' => $item['withholding_tax_rate'] ?? 0,
                    'withholding_tax_amount' => $item['withholding_tax_amount'] ?? 0,
                    'line_total_before_wht' => $item['line_total_before_wht'] ?? 0,
                    'line_total_after_wht' => $item['line_total_after_wht'] ?? 0,
                    'item_name' => $item['item_name'],
                    'description' => $item['description'] ?? null,
                    'quantity' => $item['quantity'],
                    'unit_price' => $item['unit_price'],
                    'discount_amount' => $item['line_discount_amount'] ?? 0,
                    'tax_amount' => $item['tax_amount'] ?? 0,
                    'total_amount' => $item['total_amount'],
                    'billing_period' => $item['billing_period'],
                    'start_date' => $item['start_date'] ?? null,
                    'end_date' => $item['end_date'] ?? null,
                    'duration_value' => $item['duration_value'] ?? null,
                    'duration_unit' => $item['duration_unit'] ?? null,
 
                    // Extended line-item fields
                    'unit' => $item['unit'] ?? null,
                    'line_discount_type' => $item['line_discount_type'] ?? null,
                    'line_discount_value' => $item['line_discount_value'] ?? null,
                    'line_discount_amount' => $item['line_discount_amount'] ?? 0,
                    'tax_code' => $item['tax_code'] ?? null,
                    'tax_rate' => $item['tax_rate'] ?? 0,
                    'sort_order' => $item['sort_order'] ?? 0,
                ]);
            }
 
            LeadActivity::create([
                'lead_id' => $lead->id,
                'activity_type' => 'Quotation Created',
                'description' => "Quotation {$quotation->quotation_number} created with total amount " . number_format($quotation->total_amount, 2) . " {$quotation->currency}.",
                'activity_date' => now(),
                'user_id' => Auth::id(),
            ]);
 
            AuditService::logCreated('quotations', $quotation);
 
            return response()->json(['data' => $quotation->load('items')], 201);
        });
    }
 
    protected function authorizeQuotationAccess(LeadQuotation $quotation): void
    {
        $user = auth()->user() ?? auth('sanctum')->user();
        if (! $user instanceof User) {
            abort(401, 'Unauthenticated.');
        }

        $lead = Lead::withoutGlobalScopes()->find($quotation->lead_id);
        $activeTenantId = (int) (\App\Support\TenantContext::getTenantId() ?? $user->tenant_id ?? -1);
        if (! $lead || (int) $lead->tenant_id !== $activeTenantId || ! $user->hasRegisteredEmailInTenant((int) $lead->tenant_id)) {
            abort(403, 'Unauthorized access to quotation belonging to another tenant.');
        }
    }

    protected function authorizeSalesOrderAccess(LeadSalesOrder $order): void
    {
        $user = auth()->user() ?? auth('sanctum')->user();
        if (! $user instanceof User) {
            abort(401, 'Unauthenticated.');
        }

        $lead = Lead::withoutGlobalScopes()->find($order->lead_id);
        $activeTenantId = (int) (\App\Support\TenantContext::getTenantId() ?? $user->tenant_id ?? -1);
        if (! $lead || (int) $lead->tenant_id !== $activeTenantId || ! $user->hasRegisteredEmailInTenant((int) $lead->tenant_id)) {
            abort(403, 'Unauthorized access to sales order belonging to another tenant.');
        }
    }

    public function showQuotation($id)
    {
        $quotation = LeadQuotation::with(['items', 'createdBy:id,name', 'approvedBy:id,name', 'contact', 'salesOwner', 'presalesOwner'])->findOrFail($id);
        $this->authorizeQuotationAccess($quotation);
        return response()->json(['data' => $quotation]);
    }
 
    public function updateQuotation(Request $request, $id)
    {
        $quotation = LeadQuotation::findOrFail($id);
        $this->authorizeQuotationAccess($quotation);
 
        $validated = $request->validate([
            'quotation_type' => 'required|string|in:new,renewal,expansion,upsell,cross-sell,add-on',
            'quotation_date' => 'required|date',
            'valid_until' => 'nullable|date|after_or_equal:quotation_date',
            'customer_name' => 'nullable|string',
            'billing_entity' => 'nullable|string',
            'notes' => 'nullable|string',
            'terms_conditions' => 'nullable|string',
            
            // New NetSuite fields
            'contact_id' => 'nullable|exists:lead_contacts,id',
            'sales_owner_id' => 'nullable|exists:users,id',
            'presales_owner_id' => 'nullable|exists:users,id',
            'payment_terms' => 'nullable|string',
            'billing_frequency' => 'nullable|string',
            'contract_start_date' => 'nullable|date',
            'contract_end_date' => 'nullable|date|after_or_equal:contract_start_date',
            'expected_close_date' => 'nullable|date',
            'probability' => 'nullable|integer|min:0|max:100',
            'forecast_type' => 'nullable|string|in:Omitted,Pipeline,Best Case,Commit',
            'tax_included' => 'nullable|boolean',
            'header_discount_type' => 'nullable|string|in:amount,percentage',
            'header_discount_value' => 'nullable|numeric|min:0',
            'other_cost' => 'nullable|numeric|min:0',
            'scope_of_work' => 'nullable|string',
            'exclusions' => 'nullable|string',
            'delivery_timeline' => 'nullable|string',
            'warranty_support_terms' => 'nullable|string',
            'customer_notes' => 'nullable|string',
            'internal_notes' => 'nullable|string',
            'approval_status' => 'nullable|string|in:not_required,pending,approved,rejected',
            'bank_account_id' => 'nullable|exists:company_bank_accounts,id',
 
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'nullable|exists:products,id',
            'items.*.product_tier_id' => 'nullable|exists:product_tiers,id',
            'items.*.pricing_model' => 'nullable|string',
            'items.*.price_source' => 'nullable|string',
            'items.*.tax_code_id' => 'nullable|exists:tax_codes,id',
            'items.*.withholding_tax_code_id' => 'nullable|exists:withholding_tax_codes,id',
            'items.*.withholding_tax_rate' => 'nullable|numeric|min:0',
            'items.*.item_name' => 'required|string',
            'items.*.description' => 'nullable|string',
            'items.*.quantity' => 'required|numeric|min:0.01',
            'items.*.unit' => 'nullable|string',
            'items.*.unit_price' => 'required|numeric|min:0',
            'items.*.billing_period' => 'required|string|in:one_time,monthly,quarterly,yearly',
            'items.*.line_discount_type' => 'nullable|string|in:amount,percentage',
            'items.*.line_discount_value' => 'nullable|numeric|min:0',
            'items.*.tax_code' => 'nullable|string',
            'items.*.tax_rate' => 'nullable|numeric|min:0',
            'items.*.start_date' => 'nullable|date',
            'items.*.end_date' => 'nullable|date|after_or_equal:items.*.start_date',
            'items.*.duration_value' => 'nullable|integer',
            'items.*.duration_unit' => 'nullable|string',
            'items.*.sort_order' => 'nullable|integer',
        ]);
 
        // SaaS Product Tier validation check
        $requireTierSetting = \App\Models\ItemSetting::where('setting_key', 'require_product_tier_for_saas_product')->first();
        $requireTier = $requireTierSetting && isset($requireTierSetting->setting_value_json['enabled']) 
            ? (bool)$requireTierSetting->setting_value_json['enabled'] 
            : false;
 
        foreach ($validated['items'] as $item) {
            if ($item['product_id'] ?? null) {
                $product = \App\Models\Product::find($item['product_id']);
                if ($requireTier && $product && str_contains(strtolower($product->category ?? ''), 'saas')) {
                    if (empty($item['product_tier_id'])) {
                        return response()->json([
                            'message' => "Product Tier is required for SaaS product: {$product->name}."
                        ], 422);
                    }
                }
            }
        }
 
        try {
            $totals = $this->calculateTotals(
                $validated['items'], 
                $validated['header_discount_type'] ?? null, 
                (float)($validated['header_discount_value'] ?? 0),
                (float)($validated['other_cost'] ?? 0)
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
 
        $original = $quotation->toArray();
 
        return DB::transaction(function () use ($quotation, $validated, $totals, $original) {
            $quotation->update([
                'quotation_type' => $validated['quotation_type'],
                'quotation_date' => $validated['quotation_date'],
                'valid_until' => $validated['valid_until'] ?? null,
                'customer_name' => $validated['customer_name'] ?? $quotation->customer_name,
                'billing_entity' => $validated['billing_entity'] ?? null,
                'subtotal_amount' => $totals['subtotal'],
                'discount_amount' => $totals['header_discount_amount'],
                'tax_amount' => $totals['tax_amount'],
                'total_withholding_tax' => $totals['total_withholding_tax'],
                'grand_total_before_wht' => $totals['grand_total_before_wht'],
                'total_amount' => $totals['total'],
                'notes' => $validated['notes'] ?? null,
                'terms_conditions' => $validated['terms_conditions'] ?? null,
 
                // Extended fields
                'contact_id' => $validated['contact_id'] ?? null,
                'sales_owner_id' => $validated['sales_owner_id'] ?? null,
                'presales_owner_id' => $validated['presales_owner_id'] ?? null,
                'payment_terms' => $validated['payment_terms'] ?? null,
                'billing_frequency' => $validated['billing_frequency'] ?? null,
                'contract_start_date' => $validated['contract_start_date'] ?? null,
                'contract_end_date' => $validated['contract_end_date'] ?? null,
                'expected_close_date' => $validated['expected_close_date'] ?? null,
                'probability' => $validated['probability'] ?? null,
                'forecast_type' => $validated['forecast_type'] ?? null,
                'tax_included' => $validated['tax_included'] ?? false,
                'header_discount_type' => $validated['header_discount_type'] ?? null,
                'header_discount_value' => $validated['header_discount_value'] ?? null,
                'header_discount_amount' => $totals['header_discount_amount'],
                'total_line_discount' => $totals['total_line_discount'],
                'other_cost' => $validated['other_cost'] ?? 0,
                'scope_of_work' => $validated['scope_of_work'] ?? null,
                'exclusions' => $validated['exclusions'] ?? null,
                'delivery_timeline' => $validated['delivery_timeline'] ?? null,
                'warranty_support_terms' => $validated['warranty_support_terms'] ?? null,
                'customer_notes' => $validated['customer_notes'] ?? null,
                'internal_notes' => $validated['internal_notes'] ?? null,
                'approval_status' => $validated['approval_status'] ?? 'not_required',
                'bank_account_id' => $validated['bank_account_id'] ?? null,
            ]);
 
            $quotation->items()->delete();
 
            foreach ($totals['items'] as $item) {
                $quotation->items()->create([
                    'product_id' => $item['product_id'] ?? null,
                    'product_tier_id' => $item['product_tier_id'] ?? null,
                    'pricing_model' => $item['pricing_model'] ?? null,
                    'price_source' => $item['price_source'] ?? null,
                    'tax_code_id' => $item['tax_code_id'] ?? null,
                    'withholding_tax_code_id' => $item['withholding_tax_code_id'] ?? null,
                    'withholding_tax_rate' => $item['withholding_tax_rate'] ?? 0,
                    'withholding_tax_amount' => $item['withholding_tax_amount'] ?? 0,
                    'line_total_before_wht' => $item['line_total_before_wht'] ?? 0,
                    'line_total_after_wht' => $item['line_total_after_wht'] ?? 0,
                    'item_name' => $item['item_name'],
                    'description' => $item['description'] ?? null,
                    'quantity' => $item['quantity'],
                    'unit_price' => $item['unit_price'],
                    'discount_amount' => $item['line_discount_amount'] ?? 0,
                    'tax_amount' => $item['tax_amount'] ?? 0,
                    'total_amount' => $item['total_amount'],
                    'billing_period' => $item['billing_period'],
                    'start_date' => $item['start_date'] ?? null,
                    'end_date' => $item['end_date'] ?? null,
                    'duration_value' => $item['duration_value'] ?? null,
                    'duration_unit' => $item['duration_unit'] ?? null,
 
                    // Extended line-item fields
                    'unit' => $item['unit'] ?? null,
                    'line_discount_type' => $item['line_discount_type'] ?? null,
                    'line_discount_value' => $item['line_discount_value'] ?? null,
                    'line_discount_amount' => $item['line_discount_amount'] ?? 0,
                    'tax_code' => $item['tax_code'] ?? null,
                    'tax_rate' => $item['tax_rate'] ?? 0,
                    'sort_order' => $item['sort_order'] ?? 0,
                ]);
            }
 
            LeadActivity::create([
                'lead_id' => $quotation->lead_id,
                'activity_type' => 'Quotation Updated',
                'description' => "Quotation {$quotation->quotation_number} updated.",
                'activity_date' => now(),
                'user_id' => Auth::id(),
            ]);
 
            AuditService::logUpdated('quotations', $quotation, $original);
 
            return response()->json(['data' => $quotation->load('items')]);
        });
    }
 
    public function destroyQuotation($id)
    {
        $quotation = LeadQuotation::findOrFail($id);
        $this->authorizeQuotationAccess($quotation);
 
        DB::transaction(function () use ($quotation) {
            $quotation->items()->delete();
            $quotation->delete();
 
            LeadActivity::create([
                'lead_id' => $quotation->lead_id,
                'activity_type' => 'Quotation Deleted',
                'description' => "Quotation {$quotation->quotation_number} was deleted.",
                'activity_date' => now(),
                'user_id' => Auth::id(),
            ]);
 
            AuditService::logDeleted('quotations', $quotation);
        });
 
        return response()->json(['message' => 'Quotation deleted successfully.']);
    }
 
    public function acceptQuotation($id)
    {
        return $this->updateQuotationStatusDirect($id, 'accepted');
    }
 
    public function rejectQuotation($id)
    {
        return $this->updateQuotationStatusDirect($id, 'rejected');
    }
 
    public function updateQuotationStatus(Request $request, $id)
    {
        $request->validate(['status' => 'required|string']);
        return $this->updateQuotationStatusDirect($id, $request->input('status'));
    }
 
    private function updateQuotationStatusDirect($id, string $targetStatus)
    {
        $quotation = LeadQuotation::findOrFail($id);
        $this->authorizeQuotationAccess($quotation);
        $currentStatus = $quotation->quotation_status;
 
        if (!$this->isValidQuotationTransition($currentStatus, $targetStatus)) {
            return response()->json([
                'message' => "Invalid status transition from {$currentStatus} to {$targetStatus}."
            ], 422);
        }
 
        $original = $quotation->toArray();
 
        $updateData = ['quotation_status' => $targetStatus];
        if ($targetStatus === 'accepted') {
            $updateData['accepted_at'] = now();
        } elseif ($targetStatus === 'rejected') {
            $updateData['rejected_at'] = now();
        } elseif ($targetStatus === 'sent') {
            $updateData['sent_at'] = now();
        }
 
        $quotation->update($updateData);
 
        LeadActivity::create([
            'lead_id' => $quotation->lead_id,
            'activity_type' => 'Quotation Status Changed',
            'description' => "Quotation {$quotation->quotation_number} status changed from {$currentStatus} to {$targetStatus}.",
            'activity_date' => now(),
            'user_id' => Auth::id(),
        ]);
 
        AuditService::logUpdated('quotations', $quotation, $original);
 
        return response()->json(['data' => $quotation]);
    }
 
    public function convertToSalesOrder($id)
    {
        $quotation = LeadQuotation::with('items')->findOrFail($id);
        $this->authorizeQuotationAccess($quotation);
 
        if (!in_array($quotation->quotation_status, ['approved', 'accepted'])) {
            return response()->json(['message' => 'Quotation must be Approved or Accepted first.'], 400);
        }
 
        // Prevent duplicate conversions
        $duplicateExists = LeadSalesOrder::where('quotation_id', $quotation->id)
            ->where('order_status', '!=', 'cancelled')
            ->exists();
        if ($duplicateExists) {
            return response()->json(['message' => 'This quotation has already been converted to an active Sales Order.'], 400);
        }
 
        return DB::transaction(function () use ($quotation) {
            $tenantId = \App\Support\TenantContext::requireTenantId(auth()->user() ?? auth('sanctum')->user());
            $soNumber = app(\App\Services\Setting\DocumentNumberingService::class)->getNextNumber('sales_order', $tenantId);

            $order = LeadSalesOrder::create([
                'lead_id' => $quotation->lead_id,
                'quotation_id' => $quotation->id,
                'sales_order_number' => $soNumber,
                'order_type' => $quotation->quotation_type,
                'order_status' => 'draft',
                'order_date' => now()->toDateString(),
                'customer_name' => $quotation->customer_name,
                'billing_entity' => $quotation->billing_entity,
                'currency' => $quotation->currency,
                'subtotal_amount' => $quotation->subtotal_amount,
                'discount_amount' => $quotation->discount_amount,
                'tax_amount' => $quotation->tax_amount,
                'total_withholding_tax' => $quotation->total_withholding_tax,
                'grand_total_before_wht' => $quotation->grand_total_before_wht,
                'total_amount' => $quotation->total_amount,
                'created_by' => Auth::id(),

                // Extended NetSuite columns copied from Quotation
                'source_type' => 'quotation_conversion',
                'contact_id' => $quotation->contact_id,
                'sales_owner_id' => $quotation->sales_owner_id,
                'presales_owner_id' => $quotation->presales_owner_id,
                'payment_terms' => $quotation->payment_terms,
                'payment_term_id' => $quotation->payment_term_id,
                'payment_term_type' => $quotation->payment_term_type ?? 'calendar',
                'first_invoice_date' => $quotation->first_invoice_date ?? now()->toDateString(),
                'billing_schedules_json' => $quotation->billing_schedules_json,
                'billing_frequency' => $quotation->billing_frequency,
                'contract_start_date' => $quotation->contract_start_date,
                'contract_end_date' => $quotation->contract_end_date,
                'expected_fulfillment_date' => $quotation->contract_start_date,
                'tax_included' => $quotation->tax_included,
                'header_discount_type' => $quotation->header_discount_type,
                'header_discount_value' => $quotation->header_discount_value,
                'header_discount_amount' => $quotation->header_discount_amount,
                'total_line_discount' => $quotation->total_line_discount,
                'other_cost' => $quotation->other_cost,
                'scope_of_work' => $quotation->scope_of_work,
                'exclusions' => $quotation->exclusions,
                'delivery_timeline' => $quotation->delivery_timeline,
                'warranty_support_terms' => $quotation->warranty_support_terms,
                'customer_notes' => $quotation->customer_notes,
                'internal_notes' => $quotation->internal_notes,
                'terms_conditions' => $quotation->terms_conditions,
                'industry' => $quotation->lead?->industry,
                'business_category' => $quotation->lead?->business_category_name,
            ]);

            foreach ($quotation->items as $item) {
                $order->items()->create([
                    'quotation_item_id' => $item->id,
                    'product_id' => $item->product_id,
                    'product_tier_id' => $item->product_tier_id,
                    'item_name' => $item->item_name,
                    'description' => $item->description,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'discount_amount' => $item->discount_amount,
                    'tax_amount' => $item->tax_amount,
                    'total_amount' => $item->total_amount,
                    'billing_period' => $item->billing_period,
                    
                    'pricing_model' => $item->pricing_model,
                    'billing_cycle' => $item->billing_period,
                    'price_source' => $item->price_source,
                    'tax_code_id' => $item->tax_code_id,
                    'tax_rate' => $item->tax_rate,
                    'withholding_tax_code_id' => $item->withholding_tax_code_id,
                    'withholding_tax_rate' => $item->withholding_tax_rate,
                    'withholding_tax_amount' => $item->withholding_tax_amount,
                    'line_total_before_wht' => $item->line_total_before_wht,
                    'line_total_after_wht' => $item->line_total_after_wht,
                    'duration_value' => $item->duration_value,
                    'duration_unit' => $item->duration_unit,
                    'start_date' => $item->start_date,
                    'end_date' => $item->end_date,

                    // Extended NetSuite columns copied from QuotationItem
                    'unit' => $item->unit,
                    'line_discount_type' => $item->line_discount_type,
                    'line_discount_value' => $item->line_discount_value,
                    'line_discount_amount' => $item->line_discount_amount,
                    'tax_code' => $item->tax_code,
                    'sort_order' => $item->sort_order,
                    'service_start_date' => $item->start_date,
                    'service_end_date' => $item->end_date,
                ]);
            }
 
            // Generate billing schedules for the new Sales Order
            try {
                app(\App\Services\Finance\BillingScheduleService::class)->generateSchedulesForSalesOrder($order);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("Could not auto-generate billing schedules for SO {$order->id}: " . $e->getMessage());
            }

            // Update Quotation Status to converted
            $originalQuotation = $quotation->toArray();
            $quotation->update([
                'quotation_status' => 'converted',
                'converted_sales_order_id' => $order->id,
            ]);
 
            LeadActivity::create([
                'lead_id' => $quotation->lead_id,
                'activity_type' => 'Quotation Converted',
                'description' => "Quotation {$quotation->quotation_number} was converted to Sales Order {$order->sales_order_number}.",
                'activity_date' => now(),
                'user_id' => Auth::id(),
            ]);
 
            AuditService::logCreated('sales_orders', $order);
            AuditService::logUpdated('quotations', $quotation, $originalQuotation);
 
            return response()->json(['data' => $order->load('items')], 201);
        });
    }
 
    // === SALES ORDER ===
 
    public function getSalesOrders($id)
    {
        $lead = Lead::findOrFail($id);
        return response()->json([
            'data' => $lead->salesOrders()->with(['items', 'createdBy:id,name', 'confirmedBy:id,name'])->orderByDesc('created_at')->get()
        ]);
    }
 
    public function storeSalesOrder(Request $request, $id)
    {
        $lead = Lead::findOrFail($id);
        $currency = $this->getCurrencyOrError();
 
        $validated = $request->validate([
            'order_type' => 'required|string|in:new,renewal,expansion,upsell,cross_sell,add_on',
            'order_date' => 'required|date',
            'customer_name' => 'nullable|string',
            'billing_entity' => 'nullable|string',
            'contact_id' => 'nullable|exists:lead_contacts,id',
            'sales_owner_id' => 'nullable|exists:users,id',
            'presales_owner_id' => 'nullable|exists:users,id',
            'account_manager_id' => 'nullable|exists:users,id',
            'spk_number' => 'nullable|string',
            'customer_po_number' => 'nullable|string',
            'expected_fulfillment_date' => 'nullable|date',
            'sales_effective_date' => 'nullable|date',
            'payment_terms' => 'nullable|string',
            'payment_term_id' => 'nullable|exists:payment_terms,id',
            'payment_term_type' => 'nullable|string|in:calendar,milestone',
            'first_invoice_date' => 'nullable|date',
            'billing_frequency' => 'nullable|string',
            'tax_included' => 'nullable|boolean',
            'header_discount_type' => 'nullable|string|in:amount,percentage',
            'header_discount_value' => 'nullable|numeric|min:0',
            'other_cost' => 'nullable|numeric|min:0',
            'scope_of_work' => 'nullable|string',
            'exclusions' => 'nullable|string',
            'delivery_timeline' => 'nullable|string',
            'warranty_support_terms' => 'nullable|string',
            'customer_notes' => 'nullable|string',
            'internal_notes' => 'nullable|string',
            'terms_conditions' => 'nullable|string',
            'department' => 'nullable|string',
            'cost_center' => 'nullable|string',
            'location' => 'nullable|string',
            'bank_account_id' => 'nullable|exists:company_bank_accounts,id',

            'items' => 'required|array|min:1',
            'items.*.product_id' => 'nullable|exists:products,id',
            'items.*.product_tier_id' => 'nullable|exists:product_tiers,id',
            'items.*.pricing_model' => 'nullable|string',
            'items.*.price_source' => 'nullable|string',
            'items.*.tax_code_id' => 'nullable|exists:tax_codes,id',
            'items.*.withholding_tax_code_id' => 'nullable|exists:withholding_tax_codes,id',
            'items.*.withholding_tax_rate' => 'nullable|numeric|min:0',
            'items.*.item_name' => 'required|string',
            'items.*.description' => 'nullable|string',
            'items.*.quantity' => 'required|numeric|min:0.01',
            'items.*.unit' => 'nullable|string',
            'items.*.unit_price' => 'required|numeric|min:0',
            'items.*.billing_period' => 'required|string|in:one_time,monthly,quarterly,yearly',
            'items.*.line_discount_type' => 'nullable|string|in:amount,percentage',
            'items.*.line_discount_value' => 'nullable|numeric|min:0',
            'items.*.tax_code' => 'nullable|string',
            'items.*.tax_rate' => 'nullable|numeric|min:0',
            'items.*.start_date' => 'nullable|date',
            'items.*.end_date' => 'nullable|date|after_or_equal:items.*.start_date',
            'items.*.duration_value' => 'nullable|integer',
            'items.*.duration_unit' => 'nullable|string',
            'items.*.sort_order' => 'nullable|integer',
        ]);

        $totalsCalculated = [];
        foreach ($validated['items'] as $item) {
            $totalsCalculated[] = [
                'quantity' => $item['quantity'],
                'unit_price' => $item['unit_price'],
                'line_discount_type' => $item['line_discount_type'] ?? 'none',
                'line_discount_value' => $item['line_discount_value'] ?? 0,
                'tax_rate' => $item['tax_rate'] ?? 0,
                'withholding_tax_rate' => $item['withholding_tax_rate'] ?? 0,
                'product_id' => $item['product_id'] ?? null,
                'product_tier_id' => $item['product_tier_id'] ?? null,
                'pricing_model' => $item['pricing_model'] ?? null,
                'price_source' => $item['price_source'] ?? null,
                'tax_code_id' => $item['tax_code_id'] ?? null,
                'withholding_tax_code_id' => $item['withholding_tax_code_id'] ?? null,
                'item_name' => $item['item_name'],
                'description' => $item['description'] ?? null,
                'billing_period' => $item['billing_period'],
                'duration_value' => $item['duration_value'] ?? null,
                'duration_unit' => $item['duration_unit'] ?? null,
            ];
        }

        try {
            $totals = $this->calculateTotals(
                $totalsCalculated,
                $validated['header_discount_type'] ?? null,
                (float) ($validated['header_discount_value'] ?? 0),
                (float) ($validated['other_cost'] ?? 0)
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return DB::transaction(function () use ($lead, $validated, $totals, $currency) {
            $tenantId = \App\Support\TenantContext::requireTenantId(auth()->user() ?? auth('sanctum')->user());
            $soNumber = app(\App\Services\Setting\DocumentNumberingService::class)->getNextNumber('sales_order', $tenantId);

            $order = $lead->salesOrders()->create([
                'sales_order_number' => $soNumber,
                'order_type' => $validated['order_type'],
                'order_status' => 'draft',
                'order_date' => $validated['order_date'],
                'customer_name' => $validated['customer_name'] ?? $lead->company_name,
                'billing_entity' => $validated['billing_entity'] ?? null,
                'currency' => $currency->code,
                'subtotal_amount' => $totals['subtotal'],
                'discount_amount' => $totals['total_line_discount'] + $totals['header_discount_amount'],
                'tax_amount' => $totals['tax_amount'],
                'total_withholding_tax' => $totals['total_withholding_tax'],
                'grand_total_before_wht' => $totals['grand_total_before_wht'],
                'total_amount' => $totals['total'],
                'created_by' => Auth::id(),

                // NetSuite columns
                'source_type' => 'direct',
                'contact_id' => $validated['contact_id'] ?? null,
                'sales_owner_id' => $validated['sales_owner_id'] ?? $lead->owner_id,
                'presales_owner_id' => $validated['presales_owner_id'] ?? null,
                'account_manager_id' => $validated['account_manager_id'] ?? null,
                'spk_number' => $validated['spk_number'] ?? null,
                'customer_po_number' => $validated['customer_po_number'] ?? null,
                'lead_source' => $validated['lead_source'] ?? $lead->lead_source,
                'channel' => $validated['channel'] ?? $lead->channel,
                'bank_account_id' => $validated['bank_account_id'] ?? null,
                'expected_fulfillment_date' => $validated['expected_fulfillment_date'] ?? null,
                'sales_effective_date' => $validated['sales_effective_date'] ?? null,
                'payment_terms' => $validated['payment_terms'] ?? null,
                'payment_term_id' => $validated['payment_term_id'] ?? null,
                'payment_term_type' => $validated['payment_term_type'] ?? 'calendar',
                'first_invoice_date' => $validated['first_invoice_date'] ?? null,
                'billing_frequency' => $validated['billing_frequency'] ?? null,
                'tax_included' => $validated['tax_included'] ?? false,
                'header_discount_type' => $validated['header_discount_type'] ?? null,
                'header_discount_value' => $validated['header_discount_value'] ?? null,
                'header_discount_amount' => $totals['header_discount_amount'],
                'total_line_discount' => $totals['total_line_discount'],
                'other_cost' => $validated['other_cost'] ?? 0,
                'scope_of_work' => $validated['scope_of_work'] ?? null,
                'exclusions' => $validated['exclusions'] ?? null,
                'delivery_timeline' => $validated['delivery_timeline'] ?? null,
                'warranty_support_terms' => $validated['warranty_support_terms'] ?? null,
                'customer_notes' => $validated['customer_notes'] ?? null,
                'internal_notes' => $validated['internal_notes'] ?? null,
                'terms_conditions' => $validated['terms_conditions'] ?? null,
                'department' => $validated['department'] ?? null,
                'cost_center' => $validated['cost_center'] ?? null,
                'location' => $validated['location'] ?? null,
                'industry' => $lead->industry,
                'business_category' => $lead->business_category_name,
            ]);

            foreach ($totals['items'] as $item) {
                $order->items()->create([
                    'product_id' => $item['product_id'] ?? null,
                    'product_tier_id' => $item['product_tier_id'] ?? null,
                    'item_name' => $item['item_name'],
                    'description' => $item['description'] ?? null,
                    'quantity' => $item['quantity'],
                    'unit_price' => $item['unit_price'],
                    'discount_amount' => $item['line_discount_amount'] ?? 0,
                    'tax_amount' => $item['tax_amount'] ?? 0,
                    'total_amount' => $item['total_amount'],
                    'billing_period' => $item['billing_period'] ?? 'monthly',
                    'pricing_model' => $item['pricing_model'] ?? null,
                    'billing_cycle' => $item['billing_period'] ?? null,
                    'price_source' => $item['price_source'] ?? null,
                    'tax_code_id' => $item['tax_code_id'] ?? null,
                    'tax_rate' => $item['tax_rate'] ?? 0,
                    'withholding_tax_code_id' => $item['withholding_tax_code_id'] ?? null,
                    'withholding_tax_rate' => $item['withholding_tax_rate'] ?? 0,
                    'withholding_tax_amount' => $item['withholding_tax_amount'] ?? 0,
                    'line_total_before_wht' => $item['line_total_before_wht'] ?? 0,
                    'line_total_after_wht' => $item['line_total_after_wht'] ?? 0,
                    'duration_value' => $item['duration_value'] ?? null,
                    'duration_unit' => $item['duration_unit'] ?? null,
                    'start_date' => $item['start_date'] ?? null,
                    'end_date' => $item['end_date'] ?? null,

                    // Extended NetSuite columns
                    'unit' => $item['unit'] ?? null,
                    'line_discount_type' => $item['line_discount_type'] ?? null,
                    'line_discount_value' => $item['line_discount_value'] ?? null,
                    'line_discount_amount' => $item['line_discount_amount'] ?? 0,
                    'tax_code' => $item['tax_code'] ?? null,
                    'sort_order' => $item['sort_order'] ?? 0,
                    'service_start_date' => $item['start_date'] ?? null,
                    'service_end_date' => $item['end_date'] ?? null,
                ]);
            }
 
            // Generate billing schedules for the new Sales Order
            try {
                app(\App\Services\Finance\BillingScheduleService::class)->generateSchedulesForSalesOrder($order);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("Could not auto-generate billing schedules for SO {$order->id}: " . $e->getMessage());
            }

            LeadActivity::create([
                'lead_id' => $lead->id,
                'activity_type' => 'Sales Order Created Directly',
                'description' => "Sales Order {$order->sales_order_number} created directly (without Quotation) with total amount " . number_format($order->total_amount, 2) . " {$order->currency}.",
                'activity_date' => now(),
                'user_id' => Auth::id(),
            ]);
 
            AuditService::logCreated('sales_orders', $order);
 
            return response()->json(['data' => $order->load('items')], 201);
        });
    }
 
    public function showSalesOrder($id)
    {
        $order = LeadSalesOrder::with(['items', 'createdBy:id,name', 'confirmedBy:id,name'])->findOrFail($id);
        $this->authorizeSalesOrderAccess($order);
        return response()->json(['data' => $order]);
    }
 
    public function updateSalesOrder(Request $request, $id)
    {
        $order = LeadSalesOrder::findOrFail($id);
        $this->authorizeSalesOrderAccess($order);
 
        $validated = $request->validate([
            'order_type' => 'required|string|in:new,renewal,expansion,upsell,cross_sell,add_on',
            'order_date' => 'required|date',
            'customer_name' => 'nullable|string',
            'billing_entity' => 'nullable|string',
            'contact_id' => 'nullable|exists:lead_contacts,id',
            'sales_owner_id' => 'nullable|exists:users,id',
            'presales_owner_id' => 'nullable|exists:users,id',
            'account_manager_id' => 'nullable|exists:users,id',
            'spk_number' => 'nullable|string',
            'customer_po_number' => 'nullable|string',
            'expected_fulfillment_date' => 'nullable|date',
            'sales_effective_date' => 'nullable|date',
            'payment_terms' => 'nullable|string',
            'payment_term_id' => 'nullable|exists:payment_terms,id',
            'payment_term_type' => 'nullable|string|in:calendar,milestone',
            'first_invoice_date' => 'nullable|date',
            'billing_frequency' => 'nullable|string',
            'tax_included' => 'nullable|boolean',
            'header_discount_type' => 'nullable|string|in:amount,percentage',
            'header_discount_value' => 'nullable|numeric|min:0',
            'other_cost' => 'nullable|numeric|min:0',
            'scope_of_work' => 'nullable|string',
            'exclusions' => 'nullable|string',
            'delivery_timeline' => 'nullable|string',
            'warranty_support_terms' => 'nullable|string',
            'customer_notes' => 'nullable|string',
            'internal_notes' => 'nullable|string',
            'terms_conditions' => 'nullable|string',
            'department' => 'nullable|string',
            'cost_center' => 'nullable|string',
            'location' => 'nullable|string',
            'bank_account_id' => 'nullable|exists:company_bank_accounts,id',

            'items' => 'required|array|min:1',
            'items.*.product_id' => 'nullable|exists:products,id',
            'items.*.product_tier_id' => 'nullable|exists:product_tiers,id',
            'items.*.pricing_model' => 'nullable|string',
            'items.*.price_source' => 'nullable|string',
            'items.*.tax_code_id' => 'nullable|exists:tax_codes,id',
            'items.*.withholding_tax_code_id' => 'nullable|exists:withholding_tax_codes,id',
            'items.*.withholding_tax_rate' => 'nullable|numeric|min:0',
            'items.*.item_name' => 'required|string',
            'items.*.description' => 'nullable|string',
            'items.*.quantity' => 'required|numeric|min:0.01',
            'items.*.unit' => 'nullable|string',
            'items.*.unit_price' => 'required|numeric|min:0',
            'items.*.billing_period' => 'required|string|in:one_time,monthly,quarterly,yearly',
            'items.*.line_discount_type' => 'nullable|string|in:amount,percentage',
            'items.*.line_discount_value' => 'nullable|numeric|min:0',
            'items.*.tax_code' => 'nullable|string',
            'items.*.tax_rate' => 'nullable|numeric|min:0',
            'items.*.start_date' => 'nullable|date',
            'items.*.end_date' => 'nullable|date|after_or_equal:items.*.start_date',
            'items.*.duration_value' => 'nullable|integer',
            'items.*.duration_unit' => 'nullable|string',
            'items.*.sort_order' => 'nullable|integer',
        ]);

        $totalsCalculated = [];
        foreach ($validated['items'] as $item) {
            $totalsCalculated[] = [
                'quantity' => $item['quantity'],
                'unit_price' => $item['unit_price'],
                'line_discount_type' => $item['line_discount_type'] ?? 'none',
                'line_discount_value' => $item['line_discount_value'] ?? 0,
                'tax_rate' => $item['tax_rate'] ?? 0,
                'withholding_tax_rate' => $item['withholding_tax_rate'] ?? 0,
                'product_id' => $item['product_id'] ?? null,
                'product_tier_id' => $item['product_tier_id'] ?? null,
                'pricing_model' => $item['pricing_model'] ?? null,
                'price_source' => $item['price_source'] ?? null,
                'tax_code_id' => $item['tax_code_id'] ?? null,
                'withholding_tax_code_id' => $item['withholding_tax_code_id'] ?? null,
                'item_name' => $item['item_name'],
                'description' => $item['description'] ?? null,
                'billing_period' => $item['billing_period'],
                'duration_value' => $item['duration_value'] ?? null,
                'duration_unit' => $item['duration_unit'] ?? null,
            ];
        }

        try {
            $totals = $this->calculateTotals(
                $totalsCalculated,
                $validated['header_discount_type'] ?? null,
                (float) ($validated['header_discount_value'] ?? 0),
                (float) ($validated['other_cost'] ?? 0)
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $original = $order->toArray();

        return DB::transaction(function () use ($order, $validated, $totals, $original) {
            $order->update([
                'order_type' => $validated['order_type'],
                'order_date' => $validated['order_date'],
                'customer_name' => $validated['customer_name'] ?? $order->customer_name,
                'billing_entity' => $validated['billing_entity'] ?? null,
                'subtotal_amount' => $totals['subtotal'],
                'discount_amount' => $totals['total_line_discount'] + $totals['header_discount_amount'],
                'tax_amount' => $totals['tax_amount'],
                'total_withholding_tax' => $totals['total_withholding_tax'],
                'grand_total_before_wht' => $totals['grand_total_before_wht'],
                'total_amount' => $totals['total'],
                
                // NetSuite headers
                'contact_id' => $validated['contact_id'] ?? null,
                'sales_owner_id' => $validated['sales_owner_id'] ?? $order->sales_owner_id,
                'presales_owner_id' => $validated['presales_owner_id'] ?? null,
                'account_manager_id' => $validated['account_manager_id'] ?? null,
                'spk_number' => $validated['spk_number'] ?? null,
                'customer_po_number' => $validated['customer_po_number'] ?? null,
                'expected_fulfillment_date' => $validated['expected_fulfillment_date'] ?? null,
                'sales_effective_date' => $validated['sales_effective_date'] ?? null,
                'payment_terms' => $validated['payment_terms'] ?? null,
                'payment_term_id' => $validated['payment_term_id'] ?? $order->payment_term_id,
                'payment_term_type' => $validated['payment_term_type'] ?? ($order->payment_term_type ?? 'calendar'),
                'first_invoice_date' => $validated['first_invoice_date'] ?? $order->first_invoice_date,
                'billing_frequency' => $validated['billing_frequency'] ?? null,
                'tax_included' => $validated['tax_included'] ?? false,
                'header_discount_type' => $validated['header_discount_type'] ?? null,
                'header_discount_value' => $validated['header_discount_value'] ?? null,
                'header_discount_amount' => $totals['header_discount_amount'],
                'total_line_discount' => $totals['total_line_discount'],
                'other_cost' => $validated['other_cost'] ?? 0,
                'scope_of_work' => $validated['scope_of_work'] ?? null,
                'exclusions' => $validated['exclusions'] ?? null,
                'delivery_timeline' => $validated['delivery_timeline'] ?? null,
                'warranty_support_terms' => $validated['warranty_support_terms'] ?? null,
                'customer_notes' => $validated['customer_notes'] ?? null,
                'internal_notes' => $validated['internal_notes'] ?? null,
                'terms_conditions' => $validated['terms_conditions'] ?? null,
                'department' => $validated['department'] ?? null,
                'cost_center' => $validated['cost_center'] ?? null,
                'location' => $validated['location'] ?? null,
                'bank_account_id' => $validated['bank_account_id'] ?? null,
            ]);

            $order->items()->delete();

            foreach ($totals['items'] as $item) {
                $order->items()->create([
                    'product_id' => $item['product_id'] ?? null,
                    'product_tier_id' => $item['product_tier_id'] ?? null,
                    'item_name' => $item['item_name'],
                    'description' => $item['description'] ?? null,
                    'quantity' => $item['quantity'],
                    'unit_price' => $item['unit_price'],
                    'discount_amount' => $item['line_discount_amount'] ?? 0,
                    'tax_amount' => $item['tax_amount'] ?? 0,
                    'total_amount' => $item['total_amount'],
                    'billing_period' => $item['billing_period'] ?? 'monthly',
                    'pricing_model' => $item['pricing_model'] ?? null,
                    'billing_cycle' => $item['billing_period'] ?? null,
                    'price_source' => $item['price_source'] ?? null,
                    'tax_code_id' => $item['tax_code_id'] ?? null,
                    'tax_rate' => $item['tax_rate'] ?? 0,
                    'withholding_tax_code_id' => $item['withholding_tax_code_id'] ?? null,
                    'withholding_tax_rate' => $item['withholding_tax_rate'] ?? 0,
                    'withholding_tax_amount' => $item['withholding_tax_amount'] ?? 0,
                    'line_total_before_wht' => $item['line_total_before_wht'] ?? 0,
                    'line_total_after_wht' => $item['line_total_after_wht'] ?? 0,
                    'duration_value' => $item['duration_value'] ?? null,
                    'duration_unit' => $item['duration_unit'] ?? null,
                    'start_date' => $item['start_date'] ?? null,
                    'end_date' => $item['end_date'] ?? null,

                    // Extended NetSuite columns
                    'unit' => $item['unit'] ?? null,
                    'line_discount_type' => $item['line_discount_type'] ?? null,
                    'line_discount_value' => $item['line_discount_value'] ?? null,
                    'line_discount_amount' => $item['line_discount_amount'] ?? 0,
                    'tax_code' => $item['tax_code'] ?? null,
                    'sort_order' => $item['sort_order'] ?? 0,
                    'service_start_date' => $item['start_date'] ?? null,
                    'service_end_date' => $item['end_date'] ?? null,
                ]);
            }
 
            // Regenerate billing schedules for the updated Sales Order
            try {
                app(\App\Services\Finance\BillingScheduleService::class)->generateSchedulesForSalesOrder($order);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("Could not auto-generate billing schedules for SO {$order->id}: " . $e->getMessage());
            }

            LeadActivity::create([
                'lead_id' => $order->lead_id,
                'activity_type' => 'Sales Order Updated',
                'description' => "Sales Order {$order->sales_order_number} updated.",
                'activity_date' => now(),
                'user_id' => Auth::id(),
            ]);
 
            AuditService::logUpdated('sales_orders', $order, $original);
 
            // realized_closing_amount auto-syncs via LeadSalesOrder::booted().

            return response()->json(['data' => $order->load('items')]);
        });
    }

    public function destroySalesOrder($id)
    {
        $order = LeadSalesOrder::findOrFail($id);
        $this->authorizeSalesOrderAccess($order);
        
        DB::transaction(function () use ($order) {
            $order->items()->delete();
            $order->delete();
            
            LeadActivity::create([
                'lead_id' => $order->lead_id,
                'activity_type' => 'Sales Order Deleted',
                'description' => "Sales Order {$order->sales_order_number} was deleted.",
                'activity_date' => now(),
                'user_id' => Auth::id(),
            ]);
            
            AuditService::logDeleted('sales_orders', $order);
            
            // realized_closing_amount auto-syncs via LeadSalesOrder::booted().
        });

        return response()->json(['message' => 'Sales Order deleted successfully']);
    }

    public function confirmSalesOrder($id)
    {
        $order = LeadSalesOrder::findOrFail($id);
        $this->authorizeSalesOrderAccess($order);
        $currentStatus = $order->order_status;
 
        if (!$this->isValidSalesOrderTransition($currentStatus, 'confirmed')) {
            return response()->json([
                'message' => "Invalid status transition from {$currentStatus} to confirmed."
            ], 422);
        }
 
        $original = $order->toArray();
 
        DB::transaction(function () use ($order, $original) {
            $order->update([
                'order_status' => 'confirmed',
                'confirmed_at' => now(),
                'confirmed_by' => Auth::id()
            ]);
 
            // Sync revenue to Lead
            $lead = $order->lead;
            // realized_closing_amount auto-syncs via LeadSalesOrder::booted().
            
            if ($order->order_type === 'new') {
                $closedWonStage = \App\Models\FunnelStage::where('name', 'Closed Won')->first();
                if ($closedWonStage) {
                    $lead->funnel_stage_id = $closedWonStage->id;
                    $lead->save();
                }
            }
 
            LeadActivity::create([
                'lead_id' => $order->lead_id,
                'activity_type' => 'Sales Order Confirmed',
                'description' => "Sales Order {$order->sales_order_number} was confirmed.",
                'activity_date' => now(),
                'user_id' => Auth::id(),
            ]);
 
            AuditService::logUpdated('sales_orders', $order, $original);
        });
 
        return response()->json(['data' => $order]);
    }
 
    public function cancelSalesOrder($id)
    {
        $order = LeadSalesOrder::findOrFail($id);
        $this->authorizeSalesOrderAccess($order);
        $currentStatus = $order->order_status;
 
        if (!$this->isValidSalesOrderTransition($currentStatus, 'cancelled')) {
            return response()->json([
                'message' => "Invalid status transition from {$currentStatus} to cancelled."
            ], 422);
        }
 
        $original = $order->toArray();
 
        DB::transaction(function () use ($order, $original) {
            $order->update([
                'order_status' => 'cancelled'
            ]);
 
            // realized_closing_amount auto-syncs via LeadSalesOrder::booted().
 
            LeadActivity::create([
                'lead_id' => $order->lead_id,
                'activity_type' => 'Sales Order Cancelled',
                'description' => "Sales Order {$order->sales_order_number} was cancelled.",
                'activity_date' => now(),
                'user_id' => Auth::id(),
            ]);
 
            AuditService::logUpdated('sales_orders', $order, $original);
        });
 
        return response()->json(['data' => $order]);
    }
 
    public function closeSalesOrder($id)
    {
        $order = LeadSalesOrder::findOrFail($id);
        $this->authorizeSalesOrderAccess($order);
        $currentStatus = $order->order_status;
 
        if (!$this->isValidSalesOrderTransition($currentStatus, 'closed')) {
            return response()->json([
                'message' => "Invalid status transition from {$currentStatus} to closed."
            ], 422);
        }
 
        $original = $order->toArray();
 
        DB::transaction(function () use ($order, $original) {
            $order->update([
                'order_status' => 'closed'
            ]);
 
            LeadActivity::create([
                'lead_id' => $order->lead_id,
                'activity_type' => 'Sales Order Closed',
                'description' => "Sales Order {$order->sales_order_number} was closed.",
                'activity_date' => now(),
                'user_id' => Auth::id(),
            ]);
 
            // realized_closing_amount auto-syncs via LeadSalesOrder::booted().

            AuditService::logUpdated('sales_orders', $order, $original);
        });
 
        return response()->json(['data' => $order]);
    }
 
    public function createRenewalQuotation(Request $request, $id)
    {
        $order = LeadSalesOrder::with('items')->findOrFail($id);
        $this->authorizeSalesOrderAccess($order);
        $currency = $this->getCurrencyOrError();
        
        return DB::transaction(function () use ($order, $currency) {
            $quotation = LeadQuotation::create([
                'lead_id' => $order->lead_id,
                'quotation_number' => 'REN-' . date('Ym') . '-' . sprintf('%04d', mt_rand(1, 9999)),
                'quotation_type' => 'renewal',
                'quotation_status' => 'draft',
                'quotation_date' => now()->toDateString(),
                'customer_name' => $order->customer_name,
                'billing_entity' => $order->billing_entity,
                'currency' => $currency->code,
                'subtotal_amount' => $order->subtotal_amount,
                'discount_amount' => $order->discount_amount,
                'tax_amount' => $order->tax_amount,
                'total_amount' => $order->total_amount,
                'created_by' => Auth::id(),
            ]);
 
            foreach ($order->items as $item) {
                $quotation->items()->create([
                    'product_id' => $item->product_id,
                    'item_name' => $item->item_name,
                    'description' => $item->description,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'discount_amount' => $item->discount_amount,
                    'tax_amount' => $item->tax_amount,
                    'total_amount' => $item->total_amount,
                    'billing_period' => $item->billing_period,
                ]);
            }
 
            LeadActivity::create([
                'lead_id' => $order->lead_id,
                'activity_type' => 'Renewal Quotation Created',
                'description' => "Renewal Quotation {$quotation->quotation_number} generated from Sales Order {$order->sales_order_number}.",
                'activity_date' => now(),
                'user_id' => Auth::id(),
            ]);
 
            AuditService::logCreated('quotations', $quotation);
 
            return response()->json(['data' => $quotation->load('items')], 201);
        });
    }

    public function generatePdf(Request $request, $id, \App\Services\Lead\CommercialDocumentPdfService $pdfService): \Illuminate\Http\JsonResponse
    {
        $quotation = LeadQuotation::findOrFail($id);
        $this->authorizeQuotationAccess($quotation);

        try {
            $result = $pdfService->generatePdf('quotation', $id);
            return response()->json([
                'success' => true,
                'data' => $result,
                'message' => 'Quotation PDF generated successfully.'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to generate PDF: ' . $e->getMessage()
            ], 500);
        }
    }

    public function downloadPdf($id, \App\Services\Lead\CommercialDocumentPdfService $pdfService)
    {
        $quotation = LeadQuotation::findOrFail($id);
        $this->authorizeQuotationAccess($quotation);

        $path = null;
        if ($quotation->pdf_url) {
            $parsed = parse_url($quotation->pdf_url, PHP_URL_PATH);
            $path = preg_replace('#^/?storage/#', '', $parsed);
        }

        // Auto-generate if missing or not yet generated
        if (!$path || !Storage::disk('public')->exists($path)) {
            $result = $pdfService->generatePdf('quotation', $quotation->id);
            $path = $result['path'];
        }

        $filename = basename($path);
        return Storage::disk('public')->download($path, $filename, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ]);
    }

    public function previewPdf($id, \App\Services\Lead\CommercialDocumentPdfService $pdfService)
    {
        $quotation = LeadQuotation::findOrFail($id);
        $this->authorizeQuotationAccess($quotation);

        $path = null;
        if ($quotation->pdf_url) {
            $parsed = parse_url($quotation->pdf_url, PHP_URL_PATH);
            $path = preg_replace('#^/?storage/#', '', $parsed);
        }

        // Auto-generate if missing or not yet generated
        if (!$path || !Storage::disk('public')->exists($path)) {
            $result = $pdfService->generatePdf('quotation', $quotation->id);
            $path = $result['path'];
        }

        $fullPath = Storage::disk('public')->path($path);
        $filename = basename($path);
        return response()->file($fullPath, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $filename . '"',
        ]);
    }

    public function generatePdfSo(Request $request, $id, \App\Services\Lead\CommercialDocumentPdfService $pdfService): \Illuminate\Http\JsonResponse
    {
        $order = LeadSalesOrder::findOrFail($id);
        $this->authorizeSalesOrderAccess($order);

        try {
            $result = $pdfService->generatePdf('sales_order', $id);
            return response()->json([
                'success' => true,
                'data' => $result,
                'message' => 'Sales Order PDF generated successfully.'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to generate PDF: ' . $e->getMessage()
            ], 500);
        }
    }

    public function downloadPdfSo($id, \App\Services\Lead\CommercialDocumentPdfService $pdfService)
    {
        $order = LeadSalesOrder::findOrFail($id);
        $this->authorizeSalesOrderAccess($order);

        $path = null;
        if ($order->pdf_url) {
            $parsed = parse_url($order->pdf_url, PHP_URL_PATH);
            $path = preg_replace('#^/?storage/#', '', $parsed);
        }

        // Auto-generate if missing or not yet generated
        if (!$path || !Storage::disk('public')->exists($path)) {
            $result = $pdfService->generatePdf('sales_order', $order->id);
            $path = $result['path'];
        }

        $filename = basename($path);
        return Storage::disk('public')->download($path, $filename, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ]);
    }

    public function previewPdfSo($id, \App\Services\Lead\CommercialDocumentPdfService $pdfService)
    {
        $order = LeadSalesOrder::findOrFail($id);
        $this->authorizeSalesOrderAccess($order);

        $path = null;
        if ($order->pdf_url) {
            $parsed = parse_url($order->pdf_url, PHP_URL_PATH);
            $path = preg_replace('#^/?storage/#', '', $parsed);
        }

        // Auto-generate if missing or not yet generated
        if (!$path || !Storage::disk('public')->exists($path)) {
            $result = $pdfService->generatePdf('sales_order', $order->id);
            $path = $result['path'];
        }

        $fullPath = Storage::disk('public')->path($path);
        $filename = basename($path);
        return response()->file($fullPath, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $filename . '"',
        ]);
    }
}
