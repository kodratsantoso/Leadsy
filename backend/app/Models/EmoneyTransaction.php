<?php

namespace App\Models;

use App\Models\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmoneyTransaction extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'emoney_card_id',
        'emoney_tap_log_id',
        'tx_fingerprint',
        'tx_type',
        'amount_idr',
        'balance_after_idr',
        'occurred_at',
        'terminal_code',
        'merchant_hint',
        'expense_claim_item_id',
    ];

    protected $casts = [
        'amount_idr' => 'integer',
        'balance_after_idr' => 'integer',
        'occurred_at' => 'datetime',
    ];

    public function card(): BelongsTo
    {
        return $this->belongsTo(EmoneyCard::class, 'emoney_card_id');
    }

    public function tapLog(): BelongsTo
    {
        return $this->belongsTo(EmoneyTapLog::class, 'emoney_tap_log_id');
    }

    public function claimItem(): BelongsTo
    {
        return $this->belongsTo(ExpenseClaimItem::class, 'expense_claim_item_id');
    }
}
