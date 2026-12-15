<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Point 96 sections 24 and 27 (15 Dec 2026): Focus export control - every downloaded Focus import file is kept as a
 * batch (what was in it, who downloaded it), and each bill's accounting status: generated (DocNo given), exported
 * (in a downloaded file), posted (Finance confirms it is posted in Focus), failed (Focus refused it), reversed.
 * A download never counts as posting. Also the reason when Finance overrides the TDS rate.
 * Additive and idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('btc_focus_batches')) {
            Schema::create('btc_focus_batches', function (Blueprint $t) {
                $t->id();
                $t->unsignedInteger('company_id')->default(1)->index();
                $t->string('kind', 12);                     // jv | ejv | bank | day
                $t->string('file_name', 120);
                $t->unsignedInteger('cases_count')->default(0);
                $t->unsignedInteger('rows_count')->default(0);
                $t->decimal('amount', 14, 2)->default(0);
                $t->text('case_ids')->nullable();           // JSON list of btc_cases ids in the file
                $t->text('docs')->nullable();               // JSON list of the DocNos in the file
                $t->boolean('redownload')->default(false);  // the same bills again (same DocNos)
                $t->unsignedBigInteger('created_by')->nullable();
                $t->string('created_by_name', 120)->nullable();
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('btc_cases')) {
            return;
        }
        $cols = [
            'focus_status' => fn (Blueprint $t) => $t->string('focus_status', 12)->nullable()->index(),
            'focus_status_at' => fn (Blueprint $t) => $t->timestamp('focus_status_at')->nullable(),
            'focus_status_by' => fn (Blueprint $t) => $t->string('focus_status_by', 120)->nullable(),
            'focus_status_note' => fn (Blueprint $t) => $t->string('focus_status_note', 500)->nullable(),
            'focus_batch_id' => fn (Blueprint $t) => $t->unsignedBigInteger('focus_batch_id')->nullable(),
            'tds_override_reason' => fn (Blueprint $t) => $t->string('tds_override_reason', 500)->nullable(),
        ];
        foreach ($cols as $name => $add) {
            if (! Schema::hasColumn('btc_cases', $name)) {
                Schema::table('btc_cases', fn (Blueprint $t) => $add($t));
            }
        }
        // bills already given a DocNo: generated; already in a downloaded day file: exported
        \Illuminate\Support\Facades\DB::table('btc_cases')->whereNotNull('focus_jv_doc')->whereNull('focus_status')
            ->update(['focus_status' => Schema::hasColumn('btc_cases', 'focus_file_at') ? \Illuminate\Support\Facades\DB::raw("CASE WHEN focus_file_at IS NULL THEN 'generated' ELSE 'exported' END") : 'generated']);
    }

    public function down(): void
    {
        // additive only
    }
};
