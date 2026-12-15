<?php

namespace App\Services\Btc;

use App\Models\BtcCase;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Point 111 part B (16 Dec 2026): BTC Treasury, done the way the Employee Expense and Employee Advance Treasury work
 * (ExpensePaymentController::instructedtreasury, FocusPaymentExport, PaymentVerificationController::verifyBulk) -
 * without touching those modules:
 *
 *  1. Finance instructs (bills: payment instruction; advances: advance instruction) - as today.
 *  2. Instructed Payment List: one row per vendor and instruction day (a "payment instruction"), its bills behind it
 *     (print). Export status Not exported / Exported.
 *  3. Payment Export: the Focus payment import file (the same 31 columns as the employee payment export, the vendor
 *     account instead of the employee) for the instructions not yet exported; they become Exported.
 *  4. Verify Payments: the exported instructions are checked with the bank (the same verification API the employee
 *     payments use: beneficiary account, amount, date) - matched with a UTR = paid (every bill / the advance of the
 *     instruction is recorded paid with that UTR); not matched = Unsettled with the reason (nearest match).
 *  5. An unsettled instruction can be settled with the UTR by hand (as Resolve on the employee side).
 */
class BtcTreasury
{
    public const STATUSES = ['instructed' => 'Not exported', 'exported' => 'Exported', 'unsettled' => 'Unsettled', 'paid' => 'Paid', 'cancelled' => 'Cancelled'];

    public static function ready(): bool
    {
        return Schema::hasTable('btc_pay_instructions') && Schema::hasColumn('btc_cases', 'pay_instruction_id');
    }

    /**
     * New payment instructions for instructed bills / advances that have none yet: one per vendor and instruction
     * day. A bill or advance on hold, or with nothing to pay, gets none (no zero payment).
     */
    public static function sync(int $company): void
    {
        if (! self::ready()) {
            return;
        }
        $free = fn ($w) => $w->whereNull('on_hold')->orWhere('on_hold', 0);
        $bills = BtcCase::where('company_id', $company)->where('status', 'fin_approved')->whereNotNull('pay_instructed_at')->whereNull('pay_instruction_id')
            ->where($free)->get()->filter(fn ($c) => round((float) $c->net_payable - (float) $c->paid_amount, 2) > 0);
        self::group($company, 'invoice', $bills, fn ($c) => Carbon::parse($c->pay_instructed_at)->toDateString(), fn ($c) => round((float) $c->net_payable - (float) $c->paid_amount, 2),
            fn ($c) => (string) $c->pay_instruction_ref);
        if (Schema::hasColumn('btc_cases', 'adv_stage')) {
            $adv = BtcCase::where('company_id', $company)->where('status', 'advance_requested')->where('adv_stage', 'instructed')->whereNull('adv_instruction_id')
                ->whereNull('advance_paid_on')->get()->filter(fn ($c) => self::advanceDue($c) > 0);
            self::group($company, 'advance', $adv, fn ($c) => Carbon::parse($c->adv_instructed_at ?: $c->updated_at)->toDateString(), fn ($c) => self::advanceDue($c),
                fn ($c) => (string) ($c->adv_instruction_ref ?? ''));
        }
    }

    public static function advanceDue(BtcCase $c): float
    {
        return round($c->advance_approved !== null ? (float) $c->advance_approved : (float) $c->advance_amount, 2);
    }

