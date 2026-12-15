<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Points 104 / 106 / 107 (15 Dec 2026), BTC:
 *  - 104: vendor contact person, mobile and e-mail on the booking (btc_cases), and the vendor's mobile / e-mail kept
 *    from the hotel master (btc_core_vendors) to fill them;
 *  - 106: two-level admin booking - who approved the booking at Level 2 and when;
 *  - 107: the item-wise estimate of a request (JSON [{"h": head, "a": amount}]).
 * Additive only; safe to run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('btc_cases')) {
            Schema::table('btc_cases', function (Blueprint $t) {
                foreach ([['vendor_contact_name', 100], ['vendor_contact_mobile', 20], ['vendor_contact_email', 150]] as [$c, $len]) {
                    if (! Schema::hasColumn('btc_cases', $c)) {
                        $t->string($c, $len)->nullable();
                    }
                }
                if (! Schema::hasColumn('btc_cases', 'estimate_items')) {
                    $t->text('estimate_items')->nullable();
                }
                if (! Schema::hasColumn('btc_cases', 'booking_l2_by')) {
                    $t->unsignedBigInteger('booking_l2_by')->nullable();
                }
                if (! Schema::hasColumn('btc_cases', 'booking_l2_at')) {
                    $t->timestamp('booking_l2_at')->nullable();
                }
            });
        }
        if (Schema::hasTable('btc_core_vendors')) {
            Schema::table('btc_core_vendors', function (Blueprint $t) {
                if (! Schema::hasColumn('btc_core_vendors', 'mobile')) {
                    $t->string('mobile', 20)->nullable();
                }
                if (! Schema::hasColumn('btc_core_vendors', 'email')) {
                    $t->string('email', 150)->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        // additive only
    }
};
