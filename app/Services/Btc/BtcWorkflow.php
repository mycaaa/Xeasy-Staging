<?php

namespace App\Services\Btc;

use App\Models\BtcCase;
use App\Models\BtcCaseLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * BTC-01 / BTC-V2: stage rules of the Bill To Company process (config/btc.php).
 *
 * BTC-V2 (19 Nov 2026, requirement sheet item 24) - revised workflow, all in Xeasy (no Nova, DMS only for the paper):
 *  A admin_booking:    draft -> (pending_manager ->) booking_requested -> booked -> bill_with_dms (Admin hands the
 *                      physical bill to DMS) -> bill_with_finance (DMS hands it to Finance) -> bill_submitted
 *  B employee_advance: draft -> pending_manager -> (advance_requested -> advance_paid ->) booked -> bill_submitted
 *                      (the employee uploads the bill against the same request)
 *  C direct_bill:      created by Bill Upload by Finance (vendor / e-mail / other department bill) -> bill_submitted
 *  then: bill_submitted (data extraction, the read fields corrected) -> extracted (Finance Verifier 1: verify / return /
 *  reject) -> finance_verified (Focus entry by the verifier, exported) -> focus_done (Finance Approval: approve /
 *  return / reject / hold) -> fin_approved (Treasury payment) -> paid -> closed.
 *
 * Controls: duplicate invoice and own-claim overlap checked at Verifier 1; air boarding pass / original bill rules at
 * the Focus entry (switchable); Finance Approver is not the Verifier 1 of the case; approval limit applies; payment
 * needs a UTR and cannot exceed the net payable; closure only when every condition is met (closureGaps).
 */
class BtcWorkflow
{
    /** stages in which Finance works on the bill */
    public const WORK = ['bill_submitted', 'extracted', 'finance_verified', 'focus_done', 'fin_approved', 'paid'];

    /** action => [allowed from statuses, permission (null = case owner / named approver), to status] */
    public const ACTIONS = [
        'submit' => [['draft'], null, null],
        'manager_approve' => [['pending_manager'], 'manager', null],
        'manager_reject' => [['pending_manager'], 'manager', 'rejected'],
        // BTC-MGR-RET-01 (1 Dec 2026, testing point 60): the manager sends the request back to the requester to correct
        // and submit again (it becomes a draft again, with the reason)
        'manager_return' => [['pending_manager'], 'manager', 'draft'],
        // BTC-REQ-05 (16 Nov 2026): admin booking queue - the BTC admin confirms, changes or cancels the booking
        'confirm_booking' => [['booking_requested'], 'btc.booking', 'booked'],
        'modify_booking' => [['booked'], 'btc.booking', null],
        // BTC-BUS-01 (26 Nov 2026, testing point 27): no seat in the class asked for - the booking desk proposes a higher
        // class with the reason; the reporting manager approves it (or not) before it is booked
        'propose_class' => [['booking_requested'], 'btc.booking', 'class_approval'],
        'class_approve' => [['class_approval'], 'manager', 'booking_requested'],
        'class_reject' => [['class_approval'], 'manager', 'booking_requested'],
        'cancel_booking' => [['booking_requested', 'booking_review', 'booked'], 'btc.booking', 'cancelled'],
        // point 106 (15 Dec 2026): two-level admin booking - a Level 2 admin (BTC Settings) reviews the booking made by
        // Level 1 and approves it (it then goes on as before: booked, or to the advance) or returns it to Level 1
        'booking_l2_approve' => [['booking_review'], 'booking_l2', null],
        'booking_l2_return' => [['booking_review'], 'booking_l2', 'booking_requested'],
        // BTC-REQ-19 (17 Nov 2026): the BTC admin changes the vendor before / after booking (reason logged)
        'change_vendor' => [['booking_requested', 'booked'], 'btc.booking', null],
        // BTC-V2: Admin records that the physical bill was handed over to DMS; DMS records receiving it and handing it to Finance
        'forward_to_dms' => [['booked'], 'btc.booking', 'bill_with_dms'],
        'dms_receive' => [['bill_with_dms'], 'btc.dms', 'bill_with_finance'],
        'complete_activity' => [['booked'], 'owner|btc.booking', null],
        // BTC-REQ-06: Finance Advance pays the advance; a refund from the vendor is recorded separately
        // BTC-ADV-TREAS-01 (24 Nov 2026, testing point 11): Treasury releases the advance Finance instructed
        'advance_paid' => [['advance_requested'], 'btc.treasury|btc.finance|btc.advance', 'advance_paid'],
        // BTC-SCAN-01 (19 Nov 2026): Finance Advance Approval - pending -> approved -> instructed (to Treasury / bank),
        // only then the advance is paid
        'adv_fin_approve' => [['advance_requested'], 'btc.fin_approver', null],
        'adv_fin_reject' => [['advance_requested'], 'btc.fin_approver', 'rejected'],
        'adv_instruct' => [['advance_requested'], 'btc.fin_approver|btc.advance', null],
        'record_refund' => [['advance_paid', 'booked', 'bill_submitted', 'extracted', 'finance_verified', 'focus_done', 'fin_approved', 'paid', 'cancelled'], 'btc.finance|btc.advance', null],
        'booked' => [['advance_paid'], null, 'booked'],
        // BTC-V2: the employee uploads the soft copy against his own request; Finance uploads through Bill Upload by Finance
        'submit_bill' => [['booked', 'advance_paid', 'returned'], null, 'bill_submitted'],
        'finance_upload' => [['booked', 'advance_paid', 'bill_with_dms', 'bill_with_finance', 'returned', 'scanned', 'pending_receipt'], 'btc.bill_upload|btc.finance|btc.dms', 'bill_submitted'],
        // BTC-96-01 (12 Dec 2026, testing point 96 / 75): DMS scans the bill against its request and hands it over; Finance
        // confirms receipt (a request's bill is then read for the Punch Screen; a bill with no request goes to the Punch
        // Screen, where its type and whom it is for are chosen)
        'handover' => [['booked', 'advance_paid', 'bill_with_dms', 'bill_with_finance', 'returned'], 'btc.dms|btc.bill_upload|btc.finance', 'pending_receipt'],
        'confirm_receipt' => [['pending_receipt'], 'btc.bill_upload|btc.finance', 'scanned'],
        // BTC-SCAN-01: a scanned bill not to be processed (scanned twice, not a BTC bill)
        'discard_scan' => [['scanned', 'pending_receipt'], 'btc.bill_upload|btc.finance|btc.dms', 'cancelled'],
        // BTC-V2 Step 2: the read fields corrected and sent to Finance Verifier 1
        'save_extraction' => [['bill_submitted'], 'btc.bill_upload|btc.finance', null],
        'confirm_extraction' => [['bill_submitted'], 'btc.bill_upload|btc.finance', 'extracted'],
        // BTC-V2: Finance Verifier 1, then the Focus entry on the same screen
        'verify1' => [['extracted'], 'btc.verifier', 'finance_verified'],
        'verify1_return' => [['extracted'], 'btc.verifier', 'bill_submitted'],
        'verify1_reject' => [['extracted'], 'btc.verifier', 'rejected'],
        'focus_entry' => [['finance_verified'], 'btc.verifier', 'focus_done'],
        // BTC-V2: Finance Approval (final), then Treasury
        'fin_approve' => [['focus_done'], 'btc.fin_approver', 'fin_approved'],
        'fin_return' => [['focus_done'], 'btc.fin_approver', null],
        'fin_reject' => [['focus_done'], 'btc.fin_approver', 'rejected'],
        // BTC-PAY-02 (20 Nov 2026, tracker tab "Data Punching Form ..." 6 d): payment instruction to Treasury
        'pay_instruct' => [['fin_approved'], 'btc.fin_approver', null],
        'pay' => [['fin_approved'], 'btc.treasury', 'paid'],
        // BTC-PAY-01 (17 Nov 2026): a failed / returned payment is reversed with its reason (back to Treasury)
        'payment_failed' => [['fin_approved', 'paid'], 'btc.treasury', 'fin_approved'],
        'close' => [['paid'], 'btc.finance|btc.fin_approver|btc.treasury', 'closed'],
        // BTC-CLOSE-01: documents formally waived by an authorised person; a financial hold blocks approval, payment, closure
        'waive_document' => [self::WORK, 'btc.checker|btc.fin_approver|btc.admin', null],
        'hold' => [self::WORK, 'btc.verifier|btc.fin_approver|btc.checker|btc.admin', null],
        'release_hold' => [self::WORK, 'btc.fin_approver|btc.checker|btc.admin', null],
        // back to the requester for a better bill (a bill he uploaded is unreadable / wrong)
        'return' => [['bill_submitted', 'extracted'], 'btc.bill_upload|btc.finance|btc.verifier', 'returned'],
        'receive_document' => [['booked', 'bill_with_dms', 'bill_with_finance', 'bill_submitted', 'extracted', 'finance_verified', 'focus_done', 'fin_approved', 'paid'], 'btc.dms|btc.bill_upload|btc.finance|btc.verifier', null],
        'cancel' => [['draft', 'pending_manager', 'booking_requested', 'advance_requested', 'booked', 'returned'], null, 'cancelled'],
    ];

    public static function next(string $route, string $after): string
    {
        // after submit / manager approval
        if ($after === 'submit') {
            // BTC-REQ-03: an admin booking now goes to the admin booking queue (was "booked" at once, with no booking details)
            return ['admin_booking' => 'booking_requested', 'employee_advance' => 'pending_manager', 'direct_bill' => 'bill_submitted'][$route] ?? 'booking_requested';
        }

        return $after;
    }

    /** Which actions this user may take on this case now. */
    public static function allowed(BtcCase $c, $user): array
    {
        $out = [];
        foreach (self::ACTIONS as $action => [$from, $perm]) {
            if (in_array($c->status, $from, true) && self::may($c, $user, $perm, $action) && self::fits($c, $action)) {
                $out[] = $action;
            }
        }

        return $out;
    }