    private static function group(int $company, string $kind, Collection $cases, callable $day, callable $due, callable $ref): void
    {
        $col = $kind === 'invoice' ? 'pay_instruction_id' : 'adv_instruction_id';
        foreach ($cases->groupBy(fn ($c) => mb_strtoupper(trim((string) ($c->vendor_code ?: $c->vendor_name))).'|'.$day($c)) as $set) {
            $first = $set->first();
            DB::transaction(function () use ($company, $kind, $set, $first, $day, $due, $ref, $col) {
                $ids = $set->pluck('id')->all();
                // another Treasury user may have grouped them a moment ago
                if (BtcCase::whereIn('id', $ids)->whereNotNull($col)->lockForUpdate()->exists()) {
                    return;
                }
                $no = BtcFocusExport::nextDoc(($kind === 'invoice' ? 'BTCP/' : 'BTCA/').'{fy}/', $day($first), $company);
                $id = DB::table('btc_pay_instructions')->insertGetId(['company_id' => $company, 'kind' => $kind, 'instruction_no' => $no,
                    'vendor_code' => $first->vendor_code ?: null, 'vendor_name' => mb_substr((string) ($first->vendor_name ?: 'Vendor not known'), 0, 250),
                    'amount' => round($set->sum(fn ($c) => $due($c)), 2), 'cases_count' => count($ids), 'case_ids' => json_encode($ids),
                    'instructed_on' => $day($first), 'instruction_ref' => mb_substr(implode(', ', array_unique(array_filter($set->map($ref)->all()))), 0, 60) ?: null,
                    'status' => 'instructed', 'created_at' => now(), 'updated_at' => now()]);
                BtcCase::whereIn('id', $ids)->update([$col => $id]);
            });
        }
    }

    /**
     * Before an instruction goes into a payment file: its bills / advance as they are now - one put on hold, returned
     * or already paid leaves the instruction (it gets a new one when instructed again); the amount is what is due now.
     * An instruction with nothing left is cancelled.
     */
    public static function refresh(object $i): object
    {
        if ($i->status !== 'instructed') {
            return $i;
        }
        $col = $i->kind === 'invoice' ? 'pay_instruction_id' : 'adv_instruction_id';
        $keep = [];
        $amount = 0.0;
        foreach (self::cases($i) as $c) {
            $ok = $i->kind === 'invoice'
                ? $c->status === 'fin_approved' && ! $c->on_hold && ($due = round((float) $c->net_payable - (float) $c->paid_amount, 2)) > 0
                : $c->status === 'advance_requested' && ($c->adv_stage ?? null) === 'instructed' && ! $c->advance_paid_on && ($due = self::advanceDue($c)) > 0;
            if ($ok) {
                $keep[] = $c->id;
                $amount += $due;
            } else {
                BtcCase::whereKey($c->id)->update([$col => null]);
            }
        }
        $upd = ['case_ids' => json_encode($keep), 'cases_count' => count($keep), 'amount' => round(max(0, $amount - (float) $i->tds), 2), 'updated_at' => now()]
            + ($keep ? [] : ['status' => 'cancelled']);
        DB::table('btc_pay_instructions')->where('id', $i->id)->update($upd);

        return DB::table('btc_pay_instructions')->where('id', $i->id)->first();
    }

    /** Advance: the TDS kept back from the advance (set before the payment export); the amount to pay is net of it. */
    public static function setTds(object $i, float $tds, $user): void
    {
        if ($i->kind !== 'advance' || $i->status !== 'instructed') {
            throw new RuntimeException('TDS can be set only on an advance instruction not yet exported.');
        }
        $gross = round(self::cases($i)->sum(fn ($c) => self::advanceDue($c)), 2);
        if ($tds < 0 || $tds >= $gross) {
            throw new RuntimeException('TDS must be 0 or more and less than the advance '.number_format($gross, 2).'.');
        }
        DB::table('btc_pay_instructions')->where('id', $i->id)->update(['tds' => round($tds, 2), 'amount' => round($gross - $tds, 2), 'updated_at' => now()]);
        self::log($i, 'treasury_tds', 'TDS on the advance Rs '.number_format($tds, 2).' - to pay Rs '.number_format($gross - $tds, 2).' ('.$i->instruction_no.')', $user);
    }

    /** The instructions of a list (kind, export status), newest first. */
    public static function list(int $company, string $kind, string $status)
    {
        return DB::table('btc_pay_instructions')->where('company_id', $company)->where('kind', $kind)
            ->when($status !== '', fn ($q) => $q->where('status', $status))->orderByDesc('instructed_on')->orderByDesc('id');
    }

