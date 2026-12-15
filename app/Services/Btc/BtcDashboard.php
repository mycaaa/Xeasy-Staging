<?php

namespace App\Services\Btc;

use App\Models\BtcCase;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * BTC-DASH-58 (1 Dec 2026, testing point 58): the BTC Dashboard's figures, filters and drill-down sets in one place, so
 * the dashboard, its drill-down to the Request Register and its Excel always agree.
 *
 * Amounts: one value per request (no double counting) - "BTC value" is the best value known for the request
 * (invoice, else booking, else estimate); invoice, paid, net payable and advance figures are each their own measure.
 * Cancelled and rejected requests are counted apart and left out of every amount.
 */
class BtcDashboard
{
    public const CLOSED = ['paid', 'closed'];

    public const DEAD = ['cancelled', 'rejected'];

    /** stage => [label, unit, route (working screen), route params, pending-with role] - open stages in workflow order */
    public const STAGES = [
        'pending_manager' => ['Manager approval', 'requests', 'btc.index', ['tab' => 'approvals'], 'Reporting manager'],
        'class_approval' => ['Higher class - manager approval', 'requests', 'btc.index', ['tab' => 'approvals'], 'Reporting manager'],
        'returned' => ['Returned for correction', 'requests', 'btc.register', ['set' => 'returned'], 'Requester'],
        'booking_requested' => ['Admin booking', 'requests', 'btc.booking', [], 'BTC Admin'],
        'booking_review' => ['Booking Level 2 review', 'requests', 'btc.booking', ['show' => 'l2_review'], 'BTC Admin Level 2'],   // point 106
        'advance_requested' => ['Advance approval / payment', 'advance requests', 'btc.advance-approval', [], 'Finance (advance)'],
        'advance_paid' => ['Bill submission (advance paid)', 'requests', 'btc.register', ['status' => 'advance_paid'], 'Requester'],
        'booked' => ['Service / bill submission (booked)', 'requests', 'btc.register', ['status' => 'booked'], 'Admin / requester'],
        'bill_with_dms' => ['Physical bill with DMS', 'bills', 'btc.register', ['status' => 'bill_with_dms'], 'DMS'],
        'bill_with_finance' => ['Scanning', 'bills', 'btc.scanner', ['tab' => 'waiting'], 'Finance (scan)'],
        'pending_receipt' => ['Receipt confirmation', 'bills', 'btc.receipt', [], 'Finance (receipt)'],   // BTC-96-01
        'scanned' => ['Punch Screen (type to choose)', 'bills', 'btc.punch', ['tab' => 'toclassify'], 'Finance (punch)'],
        'bill_submitted' => ['Punching', 'bills', 'btc.punch', [], 'Finance (punch)'],
        'extracted' => ['Finance verification', 'bills', 'btc.verifier', [], 'Finance verifier'],
        'finance_verified' => ['Focus entry', 'bills', 'btc.verifier', [], 'Finance verifier'],
        'focus_done' => ['Payment approval', 'bills', 'btc.approval', [], 'Finance approver'],
        'fin_approved' => ['Payment instruction / Treasury', 'payments', 'btc.treasury', [], 'Treasury'],
        'paid' => ['Final closure', 'payments', 'btc.register', ['status' => 'paid'], 'Finance (closure)'],
    ];

    public const BUCKETS = ['0-7 days' => 7, '8-15 days' => 15, '16-30 days' => 30, '31-60 days' => 60, 'Over 60 days' => PHP_INT_MAX];

    public const BASES = ['raised' => 'Request date', 'service' => 'Service / travel date', 'bill' => 'Invoice date', 'payment' => 'Payment date'];

    /** The cases the user may see, before the screen's filters. */
    public static function scoped($user): array
    {
        $scope = BtcDashboardScope::for($user);
        $all = BtcDashboardScope::apply(BtcCase::query()->where('company_id', (int) session('company_id', 1)), $scope)
            // drafts are left out, except a request the manager returned for correction (BTC-MGR-RET-01)
            ->where(fn ($w) => $w->where('status', '!=', 'draft')->orWhere(fn ($x) => $x->whereNotNull('manager_action_at')->whereNotNull('manager_remark')))->get();

        return [$scope, $all];
    }

