<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FNF-PRE-01 (1 Dec 2026, testing point 53): Pre-Finance clearance (LWD crossed, HR clearance not done yet).
 * Finance's preliminary working is kept on the employee's own fnf_clearances row (status, checklist, assigned
 * executive, follow-up dates), so it carries over unchanged when HR clears the employee and the row moves to the
 * Pending Finance clearance tab. Each follow-up is kept in fnf_followups (history).
 * Additive and idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('fnf_clearances')) {
            $cols = [
                'pre_status' => fn (Blueprint $t) => $t->string('pre_status', 30)->nullable(),          // not_started | in_progress | expense_pending | ledger_pending | ready
                'assigned_to' => fn (Blueprint $t) => $t->unsignedBigInteger('assigned_to')->nullable(),   // users.id of the Finance executive
                'checklist_json' => fn (Blueprint $t) => $t->text('checklist_json')->nullable(),          // {"ledger_recon": "2026-12-01 10:00|Name", ...}
                'next_followup_date' => fn (Blueprint $t) => $t->date('next_followup_date')->nullable(),
                'last_followup_at' => fn (Blueprint $t) => $t->dateTime('last_followup_at')->nullable(),
                'followup_count' => fn (Blueprint $t) => $t->unsignedInteger('followup_count')->default(0),
                'last_followup_note' => fn (Blueprint $t) => $t->string('last_followup_note', 1000)->nullable(),
                'pre_started_at' => fn (Blueprint $t) => $t->dateTime('pre_started_at')->nullable(),
            ];
            foreach ($cols as $name => $add) {
                if (! Schema::hasColumn('fnf_clearances', $name)) {
                    Schema::table('fnf_clearances', fn (Blueprint $t) => $add($t));
                }
            }
        }

        if (! Schema::hasTable('fnf_followups')) {
            Schema::create('fnf_followups', function (Blueprint $t) {
                $t->id();
                $t->unsignedInteger('company_id')->default(1);
                $t->unsignedBigInteger('employee_id');
                $t->string('note', 1000);
                $t->date('next_date')->nullable();
                $t->unsignedBigInteger('created_by')->nullable();
                $t->string('created_by_name', 150)->nullable();
                $t->timestamp('created_at')->nullable();
                $t->index(['company_id', 'employee_id']);
            });
        }
    }

    public function down(): void
    {
        // additive only
    }
};