    public static function cases(object $ins): Collection
    {
        return BtcCase::whereIn('id', (array) json_decode((string) $ins->case_ids, true))->orderBy('id')->get();
    }

    /**
     * Focus payment import rows - the columns and fixed values of the employee payment export (FocusPaymentExport),
     * with the vendor's Focus account and the BTC instruction as reference.
     */
    public static function exportRows(Collection $instructions): array
    {
        $rows = [];
        foreach ($instructions as $i) {
            $cases = self::cases($i);
            $bills = $cases->pluck('bill_no')->filter()->unique()->take(6)->implode(', ');
            $narr = $i->kind === 'invoice'
                ? 'Being payment to '.$i->vendor_name.' against BTC bill no. '.$bills.($cases->count() > 6 ? ' and others' : '').' ('.$i->instruction_no.')'
                : 'Being advance payment to '.$i->vendor_name.' for '.$cases->pluck('case_no')->implode(', ').' ('.$i->instruction_no.')';
            $rows[] = ['', date('d-m-Y'), date('H:i:s'), (string) config('btc.focus_export.cash_bank_ac', 'BANK-26'), '', mb_substr($narr, 0, 500), '', 'NEFT',
                'N/A', 'N/A', 'N/A', (string) config('btc.focus_export.crop_default', 'All Crop'), 'N/A',
                (string) (config('btc.focus_export.business_entity')['VNR'] ?? '120'), 'N/A', 'FIN', (string) config('btc.treasury.pmt_category', 'Vendor Payment'), 'N/A',
                'RAIPUR', '22', 'BSF', 'CM', 'SUB_DEPT_FIN_124', '', strtoupper((string) $i->vendor_code), number_format((float) $i->amount, 2, '.', ''),
                (string) $i->instruction_no, 'Payment for '.$i->vendor_name, '0.00', '0.00', ''];
        }

        return $rows;
    }

    /** Instructions with a problem that keeps them out of the payment file (no vendor code). */
    public static function exportProblems(object $i): array
    {
        $p = [];
        if (trim((string) $i->vendor_code) === '') {
            $p[] = 'no vendor code (link the vendor from the core vendor list)';
        }
        if ((float) $i->amount <= 0) {
            $p[] = 'nothing to pay';
        }

        return $p;
    }

    public static function markExported(array $ids, string $file, $user): void
    {
        DB::table('btc_pay_instructions')->whereIn('id', $ids)->where('status', 'instructed')
            ->update(['status' => 'exported', 'exported_at' => now(), 'exported_by' => $user->name ?? 'system', 'export_file' => mb_substr($file, 0, 120), 'updated_at' => now()]);
        foreach (DB::table('btc_pay_instructions')->whereIn('id', $ids)->get() as $i) {
            self::log($i, 'treasury_export', 'Payment instruction '.$i->instruction_no.' in the payment export '.$file, $user);
        }
    }

