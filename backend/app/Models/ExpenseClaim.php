<?php

namespace App\Models;

use App\Models\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ExpenseClaim extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'claim_number',
        'user_id',
        'manager_id',
        'emoney_card_id',
        'lead_id',
        'sales_visit_id',
        'claim_type',
        'category',
        'operational_purpose',
        'title',
        'notes',
        'total_amount_idr',
        'verification_source',
        'receipt_file_path',
        'receipt_file_name',
        'status',
        'current_step',
        'risk_status',
        'risk_signals',
        'submitted_at',
        'manager_approved_by',
        'manager_approved_at',
        'manager_notes',
        'finance_approved_by',
        'finance_approved_at',
        'finance_notes',
        'settled_at',
        'rejected_by',
        'rejected_at',
        'rejection_reason',
    ];

    protected $casts = [
        'total_amount_idr' => 'integer',
        'risk_signals' => 'array',
        'submitted_at' => 'datetime',
        'manager_approved_at' => 'datetime',
        'finance_approved_at' => 'datetime',
        'settled_at' => 'datetime',
        'rejected_at' => 'datetime',
    ];

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    public function card(): BelongsTo
    {
        return $this->belongsTo(EmoneyCard::class, 'emoney_card_id');
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function salesVisit(): BelongsTo
    {
        return $this->belongsTo(SalesVisit::class);
    }

    public function managerApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_approved_by');
    }

    public function financeApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'finance_approved_by');
    }

    public function rejector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(ExpenseClaimItem::class, 'expense_claim_id');
    }

    public function approvalLogs(): HasMany
    {
        return $this->hasMany(ExpenseClaimApprovalLog::class, 'expense_claim_id')->orderBy('acted_at');
    }
}
