<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * PHOTO-01 (14 Nov 2026): employee photos are kept per company (Employee_Image/<company>/<code>.jpg) and employee
 * codes repeat across companies (VNR 1204 and VVNR 1204 are different people). The photo folder must be the
 * company the employee belongs to in HR, not the company someone signed in to - signing in to VVNR showed the
 * VVNR employee with the same code.
 */
class EmployeePhoto
{
    public static function url(?string $empCode, ?int $hrCompanyId): string
    {
        $code = trim((string) $empCode);
        if ($code === '') {
            return asset('custom/no_user.png');
        }

        $company = (int) $hrCompanyId ?: 1;
        // PHOTO-SIGN-01 (point 150): HRIMS keeps /file-view behind its own login since its audit fix M-09, so the photo is
        // fetched through HRIMS's signed photo link: sig = HMAC-SHA256("photo|<company>|<code>", shared key). The key
        // never appears in the link.
        $signed = (string) config('app.employee_photo_signed_url');
        $key = (string) config('app.employee_photo_key');
        if ($signed !== '' && $key !== '') {
            return $signed.'?'.http_build_query(['cid' => $company, 'ec' => $code, 'sig' => hash_hmac('sha256', "photo|{$company}|{$code}", $key)]);
        }

        // PHOTO-SELF-01 (19 Dec 2026): otherwise Xeasy serves the photo itself from the HR photo store, through a link
        // signed with its own app key (signed over the path, so http / https or host spelling cannot break it)
        if ((string) config('app.employee_photo_bucket') !== '' && preg_match('/^[A-Za-z0-9_-]{1,20}$/', $code)) {
            try {
                return url(\Illuminate\Support\Facades\URL::signedRoute('employee.photo', ['cid' => $company, 'ec' => $code], null, false));
            } catch (\Throwable $e) {
                // route not loaded (very old cache): fall back to the old address
            }
        }

        return config('app.employee_photo_base').'/'.$company.'/'.rawurlencode($code).'.jpg';
    }

    /** HR company of an employee (hrm_employee.CompanyId), null when unknown. */
    public static function hrCompany(int $employeeId): ?int
    {
        if ($employeeId <= 0) {
            return null;
        }
        try {
            $c = DB::connection('hrims')->table('hrm_employee')->where('EmployeeID', $employeeId)->value('CompanyId');

            return $c ? (int) $c : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Photo of the signed-in person (looked up once per session). */
    public static function forSession(): string
    {
        if (session('is_guest')) {
            return session('profile_img') ?: asset('assets/images/users/avatar-1.jpg');
        }
        $url = session('profile_img_v2');
        // PHOTO-SELF-01: a session from before 19 Dec still holds the old HRIMS address (blank since HRIMS's M-09) - make it again
        if ($url && ! str_contains((string) $url, '/employee-photo/') && (! str_contains((string) $url, 'no_user.png') || trim((string) session('emp_code')) !== '')) {
            $url = null;
        }
        if (! $url) {
            $company = self::hrCompany((int) session('employee_id')) ?? (int) session('company_id', 1);
            $url = self::url((string) session('emp_code'), $company);
            session(['profile_img_v2' => $url, 'profile_img' => $url]);
        }

        return $url;
    }
}