    /** BTC-PAY-01 / BTC-CLOSE-01: actions that depend on the case's state beyond its status. */
    private static function fits(BtcCase $c, string $action): bool
    {
        $held = (bool) ($c->on_hold ?? false);

        return match ($action) {
            'hold' => ! $held,
            'release_hold' => $held,
            'pay' => ! $held && (! self::instructionRequired() || ! empty($c->pay_instructed_at)),
            'pay_instruct' => ! $held && empty($c->pay_instructed_at),
            'close', 'fin_approve' => ! $held,
            'payment_failed' => (float) $c->paid_amount > 0,
            // a bill uploaded by Finance has no owner to return it to
            'return' => (bool) $c->employee_id && $c->route !== 'direct_bill',
            'waive_document' => (bool) $c->pendingDocuments(),
            // BTC-SCAN-01: Finance Advance Approval stages; a scanned bill is classified on the Classification screen
            'adv_fin_approve', 'adv_fin_reject' => in_array($c->adv_stage ?? null, [null, '', 'pending'], true),
            'adv_instruct' => ($c->adv_stage ?? null) === 'approved',
            'advance_paid' => ! Schema::hasColumn('btc_cases', 'adv_stage') || ! config('btc.advance_approval', true) || ($c->adv_stage ?? null) === 'instructed',
            'finance_upload' => ! in_array($c->status, ['scanned', 'pending_receipt'], true),
            // BTC-96-01: receipt is confirmed on the Receipt Confirmation screen; only a bill scanned with no request is
            // discarded (a request's bill is not - that would cancel the request)
            'handover' => false,
            'confirm_receipt' => false,
            'discard_scan' => $c->isScanEntry(),
            // BTC-BUS-01: only a bus request with a class asked for, and once per proposal
            'propose_class' => in_array($c->category, (array) config('btc.passenger_categories', ['bus']), true) && ! empty($c->travel_class)
                && ($c->class_approval ?? null) !== 'approved',
            default => true,
        };
    }

    /** BTC-PAY-02: Treasury pays a bill only after Finance gives the payment instruction (switchable). */
    public static function instructionRequired(): bool
    {
        return (bool) config('btc.payment_instruction_required', true) && Schema::hasColumn('btc_cases', 'pay_instructed_at');
    }

