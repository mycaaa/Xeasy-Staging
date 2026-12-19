<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Point 164 / row 28 (19 Dec 2026): special relaxation - a name, which departments and employees it applies to
 * (blank = all), and who changed it last. Additive.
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
                    continue;
                }
                $s->table('odo_relaxations', function (Blueprint $t) use ($s) {
                    if (! $s->hasColumn('odo_relaxations', 'name')) {
                        $t->string('name', 150)->nullable()->after('id');
                    }
                    if (! $s->hasColumn('odo_relaxations', 'department_ids')) {
                        $t->text('department_ids')->nullable();       // comma list; blank = all departments
                    }
                    if (! $s->hasColumn('odo_relaxations', 'department_names')) {
                        $t->text('department_names')->nullable();
                    }
                    if (! $s->hasColumn('odo_relaxations', 'employee_ids')) {
                        $t->text('employee_ids')->nullable();         // comma list of EmployeeIDs; blank = all employees
                    }
                    if (! $s->hasColumn('odo_relaxations', 'employee_codes')) {
                        $t->text('employee_codes')->nullable();
                    }
                });
            } catch (\Throwable $e) {
                Log::warning("odo_relaxations scope on {$conn}: ".$e->getMessage());
            }
        }
    }

    public function down(): void
    {
    }
};
