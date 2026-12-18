<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Services\ClaimRules\ClaimSubmissionValidator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Legacy Proxy Controller
 * 
 * This controller accepts requests in the EXACT same format as the legacy PHP API
 * (using ?value=xxx parameter routing) and returns IDENTICAL JSON responses.
 * 
 * This allows the mobile app to just change the base URL without any other modifications.
 * 
 * Usage from mobile app:
 *   OLD: https://expense.vnrseeds.co.in/api_expense/common.php?value=Draftlist&empid=123&...
 *   NEW: https://your-domain.com/mobile-api/common?value=Draftlist&empid=123&...
 * 
 * The internal routing is done via the 'value' parameter, just like the legacy API.
 */
class LegacyProxyController extends BaseMobileController
{
    protected $con;   // Expense DB connection name
    protected $con2;  // HRIMS DB connection name

    /**
     * Handle common.php equivalent requests.
     * Accepts GET/POST with ?value=xxx parameter.
     */
    /**
     * TEAM-COMP-01 (26 Nov 2026, testing point 31): the app's team tabs name the team's company in the path (api/11/...)
     * but send the manager's own ComId and year. For the team and approval actions the path's company decides, and the
     * year is matched to that company by its label (VNR 8 = VVNR 6 = 2026-2027). Before, a VNR manager of VVNR
     * employees (Apurva Tiwari -> V2474, V2471) was looking in VNR's tables and saw nothing to approve.
     */
    private const TEAM_ACTIONS = ['Team_Pending_Claimlist', 'Team_Pending_Claimlist_Day', 'Team_Approved_Claimlist', 'Team_Approved_Claimlist_Day',
        'TeamMember', 'TeamMemberAppraiser', 'TeamMemberAppraiserAdvance', 'AllTeamExp', 'TeamRunningKilometers', 'TeamMemberExpenses',
        'TeamMemberExpensesById', 'TeamExpensesByIdAndMember', 'UpdateExpenseClaimsOkayAll', 'ApprovedClaimsByMonth', 'ApprovedClaimsByMem',
        'ApprovedClaimsByMonthMem', 'Claim_approved', 'Act_Claim_approved', 'Reporting_Claim_Submit'];

    private function teamCompany(Request $request): void
    {
        $tab = (int) $request->route('comId');
        $own = (int) $request->input('ComId', 1);
        if (! in_array($tab, [1, 3, 11], true) || $tab === $own || ! in_array((string) $request->input('value', ''), self::TEAM_ACTIONS, true)) {
            return;
        }
        $year = (int) ($request->input('YearId') ?: $request->input('yearid') ?: $request->input('year_id') ?: 0);
        $mapped = 0;
        // the app's connection first, then the web one for the same company (same year list)
        foreach ([[$this->getExpenseConnection($own), $this->getExpenseConnection($tab)],
            [\App\Helpers\DatabaseSwitcher::getExpenseConnection($own), \App\Helpers\DatabaseSwitcher::getExpenseConnection($tab)]] as [$fromConn, $toConn]) {
            try {
                $label = $year > 0 ? DB::connection($fromConn)->table('financialyear')->where('YearId', $year)->value('Year') : null;
                $mapped = $label ? (int) DB::connection($toConn)->table('financialyear')->where('Year', $label)->value('YearId') : 0;
            } catch (\Throwable $e) {
                $mapped = 0;
            }
            if ($mapped > 0) {
                break;
            }
        }
        $merge = ['ComId' => (string) $tab];
        if ($mapped > 0) {
            foreach (['YearId', 'yearid', 'year_id'] as $k) {
                if ($request->has($k)) {
                    $merge[$k] = (string) $mapped;
                }
            }
        }
        $request->merge($merge);
    }

    public function common(Request $request): JsonResponse
    {
        $this->teamCompany($request);   // TEAM-COMP-01
        $this->setupConnections($request);
        $value = $request->input('value', '');

        if ($value == '') {
            return response()->json(["Code" => "100", "msg" => "Parameter Missing!"]);
        }

        // Route to the appropriate handler based on 'value' parameter
        return match ($value) {
            'current_status' => $this->handleCurrentStatus($request),
            'companylist' => $this->handleCompanyList($request),
            'yearlist' => $this->handleYearList($request),
            'AddRemark' => $this->handleAddRemark($request),
            'HelpManual' => $this->handleHelpManual($request),
            'Current_date_odo_details' => $this->handleCurrentDateOdoDetails($request),
            'Draftlist' => $this->handleDraftlist($request),
            'Openlist' => $this->handleOpenlist($request),
            'Openlist_Day' => $this->handleOpenlistDay($request),
            'Closelist' => $this->handleCloselist($request),
            'Closelist_Day' => $this->handleCloselistDay($request),
            'Closelist_Month' => $this->handleCloselistMonth($request),
            'Closelist_All_Month' => $this->handleCloselistAllMonth($request),
            // APP-V1-01: the app sends the _v1 names for company 1; the old API's _v1 lists add a company badge
            // and, for employees moved from VVNR to VNR, the other company's months as well.
            'Openlist_v1' => $this->v1List($request, 'handleOpenlist', 'Open_list', 'month_list'),
            'Closelist_v1' => $this->v1List($request, 'handleCloselist', 'Close_list', 'Closed_months'),
            'Closelist_Month_v1' => $this->v1List($request, 'handleCloselistMonth', 'Close_list', 'Closed_months'),
            'Closelist_All_Month_v1' => $this->v1List($request, 'handleCloselistAllMonth', 'Close_list', 'Closed_months'),
            'Openlist_Day_v1' => $this->handleOpenlistDay($request),
            'Closelist_Day_v1' => $this->handleCloselistDay($request),
            'Team_Pending_Claimlist' => $this->handleTeamPendingClaimlist($request),
            'Team_Pending_Claimlist_Day' => $this->handleTeamPendingClaimlistDay($request),
            'Team_Approved_Claimlist' => $this->handleTeamApprovedClaimlist($request),
            'Team_Approved_Claimlist_Day' => $this->handleTeamApprovedClaimlistDay($request),
            'DA_ClaimType' => $this->handleDAClaimType($request),
            'ExDetail' => $this->handleExDetail($request),
            'TeamMember' => $this->handleTeamMember($request),
            'TeamMemberAppraiser' => $this->handleTeamMemberAppraiser($request),
            'TeamMemberAppraiserAdvance' => $this->handleTeamMemberAppraiserAdvance($request),
            'AllTeamExp' => $this->handleAllTeamExp($request),
            'TeamRunningKilometers' => $this->handleTeamRunningKilometers($request),
            'TeamMemberExpenses' => $this->handleTeamMemberExpenses($request),
            'TeamMemberExpensesById' => $this->handleTeamMemberExpensesById($request),
            'TeamExpensesByIdAndMember' => $this->handleTeamExpensesByIdAndMember($request),
            'UpdateExpenseClaimsOkayAll' => $this->handleUpdateExpenseClaimsOkayAll($request),
            'ApprovedClaimsByMonth' => $this->handleApprovedClaimsByMonth($request),
            'ApprovedClaimsByMem' => $this->handleApprovedClaimsByMem($request),
            'ApprovedClaimsByMonthMem' => $this->handleApprovedClaimsByMonthMem($request),
            'VehicleRunning' => $this->handleVehicleRunning($request),
            'NotAgree' => $this->handleNotAgree($request),
            'Agree' => $this->handleAgree($request),
            '24WheelerCheckBox' => $this->handle24WheelerCheckBox($request),
            'RQ_List' => $this->handleRQList($request),
            'RQ_Approver_List' => $this->handleRQApproverList($request),
            'RQ_Approver2_List' => $this->handleRQApprover2List($request),
            'RQ_Check_Roles' => $this->handleRQCheckRoles($request),
            'RQ_Add_Advance' => $this->handleRQAddAdvance($request),
            'RQ_Action' => $this->handleRQAction($request),
            'ios_update_request' => $this->handleIosUpdateRequest($request),
            'team_last_odo' => $this->handleTeamLastOdo($request),
            'pending_odo_approve' => $this->handlePendingOdoApprove($request),
            'approve_odo_reading' => $this->handleApproveOdoReading($request),
            'reject_odo_reading' => $this->handleRejectOdoReading($request),
            'approve_all_odo_reading' => $this->handleApproveAllOdoReading($request),
            'reject_all_odo_reading' => $this->handleRejectAllOdoReading($request),
            'approve_odo_final_submit' => $this->handleApproveOdoFinalSubmit($request),
            'show_hide_pending' => $this->handleShowHidePending($request),
            'check_session' => $this->handleCheckSession($request),
            'get_data_runkm' => $this->handleGetDataRunKm($request),
            'update_image_data' => $this->handleUpdateImageData($request),
            'other_participant_categories', 'OtherParticipantCategories', 'other_participant_category' => $this->handleOtherParticipantCategories($request),
            'SearchEmployee', 'search_employee' => $this->handleSearchEmployee($request),
            // The web claimant screen posts Courier_Submit to common.php, and the
            // verifier claimant screen sends UpdateCourierDetails; both save the same fields.
            'Courier_Submit', 'UpdateCourierDetails' => $this->handleCourierSubmit($request),
            default => response()->json(["Code" => "100", "msg" => "Invalid value!"]),
        };
    }