    /**
     * Verify Payments: the exported / unsettled instructions checked with the bank (the employee payments' bank
     * verification API). Returns the counts.
     */
    public static function verify(int $company, $user): array
    {
        $url = (string) config('btc.treasury.verify_url');
        if ($url === '') {
            throw new RuntimeException('The bank verification address is not set (PAYMENT_VERIFY_API_URL in .env, as for employee payments).');
        }
        $list = DB::table('btc_pay_instructions')->where('company_id', $company)->whereIn('status', ['exported', 'unsettled'])->orderBy('id')->limit(300)->get();
        $out = ['total' => $list->count(), 'matched' => 0, 'unsettled' => 0, 'errors' => []];
        if ($list->isEmpty()) {
            return $out;
        }
        $mx = new BtcMatrixVerify;
        $payments = [];
        $map = [];
        foreach ($list as $i) {
            $c = self::cases($i)->first();
            $acc = $c ? $mx->account($c) : null;
            if (! $acc) {
                self::unsettle($i, 'No bank account for the vendor (BTC vendor bank / core vendor list)', $user);
                $out['unsettled']++;
                continue;
            }
            $payments[] = ['beneficiary_account_number' => $acc, 'amount' => round((float) $i->amount, 2),
                'date' => Carbon::parse($i->exported_at ?: $i->instructed_on)->format('Y-m-d'), 'source' => 'Xeasy_BTC', 'source_reference' => (string) $i->instruction_no];
            $map[count($payments) - 1] = $i;
        }
        if (! $payments) {
            return $out;
        }
        try {
            $http = Http::timeout(60)->acceptJson()->withOptions(['verify' => \App\Support\TlsVerify::option()]);
            if ((string) config('btc.treasury.verify_key') !== '') {
                $http = $http->withHeaders(['X-API-Key' => (string) config('btc.treasury.verify_key')]);
            }
            $res = $http->post($url, ['payments' => $payments]);
        } catch (\Throwable $e) {
            throw new RuntimeException('The bank verification service could not be reached: '.mb_substr($e->getMessage(), 0, 200));
        }
        $json = $res->json();
        if (! $res->successful() || ! is_array($json) || ! isset($json['results'])) {
            throw new RuntimeException('The bank verification service answered '.$res->status().'.');
        }
        foreach ((array) $json['results'] as $r) {
            $i = $map[$r['index'] ?? -1] ?? null;
            if (! $i) {
                continue;
            }
            if (($r['match_status'] ?? '') === 'matched' && ! empty($r['transaction'])) {
                $t = $r['transaction'];
                $utr = (string) ($t['utr_number'] ?? $t['bank_reference'] ?? '');
                if (\App\Support\PaymentUtr::missingProof($t['utr_number'] ?? null, $t['bank_reference'] ?? null, $t['credit_reference'] ?? null)) {
                    self::unsettle($i, 'Bank match has no UTR - enter the UTR to settle', $user);
                    $out['unsettled']++;
                    continue;
                }
                if (isset($t['amount']) && abs((float) $t['amount'] - (float) $i->amount) > 1) {
                    self::unsettle($i, 'Bank amount '.$t['amount'].' differs from the instruction amount '.$i->amount, $user);
                    $out['unsettled']++;
                    continue;
                }
                try {
                    self::settle($i, $utr, (string) ($t['value_date'] ?? $t['date'] ?? now()->toDateString()), $user, 'bank verification');
                    $out['matched']++;
                } catch (RuntimeException $e) {
                    self::unsettle($i, $e->getMessage(), $user);
                    $out['unsettled']++;
                    $out['errors'][] = $i->instruction_no.': '.$e->getMessage();
                }
            } else {
                $why = 'Payment not found in bank';
                if (! empty($r['mismatch_reasons'])) {
                    $why .= ' | Reason: '.implode(', ', array_map(fn ($x) => is_array($x) ? ($x['reason'] ?? json_encode($x)) : (string) $x, (array) $r['mismatch_reasons']));
                }
                if (! empty($r['nearest_match']['utr_number'])) {
                    $n = $r['nearest_match'];
                    $why .= ' | Nearest match - UTR: '.$n['utr_number'].', Amount: '.($n['amount'] ?? '').', Date: '.($n['value_date'] ?? '');
                }
                self::unsettle($i, $why, $user);
                $out['unsettled']++;
            }
        }
        Log::info('btc treasury verify', ['company' => $company, 'total' => $out['total'], 'matched' => $out['matched'], 'unsettled' => $out['unsettled']]);

        return $out;
    }

