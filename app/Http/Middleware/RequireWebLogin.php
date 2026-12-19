<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Login check for every route in the web group (audit fix SEC-01).
 *
 * Many web routes (Bill-to-Company, resigned-employee reminder, approver, claims, open-month,
 * payment-verification, reports, print) were defined outside the 'auth' group, so they
 * answered without logging in. This middleware closes them all; only the paths below stay public.
 * cron/* stays reachable without a session only with ?key=<CRON_KEY> (from .env).
 */
class RequireWebLogin
{
    /** Paths that must work before login. */
    private const PUBLIC_PATHS = [
        '/', 'login', 'xeasy_login', 'logout', 'up', 'sanctum/csrf-cookie', 'privacy',
        // BTC-READER-01: the invoice-reading service fetches a stored invoice here; the route itself requires a valid
        // 15-minute signature (middleware 'signed') and an encrypted path under btc/
    ];

    /** Path prefixes that must work before login (framework / static). */
    private const PUBLIC_PREFIXES = [
        'storage/', '_debugbar/',
        // BOARDING-01: vendor boarding-pass portal; the random link (stored hashed, expiring, revocable) is the credential
        // BTC-READER-01: the invoice-reading service fetches a stored invoice here; the route itself requires a valid
        // 15-minute signature (middleware 'signed') and an encrypted path under btc/
        'btc/reader-file/',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if (Auth::guard('web')->check()) {
            // SESSION-HALF-01 (19 Dec 2026): signed in by the 'remember me' cookie after the session expired, the user
            // is known but the login's session values (company, year, role, employee details) are missing - pages
            // then read the wrong database ('y_expenseclaims', 'xeasy.hrm_employee') and showed 'Database update
            // needed' or 'Server Error'. Such a half session is ended and the user signs in again normally.
            if (! $request->session()->has('company_id') || ! $request->session()->has('year_id') || ! $request->session()->has('authenticated')) {
                $path0 = trim($request->path(), '/');
                if (! in_array($path0 === '' ? '/' : $path0, ['login', 'xeasy_login', 'logout'], true)) {
                    \Illuminate\Support\Facades\Log::info('SESSION-HALF-01: session without company / year - signed out to sign in again', ['user' => Auth::id(), 'path' => $path0]);
                    Auth::guard('web')->logout();
                    $request->session()->invalidate();
                    $request->session()->regenerateToken();
                    if ($request->expectsJson() || $request->ajax()) {
                        return response()->json(['success' => false, 'message' => 'Your session has expired. Please sign in again.'], 401);
                    }

                    return redirect()->guest(url('/login'))->with('error', 'Your session has expired. Please sign in again.');
                }
            }

            return $next($request);
        }

        $path = trim($request->path(), '/');
        $path = $path === '' ? '/' : $path;

        if (in_array($path, self::PUBLIC_PATHS, true)) {
            return $next($request);
        }
        foreach (self::PUBLIC_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return $next($request);
            }
        }

        if (str_starts_with($path, 'cron/')) {
            $key = (string) config('app.cron_key', '');
            $given = (string) $request->query('key', '');
            if ($key !== '' && $given !== '' && hash_equals($key, $given)) {
                return $next($request);
            }
            return response()->json(['success' => false, 'message' => 'Not allowed'], 403);
        }

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['success' => false, 'message' => 'Login required'], 401);
        }

        return redirect()->guest(url('/login'));
    }
}