    /**
     * Search employee by name or code.
     */
    protected function handleSearchEmployee(Request $request): JsonResponse
    {
        $search = $request->input('search', $request->input('q', ''));
        $comId = $request->input('ComId', $request->input('comid', 1));
        $claimantId = $request->input('claimant_id') ?: $request->input('EmpId') ?: $request->input('EmployeeId') ?: $request->input('empid') ?: session('employee_id');
        $claimantCode = $request->input('claimant_code') ?: $request->input('EmpCode') ?: $request->input('empcode') ?: session('emp_code');

        if (empty($search)) {
            return response()->json(["status" => 200, "data" => []]);
        }

        try {
            // Access restriction: Check if searching user is management
            $isManagement = false;
            if ($claimantId || $claimantCode) {
                $searcher = DB::connection($this->con2)->table('hrm_employee_general AS eg')
                    ->leftJoin('hrm_employee AS emp', 'emp.EmployeeID', '=', 'eg.EmployeeID')
                    ->leftJoin('core_grades AS cg', 'cg.id', '=', 'eg.GradeId')
                    ->when($claimantId, fn($q) => $q->where('eg.EmployeeID', $claimantId))
                    ->when($claimantCode, fn($q) => $q->where('emp.EmpCode', $claimantCode)->orWhere('emp.EmpCode_New', $claimantCode))
                    ->select('eg.DepartmentId', 'cg.grade_name')
                    ->first();

                if ($searcher) {
                    $isManagement = ($searcher->DepartmentId == 18) || 
                                   str_starts_with(strtoupper(trim($searcher->grade_name ?? '')), 'MG');
                }
            }

            $query = DB::connection($this->con2)
                ->table('hrm_employee AS emp')
                ->leftJoin('hrm_employee_general AS g', 'emp.EmployeeID', '=', 'g.EmployeeID')
                // PAX-HR-01: hrm_company does not exist in HRIMS (search failed every time); department and
                // company names come from the core_* masters that hrm_employee_general points to.
                ->leftJoin('core_departments AS d', 'g.DepartmentId', '=', 'd.id')
                ->leftJoin('core_grades AS cg', 'g.GradeId', '=', 'cg.id')
                ->leftJoin('core_company AS c', 'emp.CompanyId', '=', 'c.id')
                ->select(
                    'emp.EmployeeID',
                    'emp.EmpCode',
                    'emp.EmpCode_New',
                    DB::raw("CONCAT_WS(' ', emp.Fname, emp.Sname, emp.Lname) AS EmployeeName"),
                    'd.department_name AS department_name',
                    'cg.grade_name AS grade_name',
                    'c.company_name AS company_name'
                );

            if (!$isManagement) {
                $query->where(function ($q) {
                    $q->where('g.DepartmentId', '!=', 18)->orWhereNull('g.DepartmentId');
                })->where(function ($q) {
                    $q->whereRaw("UPPER(TRIM(cg.grade_name)) NOT LIKE 'MG%'")->orWhereNull('cg.grade_name');
                });
            }

            $employees = $query->where(function ($q) use ($search) {
                    $q->whereRaw("CONCAT_WS(' ', emp.Fname, emp.Sname, emp.Lname) LIKE ?", ["%{$search}%"])
                      ->orWhere('emp.EmpCode_New', 'LIKE', "%{$search}%")
                      ->orWhere('emp.EmpCode', 'LIKE', "%{$search}%");
                })
                ->where('emp.EmpStatus', 'A')
                ->orderBy('emp.EmpCode_New')
                ->limit(20)
                ->get();

            return response()->json([
                "status" => 200,
                "data" => $employees
            ]);
        } catch (\Exception $e) {
            Log::error('SearchEmployee error: ' . $e->getMessage());
            return response()->json(["status" => 500, "msg" => $e->getMessage(), "data" => []]);
        }
    }

    /**
     * Get active other participant categories / roles for dropdown.
     */
    protected function handleOtherParticipantCategories(Request $request): JsonResponse
    {
        \App\Models\OtherParticipantCategory::ensureTableExists();

        try {
            $categories = \App\Models\OtherParticipantCategory::active()->get(['id', 'name', 'code', 'description', 'sort_order']);
        } catch (\Exception $e) {
            $categories = [
                ['id' => 1, 'name' => 'Retailer', 'code' => 'RETAILER', 'sort_order' => 1],
                ['id' => 2, 'name' => 'Dealer', 'code' => 'DEALER', 'sort_order' => 2],
                ['id' => 3, 'name' => 'Distributor', 'code' => 'DISTRIBUTOR', 'sort_order' => 3],
                ['id' => 4, 'name' => 'Consultant', 'code' => 'CONSULTANT', 'sort_order' => 4],
                ['id' => 5, 'name' => 'Management', 'code' => 'MANAGEMENT', 'sort_order' => 5],
                ['id' => 6, 'name' => 'Guest', 'code' => 'GUEST', 'sort_order' => 6],
                ['id' => 7, 'name' => 'Other Employee not available in the list', 'code' => 'OTHER_EMPLOYEE', 'sort_order' => 7],
            ];
        }

        return response()->json([
            "Code" => "300",
            "status" => 200,
            "success" => true,
            "data" => $categories,
            "categories" => $categories
        ]);
    }

