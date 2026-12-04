<?php

namespace App\Services\Finance;

use App\Models\EmoneyCard;
use App\Models\EmoneyTapLog;
use App\Models\EmoneyTransaction;
use App\Models\ExpenseClaim;
use App\Models\ExpenseClaimApprovalLog;
use App\Models\ExpenseClaimItem;
use App\Models\Lead;
use App\Models\SalesVisit;
use App\Models\User;
use App\Services\AuditService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class EmoneyExpenseService
{
    public const ISSUER_BANKS = ['mandiri', 'bca_flazz', 'bni_tapcash', 'bri_brizzi', 'other'];

    public const OWNERSHIP_TYPES = ['personal', 'company_operational'];

    public const TAP_CONTEXTS = ['trip_start', 'clock_in', 'clock_out', 'standalone_check', 'topup_verify'];

    /**
     * Produce salted SHA-256 hash of a card number/UID (UU PDP compliant, never store raw 16-digit PAN).
     */
    public function hashCardIdentifier(int $tenantId, string $identifier): string
    {
        $normalized = preg_replace('/[^a-zA-Z0-9]/', '', strtoupper($identifier)) ?? '';
        $salt = (string) config('app.key', 'leadsy-emoney');

        return hash('sha256', "{$tenantId}|{$normalized}|{$salt}");
    }

    /**
     * Format card number into safe masked display e.g. "6032 **** **** 1234".
     */
    public function maskCardNumber(string $identifier): string
    {
        $digits = preg_replace('/\s+/', '', trim($identifier)) ?? '';
        $len = strlen($digits);

        if ($len >= 12) {
            $prefix = substr($digits, 0, 4);
            $suffix = substr($digits, -4);

            return "{$prefix} **** **** {$suffix}";
        }

        if ($len >= 6) {
            return substr($digits, 0, 2) . str_repeat('*', max(2, $len - 6)) . substr($digits, -4);
        }

        return $digits !== '' ? '**** ' . substr($digits, -4) : '****';
    }

    /**
     * Record an NFC tap event from Android/iOS Capacitor plugin (or manual sync),
     * auto-registering the card if unseen and deduplicating chip transaction logs.
     */
    public function recordTap(User $user, array $payload): array
    {
        $tenantId = (int) $user->tenant_id;
        $rawIdentifier = trim((string) ($payload['card_number'] ?? $payload['card_uid'] ?? ''));

        if ($rawIdentifier === '') {
            throw ValidationException::withMessages([
                'card_number' => ['Nomor kartu atau UID kartu e-Money wajib diisi.'],
            ]);
        }

        $cardHash = $this->hashCardIdentifier($tenantId, $rawIdentifier);
        $issuerBank = in_array($payload['issuer_bank'] ?? 'other', self::ISSUER_BANKS, true)
            ? $payload['issuer_bank']
            : 'other';

        return DB::transaction(function () use ($user, $tenantId, $payload, $rawIdentifier, $cardHash, $issuerBank) {
            $card = EmoneyCard::where('tenant_id', $tenantId)
                ->where('card_hash', $cardHash)
                ->first();

            $balanceNow = (int) ($payload['balance_idr'] ?? 0);
            $previousBalance = $card ? (int) $card->last_known_balance : null;
            $delta = $previousBalance !== null ? ($balanceNow - $previousBalance) : null;

            if (! $card) {
                $bankLabel = match ($issuerBank) {
                    'mandiri' => 'Mandiri e-Money',
                    'bca_flazz' => 'BCA Flazz',
                    'bni_tapcash' => 'BNI TapCash',
                    'bri_brizzi' => 'BRI BRIZZI',
                    default => 'e-Money Card',
                };
                $last4 = substr(preg_replace('/[^a-zA-Z0-9]/', '', $rawIdentifier) ?? '0000', -4);

                $card = EmoneyCard::create([
                    'tenant_id' => $tenantId,
                    'holder_user_id' => $user->id,
                    'label' => trim((string) ($payload['label'] ?? "{$bankLabel} • {$last4}")),
                    'issuer_bank' => $issuerBank,
                    'ownership_type' => in_array($payload['ownership_type'] ?? 'personal', self::OWNERSHIP_TYPES, true)
                        ? $payload['ownership_type']
                        : 'personal',
                    'card_hash' => $cardHash,
                    'card_uid' => ! empty($payload['card_uid']) ? substr((string) $payload['card_uid'], 0, 64) : null,
                    'card_number_masked' => $this->maskCardNumber($rawIdentifier),
                    'last_known_balance' => $balanceNow,
                    'low_balance_threshold' => (int) ($payload['low_balance_threshold'] ?? 100000),
                    'last_tapped_at' => now(),
                    'is_active' => true,
                ]);
            } else {
                $updateFields = [
                    'last_known_balance' => $balanceNow,
                    'last_tapped_at' => now(),
                ];
                if (! empty($payload['card_uid']) && empty($card->card_uid)) {
                    $updateFields['card_uid'] = substr((string) $payload['card_uid'], 0, 64);
                }
                if ($card->issuer_bank === 'other' && $issuerBank !== 'other') {
                    $updateFields['issuer_bank'] = $issuerBank;
                }
                $card->update($updateFields);
            }

            $tapLog = EmoneyTapLog::create([
                'tenant_id' => $tenantId,
                'emoney_card_id' => $card->id,
                'user_id' => $user->id,
                'lead_id' => $payload['lead_id'] ?? null,
                'sales_visit_id' => $payload['sales_visit_id'] ?? null,
                'tap_context' => in_array($payload['tap_context'] ?? 'standalone_check', self::TAP_CONTEXTS, true)
                    ? $payload['tap_context']
                    : 'standalone_check',
                'balance_before_idr' => $previousBalance,
                'balance_idr' => $balanceNow,
                'balance_delta_idr' => $delta,
                'lat' => $payload['lat'] ?? null,
                'lng' => $payload['lng'] ?? null,
                'device_platform' => $payload['device_platform'] ?? 'android',
                'raw_apdu_meta_json' => $payload['raw_apdu_meta'] ?? null,
                'raw_tx_history_json' => $payload['transactions'] ?? null,
                'tapped_at' => ! empty($payload['tapped_at']) ? Carbon::parse($payload['tapped_at']) : now(),
            ]);

            // Persist deduplicated transaction rows from chip history
            $newTransactionsCount = 0;
            $transactionsInput = is_array($payload['transactions'] ?? null) ? $payload['transactions'] : [];

            foreach ($transactionsInput as $tx) {
                $amount = abs((int) ($tx['amount_idr'] ?? 0));
                if ($amount <= 0) {
                    continue;
                }

                $txType = in_array($tx['tx_type'] ?? 'debit', ['debit', 'topup', 'unknown'], true)
                    ? $tx['tx_type']
                    : 'debit';
                $occurredAt = ! empty($tx['occurred_at']) ? Carbon::parse($tx['occurred_at']) : null;
                $terminalCode = isset($tx['terminal_code']) ? substr((string) $tx['terminal_code'], 0, 64) : null;
                $balanceAfter = isset($tx['balance_after_idr']) ? (int) $tx['balance_after_idr'] : null;

                $fingerprintSource = implode('|', [
                    $card->id,
                    $txType,
                    $amount,
                    $occurredAt ? $occurredAt->format('Y-m-d H:i:s') : 'na',
                    $terminalCode ?? 'na',
                    $balanceAfter ?? 'na',
                ]);
                $fingerprint = hash('sha256', $fingerprintSource);

                $existing = EmoneyTransaction::where('tenant_id', $tenantId)
                    ->where('emoney_card_id', $card->id)
                    ->where('tx_fingerprint', $fingerprint)
                    ->first();

                if (! $existing) {
                    EmoneyTransaction::create([
                        'tenant_id' => $tenantId,
                        'emoney_card_id' => $card->id,
                        'emoney_tap_log_id' => $tapLog->id,
                        'tx_fingerprint' => $fingerprint,
                        'tx_type' => $txType,
                        'amount_idr' => $amount,
                        'balance_after_idr' => $balanceAfter,
                        'occurred_at' => $occurredAt,
                        'terminal_code' => $terminalCode,
                        'merchant_hint' => isset($tx['merchant_hint']) ? substr((string) $tx['merchant_hint'], 0, 120) : null,
                    ]);
                    $newTransactionsCount++;
                }
            }

            AuditService::log('emoney_tap', 'emoney_tap_logs', $tapLog, null, [
                'card_id' => $card->id,
                'issuer_bank' => $card->issuer_bank,
                'ownership_type' => $card->ownership_type,
                'balance_idr' => $balanceNow,
                'balance_delta_idr' => $delta,
                'new_transactions' => $newTransactionsCount,
            ]);

            $unclaimedTransactions = $card->transactions()
                ->where('tx_type', 'debit')
                ->whereNull('expense_claim_item_id')
                ->orderByDesc('occurred_at')
                ->orderByDesc('id')
                ->limit(25)
                ->get();

            return [
                'card' => $card->fresh('holder:id,name,email'),
                'tap_log' => $tapLog,
                'new_transactions_count' => $newTransactionsCount,
                'detected_spend_idr' => ($delta !== null && $delta < 0) ? abs($delta) : 0,
                'detected_topup_idr' => ($delta !== null && $delta > 0) ? $delta : 0,
                'low_balance_alert' => $card->is_low_balance,
                'unclaimed_transactions' => $unclaimedTransactions,
            ];
        });
    }

    /**
     * Create an expense claim from NFC chip transactions, Before-After tap delta, or manual receipt.
     */
    public function createClaim(User $user, array $payload, ?string $receiptPath = null, ?string $receiptName = null): ExpenseClaim
    {
        $tenantId = (int) $user->tenant_id;

        return DB::transaction(function () use ($user, $tenantId, $payload, $receiptPath, $receiptName) {
            $card = null;
            if (! empty($payload['emoney_card_id'])) {
                $card = EmoneyCard::where('tenant_id', $tenantId)->findOrFail($payload['emoney_card_id']);
            }

            $lead = null;
            if (! empty($payload['lead_id'])) {
                $lead = Lead::where('tenant_id', $tenantId)->findOrFail($payload['lead_id']);
            }

            $visit = null;
            if (! empty($payload['sales_visit_id'])) {
                $visit = SalesVisit::findOrFail($payload['sales_visit_id']);
                if (! $lead && $visit->lead_id) {
                    $lead = Lead::where('tenant_id', $tenantId)->find($visit->lead_id);
                }
            }

            $claimType = $payload['claim_type']
                ?? ($card && $card->ownership_type === 'company_operational' ? 'company_card_settlement' : 'reimbursement');
            $category = $payload['category'] ?? ($lead || $visit ? 'sales_visit' : 'daily_operational');
            $verificationSource = $payload['verification_source'] ?? 'manual_receipt';

            $itemsToInsert = [];
            $lockedTransactions = collect();
            $riskSignals = [];

            // Mode 1: Verified NFC chip transaction IDs
            if (! empty($payload['emoney_transaction_ids']) && is_array($payload['emoney_transaction_ids'])) {
                $txIds = array_values(array_unique(array_map('intval', $payload['emoney_transaction_ids'])));
                $lockedTransactions = EmoneyTransaction::where('tenant_id', $tenantId)
                    ->whereIn('id', $txIds)
                    ->lockForUpdate()
                    ->get();

                if ($lockedTransactions->count() !== count($txIds)) {
                    throw ValidationException::withMessages([
                        'emoney_transaction_ids' => ['Sebagian transaksi e-Money tidak ditemukan.'],
                    ]);
                }

                $alreadyClaimed = $lockedTransactions->filter(fn (EmoneyTransaction $tx) => $tx->expense_claim_item_id !== null);
                if ($alreadyClaimed->isNotEmpty()) {
                    throw ValidationException::withMessages([
                        'emoney_transaction_ids' => ['Transaksi e-Money yang dipilih sudah pernah diklaim sebelumnya (anti-double-claim).'],
                    ]);
                }

                if (! $card && $lockedTransactions->first()) {
                    $card = EmoneyCard::where('tenant_id', $tenantId)->find($lockedTransactions->first()->emoney_card_id);
                    if ($card && empty($payload['claim_type'])) {
                        $claimType = $card->ownership_type === 'company_operational' ? 'company_card_settlement' : 'reimbursement';
                    }
                }

                $verificationSource = 'nfc_emoney_tx_log';

                foreach ($lockedTransactions as $tx) {
                    $hint = $tx->merchant_hint ?: ($tx->terminal_code ? "Terminal {$tx->terminal_code}" : 'Transaksi e-Money');
                    $expenseType = $this->inferExpenseType($hint);

                    $itemsToInsert[] = [
                        'emoney_transaction_id' => $tx->id,
                        'expense_type' => $expenseType,
                        'description' => $hint,
                        'amount_idr' => (int) $tx->amount_idr,
                        'occurred_at' => $tx->occurred_at,
                        'is_nfc_verified' => true,
                    ];
                }
            }
            // Mode 2: Before-After Tap Delta (guaranteed fallback for cards without history log, e.g. BRIZZI / Flazz)
            elseif (! empty($payload['start_tap_log_id']) && ! empty($payload['end_tap_log_id'])) {
                $startTap = EmoneyTapLog::where('tenant_id', $tenantId)->findOrFail($payload['start_tap_log_id']);
                $endTap = EmoneyTapLog::where('tenant_id', $tenantId)->findOrFail($payload['end_tap_log_id']);

                if ($startTap->emoney_card_id !== $endTap->emoney_card_id) {
                    throw ValidationException::withMessages([
                        'end_tap_log_id' => ['Tap awal dan tap akhir harus menggunakan kartu e-Money yang sama.'],
                    ]);
                }

                $alreadyUsedDelta = ExpenseClaimItem::where('start_tap_log_id', $startTap->id)
                    ->where('end_tap_log_id', $endTap->id)
                    ->whereHas('claim', fn ($q) => $q->where('status', '!=', 'rejected'))
                    ->exists();
                if ($alreadyUsedDelta) {
                    throw ValidationException::withMessages([
                        'end_tap_log_id' => ['Pasangan tap awal & akhir ini sudah pernah diklaim sebelumnya.'],
                    ]);
                }

                $deltaSpend = (int) $startTap->balance_idr - (int) $endTap->balance_idr;
                if ($deltaSpend <= 0) {
                    $riskSignals[] = 'topup_detected_mid_trip';
                    throw ValidationException::withMessages([
                        'end_tap_log_id' => ['Saldo akhir lebih besar atau sama dengan saldo awal (terdeteksi top-up atau belum ada pemakaian). Gunakan pemilihan riwayat transaksi atau input manual dengan bukti struk.'],
                    ]);
                }

                $card = $card ?: EmoneyCard::where('tenant_id', $tenantId)->find($startTap->emoney_card_id);
                if ($card && empty($payload['claim_type'])) {
                    $claimType = $card->ownership_type === 'company_operational' ? 'company_card_settlement' : 'reimbursement';
                }

                $verificationSource = 'nfc_emoney_delta';
                $itemsToInsert[] = [
                    'expense_type' => $payload['expense_type'] ?? 'toll',
                    'description' => trim((string) ($payload['delta_description'] ?? 'Selisih saldo e-Money (Tap Awal → Tap Akhir)')),
                    'amount_idr' => $deltaSpend,
                    'occurred_at' => $endTap->tapped_at,
                    'start_tap_log_id' => $startTap->id,
                    'end_tap_log_id' => $endTap->id,
                    'is_nfc_verified' => true,
                ];
            }
            // Mode 3: Manual items / Receipt upload fallback
            elseif (! empty($payload['items']) && is_array($payload['items'])) {
                $verificationSource = 'manual_receipt';
                foreach ($payload['items'] as $rawItem) {
                    $amt = (int) ($rawItem['amount_idr'] ?? 0);
                    if ($amt <= 0) {
                        continue;
                    }
                    $itemsToInsert[] = [
                        'expense_type' => $rawItem['expense_type'] ?? 'toll',
                        'description' => trim((string) ($rawItem['description'] ?? 'Biaya operasional')),
                        'amount_idr' => $amt,
                        'occurred_at' => ! empty($rawItem['occurred_at']) ? Carbon::parse($rawItem['occurred_at']) : now(),
                        'is_nfc_verified' => false,
                    ];
                }
            }

            if (empty($itemsToInsert)) {
                throw ValidationException::withMessages([
                    'items' => ['Minimal 1 item pengeluaran dengan nominal > Rp 0 wajib disertakan.'],
                ]);
            }

            $totalAmount = array_sum(array_column($itemsToInsert, 'amount_idr'));

            // Anti-Fraud Risk Assessment
            if ($verificationSource === 'manual_receipt' && ! $receiptPath) {
                $riskSignals[] = 'manual_claim_without_receipt';
            }
            if ($totalAmount >= 300000) {
                $riskSignals[] = 'high_single_claim_amount';
            }
            if ($category === 'sales_visit' && ! $lead && ! $visit) {
                $riskSignals[] = 'sales_visit_missing_lead_link';
            }
            if ($card && $card->ownership_type === 'personal' && $card->holder_user_id && $card->holder_user_id !== $user->id) {
                $riskSignals[] = 'card_registered_to_another_user';
            }

            $riskStatus = 'clean';
            if (in_array('card_registered_to_another_user', $riskSignals, true)) {
                $riskStatus = 'flagged';
            } elseif (! empty($riskSignals)) {
                $riskStatus = 'review';
            }

            $submitNow = filter_var($payload['submit_now'] ?? true, FILTER_VALIDATE_BOOLEAN);
            $managerId = $user->direct_manager_id;

            $claimNumber = $this->generateClaimNumber($tenantId);

            $claim = ExpenseClaim::create([
                'tenant_id' => $tenantId,
                'claim_number' => $claimNumber,
                'user_id' => $user->id,
                'manager_id' => $managerId,
                'emoney_card_id' => $card?->id,
                'lead_id' => $lead?->id,
                'sales_visit_id' => $visit?->id,
                'claim_type' => $claimType,
                'category' => $category,
                'operational_purpose' => $payload['operational_purpose'] ?? null,
                'title' => trim((string) ($payload['title'] ?? ($lead ? "Biaya Visit — {$lead->company_name}" : 'Klaim Operasional Harian'))),
                'notes' => $payload['notes'] ?? null,
                'total_amount_idr' => $totalAmount,
                'verification_source' => $verificationSource,
                'receipt_file_path' => $receiptPath,
                'receipt_file_name' => $receiptName,
                'status' => 'draft',
                'current_step' => 'requester',
                'risk_status' => $riskStatus,
                'risk_signals' => $riskSignals,
            ]);

            foreach ($itemsToInsert as $itemData) {
                $createdItem = $claim->items()->create($itemData);

                if (! empty($itemData['emoney_transaction_id'])) {
                    EmoneyTransaction::where('id', $itemData['emoney_transaction_id'])
                        ->update(['expense_claim_item_id' => $createdItem->id]);
                }
            }

            if ($submitNow) {
                $claim = $this->submitClaim($claim, $user, $payload['notes'] ?? null);
            }

            AuditService::log('create_expense_claim', 'expense_claims', $claim, null, [
                'claim_number' => $claim->claim_number,
                'total_amount_idr' => $claim->total_amount_idr,
                'verification_source' => $verificationSource,
                'status' => $claim->status,
            ]);

            return $claim->fresh([
                'requester:id,name,email',
                'manager:id,name,email',
                'card:id,label,issuer_bank,ownership_type,card_number_masked,last_known_balance',
                'lead:id,company_name',
                'items',
                'approvalLogs.actor:id,name,email',
            ]);
        });
    }

    /**
     * Step 1: Requester submits draft claim -> routes to Direct Manager (Step 2) or Finance if top-level without manager.
     */
    public function submitClaim(ExpenseClaim $claim, User $actor, ?string $notes = null): ExpenseClaim
    {
        if ($claim->user_id !== $actor->id && ! $actor->isSuperAdmin()) {
            abort(403, 'Hanya pembuat klaim yang dapat mengajukan klaim ini.');
        }

        if (! in_array($claim->status, ['draft', 'rejected'], true)) {
            throw ValidationException::withMessages([
                'status' => ['Klaim ini sudah diajukan dan tidak berada dalam status draft.'],
            ]);
        }

        $hasDirectManager = ! empty($claim->manager_id) && $claim->manager_id !== $claim->user_id;

        $claim->update([
            'status' => $hasDirectManager ? 'submitted' : 'manager_approved',
            'current_step' => $hasDirectManager ? 'manager' : 'finance',
            'submitted_at' => now(),
            'rejected_by' => null,
            'rejected_at' => null,
            'rejection_reason' => null,
        ]);

        ExpenseClaimApprovalLog::create([
            'expense_claim_id' => $claim->id,
            'step' => 'submitted',
            'actor_user_id' => $actor->id,
            'notes' => $notes ?: ($hasDirectManager
                ? 'Diajukan ke Atasan/Manager untuk persetujuan Tahap 1.'
                : 'Diajukan langsung ke Finance (pemohon tidak memiliki direct manager).'),
            'acted_at' => now(),
        ]);

        return $claim->fresh();
    }

    /**
     * Step 2: Direct Manager / Atasan approves -> advances to Finance (Step 3).
     */
    public function approveByManager(ExpenseClaim $claim, User $actor, ?string $notes = null): ExpenseClaim
    {
        if ($claim->status !== 'submitted' || $claim->current_step !== 'manager') {
            throw ValidationException::withMessages([
                'status' => ['Klaim ini tidak sedang menunggu persetujuan Atasan/Manager.'],
            ]);
        }

        if (! $this->canActAsManager($claim, $actor)) {
            abort(403, 'Anda tidak memiliki wewenang Atasan/Manager untuk menyetujui klaim ini.');
        }

        $claim->update([
            'status' => 'manager_approved',
            'current_step' => 'finance',
            'manager_approved_by' => $actor->id,
            'manager_approved_at' => now(),
            'manager_notes' => $notes,
        ]);

        ExpenseClaimApprovalLog::create([
            'expense_claim_id' => $claim->id,
            'step' => 'manager_approved',
            'actor_user_id' => $actor->id,
            'notes' => $notes ?: 'Disetujui Atasan/Manager. Diteruskan ke Finance.',
            'acted_at' => now(),
        ]);

        AuditService::log('approve_expense_claim_manager', 'expense_claims', $claim, null, [
            'actor_id' => $actor->id,
            'notes' => $notes,
        ]);

        return $claim->fresh();
    }

    /**
     * Step 3: Finance approves (and optionally marks paid/settled in one step).
     */
    public function approveByFinance(ExpenseClaim $claim, User $actor, ?string $notes = null, bool $settleImmediately = false): ExpenseClaim
    {
        if ($claim->status !== 'manager_approved' || $claim->current_step !== 'finance') {
            throw ValidationException::withMessages([
                'status' => ['Klaim harus disetujui Atasan/Manager terlebih dahulu sebelum persetujuan Finance.'],
            ]);
        }

        if (! $this->canActAsFinance($actor)) {
            abort(403, 'Anda tidak memiliki wewenang Finance/Admin untuk menyetujui klaim ini.');
        }

        $finalStatus = $settleImmediately
            ? ($claim->claim_type === 'company_card_settlement' ? 'settled' : 'paid')
            : 'finance_approved';

        $claim->update([
            'status' => $finalStatus,
            'current_step' => $settleImmediately ? 'completed' : 'finance',
            'finance_approved_by' => $actor->id,
            'finance_approved_at' => now(),
            'finance_notes' => $notes,
            'settled_at' => $settleImmediately ? now() : null,
        ]);

        ExpenseClaimApprovalLog::create([
            'expense_claim_id' => $claim->id,
            'step' => $settleImmediately ? $finalStatus : 'finance_approved',
            'actor_user_id' => $actor->id,
            'notes' => $notes ?: ($settleImmediately
                ? ($finalStatus === 'paid' ? 'Disetujui Finance & dibayarkan ke karyawan.' : 'Disetujui Finance & settlement kartu operasional selesai.')
                : 'Disetujui Finance. Menunggu pembayaran/settlement.'),
            'acted_at' => now(),
        ]);

        AuditService::log('approve_expense_claim_finance', 'expense_claims', $claim, null, [
            'actor_id' => $actor->id,
            'final_status' => $finalStatus,
            'notes' => $notes,
        ]);

        return $claim->fresh();
    }

    /**
     * Step 4: Finance marks an approved claim as Paid (reimbursement) or Settled (company card).
     */
    public function settleClaim(ExpenseClaim $claim, User $actor, ?string $notes = null): ExpenseClaim
    {
        if ($claim->status !== 'finance_approved') {
            throw ValidationException::withMessages([
                'status' => ['Hanya klaim berstatus Finance Approved yang dapat ditandai Paid/Settled.'],
            ]);
        }

        if (! $this->canActAsFinance($actor)) {
            abort(403, 'Anda tidak memiliki wewenang Finance/Admin.');
        }

        $finalStatus = $claim->claim_type === 'company_card_settlement' ? 'settled' : 'paid';

        $claim->update([
            'status' => $finalStatus,
            'current_step' => 'completed',
            'settled_at' => now(),
            'finance_notes' => $notes ? trim(($claim->finance_notes ? $claim->finance_notes . "\n" : '') . $notes) : $claim->finance_notes,
        ]);

        ExpenseClaimApprovalLog::create([
            'expense_claim_id' => $claim->id,
            'step' => $finalStatus,
            'actor_user_id' => $actor->id,
            'notes' => $notes ?: ($finalStatus === 'paid' ? 'Reimbursement telah dibayarkan.' : 'Settlement kartu operasional selesai.'),
            'acted_at' => now(),
        ]);

        return $claim->fresh();
    }

    /**
     * Reject a claim at Manager or Finance stage and release any linked NFC transactions.
     */
    public function rejectClaim(ExpenseClaim $claim, User $actor, string $reason): ExpenseClaim
    {
        if (! in_array($claim->status, ['submitted', 'manager_approved', 'finance_approved'], true)) {
            throw ValidationException::withMessages([
                'status' => ['Klaim dengan status ini tidak dapat ditolak.'],
            ]);
        }

        $allowed = ($claim->current_step === 'manager' && $this->canActAsManager($claim, $actor))
            || ($claim->current_step === 'finance' && $this->canActAsFinance($actor))
            || $actor->isSuperAdmin();

        if (! $allowed) {
            abort(403, 'Anda tidak memiliki wewenang untuk menolak klaim pada tahap ini.');
        }

        return DB::transaction(function () use ($claim, $actor, $reason) {
            // Release NFC transactions so they can be re-claimed properly if rejected due to wrong category/details
            $itemIds = $claim->items()->pluck('id')->all();
            if (! empty($itemIds)) {
                EmoneyTransaction::whereIn('expense_claim_item_id', $itemIds)
                    ->update(['expense_claim_item_id' => null]);
            }

            $claim->update([
                'status' => 'rejected',
                'current_step' => 'rejected',
                'rejected_by' => $actor->id,
                'rejected_at' => now(),
                'rejection_reason' => $reason,
            ]);

            ExpenseClaimApprovalLog::create([
                'expense_claim_id' => $claim->id,
                'step' => 'rejected',
                'actor_user_id' => $actor->id,
                'notes' => $reason,
                'acted_at' => now(),
            ]);

            AuditService::log('reject_expense_claim', 'expense_claims', $claim, null, [
                'actor_id' => $actor->id,
                'reason' => $reason,
            ]);

            return $claim->fresh();
        });
    }

    public function canActAsManager(ExpenseClaim $claim, User $actor): bool
    {
        if ($actor->isSuperAdmin() || $actor->isExecutive()) {
            return true;
        }
        if ($claim->manager_id && $actor->id === $claim->manager_id) {
            return true;
        }
        if ($actor->isManagerLevel()) {
            $subordinates = $actor->hierarchyUserIds();

            return in_array($claim->user_id, $subordinates, true) && $actor->id !== $claim->user_id;
        }

        return false;
    }

    public function canActAsFinance(User $actor): bool
    {
        if ($actor->isSuperAdmin() || $actor->isExecutive()) {
            return true;
        }
        $roleName = strtolower((string) ($actor->role?->name ?? ''));

        return str_contains($roleName, 'finance') || str_contains($roleName, 'admin');
    }

    private function inferExpenseType(string $hint): string
    {
        $lower = strtolower($hint);
        if (str_contains($lower, 'parkir') || str_contains($lower, 'parking') || str_contains($lower, 'secure')) {
            return 'parking';
        }
        if (str_contains($lower, 'tol') || str_contains($lower, 'toll') || str_contains($lower, 'jasa marga') || str_contains($lower, 'gerbang')) {
            return 'toll';
        }
        if (str_contains($lower, 'bbm') || str_contains($lower, 'spbu') || str_contains($lower, 'pertamina') || str_contains($lower, 'shell')) {
            return 'fuel';
        }
        if (str_contains($lower, 'mrt') || str_contains($lower, 'lrt') || str_contains($lower, 'krl') || str_contains($lower, 'transjakarta')) {
            return 'transport';
        }

        return 'toll';
    }

    private function generateClaimNumber(int $tenantId): string
    {
        $prefix = 'EXP-' . now()->format('Ym') . '-';
        $latest = ExpenseClaim::where('tenant_id', $tenantId)
            ->where('claim_number', 'like', $prefix . '%')
            ->orderByDesc('id')
            ->value('claim_number');

        $nextSeq = 1;
        if ($latest) {
            $parts = explode('-', $latest);
            $nextSeq = ((int) end($parts)) + 1;
        }

        return $prefix . str_pad((string) $nextSeq, 4, '0', STR_PAD_LEFT) . '-' . strtoupper(Str::random(3));
    }
}
