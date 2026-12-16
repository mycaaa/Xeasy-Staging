<?php

namespace App\Http\Controllers\admin;

use App\Http\Controllers\Controller;
use App\Models\BtcCase;
use App\Services\Btc\BtcBoarding;
use App\Services\Btc\BtcFocusExport;
use App\Services\Btc\BtcGmail;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Point 97 / Sheet13 (16 Dec 2026): Boarding Pass Reconciliation workspace - Dashboard, Inbox, Pending boarding passes,
 * Reconciliation & Finance review, Unmatched & exceptions, Employee JV status, Air travel BTC cases - and the public
 * upload link for travel vendors / employees. See App\Services\Btc\BtcBoarding.
 */
class BtcBoardingController extends Controller
{
    public const TABS = ['dashboard' => 'Dashboard', 'inbox' => 'Boarding Pass Inbox', 'pending' => 'Pending Boarding Passes', 'recon' => 'Reconciliation & Finance Review',
        'exceptions' => 'Unmatched & Exceptions', 'ejv' => 'Employee JV Status', 'links' => 'Upload links & Gmail'];

    public const EJV = ['held' => 'On hold - boarding pass not verified', 'ready' => 'Boarding pass verified - Employee JV ready', 'generated' => 'Employee JV generated',
        'exported' => 'Employee JV exported', 'posted' => 'Employee JV posted', 'failed' => 'Employee JV failed'];

    private function desk(): bool
    {
        $u = auth()->user();

        return $u && collect(['btc.finance', 'btc.dms', 'btc.admin', 'btc.verifier', 'btc.audit'])->contains(fn ($p) => $u->can($p));
    }

    private function finance(): bool
    {
        $u = auth()->user();

        return $u && ($u->can('btc.finance') || $u->can('btc.admin'));
    }

    private function company(): int
    {
        return (int) session('company_id', 1);
    }