    /** BTC-MGR-RET-01: the stage a case is at - a request returned by the manager counts as "returned for correction". */
    public static function stageKey(BtcCase $c): string
    {
        return $c->isReturnedForCorrection() ? 'returned' : (string) $c->status;
    }

    public static function basisDate(BtcCase $c, string $basis): ?string
    {
        $d = match ($basis) {
            'service' => $c->travel_date ?: $c->service_from,
            'bill' => $c->bill_date,
            'payment' => $c->paid_on ?? null,
            default => $c->created_at,
        };

        return $d ? Carbon::parse($d)->toDateString() : null;
    }

    /** Financial years present (2026 => "2026-27"), newest first. */
    public static function years(Collection $all): array
    {
        $y = $all->map(fn ($c) => $c->created_at ? ($c->created_at->month >= 4 ? $c->created_at->year : $c->created_at->year - 1) : null)->filter()->unique()->sortDesc();

        return $y->mapWithKeys(fn ($v) => [$v => $v.'-'.substr((string) ($v + 1), -2)])->all();
    }

    /** When each case reached its present status (from the case history). */
    public static function stageSince(Collection $cases): array
    {
        $ids = $cases->pluck('id')->all();
        if (! $ids || ! Schema::hasTable('btc_case_logs')) {
            return [];
        }
        $rows = DB::table('btc_case_logs')->whereIn('btc_case_id', $ids)->whereNotNull('to_status')
            ->groupBy('btc_case_id', 'to_status')->selectRaw('btc_case_id, to_status, MAX(created_at) as at')->get();
        $by = [];
        foreach ($rows as $r) {
            $by[$r->btc_case_id][$r->to_status] = $r->at;
        }
        $out = [];
        foreach ($cases as $c) {
            $out[$c->id] = Carbon::parse($by[$c->id][$c->status] ?? ($c->updated_at ?: $c->created_at));
        }

        return $out;
    }

    public static function bucket(int $days): string
    {
        foreach (self::BUCKETS as $b => $max) {
            if ($days <= $max) {
                return $b;
            }
        }

        return 'Over 60 days';
    }

    public static function value(BtcCase $c): float
    {
        return (float) ($c->bill_amount ?: $c->booking_amount ?: $c->quotation_amount ?: $c->estimated_amount);
    }

    public static function advanceStatus(BtcCase $c): string
    {
        $a = $c->advanceFigures();
        if ($a['requested'] <= 0) {
            return 'none';
        }
        if ($a['paid'] <= 0) {
            return 'requested';
        }

        return $a['balance'] > 0.5 ? 'outstanding' : 'settled';
    }