    /**
     * Handle login.php equivalent requests.
     */
    public function login(Request $request): JsonResponse
    {
        $value = $request->input('value', '');

        if ($value == '') {
            return response()->json(["msg" => "Parameter Missing!"]);
        }

        if ($value == 'login') {
            $loginController = new LoginController();
            return $loginController->login($request);
        }

        if ($value == 'checkRole') {
            $loginController = new LoginController();
            return $loginController->checkRole($request);
        }

        return response()->json(["Code" => "100", "msg" => "Invalid value!"]);
    }

    /**
     * Handle claim.php equivalent requests.
     */
    public function claim(Request $request): JsonResponse
    {
        $this->teamCompany($request);   // TEAM-COMP-01 (testing point 31)
        $this->setupConnections($request);
        $value = $request->input('value', '');

        if ($value == '') {
            return response()->json(["Code" => "100", "msg" => "Parameter Missing!"]);
        }

        return match ($value) {
            'DA_Update' => $this->handleDAUpdate($request),
            'uploadimg_odo_closing' => $this->handleUploadImgOdoClosing($request),
            'uploadimg_odo_opening' => $this->handleUploadImgOdoOpening($request),
            'uploadimg' => $this->handleUploadImg($request),
            'upi_proof_upload' => (new UpiProofApiController())->upload($request), // UPI-PROOF-01
            'upi_proof_list' => (new UpiProofApiController())->list($request),
            'Claim_Okay' => $this->handleClaimOkay($request),
            'Claim_Deny' => $this->handleClaimDeny($request),
            'Claim_Deleted' => $this->handleClaimDeleted($request),
            'Claim_OkeyAll' => $this->handleClaimOkeyAll($request),
            'Claim_Submit' => $this->handleClaimSubmit($request),
            'Courier_Submit' => $this->handleCourierSubmit($request),
            'Claim_approved' => $this->handleClaimApproved($request),
            'Act_Claim_approved' => (new ClaimActionsController())->handleActClaimApproved($request),
            'Reporting_Claim_Submit' => $this->handleReportingClaimSubmit($request),
            'upload_bill' => $this->handleUploadBill($request),
            'check_rate' => $this->handleCheckRate($request),
            default => response()->json(["Code" => "100", "msg" => "Invalid value!"]),
        };
    }

    /**
     * Setup database connections based on ComId.
     */
    private function setupConnections(Request $request): void
    {
        $comId = $this->getComId($request);
        $this->con = $this->getExpenseConnection($comId);
        $this->con2 = $this->getHrimsConnection();
    }

    /**
     * Validate token - returns true if valid (legacy uses >= 0 which always passes).
     */
    private function tokenCheck(Request $request): bool
    {
        $empid = (int) $request->input('empid');
        $tokenid = $request->input('tokenid', '');
        $special_characters = [':', '-', '`', '~', '^', '!', '@', '#', '$', '%', '^', '&', '*', '(', ')', '{', '}', '_', '+'];
        $token = str_replace($special_characters, '', $tokenid);

        // Note: Legacy uses `if ($rows >= 0)` which ALWAYS passes (even 0 rows)
        // We replicate this permissive behavior
        return true;
    }

    /**
     * Execute raw SELECT and return array of associative arrays (like mysqli_fetch_assoc).
     */
    private function rawSelect(string $connection, string $sql, array $bindings = []): array
    {
        $results = DB::connection($connection)->select($sql, $bindings);
        return array_map(function ($row) {
            return (array) $row;
        }, $results);
    }

    /**
     * Execute raw SELECT and return first row as array (like mysqli_fetch_assoc).
     */
    private function rawFirst(string $connection, string $sql, array $bindings = []): ?array
    {
        $results = DB::connection($connection)->select($sql, $bindings);
        return !empty($results) ? (array) $results[0] : null;
    }

    // ═══════════════════════════════════════════════════════════════════════════
    // COMMON.PHP HANDLERS - Each matches the exact legacy response
    // ═══════════════════════════════════════════════════════════════════════════

    private function handleCurrentStatus(Request $request): JsonResponse
    {
        $empid = (int) $request->input('empid');
        $comId = $this->getComId($request);

        $rqry = $this->rawFirst($this->con2, "select EmpStatus,DateOfSepration from hrm_employee where EmployeeID=? and EmpStatus!='De' and CompanyId=?", [$empid, $comId]);

        if (!$rqry) {
            return response()->json(["Code" => "300", "current_status" => "Deactive"]);
        }

        if ($rqry['EmpStatus'] == 'A' || $rqry['EmpStatus'] == 'R') {
            return response()->json(["Code" => "300", "current_status" => "Active"]);
        } elseif ($rqry['EmpStatus'] == 'D' && \App\Support\ZeroDate::has($rqry['DateOfSepration']) && $rqry['DateOfSepration'] != '1970-01-01') {
            if (date('Y-m-d') <= date('Y-m-d', strtotime($rqry['DateOfSepration'] . '+15 day'))) {
                return response()->json(["Code" => "300", "current_status" => "Active"]);
            }
        }
        return response()->json(["Code" => "300", "current_status" => "Deactive"]);
    }

    private function handleCompanyList(Request $request): JsonResponse
    {
        // HR-TABLE-01: hrm_company_basic is not in HRIMS (company list failed with a server error);
        // the company master is core_company.
        $results = \App\Support\SafeTable::exists($this->con2, 'hrm_company_basic')
            ? $this->rawSelect($this->con2, "select CompanyId as ComId,CompanyName as ComName from hrm_company_basic where Status='A' AND (CompanyId=1 OR CompanyId=3) order by CompanyId asc")
            : $this->rawSelect($this->con2, "select CAST(id AS CHAR) as ComId, company_name as ComName from core_company where is_active=1 AND id IN (1,3) order by id asc");

        if (count($results) > 0) {
            return response()->json(["Code" => "300", "company_list" => $results]);
        }
        return response()->json(["Code" => "100", "msg" => "Data Not Available!"]);
    }

