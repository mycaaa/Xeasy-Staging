<?php

namespace App\Services\Btc;

use App\Models\BtcCase;
use App\Models\BtcCaseFile;
use App\Models\BtcCaseLog;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Point 97 / Sheet13 (16 Dec 2026): Boarding Pass Reconciliation.
 *
 * Every boarding pass - from the boarding-pass Gmail box, the upload link, the employee, Finance, a bulk or folder
 * upload - goes into one inbox (btc_bp_passes). Its content is read (the BTC reading service, boardingPass; a multi-page
 * PDF can give several passes; a boarding pass barcode text is decoded too), matched to the passenger and flight
 * segment of an air BTC booking (PNR first, then passenger name, ticket, date, flight, sector - PNR alone is not enough
 * when the PNR has several passengers or segments), and waits for Finance. Only Finance's confirmation (on or after the
 * travel date) marks the journey verified; when every employee segment of the booking is verified the booking's
 * Employee JV (Travel expense Dr / Employee BTC Cr) is released and numbered. The vendor JV and the vendor payment are
 * never touched here.
 */
class BtcBoarding
{
    public const MATCH = ['new' => 'Not matched yet', 'exact' => 'Exact match', 'probable' => 'Probable match', 'multiple' => 'Multiple matches',
        'unmatched' => 'Unmatched', 'duplicate' => 'Duplicate boarding pass', 'review' => 'Review required', 'confirmed' => 'Verified by Finance', 'rejected' => 'Rejected'];

    public const SOURCES = ['gmail' => 'Gmail', 'link' => 'Upload link', 'employee' => 'Employee', 'finance' => 'Finance', 'bulk' => 'Bulk upload', 'case' => 'Case upload'];

    // common Indian airport codes, to compare a boarding pass's airport with the city typed on the booking
    private const AIRPORTS = ['DEL' => 'DELHI', 'BOM' => 'MUMBAI', 'BLR' => 'BENGALURU BANGALORE', 'HYD' => 'HYDERABAD', 'MAA' => 'CHENNAI MADRAS', 'CCU' => 'KOLKATA CALCUTTA',
        'RPR' => 'RAIPUR', 'PNQ' => 'PUNE', 'AMD' => 'AHMEDABAD', 'IDR' => 'INDORE', 'NAG' => 'NAGPUR', 'BBI' => 'BHUBANESWAR', 'PAT' => 'PATNA', 'LKO' => 'LUCKNOW',
        'JAI' => 'JAIPUR', 'GOI' => 'GOA', 'GOX' => 'GOA MOPA', 'COK' => 'KOCHI COCHIN', 'VTZ' => 'VISAKHAPATNAM VIZAG', 'IXR' => 'RANCHI', 'GAU' => 'GUWAHATI', 'ISK' => 'NASHIK',
        'BHO' => 'BHOPAL', 'VNS' => 'VARANASI', 'IXC' => 'CHANDIGARH', 'ATQ' => 'AMRITSAR', 'SXR' => 'SRINAGAR', 'TRV' => 'THIRUVANANTHAPURAM TRIVANDRUM',
        'CJB' => 'COIMBATORE', 'IXB' => 'BAGDOGRA SILIGURI', 'IXE' => 'MANGALURU MANGALORE', 'STV' => 'SURAT', 'VGA' => 'VIJAYAWADA', 'TIR' => 'TIRUPATI',
        'RJA' => 'RAJAHMUNDRY', 'JLR' => 'JABALPUR', 'UDR' => 'UDAIPUR', 'JDH' => 'JODHPUR', 'DED' => 'DEHRADUN', 'IXJ' => 'JAMMU', 'GWL' => 'GWALIOR',
        'BDQ' => 'VADODARA BARODA', 'RAJ' => 'RAJKOT', 'HBX' => 'HUBLI HUBBALLI', 'IXM' => 'MADURAI', 'TRZ' => 'TIRUCHIRAPPALLI TRICHY', 'JGB' => 'JAGDALPUR',
        'BEK' => 'BAREILLY', 'AGR' => 'AGRA', 'KNU' => 'KANPUR', 'GOP' => 'GORAKHPUR', 'DBR' => 'DARBHANGA', 'IXA' => 'AGARTALA', 'IMF' => 'IMPHAL', 'DIB' => 'DIBRUGARH',
        'BHU' => 'BHAVNAGAR', 'KLH' => 'KOLHAPUR', 'AKD' => 'AKOLA', 'IXU' => 'AURANGABAD', 'HJR' => 'KHAJURAHO', 'BKB' => 'BIKANER', 'KQH' => 'KISHANGARH AJMER'];

    public static function ready(): bool
    {
        return Schema::hasTable('btc_bp_passes') && Schema::hasColumn('btc_cases', 'bp_verified_at');
    }

    // ------------------------------------------------------------------ inbox ------------------------------------------