    public function index(Request $request)
    {
        abort_unless($this->desk(), 403, 'Boarding Pass Reconciliation is for the Finance / DMS desk.');
        if (! BtcBoarding::ready()) {
            return view('admin.btc.pages.not-ready');
        }
        $co = $this->company();
        $tab = array_key_exists((string) $request->input('tab'), self::TABS) ? (string) $request->input('tab') : 'dashboard';
        $flash = null;
        // section 3: opening the workspace reads new mail (when connected and the last sync is older than a few minutes)
        $gm = BtcGmail::account();
        if (BtcGmail::configured() && BtcGmail::connected() && (! $gm->last_sync_at || Carbon::parse($gm->last_sync_at)->diffInMinutes(now()) >= (int) config('btc.gmail.auto_sync_minutes', 15))) {
            $r = BtcGmail::sync($co, 10);
            $flash = $r['files'] ? $r['files'].' new boarding pass file(s) from Gmail.' : null;
        }
        // reading a file waits for the reading service (up to a minute), so it is not done on opening the page - uploads
        // read a few at once and "Read unread files" reads the rest; matching is quick and is refreshed here
        BtcBoarding::backfill($co, 40);
        BtcBoarding::rematch($co, 150, ['new', 'unmatched', 'multiple']);

        $passes = DB::table('btc_bp_passes')->where('company_id', $co);
        $air = BtcBoarding::bookings($co);
        $waived = fn ($q) => $q->where(fn ($w) => $w->whereNull('doc_waived_kinds')->orWhere('doc_waived_kinds', 'not like', '%boarding_pass%'));
        $cards = [
            'eligible' => (clone $air)->count(),
            'bp_pending' => $waived((clone $air)->whereNull('bp_verified_at'))->count(),
            'bp_received' => (clone $air)->whereNotNull('boarding_pass_received_on')->count(),
            'auto' => (clone $passes)->whereIn('match_status', ['exact', 'probable'])->count(),
            'review' => (clone $passes)->whereIn('match_status', ['exact', 'probable', 'review'])->count(),
            'unmatched' => (clone $passes)->whereIn('match_status', ['unmatched', 'multiple', 'duplicate', 'new'])->count(),
            'ejv_pending' => (clone $air)->where(fn ($w) => $w->whereNull('ejv_status')->orWhereIn('ejv_status', ['held', 'ready']))->whereNull('focus_ejv_doc')->count(),
            'ejv_generated' => (clone $air)->whereIn('ejv_status', ['generated', 'exported'])->count(),
            'ejv_posted' => (clone $air)->where('ejv_status', 'posted')->count(),
        ];
        $q = trim((string) $request->input('q'));
        $data = ['tab' => $tab, 'tabs' => self::TABS, 'cards' => $cards, 'flash' => $flash, 'finance' => $this->finance(), 'match' => BtcBoarding::MATCH,
            'unread' => (clone $passes)->where('extract_status', 'pending')->where('pass_no', 1)->count(), 'sources' => BtcBoarding::SOURCES, 'ejvNames' => self::EJV, 'q' => $q, 'gmail' => $gm, 'gmailReady' => BtcGmail::configured(), 'gmailOn' => BtcGmail::connected()];

        $like = fn ($w, array $cols) => $q === '' ? $w : $w->where(function ($x) use ($cols, $q) {
            foreach ($cols as $c) {
                $x->orWhere($c, 'like', '%'.addcslashes($q, '%_\\').'%');
            }
        });
        if (in_array($tab, ['inbox', 'recon', 'exceptions'], true)) {
            $st = ['inbox' => null, 'recon' => ['exact', 'probable', 'review'], 'exceptions' => ['unmatched', 'multiple', 'duplicate', 'new', 'rejected']][$tab];
            $list = (clone $passes)->when($st, fn ($w) => $w->whereIn('match_status', $st))
                ->when($request->filled('status'), fn ($w) => $w->where('match_status', $request->input('status')))
                ->when($request->filled('source'), fn ($w) => $w->where('source', $request->input('source')))
                ->when($request->filled('from'), fn ($w) => $w->where('travel_date', '>=', $request->input('from')))
                ->when($request->filled('to'), fn ($w) => $w->where('travel_date', '<=', $request->input('to')));
            $list = $like($list, ['pnr', 'passenger_name', 'file_name', 'email_subject', 'sender', 'flight_no', 'ticket_no'])->orderByDesc('id')->paginate(50)->withQueryString();
            $caseNos = BtcCase::whereIn('id', collect($list->items())->pluck('btc_case_id')->filter()->unique())->pluck('case_no', 'id');
            $data += ['list' => $list, 'caseNos' => $caseNos];
        }
        if (in_array($tab, ['pending', 'ejv'], true)) {
            $b = (clone $air)->when($tab === 'pending', fn ($w) => $waived($w->whereNull('bp_verified_at')))
                ->when($request->filled('ejv'), fn ($w) => $request->input('ejv') === 'none' ? $w->whereNull('ejv_status') : $w->where('ejv_status', $request->input('ejv')))
                ->when($request->filled('from'), fn ($w) => $w->where('travel_date', '>=', $request->input('from')))
                ->when($request->filled('to'), fn ($w) => $w->where('travel_date', '<=', $request->input('to')))
                ->when($request->filled('age'), fn ($w) => $w->where('travel_date', '<=', now()->subDays((int) $request->input('age'))->toDateString()));
            $b = $like($b, ['case_no', 'pnr', 'emp_name', 'emp_code', 'vendor_name', 'travel_sector'])->orderByDesc('travel_date')->orderByDesc('id')->paginate(50)->withQueryString();
            $prog = [];
            foreach ($b->items() as $c) {
                $prog[$c->id] = BtcBoarding::progress($c) + ['segs' => BtcBoarding::segments($c)];
            }
            $data += ['bookings' => $b, 'prog' => $prog];
        }
        if ($tab === 'links') {
            $data += ['links' => DB::table('btc_bp_links')->where('company_id', $co)->orderByDesc('id')->limit(50)->get(),
                'emails' => DB::table('btc_bp_emails')->orderByDesc('id')->limit(30)->get(), 'newLink' => session('bp_new_link')];
        }

        return view('admin.btc.pages.boarding', $data + app(BtcController::class)->caseWindowData());
    }