    /** BTC-TRY-01: a payment entered by the Treasury maker and not yet authorised. */
    public static function pendingPayment(BtcCase $c): ?object
    {
        try {
            return DB::table('btc_payments')->where('btc_case_id', $c->id)->where('status', 'pending')->orderByDesc('id')->first();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** BTC-TRY-01: apply a payment (amount / mode / UTR) to the case; returns the new status. */
    private function applyPayment(BtcCase $c, object|array $p): string
    {
        $p = (object) $p;
        $c->paid_amount = round((float) $c->paid_amount + (float) $p->amount, 2);
        $c->paid_on = $p->paid_on;
        $c->utr_number = $p->utr_number;
        $c->payment_mode = $p->mode;
        $c->payment_bank_ref = $p->bank_ref;
        $full = $c->paid_amount >= round((float) $c->net_payable, 2) - 0.009;
        $c->payment_status = $full ? 'full' : 'partial';

        return $full ? 'paid' : 'fin_approved';
    }

    /** BTC-SOD-01: the steps a person may never take on a request that is his own (as employee or as the one who raised it). */
    public const NOT_ON_OWN = ['booking_l2_approve', 'manager_approve', 'manager_reject', 'manager_return', 'class_approve', 'class_reject', 'adv_fin_approve', 'adv_fin_reject', 'adv_instruct', 'advance_paid',
        'verify1', 'verify1_return', 'verify1_reject', 'focus_entry', 'fin_approve', 'fin_return', 'fin_reject', 'pay_instruct', 'pay',
        'waive_document', 'release_hold'];

    public static function isOwn(BtcCase $c, $user): bool
    {
        $empId = (int) ($user->employee_id ?? 0);

        return ($empId > 0 && $empId === (int) $c->employee_id) || (int) ($user->id ?? 0) === (int) $c->created_by;
    }

    /** Point 106: Level 2 booking admins (user ids) from BTC Settings. */
    public static function l2Users(): array
    {
        return array_values(array_filter(array_map('intval', explode(',', (string) config('btc.booking.l2_users', '')))));
    }

    /** Point 106: two-level admin booking is on (setting on, a Level 2 admin chosen, the database updated). */
    public static function twoLevel(): bool
    {
        return (bool) config('btc.booking.two_level', true) && self::l2Users() && Schema::hasColumn('btc_cases', 'booking_l2_by');
    }

    public static function may(BtcCase $c, $user, ?string $perm, string $action): bool
    {
        if (! $user) {
            return false;
        }
        $empId = (int) ($user->employee_id ?? 0);
        $can = fn ($p) => method_exists($user, 'can') && $user->can($p);
        // BTC-SOD-01 (24 Nov 2026, testing point 12): nobody approves, verifies or pays his own request - not even a BTC
        // admin. Samrat Gupta (BTC/26/00024) and Dipesh Paul (BTC/26/00025) approved their own advance as manager,
        // then as Finance, and gave the payment instruction, because the BTC admin right allowed every step.
        if (in_array($action, self::NOT_ON_OWN, true) && self::isOwn($c, $user)) {
            return false;
        }
        if ($can('btc.admin')) {
            return true;
        }
        if ($perm === null) {
            $own = $empId > 0 && ($empId === (int) $c->employee_id || (int) $user->id === (int) $c->created_by);
            // a returned case can be corrected by the owner only if it was returned to the bill stage
            if ($action === 'submit_bill' && $c->status === 'returned') {
                return $own && in_array($c->return_to, [null, 'bill_submitted', 'booked'], true);
            }

            return $own;
        }
        if ($perm === 'manager') {
            return $empId > 0 && $empId === (int) $c->manager_id;
        }
        if ($perm === 'booking_l2') {   // point 106: a Level 2 booking admin chosen on BTC Settings
            return in_array((int) $user->id, self::l2Users(), true);
        }
        foreach (explode('|', $perm) as $p) {
            if ($p === 'owner' ? ($empId > 0 && ($empId === (int) $c->employee_id || (int) $user->id === (int) $c->created_by)) : $can($p)) {
                return true;
            }
        }

        return false;
    }

    /** BTC-MGR-RET-01: the request details the requester may correct after the manager returned the request. */
    private function applyCorrection(BtcCase $c, array $d): void
    {
        $text = ['purpose' => 500, 'location' => 150, 'travel_from' => 100, 'travel_to' => 100, 'request_remarks' => 500, 'guests' => 500];
        foreach ($text as $k => $max) {
            if (array_key_exists($k, $d) && Schema::hasColumn('btc_cases', $k)) {
                $v = trim((string) $d[$k]);
                if ($k === 'purpose' && $v === '') {
                    throw new RuntimeException('The purpose cannot be empty.');
                }
                $c->{$k} = $v === '' ? null : mb_substr($v, 0, $max);
            }
        }
        foreach (['service_from', 'service_to', 'travel_date', 'return_date'] as $k) {
            if (array_key_exists($k, $d) && Schema::hasColumn('btc_cases', $k)) {
                $v = trim((string) $d[$k]);
                if ($v !== '' && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
                    throw new RuntimeException('Give the dates as dates.');
                }
                $c->{$k} = $v === '' ? null : $v;
            }
        }
        if ($c->service_from && $c->service_to && (string) $c->service_to < (string) $c->service_from) {
            throw new RuntimeException('The "to" date cannot be before the "from" date.');
        }
        if ($c->travel_date && $c->return_date && (string) $c->return_date < (string) $c->travel_date) {
            throw new RuntimeException('The return date cannot be before the travel date.');
        }
        if (array_key_exists('estimated_amount', $d) && $d['estimated_amount'] !== '' && $d['estimated_amount'] !== null) {
            $v = (float) $d['estimated_amount'];
            if ($v < 0 || $v > 9999999.99) {
                throw new RuntimeException('Give a valid estimated amount.');
            }
            $c->estimated_amount = round($v, 2);
        }
        if (array_key_exists('pax_count', $d) && $d['pax_count'] !== '' && Schema::hasColumn('btc_cases', 'pax_count')) {
            $n = (int) $d['pax_count'];
            if ($n < 1 || $n > 500) {
                throw new RuntimeException('Give the number of persons (1 or more).');
            }
            $c->pax_count = $n;
        }
    }

    public function act(BtcCase $c, string $action, array $d, $user): BtcCase
    {
        if (! isset(self::ACTIONS[$action])) {
            throw new RuntimeException('Unknown action.');
        }
        [$from, $perm, $to] = self::ACTIONS[$action];
        if (! in_array($c->status, $from, true)) {
            throw new RuntimeException('This step is not possible while the case is "'.$c->statusLabel().'".');
        }
        if (! self::may($c, $user, $perm, $action)) {
            if (in_array($action, self::NOT_ON_OWN, true) && self::isOwn($c, $user)) {
                throw new RuntimeException('This is your own request: it must be approved, verified and paid by someone else (your reporting manager / Finance).');
            }
            throw new RuntimeException('You are not allowed to do this step on this case.');
        }
        if (in_array($action, ['pay', 'close', 'fin_approve'], true) && ($c->on_hold ?? false)) {
            throw new RuntimeException('The case is on financial hold ('.$c->hold_reason.'). Release the hold first.');
        }
        if ($action === 'pay' && self::instructionRequired() && empty($c->pay_instructed_at)) {
            throw new RuntimeException('Finance has not given the payment instruction for this case yet (Payment Approval > Approved).');
        }
        $old = $c->status;
        $payRow = null;      // BTC-PAY-01: payment row written with the status change
        $failRow = null;
        $remark = trim((string) ($d['remark'] ?? ''));
        $now = now();

        switch ($action) {
            case 'submit':
                // BTC-MGR-RET-01: a request returned by the manager is corrected here and goes back for approval
                if ($c->isReturnedForCorrection()) {
                    $this->applyCorrection($c, $d);
                    $c->manager_action_at = null;
                    $c->manager_remark = null;
                }
                // point 110 (15 Dec 2026): Admin Booking Required needs the booking date after N working days' notice
                if ($c->route === 'admin_booking' && $c->service_from
                    && \Carbon\Carbon::parse($c->service_from)->lt(BtcCalendar::earliestBookingDate())) {
                    throw new RuntimeException('Admin booking: the booking date must be on or after '.BtcCalendar::earliestBookingDate()->format('d-m-Y')
                        .' (at least '.BtcCalendar::leadDays().' working days\' notice). Change the date and submit again.');
                }
                $to = self::next($c->route, 'submit');
                // BTC-REQ-03: an employee's own admin-booking request is approved by the reporting manager first;
                // one raised by the BTC admin goes straight to the booking queue
                if ($c->route === 'admin_booking' && ! $user->can('btc.admin') && ! $user->can('btc.booking') && $c->manager_id) {
                    $to = 'pending_manager';
                }
                if ($c->route === 'admin_booking') {
                    $c->booking_status = 'requested';
                }
                if ($c->route === 'employee_advance') {
                    // BTC-REQ-13: quotation / advance amounts entered with the submit
                    foreach (['quotation_amount', 'advance_amount'] as $k) {
                        if (isset($d[$k]) && $d[$k] !== '') {
                            $c->{$k} = round((float) $d[$k], 2);
                        }
                    }
                    if ((float) $c->advance_amount > (float) $c->quotation_amount && (float) $c->quotation_amount > 0) {
                        throw new RuntimeException('Advance required cannot be more than the quotation amount.');
                    }
                    if (! $c->manager_id) {
                        throw new RuntimeException('No reporting manager found for the approval.');
                    }
                    // BTC-ADV-02: no new advance while an old one is unsettled beyond the settlement days
                    if ((float) $c->advance_amount > 0 && ! $user->can('btc.admin') && ($old = self::overdueAdvances((int) $c->employee_id, (int) $c->id))->isNotEmpty()) {
                        throw new RuntimeException('An earlier advance is not settled: '.$old->pluck('case_no')->implode(', ').' (paid over '.config('btc.advance_settle_days', 30).' days ago, no bill yet). Submit that bill first, or ask the BTC admin.');
                    }
                    if (! $c->files()->where('kind', 'quotation')->exists() || ! $c->quotation_amount) {
                        throw new RuntimeException('Attach the vendor quotation and its amount first.');
                    }
                }
                if ($c->route === 'direct_bill') {
                    $this->requireBill($c);
                    $c->bill_submitted_at = $now;
                    $c->bill_submitted_by = $user->id;
                }
                break;
            case 'manager_approve':
                $this->withinLimit($user, (float) ($c->quotation_amount ?: $c->estimated_amount ?: $c->advance_amount), 'approve this request');
                if ($c->route === 'admin_booking') {
                    $to = 'booking_requested';
                    // BTC-TRIP-01 (25 Nov 2026, testing points 20 / 21): for an Air / Train booking the manager chooses the
                    // booking type (corporate / normal); the booking desk sees it
                    if (in_array($c->category, (array) config('btc.booking_type_categories', ['air']), true) && Schema::hasColumn('btc_cases', 'booking_type')) {   // BTC-TRIP-02: Air only
                        $bt = (string) ($d['booking_type'] ?? '');
                        if (! array_key_exists($bt, (array) config('btc.booking_types'))) {
                            throw new RuntimeException('Choose the booking type: Corporate booking or Normal booking.');
                        }
                        $c->booking_type = $bt;
                        $remark = trim(config('btc.booking_types.'.$bt).($remark ? ' - '.$remark : ''));
                    }
                } else {
                    // BTC-REQ-06: the manager may approve less advance than requested
                    $req = (float) $c->advance_amount;
                    $appr = isset($d['advance_approved']) && $d['advance_approved'] !== '' ? round((float) $d['advance_approved'], 2) : $req;
                    if ($appr < 0 || $appr > $req + 0.009) {
                        throw new RuntimeException('Approved advance must be between 0 and the requested '.number_format($req, 2).'.');
                    }
                    $c->advance_approved = $req > 0 ? $appr : null;
                    $to = $appr > 0 ? 'advance_requested' : 'booked';
                }
                $c->manager_action_at = $now;
                $c->manager_remark = $remark ?: 'Approved';
                break;
            case 'propose_class':   // BTC-BUS-01
                $pc = (string) ($d['proposed_class'] ?? '');
                if (BusEligibility::rank($pc) <= BusEligibility::rank($c->travel_class)) {
                    throw new RuntimeException('Propose a class higher than the one asked for ('.($c->travel_class ?: '-').').');
                }
                if ($remark === '') {
                    throw new RuntimeException('Give the reason for the higher class (e.g. no seat available in '.$c->travel_class.').');
                }
                $c->seat_available = 'N';
                $c->proposed_class = $pc;
                $c->class_reason = mb_substr($remark, 0, 500);
                $c->class_approval = 'pending';
                $remark = 'Higher class proposed: '.$pc.' (asked '.$c->travel_class.') - '.$remark;
                break;
            case 'class_approve':
            case 'class_reject':
                if ($action === 'class_reject' && $remark === '') {
                    throw new RuntimeException('Give the reason for not approving the higher class.');
                }
                $c->class_approval = $action === 'class_approve' ? 'approved' : 'rejected';
                $c->class_approved_by = $user->id;
                $c->class_approved_at = $now;
                $c->class_remark = $remark !== '' ? mb_substr($remark, 0, 500) : null;
                $remark = ($action === 'class_approve' ? 'Higher class '.$c->proposed_class.' approved' : 'Higher class '.$c->proposed_class.' not approved - book '.$c->travel_class.' or cancel').($remark ? ' - '.$remark : '');
                break;
            case 'confirm_booking':
            case 'modify_booking':
                // BTC-BUS-01: seat check and the class booked; above the class asked for only with the manager's approval
                if (in_array($c->category, (array) config('btc.passenger_categories', ['bus']), true) && Schema::hasColumn('btc_cases', 'booked_class') && $c->travel_class) {
                    $bc = (string) ($d['booked_class'] ?? '');
                    if (! BusEligibility::rank($bc)) {
                        throw new RuntimeException('Choose the class booked (AC / Non-AC).');
                    }
                    if (BusEligibility::rank($bc) > BusEligibility::rank($c->travel_class)
                        && ! ($c->class_approval === 'approved' && BusEligibility::rank($bc) <= BusEligibility::rank($c->proposed_class))) {
                        throw new RuntimeException("{$bc} is above the class asked for ({$c->travel_class}): propose the higher class with the reason; the manager must approve it first.");
                    }
                    $c->booked_class = $bc;
                    $c->seat_available = BusEligibility::rank($bc) > BusEligibility::rank($c->travel_class) ? 'N' : 'Y';
                }
                // BTC-VEH-01 (27 Nov 2026, testing point 36): Hired vehicle - availability of the type asked for, the vehicle
                // booked (another type only with the reason; no further approval), vehicle and driver details
                if (in_array($c->category, (array) config('btc.vehicle_categories', ['vehicle']), true) && Schema::hasColumn('btc_cases', 'booked_vehicle_type')) {
                    $bt = (string) ($d['booked_vehicle_type'] ?? '');
                    if (! in_array($bt, (array) config('btc.vehicle_types', ['Sedan', 'SUV']), true)) {
                        throw new RuntimeException('Choose the vehicle type booked (Sedan / SUV).');
                    }
                    $alt = trim((string) ($d['alt_vehicle_reason'] ?? ''));
                    if ($c->vehicle_type && $bt !== $c->vehicle_type && $alt === '') {
                        throw new RuntimeException("{$c->vehicle_type} was asked for: give the reason for arranging {$bt}.");
                    }
                    foreach (['vehicle_no' => 'vehicle number', 'driver_name' => 'driver name', 'driver_phone' => 'driver contact number'] as $k => $l) {
                        if (trim((string) ($d[$k] ?? '')) === '') {
                            throw new RuntimeException("Enter the {$l}.");
                        }
                    }
                    $c->booked_vehicle_type = $bt;
                    $c->vehicle_available = ($c->vehicle_type && $bt !== $c->vehicle_type) ? 'N' : 'Y';
                    $c->alt_vehicle_reason = $c->vehicle_available === 'N' ? mb_substr($alt, 0, 500) : null;
                    $c->vehicle_no = mb_substr(strtoupper(trim((string) $d['vehicle_no'])), 0, 40);
                    $c->driver_name = mb_substr(trim((string) $d['driver_name']), 0, 100);
                    $c->driver_phone = mb_substr(trim((string) $d['driver_phone']), 0, 20);
                }
                // BTC-RET-01 (testing points 38 / 39): the return journey of a round trip booked separately
                if (Schema::hasColumn('btc_cases', 'return_pnr')) {
                    foreach (['return_booking_ref' => 80, 'return_pnr' => 40, 'return_sector' => 120] as $k => $len) {
                        if (array_key_exists($k, $d)) {
                            $c->$k = trim((string) $d[$k]) !== '' ? mb_substr(trim((string) $d[$k]), 0, $len) : null;
                        }
                    }
                    if (! empty($d['return_date'])) {
                        $c->return_date = $d['return_date'];
                    }
                }
                $ref = trim((string) ($d['booking_ref'] ?? ''));
                $amt = round((float) ($d['booking_amount'] ?? 0), 2);
                // BTC-REQ-28 (19 Nov 2026): the booking amount may be zero (complimentary / paid elsewhere); reference still needed
                // BTC-HOTEL-37 (27 Nov 2026, testing point 37): for a Hotel the booking reference is optional
                $refNeeded = $c->category !== 'hotel';
                if (($refNeeded && $ref === '') || $amt < 0 || ! isset($d['booking_amount']) || $d['booking_amount'] === '') {
                    throw new RuntimeException($refNeeded ? 'Enter the booking reference and the booking amount (0 is allowed).' : 'Enter the booking amount (0 is allowed).');
                }
                // BTC-REQ-27 (19 Nov 2026): the admin can set / update the advance to the vendor while confirming the booking
                $adv = isset($d['advance_amount']) && $d['advance_amount'] !== '' ? round((float) $d['advance_amount'], 2) : null;
                if ($adv !== null) {
                    if ($adv < 0 || ($amt > 0 && $adv > $amt + 0.009)) {
                        throw new RuntimeException('Advance must be between 0 and the booking amount '.number_format($amt, 2).'.');
                    }
                    if ($adv > 0 && (float) $c->advance_paid_amount > 0 && abs($adv - (float) $c->advance_paid_amount) > 0.009) {
                        throw new RuntimeException('An advance of Rs '.number_format((float) $c->advance_paid_amount, 2).' is already paid; it cannot be changed here.');
                    }
                }
                if (! empty($d['vendor_id'])) {
                    if ($v = CoreVendors::find($d['vendor_id'])) {   // BTC-VENDOR-CORE-01: core vendor ("C<id>") or old list
                        $this->putVendor($c, $v);
                    }
                } elseif (! empty($d['vendor_name'])) {
                    $c->vendor_name = mb_substr(trim((string) $d['vendor_name']), 0, 200);
                }
                if (! trim((string) $c->vendor_name)) {   // BTC-REQ-27: vendor name is mandatory
                    throw new RuntimeException('Choose the vendor / hotel booked, or type its name.');
                }
                if ($action === 'modify_booking' && $remark === '') {
                    throw new RuntimeException('Give the reason for the change.');
                }
                $c->booking_ref = $ref !== '' ? mb_substr($ref, 0, 80) : null;
                $c->booking_amount = $amt;
                $c->booking_date = $d['booking_date'] ?? $now->toDateString();
                $c->booking_status = $action === 'confirm_booking' ? 'confirmed' : 'modified';
                $c->booking_by = $user->id;
                $c->booking_remark = $remark ?: null;
                foreach (['service_from', 'service_to', 'pnr', 'travel_sector', 'travel_date'] as $k) {
                    if (! empty($d[$k])) {
                        $c->$k = $d[$k];
                    }
                }
                $to = $action === 'confirm_booking' ? 'booked' : $old;
                if ($adv !== null && ! ((float) $c->advance_paid_amount > 0)) {
                    $c->advance_amount = $adv;
                    $c->advance_approved = $adv > 0 ? $adv : null;
                    if ($adv > 0) {
                        $to = 'advance_requested';   // Finance Advance pays the vendor; the case returns to "booked" when paid
                    }
                }
                // point 104 (15 Dec 2026): vendor contact person, mobile and e-mail (filled from the hotel master, editable)
                if (Schema::hasColumn('btc_cases', 'vendor_contact_name')) {
                    foreach (['vendor_contact_name' => 100, 'vendor_contact_mobile' => 20, 'vendor_contact_email' => 150] as $k => $len) {
                        if (array_key_exists($k, $d)) {
                            $c->$k = trim((string) $d[$k]) !== '' ? mb_substr(trim((string) $d[$k]), 0, $len) : null;
                        }
                    }
                    if ($c->vendor_contact_mobile && ! preg_match('/^[0-9+\-\s]{8,20}$/', $c->vendor_contact_mobile)) {
                        throw new RuntimeException('Vendor mobile number: digits only (8 to 15 digits).');
                    }
                    if ($c->vendor_contact_email && ! filter_var($c->vendor_contact_email, FILTER_VALIDATE_EMAIL)) {
                        throw new RuntimeException('Vendor e-mail ID is not valid.');
                    }
                }
                // point 106 (15 Dec 2026): with two-level booking the booking (or the change) goes to a Level 2 admin first
                if (self::twoLevel()) {
                    $c->booking_l2_by = null;
                    $c->booking_l2_at = null;
                    $to = 'booking_review';
                }
                $remark = trim(($action === 'confirm_booking' ? 'Booked' : 'Booking changed').": {$c->vendor_name}".($c->booking_ref ? ", ref {$c->booking_ref}" : '').($c->vehicle_no ?? null ? ", {$c->booked_vehicle_type} {$c->vehicle_no}, driver {$c->driver_name} {$c->driver_phone}".($c->vehicle_available === 'N' ? " (instead of {$c->vehicle_type}: {$c->alt_vehicle_reason})" : '') : '').($c->return_pnr ?? null ? ", return PNR {$c->return_pnr}" : '').', Rs '.number_format($amt, 2)
                    .($adv > 0 ? ', advance Rs '.number_format($adv, 2) : '').($remark ? " - {$remark}" : ''));
                break;
            case 'booking_l2_approve':
                if ((int) $c->booking_by === (int) $user->id) {
                    throw new RuntimeException('The booking was made by you: another Level 2 admin must review it.');
                }
                $c->booking_l2_by = $user->id;
                $c->booking_l2_at = $now;
                $to = ((float) $c->advance_amount > 0 && ! ((float) $c->advance_paid_amount > 0)) ? 'advance_requested' : 'booked';
                $remark = trim('Booking approved by Level 2 admin'.($remark ? ' - '.$remark : ''));
                break;
            case 'booking_l2_return':
                if ($remark === '') {
                    throw new RuntimeException('Give the reason for returning the booking to Level 1.');
                }
                $c->booking_status = 'returned';
                $remark = 'Returned to Level 1 by Level 2 admin - '.$remark;
                break;
            case 'cancel_booking':
                if ($remark === '') {
                    throw new RuntimeException('Give the reason for cancelling the booking.');
                }
                $c->booking_status = 'cancelled';
                break;
            case 'change_vendor':
                $oldV = $c->vendor_name;
                if (! empty($d['vendor_id']) && ($v = CoreVendors::find($d['vendor_id']))) {
                    $this->putVendor($c, $v);
                    $c->new_vendor = false;
                } elseif (trim((string) ($d['vendor_name'] ?? '')) !== '') {
                    $c->vendor_id = null;
                    if (Schema::hasColumn('btc_cases', 'vendor_code')) {
                        $c->vendor_code = null;
                    }
                    $c->vendor_name = mb_substr(trim((string) $d['vendor_name']), 0, 200);
                    $c->vendor_gstin = null;
                    $c->new_vendor = true;
                } else {
                    throw new RuntimeException('Choose the vendor or type its name (vendor name is mandatory).');
                }
                if ($remark === '') {
                    throw new RuntimeException('Give the reason for updating the vendor.');
                }
                $remark = 'Vendor updated from '.($oldV ?: '-').' to '.$c->vendor_name.' - '.$remark;
                $to = $old;
                break;
            case 'forward_to_dms':
                // BTC-V2: the physical bill handed over to DMS (date); the bill is scanned and uploaded later by Finance
                $on = $d['bill_forwarded_dms_on'] ?? null;
                if (! $on || ! strtotime($on) || $on > $now->toDateString()) {
                    throw new RuntimeException('Enter the date the physical bill was handed over to DMS (not a future date).');
                }
                $c->bill_forwarded_dms_on = $on;
                foreach (['bill_no', 'bill_amount'] as $k) {
                    if (! empty($d[$k])) {
                        $c->{$k} = $d[$k];
                    }
                }
                $remark = trim('Physical bill handed over to DMS on '.\Carbon\Carbon::parse($on)->format('d-m-Y').($c->bill_no ? ' (bill '.$c->bill_no.')' : '').($remark ? ' - '.$remark : ''));
                break;
            case 'dms_receive':
                // BTC-V2: DMS records the physical bill received and handed over to Finance
                $rec = $d['dms_received_on'] ?? $now->toDateString();
                $hand = $d['dms_to_finance_on'] ?? $now->toDateString();
                foreach ([$rec, $hand] as $x) {
                    if (! strtotime($x) || $x > $now->toDateString()) {
                        throw new RuntimeException('Enter the received and handed-over dates (not future dates).');
                    }
                }
                if ($hand < $rec) {
                    throw new RuntimeException('The bill cannot be handed to Finance before DMS received it.');
                }
                $c->dms_received_on = $rec;
                $c->dms_to_finance_on = $hand;
                $c->dms_by = $user->id;
                $c->dms_at = $now;
                $c->dms_doc_no = trim((string) ($d['dms_doc_no'] ?? '')) ?: $c->dms_doc_no;
                $c->original_received_on = $c->original_received_on ?: $rec;   // the physical bill is the original
                $remark = trim('Physical bill received by DMS '.\Carbon\Carbon::parse($rec)->format('d-m-Y').', handed to Finance '.\Carbon\Carbon::parse($hand)->format('d-m-Y').($c->dms_doc_no ? ' (DMS no. '.$c->dms_doc_no.')' : '').($remark ? ' - '.$remark : ''));
                break;
            case 'complete_activity':
                $c->activity_completed_on = $d['activity_completed_on'] ?? $now->toDateString();
                $to = $old;
                break;
            case 'record_refund':
                $amt = round((float) ($d['advance_refund'] ?? 0), 2);
                $f = $c->advanceFigures();
                if ($amt <= 0) {
                    throw new RuntimeException('Enter the refund amount received.');
                }
                if ($amt > round($f['balance'], 2) + 0.009) {
                    throw new RuntimeException('Refund '.number_format($amt, 2).' is more than the advance still outstanding '.number_format($f['balance'], 2).'.');
                }
                $c->advance_refund = round((float) $c->advance_refund + $amt, 2);
                $c->advance_refund_on = $d['advance_refund_on'] ?? $now->toDateString();
                $remark = trim('Refund Rs '.number_format($amt, 2).' received'.($remark ? " - {$remark}" : ''));
                $to = $old;
                break;
            case 'manager_return':   // BTC-MGR-RET-01
                if ($remark === '') {
                    throw new RuntimeException('Write what the requester has to correct.');
                }
                $c->manager_action_at = $now;
                $c->manager_remark = mb_substr($remark, 0, 500);
                if ($c->route === 'admin_booking') {
                    $c->booking_status = null;
                }
                break;
            case 'manager_reject':
                if ($remark === '') {
                    throw new RuntimeException('Give the reason for rejecting.');
                }
                $c->manager_action_at = $now;
                $c->manager_remark = $remark;
                break;
            case 'adv_fin_approve':
            case 'adv_instruct':
            case 'adv_fin_reject':
                if (! Schema::hasColumn('btc_cases', 'adv_stage')) {
                    throw new RuntimeException('Run the BTC database update first.');
                }
                $stage = $c->adv_stage ?: 'pending';
                if ($action === 'adv_fin_approve') {
                    if ($stage !== 'pending') {
                        throw new RuntimeException('The advance is already '.$stage.'.');
                    }
                    $this->withinLimit($user, (float) ($c->advance_approved ?? $c->advance_amount), 'approve this advance');
                    $c->adv_stage = 'approved';
                    $c->adv_fin_by = $user->id;
                    $c->adv_fin_at = $now;
                    $c->adv_fin_remark = $remark ?: null;
                    $remark = 'Advance Rs '.number_format((float) ($c->advance_approved ?? $c->advance_amount), 2).' approved by Finance'.($remark ? ' - '.$remark : '');
                } elseif ($action === 'adv_instruct') {
                    if ($stage !== 'approved') {
                        throw new RuntimeException('Finance must approve the advance before the payment instruction.');
                    }
                    $c->adv_stage = 'instructed';
                    $c->adv_instructed_by = $user->id;
                    $c->adv_instructed_at = $now;
                    $c->adv_instruction_ref = isset($d['adv_instruction_ref']) ? mb_substr(trim((string) $d['adv_instruction_ref']), 0, 60) : null;
                    $remark = 'Payment instruction given'.($c->adv_instruction_ref ? ' (ref '.$c->adv_instruction_ref.')' : '').($remark ? ' - '.$remark : '');
                } else {
                    if ($remark === '') {
                        throw new RuntimeException('Give the reason for rejecting the advance.');
                    }
                    $c->adv_stage = 'rejected';
                    $c->adv_fin_by = $user->id;
                    $c->adv_fin_at = $now;
                    $c->adv_fin_remark = $remark;
                }
                break;
            case 'handover':
                if (! $c->files()->where('kind', 'bill')->exists()) {
                    throw new RuntimeException('Attach the bill / invoice.');
                }
                $c->bill_uploaded_by = $user->id;
                $c->bill_uploaded_at = $now;
                $remark = trim('Bill scanned and handed over to Finance'.($remark ? ' - '.$remark : ''));
                break;
            case 'confirm_receipt':
                if (! $c->isScanEntry()) {
                    throw new RuntimeException('A bill of a BTC request is confirmed with its request (it is read for the Punch Screen).');
                }
                $remark = trim('Receipt confirmed by Finance'.($remark ? ' - '.$remark : ''));
                break;
            case 'discard_scan':
                if ($remark === '') {
                    throw new RuntimeException('Say why the scanned bill is not processed.');
                }
                break;
            case 'advance_paid':
                // BTC-SCAN-01: only an advance approved by Finance and instructed for payment is paid
                if (Schema::hasColumn('btc_cases', 'adv_stage') && config('btc.advance_approval', true) && $c->adv_stage !== 'instructed') {
                    throw new RuntimeException('The advance is '.($c->adv_stage ?: 'pending').' at Finance Advance Approval; it can be paid after approval and payment instruction.');
                }
                // BTC-REQ-06: the amount actually paid, not the amount requested
                $limit = $c->advance_approved !== null ? (float) $c->advance_approved : (float) $c->advance_amount;
                $paid = isset($d['advance_paid_amount']) && $d['advance_paid_amount'] !== '' ? round((float) $d['advance_paid_amount'], 2) : $limit;
                if ($paid <= 0 || $paid > $limit + 0.009) {
                    throw new RuntimeException('Advance paid must be more than 0 and not more than the approved '.number_format($limit, 2).'.');
                }
                $c->advance_paid_amount = $paid;
                $c->advance_payment_ref = isset($d['advance_payment_ref']) ? mb_substr(trim((string) $d['advance_payment_ref']), 0, 60) : $c->advance_payment_ref;
                $c->advance_paid_on = $d['advance_paid_on'] ?? $now->toDateString();
                $c->advance_activity_id = $d['advance_activity_id'] ?? $c->advance_activity_id;
                $c->tds_on_advance = (float) ($d['tds_on_advance'] ?? 0);
                if (in_array($c->booking_status, ['confirmed', 'modified'], true)) {
                    $to = 'booked';   // BTC-REQ-27: booking already confirmed by the admin - the service goes ahead
                }
                break;
            case 'submit_bill':
            case 'finance_upload':
                // BTC-V2: the soft copy is uploaded (by the employee against his request, or by Finance); the invoice is
                // then read automatically (after this step) - only the bill file is needed here
                foreach (['pnr', 'travel_sector', 'travel_date'] as $k) {
                    if (array_key_exists($k, $d) && $d[$k] !== null && $d[$k] !== '') {
                        $c->$k = $d[$k];
                    }
                }
                if (! $c->files()->where('kind', 'bill')->exists()) {
                    throw new RuntimeException('Attach the bill / invoice.');
                }
                $src = (string) ($d['bill_source'] ?? '');
                $c->bill_source = array_key_exists($src, config('btc.bill_sources')) ? $src : ($action === 'submit_bill' ? 'employee' : 'dms');
                $c->bill_uploaded_by = $user->id;
                $c->bill_uploaded_at = $now;
                $c->bill_submitted_at = $c->bill_submitted_at ?: $now;
                $c->bill_submitted_by = $c->bill_submitted_by ?: $user->id;
                $c->submitted_via = $action === 'submit_bill' ? 'employee' : 'finance_upload';
                $c->extract_status = 'pending';
                $c->return_to = null;
                $remark = trim('Bill uploaded ('.config('btc.bill_sources.'.$c->bill_source, $c->bill_source).')'.($remark ? ' - '.$remark : ''));
                break;
            case 'save_extraction':
            case 'confirm_extraction':
                $punch = $this->takePunch($c, $d);   // BTC-SCAN-01: the punch form (fields as on the bill)
                $this->takeExtraction($c, $d);
                if ($punch) {   // the Finance data fields left empty are filled from the punch form
                    BtcExtraction::apply($c, \App\Services\Btc\InvoiceReader::normalise(array_filter($punch, fn ($v) => $v !== '')), $punch, false);
                }
                if ($action === 'confirm_extraction') {
                    if ($missing = BtcExtraction::missing($c)) {
                        throw new RuntimeException('Fill in: '.implode(', ', $missing).'.');
                    }
                    if ($err = BtcExtraction::breakupError($c)) {
                        throw new RuntimeException($err);
                    }
                    $c->extract_status = $c->extract_status === 'read' ? 'read' : 'corrected';
                    // BTC-FLOW-18 (25 Nov 2026, testing points 18 / 19): the Punch Screen makes the Focus entry - employees,
                    // activity, then Focus Export (the JV import rows and their DocNo); Finance verification only ticks it
                    $doc = config('btc.focus_at_punch', true) ? $this->focusAtPunch($c, $d, $user) : null;
                    $remark = trim(($doc ? 'Punched, Focus JV '.$doc.' exported, sent to Finance verification' : 'Data checked, sent to Finance Verifier 1').($remark ? ' - '.$remark : ''));
                } else {
                    $remark = 'Extracted data corrected'.($remark ? ' - '.$remark : '');
                }
                break;
            case 'verify1':
                if ($missing = BtcExtraction::missing($c)) {
                    throw new RuntimeException('Data incomplete ('.implode(', ', $missing).'): return it for correction.');
                }
                $dups = self::duplicates($c);
                if ($dups->isNotEmpty() && empty($d['duplicate_override'])) {
                    throw new RuntimeException('Possible duplicate of '.$dups->pluck('case_no')->implode(', ').'. Tick "not a duplicate" with a remark, or reject.');
                }
                if (($ov = self::claimOverlaps($c)) && empty($d['claim_overlap_override'])) {
                    throw new RuntimeException('The employee has also claimed '.collect($ov)->map(fn ($o) => $o['type'].' '.$o['date'].' Rs '.number_format($o['amount']))->implode(', ').' in his own expense claim for these dates. Tick "not the same expense" with a remark, or reject.');
                }
                if (($dups->isNotEmpty() || $ov) && $remark === '') {
                    throw new RuntimeException('Give a remark for passing the duplicate / own-claim check.');
                }
                // BTC-SCAN-01: Finance level verification - every field checked against the hard copy
                if (Schema::hasColumn('btc_cases', 'verify1_checks') && (! empty($d['checks_form']) || isset($d['checks']))) {
                    // BTC-FORMAT-01 (23 Nov 2026): the filled fields of the bill's own format (p:<field>) are checked too
                    $own = $c->punchFormat();
                    $ownLabels = [];
                    foreach ((array) ($own['values'] ?? []) as $k => $v) {
                        if (trim((string) $v) !== '') {
                            $ownLabels['p:'.$k] = $own['fields'][$k] ?? $k;
                        }
                    }
                    $labels = $ownLabels + (array) config('btc.extraction.fields');
                    $fields = array_keys($labels);
                    $checks = array_intersect_key(is_array($d['checks'] ?? null) ? $d['checks'] : [], array_flip($fields));
                    if (count($checks) < count($fields) || in_array('', $checks, true)) {
                        throw new RuntimeException('Mark every field as matching the hard copy or not.');
                    }
                    if ($bad = array_keys(array_filter($checks, fn ($v) => $v !== 'ok'))) {
                        throw new RuntimeException('Not matching the hard copy: '.collect($bad)->map(fn ($k) => rtrim((string) ($labels[$k] ?? $k), '.'))->implode(', ').' - return it for correction.');
                    }
                    if (empty($d['hard_copy_seen'])) {
                        throw new RuntimeException('Confirm that the hard copy of the bill was checked.');
                    }
                    $c->verify1_checks = json_encode(['fields' => $checks, 'hard_copy' => true, 'at' => $now->toDateTimeString()]);
                }
                // BTC-FLOW-18: the Focus entry was made on the Punch Screen - the verified bill goes on to Finance Approval
                if (! empty($c->focus_jv_doc) && config('btc.focus_at_punch', true)) {
                    $rules = config("btc.categories.{$c->category}", []);
                    if ($c->boarding_pass_required && ! $c->boarding_pass_received_on && config('btc.boarding_pass_before_verify', false)) {
                        throw new RuntimeException('Air travel: the expense is booked only after the boarding pass / proof of travel is received.');
                    }
                    if (empty($rules['scan_ok']) && ! $c->original_received_on) {
                        throw new RuntimeException('This category needs the original bill before verification.');
                    }
                    $to = 'focus_done';
                }
                $c->duplicate_checked = true;
                $c->verify1_by = $user->id;
                $c->verify1_at = $now;
                $c->verify1_remark = $remark ?: null;
                $remark = trim('Extracted data verified'.($remark ? ' - '.$remark : ''));
                break;
            case 'verify1_return':
            case 'verify1_reject':
            case 'fin_reject':
                if ($action === 'verify1_return' && $remark === '' && isset($d['checks']) && is_array($d['checks'])) {   // BTC-SCAN-01: the fields not matching
                    $bad = array_keys(array_filter($d['checks'], fn ($v) => $v === 'diff'));
                    $own = $c->punchFormat();
                    $remark = $bad ? 'Not matching the hard copy: '.collect($bad)->map(fn ($k) => str_starts_with($k, 'p:') ? ($own['fields'][substr($k, 2)] ?? substr($k, 2)) : config("btc.extraction.fields.{$k}", $k))->implode(', ') : '';
                }
                if ($remark === '') {
                    throw new RuntimeException($action === 'verify1_return' ? 'Say what is to be corrected.' : 'Give the reason for rejecting.');
                }
                break;
            case 'focus_entry':
                // the Focus entry (ledger, TDS, advance set-off, dimensions, narration, JV no.) on the verifier's screen
                $this->financeVerify($c, $d + ['duplicate_checked' => 1, 'duplicate_override' => 1, 'claim_overlap_override' => 1], $user);
                $remark = trim('Focus entry prepared'.($c->jv_no ? ' (JV '.$c->jv_no.')' : '').', net payable Rs '.number_format((float) $c->net_payable, 2)
                    .((float) $c->tds_amount > 0 || (float) $c->tds_on_advance > 0 ? ', TDS '.($c->tds_section ?: '').' @ '.(float) $c->tds_rate.'% Rs '.number_format((float) $c->tds_amount, 2).((float) $c->tds_on_advance > 0 ? ' after Rs '.number_format((float) $c->tds_on_advance, 2).' on the advance' : '') : '')
                    .(! empty($c->tds_override_reason) ? ' (rate override: '.$c->tds_override_reason.')' : '').($remark ? ' - '.$remark : ''));
                break;
            case 'pay_instruct':
                if (! Schema::hasColumn('btc_cases', 'pay_instructed_at')) {
                    throw new RuntimeException('Run the BTC database update first.');
                }
                if (! empty($c->pay_instructed_at)) {
                    throw new RuntimeException('The payment instruction is already given.');
                }
                $c->pay_instructed_at = $now;
                $c->pay_instructed_by = $user->id ?? null;
                $c->pay_instruction_ref = isset($d['pay_instruction_ref']) ? (mb_substr(trim((string) $d['pay_instruction_ref']), 0, 60) ?: null) : null;
                $remark = 'Payment instruction given to Treasury'.($c->pay_instruction_ref ? ' (ref '.$c->pay_instruction_ref.')' : '').($remark ? ' - '.$remark : '');
                break;
            case 'fin_approve':
                if ((int) $c->verify1_by === (int) ($user->id ?? 0) && ! $user->can('btc.admin')) {
                    throw new RuntimeException('You verified this case at Verifier 1; another Finance Approver must approve it.');
                }
                $this->withinLimit($user, (float) $c->net_payable, 'approve this payment');
                $c->fin_approved_by = $user->id;
                $c->fin_approved_at = $now;
                $c->fin_approve_remark = $remark ?: 'Approved';
                break;
            case 'fin_return':
                if ($remark === '') {
                    throw new RuntimeException('Give the reason for returning.');
                }
                $to = ($d['return_to'] ?? '') === 'bill_submitted' ? 'bill_submitted' : 'finance_verified';
                $remark = 'Returned to '.($to === 'bill_submitted' ? 'data extraction' : 'Focus entry').' - '.$remark;
                break;
            case 'pay':
                // BTC-PAY-01 (17 Nov 2026): mode, UTR and bank reference; part payments add up to the net payable
                $amt = round((float) ($d['paid_amount'] ?? 0), 2);
                $utr = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) ($d['utr_number'] ?? '')));
                $mode = (string) ($d['payment_mode'] ?? '');
                $already = round((float) $c->paid_amount, 2);
                $due = round((float) $c->net_payable - $already, 2);
                if ($amt <= 0) {
                    throw new RuntimeException('Enter the amount paid.');
                }
                if ($amt > $due + 0.009) {
                    throw new RuntimeException('Paid amount '.number_format($amt, 2).' is more than the amount still due '.number_format($due, 2).' (net payable '.number_format((float) $c->net_payable, 2).($already > 0 ? ', already paid '.number_format($already, 2) : '').').');
                }
                if (! in_array($mode, array_keys(config('btc.payment_modes')), true)) {
                    throw new RuntimeException('Choose the payment mode.');
                }
                if (strlen($utr) < 6) {
                    throw new RuntimeException($mode === 'cheque' ? 'Enter the cheque number.' : 'Enter the UTR of the payment.');
                }
                if ($dupe = DB::table('btc_payments')->where('utr_number', $utr)->whereIn('status', ['success', 'pending'])->where('btc_case_id', '!=', $c->id)->value('btc_case_id')) {
                    throw new RuntimeException('UTR '.$utr.' is already used on '.BtcCase::whereKey($dupe)->value('case_no').'.');
                }
                $paidOn = $d['paid_on'] ?? $now->toDateString();
                $bankRef = trim((string) ($d['payment_bank_ref'] ?? '')) ?: null;
                $payRow = ['btc_case_id' => $c->id, 'amount' => $amt, 'paid_on' => $paidOn, 'mode' => $mode, 'utr_number' => $utr, 'bank_ref' => $bankRef,
                    'status' => 'success', 'created_by' => $user->id ?? null, 'created_at' => $now, 'updated_at' => $now];
                $to = $this->applyPayment($c, $payRow);
                $payRow['authorised_by'] = $user->id ?? null;
                $payRow['authorised_at'] = $now;
                $remark = trim(($to === 'paid' ? 'Paid in full' : 'Part payment').' Rs '.number_format($amt, 2).' '.strtoupper($mode).' UTR '.$utr.($remark ? ' - '.$remark : ''));
                break;
            case 'payment_failed':
                if ($remark === '') {
                    throw new RuntimeException('Give the reason the payment failed / came back.');
                }
                $p = DB::table('btc_payments')->where('btc_case_id', $c->id)->where('status', 'success')
                    ->when(! empty($d['payment_id']), fn ($q) => $q->where('id', (int) $d['payment_id']))->orderByDesc('id')->first();
                if (! $p) {
                    throw new RuntimeException('No payment found to reverse.');
                }
                $c->paid_amount = max(0, round((float) $c->paid_amount - (float) $p->amount, 2));
                $last = DB::table('btc_payments')->where('btc_case_id', $c->id)->where('status', 'success')->where('id', '!=', $p->id)->orderByDesc('id')->first();
                $c->utr_number = $last->utr_number ?? null;
                $c->paid_on = $last->paid_on ?? null;
                $c->payment_mode = $last->mode ?? null;
                $c->payment_bank_ref = $last->bank_ref ?? null;
                $c->payment_status = $c->paid_amount > 0 ? 'partial' : null;
                $remark = 'Payment failed: Rs '.number_format((float) $p->amount, 2).' UTR '.$p->utr_number.' - '.$remark;
                $failRow = [$p->id, ['status' => 'failed', 'failed_reason' => mb_substr((string) $d['remark'], 0, 300), 'failed_by' => $user->id ?? null, 'failed_at' => $now, 'updated_at' => $now]];
                break;
            case 'waive_document':
                $kinds = array_values(array_intersect((array) ($d['waive'] ?? []), ['original', 'boarding_pass']));
                if (! $kinds) {
                    throw new RuntimeException('Choose the document(s) to waive.');
                }
                if (mb_strlen($remark) < 10) {
                    throw new RuntimeException('Give the reason for the waiver (at least 10 characters).');
                }
                $c->doc_waived_kinds = implode(',', array_unique(array_merge(array_filter(explode(',', (string) $c->doc_waived_kinds)), $kinds)));
                $c->doc_waived_by = $user->id ?? null;
                $c->doc_waived_at = $now;
                $c->doc_waiver_reason = mb_substr($remark, 0, 300);
                $remark = 'Waived: '.str_replace(['original', 'boarding_pass'], ['original bill', 'boarding pass'], implode(', ', $kinds)).' - '.$remark;
                $to = $old;
                break;
            case 'hold':
                if (mb_strlen($remark) < 5) {
                    throw new RuntimeException('Give the reason for the hold.');
                }
                $c->on_hold = true;
                $c->hold_reason = mb_substr($remark, 0, 300);
                $c->hold_by = $user->id ?? null;
                $c->hold_at = $now;
                $remark = 'Financial hold: '.$remark;
                $to = $old;
                break;
            case 'release_hold':
                if ($remark === '') {
                    throw new RuntimeException('Give the reason for releasing the hold.');
                }
                $c->on_hold = false;
                $remark = 'Hold released ('.$c->hold_reason.'): '.$remark;
                $to = $old;
                break;
            case 'close':
                // BTC-CLOSE-01 (17 Nov 2026): closed only when every applicable condition is met, not just because it is paid
                if ($open = $c->closureGaps()) {
                    throw new RuntimeException('Cannot close yet: '.implode('; ', $open).'.');
                }
                $c->closed_at = $now;
                break;
            case 'return':
                if ($remark === '') {
                    throw new RuntimeException('Give the reason for returning.');
                }
                $c->return_to = 'bill_submitted';
                break;
            case 'receive_document':
                $kind = (string) ($d['document'] ?? '');
                if ($kind === 'original') {
                    $c->original_received_on = $d['received_on'] ?? $now->toDateString();
                } elseif ($kind === 'boarding_pass') {
                    $c->boarding_pass_received_on = $d['received_on'] ?? $now->toDateString();
                } else {
                    throw new RuntimeException('Choose the document received.');
                }
                $to = $old;
                break;
            case 'cancel':
                if ($remark === '') {
                    throw new RuntimeException('Give the reason for cancelling.');
                }
                break;
        }

