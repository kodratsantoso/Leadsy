<?php

namespace App\Models;

use App\Models\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EmoneyCard extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'holder_user_id',
        'label',
        'issuer_bank',
        'ownership_type',
        'card_hash',
        'card_uid',
        'card_number_masked',
        'last_known_balance',
        'low_balance_threshold',
        'last_tapped_at',
        'is_active',
    ];

    protected $casts = [
        'last_known_balance' => 'integer',
        'low_balance_threshold' => 'integer',
        'last_tapped_at' => 'datetime',
        'is_active' => 'boolean',
    ];

    protected $appends = ['is_low_balance'];

    public function getIsLowBalanceAttribute(): bool
    {
        return $this->ownership_type === 'company_operational'
            && $this->is_active
            && $this->last_known_balance < $this->low_balance_threshold;
    }

    public function holder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'holder_user_id');
    }

    public function tapLogs(): HasMany
    {
        return $this->hasMany(EmoneyTapLog::class, 'emoney_card_id');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(EmoneyTransaction::class, 'emoney_card_id');
    }

    public function expenseClaims(): HasMany
    {
        return $this->hasMany(ExpenseClaim::class, 'emoney_card_id');
    }
}