    /**
     * Put a file into the inbox. The same file (same content) already in the inbox is not imported again - the
     * existing row is returned with $dup = true.
     *
     * @return array{0: ?object, 1: bool} the row, and whether it was already there
     */
    public static function ingest(int $company, string $bytes, string $fileName, string $source, array $meta = []): array
    {
        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        $ext = $ext === 'jpeg' ? 'jpg' : $ext;
        if (! in_array($ext, ['pdf', 'jpg', 'png'], true)) {
            throw new RuntimeException($fileName.': only PDF, JPG and PNG files');
        }
        if (strlen($bytes) > 8 * 1024 * 1024) {
            throw new RuntimeException($fileName.': larger than 8 MB');
        }
        $hash = hash('sha256', $bytes);
        if ($old = DB::table('btc_bp_passes')->where('file_hash', $hash)->orderBy('pass_no')->first()) {
            return [$old, true];
        }
        $path = "btc/{$company}/boarding/".now()->format('Ym').'/'.substr($hash, 0, 16).'.'.$ext;
        Storage::disk('local')->put($path, $bytes);
        $id = DB::table('btc_bp_passes')->insertGetId(['company_id' => $company, 'source' => $source, 'source_ref' => mb_substr((string) ($meta['ref'] ?? ''), 0, 190) ?: null,
            'sender' => mb_substr((string) ($meta['sender'] ?? ''), 0, 190) ?: null, 'email_subject' => mb_substr((string) ($meta['subject'] ?? ''), 0, 250) ?: null,
            'email_received_at' => $meta['received_at'] ?? null, 'file_path' => $path, 'file_name' => mb_substr($fileName, 0, 255), 'file_hash' => $hash, 'pass_no' => 1,
            'hint_pnr' => self::pnr($meta['pnr'] ?? null), 'hint_name' => mb_substr(trim((string) ($meta['name'] ?? '')), 0, 120) ?: null,
            'hint_date' => self::date($meta['date'] ?? null), 'btc_case_id' => $meta['case_id'] ?? null, 'uploaded_by' => $meta['user_id'] ?? null,
            'created_at' => now(), 'updated_at' => now()]);

        return [DB::table('btc_bp_passes')->find($id), false];
    }

    public static function ingestUpload(int $company, UploadedFile $f, string $source, array $meta = []): array
    {
        if (! $f->isValid()) {
            throw new RuntimeException($f->getClientOriginalName().': upload failed');
        }

        return self::ingest($company, (string) file_get_contents($f->getRealPath()), $f->getClientOriginalName(), $source, $meta);
    }

    /**
     * Boarding passes uploaded on bookings before the inbox existed (and through the bulk upload): into the inbox once,
     * a batch at a time (the last file taken is remembered).
     */
    public static function backfill(int $company, int $max = 40): int
    {
        $key = 'btc_bp_backfill_'.$company;
        $from = (int) \Illuminate\Support\Facades\Cache::get($key, 0);
        $files = DB::table('btc_case_files as f')->join('btc_cases as c', 'c.id', '=', 'f.btc_case_id')->where('c.company_id', $company)->where('f.kind', 'boarding_pass')
            ->where('f.id', '>', $from)->orderBy('f.id')->limit($max)->get(['f.id', 'f.file_path', 'f.file_name', 'f.uploaded_by', 'c.id as case_id', 'c.case_no', 'c.pnr', 'c.emp_name', 'c.travel_date']);
        $n = 0;
        foreach ($files as $f) {
            try {
                if (Storage::disk('local')->exists($f->file_path)) {
                    [, $dup] = self::ingest($company, (string) Storage::disk('local')->get($f->file_path), (string) ($f->file_name ?: basename($f->file_path)), 'case',
                        ['case_id' => $f->case_id, 'pnr' => $f->pnr, 'name' => $f->emp_name, 'date' => $f->travel_date, 'user_id' => $f->uploaded_by, 'ref' => 'case file '.$f->case_no]);
                    $n += $dup ? 0 : 1;
                }
            } catch (\Throwable $e) {
                // a file of another type / too large: left out of the inbox
            }
            \Illuminate\Support\Facades\Cache::forever($key, $f->id);
        }

        return $n;
    }

    // ------------------------------------------------------------------ reading -----------------------------------------

    /**
     * Read the passes not read yet (a few per call: each read waits for the reading service). A file with several
     * boarding passes gets one inbox row per pass (pass_no 2, 3 ... share the file).
     */
    public static function readPending(int $company, int $max = 6): int
    {
        $n = 0;
        foreach (DB::table('btc_bp_passes')->where('company_id', $company)->where('extract_status', 'pending')->where('pass_no', 1)->orderBy('id')->limit($max)->get() as $row) {
            self::read($row);
            $n++;
        }

        return $n;
    }

