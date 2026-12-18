<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * EMP-COMPANY-01 (18 Dec 2026): the Employee page (/employee/{id}) read claim months from the company chosen in
 * the session, so a VVNR employee opened from a VNR session showed "No records found" (and the reverse). The page
 * now reads from the employee's own company, with that company's YearId for the same financial year.
 * Changing actions (Return, Allow Submit, Backend Submit) still work only in the employee's own company session.
 */
class EmployeeCompany
{
    public static function connFor(int $companyId): string
    {
        return match ($companyId) {
            11 => 'expense_vvnr',
            3 => 'expense_nursery',
            default => 'expense',
        };
    }

    /** The employee's CompanyId from HR; 0 when unknown. */
    public static function of($employeeId): int
    {
        try {
            return (int) DB::connection('hrims')->table('hrm_employee')->where('EmployeeID', (int) $employeeId)->value('CompanyId');
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * ['company' => id, 'conn' => connection, 'year' => YearId, 'cross' => true when not the session's company].
     * Same company as the session: the session's own connection and year, exactly as before.
     */
    public static function scope($employeeId): array
    {
        $sessCompany = (int) session('company_id', 1);
        $sessConn = (string) (session('expense_connection') ?: self::connFor($sessCompany));
        $sessYear = (int) session('year_id');
        $empCompany = self::of($employeeId);

        if ($empCompany <= 0 || $empCompany === $sessCompany) {
            return ['company' => $sessCompany, 'conn' => $sessConn, 'year' => $sessYear, 'cross' => false];
        }

        $conn = self::connFor($empCompany);
        $year = $sessYear > 0 ? CompanyYear::same($sessConn, $sessYear, $conn) : 0;
        if ($year <= 0 || $year === $sessYear && ! self::yearExists($conn, $year)) {
            $year = CompanyYear::containing($conn) ?: ($empCompany === 11 ? 6 : 8);
        }

        return ['company' => $empCompany, 'conn' => $conn, 'year' => $year, 'cross' => true];
    }

    /** True when the employee is in another company than the session's (changing actions are refused then). */
    public static function isCross($employeeId): bool
    {
        $emp = self::of($employeeId);

        return $emp > 0 && $emp !== (int) session('company_id', 1);
    }

    private static function yearExists(string $conn, int $year): bool
    {
        try {
            return DB::connection($conn)->table('financialyear')->where('YearId', $year)->exists();
        } catch (\Throwable $e) {
            return false;
        }
    }
}