    /** Apply the screen's filters. Returns [cases, notes] - notes say what a date filter left out for want of a date. */
    public static function filter(Collection $all, Request $r, array $since): array
    {
        $in = fn ($k) => array_values(array_filter(array_map('strval', (array) $r->input($k, [])), fn ($v) => $v !== ''));
        $basis = array_key_exists((string) $r->input('basis'), self::BASES) ? (string) $r->input('basis') : 'raised';
        $from = $r->input('from');
        $to = $r->input('to');
        if ($r->filled('fy')) {
            $fy = (int) $r->input('fy');
            $from = $from ?: $fy.'-04-01';
            $to = $to ?: ($fy + 1).'-03-31';
        }
        $depts = $in('dept');
        $vendors = $in('vendor');
        $cats = $in('cat');
        $stages = $in('stage');
        $locs = $in('loc');
        $emp = mb_strtolower(trim((string) $r->input('emp', '')));
        $noDate = 0;
        $out = $all->filter(function (BtcCase $c) use ($r, $basis, $from, $to, $depts, $vendors, $cats, $stages, $locs, $emp, $since, &$noDate) {
            if ($from || $to) {
                $d = self::basisDate($c, $basis);
                if (! $d) {
                    $noDate++;

                    return false;
                }
                if (($from && $d < $from) || ($to && $d > $to)) {
                    return false;
                }
            }
            if ($depts && ! in_array((string) $c->department_name, $depts, true)) {
                return false;
            }
            if ($vendors && ! in_array((string) ($c->vendor_name ?: 'Vendor not assigned'), $vendors, true)) {
                return false;
            }
            if ($cats && ! in_array((string) $c->category, $cats, true)) {
                return false;
            }
            if ($stages && ! in_array(self::stageKey($c), $stages, true)) {
                return false;
            }
            if ($locs && ! in_array($c->destination(), $locs, true)) {
                return false;
            }
            if ($emp !== '' && ! str_contains(mb_strtolower($c->emp_code.' '.$c->emp_name), $emp)) {
                return false;
            }
            if ($r->filled('rtype') && (string) $c->route !== (string) $r->input('rtype')) {
                return false;
            }
            if ($r->filled('source') && (string) $c->bill_source !== (string) $r->input('source')) {
                return false;
            }
            if ($r->filled('with') && $c->pendingWith() !== (string) $r->input('with')) {
                return false;
            }
            if ($r->filled('pay') && $c->paymentState() !== (string) $r->input('pay')) {
                return false;
            }
            if ($r->filled('adv') && self::advanceStatus($c) !== (string) $r->input('adv')) {
                return false;
            }
            if ($r->filled('age')) {
                if (in_array($c->status, array_merge(self::CLOSED, self::DEAD), true)) {
                    return false;
                }
                $days = isset($since[$c->id]) ? (int) $since[$c->id]->copy()->startOfDay()->diffInDays(now()->startOfDay()) : 0;
                if (self::bucket($days) !== (string) $r->input('age')) {
                    return false;
                }
            }

            return true;
        })->values();
        $notes = $noDate ? [$noDate.' request(s) have no '.mb_strtolower(self::BASES[$basis]).' and are not in this date range.'] : [];

        return [$out, $notes];
    }

    /** Named drill-down sets (each KPI / ageing bucket / exception opens one in the Request Register). */
    public static function inSet(BtcCase $c, string $set, array $since): bool
    {
        $live = ! in_array($c->status, self::DEAD, true);
        $open = $live && ! in_array($c->status, self::CLOSED, true);
        $billed = (bool) $c->bill_no;
        $age = fn () => isset($since[$c->id]) ? (int) $since[$c->id]->copy()->startOfDay()->diffInDays(now()->startOfDay()) : 0;

        return match ($set) {
            'live' => $live,
            'invoices' => $live && $billed,
            'unpaid' => $live && $billed && ! in_array($c->status, self::CLOSED, true),
            'net_out' => $live && $billed && ! in_array($c->status, self::CLOSED, true) && (float) $c->net_payable > 0,
            'paid' => $live && (float) $c->paid_amount > 0,
            'adv_out' => $live && $c->advanceFigures()['balance'] > 0.5,
            'adv_paid' => $live && $c->advanceFigures()['paid'] > 0,
            'overdue' => $open && isset(self::STAGES[self::stageKey($c)]) && $age() > BtcNotifier::slaDays(self::stageKey($c)),
            'returned' => $open && self::stageKey($c) === 'returned',
            'awaited' => $live && in_array($c->status, ['booked', 'advance_paid'], true) && ! $billed,
            'open' => $open,
            'closed' => $live && in_array($c->status, self::CLOSED, true),
            'dead' => ! $live,
            'hold' => $open && ! empty($c->on_hold),
            'dup_invoice' => false,   // worked out across cases in compute()
            default => str_starts_with($set, 'age:') ? ($open && self::bucket($age()) === substr($set, 4)) : true,
        };
    }

