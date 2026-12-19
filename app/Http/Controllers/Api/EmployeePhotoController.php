<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * PHOTO-SELF-01 (19 Dec 2026, points 150 / 160): employee photos are read by Xeasy itself from the HR photo store
 * (Employee_Image/<company>/<code>.jpg) - HRIMS's /file-view needs an HRIMS login since its audit fix M-09, so the
 * old photo address showed nothing. The link is signed with Xeasy's own app key (no new key, nothing shared with
 * HRIMS); an unsigned or altered link gets 403. Photos only, read-only, kept on this server for a day.
 */
class EmployeePhotoController extends Controller
{
    public function show(int $cid, string $ec)
    {
        if ($cid <= 0 || $cid > 99 || ! preg_match('/^[A-Za-z0-9_-]{1,20}$/', $ec)) {
            abort(404);
        }
        $cacheRel = "photo-cache/{$cid}/{$ec}.jpg";
        $local = Storage::disk('local');
        $bytes = null;
        if ($local->exists($cacheRel) && (time() - $local->lastModified($cacheRel)) < 86400) {
            $bytes = $local->get($cacheRel);
        } else {
            try {
                $disk = self::photoDisk();
                $path = "Employee_Image/{$cid}/{$ec}.jpg";
                if ($disk && $disk->exists($path)) {
                    $bytes = $disk->get($path);
                    $local->put($cacheRel, $bytes);
                }
            } catch (\Throwable $e) {
                Log::warning('PHOTO-SELF-01: '.$e->getMessage());
                if ($local->exists($cacheRel)) {
                    $bytes = $local->get($cacheRel);   // store unreachable: an older copy is better than none
                }
            }
        }
        if ($bytes === null || $bytes === '') {
            return response()->file(public_path('custom/no_user.png'), ['Cache-Control' => 'private, max-age=3600']);
        }

        return response($bytes, 200, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** The HR photo store: the s3 disk's account, the HR bucket (config app.employee_photo_bucket). */
    public static function photoDisk()
    {
        $bucket = (string) config('app.employee_photo_bucket');
        if ($bucket === '') {
            return null;
        }
        $cfg = config('filesystems.disks.s3');
        $cfg['bucket'] = $bucket;
        unset($cfg['url']);

        return Storage::build($cfg);
    }
}
