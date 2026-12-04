<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExpenseClaimItem extends Model
{
    protected $fillable = [
        'expense_claim_id',
        'emoney_transaction_id',
        'expense_type',
        'description',
        'amount_idr',
        'occurred_at',
        'start_tap_log_id',
        'end_tap_log_id',
        'is_nfc_verified',
    ];

    protected $casts = [
        'amount_idr' => 'integer',
        'occurred_at' => 'datetime',
        'is_nfc_verified' => 'boolean',
    ];

    public function claim(): BelongsTo
    {
        return $this->belongsTo(ExpenseClaim::class, 'expense_claim_id');
    }

    public function emoneyTransaction(): BelongsTo
    {
        return $this->belongsTo(EmoneyTransaction::class, 'emoney_transaction_id');
    }

    public function startTapLog(): BelongsTo
    {
        return $this->belongsTo(EmoneyTapLog::class, 'start_tap_log_id');
    }

    public function endTapLog(): BelongsTo
    {
        return $this->belongsTo(EmoneyTapLog::class, 'end_tap_log_id');
    }
}