    /** Everything the dashboard shows, from the filtered cases. */
    public static function compute(Collection $cases, array $since, $user): array
    {
        $live = $cases->reject(fn ($c) => in_array($c->status, self::DEAD, true));
        $open = $live->reject(fn ($c) => in_array($c->status, self::CLOSED, true));
        $adv = $live->mapWithKeys(fn ($c) => [$c->id => $c->advanceFigures()]);
        $age = fn ($c) => isset($since[$c->id]) ? (int) $since[$c->id]->copy()->startOfDay()->diffInDays(now()->startOfDay()) : 0;
        $sla = fn ($c) => BtcNotifier::slaDays(self::stageKey($c));
        $unpaid = $live->filter(fn ($c) => $c->bill_no && ! in_array($c->status, self::CLOSED, true));
        $overdue = $open->filter(fn ($c) => isset(self::STAGES[self::stageKey($c)]) && $age($c) > $sla($c));

        $kpi = [
            'value' => $live->sum(fn ($c) => self::value($c)),
            'invoice' => $live->filter(fn ($c) => $c->bill_no)->sum(fn ($c) => (float) $c->bill_amount),
            'invoices' => $live->filter(fn ($c) => $c->bill_no)->count(),
            'unpaid' => $unpaid->sum(fn ($c) => max(0, (float) $c->bill_amount - (float) $c->paid_amount)),
            'unpaid_n' => $unpaid->count(),
            'paid' => $live->sum(fn ($c) => (float) $c->paid_amount),
            'adv_out' => $adv->sum(fn ($a) => max(0, $a['balance'])),
            'adv_out_n' => $adv->filter(fn ($a) => $a['balance'] > 0.5)->count(),
            'overdue' => $overdue->count(),
            'requests' => $live->count(), 'dead' => $cases->count() - $live->count(),
            'net_out' => $unpaid->sum(fn ($c) => max(0, (float) $c->net_payable - (float) $c->paid_amount)),
            'adv_paid' => $adv->sum(fn ($a) => $a['paid']),
            'awaited' => $live->filter(fn ($c) => in_array($c->status, ['booked', 'advance_paid'], true) && ! $c->bill_no)->count(),
            'open' => $open->count(), 'closed' => $live->filter(fn ($c) => in_array($c->status, self::CLOSED, true))->count(),
        ];

        // stage-wise pendency (open stages, workflow order)
        $stages = [];
        foreach (self::STAGES as $st => [$label, $unit, $route, $params, $role]) {
            $g = $open->filter(fn ($c) => self::stageKey($c) === $st);
            if ($g->isEmpty()) {
                $stages[] = ['key' => $st, 'label' => $label, 'unit' => $unit, 'count' => 0, 'value' => 0, 'overdue' => 0, 'with' => $role, 'oldest' => null, 'url' => self::url($route, $params), 'sla' => BtcNotifier::slaDays($st)];

                continue;
            }
            $old = $g->sortByDesc(fn ($c) => $age($c))->first();
            $stages[] = ['key' => $st, 'label' => $label, 'unit' => $unit, 'count' => $g->count(), 'value' => $g->sum(fn ($c) => self::value($c)),
                'overdue' => $g->filter(fn ($c) => $age($c) > BtcNotifier::slaDays($st))->count(), 'with' => $role,
                'oldest' => ['case' => $old->case_no, 'id' => $old->id, 'days' => $age($old)], 'url' => self::url($route, $params), 'sla' => BtcNotifier::slaDays($st)];
        }

        // ageing views
        $buckets = fn () => array_map(fn () => ['count' => 0, 'value' => 0.0], self::BUCKETS);
        $ageing = ['overall' => $buckets(), 'stage' => $buckets(), 'bill' => $buckets(), 'advance' => $buckets()];
        foreach ($open as $c) {
            $ov = $c->created_at ? (int) $c->created_at->copy()->startOfDay()->diffInDays(now()->startOfDay()) : 0;
            $b = self::bucket($ov);
            $ageing['overall'][$b]['count']++;
            $ageing['overall'][$b]['value'] += self::value($c);
            $b = self::bucket($age($c));
            $ageing['stage'][$b]['count']++;
            $ageing['stage'][$b]['value'] += self::value($c);
            if (in_array($c->status, ['booked', 'advance_paid'], true) && ! $c->bill_no) {
                $from = $c->advance_paid_on ?: ($since[$c->id] ?? null);
                $b = self::bucket($from ? (int) Carbon::parse($from)->startOfDay()->diffInDays(now()->startOfDay()) : 0);
                $ageing['bill'][$b]['count']++;
                $ageing['bill'][$b]['value'] += self::value($c);
            }
        }
        foreach ($live as $c) {
            $a = $adv[$c->id];
            if ($a['balance'] > 0.5) {
                $b = self::bucket($c->advance_paid_on ? (int) Carbon::parse($c->advance_paid_on)->startOfDay()->diffInDays(now()->startOfDay()) : 0);
                $ageing['advance'][$b]['count']++;
                $ageing['advance'][$b]['value'] += $a['balance'];
            }
        }

        // exceptions: [label, count, oldest days, responsible, severity, url]
        $ex = function (string $label, Collection $g, string $role, string $sev, string $url) use ($age) {
            return ['label' => $label, 'count' => $g->count(), 'oldest' => $g->isEmpty() ? null : $g->max(fn ($c) => $age($c)), 'role' => $role, 'sev' => $sev, 'url' => $url];
        };
        $over = fn (array $sts) => $open->filter(fn ($c) => in_array(self::stageKey($c), $sts, true) && $age($c) > $sla($c));
        $dupKeys = $live->filter(fn ($c) => $c->bill_no)->groupBy(fn ($c) => mb_strtolower(trim((string) ($c->vendor_gstin ?: $c->vendor_name)).'|'.trim((string) $c->bill_no)))->filter(fn ($g) => $g->count() > 1);
        $dups = $dupKeys->flatten(1);
        $exceptions = [
            $ex('Returned for correction', $open->filter(fn ($c) => self::stageKey($c) === 'returned'), 'Requester', 'medium', route('btc.register', ['set' => 'returned'])),
            $ex('Admin booking overdue', $over(['booking_requested']), 'BTC Admin', 'high', route('btc.booking')),
            $ex('Advance outstanding beyond '.(int) config('btc.advance_settle_days', 30).' days', $live->filter(fn ($c) => $adv[$c->id]['balance'] > 0.5 && $c->advance_paid_on && Carbon::parse($c->advance_paid_on)->diffInDays(now()) > (int) config('btc.advance_settle_days', 30)), 'Requester / Finance', 'high', route('btc.advances', ['show' => 'outstanding'])),
            $ex('Bill submission pending (over the stage time)', $over(['booked', 'advance_paid']), 'Requester / Admin', 'medium', route('btc.register', ['set' => 'awaited'])),
            $ex('Physical bill pending with DMS', $over(['bill_with_dms']), 'DMS', 'medium', route('btc.register', ['status' => 'bill_with_dms'])),
            $ex('Scanning pending', $over(['bill_with_finance']), 'Finance (scan)', 'medium', route('btc.scanner', ['tab' => 'waiting'])),
            $ex('Receipt confirmation pending', $over(['pending_receipt']), 'Finance (receipt)', 'medium', route('btc.receipt')),   // BTC-96-01
            $ex('Bill type to choose (Punch Screen)', $over(['scanned']), 'Finance (punch)', 'medium', route('btc.punch', ['tab' => 'toclassify'])),
            $ex('Invoice reading failed (punch by hand)', $open->where('status', 'bill_submitted')->where('extract_status', 'failed'), 'Finance (punch)', 'low', route('btc.punch')),
            $ex('Finance verification overdue', $over(['extracted', 'finance_verified']), 'Finance verifier', 'high', route('btc.verifier')),
            $ex('Payment approval overdue', $over(['focus_done']), 'Finance approver', 'high', route('btc.approval')),
            $ex('Payment instruction pending', $open->where('status', 'fin_approved')->filter(fn ($c) => Schema::hasColumn('btc_cases', 'pay_instructed_at') && empty($c->pay_instructed_at)), 'Finance approver', 'medium', route('btc.treasury')),
            $ex('Treasury payment overdue', $over(['fin_approved']), 'Treasury', 'high', route('btc.treasury')),
            $ex('Paid, documents still pending', $live->where('status', 'paid')->filter(fn ($c) => $c->pendingDocuments()), 'Requester / Finance', 'medium', route('btc.register', ['status' => 'paid'])),
            $ex('Possible duplicate invoice', $dups, 'Finance', 'high', route('btc.register', ['set' => 'dup_invoice'])),
            $ex('On financial hold', $open->filter(fn ($c) => ! empty($c->on_hold)), 'Finance', 'medium', route('btc.register', ['set' => 'hold'])),
        ];
        usort($exceptions, fn ($a, $b) => [$b['count'] > 0, ['high' => 3, 'medium' => 2, 'low' => 1][$b['sev']], $b['count']] <=> [$a['count'] > 0, ['high' => 3, 'medium' => 2, 'low' => 1][$a['sev']], $a['count']]);

        // analyses
        $group = fn (callable $key) => $live->groupBy($key)->map(fn ($g, $k) => ['name' => (string) $k, 'count' => $g->count(), 'value' => $g->sum(fn ($c) => self::value($c)),
            'paid' => $g->sum(fn ($c) => (float) $c->paid_amount), 'outstanding' => $g->filter(fn ($c) => $c->bill_no && ! in_array($c->status, self::CLOSED, true))->sum(fn ($c) => max(0, (float) ($c->net_payable ?: $c->bill_amount) - (float) $c->paid_amount)),
            'adv' => $g->sum(fn ($c) => max(0, $c->advanceFigures()['balance']))])->sortByDesc('value')->values();
        $month = $live->groupBy(fn ($c) => optional($c->created_at)->format('Y-m'))->map(fn ($g, $k) => ['name' => $k ? Carbon::parse($k.'-01')->format('M Y') : '-', 'key' => $k, 'count' => $g->count(), 'value' => $g->sum(fn ($c) => self::value($c))])->sortBy('key')->values();
        $analysis = [
            'dept' => $group(fn ($c) => $c->department_name ?: 'Department not set'),
            'vendor' => $group(fn ($c) => $c->vendor_name ?: 'Vendor not assigned'),
            'category' => $group(fn ($c) => $c->categoryLabel()),
            'month' => $month,
            'rtype' => $group(fn ($c) => $c->requestTypeLabel()),
            'source' => $group(fn ($c) => $c->bill_source ? (string) config('btc.bill_sources.'.$c->bill_source, $c->bill_source) : 'Through the request (no separate bill source)'),
            'adv' => $live->filter(fn ($c) => $adv[$c->id]['balance'] > 0.5)->groupBy(fn ($c) => $c->department_name ?: 'Department not set')
                ->map(fn ($g, $k) => ['name' => (string) $k, 'count' => $g->count(), 'value' => $g->sum(fn ($c) => max(0, $c->advanceFigures()['balance']))])->sortByDesc('value')->values(),
        ];

        return compact('kpi', 'stages', 'ageing', 'exceptions', 'analysis');
    }

