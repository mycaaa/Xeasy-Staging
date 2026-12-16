<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Point 97 / Sheet13 (16 Dec 2026): Boarding Pass Reconciliation & Employee JV automation.
 *  - btc_bp_passes: the boarding pass inbox - one row per boarding pass found in a file (a multi-page PDF can hold
 *    several), from Gmail, the upload link, the employee, Finance, bulk upload; what was read, how it matched and
 *    Finance's confirmation.
 *  - btc_bp_emails: Gmail messages already processed (no repeated import; failed ones retried).
 *  - btc_bp_links: upload links for travel vendors / employees (only a hash of the token is kept).
 *  - btc_bp_gmail: the connected Gmail mailbox (OAuth refresh token, encrypted).
 *  - btc_cases: boarding pass verification and the Employee JV status (held until travel is verified).
 * Additive and idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('btc_bp_passes')) {
            Schema::create('btc_bp_passes', function (Blueprint $t) {
                $t->id();
                $t->unsignedInteger('company_id')->default(1)->index();
                $t->string('source', 12)->index();                  // gmail | link | employee | finance | bulk | case
                $t->string('source_ref', 190)->nullable();          // Gmail message id / link id / upload ref
                $t->string('sender', 190)->nullable();
                $t->string('email_subject', 250)->nullable();
                $t->timestamp('email_received_at')->nullable();
                $t->string('file_path', 255);
                $t->string('file_name', 255)->nullable();
                $t->string('file_hash', 64)->index();
                $t->unsignedSmallInteger('pass_no')->default(1);    // which boarding pass in the file
                $t->string('hint_pnr', 20)->nullable();             // as typed on the upload link / by the uploader
                $t->string('hint_name', 120)->nullable();
                $t->date('hint_date')->nullable();
                $t->string('passenger_name', 120)->nullable();
                $t->string('pnr', 20)->nullable()->index();
                $t->string('ticket_no', 30)->nullable();
                $t->string('airline', 80)->nullable();
                $t->string('flight_no', 20)->nullable();
                $t->date('travel_date')->nullable();
                $t->string('from_airport', 60)->nullable();
                $t->string('to_airport', 60)->nullable();
                $t->string('extract_status', 12)->default('pending');   // pending | read | partial | failed | manual
                $t->text('extract_note')->nullable();
                $t->string('match_status', 12)->default('new')->index(); // new | exact | probable | multiple | unmatched | duplicate | review | confirmed | rejected
                $t->string('match_reason', 500)->nullable();
                $t->unsignedBigInteger('btc_case_id')->nullable()->index();
                $t->string('segment_key', 40)->nullable();
                $t->string('emp_code', 20)->nullable();
                $t->text('candidates')->nullable();                 // JSON
                $t->unsignedBigInteger('duplicate_of')->nullable();
                $t->timestamp('confirmed_at')->nullable();
                $t->string('confirmed_by', 120)->nullable();
                $t->unsignedBigInteger('uploaded_by')->nullable();
                $t->timestamps();
                $t->unique(['file_hash', 'pass_no']);
            });
        }
        if (! Schema::hasTable('btc_bp_emails')) {
            Schema::create('btc_bp_emails', function (Blueprint $t) {
                $t->id();
                $t->string('message_id', 64)->unique();
                $t->string('subject', 250)->nullable();
                $t->string('sender', 190)->nullable();
                $t->timestamp('received_at')->nullable();
                $t->unsignedSmallInteger('attachments')->default(0);
                $t->string('status', 10)->default('done');          // done | failed | skipped
                $t->string('note', 500)->nullable();
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('btc_bp_links')) {
            Schema::create('btc_bp_links', function (Blueprint $t) {
                $t->id();
                $t->unsignedInteger('company_id')->default(1);
                $t->string('token_hash', 64)->unique();
                $t->string('label', 120);
                $t->timestamp('expires_at')->nullable();
                $t->unsignedInteger('uploads')->default(0);
                $t->boolean('active')->default(true);
                $t->string('created_by', 120)->nullable();
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('btc_bp_gmail')) {
            Schema::create('btc_bp_gmail', function (Blueprint $t) {
                $t->id();
                $t->string('email', 190)->nullable();
                $t->text('refresh_token')->nullable();              // encrypted
                $t->date('import_from')->nullable();                // first sync reads mail from this date
                $t->timestamp('last_sync_at')->nullable();
                $t->string('last_sync_note', 500)->nullable();
                $t->string('connected_by', 120)->nullable();
                $t->timestamps();
            });
        }
        if (Schema::hasTable('btc_cases')) {
            $cols = [
                'bp_verified_at' => fn (Blueprint $t) => $t->timestamp('bp_verified_at')->nullable(),
                'bp_verified_by' => fn (Blueprint $t) => $t->string('bp_verified_by', 120)->nullable(),
                'ejv_status' => fn (Blueprint $t) => $t->string('ejv_status', 12)->nullable()->index(),   // held | ready | generated | exported | posted | failed
                'ejv_status_at' => fn (Blueprint $t) => $t->timestamp('ejv_status_at')->nullable(),
                'ejv_status_note' => fn (Blueprint $t) => $t->string('ejv_status_note', 500)->nullable(),
            ];
            foreach ($cols as $name => $add) {
                if (! Schema::hasColumn('btc_cases', $name)) {
                    Schema::table('btc_cases', fn (Blueprint $t) => $add($t));
                }
            }
        }
    }

    public function down(): void
    {
        // additive only
    }
};
