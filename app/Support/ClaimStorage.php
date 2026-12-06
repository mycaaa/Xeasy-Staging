<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

/**
 * S3-FOLDER-01 (13 Nov 2026): claim files are stored per company:
 *   VNR (company 1) -> xeasy/   VVNR (11) -> xeasy_vvnr/   any other company -> xeasy/
 * (settable: CLAIM_FILES_PREFIX_VNR / _VVNR / _DEFAULT). Files stored before the change stay where they are
 * (Expense/ for VNR and Nursery, VVNR_Expense/ for VVNR). A file asked for under one of these folders that is not
 * there is looked for under the others (S3-FOLDER-02: the company's new folder is always tried first), so old files keep opening and screens that still build the old path find
 * the new files. Paths below the folder are unchanged: {folder}/{yearId}/{employeeId}/{file}.
 */
class ClaimStorage
{
    private static array $resolved = [];

    private static array $located = [];

    public static function company(?int $companyId = null): int
    {
        if ($companyId) {
            return $companyId;
        }
        try {
            return (int) (request()?->input('ComId') ?: session('company_id') ?: 1);
        } catch (\Throwable $e) {
            return 1;
        }
    }

    /** Folder new files of a company go to. */
    public static function prefix(?int $companyId = null): string
    {
        $c = self::company($companyId);
        $map = (array) config('filesystems.claim_prefixes', []);

        return trim((string) ($map[$c] ?? config('filesystems.claim_prefix_default', 'xeasy')), '/') ?: 'xeasy';
    }

    /** Folder the company's files were stored in before the change. */
    public static function legacyPrefix(?int $companyId = null): string
    {
        return self::company($companyId) === 11 ? 'VVNR_Expense' : 'Expense';
    }

    /** Every folder claim files may be in: the company's new and old folder first. */
    public static function prefixes(?int $companyId = null): array
    {
        $all = array_merge([self::prefix($companyId), self::legacyPrefix($companyId)], array_values((array) config('filesystems.claim_prefixes', [])),
            [(string) config('filesystems.claim_prefix_default', 'xeasy'), 'Expense', 'VVNR_Expense']);

        return array_values(array_unique(array_filter(array_map(fn ($p) => trim((string) $p, '/'), $all))));
    }

    /** {folder}/{yearId}/{empId}/{file} for a new file. */
    public static function path(int $yearId, int $empId, string $name, ?int $companyId = null): string
    {
        return self::prefix($companyId)."/{$yearId}/{$empId}/{$name}";
    }

    /** The same path under the other folders (empty when the path is not under a claim folder). */
    public static function alternatives(string $path): array
    {
        $path = ltrim($path, '/');
        foreach (self::prefixes() as $p) {
            if (str_starts_with($path, $p.'/')) {
                $rest = substr($path, strlen($p) + 1);

                return array_values(array_filter(array_map(fn ($q) => $q.'/'.$rest, self::prefixes()), fn ($x) => $x !== $path));
            }
        }

        return [];
    }

    /** Where the file actually is (the path itself when it exists or nothing else does). */
    public static function resolve(string $path, string $disk = 's3'): string
    {
        if ($path === '' || ! config('filesystems.claim_resolve', true)) {
            return $path;
        }
        $key = $disk.'|'.$path;
        if (isset(self::$resolved[$key])) {
            return self::$resolved[$key];
        }
        $alts = self::alternatives($path);
        if (! $alts) {
            return self::$resolved[$key] = $path;
        }
        try {
            $d = Storage::disk($disk);
            // S3-FOLDER-02 (15 Nov 2026): the company's new folder (xeasy/, xeasy_vvnr/) first - a file copied there is
            // read from there even when the screen still builds the old Expense/ path; then the path as given,
            // then the other folders
            $new = self::prefix().'/';
            foreach ($alts as $a) {
                if (str_starts_with($a, $new) && $d->exists($a)) {
                    return self::$resolved[$key] = $a;
                }
            }
            if ($d->exists($path)) {
                return self::$resolved[$key] = $path;
            }
            foreach ($alts as $a) {
                if ($d->exists($a)) {
                    return self::$resolved[$key] = $a;
                }
            }
        } catch (\Throwable $e) {
            Log::warning('ClaimStorage resolve: '.$e->getMessage());
        }

        return self::$resolved[$key] = $path;
    }