    public static function read(object $row): void
    {
        $res = (new InvoiceReader)->read($row->file_path, 'boarding_pass');
        $passes = $res['ok'] ? self::parse($res['raw']) : [];
        if (! $passes) {
            // 16 Dec 2026: nothing is copied from the typed / booking details into the boarding pass fields - those are
            // only hints for finding the booking. (Copying them made a wrong file on a booking look like an exact match.)
            $why = $res['error'] ?: 'No boarding pass details found in the reading service\'s answer. Open the file and enter the details by hand.';
            if ($res['ok'] && $res['raw']) {
                $why .= ' Reader answer: '.mb_substr((string) json_encode($res['raw'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 700);
            }
            DB::table('btc_bp_passes')->where('id', $row->id)->update(['extract_status' => 'failed', 'passenger_name' => null, 'pnr' => null, 'ticket_no' => null, 'airline' => null,
                'flight_no' => null, 'travel_date' => null, 'from_airport' => null, 'to_airport' => null, 'extract_note' => mb_substr($why, 0, 2000), 'updated_at' => now()]);
            self::match(DB::table('btc_bp_passes')->find($row->id));

            return;
        }
        foreach (array_values($passes) as $i => $p) {
            $full = $p['passenger_name'] && $p['pnr'] && $p['travel_date'];
            $vals = ['passenger_name' => $p['passenger_name'], 'pnr' => $p['pnr'], 'ticket_no' => $p['ticket_no'], 'airline' => $p['airline'],
                'flight_no' => $p['flight_no'], 'travel_date' => $p['travel_date'], 'from_airport' => $p['from'], 'to_airport' => $p['to'],
                'extract_status' => $full ? 'read' : 'partial', 'extract_note' => $full ? null : 'Some details could not be read - check and complete them.', 'updated_at' => now()];
            if ($i === 0) {
                DB::table('btc_bp_passes')->where('id', $row->id)->update($vals);
                $id = $row->id;
            } else {
                $id = self::cloneRow($row, $vals, $i + 1);
            }
            self::match(DB::table('btc_bp_passes')->find($id));
        }
    }

    /** Read a file again (after the reader improved, or a better scan): its extra passes go, the first is read anew. */
    public static function reread(object $row): void
    {
        if (DB::table('btc_bp_passes')->where('file_hash', $row->file_hash)->where('match_status', 'confirmed')->exists()) {
            throw new RuntimeException('A boarding pass from this file is already verified - it is not read again.');
        }
        DB::table('btc_bp_passes')->where('file_hash', $row->file_hash)->where('pass_no', '>', 1)->delete();
        $first = DB::table('btc_bp_passes')->where('file_hash', $row->file_hash)->where('pass_no', 1)->first();
        DB::table('btc_bp_passes')->where('id', $first->id)->update(['extract_status' => 'pending', 'match_status' => 'new', 'updated_at' => now()]);
        self::read(DB::table('btc_bp_passes')->find($first->id));
    }

    /** Insert helper for an extra pass of the same file (keeps the file, source and hints). */
    private static function cloneRow(object $row, array $vals, int $passNo): int
    {
        $base = (array) $row;
        unset($base['id']);

        return DB::table('btc_bp_passes')->insertGetId(array_merge($base, $vals, ['pass_no' => $passNo, 'created_at' => now()]));
    }

    /**
     * The passes in the reading service's answer - one object, or a list under any key (passengers, boardingPasses,
     * segments ...); a boarding-pass barcode text (BCBP "M1SURNAME/NAME ...") is decoded as well.
     *
     * @return list<array{passenger_name:?string, pnr:?string, ticket_no:?string, airline:?string, flight_no:?string, travel_date:?string, from:?string, to:?string}>
     */
    public static function parse(array $data): array
    {
        $objs = [];
        $walk = function ($v) use (&$walk, &$objs) {
            if (! is_array($v)) {
                return;
            }
            $isList = array_is_list($v);
            if (! $isList) {
                $objs[] = $v;
            }
            foreach ($v as $x) {
                if (is_array($x)) {
                    $walk($x);
                }
            }
        };
        $walk($data);
        $out = [];
        foreach ($objs as $o) {
            $low = [];
            foreach ($o as $k => $v) {
                if (! is_array($v)) {
                    $low[strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $k))] = trim((string) $v);
                }
            }
            $pick = function (array $keys) use ($low) {
                foreach ($keys as $k) {
                    if (($low[$k] ?? '') !== '' && strtolower($low[$k]) !== 'null') {
                        return $low[$k];
                    }
                }

                return null;
            };
            $p = ['passenger_name' => $pick(['passengername', 'passenger', 'name', 'travellername', 'travelername', 'paxname', 'guestname']),
                'pnr' => self::pnr($pick(['pnr', 'pnrnumber', 'pnrno', 'bookingreference', 'bookingref', 'bookingcode', 'confirmationnumber'])),
                'ticket_no' => $pick(['ticketnumber', 'ticketno', 'eticket', 'eticketnumber', 'ticket']),
                'airline' => $pick(['airline', 'airlinename', 'carrier', 'operatedby']),
                'flight_no' => $pick(['flightnumber', 'flightno', 'flight', 'flightcode']),
                'travel_date' => self::date($pick(['traveldate', 'flightdate', 'departuredate', 'journeydate', 'date', 'dateofjourney', 'departuretime', 'tripstartedon'])),
                'from' => $pick(['from', 'origin', 'departureairport', 'fromairport', 'departure', 'source', 'fromcity', 'departurecity', 'journeyfrom']),
                'to' => $pick(['to', 'destination', 'arrivalairport', 'toairport', 'arrival', 'tocity', 'arrivalcity', 'journeyupto', 'journeyto'])];
            if ($b = $pick(['barcode', 'bcbp', 'barcodedata', 'barcodetext', 'qrcode'])) {
                $p = self::bcbp($b) + array_filter($p);
            }
            // 16 Dec 2026: the boardingPass reader answers only Trip_Started_On / Trip_Ended_On / Journey From / Journey
            // Upto - a date and a sector are kept too (they still show a pass for another day or route)
            if ($p['pnr'] || ($p['passenger_name'] && ($p['flight_no'] || $p['travel_date'])) || ($p['travel_date'] && ($p['from'] || $p['to']))) {
                $out[] = $p;
            }
        }
        // the same pass found twice (an object and its parent) - once
        $seen = [];

        return array_values(array_filter($out, function ($p) use (&$seen) {
            $k = strtoupper(($p['pnr'] ?? '').'|'.self::nameKey((string) $p['passenger_name']).'|'.($p['flight_no'] ?? '').'|'.($p['travel_date'] ?? ''));
            if (isset($seen[$k])) {
                return false;
            }
            $seen[$k] = true;

            return true;
        }));
    }

