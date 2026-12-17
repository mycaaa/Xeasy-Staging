<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            Route::middleware('web')->group(base_path('routes/backend.php'));
            // Audit fix SEC-01: api.php and advance.php need a web session, a mobile app
            // token or the internal API key (App\Http\Middleware\ApiAuthenticate).
            $apiLogin = [
                \Illuminate\Cookie\Middleware\EncryptCookies::class,
                \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
                \Illuminate\Session\Middleware\StartSession::class,
                \App\Http\Middleware\UnifiedApiResponse::class, // LV-U03: one envelope on request (X-Xeasy-Response: v2); before the login check so 401s are wrapped too
                \App\Http\Middleware\ApiAuthenticate::class,
            ];
            // BTC-V2 (19 Nov 2026): the Nova invoice feed (btc/nova/invoices) is removed - invoices are uploaded in Xeasy
            Route::middleware(array_merge(['api'], $apiLogin))
                ->prefix('api')
                ->group(base_path('routes/api.php'));

            // Advance routes (were fully public before SEC-01)
            Route::middleware(array_merge([\Illuminate\Http\Middleware\HandleCors::class], $apiLogin))
                ->prefix('api')->group(base_path('routes/advance.php'));
            
            // Mobile API routes (legacy API migration)
            // These serve under /api/ to match Flutter app's Config.MainUrl
            // LV-S04: login check (app token / session / internal key); acting employee = token's
            Route::middleware(['api', \App\Http\Middleware\UnifiedApiResponse::class, \App\Http\Middleware\LegacyZeroDates::class, \Illuminate\Cookie\Middleware\EncryptCookies::class, \App\Http\Middleware\StartSessionIfCookie::class, \App\Http\Middleware\MobileApiAuthenticate::class])
                ->prefix('api')
                ->group(base_path('routes/mobile-api.php'));
            
            // Debug routes (remove in production)
            if (app()->environment(['local', 'development'])) {
                include base_path('routes/debug.php');
            }
        }
    )
    ->withMiddleware(function (Middleware $middleware) {
        // LV-S08 / S-03: year, employee and claim ids must be numbers on every route
        $middleware->append(\App\Http\Middleware\ValidateIdInput::class);
        // PERF-10: Server-Timing header and the slow-request log (php artisan perf:slow-pages)
        $middleware->prepend(\App\Http\Middleware\MeasureRequestTime::class);
        // Enable CORS for API routes
        $middleware->api(prepend: [
            \Illuminate\Http\Middleware\HandleCors::class,
        ]);
        
        $middleware->alias([
            'role' => \Spatie\Permission\Middleware\RoleMiddleware::class,
            'permission' => \Spatie\Permission\Middleware\PermissionMiddleware::class,
            'role_or_permission' => \Spatie\Permission\Middleware\RoleOrPermissionMiddleware::class,
            'database.connection' => \App\Http\Middleware\SetDatabaseConnection::class,
            'cors' => \App\Http\Middleware\CorsMiddleware::class,
            'report.access' => \App\Http\Middleware\ReportAccessMiddleware::class,
        ]);
        
        // Add the database connection middleware to web group
        $middleware->web(append: [
            \App\Http\Middleware\PreventBackHistory::class,
            \App\Http\Middleware\SetDatabaseConnection::class,
            \App\Http\Middleware\LogActivity::class,
            // Audit fix SEC-01: every web route needs login except the public list in the class
            \App\Http\Middleware\RequireWebLogin::class,
            // SEC-02: permission by path for admin screens that only had the login check
            \App\Http\Middleware\EnforceRouteAccess::class,
            // SEC-03: record-level check (own / reporting chain / staff) on employee and claim ids
            \App\Http\Middleware\EnforceRecordAccess::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // DB-SETUP-01 (16 Nov 2026): a table or column the code needs is missing on this server (its database
        // changes were not run). Say so - and where a Super Admin fixes it - instead of a bare "Server Error".
        // The error is still written to the log.
        $exceptions->render(function (\Illuminate\Database\QueryException $e, \Illuminate\Http\Request $request) {
            $state = (string) ($e->errorInfo[0] ?? $e->getCode());
            if (! in_array($state, ['42S02', '42S22'], true)) {
                return null;
            }
            $msg = 'This page needs a database update that has not been run on this server yet. '
                .'A Super Admin can run it from Admin > Database setup (/admin/db-setup).';
            if ($request->expectsJson() || $request->ajax() || $request->is('api/*')) {
                return response()->json(['success' => false, 'message' => $msg, 'msg' => $msg, 'Code' => '100'], 503);
            }

            return response()->view('errors.db-setup', ['message' => $msg], 503);
        });
    })
    ->withSchedule(function (Schedule $schedule) {
        // Close expired months on 15th of every month at midnight
        $schedule->command('claims:close-expired-months --months=3')
            ->monthlyOn(15, '00:00')
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/close-expired-months.log'));

        // REQ-001: Imprest Automation — runs every Monday morning
        $schedule->command('imprest:automate')
            ->weeklyOn(1, '09:00')
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/imprest-automation.log'));

        // REQ-005 & REQ-006: Transfer Notifications — runs daily at 8am
        $schedule->command('notifications:transfer')
            ->dailyAt('08:00')
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/transfer-notifications.log'));

        // SPEED-01 (17 Dec 2026): Finance & Forensics board prepared in the background for VNR and VVNR
        $schedule->call(function () {
            foreach ([1, 11] as $co) {
                try {
                    (new \App\Services\ClaimScore\FinanceForensics($co))->warm();
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning("Finance & Forensics warm-up company {$co}: ".$e->getMessage());
                }
            }
        })->name('finance-forensics-warm')->everyThirtyMinutes()->withoutOverlapping(60);

        // Automated Claim Verification.
        // AUTO-VERIFY-OFF-01 (17 Dec 2026, testing points 124/125): when the scheduler was switched on at go-live (16 Dec) this
        // hourly job began marking claims Verified with "Standard compliant expense item (auto generated)" - 6,772 VNR
        // claims in a day, without a verifier, and its caps sent deduction mails for unsubmitted months. It no longer runs
        // on its own; it runs only when CLAIM_RULES_AUTO_VERIFY_SCHEDULED=true is set on purpose.
        if (config('claim_rules.auto_verify_scheduled', false)) {
            $schedule->command('claims:auto-verify')
                ->hourly()
                ->withoutOverlapping()
                ->appendOutputTo(storage_path('logs/auto-verify-claims.log'));
        }

        // ODO-DUP-01: drop odometer claims saved twice for the same trip (unpaid months only)
        // RET-01: archive copy of years that became archived (1st of each month)
        foreach ([1, 11] as $co) {
            $schedule->command("records:archive --company={$co} --apply")->monthlyOn(1, '02:30')->withoutOverlapping()
                ->appendOutputTo(storage_path('logs/records-archive.log'));
        }
        // VEH-RATE-REPORT-01: Monday mail to HR
        // BTC-VENDOR-CORE-01 (20 Nov 2026): BTC vendor list from the core application, daily
        $schedule->command('btc:vendors-sync')->dailyAt('06:10')->timezone('Asia/Kolkata')->withoutOverlapping()->runInBackground();
        // BTC-MATRIX-01 (20 Nov 2026): payments recorded by Treasury sent to Matrix (does nothing while switched off)
        $schedule->command('btc:matrix-verify')->everyThirtyMinutes()->withoutOverlapping()->runInBackground();
        // BTC-READER-03 (24 Nov 2026): bills the reader could not read are read again (3 tries)
        $schedule->command('btc:reread-failed')->everyThirtyMinutes()->withoutOverlapping()->runInBackground();
        $schedule->command('reports:vehicle-rate-gaps --company=1')->weeklyOn(1, '08:40')->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/vehicle-rate-gaps.log'));
        // M-08: punch-to-claim mover (replaces the old extract-data.php cron)
        foreach ([1, 3, 11] as $co) {   // 11 Dec 2026 (point 86): Nursery too
            $schedule->command("punch:run-queue --company={$co}")->everyTenMinutes()->withoutOverlapping()
                ->appendOutputTo(storage_path('logs/punch-queue.log'));
        }
        // VEH-RATE-ALERT-01: zero vehicle rate mail to HR, every 3 days until the rate is entered
        if (config('claim_rules.vehicle_rate_alert.enabled', true)) {
            foreach ([1, 11] as $co) {
                $schedule->command("vehicle-rates:alert --company={$co}")->dailyAt('09:20')->timezone('Asia/Kolkata')->withoutOverlapping()
                    ->appendOutputTo(storage_path('logs/vehicle-rate-alerts.log'));
            }
        }
        // M-06: claim stage ratings with the rated person, nightly for the year so far
        foreach ([1, 11] as $co) {
            $schedule->command("claims:rate --company={$co}")->dailyAt('04:10')->withoutOverlapping()
                ->appendOutputTo(storage_path('logs/claim-rating.log'));
        }
        // CLAIM-SCORE-01: monthly claim scores, after the stage ratings
        foreach ([1, 11] as $co) {
            $schedule->command("claims:score --company={$co}")->dailyAt('04:40')->withoutOverlapping()
                ->appendOutputTo(storage_path('logs/claim-score.log'));

        }
        // BTC-NOTIFY-01 (17 Nov 2026): overdue BTC stages, daily (does nothing while BTC mails are off)
        $schedule->command('btc:escalate')->dailyAt('09:35')->withoutOverlapping();
        // D-07: activity_log rows older than 180 days go to monthly compressed files (kept 8 years)
        $schedule->command('logs:archive-activity --apply')->monthlyOn(2, '03:00')->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/archive-activity.log'));
        // D-03: nightly orphan-row check (report only)
        $schedule->command('data:orphan-check --company=1')->dailyAt('03:30')->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/orphan-check.log'));
        // D-01: keep only the last 4 digits of bank account numbers once matched
        $schedule->command('payments:mask-bank-data --apply')->dailyAt('02:10')->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/mask-bank-data.log'));
        // LV-C06: advance payment batches follow their lines (Completed when all are paid)
        $schedule->call(fn () => \App\Services\Payments\PaymentBatches::refreshAll())->dailyAt('02:15')->name('payment-batches-refresh')->withoutOverlapping();
        // FF-01: separated employees' unpaid months go on F&F hold
        foreach ([1, 11] as $co) {
            $schedule->command("payments:separation-hold --company={$co}")
                ->dailyAt('01:55')
                ->withoutOverlapping()
                ->appendOutputTo(storage_path('logs/separation-hold.log'));
        }
        if (config('odo_duplicates.daily_sweep', true)) {
            foreach ([1, 11] as $co) {
                $schedule->command("odo:duplicates --company={$co} --apply")
                    ->dailyAt('01:40')
                    ->withoutOverlapping()
                    ->appendOutputTo(storage_path('logs/odo-duplicates.log'));
            }
        }

        // Matrix Payment Updates Sync — runs every 5 minutes (SCHEDULE_MATRIX_SYNC=false turns it off,
        // e.g. on a test server that cannot reach Matrix)
        if (config('app.schedule_matrix_sync', true)) {
            $schedule->command('matrix:sync-updates')
                ->everyFiveMinutes()
                ->withoutOverlapping()
                ->appendOutputTo(storage_path('logs/matrix-sync.log'));
        }

        // Tracker #3: daily courier-details reminder from the day after submission
        if (config('xeasy_notifications.courier_reminder.enabled', true)) {
            $schedule->command('notifications:courier-reminder')
                ->dailyAt((string) config('xeasy_notifications.courier_reminder.time', '10:15'))
                ->timezone('Asia/Kolkata')
                ->withoutOverlapping()
                ->appendOutputTo(storage_path('logs/courier-reminders.log'));
        }

        // APPR-REM-01: reporting-manager approval reminder, 3 days after submission, every 3 days
        if (config('xeasy_notifications.approval_reminder.enabled', true)) {
            $schedule->command('notifications:approval-reminder')
                ->dailyAt((string) config('xeasy_notifications.approval_reminder.time', '10:35'))
                ->timezone('Asia/Kolkata')
                ->withoutOverlapping()
                ->appendOutputTo(storage_path('logs/approval-reminders.log'));
        }

        // VVNR-HIER-01: monthly hierarchy-wise summary for the previous month (VVNR)
        if (config('xeasy_notifications.vvnr_hierarchy_summary.enabled', true)) {
            $schedule->command('notifications:vvnr-hierarchy-summary')
                ->monthlyOn((int) config('xeasy_notifications.vvnr_hierarchy_summary.day', 10), (string) config('xeasy_notifications.vvnr_hierarchy_summary.time', '10:50'))
                ->timezone('Asia/Kolkata')
                ->withoutOverlapping()
                ->appendOutputTo(storage_path('logs/vvnr-hierarchy-summary.log'));
        }

        // ODO-BD-01: late-entered running-km claims (entry date - odometer date > allowed days) wait for back-date approval
        $schedule->command('odometer:flag-backdated')
            ->hourlyAt(20)
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/odometer-backdate.log'));

        // ODO-AUTO-01 (point 65): in-time, clean running-km entries are punched by the system; late ones wait for Punch All
        $schedule->command('odometer:auto-punch')
            ->everyTenMinutes()
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/odometer-auto-punch.log'));

        // Tracker #29: employee mails for deductions, month status and payment
        if (config('xeasy_notifications.employee.enabled', true)) {
            $schedule->command('notifications:employee-claim-updates')
                ->cron((string) config('xeasy_notifications.employee.cron', '7 * * * *'))
                ->timezone('Asia/Kolkata')
                ->withoutOverlapping()
                ->appendOutputTo(storage_path('logs/employee-claim-notifications.log'));
        }

        // SCHED-01: queued mails/jobs (QUEUE_CONNECTION=database) are processed by the scheduler
        // itself, so one cron line runs everything. A long-running worker (supervisor/systemd)
        // can replace this: set SCHEDULE_QUEUE_WORKER=false.
        if (config('app.schedule_queue_worker', true)) {
            $schedule->command('queue:work --stop-when-empty --max-time=50 --tries=3 --sleep=1')
                ->everyMinute()
                ->withoutOverlapping(10)
                ->appendOutputTo(storage_path('logs/queue-worker.log'));
        }

        // SCHED-01: heartbeat, so a stopped scheduler can be noticed (cache key scheduler:last_run)
        $schedule->call(function () {
            \Illuminate\Support\Facades\Cache::put('scheduler:last_run', now()->toDateTimeString(), now()->addDays(7));
        })->everyMinute()->name('scheduler-heartbeat')->withoutOverlapping();

        // Resigned Employees Final Submission Reminder — runs daily at 9am
        $schedule->command('notifications:resigned-submission')
            ->dailyAt('09:00')
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/resigned-submission-reminders.log'));
    })
    ->create();
