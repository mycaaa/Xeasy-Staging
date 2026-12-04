<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 4 Dec 2026, testing point 65 (ODO-AUTO-01): running-km entries punched by the system.
 *  - odo_auto_punches: every entry the system punched (in time and clean: 'auto'; late, released with Punch All:
 *    'late_punch_all'), shown as Auto on Verify (Running Km)
 *  - the late uploads marked 'punched' before this change were not really punched (Punch All only lifted a hold);
 *    they go back to 'pending' so Punch All punches them properly
 * Additive and idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('odo_auto_punches')) {
            Schema::create('odo_auto_punches', function (Blueprint $t) {
                $t->id();
                $t->string('conn', 40);
                $t->unsignedInteger('year_id');
                $t->unsignedBigInteger('exp_id');
                $t->string('source', 20);                 // auto | late_punch_all
                $t->decimal('km', 10, 2)->nullable();
                $t->decimal('rate', 8, 2)->nullable();
                $t->decimal('amount', 12, 2)->nullable();
                $t->unsignedBigInteger('punched_by')->nullable();
                $t->dateTime('created_at')->nullable();
                $t->unique(['conn', 'year_id', 'exp_id']);
            });
        }
        if (Schema::hasTable('odo_late_uploads') && ! DB::table('odo_auto_punches')->exists()) {
            DB::table('odo_late_uploads')->where('status', 'punched')
                ->update(['status' => 'pending', 'punched_by' => null, 'punched_at' => null, 'last_error' => null, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // additive only
    }
};