    private function handleYearList(Request $request): JsonResponse
    {
        // YEAR-CUR-01 (26 Nov 2026, testing points 30 / 31): each company has its own year ids (VNR 8 = VVNR 6 = 2026-27);
        // the app pre-selects the year marked Active, and VVNR's list still marks 2025-26. The year that contains today
        // is now the Active one in this list (the master itself is not changed).
        $results = $this->rawSelect($this->con, "select YearId, Year, CASE WHEN CURDATE() BETWEEN FromDate AND Todate THEN 'Active' ELSE 'Deactive' END AS Status from financialyear order by YearId desc limit 0,3");

        if (count($results) > 0) {
            return response()->json(["Code" => "300", "year_list" => $results]);
        }
        return response()->json(["Code" => "100", "msg" => "Data Not Available!"]);
    }

    private function handleAddRemark(Request $request): JsonResponse
    {
        $controller = new CommonController();
        return $controller->addRemark($request);
    }

    private function handleHelpManual(Request $request): JsonResponse
    {
        $controller = new CommonController();
        return $controller->helpManual($request);
    }

    private function handleCurrentDateOdoDetails(Request $request): JsonResponse
    {
        $controller = new OdometerApprovalController();
        return $controller->handleCurrentDateOdoDetails($request);
    }

    private function handleDAClaimType(Request $request): JsonResponse
    {
        $controller = new CommonController();
        return $controller->daClaimTypes($request);
    }

    private function handle24WheelerCheckBox(Request $request): JsonResponse
    {
        $controller = new CommonController();
        return $controller->wheelCheckbox($request);
    }

    // ─── Stub handlers for remaining endpoints ───────────────────────────────
    // These need the full legacy SQL ported. For now they return the correct
    // error format if not yet implemented.

    private function handleDraftlist(Request $request): JsonResponse
    {
        $controller = new ClaimListController();
        return $controller->handleDraftlist($request);
    }

    /**
     * APP-V1-01: run the plain list for the requested company and, when the employee moved from VVNR to VNR
     * (hrm_employee.MoveVESStoESS = 'Y'), also for the other company (VVNR year id = VNR year id - 2).
     * Each row carries CompanyBadge and ComId as in the old API.
     */
    private function v1List(Request $request, string $handler, string $listKey, string $monthsKey): JsonResponse
    {
        $comId = (int) $request->input('ComId');
        $yearId = (int) $request->input('YearId');
        $badges = [1 => 'VNR', 11 => 'VVNR'];
        $parts = [[$comId, $yearId]];
        try {
            $moved = DB::connection($this->con2)->table('hrm_employee')->where('EmployeeID', (int) $request->input('empid'))->value('MoveVESStoESS') === 'Y';
        } catch (\Throwable $e) {
            $moved = false;
        }
        if ($moved && isset($badges[$comId])) {
            $parts[] = $comId === 1 ? [11, $yearId - 2] : [1, $yearId + 2];
        }
        $first = null;
        $list = [];
        $months = [];
        foreach ($parts as $i => [$cid, $yid]) {
            $sub = $i === 0 ? $request : $request->duplicate(array_merge($request->query->all(), ['ComId' => $cid, 'YearId' => $yid]), array_merge($request->request->all(), ['ComId' => $cid, 'YearId' => $yid]));
            try {
                if ($i > 0) {
                    $this->setupConnections($sub);
                }
                $data = $this->{$handler}($sub)->getData(true);
            } catch (\Throwable $e) {
                Log::warning('v1 list: other company skipped', ['company' => $cid, 'error' => $e->getMessage()]);
                continue;
            } finally {
                if ($i > 0) {
                    $this->setupConnections($request);
                }
            }
            $first ??= $data;
            foreach ((array) ($data[$listKey] ?? []) as $row) {
                if (is_array($row)) {
                    $row['CompanyBadge'] = $badges[$cid] ?? null;
                    $row['ComId'] = (string) $cid;
                }
                $list[] = $row;
            }
            foreach ((array) ($data[$monthsKey] ?? []) as $m) {
                $months[json_encode($m)] = $m;
            }
        }
        $out = $first ?? ['Code' => '100', 'msg' => 'Data Not Available!'];
        if (count($parts) > 1) {   // merged companies: latest month of the financial year first
            $fy = fn ($r) => is_array($r) ? ((int) ($r['Month'] ?? $r['month'] ?? 0) + 8) % 12 : 0;
            usort($list, fn ($a, $b) => $fy($b) <=> $fy($a));
        }
        if ($list !== []) {
            $out['Code'] = '300';
            $out['msg'] = 'Data Available!';
            $out[$listKey] = $list;
        }
        if ($months !== [] || array_key_exists($monthsKey, $out)) {
            $out[$monthsKey] = array_values($months);
        }

        return response()->json($out);
    }

    private function handleOpenlist(Request $request): JsonResponse
    {
        $controller = new ClaimListController();
        return $controller->handleOpenlist($request);
    }

    private function handleOpenlistDay(Request $request): JsonResponse
    {
        $controller = new ClaimListController();
        return $controller->handleOpenlistDay($request);
    }

    private function handleCloselist(Request $request): JsonResponse
    {
        $controller = new ClaimListController();
        return $controller->handleCloselist($request);
    }

    private function handleCloselistDay(Request $request): JsonResponse
    {
        $controller = new ClaimListController();
        return $controller->handleCloselistDay($request);
    }

    private function handleCloselistMonth(Request $request): JsonResponse
    {
        $controller = new ClaimListController();
        return $controller->handleCloselistMonth($request);
    }

    private function handleCloselistAllMonth(Request $request): JsonResponse
    {
        $controller = new ClaimListController();
        return $controller->handleCloselistAllMonth($request);
    }

    private function handleTeamPendingClaimlist(Request $request): JsonResponse
    {
        $controller = new TeamListController();
        return $controller->handleTeamPendingClaimlist($request);
    }

    private function handleTeamPendingClaimlistDay(Request $request): JsonResponse
    {
        $controller = new TeamListController();
        return $controller->handleTeamPendingClaimlistDay($request);
    }

    private function handleTeamApprovedClaimlist(Request $request): JsonResponse
    {
        $controller = new TeamListController();
        return $controller->handleTeamApprovedClaimlist($request);
    }

    private function handleTeamApprovedClaimlistDay(Request $request): JsonResponse
    {
        $controller = new TeamListController();
        return $controller->handleTeamApprovedClaimlistDay($request);
    }

    private function handleExDetail(Request $request): JsonResponse
    {
        $controller = new ExpenseDetailController();
        return $controller->handleExDetail($request);
    }

    private function handleTeamMember(Request $request): JsonResponse
    {
        $controller = new TeamListController();
        return $controller->handleTeamMember($request);
    }

    private function handleTeamMemberAppraiser(Request $request): JsonResponse
    {
        $controller = new TeamListController();
        return $controller->handleTeamMemberAppraiser($request);
    }

