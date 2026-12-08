<?php

namespace App\Services\Claims;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 8 Dec 2026 (testing point 78): an activity bill keeps its files in the activity detail table
 * (y{year}_g7_expensefilldata, one JSON list per expense head: file_<head>). The draft list (app and web) and
 * other bill lists show a claim's files from the claim's own columns Img_1..Img_3 (photos) and Img_4/Img_5
 * (PDFs), which stayed empty for activity bills - so since activity bills go to Data Punching (26 Nov, point 26)
 * they showed in Draft with "No image / No file". The files are in the employee's usual bill folder, so the
 * claim's columns can simply name them.
 */
class ActivityFiles
{
    private const PHOTO = ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'webp', 'heic'];

    /** All file names of an activity bill, in head order. */
    public static function names(string $conn, int $yearId, int $expId): array
    {
        $row = DB::connection($conn)->table("y{$yearId}_g7_expensefilldata")->where('ExpId', $expId)->first();
        $names = [];
        foreach ((array) $row as $col => $val) {
            if (str_starts_with((string) $col, 'file_') && $val !== null && $val !== '') {
                foreach ((array) json_decode((string) $val, true) as $n) {
                    if (is_string($n) && trim($n) !== '') {
                        $names[] = trim($n);
                    }
                }
            }
        }

        return array_values(array_unique($names));
    }

    /** Writes the first three photos to Img_1..Img_3 and the first two PDFs to Img_4/Img_5 of the claim. */
    public static function syncToClaim(string $conn, int $yearId, int $expId): void
    {
        if ($expId <= 0) {
            return;
        }
        try {
            $photos = [];
            $pdfs = [];
            foreach (self::names($conn, $yearId, $expId) as $n) {
                $ext = strtolower(pathinfo($n, PATHINFO_EXTENSION));
                if ($ext === 'pdf') {
                    $pdfs[] = $n;
                } elseif (in_array($ext, self::PHOTO, true)) {
                    $photos[] = $n;
                }
            }
            DB::connection($conn)->table("y{$yearId}_expenseclaims")->where('ExpId', $expId)->update([
                'Img_1' => $photos[0] ?? '', 'Img_2' => $photos[1] ?? '', 'Img_3' => $photos[2] ?? '',
                'Img_4' => $pdfs[0] ?? '', 'Img_5' => $pdfs[1] ?? '',
            ]);
        } catch (\Throwable $e) {
            Log::warning("ActivityFiles sync ExpId {$expId}: ".$e->getMessage());
        }
    }
}