    /**
     * Record the instruction paid with the UTR: each bill paid its amount due (one bank transfer - the second and
     * later bills carry the UTR with their BTC number, as a bulk transfer on the Treasury screen), or the advance paid.
     * The payments are already matched with the bank and in the payment export, so they are not sent to Matrix or
     * exported again.
     */
    public static function settle(object $i, string $utr, string $paidOn, $user, string $how): void
    {
        $utr = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $utr));
        if (strlen($utr) < 6) {
            throw new RuntimeException('Enter the UTR of the payment.');
        }
        if (! in_array($i->status, ['exported', 'unsettled'], true)) {
            throw new RuntimeException('Only an exported or unsettled instruction can be settled.');
        }
        $wf = app(BtcWorkflow::class);
        DB::transaction(function () use ($i, $utr, $paidOn, $user, $how, $wf) {
            $lock = DB::table('btc_pay_instructions')->where('id', $i->id)->lockForUpdate()->first();
            if (! $lock || $lock->status === 'paid') {
                throw new RuntimeException('Already paid.');
            }
            $n = 0;
            foreach (self::cases($i) as $c) {
                $mark = ['matrix_status' => 'verified', 'matrix_message' => 'Matched on BTC Treasury '.$how.' ('.$i->instruction_no.')', 'focus_doc' => mb_substr('PAY '.$i->instruction_no, 0, 40)];
                if ($i->kind === 'invoice') {
                    $due = round((float) $c->net_payable - (float) $c->paid_amount, 2);
                    if ($due <= 0) {
                        continue;
                    }
                    $wf->act($c, 'pay', ['paid_amount' => $due, 'paid_on' => $paidOn, 'payment_mode' => 'neft', 'utr_number' => $n === 0 ? $utr : $utr.substr(preg_replace('/\D/', '', $c->case_no), -5),
                        'payment_bank_ref' => $utr, 'remark' => 'BTC Treasury '.$i->instruction_no.' ('.$how.')'], $user);
                    $pid = DB::table('btc_payments')->where('btc_case_id', $c->id)->orderByDesc('id')->value('id');
                    if ($pid) {
                        DB::table('btc_payments')->where('id', $pid)->update(array_intersect_key($mark, array_flip(array_filter(['matrix_status', 'matrix_message', 'focus_doc'], fn ($k) => Schema::hasColumn('btc_payments', $k)))));
                    }
                } else {
                    // the instruction's TDS is kept back from its first advance
                    $tds = $n === 0 ? (float) $i->tds : 0.0;
                    $wf->act($c, 'advance_paid', ['advance_paid_amount' => round(self::advanceDue($c) - $tds, 2), 'advance_payment_ref' => $n === 0 ? $utr : $utr.substr(preg_replace('/\D/', '', $c->case_no), -5),
                        'advance_paid_on' => $paidOn, 'tds_on_advance' => $tds, 'remark' => 'BTC Treasury '.$i->instruction_no.' ('.$how.')'], $user);
                }
                $n++;
            }
            DB::table('btc_pay_instructions')->where('id', $i->id)->update(['status' => 'paid', 'utr_number' => $utr, 'paid_on' => Carbon::parse($paidOn)->toDateString(),
                'paid_amount' => $i->amount, 'unsettled_reason' => null, 'verified_at' => now(), 'verified_by' => $user->name ?? 'system', 'updated_at' => now()]);
        });
    }

    private static function unsettle(object $i, string $why, $user): void
    {
        DB::table('btc_pay_instructions')->where('id', $i->id)->update(['status' => 'unsettled', 'unsettled_reason' => mb_substr($why, 0, 500), 'verified_at' => now(),
            'verified_by' => $user->name ?? 'system', 'updated_at' => now()]);
    }

    private static function log(object $i, string $action, string $remark, $user): void
    {
        foreach ((array) json_decode((string) $i->case_ids, true) as $cid) {
            \App\Models\BtcCaseLog::create(['btc_case_id' => $cid, 'action' => $action, 'from_status' => null, 'to_status' => null, 'remark' => mb_substr($remark, 0, 500),
                'user_id' => $user->id ?? null, 'user_name' => $user->name ?? 'system']);
        }
    }
}