    /** The user's own work: open cases where they can take the next step (BtcWorkflow::allowed). */
    public static function workQueue(Collection $cases, $user, array $since): array
    {
        $out = [];
        foreach ($cases->reject(fn ($c) => in_array($c->status, array_merge(self::CLOSED, self::DEAD), true) && $c->status !== 'paid') as $c) {
            try {
                $acts = array_values(array_diff(BtcWorkflow::allowed($c, $user), ['cancel', 'hold', 'waive_document', 'change_vendor']));
            } catch (\Throwable $e) {
                $acts = [];
            }
            if (! $acts) {
                continue;
            }
            $days = isset($since[$c->id]) ? (int) $since[$c->id]->copy()->startOfDay()->diffInDays(now()->startOfDay()) : 0;
            $sla = BtcNotifier::slaDays((string) $c->status);
            $out[] = ['id' => $c->id, 'case' => $c->case_no, 'employee' => trim($c->emp_code.' - '.$c->emp_name), 'vendor' => $c->vendor_name ?: 'Vendor not assigned',
                'category' => $c->categoryLabel(), 'stage' => (string) config("btc.statuses.{$c->status}", $c->status), 'amount' => self::value($c),
                'since' => isset($since[$c->id]) ? $since[$c->id]->format('d-m-Y') : '', 'days' => $days,
                'next' => self::STAGES[$c->status][0] ?? ucfirst(str_replace('_', ' ', $acts[0])),
                'priority' => $days > $sla ? 'High' : ($days >= max(1, $sla - 1) ? 'Medium' : 'Normal'), 'over' => $days > $sla];
        }
        usort($out, fn ($a, $b) => [$b['over'], $b['days']] <=> [$a['over'], $a['days']]);

        return $out;
    }

    private static function url(string $route, array $params): string
    {
        try {
            return route($route, $params);
        } catch (\Throwable $e) {
            return '#';
        }
    }
}
