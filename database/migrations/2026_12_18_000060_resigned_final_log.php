<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * RESIGN-FINAL-01 (18 Dec 2026, point 156): audit log for resigned employees' final expense submission -
 * employment status seen in Peepal (and its changes), the submission exception used, the confirmation shown,
 * the final submission (date and time) and refusals. Main database only; no existing table is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('resigned_final_log')) {
            return;
        }
        Schema::create('resigned_final_log', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('emp_id')->index();
            $t->unsignedInteger('company_id')->default(0);
            $t->unsignedInteger('year_id')->default(0);
            $t->unsignedTinyInteger('month')->default(0);
            $t->string('event', 30);                 // status_seen | exception | confirm_shown | final_submitted | refused
            $t->string('emp_status', 2)->nullable(); // Peepal: A, R (resigned, separation ahead), D (separated)
            $t->date('separation_date')->nullable();
            $t->string('source', 20)->nullable();    // web | app | backend
            $t->string('detail', 255)->nullable();
            $t->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('resigned_final_log');
    }
};