    /** The boarding pass file (preview / download). */
    public function file(int $id)
    {
        abort_unless($this->desk(), 403);
        $r = DB::table('btc_bp_passes')->where('company_id', $this->company())->where('id', $id)->first();
        abort_unless($r && Storage::disk('local')->exists($r->file_path), 404);

        return response()->file(Storage::disk('local')->path($r->file_path), ['Content-Disposition' => 'inline; filename="'.addslashes((string) ($r->file_name ?: basename($r->file_path))).'"']);
    }

    /** Finance / DMS upload: one or many files, a folder; optional PNR / name / date / booking. */
    public function upload(Request $request)
    {
        abort_unless($this->desk(), 403);
        $request->validate(['files' => 'required|array|max:200', 'files.*' => 'file|max:8192', 'pnr' => 'nullable|string|max:20', 'name' => 'nullable|string|max:120',
            'date' => 'nullable|date', 'case_no' => 'nullable|string|max:30'], ['files.required' => 'Choose the boarding pass files or a folder.']);
        $caseId = $request->filled('case_no') ? BtcBoarding::bookings($this->company())->where('case_no', trim((string) $request->input('case_no')))->value('id') : null;
        if ($request->filled('case_no') && ! $caseId) {
            return back()->withErrors(['case_no' => 'No open air booking '.$request->input('case_no').'.']);
        }
        [$new, $dup, $bad] = [0, 0, []];
        $files = $request->file('files', []);
        foreach ($files as $f) {
            try {
                [, $d] = BtcBoarding::ingestUpload($this->company(), $f, count($files) > 1 ? 'bulk' : 'finance', ['pnr' => $request->input('pnr'), 'name' => $request->input('name'),
                    'date' => $request->input('date'), 'case_id' => $caseId, 'user_id' => auth()->id(), 'ref' => 'upload by '.auth()->user()->name]);
                $d ? $dup++ : $new++;
            } catch (\RuntimeException $e) {
                $bad[] = $e->getMessage();
            }
        }
        BtcBoarding::readPending($this->company(), 3);

        return redirect()->route('btc.bp.index', ['tab' => 'inbox'])->with('success', "{$new} file(s) added to the inbox".($dup ? ", {$dup} already there (not added again)" : '').'. The first files were read and matched; press Read unread files for the rest.')
            ->withErrors($bad ? ['files' => implode(' | ', array_slice($bad, 0, 5))] : []);
    }

    /** Read the files not read yet, a few at a time (each waits for the reading service). */
    public function readNow()
    {
        abort_unless($this->desk(), 403);
        $n = BtcBoarding::readPending($this->company(), 4);
        $left = DB::table('btc_bp_passes')->where('company_id', $this->company())->where('extract_status', 'pending')->where('pass_no', 1)->count();

        return back()->with('success', $n.' file(s) read and matched.'.($left ? ' '.$left.' still unread - press again.' : ''));
    }

    public function reread(int $id)
    {
        abort_unless($this->finance(), 403);
        $r = DB::table('btc_bp_passes')->where('company_id', $this->company())->where('id', $id)->first();
        abort_unless($r, 404);
        try {
            BtcBoarding::reread($r);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['confirm' => $e->getMessage()]);
        }
        $n = DB::table('btc_bp_passes')->where('file_hash', $r->file_hash)->where('pass_no', 1)->first();