        DB::transaction(function () use ($c, $to, $old, $action, $remark, $user, $payRow, $failRow) {
            $c->status = $to ?? $old;
            $c->save();
            if ($payRow) {
                DB::table('btc_payments')->insert($payRow);
            }
            if ($failRow) {
                DB::table('btc_payments')->where('id', $failRow[0])->update($failRow[1]);
            }
            BtcCaseLog::create([
                'btc_case_id' => $c->id, 'action' => $action, 'from_status' => $old, 'to_status' => $c->status,
                'remark' => $remark ?: null, 'user_id' => $user->id ?? null, 'user_name' => $user->name ?? null,
            ]);
        });

        // BTC-NOTIFY-01: mail whoever acts next (off unless switched on in BTC Settings)
        try {
            BtcNotifier::handoff($c->fresh(), $old, $action);
        } catch (\Throwable $e) {
            report($e);
        }

        // BTC-V2 Step 2: an uploaded bill is read at once; complete data with no duplicate goes on to Verifier 1
        if (in_array($action, ['submit_bill', 'finance_upload'], true)) {
            return $this->autoExtract($c->fresh(), $user);
        }

        return $c->fresh();
    }

    /** BTC-V2: read the uploaded invoice into the case; move it to Finance Verifier 1 when nothing is missing. */
    public function autoExtract(BtcCase $c, $user): BtcCase
    {
        $r = BtcExtraction::run($c);
        $c->refresh();
        $complete = $r['ok'] && ! BtcExtraction::missing($c) && ! BtcExtraction::breakupError($c);
        $dups = self::duplicates($c);
        $note = $r['ok'] ? ($complete ? 'Invoice read: all required fields found' : 'Invoice read partly: '.implode(', ', BtcExtraction::missing($c) ?: [BtcExtraction::breakupError($c)])) : 'Invoice not read: '.$r['error'];
        if ($dups->isNotEmpty()) {
            $note .= '. Possible duplicate of '.$dups->pluck('case_no')->implode(', ');
        }
        $next = $complete && $dups->isEmpty() && config('btc.extraction.auto_forward', false) ? 'extracted' : 'bill_submitted';   // BTC-SCAN-01: punched by a person
        DB::transaction(function () use ($c, $next, $note, $user) {
            $from = $c->status;
            $c->status = $next;
            $c->save();
            BtcCaseLog::create(['btc_case_id' => $c->id, 'action' => 'extraction', 'from_status' => $from, 'to_status' => $next,
                'remark' => mb_substr($note.($next === 'extracted' ? ' - sent to Finance Verifier 1' : ' - to be checked on the Punch Screen'), 0, 1000),
                'user_id' => null, 'user_name' => 'System']);
        });

        return $c->fresh();
    }

    /** BTC-VENDOR-CORE-01: put a vendor found by CoreVendors::find() on the case. */
    private function putVendor(BtcCase $c, array $v): void
    {
        $c->vendor_id = $v['vendor_id'];
        $c->vendor_name = $v['name'];
        $c->vendor_gstin = $v['gstin'];
        if (Schema::hasColumn('btc_cases', 'vendor_code')) {
            $c->vendor_code = $v['vendor_code'];
        }
    }

    /** BTC-SCAN-01: the punch form of the bill type (fields as printed on the bill), kept on the case. */
    private function takePunch(BtcCase $c, array $d): array
    {
        if (($c->focus_status ?? null) === 'posted' && isset($d['punch'])) {   // point 96 section 24
            throw new RuntimeException('This bill is already posted in Focus ('.$c->focus_jv_doc.'); its punch cannot change. Reverse it in Focus first.');
        }
        if (! isset($d['punch']) || ! is_array($d['punch']) || ! Schema::hasColumn('btc_cases', 'punch_json')) {
            return [];
        }

        return PunchForm::take($c, $d['punch']);   // BTC-PUNCH-02: header fields, tables and their totals
    }

    /** BTC-V2: the extraction fields as corrected by the Finance user (only the Finance data format fields). */
    private function takeExtraction(BtcCase $c, array $d): void
    {
        foreach (array_keys(config('btc.extraction.fields')) as $k) {
            if (! array_key_exists($k, $d)) {
                continue;
            }
            $v = is_string($d[$k]) ? trim($d[$k]) : $d[$k];
            if (in_array($k, ['taxable_amount', 'cgst_amount', 'sgst_amount', 'igst_amount', 'other_charges', 'bill_amount'], true)) {
                $v = $v === '' || $v === null ? null : round((float) $v, 2);
            } elseif ($k === 'vendor_gstin') {
                $v = $v ? strtoupper(preg_replace('/[^0-9A-Za-z]/', '', $v)) : null;
                if ($v && ! preg_match('/^\d{2}[A-Z]{5}\d{4}[A-Z][0-9A-Z]Z[0-9A-Z]$/', $v)) {
                    throw new RuntimeException('The vendor GSTIN is not in the right format.');
                }
            } elseif ($k === 'bill_date') {
                if ($v && (! strtotime($v) || $v > now()->toDateString())) {
                    throw new RuntimeException('The invoice date cannot be in the future.');
                }
            } else {
                $v = $v === '' ? null : mb_substr((string) $v, 0, $k === 'bill_particulars' ? 500 : 200);
            }
            $c->{$k} = $v;
        }
        $c->gst_amount = round((float) $c->cgst_amount + (float) $c->sgst_amount + (float) $c->igst_amount, 2);
    }

    /** BTC-REQ-01: the approver's approval limit (BTC > Roles & Access); no limit set = any amount. */
    private function withinLimit($user, float $amount, string $what): void
    {
        $limit = BtcAccess::approvalLimit($user);
        if ($limit !== null && $amount > $limit + 0.009) {
            throw new RuntimeException("Rs ".number_format($amount, 2)." is above your approval limit of Rs ".number_format($limit, 2).", so you cannot {$what}. It needs an approver with a higher limit.");
        }
    }

    private function requireBill(BtcCase $c): void
    {
        if (! $c->bill_no || ! $c->bill_date || (float) $c->bill_amount <= 0) {
            throw new RuntimeException('Enter the bill number, bill date and bill amount.');
        }
        if ($c->bill_date->isFuture()) {
            throw new RuntimeException('The bill date cannot be in the future.');
        }
        if (! $c->files()->where('kind', 'bill')->exists()) {
            throw new RuntimeException('Attach the final bill.');
        }
    }

    /** Duplicate bill risk: same vendor + bill no, or same vendor + amount + date, in another live case. */
    /**
     * BTC-DUP-02 (17 Nov 2026): the same stay / ticket / vehicle / meeting claimed by the employee in his own Xeasy
     * expense claim for the same dates - paid twice if both go through.
     */
    public static function claimOverlaps(BtcCase $c): array
    {
        $types = ['hotel' => [1], 'air' => [2, 18], 'train' => [14], 'bus' => [15], 'meals' => [17], 'vehicle' => [4], 'meeting' => [13, 24, 25, 32, 33, 42, 45, 46]][$c->category] ?? [];
        $from = $c->service_from ?: $c->travel_date ?: $c->bill_date;
        $to = $c->service_to ?: $from;
        if (! $types || ! $from || ! $c->employee_id) {
            return [];
        }
        try {
            $db = DB::connection('expense');
            $a = $from->copy()->subDay()->toDateString();
            $b = $to->copy()->addDay()->toDateString();
            $years = $db->table('financialyear')->where('FromDate', '<=', $b)->where('Todate', '>=', $a)->pluck('YearId');
            $out = [];
            foreach ($years as $y) {
                if (! \Illuminate\Support\Facades\Schema::connection('expense')->hasTable("y{$y}_expenseclaims")) {
                    continue;
                }
                foreach ($db->table("y{$y}_expenseclaims as e")->leftJoin('claimtype as t', 't.ClaimId', '=', 'e.ClaimId')
                    ->where('e.CrBy', $c->employee_id)->whereIn('e.ClaimId', $types)->whereBetween('e.BillDate', [$a, $b])
                    ->whereNotIn('e.ClaimStatus', ['Deactivate', 'Draft', 'Deny'])->limit(20)
                    ->get(['e.ExpId', 't.ClaimName', 'e.BillDate', 'e.FilledTAmt', 'e.ClaimStatus', 'e.ClaimMonth']) as $r) {
                    $out[] = ['exp_id' => $r->ExpId, 'type' => $r->ClaimName, 'date' => substr((string) $r->BillDate, 0, 10),
                        'amount' => (float) $r->FilledTAmt, 'status' => $r->ClaimStatus, 'month' => $r->ClaimMonth];
                }
            }

            return $out;
        } catch (\Throwable $e) {
            report($e);

            return [];
        }
    }

    /** BTC-ADV-02 (17 Nov 2026): the requester's advances paid long ago with no bill yet (block a new advance). */
    public static function overdueAdvances(int $employeeId, int $exceptId = 0): \Illuminate\Support\Collection
    {
        $days = (int) config('btc.advance_settle_days', 30);

        return BtcCase::where('employee_id', $employeeId)->where('id', '!=', $exceptId)->whereNotIn('status', ['cancelled', 'rejected', 'closed', 'draft'])
            ->whereNotNull('advance_paid_on')->whereDate('advance_paid_on', '<', now()->subDays($days)->toDateString())->whereNull('bill_submitted_at')
            ->get()->filter(fn ($x) => $x->advanceFigures()['balance'] > 0.5)->values();
    }

    public static function duplicates(BtcCase $c)
    {
        // BTC-96-12 (12 Dec 2026, testing point 96 section 12): a blank value never matches - a blank invoice no. is not
        // compared, and with no vendor (id, name or GSTIN) there is no vendor-based match at all (before, an empty vendor
        // matched every other case with an empty vendor, "where vendor_id is null"); the case itself is left out
        $vendorId = (int) ($c->vendor_id ?? 0);
        $vendorName = trim((string) $c->vendor_name);
        $gstin = strtoupper(trim((string) $c->vendor_gstin));
        $billNo = trim((string) $c->bill_no);
        if (! $vendorId && $vendorName === '' && $gstin === '') {
            return collect();
        }
        $sameVendor = function ($v) use ($vendorId, $vendorName, $gstin) {
            if ($vendorId) {
                $v->orWhere('vendor_id', $vendorId);
            }
            if ($vendorName !== '') {
                $v->orWhere('vendor_name', $vendorName);
            }
            if ($gstin !== '') {
                $v->orWhere('vendor_gstin', $gstin);
            }
        };
        $byNo = $billNo !== '' && ! in_array(strtolower($billNo), ['0', 'na', 'n/a', '-', 'nil'], true);
        $byAmt = (float) $c->bill_amount > 0 && $c->bill_date;
        if (! $byNo && ! $byAmt) {
            return collect();
        }

        return BtcCase::where('id', '!=', (int) $c->id)->whereNotIn('status', ['cancelled', 'rejected'])
            ->where(function ($q) use ($c, $byNo, $byAmt, $billNo, $sameVendor) {
                if ($byNo) {
                    $q->orWhere(fn ($w) => $w->where('bill_no', $billNo)->where($sameVendor));
                }
                if ($byAmt) {
                    $q->orWhere(fn ($w) => $w->where('bill_amount', $c->bill_amount)->whereDate('bill_date', $c->bill_date)->where($sameVendor));
                }
            })
            ->get(['id', 'case_no', 'bill_no', 'bill_date', 'bill_amount', 'status', 'vendor_name']);
    }

    /**
     * BTC-FLOW-18 / BTC-FOCUS-05 (25 Nov 2026, testing points 18 and 19): Focus Export from the Punch Screen. The punch
     * user has chosen the employees (Employee Master) and the activity; the duplicate rule is vendor + invoice no. +
     * invoice date; every lookup (employee master, vendor code, ledger) must be found, else nothing is exported and
     * the reason is shown for Finance. Returns the JV DocNo given to the bill.
     */
    private function focusAtPunch(BtcCase $c, array $d, $user): string
    {
        if (! BtcFocusExport::ready()) {
            throw new RuntimeException('Run the BTC database update first (Focus export).');
        }
        $codes = $d['pax'] ?? ($d['pax_codes'] ?? '');
        $codes = is_array($codes) ? implode(',', $codes) : (string) $codes;
        if (trim($codes) === '') {
            $codes = implode(',', array_filter(array_merge([(string) $c->emp_code], PunchForm::tableEmployees($c))));
        }
        if (trim($codes) === '') {
            throw new RuntimeException('Choose the employee(s) of this bill from the Employee Master.');
        }
        // the bill may be for other employees only (a scanned bill has no requester): the first chosen is the employee
        if (! $c->emp_code) {
            $first = (new BtcFocusExport)->employee((string) preg_replace('/^E0*/i', '', trim(preg_split('/[\s,;]+/', trim($codes))[0])));
            if ($first) {
                $c->employee_id = $first['employee_id'];
                $c->emp_code = $first['code'];
                $c->emp_name = $first['name'];
            }
        }
        $dup = BtcCase::where('id', '!=', $c->id)->where('company_id', $c->company_id)->whereNotIn('status', ['cancelled', 'rejected'])
            ->where('bill_no', $c->bill_no)->whereDate('bill_date', $c->bill_date)
            ->where(fn ($q) => $q->where('vendor_name', $c->vendor_name)->when($c->vendor_code, fn ($w) => $w->orWhere('vendor_code', $c->vendor_code)))
            ->value('case_no');
        if ($dup) {
            throw new RuntimeException('Duplicate: '.$c->vendor_name.' invoice '.$c->bill_no.' of '.optional($c->bill_date)->format('d-m-Y').' is already on '.$dup.'.');
        }
        $nature = (string) ($d['tds_nature'] ?? config('btc.tds_nature_by_category.'.$c->category, 'none'));
        $this->financeVerify($c, ['pax_codes' => $codes, 'tds_nature' => $nature, 'duplicate_checked' => 1, 'duplicate_override' => 1,
            'claim_overlap_override' => 1, '__at_punch' => 1] + array_intersect_key($d, array_flip(['focus_expense_type', 'focus_activity_type', 'focus_activity_head',
            'tds_rate', 'advance_adjusted', 'tds_threshold_override', 'remark'])), $user);
        $fx = new BtcFocusExport;
        // BTC-JV-34 (27 Nov 2026, testing point 34): the employee JV (expense booking) is made here too, with the vendor
        // JV - it no longer waits for Treasury; a guest-only bill has none
        $chk = array_merge($fx->vendorJv(collect([$c]), false)['check'], $fx->employeeJv(collect([$c]), false)['check']);
        $bad = collect($chk)->whereNotIn('result', ['Pass', 'Held'])->pluck('problems')->filter()->unique()->implode('; ');   // point 97: a held Employee JV does not stop the vendor JV
        if ($bad !== '') {
            throw new RuntimeException('Not exported - for Finance to set up: '.$bad.'.');
        }
        $fx->vendorJv(collect([$c]), true);   // gives the DocNo (kept on the case)
        $fx->employeeJv(collect([$c]), true);   // the EJV DocNo, when the bill has an employee's share

        return (string) $c->focus_jv_doc;
    }

    /**
     * BTC-FOCUS-02: the employees of the bill as typed on the Focus entry (codes, comma / space separated). The employee
     * of the request stays; the others are kept as co-travellers. Unknown codes are refused.
     */
    public static function applyPax(BtcCase $c, array $d): void
    {
        if (! array_key_exists('pax_codes', $d) || ! \Illuminate\Support\Facades\Schema::hasColumn('btc_cases', 'travellers')) {
            return;
        }
        $codes = array_values(array_unique(array_filter(preg_split('/[\s,;]+/', strtoupper((string) $d['pax_codes'])), fn ($x) => $x !== '')));
        $codes = array_map(fn ($x) => preg_replace('/^E0*/', '', $x) ?: $x, $codes);
        if (! $codes) {
            throw new RuntimeException('Give at least one employee code for the Focus entry.');
        }
        $fx = new BtcFocusExport;
        $others = [];
        foreach ($codes as $code) {
            $m = $fx->employee((string) $code);
            if (! $m) {
                throw new RuntimeException("Employee code {$code} is not in the employee master.");
            }
            if ((string) $code !== (string) $c->emp_code) {
                $others[] = ['id' => $m['employee_id'], 'code' => $m['code'], 'name' => $m['name']];
            }
        }
        if ($c->emp_code && ! in_array((string) $c->emp_code, $codes, true)) {
            throw new RuntimeException('The employee of the request ('.$c->emp_code.') must stay on the bill; add the others after him.');
        }
        $c->travellers = $others ? json_encode($others) : null;
    }

    /** BTC-FIN-02: the accounting the Finance form would produce, without saving (Dr/Cr preview). */
    public function preview(BtcCase $c, array $d, $user): array
    {
        $copy = $c->replicate();
        $copy->id = $c->id;
        $copy->exists = false;
        $this->financeVerify($copy, $d + ['duplicate_checked' => 1, 'duplicate_override' => 1, 'claim_overlap_override' => 1, 'tds_threshold_override' => 1, '__preview' => 1], $user);

        return ['lines' => BtcLedger::journal($copy), 'tds' => (float) $copy->tds_amount, 'net' => (float) $copy->net_payable, 'section' => $copy->tds_section];
    }

    private function financeVerify(BtcCase $c, array $d, $user): void
    {
        $preview = ! empty($d['__preview']) || ! empty($d['__at_punch']);   // BTC-FLOW-18: checked at verification instead
        $rules = config("btc.categories.{$c->category}", []);
        if (! $preview && $c->boarding_pass_required && ! $c->boarding_pass_received_on && config('btc.boarding_pass_before_verify', true)) {   // BTC-FLOW-01: switchable
            throw new RuntimeException('Air travel: the expense is booked only after the boarding pass / proof of travel is received.');
        }
        if (! $preview && empty($rules['scan_ok']) && ! $c->original_received_on) {
            throw new RuntimeException('This category needs the original bill before verification.');
        }
        // BTC-FIN-02: a case assigned to a named maker is verified by that maker (or the BTC admin / Finance head)
        if (! $preview && $c->assigned_maker_id && (int) $c->assigned_maker_id !== (int) ($user->id ?? 0) && ! $user->can('btc.admin') && ! $user->can('btc.checker')) {
            throw new RuntimeException('This case is assigned to another Finance maker.');
        }
        if (empty($d['duplicate_checked'])) {
            throw new RuntimeException('Confirm the duplicate-bill check in Focus.');
        }
        $dups = self::duplicates($c);
        if ($dups->isNotEmpty() && empty($d['duplicate_override'])) {
            throw new RuntimeException('Possible duplicate of '.$dups->pluck('case_no')->implode(', ').'. Tick "not a duplicate" with a remark to go on.');
        }
        if (($ov = self::claimOverlaps($c)) && empty($d['claim_overlap_override'])) {
            throw new RuntimeException('The employee has also claimed '.collect($ov)->map(fn ($o) => $o['type'].' '.$o['date'].' Rs '.number_format($o['amount']))->implode(', ').' in his own expense claim for these dates. Tick "not the same expense" with a remark to go on.');
        }
        $taxable = (float) ($d['taxable_amount'] ?? $c->taxable_amount ?? $c->bill_amount);
        $section = (string) ($d['tds_section'] ?? 'none');
        // BTC-TDS-02: a 'no TDS' choice while the vendor's yearly total crosses the category's TDS threshold
        $natureIn = (string) ($d['tds_nature'] ?? '');
        $catNature = config('btc.tds_nature_by_category.'.$c->category);
        $catRule = $catNature ? config("btc.tds_natures.{$catNature}") : null;
        if ($natureIn === 'none' && $catRule && ($catRule['section'] ?? 'none') !== 'none' && empty($d['tds_threshold_override'])) {
            $yt = BtcLedger::vendorYearTotal($c);
            if ($yt['total'] + $taxable > (float) ($catRule['threshold'][1] ?? PHP_FLOAT_MAX) || $taxable > (float) ($catRule['threshold'][0] ?? PHP_FLOAT_MAX)) {
                throw new RuntimeException('No TDS chosen, but this vendor has Rs '.number_format($yt['total'] + $taxable).' in FY '.$yt['fy'].' with this bill (single-bill limit Rs '.number_format($catRule['threshold'][0]).', yearly Rs '.number_format($catRule['threshold'][1]).' for '.$catRule['section'].'). Deduct TDS, or tick "TDS not applicable" with a remark.');
            }
        }
        $rate = $section === 'none' ? 0.0 : (float) ($d['tds_rate'] ?? 0);
        // BTC-TDS-01: the nature of the payment decides the section and the rate (Finance may still type a rate)
        $nature = (string) ($d['tds_nature'] ?? '');
        if ($nature !== '' && config("btc.tds_natures.{$nature}")) {
            [$section, $natRate] = BtcLedger::tdsFor($nature, $c->vendor_gstin, $taxable);
            $rate = $section === 'none' ? 0.0 : ((isset($d['tds_rate']) && $d['tds_rate'] !== '' && (float) $d['tds_rate'] > 0) ? (float) $d['tds_rate'] : $natRate);
            if (\Illuminate\Support\Facades\Schema::hasColumn($c->getTable(), 'tds_nature')) {
                $c->tds_nature = $nature;
            }
            // point 96 section 27 (15 Dec 2026): a rate other than the nature's needs the reason, kept on the bill and in its history
            if (\Illuminate\Support\Facades\Schema::hasColumn($c->getTable(), 'tds_override_reason')) {
                $why = mb_substr(trim((string) ($d['tds_override_reason'] ?? '')), 0, 500);
                if ($section !== 'none' && abs($rate - (float) $natRate) > 0.001) {
                    if ($why === '' && empty($d['__preview'])) {
                        throw new RuntimeException('The TDS rate '.$rate.'% is not the '.$section.' rate of the nature of payment ('.$natRate.'%). Give the reason, or use '.$natRate.'%.');
                    }
                    $c->tds_override_reason = $why ?: null;
                } else {
                    $c->tds_override_reason = null;
                }
            }
        }
        $tds = max(0, round($taxable * $rate / 100, 0) - (float) $c->tds_on_advance);
        // BTC-REQ-06: set off what was actually paid (with its TDS) less any refund, not the amount requested
        $f = $c->advanceFigures();
        $avail = max(0, $f['outstanding'] - $f['refund']);
        $adv = min((float) ($d['advance_adjusted'] ?? $avail), $avail);
        $net = round((float) $c->bill_amount - $tds - $adv, 2);
        if ($net < 0) {
            throw new RuntimeException('The advance is more than the bill: net payable would be '.number_format($net, 2).'. Recover the difference from the employee / vendor instead.');
        }
        $c->taxable_amount = $taxable;
        $c->expense_ledger = $d['expense_ledger'] ?? config("btc.focus.expense_ledgers.{$c->category}");
        $c->cost_centre = $d['cost_centre'] ?? $c->department_name;
        $c->tds_section = $section;
        $c->tds_rate = $rate;
        $c->tds_amount = $tds;
        $c->advance_adjusted = $adv;
        $c->net_payable = $net;
        // BTC-FIN-02 (17 Nov 2026): accounting dimensions, narration, JV numbers
        // BTC-FOCUS-01 (20 Nov 2026, tracker tab item 7): Type of Expense / Type of Activity / Activity Head for the JV
        foreach (['dim_function', 'dim_vertical', 'dim_region', 'dim_activity', 'dim_crop', 'narration', 'jv_no', 'tds_jv_no', 'focus_expense_type', 'focus_activity_type', 'focus_activity_head'] as $k) {
            if (array_key_exists($k, $d) && \Illuminate\Support\Facades\Schema::hasColumn($c->getTable(), $k)) {
                $c->{$k} = trim((string) $d[$k]) ?: null;
                if (str_starts_with($k, 'focus_') && $c->{$k} !== null) {
                    $c->{$k} = mb_substr($c->{$k}, 0, 60);
                }
            }
        }
        if (! empty($c->focus_expense_type) && ! in_array($c->focus_expense_type, FocusLedgers::expenseTypes(), true)) {
            throw new RuntimeException('Choose the Type of expense from the list.');
        }
        // BTC-FOCUS-02 (24 Nov 2026, testing point 8): the Focus entry form has only the inputs of the tracker - employees,
        // Type of expense, Type of activity, Activity head; the ledger / sub ledger come from the Focus ledgers
        // point 96 section 24: a bill posted in Focus is not changed silently - its employees and ledger stay as posted
        $posted = ($c->focus_status ?? null) === 'posted';
        $wasPax = $posted ? array_keys(BtcFocusExport::pax($c)) : [];
        $wasLedger = $posted ? [(string) $c->expense_ledger, (string) $c->cost_centre] : [];
        self::applyPax($c, $d);
        $first = array_key_first(BtcFocusExport::pax($c));
        $ent = $first ? ((new BtcFocusExport)->employee((string) $first)['entity'] ?? 'VNR') : 'VNR';
        // point 96 section 20: Finance's ledger choice on the Punch Screen first, the Focus ledgers' suggestion otherwise
        [$lc, $sc] = BtcFocusExport::chosenLedger($c, ['line' => '', 'kind' => '', 'code' => '', 'type' => BtcFocusExport::expenseType($c)], $ent);
        if ($lc) {
            $c->expense_ledger = mb_substr((string) $lc, 0, 100);
            $c->cost_centre = mb_substr((string) ($sc ?: 'N/A'), 0, 100);
        }
        if ($posted && (array_keys(BtcFocusExport::pax($c)) !== $wasPax || ($wasLedger[0] !== '' && [(string) $c->expense_ledger, (string) $c->cost_centre] !== $wasLedger))) {
            throw new RuntimeException('This bill is already posted in Focus ('.$c->focus_jv_doc.'): its employees and expense ledger cannot change here. Reverse it in Focus and mark it reversed on Focus export history first.');
        }
        $c->duplicate_checked = true;
        $c->finance_by = $user->id;
        $c->finance_at = now();
        $c->finance_remark = $d['remark'] ?? null;
    }
}