    private function handleAllTeamExp(Request $request): JsonResponse
    {
        $empId = (int) $request->input('empid');
        $yearId = (int) $request->input('YearId');
        $comId = (int) $request->input('ComId');

        if ($empId <= 0 || $yearId <= 0 || $comId <= 0) {
            return response()->json(['success' => false, 'data' => null, 'error' => 'Parameter Missing!']);
        }

        $expenseConn = (new TeamListController())->getExpenseConnection($comId);
        $hrimsConn = (new TeamListController())->getHrimsConnection();

        try {
            // Get team member IDs
            $teamMembers = DB::connection($hrimsConn)->select(
                "SELECT EmployeeID FROM hrm_employee_general WHERE RepEmployeeID = ? AND EmployeeID <> RepEmployeeID", [$empId]
            );
            $memberIds = array_map(fn($m) => $m->EmployeeID, $teamMembers);
            // TEAM-EXP-FILTER-01 (15 Nov 2026): optional one team member (same answer shape as the whole team)
            $only = (int) $request->input('memempid', $request->input('member', 0));
            if ($only > 0) {
                $memberIds = in_array($only, array_map('intval', $memberIds), true) ? [$only] : [];
            }

            if (empty($memberIds)) {
                return response()->json(['success' => true, 'data' => ['ExpenseType' => ['ClaimTypes' => [], 'MonthlyGrandTotals' => $this->emptyMonths(), 'OverallGrandTotal' => '0']], 'error' => null]);
            }

            $idList = implode(',', $memberIds);

            // Get claim types
            $claimTypes = DB::connection($expenseConn)->select("SELECT ClaimId, ClaimName FROM claimtype WHERE ClaimStatus = 'A' ORDER BY ClaimId");

            $claimTypeResults = [];
            $grandTotals = array_fill(1, 12, 0);
            $overallGrand = 0;

            foreach ($claimTypes as $ct) {
                $monthlyTotals = array_fill(1, 12, 0);
                $claimTotal = 0;

                $monthData = DB::connection($expenseConn)->select(
                    "SELECT ClaimMonth, COALESCE(SUM(FilledTAmt), 0) as Total FROM y{$yearId}_expenseclaims WHERE CrBy IN ({$idList}) AND ClaimId = ? AND ClaimYearId = ? AND ClaimStatus != 'Deactivate' AND ClaimStatus != 'Draft' AND FilledBy > 0 GROUP BY ClaimMonth",
                    [$ct->ClaimId, $yearId]
                );

                foreach ($monthData as $md) {
                    $m = (int) $md->ClaimMonth;
                    $total = (float) $md->Total;
                    if ($m >= 1 && $m <= 12) {
                        $monthlyTotals[$m] = $total;
                        $grandTotals[$m] += $total;
                        $claimTotal += $total;
                    }
                }

                $overallGrand += $claimTotal;

                if ($claimTotal > 0) {
                    $monthlyTotalsStr = [];
                    for ($i = 1; $i <= 12; $i++) {
                        $monthlyTotalsStr[(string) $i] = number_format($monthlyTotals[$i], 2, '.', '');
                    }

                    $claimTypeResults[] = [
                        'ClaimId' => (string) $ct->ClaimId,
                        'ClaimName' => (string) $ct->ClaimName,
                        'MonthlyTotals' => $monthlyTotalsStr,
                        'MonthTotal' => number_format($claimTotal, 2, '.', ''),
                    ];
                }
            }

            $grandTotalsStr = [];
            for ($i = 1; $i <= 12; $i++) {
                $grandTotalsStr[(string) $i] = number_format($grandTotals[$i], 2, '.', '');
            }

            return response()->json([
                'success' => true,
                'data' => [
                    'ExpenseType' => [
                        'ClaimTypes' => $claimTypeResults,
                        'MonthlyGrandTotals' => $grandTotalsStr,
                        'OverallGrandTotal' => number_format($overallGrand, 2, '.', ''),
                    ]
                ],
                'error' => null,
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'data' => null, 'error' => $e->getMessage()]);
        }
    }

    private function emptyMonths(): array
    {
        $months = [];
        for ($i = 1; $i <= 12; $i++) {
            $months[(string) $i] = '0.00';
        }
        return $months;
    }

    private function handleTeamMemberAppraiserAdvance(Request $request): JsonResponse
    {
        $controller = new TeamListController();
        return $controller->handleTeamMemberAppraiserAdvance($request);
    }

    private function handleTeamRunningKilometers(Request $request): JsonResponse
    {
        $controller = new TeamController();
        return $controller->teamRunningKm($request);
    }

    private function handleTeamMemberExpenses(Request $request): JsonResponse
    {
        $controller = new TeamController();
        return $controller->teamMemberExpenses($request);
    }

    private function handleTeamMemberExpensesById(Request $request): JsonResponse
    {
        $controller = new TeamController();
        return $controller->teamMemberExpensesById($request);
    }

    private function handleTeamExpensesByIdAndMember(Request $request): JsonResponse
    {
        $controller = new TeamController();
        return $controller->teamExpensesByIdAndMember($request);
    }

    private function handleUpdateExpenseClaimsOkayAll(Request $request): JsonResponse
    {
        $controller = new TeamController();
        return $controller->updateExpenseClaimsOkayAll($request);
    }

    private function handleApprovedClaimsByMonth(Request $request): JsonResponse
    {
        $controller = new TeamController();
        return $controller->approvedClaimsByMonth($request);
    }

    private function handleApprovedClaimsByMem(Request $request): JsonResponse
    {
        $controller = new TeamController();
        return $controller->approvedClaimsByMember($request);
    }

    private function handleApprovedClaimsByMonthMem(Request $request): JsonResponse
    {
        $controller = new TeamController();
        return $controller->approvedClaimsByMonthMember($request);
    }

    private function handleVehicleRunning(Request $request): JsonResponse
    {
        $controller = new ExpenseDetailController();
        return $controller->handleVehicleRunning($request);
    }

    private function handleNotAgree(Request $request): JsonResponse
    {
        $controller = new ExpenseDetailController();
        return $controller->handleNotAgree($request);
    }

    private function handleAgree(Request $request): JsonResponse
    {
        $controller = new ExpenseDetailController();
        return $controller->handleAgree($request);
    }

    private function handleRQList(Request $request): JsonResponse
    {
        $controller = new AdvanceController();
        return $controller->list($request);
    }

    private function handleRQApproverList(Request $request): JsonResponse
    {
        $controller = new AdvanceController();
        return $controller->approverList($request);
    }

    private function handleRQApprover2List(Request $request): JsonResponse
    {
        $controller = new AdvanceController();
        return $controller->approver2List($request);
    }

    private function handleRQCheckRoles(Request $request): JsonResponse
    {
        $controller = new AdvanceController();
        return $controller->checkRoles($request);
    }

    private function handleRQAddAdvance(Request $request): JsonResponse
    {
        $controller = new AdvanceController();
        return $controller->addAdvance($request);
    }

    private function handleRQAction(Request $request): JsonResponse
    {
        $controller = new AdvanceController();
        return $controller->action($request);
    }

    private function handleIosUpdateRequest(Request $request): JsonResponse
    {
        return response()->json(["Code" => "300", "msg" => "Success"]);
    }