    /**
     * 6 Dec 2026 (go-live speed): where the file is, or null when it is in none of the claim folders.
     * Remembered: a found file for 30 days, a missing one for 10 minutes (it may still be uploaded). Each check
     * is a network call to S3, and a list of 70 claims with two photos each made about 300 of them (25 s).
     */
    public static function locate(string $path, string $disk = 's3'): ?string
    {
        if ($path === '') {
            return null;
        }
        $key = 'cs_loc|'.$disk.'|'.md5($path);
        if (array_key_exists($key, self::$located)) {
            return self::$located[$key];
        }
        try {
            $hit = Cache::store('file')->get($key);
        } catch (\Throwable $e) {
            $hit = null;
        }
        if ($hit !== null) {
            return self::$located[$key] = ($hit === '' ? null : $hit);
        }
        $found = null;
        try {
            $real = self::resolve($path, $disk);
            $found = Storage::disk($disk)->exists($real) ? $real : null;
        } catch (\Throwable $e) {
            Log::warning('ClaimStorage locate: '.$e->getMessage());

            return null;   // not remembered: S3 may only be unreachable for a moment
        }
        self::remember($key, $found);

        return self::$located[$key] = $found;
    }

    /**
     * Checks many files at once (parallel S3 requests), so a list page needs one round trip instead of hundreds.
     * Anything it cannot settle is left for locate() to check the usual way.
     */
    public static function primeLocate(array $paths, string $disk = 's3'): void
    {
        $todo = [];
        foreach (array_unique(array_filter($paths)) as $path) {
            $key = 'cs_loc|'.$disk.'|'.md5($path);
            if (array_key_exists($key, self::$located)) {
                continue;
            }
            try {
                $hit = Cache::store('file')->get($key);
            } catch (\Throwable $e) {
                $hit = null;
            }
            if ($hit !== null) {
                self::$located[$key] = $hit === '' ? null : $hit;
                continue;
            }
            $todo[$key] = $path;
        }
        if (! $todo) {
            return;
        }
        try {
            $fs = Storage::disk($disk);
            if (! method_exists($fs, 'getClient')) {
                return;   // local disk: checks are cheap
            }
            $client = $fs->getClient();
            $bucket = (string) config("filesystems.disks.{$disk}.bucket");
            $root = trim((string) config("filesystems.disks.{$disk}.root", ''), '/');
            $new = self::prefix().'/';
            $cands = [];
            foreach ($todo as $key => $path) {
                $alts = self::alternatives($path);
                $order = array_merge(array_filter($alts, fn ($a) => str_starts_with($a, $new)), [ltrim($path, '/')], array_filter($alts, fn ($a) => ! str_starts_with($a, $new)));
                $cands[$key] = array_values(array_unique($order));
            }
            $exists = [];
            $errors = false;
            $gen = function () use ($cands, $client, $bucket, $root, &$exists, &$errors) {
                foreach ($cands as $list) {
                    foreach ($list as $c) {
                        yield $client->headObjectAsync(['Bucket' => $bucket, 'Key' => ($root !== '' ? $root.'/' : '').$c])
                            ->then(function () use ($c, &$exists) {
                                $exists[$c] = true;
                            }, function ($e) use ($c, &$exists, &$errors) {
                                $code = method_exists($e, 'getStatusCode') ? (int) $e->getStatusCode() : 0;
                                if ($code === 404 || $code === 403) {
                                    $exists[$c] = false;
                                } else {
                                    $errors = true;
                                }
                            });
                    }
                }
            };
            \GuzzleHttp\Promise\Each::ofLimit($gen(), 25)->wait();
            foreach ($cands as $key => $list) {
                $found = null;
                $settled = true;
                foreach ($list as $c) {
                    if (! array_key_exists($c, $exists)) {
                        $settled = false;
                        break;
                    }
                    if ($exists[$c]) {
                        $found = $c;
                        break;
                    }
                }
                if ($settled) {
                    self::remember($key, $found);
                    self::$located[$key] = $found;
                }
            }
        } catch (\Throwable $e) {
            Log::warning('ClaimStorage primeLocate: '.$e->getMessage());
        }
    }

    private static function remember(string $key, ?string $found): void
    {
        try {
            Cache::store('file')->put($key, $found ?? '', $found !== null ? now()->addDays(30) : now()->addMinutes(10));
        } catch (\Throwable $e) {
        }
    }
}
