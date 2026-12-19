<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Point 164 (19 Dec 2026): special relaxation of odometer upload timelines, set by Finance on Odometer Policy &
 * Approval Settings. One row = odometer dates from - to, uploaded up to a date, need no late-upload approval (and,
 * when ticked, are also treated as on time for punching). Each company's own expense database (like
 * odo_backdate_settings). Additive; nothing changes until a relaxation is saved.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['expense', 'expense_nursery', 'expense_vvnr'] as $conn) {
            try {
                $db = strtolower((string) \Illuminate\Support\Facades\DB::connection($conn)->getDatabaseName());
                if ($conn !== 'expense' && ! str_starts_with($db, 'xeasy')) {
                    continue;
                }
                $s = Schema::connection($conn);
                if (! $s->hasTable('odo_relaxations')) {
                    $s->create('odo_relaxations', function (Blueprint $t) {
                        $t->id();
                        $t->date('odo_from');
                        $t->date('odo_to');
                        $t->date('upload_until');
                        $t->boolean('skip_approval')->default(true);
                        $t->boolean('treat_on_time')->default(false);
                        $t->string('reason', 255)->nullable();
                        $t->boolean('is_active')->default(true);
                        $t->unsignedInteger('released')->default(0);
                        $t->unsignedBigInteger('created_by')->nullable();
                        $t->string('created_by_name', 150)->nullable();
                        $t->unsignedBigInteger('updated_by')->nullable();
                        $t->string('updated_by_name', 150)->nullable();
                        $t->timestamps();
                        $t->index(['is_active', 'odo_from', 'odo_to']);
                    });
                }
            } catch (\Throwable $e) {
                Log::warning("odo_relaxations on {$conn}: ".$e->getMessage());
            }
        }
    }

    public function down(): void
    {
        // kept: a record of relaxations Finance granted
    }
};