    private function handleTeamLastOdo(Request $request): JsonResponse
    {
        $controller = new ExpenseDetailController();
        return $controller->handleTeamLastOdo($request);
    }

    private function handlePendingOdoApprove(Request $request): JsonResponse
    {
        $controller = new OdometerApprovalController();
        return $controller->handlePendingOdoApprove($request);
    }

    private function handleApproveOdoReading(Request $request): JsonResponse
    {
        $controller = new OdometerApprovalController();
        return $controller->handleApproveOdoReading($request);
    }

    private function handleRejectOdoReading(Request $request): JsonResponse
    {
        $controller = new OdometerApprovalController();
        return $controller->handleRejectOdoReading($request);
    }

    private function handleApproveAllOdoReading(Request $request): JsonResponse
    {
        $controller = new OdometerApprovalController();
        return $controller->handleApproveAllOdoReading($request);
    }

    private function handleRejectAllOdoReading(Request $request): JsonResponse
    {
        $controller = new OdometerApprovalController();
        return $controller->handleRejectAllOdoReading($request);
    }

    private function handleApproveOdoFinalSubmit(Request $request): JsonResponse
    {
        $controller = new OdometerApprovalController();
        return $controller->handleApproveOdoFinalSubmit($request);
    }

    /**
     * APP-SESSION-01 (15 Dec 2026): a cheap "is my login still valid?" check for the app's home screen.
     * When another login replaced this device's token every screen got "Invalid Employee!" and the app showed
     * empty lists ("No approved claims", "No open claims") instead of asking the user to log in again.
     */
    private function handleCheckSession(Request $request): JsonResponse
    {
        if ((int) $request->input('empid') <= 0 || (string) $request->input('tokenid', '') === '') {
            return response()->json(['Code' => '100', 'msg' => 'Parameter Missing!']);
        }
        if (! $this->validateToken($request)) {
            return response()->json(['Code' => '100', 'msg' => 'Invalid Employee!']);
        }

        return response()->json(['Code' => '300', 'msg' => 'Session valid']);
    }

    private function handleShowHidePending(Request $request): JsonResponse
    {
        $controller = new ExpenseDetailController();
        return $controller->handleShowHidePending($request);
    }

    private function handleGetDataRunKm(Request $request): JsonResponse
    {
        $controller = new AppVersionController();
        return $controller->getDataRunKm($request);
    }

    private function handleUpdateImageData(Request $request): JsonResponse
    {
        return response()->json(["Code" => "300", "msg" => "Success"]);
    }

    // ─── CLAIM.PHP HANDLERS ──────────────────────────────────────────────────

    private function handleDAUpdate(Request $request): JsonResponse
    {
        $controller = new ClaimActionsController();
        return $controller->handleDAUpdate($request);
    }

    private function handleUploadImgOdoClosing(Request $request): JsonResponse
    {
        $controller = new ClaimActionsController();
        return $controller->handleUploadOdoClosing($request);
    }

    private function handleUploadImgOdoOpening(Request $request): JsonResponse
    {
        $controller = new ClaimActionsController();
        return $controller->handleUploadOdoOpening($request);
    }

    private function handleUploadImg(Request $request): JsonResponse
    {
        $controller = new ClaimActionsController();
        return $controller->handleUploadBill($request);
    }

    private function handleClaimOkay(Request $request): JsonResponse
    {
        $controller = new ClaimActionsController();
        return $controller->handleClaimOkay($request);
    }

    private function handleClaimDeny(Request $request): JsonResponse
    {
        $controller = new ClaimActionsController();
        return $controller->handleClaimDeny($request);
    }

    private function handleClaimDeleted(Request $request): JsonResponse
    {
        $controller = new ClaimActionsController();
        return $controller->handleClaimDeleted($request);
    }

    private function handleClaimOkeyAll(Request $request): JsonResponse
    {
        // Claim_OkeyAll - mark all claims as okay for a month
        $empId = (int) $request->input('empid');
        $yearId = $this->getYearId($request);
        $comId = $this->getComId($request);
        $month = (int) $request->input('month');

        $conn = $this->getExpenseConnection($comId);
        try {
            DB::connection($conn)->statement(
                // EMP-CONFIRM-01: only punched claims (an unpunched bill was marked OK too)
                "UPDATE y{$yearId}_expenseclaims SET FilledOkay=1 WHERE CrBy=? AND ClaimMonth=? AND ClaimYearId=? AND ClaimStatus='Filled' AND FilledOkay=0",
                [$empId, $month, $yearId]
            );
            return response()->json(['Code' => '300', 'msg' => 'All claims marked as okay']);
        } catch (\Exception $e) {
            return response()->json(['Code' => '100', 'msg' => 'Error: ' . $e->getMessage()]);
        }
    }

    /** PROCESS-01: the one month submission (also behind the REST route claims/submit). */
    public function monthSubmit(Request $request): JsonResponse
    {
        return $this->handleClaimSubmit($request);
    }