        return back()->with('success', '#'.$n->id.' read again - '.($n->extract_status === 'failed' ? 'could not be read' : 'read').'; '.(BtcBoarding::MATCH[$n->match_status] ?? $n->match_status).'.');
    }

    public function correct(Request $request, int $id)
    {
        abort_unless($this->finance(), 403);
        $r = DB::table('btc_bp_passes')->where('company_id', $this->company())->where('id', $id)->first();
        abort_unless($r && $r->match_status !== 'confirmed', 404);
        $request->validate(['passenger_name' => 'nullable|string|max:120', 'pnr' => 'nullable|string|max:20', 'travel_date' => 'nullable|date', 'flight_no' => 'nullable|string|max:20',
            'ticket_no' => 'nullable|string|max:30', 'from_airport' => 'nullable|string|max:60', 'to_airport' => 'nullable|string|max:60']);
        BtcBoarding::correct($r, $request->all(), auth()->user());
        $n = DB::table('btc_bp_passes')->find($id);

        return back()->with('success', '#'.$id.' corrected - '.(BtcBoarding::MATCH[$n->match_status] ?? $n->match_status).': '.$n->match_reason);
    }

    /** Confirm & Generate Employee JV (ticked rows; for a manual match the chosen booking passenger). */
    public function confirm(Request $request)
    {
        abort_unless($this->finance(), 403);
        $request->validate(['ids' => 'required|array|min:1|max:200', 'ids.*' => 'integer', 'pick' => 'nullable|array', 'remark' => 'nullable|string|max:300']);
        $ids = DB::table('btc_bp_passes')->where('company_id', $this->company())->whereIn('id', $request->input('ids'))->pluck('id')->all();
        $r = BtcBoarding::confirm($ids, auth()->user(), (array) $request->input('pick', []), (string) $request->input('remark'));
        BtcBoarding::rematch($this->company(), 150);

        return back()->with('success', $r['done'].' boarding pass(es) verified.'.($r['released'] ? ' Employee JV released: '.implode(', ', $r['released']).'.' : ''))
            ->withErrors($r['skipped'] ? ['confirm' => 'Not confirmed: '.implode(' | ', array_slice($r['skipped'], 0, 8))] : []);
    }

    public function reject(Request $request)
    {
        abort_unless($this->finance(), 403);
        $request->validate(['ids' => 'required|array|min:1|max:200', 'ids.*' => 'integer', 'reason' => 'required|string|max:300']);
        $n = BtcBoarding::reject(DB::table('btc_bp_passes')->where('company_id', $this->company())->whereIn('id', $request->input('ids'))->pluck('id')->all(), (string) $request->input('reason'), auth()->user());

        return back()->with('success', $n.' boarding pass(es) rejected.');
    }

    /** Release a booking's Employee JV without every boarding pass (Finance, with the reason - e.g. proof other than a boarding pass). */
    public function release(Request $request, int $id)
    {
        abort_unless($this->finance(), 403);
        $request->validate(['reason' => 'required|string|min:5|max:300']);
        $c = BtcBoarding::bookings($this->company())->findOrFail($id);
        if (! BtcBoarding::release($c, auth()->user(), true, (string) $request->input('reason'))) {
            return back()->withErrors(['release' => $c->case_no.' is already released.']);
        }

        return back()->with('success', $c->case_no.': Employee JV released.');
    }

    /** Employee JV posted / failed in Focus (a download is not posting). */
    public function ejvStatus(Request $request)
    {
        abort_unless($this->finance(), 403);
        $request->validate(['ids' => 'required|array|min:1|max:300', 'ids.*' => 'integer', 'status' => 'required|in:posted,failed', 'note' => 'nullable|string|max:300']);
        if ($request->input('status') === 'failed' && ! $request->filled('note')) {
            return back()->withErrors(['note' => 'Give the reason the Employee JV failed in Focus.']);
        }
        $n = 0;
        foreach (BtcCase::where('company_id', $this->company())->whereIn('id', $request->input('ids'))->whereNotNull('focus_ejv_doc')->get() as $c) {
            if ($request->input('status') === 'posted' && ! in_array($c->ejv_status, ['generated', 'exported', 'failed'], true)) {
                continue;
            }
            BtcCase::whereKey($c->id)->update(['ejv_status' => $request->input('status'), 'ejv_status_at' => now(), 'ejv_status_note' => mb_substr((string) $request->input('note'), 0, 500) ?: null]);
            \App\Models\BtcCaseLog::create(['btc_case_id' => $c->id, 'action' => 'ejv_'.$request->input('status'), 'from_status' => $c->status, 'to_status' => $c->status,
                'remark' => 'Employee JV '.$c->focus_ejv_doc.' '.$request->input('status').' in Focus'.($request->filled('note') ? ' - '.$request->input('note') : ''),
                'user_id' => auth()->id(), 'user_name' => mb_substr((string) auth()->user()->name, 0, 150)]);
            $n++;
        }

        return back()->with('success', $n.' Employee JV(s) marked '.$request->input('status').'.');
    }

    // ---- upload links and Gmail -----------------------------------------------------------------------------------

    public function linkCreate(Request $request)
    {
        abort_unless($this->finance(), 403);
        $request->validate(['label' => 'required|string|max:120', 'days' => 'required|integer|min:1|max:365']);
        $t = BtcBoarding::newLink($this->company(), (string) $request->input('label'), (int) $request->input('days'), auth()->user());

        return redirect()->route('btc.bp.index', ['tab' => 'links'])->with('bp_new_link', route('bp.link', $t))->with('success', 'Upload link made - copy it now; it is shown only once.');
    }

    public function linkOff(int $id)
    {
        abort_unless($this->finance(), 403);
        DB::table('btc_bp_links')->where('company_id', $this->company())->where('id', $id)->update(['active' => false, 'updated_at' => now()]);

        return back()->with('success', 'Link switched off.');
    }

    public function gmailConnect(Request $request)
    {
        abort_unless($this->finance(), 403);
        abort_unless(BtcGmail::configured(), 409, 'Gmail is not set up on the server (GOOGLE_BP_CLIENT_ID / GOOGLE_BP_CLIENT_SECRET).');
        $state = bin2hex(random_bytes(16));
        session(['bp_gmail_state' => $state, 'bp_gmail_from' => $request->input('from') ?: now()->subDays(30)->toDateString()]);

        return redirect()->away(BtcGmail::authUrl($state));
    }

    public function gmailCallback(Request $request)
    {
        abort_unless($this->finance(), 403);
        if (! $request->filled('code') || ! hash_equals((string) session('bp_gmail_state'), (string) $request->input('state'))) {
            return redirect()->route('btc.bp.index', ['tab' => 'links'])->withErrors(['gmail' => 'Gmail was not connected ('.($request->input('error') ?: 'the sign-in did not come back from Google').').']);
        }
        try {
            $email = BtcGmail::connect((string) $request->input('code'), (string) session('bp_gmail_from'), auth()->user());
        } catch (\RuntimeException $e) {
            return redirect()->route('btc.bp.index', ['tab' => 'links'])->withErrors(['gmail' => $e->getMessage()]);
        }
        session()->forget(['bp_gmail_state', 'bp_gmail_from']);

        return redirect()->route('btc.bp.index', ['tab' => 'links'])->with('success', 'Gmail connected: '.$email.'. Press Sync Emails to read the mail.');
    }

    public function gmailSync()
    {
        abort_unless($this->desk(), 403);
        $r = BtcGmail::sync($this->company(), 25);
        BtcBoarding::readPending($this->company(), 2);

        return back()->with('success', "Gmail: {$r['messages']} message(s) read, {$r['files']} new file(s), {$r['duplicates']} already in the inbox".($r['failed'] ? ", {$r['failed']} failed (tried again next time)" : '').'. '.$r['note']);
    }

    public function gmailDisconnect()
    {
        abort_unless($this->finance(), 403);
        BtcGmail::disconnect();

        return back()->with('success', 'Gmail disconnected (nothing already imported is removed).');
    }

    /** Excel: pending boarding passes, reconciliation findings, Employee JV pending. */
    public function export(Request $request, string $kind)
    {
        abort_unless($this->desk(), 403);
        $co = $this->company();
        if ($kind === 'recon') {
            $head = ['Inbox #', 'Source', 'Received', 'File', 'Passenger', 'PNR', 'Ticket', 'Flight', 'Travel date', 'From', 'To', 'Read', 'Match', 'Reason', 'BTC case', 'Confirmed by', 'Confirmed at'];
            $cases = BtcCase::where('company_id', $co)->pluck('case_no', 'id');
            $rows = DB::table('btc_bp_passes')->where('company_id', $co)->orderByDesc('id')->limit(5000)->get()->map(fn ($r) => [$r->id, BtcBoarding::SOURCES[$r->source] ?? $r->source,
                $r->email_received_at ?: $r->created_at, $r->file_name, $r->passenger_name, $r->pnr, $r->ticket_no, $r->flight_no, $r->travel_date, $r->from_airport, $r->to_airport,
                $r->extract_status, BtcBoarding::MATCH[$r->match_status] ?? $r->match_status, $r->match_reason, $cases[$r->btc_case_id] ?? '', $r->confirmed_by, $r->confirmed_at])->all();
            $name = 'Boarding_reconciliation';
        } else {
            $head = ['BTC case', 'Employee', 'Travel vendor', 'PNR', 'Travel date', 'Sector', 'Ticket amount', 'Vendor JV', 'Vendor JV status', 'Boarding passes verified', 'Days since travel', 'Employee JV', 'Employee JV status'];
            $q = BtcBoarding::bookings($co)->when($kind === 'pending', fn ($w) => $w->whereNull('bp_verified_at'))
                ->when($kind === 'ejv', fn ($w) => $w->whereNull('focus_ejv_doc'))->orderByDesc('travel_date')->limit(5000)->get();
            $rows = $q->map(function ($c) {
                $p = BtcBoarding::progress($c);

                return [$c->case_no, trim($c->emp_code.' '.$c->emp_name), $c->vendor_name, $c->pnr, optional($c->travel_date)->format('d-m-Y'), $c->travel_sector, (float) $c->bill_amount,
                    $c->focus_jv_doc, BtcFocusExport::STATUSES[$c->focus_status ?? ''] ?? ($c->focus_jv_doc ? 'Generated' : 'Not ready'), $p['done'].' of '.$p['need'],
                    $c->travel_date ? (int) $c->travel_date->diffInDays(today()) : '', $c->focus_ejv_doc, self::EJV[$c->ejv_status ?? ''] ?? (BtcFocusExport::ejvHeld($c) ? self::EJV['held'] : '')];
            })->all();
            $name = $kind === 'ejv' ? 'Employee_JV_pending' : 'Boarding_pass_pending';
        }
        $x = new class($head, $rows) implements \Maatwebsite\Excel\Concerns\FromArray, \Maatwebsite\Excel\Concerns\WithHeadings
        {
            public function __construct(private array $h, private array $r) {}

            public function array(): array
            {
                return $this->r;
            }

            public function headings(): array
            {
                return $this->h;
            }
        };

        return \Maatwebsite\Excel\Facades\Excel::download($x, $name.'_'.now()->format('Ymd_His').'.xlsx');
    }

    // ---- public upload link (no login) --------------------------------------------------------------------------------

    public function linkForm(string $token)
    {
        $l = BtcBoarding::link($token);

        return view('btc.bp_link', ['link' => $l, 'token' => $token]);
    }

    public function linkUpload(Request $request, string $token)
    {
        $l = BtcBoarding::link($token);
        abort_unless($l, 404);
        $request->validate(['files' => 'required|array|min:1|max:20', 'files.*' => 'file|max:8192|mimes:pdf,jpg,jpeg,png', 'pnr' => 'nullable|string|max:20',
            'name' => 'nullable|string|max:120', 'date' => 'nullable|date', 'sender' => 'nullable|string|max:120'], ['files.required' => 'Choose the boarding pass file(s).']);
        [$new, $dup] = [0, 0];
        foreach ($request->file('files', []) as $f) {
            try {
                [, $d] = BtcBoarding::ingestUpload((int) $l->company_id, $f, 'link', ['pnr' => $request->input('pnr'), 'name' => $request->input('name'), 'date' => $request->input('date'),
                    'ref' => 'link #'.$l->id.' '.$l->label, 'sender' => $request->input('sender') ?: $l->label]);
                $d ? $dup++ : $new++;
            } catch (\RuntimeException $e) {
                return back()->withErrors(['files' => $e->getMessage()]);
            }
        }
        DB::table('btc_bp_links')->where('id', $l->id)->update(['uploads' => DB::raw('uploads + '.($new + $dup)), 'updated_at' => now()]);

        return back()->with('success', 'Thank you - '.($new + $dup).' file(s) received'.($dup ? ' ('.$dup.' had been sent before)' : '').'.');
    }
}
