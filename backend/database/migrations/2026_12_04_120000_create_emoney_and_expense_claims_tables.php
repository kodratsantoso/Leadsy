<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('emoney_cards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('holder_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('label', 120);
            $table->string('issuer_bank', 32); // mandiri, bca_flazz, bni_tapcash, bri_brizzi, other
            $table->string('ownership_type', 32)->default('personal'); // personal, company_operational
            $table->string('card_hash', 64);
            $table->string('card_uid', 64)->nullable();
            $table->string('card_number_masked', 32);
            $table->bigInteger('last_known_balance')->default(0);
            $table->bigInteger('low_balance_threshold')->default(100000);
            $table->timestamp('last_tapped_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'card_hash'], 'emoney_cards_tenant_hash_unique');
            $table->index(['tenant_id', 'ownership_type']);
            $table->index(['tenant_id', 'holder_user_id']);
        });

        Schema::create('emoney_tap_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('emoney_card_id')->constrained('emoney_cards')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('lead_id')->nullable()->constrained('leads')->nullOnDelete();
            $table->foreignId('sales_visit_id')->nullable()->constrained('sales_visits')->nullOnDelete();
            $table->string('tap_context', 32)->default('standalone_check'); // trip_start, clock_in, clock_out, standalone_check, topup_verify
            $table->bigInteger('balance_before_idr')->nullable();
            $table->bigInteger('balance_idr')->default(0);
            $table->bigInteger('balance_delta_idr')->nullable();
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->string('device_platform', 24)->default('android'); // android, ios, web
            $table->json('raw_apdu_meta_json')->nullable();
            $table->json('raw_tx_history_json')->nullable();
            $table->timestamp('tapped_at')->useCurrent();
            $table->timestamps();

            $table->index(['tenant_id', 'emoney_card_id', 'tapped_at']);
            $table->index(['tenant_id', 'user_id', 'tapped_at']);
            $table->index(['sales_visit_id']);
        });

        Schema::create('emoney_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('emoney_card_id')->constrained('emoney_cards')->cascadeOnDelete();
            $table->foreignId('emoney_tap_log_id')->nullable()->constrained('emoney_tap_logs')->nullOnDelete();
            $table->string('tx_fingerprint', 64);
            $table->string('tx_type', 24)->default('debit'); // debit, topup, unknown
            $table->bigInteger('amount_idr')->default(0);
            $table->bigInteger('balance_after_idr')->nullable();
            $table->timestamp('occurred_at')->nullable();
            $table->string('terminal_code', 64)->nullable();
            $table->string('merchant_hint', 120)->nullable();
            $table->unsignedBigInteger('expense_claim_item_id')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'emoney_card_id', 'tx_fingerprint'], 'emoney_tx_card_fingerprint_unique');
            $table->index(['emoney_card_id', 'expense_claim_item_id']);
        });

        Schema::create('expense_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('claim_number', 40)->unique();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('manager_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('emoney_card_id')->nullable()->constrained('emoney_cards')->nullOnDelete();
            $table->foreignId('lead_id')->nullable()->constrained('leads')->nullOnDelete();
            $table->foreignId('sales_visit_id')->nullable()->constrained('sales_visits')->nullOnDelete();
            $table->string('claim_type', 32)->default('reimbursement'); // reimbursement, company_card_settlement
            $table->string('category', 32)->default('sales_visit'); // sales_visit, daily_operational
            $table->string('operational_purpose', 120)->nullable();
            $table->string('title', 200);
            $table->text('notes')->nullable();
            $table->bigInteger('total_amount_idr')->default(0);
            $table->string('verification_source', 32)->default('manual_receipt'); // nfc_emoney_tx_log, nfc_emoney_delta, manual_receipt
            $table->string('receipt_file_path')->nullable();
            $table->string('receipt_file_name')->nullable();
            $table->string('status', 32)->default('draft'); // draft, submitted, manager_approved, finance_approved, paid, settled, rejected
            $table->string('current_step', 24)->default('requester'); // requester, manager, finance, completed, rejected
            $table->string('risk_status', 24)->default('clean'); // clean, review, flagged
            $table->json('risk_signals')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('manager_approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('manager_approved_at')->nullable();
            $table->text('manager_notes')->nullable();
            $table->foreignId('finance_approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('finance_approved_at')->nullable();
            $table->text('finance_notes')->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->foreignId('rejected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status', 'current_step']);
            $table->index(['tenant_id', 'user_id', 'created_at']);
            $table->index(['tenant_id', 'manager_id', 'status']);
        });

        Schema::create('expense_claim_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expense_claim_id')->constrained('expense_claims')->cascadeOnDelete();
            $table->foreignId('emoney_transaction_id')->nullable()->constrained('emoney_transactions')->nullOnDelete();
            $table->string('expense_type', 32)->default('toll'); // toll, parking, fuel, transport, meal, other
            $table->string('description', 255);
            $table->bigInteger('amount_idr')->default(0);
            $table->timestamp('occurred_at')->nullable();
            $table->foreignId('start_tap_log_id')->nullable()->constrained('emoney_tap_logs')->nullOnDelete();
            $table->foreignId('end_tap_log_id')->nullable()->constrained('emoney_tap_logs')->nullOnDelete();
            $table->boolean('is_nfc_verified')->default(false);
            $table->timestamps();
        });

        Schema::create('expense_claim_approval_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expense_claim_id')->constrained('expense_claims')->cascadeOnDelete();
            $table->string('step', 32); // submitted, manager_approved, finance_approved, paid, settled, rejected
            $table->foreignId('actor_user_id')->constrained('users')->cascadeOnDelete();
            $table->text('notes')->nullable();
            $table->timestamp('acted_at')->useCurrent();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expense_claim_approval_logs');
        Schema::dropIfExists('expense_claim_items');
        Schema::dropIfExists('expense_claims');
        Schema::dropIfExists('emoney_transactions');
        Schema::dropIfExists('emoney_tap_logs');
        Schema::dropIfExists('emoney_cards');
    }
};