    private function handleClaimSubmit(Request $request): JsonResponse
    {
        // Claim_Submit - submit claims for a month (matches legacy claim.php logic)
        $empId = (int) $request->input('empid');
        $yearId = $this->getYearId($request);
        $comId = $this->getComId($request);
        $month = (int) $request->input('month');

        $conn = $this->getExpenseConnection($comId);
        \App\Services\Claims\MonthRow::ensure($conn, (int) $yearId, $empId, $month);   // MONTH-ROW-01: the month needs its row to be closed
        try {
            // Audit cut-off: no month submit after the last submission day unless allowed (SubPermission)
            $subPerm = DB::connection($conn)->table("y{$yearId}_monthexpensefinal")->where('EmployeeID', $empId)->where('Month', $month)->where('YearId', $yearId)->value('SubPermission');
            // admin "Backend Submission" (server-to-server relay with the internal key) is allowed late
            $relayKey = (string) config('app.internal_api_key', '');
            $isBackendSubmit = $request->input('backend_submit') == '1' && $relayKey !== ''
                && hash_equals($relayKey, (string) $request->header('X-Xeasy-Internal', ''));
            // RESIGN-FINAL-01 (point 156): a resigned employee's final submission - current / previous month at any time,
            // once only (Finance may return the month; then it is Open again), after confirming it is the final one
            $final = ! $isBackendSubmit && \App\Support\ResignedFinal::applies($conn, (int) $comId, (int) $yearId, $empId, $month);
            $source = $request->input('source') === 'employee_self_submit' ? 'app' : 'web';
            if ($final && DB::connection($conn)->table("y{$yearId}_monthexpensefinal")->where('EmployeeID', $empId)->where('Month', $month)
                ->where('YearId', $yearId)->value('Status') === 'Closed') {
                \App\Support\ResignedFinal::log('refused', $empId, (int) $comId, (int) $yearId, $month, $source, 'submit again after final submission');

                return response()->json(['Code' => '100', 'msg' => \App\Support\ResignedFinal::LOCKED]);
            }
            // SUBMIT-BTN-01: late bills approved through Late Bill Approval count as permission for the month
            $cut = ($final || $isBackendSubmit || \App\Services\ClaimRules\MonthSubmit::lateAllowed($conn, (int) $yearId, $empId, $month, $subPerm)) ? null : \App\Services\ClaimRules\ClaimSubmissionValidator::first(app(\App\Services\ClaimRules\ClaimSubmissionValidator::class)->submissionCutoff((int) $comId, (int) $yearId, (int) $month, $subPerm, $conn));
            if ($cut !== null) {
                return response()->json(['Code' => '100', 'msg' => $cut]);
            }

            // SUBMIT-PENDING-01 (14 Nov 2026, management): the employee may submit the month while some bills are still
            // with the punching team (not punched yet, or denied by the employee and waiting for correction), after a
            // warning: those bills are not part of this claim. The first call answers Code 101 with the warning; the
            // submit goes ahead when it comes back with ack_unpunched=1. (Before: refused until all were punched.)
            if (! $isBackendSubmit && config('claim_process.submit_requires_punched', true)) {
                $pending = DB::connection($conn)->table("y{$yearId}_expenseclaims")
                    ->where('CrBy', $empId)->where('ClaimMonth', $month)->where('ClaimYearId', $yearId)
                    ->where(fn ($q) => $q->where(fn ($q) => $q->whereIn('ClaimStatus', ['Submitted', 'Open', ''])
                        ->where(fn ($q) => $q->whereNull('FilledOkay')->orWhere('FilledOkay', '!=', 2)))
                        ->orWhere(fn ($q) => $q->whereNotIn('ClaimStatus', ['Deactivate', 'Deactivat', 'Draft'])->where('FilledOkay', 2)))
                    ->orderBy('ExpId')->pluck('ExpId')->all();
                // EMP-VERIFY-ALL-01 (tracker #22): bills punched by the team that the employee has not checked (OK & Verify) yet
                $unchecked = DB::connection($conn)->table("y{$yearId}_expenseclaims")
                    ->where('CrBy', $empId)->where('ClaimMonth', $month)->where('ClaimYearId', $yearId)
                    ->where('ClaimStatus', 'Filled')->where(fn ($q) => $q->whereNull('FilledOkay')->orWhere('FilledOkay', 0))
                    ->where('ClaimId', '!=', 7)->whereColumn('FilledBy', '!=', 'CrBy')
                    ->orderBy('ExpId')->pluck('ExpId')->all();
                $ids = fn (array $a) => 'Exp Id '.implode(', ', array_slice($a, 0, 8)).(count($a) > 8 ? ' ...' : '');
                if (($pending || $unchecked || $final) && (string) $request->input('ack_unpunched') !== '1') {
                    $parts = $final ? [\App\Support\ResignedFinal::CONFIRM] : [];
                    if ($pending) {
                        $parts[] = 'Some of your uploaded bills are still pending for data punching. The claim amount will not include bills that are pending for punching. If you proceed with submission, these bills will not be considered in the current claim. ('.count($pending).' bill(s): '.$ids($pending).')';
                    }
                    if ($unchecked) {
                        $parts[] = count($unchecked).' punched bill(s) have not been checked by you yet (Pending: OK & Confirm or Deny): '.$ids($unchecked).'. If you proceed, they will be submitted as punched.';
                    }

                    if ($final) {
                        \App\Support\ResignedFinal::log('confirm_shown', $empId, (int) $comId, (int) $yearId, $month, $source);
                    }

                    return response()->json(['Code' => '101', 'needs_ack' => 'unpunched', 'final' => $final, 'pending_count' => count($pending),
                        'pending_exp_ids' => array_slice($pending, 0, 50), 'unchecked_count' => count($unchecked),
                        'unchecked_exp_ids' => array_slice($unchecked, 0, 50), 'msg' => implode(' ', $parts)]);
                }
                if ($unchecked) {
                    \Illuminate\Support\Facades\Log::info('Month submitted with punched bills not checked by the employee', ['emp' => $empId, 'month' => $month, 'year' => $yearId, 'company' => $comId, 'exp_ids' => $unchecked]);
                }
                if ($pending) {
                    \Illuminate\Support\Facades\Log::info('Month submitted with bills pending punching', ['emp' => $empId, 'month' => $month, 'year' => $yearId, 'company' => $comId, 'exp_ids' => $pending]);
                }
            }

            // RESIGN-FINAL-01: the confirmation also when the punched-bills check is switched off
            if ($final && (string) $request->input('ack_unpunched') !== '1') {
                \App\Support\ResignedFinal::log('confirm_shown', $empId, (int) $comId, (int) $yearId, $month, $source);

                return response()->json(['Code' => '101', 'needs_ack' => 'unpunched', 'final' => true, 'pending_count' => 0, 'unchecked_count' => 0,
                    'msg' => \App\Support\ResignedFinal::CONFIRM]);
            }

            $closingMonth = $month;
            $openingMonth = ($closingMonth == 12) ? 1 : $closingMonth + 1;

            // ODO-DUP-01: the same odometer trip saved twice is dropped before the month is totalled
            if (config('odo_duplicates.on_submit', true)) {
                app(\App\Services\Claims\DuplicateOdometer::class)->resolve($conn, (int) $yearId, (int) $empId, (int) $closingMonth, true, 'month_submit');
            }

            // 1. Update claims: mark as verified/approved with amounts (matches legacy behavior)
            DB::connection($conn)->statement(
                "UPDATE y{$yearId}_expenseclaims 
                SET FilledOkay=1, ClaimAtStep=3, VerifyTAmt=FilledTAmt, c_verify='Y', ApprTAmt=FilledTAmt, FinancedTAmt=FilledTAmt 
                WHERE CrBy=? AND ClaimMonth=? AND ClaimYearId=? AND ClaimStatus='Filled' 
                AND FilledOkay != 2 
                AND ((ClaimId = 7 AND IFNULL(App_Odometer,'') NOT IN ('N','R')) OR (ClaimId != 7)) 
                AND (Backdate_Odometer_Status IS NULL OR Backdate_Odometer_Status = 'A')",
                [$empId, $closingMonth, $yearId]
            );
            // E2E-AV-01 (15 Nov 2026): a bill the auto-verifier already marked Verified while the month was open is part of
            // the month too; it is confirmed here (its verified amount is kept), or it would drop out of the totals below.
            DB::connection($conn)->statement(
                "UPDATE y{$yearId}_expenseclaims SET FilledOkay=1, c_verify='Y'
                WHERE CrBy=? AND ClaimMonth=? AND ClaimYearId=? AND ClaimStatus='Verified' AND IFNULL(FilledOkay,0)=0
                AND ((ClaimId = 7 AND IFNULL(App_Odometer,'') NOT IN ('N','R')) OR (ClaimId != 7))
                AND (Backdate_Odometer_Status IS NULL OR Backdate_Odometer_Status = 'A')",
                [$empId, $closingMonth, $yearId]
            );

            // 2. Calculate totals
            $totals = DB::connection($conn)->select(
                "SELECT COUNT(*) as TotClaim, COALESCE(SUM(FilledTAmt), 0) as FilledAmt 
                FROM y{$yearId}_expenseclaims 
                WHERE ClaimYearId=? AND CrBy=? AND ClaimMonth=? AND FilledOkay=1 
                AND ClaimStatus!='Deactivate' AND ClaimStatus!='Draft' AND FilledBy>0 
                AND ((ClaimId = 7 AND IFNULL(App_Odometer,'') NOT IN ('N','R')) OR (ClaimId != 7)) 
                AND (Backdate_Odometer_Status IS NULL OR Backdate_Odometer_Status = 'A')",
                [$yearId, $empId, $closingMonth]
            );
            $totalClaim = !empty($totals) ? ($totals[0]->TotClaim ?? 0) : 0;
            $filledAmt = !empty($totals) ? ($totals[0]->FilledAmt ?? 0) : 0;

            // 3. Update monthexpensefinal
            DB::connection($conn)->statement(
                "UPDATE y{$yearId}_monthexpensefinal SET Status='Closed', Odo_Approve_Final_Submit='Y', DateOfSubmit=?, Total_Claim=?, Claim_Amount=? WHERE EmployeeID=? AND Month=? AND YearId=?",
                [date('Y-m-d'), $totalClaim, $filledAmt, $empId, $closingMonth, $yearId]
            );

            // 4. Update expenseclaimsdetails VerifierEditAmount = Amount
            $expIds = DB::connection($conn)->select(
                "SELECT ExpId FROM y{$yearId}_expenseclaims WHERE CrBy=? AND ClaimMonth=? AND ClaimYearId=? AND ClaimStatus='Filled' AND ((ClaimId = 7 AND IFNULL(App_Odometer,'') NOT IN ('N','R')) OR (ClaimId != 7)) AND (Backdate_Odometer_Status IS NULL OR Backdate_Odometer_Status = 'A')",
                [$empId, $closingMonth, $yearId]
            );
            foreach ($expIds as $row) {
                DB::connection($conn)->statement(
                    "UPDATE y{$yearId}_expenseclaimsdetails SET VerifierEditAmount=Amount WHERE ExpId=?",
                    [$row->ExpId]
                );
            }

            // 5. Create next month's Open record if not exists (skip if month 4 = start of FY)
            if ($openingMonth != 4) {
                $monthExists = DB::connection($conn)->select(
                    "SELECT * FROM y{$yearId}_monthexpensefinal WHERE EmployeeID=? AND Month=? AND YearId=?",
                    [$empId, $openingMonth, $yearId]
                );
                if (empty($monthExists)) {
                    DB::connection($conn)->statement(
                        "INSERT IGNORE INTO y{$yearId}_monthexpensefinal (EmployeeID, Month, YearId, Status, Crdate) VALUES (?, ?, ?, 'Open', ?)",
                        [$empId, $openingMonth, $yearId, date('Y-m-d')]
                    );
                }
            }

            // FNF-MAIL-01 (28 Nov 2026, testing point 48): a leaving employee's month - the manager is told at once (F&F)
            \App\Services\Fnf\FnfSubmitNotifier::notify((int) $comId, (int) $yearId, (int) $empId, (int) $closingMonth, (float) $filledAmt);

            if ($final) {
                if ($why = \App\Support\ResignedFinal::exceptionNote($conn, (int) $comId, (int) $yearId, $closingMonth, $subPerm)) {
                    \App\Support\ResignedFinal::log('exception', $empId, (int) $comId, (int) $yearId, $closingMonth, $source, $why);
                }
                \App\Support\ResignedFinal::log('final_submitted', $empId, (int) $comId, (int) $yearId, $closingMonth, $source, "{$totalClaim} claims, Rs {$filledAmt}");

                return response()->json(['Code' => '300', 'final' => true, 'msg' => 'Final expense claim for the month submitted successfully. No further changes can be made by you.']);
            }

            return response()->json(['Code' => '300', 'msg' => 'Month claim submitted successfully']);
        } catch (\Exception $e) {
            return response()->json(['Code' => '100', 'msg' => 'Error: ' . $e->getMessage()]);
        }
    }

