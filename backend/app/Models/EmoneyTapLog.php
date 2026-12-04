<?php

namespace App\Models;

use App\Models\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmoneyTapLog extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'emoney_card_id',
        'user_id',
        'lead_id',
        'sales_visit_id',
        'tap_context',
        'balance_before_idr',
        'balance_idr',
        'balance_delta_idr',
        'lat',
        'lng',
        'device_platform',
        'raw_apdu_meta_json',
        'raw_tx_history_json',
        'tapped_at',
    ];

    protected $casts = [
        'balance_before_idr' => 'integer',
        'balance_idr' => 'integer',
        'balance_delta_idr' => 'integer',
        'lat' => 'float',
        'lng' => 'float',
        'raw_apdu_meta_json' => 'array',
        'raw_tx_history_json' => 'array',
        'tapped_at' => 'datetime',
    ];

    public function card(): BelongsTo
    {
        return $this->belongsTo(EmoneyCard::class, 'emoney_card_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function salesVisit(): BelongsTo
    {
        return $this->belongsTo(SalesVisit::class);
    }
}
