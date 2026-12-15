<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Point 111 part B (16 Dec 2026): BTC Treasury as the Employee Expense / Employee Advance Treasury - one vendor-wise
 * payment instruction row per vendor and instruction day (vendor invoices and vendor advances), exported in the Focus
 * payment format, verified against the bank (UTR) and reconciled. Separate BTC tables; the employee payment tables
 * are not touched. Additive and idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('btc_pay_instructions')) {
            Schema::create('btc_pay_instructions', function (Blueprint $t) {
                $t->id();
                $t->unsignedInteger('company_id')->default(1)->index();
                $t->string('kind', 10)->index();                    // invoice | advance
                $t->string('instruction_no', 30)->nullable()->unique();
                $t->string('vendor_code', 40)->nullable()->index();
                $t->string('vendor_name', 250)->nullable();
                $t->decimal('amount', 14, 2)->default(0);           // to pay (invoice: net payable due; advance: approved less TDS)
                $t->decimal('tds', 14, 2)->default(0);              // advance: TDS kept back from the advance
                $t->unsignedInteger('cases_count')->default(0);
                $t->text('case_ids')->nullable();                   // JSON
                $t->date('instructed_on')->nullable()->index();
                $t->string('instruction_ref', 60)->nullable();
                $t->string('status', 12)->default('instructed')->index();   // instructed | exported | unsettled | paid | cancelled
                $t->timestamp('exported_at')->nullable();
                $t->string('exported_by', 120)->nullable();
                $t->string('export_file', 120)->nullable();
                $t->string('utr_number', 40)->nullable();
                $t->date('paid_on')->nullable();
                $t->decimal('paid_amount', 14, 2)->nullable();
                $t->string('unsettled_reason', 500)->nullable();
                $t->timestamp('verified_at')->nullable();
                $t->string('verified_by', 120)->nullable();
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('btc_cases')) {
            return;
        }
        foreach (['pay_instruction_id', 'adv_instruction_id'] as $col) {
            if (! Schema::hasColumn('btc_cases', $col)) {
                Schema::table('btc_cases', fn (Blueprint $t) => $t->unsignedBigInteger($col)->nullable()->index());
            }
        }
    }

    public function down(): void
    {
        // additive only
    }
};