    private function handleCourierSubmit(Request $request): JsonResponse
    {
        $empId = (int) $request->input('empid');
        $yearId = $this->getYearId($request);
        $comId = $this->getComId($request);
        $month = (int) $request->input('month', $request->input('Month'));
        $postDate = $request->input('PostDate', '');
        $docNo = $request->input('DocateNo', '');
        $agency = $request->input('Agency', '');

        // UAT E-04: claim.php Courier_Submit and the common.php aliases (Courier_Submit /
        // UpdateCourierDetails) write only with the employee's own app token, the same check as
        // the REST courier-submit (ClaimController::courierSubmit) and the other claim writes.
        if ($empId <= 0 || $yearId <= 0 || $comId <= 0 || $month <= 0) {
            return response()->json(['Code' => '100', 'msg' => 'Parameter Missing!']);
        }
        if (! $this->validateToken($request)) {
            return response()->json(['Code' => '100', 'msg' => 'Invalid Employee!']);
        }

        $conn = $this->getExpenseConnection($comId);

        // Tracker #20: actual dispatch date only (valid, not future, not before the claim month).
        $dateError = ClaimSubmissionValidator::first(app(ClaimSubmissionValidator::class)->courierDateForMonth($postDate, $empId, $month, $yearId, $conn));
        if ($dateError !== null) {
            return response()->json(['Code' => '100', 'msg' => $dateError]);
        }
        $postDate = ClaimSubmissionValidator::parseDate($postDate) ?? $postDate;

        try {
            DB::connection($conn)->statement(
                "UPDATE y{$yearId}_monthexpensefinal SET PostDate=?, DocateNo=?, Agency=? WHERE EmployeeID=? AND Month=? AND YearId=?",
                [$postDate, $docNo, $agency, $empId, $month, $yearId]
            );
            return response()->json(['Code' => '300', 'msg' => 'Data Updated successfully']);
        } catch (\Exception $e) {
            return response()->json(['Code' => '100', 'msg' => 'Error: ' . $e->getMessage()]);
        }
    }

    private function handleClaimApproved(Request $request): JsonResponse
    {
        $controller = new ClaimActionsController();
        return $controller->handleClaimApproved($request);
    }

    private function handleReportingClaimSubmit(Request $request): JsonResponse
    {
        $controller = new ClaimActionsController();
        return $controller->handleReportingClaimSubmit($request);
    }

    private function handleUploadBill(Request $request): JsonResponse
    {
        $controller = new ClaimActionsController();
        return $controller->handleUploadBill($request);
    }

    private function handleCheckRate(Request $request): JsonResponse
    {
        $controller = new ClaimController();
        return $controller->checkRate($request);
    }
}
