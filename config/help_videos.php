<?php

/*
 * HELP-01 (testing point 127, 17 Dec 2026): Xeasy help & training videos.
 *
 * One short video per task, grouped by role. Page: /help-videos. Each video plays from public/help-media/{id}.mp4 (poster {id}.jpg);
 * the files are uploaded to the server separately (not kept in git). A video whose file is not there yet is listed
 * as "coming soon".
 *
 *  screens    - paths (no leading slash) where the video is offered by the Help button; a path matches the page and
 *               everything under it (e.g. 'verify-pending' also matches 'verify-pending/123')
 *  permission - who sees it in the library and on the Help button: null = everyone; otherwise any one of the listed
 *               permissions (the same ones the screen's menu item needs). Super Admin sees all.
 *  platform   - web or app
 */
return [
    'path' => 'help-library',   // the library page
    'files' => 'help-media',   // folder under public/ holding {id}.mp4 / {id}.jpg / {id}.json (not a page path: a folder named like the page hides the page)

    'roles' => [
        'employee' => ['title' => 'Employee', 'icon' => 'ri-user-line', 'intro' => 'Upload bills, odometer, submit the month, advances and your Claim Score.'],
        'approver' => ['title' => 'Approver', 'icon' => 'ri-checkbox-circle-line', 'intro' => 'Approve or return the claims of the people who report to you.'],
        'punching' => ['title' => 'Data Punching', 'icon' => 'ri-keyboard-line', 'intro' => 'Punch the details of uploaded bills and odometer readings.'],
        'verifier' => ['title' => 'Verifier', 'icon' => 'ri-shield-check-line', 'intro' => 'Check claims against bills and policy, verify, cut or return.'],
        'finance' => ['title' => 'Finance', 'icon' => 'ri-money-rupee-circle-line', 'intro' => 'Process payments, advances, F&F clearance and payment files.'],
        'treasury' => ['title' => 'Treasury', 'icon' => 'ri-bank-line', 'intro' => 'Release instructed expense, advance and Bill To Company payments.'],
        'admin' => ['title' => 'Admin', 'icon' => 'ri-settings-3-line', 'intro' => 'Users, roles, open months, claim types, mails and reports.'],
    ],

    'videos' => [
        // ---- Employee (web) ----
        ['id' => 'emp-01-my-claims-upload', 'role' => 'employee', 'platform' => 'web', 'title' => 'Upload a bill on My Claims',
            'summary' => 'Choose the claim type, attach the bill photo or PDF, check the preview and upload.', 'screens' => ['new-claim'], 'permission' => null],
        ['id' => 'emp-02-claim-status', 'role' => 'employee', 'platform' => 'web', 'title' => 'Check claim status, returned claims and changes',
            'summary' => 'See where each claim is, why a claim was returned or cut, and correct it.', 'screens' => ['new-claim', 'claimant'], 'permission' => null],
        ['id' => 'emp-03-submit-month', 'role' => 'employee', 'platform' => 'web', 'title' => 'Submit the month',
            'summary' => 'Check the month\'s claims and totals, then submit the month for verification.', 'screens' => ['claimant', 'new-claim'], 'permission' => null],
        ['id' => 'emp-04-advance-request', 'role' => 'employee', 'platform' => 'web', 'title' => 'Ask for an advance',
            'summary' => 'Raise an advance request, follow its approval and see how it is adjusted.', 'screens' => ['advance-requests'], 'permission' => null],
        ['id' => 'emp-05-claim-score', 'role' => 'employee', 'platform' => 'web', 'title' => 'My Claim Score',
            'summary' => 'What your score means, the month and All months view, and how to improve it.', 'screens' => ['claim-score'], 'permission' => null],
        ['id' => 'emp-06-btc-request', 'role' => 'employee', 'platform' => 'web', 'title' => 'Bill To Company - book travel through the company',
            'summary' => 'Raise a Bill To Company request and find your boarding pass.', 'screens' => ['btc', 'btc/boarding-passes'], 'permission' => null],

        // ---- Employee (app) ----
        ['id' => 'app-01-login-home', 'role' => 'employee', 'platform' => 'app', 'title' => 'App: log in and the home screen',
            'summary' => 'Log in to the Xeasy app and find your way around the home screen.', 'screens' => [], 'permission' => null],
        ['id' => 'app-02-upload-bill', 'role' => 'employee', 'platform' => 'app', 'title' => 'App: upload a bill with the camera',
            'summary' => 'Take a photo of the bill, check what was read from it, and upload.', 'screens' => [], 'permission' => null],
        ['id' => 'app-03-odometer', 'role' => 'employee', 'platform' => 'app', 'title' => 'App: start and end odometer',
            'summary' => 'Record the start and end odometer reading for running km.', 'screens' => [], 'permission' => null],
        ['id' => 'app-04-submit-month', 'role' => 'employee', 'platform' => 'app', 'title' => 'App: submit the month',
            'summary' => 'Check the month and submit it from the app.', 'screens' => [], 'permission' => null],

        // ---- Approver ----
        ['id' => 'apr-01-approve-claims', 'role' => 'approver', 'platform' => 'web', 'title' => 'Approve or return your team\'s claims',
            'summary' => 'Open a team member\'s month, check verified amounts, approve or return with a remark.', 'screens' => ['approver'], 'permission' => null],
        ['id' => 'apr-02-team-score', 'role' => 'approver', 'platform' => 'web', 'title' => 'My Team Claim Score',
            'summary' => 'See your team\'s scores and who needs attention.', 'screens' => ['claim-score/team'], 'permission' => null],

        // ---- Data Punching ----
        ['id' => 'pun-01-punch-bills', 'role' => 'punching', 'platform' => 'web', 'title' => 'Punch uploaded bills',
            'summary' => 'Open the punch queue, read the bill, fill the details and save.', 'screens' => ['data-punch/uploaded'], 'permission' => ['Section Data Punching']],
        ['id' => 'pun-02-odometer-changed', 'role' => 'punching', 'platform' => 'web', 'title' => 'Odometer readings changed by hand',
            'summary' => 'Check readings the employee changed and confirm or correct them.', 'screens' => ['data-punch/odometer-changed'], 'permission' => ['Section Data Punching']],

        // ---- Verifier ----
        ['id' => 'ver-01-verifier-screen', 'role' => 'verifier', 'platform' => 'web', 'title' => 'Verifier screen - pending months',
            'summary' => 'Filter the pending list, open a month and see its claims, courier and checks.', 'screens' => ['verify-pending'], 'permission' => ['Verifier Verifier Screen', 'section_verifier']],
        ['id' => 'ver-02-verify-claim', 'role' => 'verifier', 'platform' => 'web', 'title' => 'Verify, cut or return a claim',
            'summary' => 'Compare the claim with the bill and policy, enter the verified amount and remark.', 'screens' => ['verify-pending'], 'permission' => ['Verifier Verifier Screen', 'section_verifier']],
        ['id' => 'ver-03-running-km', 'role' => 'verifier', 'platform' => 'web', 'title' => 'Verify running km',
            'summary' => 'Check odometer photos and km against the limit.', 'screens' => ['verify-running-km', 'verifier/late-odometer'], 'permission' => ['Verifier Verify (Running Km)', 'section_verifier']],
        ['id' => 'ver-04-month-report', 'role' => 'verifier', 'platform' => 'web', 'title' => 'Month report and employee vehicles',
            'summary' => 'Follow the month\'s progress and check employee vehicle details.', 'screens' => ['verifier/month-report', 'employee-vehicles'], 'permission' => ['section_verifier', 'Verifier Employee Vehicles']],

        // ---- Finance ----
        ['id' => 'fin-01-finance-claims', 'role' => 'finance', 'platform' => 'web', 'title' => 'Finance Claim screen',
            'summary' => 'Find approved months and check them before payment.', 'screens' => ['claims'], 'permission' => ['Finance', 'Payment Section']],
        ['id' => 'fin-02-expense-payments', 'role' => 'finance', 'platform' => 'web', 'title' => 'Expense payments',
            'summary' => 'Prepare the payment list and instruct treasury.', 'screens' => ['expense-payments', 'payments/import'], 'permission' => ['Payment Section', 'payment_section']],
        ['id' => 'fin-03-advances', 'role' => 'finance', 'platform' => 'web', 'title' => 'Advance approvals',
            'summary' => 'Approve advances and follow their adjustment.', 'screens' => ['finance/advance-approvals'], 'permission' => ['Payment Section']],
        ['id' => 'fin-04-fnf', 'role' => 'finance', 'platform' => 'web', 'title' => 'F&F finance clearance',
            'summary' => 'Clear expenses and advances of people who are leaving.', 'screens' => ['fnf'], 'permission' => ['Payment Section']],
        ['id' => 'fin-05-forensics', 'role' => 'finance', 'platform' => 'web', 'title' => 'Finance & Forensics and duplicate bills',
            'summary' => 'Read the forensics board and check bills claimed twice.', 'screens' => ['claim-score/finance', 'admin/duplicate-expense'], 'permission' => ['finance.forensics', 'Payment Section']],

        // ---- Treasury ----
        ['id' => 'tre-01-expense-instructed', 'role' => 'treasury', 'platform' => 'web', 'title' => 'Release instructed expense payments',
            'summary' => 'Check the instructed list and mark payments released.', 'screens' => ['treasury/instructed'], 'permission' => ['Treasury']],
        ['id' => 'tre-02-advance-instructed', 'role' => 'treasury', 'platform' => 'web', 'title' => 'Release instructed advances',
            'summary' => 'Check advances instructed by finance and release them.', 'screens' => ['treasury/advance-approvals'], 'permission' => ['Treasury']],
        ['id' => 'tre-03-btc-treasury', 'role' => 'treasury', 'platform' => 'web', 'title' => 'Bill To Company treasury payment',
            'summary' => 'Pay approved Bill To Company vendor bills.', 'screens' => ['btc/treasury'], 'permission' => ['btc.treasury']],

        // ---- Admin ----
        ['id' => 'adm-01-users-roles', 'role' => 'admin', 'platform' => 'web', 'title' => 'Users and roles',
            'summary' => 'Find a user, give or remove a role, and check what a role can open.', 'screens' => ['users', 'roles'], 'permission' => ['Master Users', 'master_roles']],
        ['id' => 'adm-02-open-month', 'role' => 'admin', 'platform' => 'web', 'title' => 'Open month and submission settings',
            'summary' => 'Open a month for an employee and set submission deadlines.', 'screens' => ['open-month', 'admin/submission-settings'], 'permission' => ['Section Settings', 'seection_settings']],
        ['id' => 'adm-03-claim-types', 'role' => 'admin', 'platform' => 'web', 'title' => 'Claim types and rules',
            'summary' => 'Claim types, activities and claim rating rules.', 'screens' => ['claim-type', 'activity-categories', 'admin/claim-rating'], 'permission' => ['Settings Claim Type', 'Settings Activity']],
        ['id' => 'adm-04-mails', 'role' => 'admin', 'platform' => 'web', 'title' => 'Mails and reminders',
            'summary' => 'Email formats, email control, submission reminders and mail logs.', 'screens' => ['email-templates', 'email-control', 'submission-reminder', 'admin/mail-logs'], 'permission' => ['Settings Email Format', 'Section Notification', 'seection_settings']],
        ['id' => 'adm-05-reports', 'role' => 'admin', 'platform' => 'web', 'title' => 'Reports - where to find what',
            'summary' => 'A tour of the claim, expense, employee and vehicle reports.', 'screens' => ['claim-report', 'claim-stage', 'expense-type-report', 'reports/claim-dashboard'], 'permission' => ['Section Reports', 'section_reports']],
    ],
];
