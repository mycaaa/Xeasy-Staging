<?php

namespace App\Services\Btc;

use App\Models\BtcCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * BTC-SHARE-01 (11 Dec 2026, testing point 83): what each participant of a Bill-To-Company request sees on their own
 * dashboard - only after the vendor is paid in full (status paid / closed; an advance alone is not enough) - the date,
 * who raised it, the nature of the expense, their own share and the total. The share is the amount booked against the
 * employee in the accounting split (BtcFocusExport::entries - per bill line, so an unequal split shows as booked).
 * No workflow, approval or payment details are shown.
 */
class BtcMyShare
{
    public const SETTLED = ['paid', 'closed'];

    private static function bare(string $x): string
    {
        $x = strtoupper(trim($x));

        return preg_replace('/^E0*/', '', $x) ?: $x;
    }

    /** @return list<array{case_no:string,date:?string,raised_by:string,nature:string,my_share:float,team_total:float,people:int,mine_raised:bool}> */
    public static function forEmployee(int $employeeId, int $limit = 50): array
    {
        if ($employeeId <= 0 || ! Schema::hasTable('btc_cases')) {
            return [];
        }
        $code = (string) DB::connection('hrims')->table('hrm_employee')->where('EmployeeID', $employeeId)->value('EmpCode');
        if ($code === '') {
            return [];
        }
        $me = self::bare($code);
        $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $code).'%';
        $cases = BtcCase::whereIn('status', self::SETTLED)
            ->where(function ($q) use ($employeeId, $like) {
                $q->where('employee_id', $employeeId)->orWhere('travellers', 'like', $like);
                foreach (['passengers_json', 'punch_json'] as $col) {
                    if (Schema::hasColumn('btc_cases', $col)) {
                        $q->orWhere($col, 'like', $like);
                    }
                }
            })
            ->orderByDesc('id')->limit(300)->get();

        $export = app(BtcFocusExport::class);
        $labels = (array) config('btc.categories', []);
        $out = [];
        foreach ($cases as $c) {
            try {
                [$entries] = $export->entries($c);
            } catch (\Throwable $e) {
                continue;
            }
            $mine = 0.0;
            $people = 0;
            $found = false;
            foreach ($entries as $e) {
                if (($e['kind'] ?? '') === 'employee' && self::bare((string) $e['code']) === $me) {
                    $mine += (float) $e['amount'];
                    $found = true;
                }
            }
            if (! $found) {
                continue;
            }
            $who = BtcFocusExport::persons($c);
            $people = count($who['employees']) + count($who['guests']);
            $out[] = [
                'case_no' => (string) $c->case_no,
                'date' => (string) ($c->bill_date ?: $c->service_from ?: $c->paid_on ?: optional($c->created_at)->toDateString()) ?: null,
                'raised_by' => (string) $c->emp_name,
                'nature' => (string) ($labels[$c->category]['label'] ?? ucfirst((string) $c->category)).($c->purpose ? ' - '.$c->purpose : ''),
                'my_share' => round($mine, 2),
                'team_total' => round((float) $c->bill_amount, 2),
                'people' => $people,
                'mine_raised' => (int) $c->employee_id === $employeeId,
            ];
            if (count($out) >= $limit) {
                break;
            }
        }
        usort($out, fn ($a, $b) => strcmp((string) $b['date'], (string) $a['date']));   // newest first

        return $out;
    }
}