    /** IATA bar coded boarding pass (BCBP) text: M1, name 20, E, PNR 7, from 3, to 3, carrier 3, flight 5, Julian date 3. */
    public static function bcbp(string $s): array
    {
        $s = strtoupper($s);
        if (! preg_match('/^M[1-4](.{20})[ E](.{7})([A-Z]{3})([A-Z]{3})([A-Z0-9 ]{3})([0-9 ]{4}[A-Z ]?)(\d{3})/', $s, $m)) {
            return [];
        }
        $date = null;
        $doy = (int) $m[7];
        if ($doy >= 1 && $doy <= 366) {
            $d = Carbon::create((int) now()->year, 1, 1)->addDays($doy - 1);
            $date = ($d->greaterThan(now()->addMonths(6)) ? $d->subYear() : $d)->toDateString();
        }

        return array_filter(['passenger_name' => trim($m[1]), 'pnr' => self::pnr($m[2]), 'from' => $m[3], 'to' => $m[4],
            'flight_no' => trim($m[5]).ltrim(trim($m[6]), '0'), 'airline' => trim($m[5]), 'travel_date' => $date]);
    }

    public static function pnr($v): ?string
    {
        $p = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $v));

        return strlen($p) >= 5 && strlen($p) <= 10 ? $p : null;
    }

    public static function date($v): ?string
    {
        $v = trim((string) $v);
        if ($v === '') {
            return null;
        }
        foreach (['Y-m-d', 'd-m-Y', 'd/m/Y', 'd.m.Y', 'd M Y', 'd-M-Y', 'd M y', 'dMY', 'dMy', 'D, d M Y', 'd F Y', 'M d, Y', 'Y-m-d H:i:s', 'Y-m-d\TH:i:s', 'd/m/y'] as $f) {
            try {
                $d = Carbon::createFromFormat($f, preg_replace('/\s+/', ' ', ucwords(strtolower($v))));
                if ($d && $d->year > 2015 && $d->year < 2100) {
                    return $d->toDateString();
                }
            } catch (\Throwable $e) {
            }
        }
        if (preg_match('/^(\d{1,2})\s*([A-Za-z]{3})$/', $v, $m)) {   // "08DEC" - the nearest such date
            try {
                $d = Carbon::createFromFormat('d M Y', $m[1].' '.ucfirst(strtolower($m[2])).' '.now()->year);

                return ($d->greaterThan(now()->addMonths(6)) ? $d->subYear() : $d)->toDateString();
            } catch (\Throwable $e) {
            }
        }
        try {
            $d = Carbon::parse($v);

            return $d->year > 2015 && $d->year < 2100 ? $d->toDateString() : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** A name as sorted words without titles: "AGRAWAL/ARVIND KUMAR MR" and "Arvind Kumar Agrawal" give the same key. */
    public static function nameWords(string $n): array
    {
        $w = preg_split('/[^A-Z]+/', strtoupper($n), -1, PREG_SPLIT_NO_EMPTY);
        $w = array_values(array_diff($w, ['MR', 'MRS', 'MS', 'MISS', 'MSTR', 'DR', 'SHRI', 'SMT', 'PROF', 'CAPT', 'ADT', 'CHD', 'INF']));
        sort($w);

        return array_values(array_unique($w));
    }

    public static function nameKey(string $n): string
    {
        return implode(' ', self::nameWords($n));
    }

    /** Same person: every word of the shorter name is in the other (initials match a word's first letter), at least two words or a single full one. */
    public static function sameName(string $a, string $b): bool
    {
        $x = self::nameWords($a);
        $y = self::nameWords($b);
        if (! $x || ! $y) {
            return false;
        }
        [$short, $long] = count($x) <= count($y) ? [$x, $y] : [$y, $x];
        $hit = 0;
        foreach ($short as $w) {
            $ok = in_array($w, $long, true) || (strlen($w) === 1 && collect($long)->contains(fn ($l) => $l[0] === $w));
            $hit += $ok ? 1 : 0;
        }

        return $hit === count($short) && ($hit >= 2 || count($long) === 1);
    }

    private static function samePlace(?string $pass, ?string $typed): ?bool
    {
        $p = strtoupper(trim((string) $pass));
        $t = strtoupper(trim((string) $typed));
        if ($p === '' || $t === '') {
            return null;
        }
        $code = fn (string $s) => strlen($s) === 3 && isset(self::AIRPORTS[$s]) ? $s : (collect(self::AIRPORTS)->search(fn ($names) => collect(explode(' ', $names))->contains(fn ($n) => str_contains($s, $n))) ?: null);

        return ($code($p) && $code($t)) ? $code($p) === $code($t) : (str_contains($p, $t) || str_contains($t, $p));
    }

    // ------------------------------------------------------------------ bookings ----------------------------------------

    /**
     * The journey segments of an air booking that need a boarding pass: each employee on each air leg of the punched
     * bill (the leg's own employees if it names them), else each employee of the booking on its journey. Guests get
     * no Employee JV, so they need none.
     *
     * @return list<array{key:string, code:string, name:string, pnr:?string, ticket:?string, date:?string, from:?string, to:?string, leg:string, reschedule:bool}>
     */
    public static function segments(BtcCase $c): array
    {
        $emps = BtcFocusExport::persons($c)['employees'];
        if (! $emps && $c->emp_code) {
            $emps = [(string) $c->emp_code => (string) $c->emp_name];
        }
        $byBare = [];
        foreach ($emps as $k => $n) {
            $byBare[preg_replace('/^E0*/', '', strtoupper(trim((string) $k))) ?: (string) $k] = [(string) $k, (string) $n];
        }
        $p = json_decode((string) ($c->punch_json ?? ''), true) ?: [];
        $legs = array_values(array_filter((array) ($p['_t']['legs'] ?? []), function ($r) {
            $m = strtolower((string) ($r['Mode'] ?? ''));

            return $m === '' || str_contains($m, 'air') || str_contains($m, 'flight');
        }));
        [$sf, $st] = array_pad(array_map('trim', preg_split('/\s*(?:-|to|–|>)\s*/i', (string) $c->travel_sector, 2)), 2, null);
        if (! $legs) {
            $legs = [['PNR Number' => $c->pnr, 'Journey Date' => optional($c->travel_date)->toDateString(), 'Journey From' => $sf, 'Journey Upto' => $st]];
        }
        $out = [];
        foreach ($legs as $i => $r) {
            // the leg's employees by code ("1234 - Name, E5678 ..."), as the bill's employee codes
            preg_match_all('/\bE?0*(\d{2,7})\b/i', (string) ($r['Employees'] ?? ''), $mm);
            $who = [];
            foreach (array_unique($mm[1]) as $cd) {
                [$k, $n] = $byBare[$cd] ?? [$cd, ''];
                $who[$k] = $n;
            }
            $who = $who ?: $emps;
            foreach ($who as $code => $name) {
                $out[] = ['key' => substr(md5($c->id.'|'.$i.'|'.$code), 0, 16), 'code' => (string) $code, 'name' => (string) $name,
                    'pnr' => self::pnr($r['PNR Number'] ?? null) ?: self::pnr($c->pnr), 'ticket' => trim((string) ($r['Ticket Number'] ?? '')) ?: null,
                    'date' => self::date($r['Journey Date'] ?? null) ?: optional($c->travel_date)->toDateString(),
                    'from' => trim((string) ($r['Journey From'] ?? '')) ?: $sf, 'to' => trim((string) ($r['Journey Upto'] ?? '')) ?: $st,
                    'leg' => trim(($r['Journey From'] ?? $sf).'-'.($r['Journey Upto'] ?? $st), '-') ?: ('leg '.($i + 1)),
                    'reschedule' => (float) ($r['Reschedule'] ?? 0) > 0 || (float) ($r['Refund'] ?? 0) > 0];
            }
        }

        return $out;
    }

    /** Air bookings that can take a boarding pass. */
    public static function bookings(int $company)
    {
        return BtcCase::where('company_id', $company)->where('boarding_pass_required', 1)->whereNotIn('status', ['cancelled', 'rejected', 'draft']);
    }

    // ------------------------------------------------------------------ matching ----------------------------------------

    /** Compare a pass with every open air segment; set its match status, the reason and the candidates. */
    public static function match(object $row): void
    {
        if (in_array($row->match_status, ['confirmed', 'rejected'], true)) {
            return;
        }
        $upd = ['candidates' => null, 'duplicate_of' => null, 'segment_key' => null, 'emp_code' => null, 'updated_at' => now()];
        // the same passenger, flight and day already in the inbox (another email / upload of the same boarding pass)
        if ($row->pnr && $row->passenger_name) {
            $twin = DB::table('btc_bp_passes')->where('company_id', $row->company_id)->where('id', '!=', $row->id)->where('pnr', $row->pnr)
                ->whereNotIn('match_status', ['duplicate', 'rejected'])->when($row->travel_date, fn ($q) => $q->where('travel_date', $row->travel_date))
                ->when($row->flight_no, fn ($q) => $q->where(fn ($w) => $w->whereNull('flight_no')->orWhere('flight_no', $row->flight_no)))->get()
                ->first(fn ($t) => self::nameKey((string) $t->passenger_name) === self::nameKey((string) $row->passenger_name) && $t->id < $row->id);
            if ($twin) {
                DB::table('btc_bp_passes')->where('id', $row->id)->update($upd + ['match_status' => 'duplicate', 'duplicate_of' => $twin->id,
                    'btc_case_id' => $twin->btc_case_id, 'match_reason' => 'The same boarding pass (PNR, passenger, date) is already in the inbox as #'.$twin->id.'.']);

                return;
            }
        }
        $pnr = $row->pnr ?: $row->hint_pnr;
        $name = (string) ($row->passenger_name ?: $row->hint_name);
        $date = $row->travel_date ?: $row->hint_date;
        // what the boarding pass itself says, as against details typed by the uploader or taken from the booking
        $readOwn = in_array($row->extract_status, ['read', 'partial', 'manual'], true);
        $hinted = [];
        foreach (['pnr' => 'PNR', 'passenger_name' => 'passenger', 'travel_date' => 'date'] as $col => $label) {
            if (! $row->$col && $row->{['pnr' => 'hint_pnr', 'passenger_name' => 'hint_name', 'travel_date' => 'hint_date'][$col]}) {
                $hinted[] = $label;
            }
        }
        if (! $pnr && $name === '') {
            DB::table('btc_bp_passes')->where('id', $row->id)->update($upd + ['match_status' => $row->extract_status === 'pending' ? 'new' : 'review',
                'match_reason' => 'No PNR and no passenger name read - complete them from the boarding pass.']);

            return;
        }
        $q = self::bookings((int) $row->company_id);
        $cases = $pnr ? (clone $q)->where(fn ($w) => $w->where('pnr', $pnr)->orWhere('punch_json', 'like', '%'.$pnr.'%'))->limit(50)->get() : collect();
        if ($cases->isEmpty() && $date) {   // no PNR hit: the bookings around the date, by name
            $cases = (clone $q)->whereBetween('travel_date', [Carbon::parse($date)->subDays(3)->toDateString(), Carbon::parse($date)->addDays(3)->toDateString()])->limit(200)->get();
        }
        if ($row->btc_case_id && ! $cases->contains('id', $row->btc_case_id)) {   // uploaded on a booking
            $cases->push(BtcCase::find($row->btc_case_id));
        }
        $taken = DB::table('btc_bp_passes')->where('match_status', 'confirmed')->whereNotNull('segment_key')->pluck('segment_key')->flip();
        $cands = [];
        foreach ($cases->filter() as $c) {
            foreach (self::segments($c) as $s) {
                $why = [];
                $score = 0;
                $pnrOk = $pnr && $s['pnr'] && $pnr === $s['pnr'];
                $nameOk = $name !== '' && $s['name'] !== '' && self::sameName($name, $s['name']);
                $dateOk = $date && $s['date'] ? ($date === $s['date']) : null;
                $ticketOk = $row->ticket_no && $s['ticket'] ? (preg_replace('/\D/', '', $row->ticket_no) === preg_replace('/\D/', '', $s['ticket'])) : null;
                $fromOk = self::samePlace($row->from_airport, $s['from']);
                $toOk = self::samePlace($row->to_airport, $s['to']);
                $score += $pnrOk ? 50 : 0;
                $score += $nameOk ? 30 : 0;
                $score += $dateOk === true ? 15 : ($dateOk === false ? -10 : 0);
                $score += $ticketOk === true ? 20 : ($ticketOk === false ? -15 : 0);
                $score += ($fromOk === true ? 5 : ($fromOk === false ? -5 : 0)) + ($toOk === true ? 5 : ($toOk === false ? -5 : 0));
                $score += $row->btc_case_id && (int) $row->btc_case_id === (int) $c->id ? 10 : 0;
                if ($score < 40) {
                    continue;
                }
                $why[] = $pnrOk ? 'PNR matches' : ($pnr ? 'PNR differs' : 'no PNR');
                $why[] = $nameOk ? 'passenger is '.$s['name'].' ('.$s['code'].')' : 'passenger name does not match '.($s['name'] ?: $s['code']);
                $why[] = $dateOk === null ? 'date not compared' : ($dateOk ? 'travel date matches' : 'travel date differs ('.$date.' vs '.$s['date'].')');
                if ($ticketOk !== null) {
                    $why[] = $ticketOk ? 'ticket matches' : 'ticket differs';
                }
                if ($fromOk !== null || $toOk !== null) {
                    $why[] = ($fromOk !== false && $toOk !== false) ? 'sector matches' : 'sector differs';
                }
                $cands[] = ['case_id' => $c->id, 'case_no' => $c->case_no, 'key' => $s['key'], 'code' => $s['code'], 'name' => $s['name'], 'leg' => $s['leg'], 'date' => $s['date'],
                    'score' => $score, 'why' => implode(', ', $why), 'taken' => isset($taken[$s['key']]), 'pnr' => $pnrOk, 'person' => $nameOk, 'day' => $dateOk,
                    'cancelled' => in_array($c->status, ['cancelled'], true) || $s['reschedule']];
            }
        }
        usort($cands, fn ($a, $b) => $b['score'] <=> $a['score']);
        $cands = array_slice($cands, 0, 6);
        $free = array_values(array_filter($cands, fn ($x) => ! $x['taken']));
        $top = $free[0] ?? null;
        $tie = $top && count(array_filter($free, fn ($x) => $x['score'] >= $top['score'] - 5)) > 1;
        if (! $cands) {
            $st = 'unmatched';
            $reason = $pnr ? 'No air booking with PNR '.$pnr.($name ? ' for '.$name : '').'.' : 'No air booking for '.$name.($date ? ' around '.$date : '').'.';
        } elseif (! $free) {
            $st = 'duplicate';
            $reason = 'This passenger\'s segment is already verified with another boarding pass ('.$cands[0]['case_no'].', '.$cands[0]['leg'].').';
        } elseif ($tie) {
            $st = 'multiple';
            $reason = 'Several passengers / segments fit: '.implode('; ', array_map(fn ($x) => $x['case_no'].' '.$x['name'].' '.$x['leg'], array_slice($free, 0, 3))).'. Choose one.';
        } elseif ($top['cancelled']) {
            $st = 'review';
            $reason = 'The booking was cancelled / rescheduled or has a refund - check: '.$top['why'].'.';
        } elseif ($top['pnr'] && $top['person'] && $top['day'] !== false) {
            $st = $top['day'] === true ? 'exact' : 'probable';
            $reason = $top['why'].'.';
        } elseif ($top['person'] && $top['day'] === true) {
            $st = 'probable';
            $reason = $top['why'].'.';
        } else {
            $st = 'review';
            $reason = $top['why'].'.';
        }
        // a match resting on typed / booking details and not on the boarding pass is never exact or probable: Finance
        // opens the file and checks (a wrong boarding pass uploaded on a booking must not look verified)
        if ($hinted && $cands) {
            $st = in_array($st, ['exact', 'probable'], true) ? 'review' : $st;
            $reason = ($readOwn ? 'The '.implode(', ', $hinted).' could not be read from the boarding pass' : 'Nothing could be read from the boarding pass')
                .' - matched on the typed / booking details only; open the file and check, or correct the details. '.$reason;
        }
        if ($row->pnr && $row->hint_pnr && $row->pnr !== $row->hint_pnr) {
            $reason = 'The boarding pass PNR '.$row->pnr.' is not the PNR given with the upload ('.$row->hint_pnr.'). '.$reason;
        }
        DB::table('btc_bp_passes')->where('id', $row->id)->update(array_merge($upd, ['match_status' => $st, 'match_reason' => mb_substr($reason, 0, 500),
            'candidates' => json_encode($cands), 'btc_case_id' => $top['case_id'] ?? $row->btc_case_id, 'segment_key' => in_array($st, ['exact', 'probable', 'review'], true) ? ($top['key'] ?? null) : null,
            'emp_code' => in_array($st, ['exact', 'probable', 'review'], true) ? ($top['code'] ?? null) : null]));
    }

    /** Re-match everything not yet confirmed (after a new booking, a correction, a confirmation). */
    public static function rematch(int $company, int $limit = 300, ?array $only = null): void
    {
        foreach (DB::table('btc_bp_passes')->where('company_id', $company)->whereNotIn('match_status', ['confirmed', 'rejected'])->where('extract_status', '!=', 'pending')
            ->when($only, fn ($q) => $q->whereIn('match_status', $only))->orderByDesc('id')->limit($limit)->get() as $r) {
            self::match($r);
        }
    }

    // ------------------------------------------------------------------ Finance -----------------------------------------

    /**
     * Confirm passes (Finance). Each must point at a booking segment ($pick overrides: [pass id => "caseId|segmentKey"]).
     * A pass is not confirmed before its travel date (a web check-in pass can arrive before the journey).
     *
     * @return array{done: int, released: list<string>, skipped: list<string>}
     */
    public static function confirm(array $ids, $user, array $pick = [], string $remark = ''): array
    {
        $out = ['done' => 0, 'released' => [], 'skipped' => []];
        foreach (DB::table('btc_bp_passes')->whereIn('id', $ids)->get() as $r) {
            $caseId = (int) $r->btc_case_id;
            $key = (string) $r->segment_key;
            $code = (string) $r->emp_code;
            $manual = false;
            if (! empty($pick[$r->id]) && str_contains((string) $pick[$r->id], '|')) {
                [$caseId, $key] = explode('|', (string) $pick[$r->id], 2);
                $caseId = (int) $caseId;
                $manual = true;
            }
            $c = $caseId ? BtcCase::find($caseId) : null;
            $seg = $c ? collect(self::segments($c))->firstWhere('key', $key) : null;
            if (! $c || ! $seg) {
                $out['skipped'][] = '#'.$r->id.': choose the booking and passenger first';
                continue;
            }
            if (in_array($r->match_status, ['confirmed', 'rejected', 'duplicate'], true) && ! $manual) {
                $out['skipped'][] = '#'.$r->id.': '.self::MATCH[$r->match_status];
                continue;
            }
            $day = $r->travel_date ?: $seg['date'];
            if ($day && Carbon::parse($day)->isAfter(today())) {
                $out['skipped'][] = '#'.$r->id.': travel date '.Carbon::parse($day)->format('d-m-Y').' is still ahead - a boarding pass is not proof of travel before the journey';
                continue;
            }
            if (DB::table('btc_bp_passes')->where('segment_key', $key)->where('match_status', 'confirmed')->where('id', '!=', $r->id)->exists()) {
                $out['skipped'][] = '#'.$r->id.': '.$seg['name'].' '.$seg['leg'].' is already verified with another boarding pass';
                continue;
            }
            DB::transaction(function () use ($r, $c, $seg, $key, $user, $manual, $remark) {
                DB::table('btc_bp_passes')->where('id', $r->id)->update(['match_status' => 'confirmed', 'btc_case_id' => $c->id, 'segment_key' => $key, 'emp_code' => $seg['code'],
                    'confirmed_at' => now(), 'confirmed_by' => mb_substr((string) ($user->name ?? 'system'), 0, 120), 'updated_at' => now(),
                    'match_reason' => mb_substr(($manual ? 'Matched by hand by '.($user->name ?? '').'. ' : '').($remark !== '' ? $remark.'. ' : '').(string) $r->match_reason, 0, 500)]);
                // the boarding pass file on the booking too (as the case upload did)
                if (! str_starts_with((string) $r->source_ref, 'case file') && ! BtcCaseFile::where('btc_case_id', $c->id)->where('kind', 'boarding_pass')->where('file_path', $r->file_path)->exists()) {
                    BtcCaseFile::create(['btc_case_id' => $c->id, 'kind' => 'boarding_pass', 'file_path' => $r->file_path, 'file_name' => mb_substr((string) $r->file_name, 0, 255),
                        'mime' => str_ends_with($r->file_path, '.pdf') ? 'application/pdf' : 'image/'.pathinfo($r->file_path, PATHINFO_EXTENSION), 'uploaded_by' => $user->id ?? null]);
                }
                if (! $c->boarding_pass_received_on) {
                    BtcCase::whereKey($c->id)->update(['boarding_pass_received_on' => today()->toDateString()]);
                }
                BtcCaseLog::create(['btc_case_id' => $c->id, 'action' => 'boarding_pass_verified', 'from_status' => $c->status, 'to_status' => $c->status,
                    'remark' => 'Boarding pass verified: '.$seg['name'].' ('.$seg['code'].') '.$seg['leg'].' '.($seg['date'] ?? '').' - inbox #'.$r->id.($manual ? ' (matched by hand)' : ''),
                    'user_id' => $user->id ?? null, 'user_name' => mb_substr((string) ($user->name ?? 'system'), 0, 150)]);
            });
            $out['done']++;
            if (self::release($c->fresh(), $user)) {
                $out['released'][] = $c->case_no;
            }
        }

        return $out;
    }

    /** Verified segments of a booking against those it needs. */
    public static function progress(BtcCase $c): array
    {
        $segs = self::segments($c);
        $done = DB::table('btc_bp_passes')->where('btc_case_id', $c->id)->where('match_status', 'confirmed')->whereIn('segment_key', array_column($segs, 'key'))->count();

        return ['need' => count($segs), 'done' => $done];
    }

    /**
     * Every employee segment verified: the booking is verified, its Employee JV leaves the hold and - when the vendor JV
     * is already exported - gets its DocNo now (generated; exported with the next Employee JV file). Not before.
     */
    public static function release(BtcCase $c, $user, bool $force = false, string $why = ''): bool
    {
        if ($c->bp_verified_at) {
            return false;
        }
        $p = self::progress($c);
        if (! $force && ($p['need'] === 0 || $p['done'] < $p['need'])) {
            return false;
        }
        BtcCase::whereKey($c->id)->update(['bp_verified_at' => now(), 'bp_verified_by' => mb_substr((string) ($user->name ?? 'system'), 0, 120),
            'ejv_status' => 'ready', 'ejv_status_at' => now(), 'ejv_status_note' => $force ? mb_substr('Released by hand: '.$why, 0, 500) : null]);
        BtcCaseLog::create(['btc_case_id' => $c->id, 'action' => 'employee_jv_released', 'from_status' => $c->status, 'to_status' => $c->status,
            'remark' => ($force ? 'Employee JV released by Finance without every boarding pass ('.$p['done'].' of '.$p['need'].'): '.$why : 'All boarding passes verified ('.$p['done'].' of '.$p['need'].') - Employee JV released'),
            'user_id' => $user->id ?? null, 'user_name' => mb_substr((string) ($user->name ?? 'system'), 0, 150)]);
        $c = $c->fresh();
        if ($c->focus_jv_doc && ! $c->focus_ejv_doc) {
            $res = (new BtcFocusExport)->employeeJv(collect([$c]), true);
            $chk = collect($res['check'])->first();
            if ($chk && $chk['result'] !== 'Pass') {
                BtcCase::whereKey($c->id)->update(['ejv_status_note' => mb_substr('Not generated: '.$chk['problems'], 0, 500)]);
            }
        }

        return true;
    }

    /** Finance corrects what was read (or fills what could not be). */
    public static function correct(object $r, array $d, $user): void
    {
        DB::table('btc_bp_passes')->where('id', $r->id)->update(['passenger_name' => mb_substr(trim((string) ($d['passenger_name'] ?? '')), 0, 120) ?: null,
            'pnr' => self::pnr($d['pnr'] ?? null), 'ticket_no' => mb_substr(trim((string) ($d['ticket_no'] ?? '')), 0, 30) ?: null,
            'flight_no' => mb_substr(strtoupper(trim((string) ($d['flight_no'] ?? ''))), 0, 20) ?: null, 'travel_date' => self::date($d['travel_date'] ?? null),
            'from_airport' => mb_substr(strtoupper(trim((string) ($d['from_airport'] ?? ''))), 0, 60) ?: null, 'to_airport' => mb_substr(strtoupper(trim((string) ($d['to_airport'] ?? ''))), 0, 60) ?: null,
            'extract_status' => 'manual', 'extract_note' => 'Corrected by '.($user->name ?? '').' on '.now()->format('d-m-Y H:i'), 'match_status' => 'new', 'updated_at' => now()]);
        self::match(DB::table('btc_bp_passes')->find($r->id));
    }

    public static function reject(array $ids, string $why, $user): int
    {
        return DB::table('btc_bp_passes')->whereIn('id', $ids)->where('match_status', '!=', 'confirmed')->update(['match_status' => 'rejected',
            'match_reason' => mb_substr('Rejected by '.($user->name ?? '').': '.$why, 0, 500), 'updated_at' => now()]);
    }

    // ------------------------------------------------------------------ upload links ------------------------------------

    /** A new upload link (the token is shown once; only its hash is kept). */
    public static function newLink(int $company, string $label, int $days, $user): string
    {
        $token = bin2hex(random_bytes(20));
        DB::table('btc_bp_links')->insert(['company_id' => $company, 'token_hash' => hash('sha256', $token), 'label' => mb_substr($label, 0, 120),
            'expires_at' => now()->addDays(max(1, min(365, $days))), 'active' => true, 'created_by' => mb_substr((string) ($user->name ?? ''), 0, 120), 'created_at' => now(), 'updated_at' => now()]);

        return $token;
    }

    public static function link(string $token): ?object
    {
        if (! preg_match('/^[a-f0-9]{40}$/', $token) || ! Schema::hasTable('btc_bp_links')) {
            return null;
        }
        $l = DB::table('btc_bp_links')->where('token_hash', hash('sha256', $token))->first();

        return $l && $l->active && (! $l->expires_at || Carbon::parse($l->expires_at)->isFuture()) ? $l : null;
    }
}
