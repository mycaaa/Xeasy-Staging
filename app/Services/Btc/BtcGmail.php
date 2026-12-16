<?php

namespace App\Services\Btc;

use Carbon\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Point 97 section 3 (16 Dec 2026): the boarding-pass Gmail mailbox, read with Google's own sign-in (OAuth, read-only
 * Gmail access). Finance connects it once ("Connect Gmail" - the mailbox owner signs in at Google); only an encrypted
 * refresh token is kept, no password. Each sync reads mail with PDF / image attachments since the last sync (the first
 * one from the chosen start date), puts every attachment into the boarding pass inbox, and remembers each message, so
 * nothing is imported twice; a message that failed is tried again on the next sync.
 *
 * Needs, in .env: GOOGLE_BP_CLIENT_ID and GOOGLE_BP_CLIENT_SECRET of a Google Cloud OAuth client (Web application) with
 * the redirect address <xeasy>/btc/boarding-recon/gmail/callback and the Gmail API switched on.
 */
class BtcGmail
{
    private const API = 'https://gmail.googleapis.com/gmail/v1/users/me';

    public static function configured(): bool
    {
        return (string) config('btc.gmail.client_id') !== '' && (string) config('btc.gmail.client_secret') !== '';
    }

    public static function account(): ?object
    {
        return DB::table('btc_bp_gmail')->orderBy('id')->first();
    }

    public static function connected(): bool
    {
        $a = self::account();

        return $a && $a->refresh_token;
    }

    public static function redirect(): string
    {
        return route('btc.bp.gmail.callback');
    }

    public static function authUrl(string $state): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query(['client_id' => config('btc.gmail.client_id'), 'redirect_uri' => self::redirect(),
            'response_type' => 'code', 'scope' => 'https://www.googleapis.com/auth/gmail.readonly', 'access_type' => 'offline', 'prompt' => 'consent',
            'login_hint' => (string) config('btc.gmail.mailbox'), 'state' => $state]);
    }

    /** The code Google sent back: keep the refresh token (encrypted) and the mailbox address. */
    public static function connect(string $code, string $importFrom, $user): string
    {
        $r = Http::asForm()->timeout(30)->post('https://oauth2.googleapis.com/token', ['code' => $code, 'client_id' => config('btc.gmail.client_id'),
            'client_secret' => config('btc.gmail.client_secret'), 'redirect_uri' => self::redirect(), 'grant_type' => 'authorization_code']);
        $j = $r->json() ?: [];
        if (! $r->successful() || empty($j['refresh_token'])) {
            throw new RuntimeException('Google did not give access ('.($j['error_description'] ?? $j['error'] ?? 'HTTP '.$r->status()).').');
        }
        $email = (string) (Http::withToken($j['access_token'])->timeout(30)->get(self::API.'/profile')->json('emailAddress') ?? '');
        $row = ['email' => $email, 'refresh_token' => Crypt::encryptString($j['refresh_token']), 'import_from' => $importFrom, 'connected_by' => mb_substr((string) ($user->name ?? ''), 0, 120),
            'last_sync_note' => null, 'updated_at' => now()];
        if ($a = self::account()) {
            DB::table('btc_bp_gmail')->where('id', $a->id)->update($row);
        } else {
            DB::table('btc_bp_gmail')->insert($row + ['created_at' => now()]);
        }

        return $email;
    }

    public static function disconnect(): void
    {
        DB::table('btc_bp_gmail')->update(['refresh_token' => null, 'updated_at' => now()]);
    }

    private static function token(): string
    {
        $a = self::account();
        if (! $a || ! $a->refresh_token) {
            throw new RuntimeException('Gmail is not connected.');
        }
        $r = Http::asForm()->timeout(30)->post('https://oauth2.googleapis.com/token', ['client_id' => config('btc.gmail.client_id'),
            'client_secret' => config('btc.gmail.client_secret'), 'refresh_token' => Crypt::decryptString($a->refresh_token), 'grant_type' => 'refresh_token']);
        if (! $r->successful() || ! $r->json('access_token')) {
            throw new RuntimeException('Gmail access was refused ('.($r->json('error_description') ?? $r->json('error') ?? 'HTTP '.$r->status()).') - connect Gmail again.');
        }

        return (string) $r->json('access_token');
    }

    /**
     * Read new mail into the inbox.
     *
     * @return array{messages:int, files:int, duplicates:int, failed:int, note:string}
     */
    public static function sync(int $company, int $maxMessages = 25): array
    {
        $out = ['messages' => 0, 'files' => 0, 'duplicates' => 0, 'failed' => 0, 'note' => ''];
        $a = self::account();
        try {
            $tok = self::token();
            $from = $a->last_sync_at ? Carbon::parse($a->last_sync_at)->subDays(2) : Carbon::parse($a->import_from ?: now()->subDays(30));
            $ids = [];
            $page = null;
            do {
                $res = Http::withToken($tok)->timeout(30)->get(self::API.'/messages', array_filter(['q' => 'has:attachment after:'.$from->format('Y/m/d'),
                    'maxResults' => 50, 'pageToken' => $page]));
                if (! $res->successful()) {
                    throw new RuntimeException('Gmail list failed (HTTP '.$res->status().').');
                }
                foreach ((array) $res->json('messages', []) as $m) {
                    $ids[] = $m['id'];
                }
                $page = $res->json('nextPageToken');
            } while ($page && count($ids) < 500);
            $done = DB::table('btc_bp_emails')->whereIn('message_id', $ids)->where('status', '!=', 'failed')->pluck('message_id')->flip();
            $todo = array_slice(array_values(array_filter(array_reverse($ids), fn ($id) => ! isset($done[$id]))), 0, $maxMessages);   // oldest first
            foreach ($todo as $id) {
                $out['messages']++;
                try {
                    [$files, $dups, $info] = self::message($tok, $id, $company);
                    $out['files'] += $files;
                    $out['duplicates'] += $dups;
                    DB::table('btc_bp_emails')->updateOrInsert(['message_id' => $id], $info + ['status' => $files + $dups ? 'done' : 'skipped', 'note' => $files + $dups ? null : 'No PDF / image attachment',
                        'updated_at' => now(), 'created_at' => now()]);
                } catch (\Throwable $e) {
                    $out['failed']++;
                    DB::table('btc_bp_emails')->updateOrInsert(['message_id' => $id], ['status' => 'failed', 'note' => mb_substr($e->getMessage(), 0, 500), 'updated_at' => now(), 'created_at' => now()]);
                }
            }
            $left = count(array_filter($ids, fn ($id) => ! isset($done[$id]))) - count($todo);
            $out['note'] = $left > 0 ? $left.' more message(s) - press Sync Emails again.' : '';
            DB::table('btc_bp_gmail')->where('id', $a->id)->update(['last_sync_at' => $left > 0 ? $a->last_sync_at : now(), 'updated_at' => now(),
                'last_sync_note' => mb_substr("{$out['messages']} message(s), {$out['files']} new file(s), {$out['duplicates']} already in, {$out['failed']} failed. ".$out['note'], 0, 500)]);
        } catch (\Throwable $e) {
            $out['note'] = $e->getMessage();
            if ($a) {
                DB::table('btc_bp_gmail')->where('id', $a->id)->update(['last_sync_note' => mb_substr('Sync failed: '.$e->getMessage(), 0, 500), 'updated_at' => now()]);
            }
            Log::warning('btc gmail sync', ['error' => $e->getMessage()]);
        }

        return $out;
    }

    /** One message: its PDF / image attachments into the inbox. */
    private static function message(string $tok, string $id, int $company): array
    {
        $m = Http::withToken($tok)->timeout(30)->get(self::API.'/messages/'.$id, ['format' => 'full'])->throw()->json();
        $h = collect($m['payload']['headers'] ?? [])->mapWithKeys(fn ($x) => [strtolower($x['name']) => $x['value']]);
        $info = ['subject' => mb_substr((string) ($h['subject'] ?? ''), 0, 250), 'sender' => mb_substr((string) ($h['from'] ?? ''), 0, 190),
            'received_at' => isset($m['internalDate']) ? Carbon::createFromTimestampMs((int) $m['internalDate'])->timezone(config('app.timezone')) : null];
        $parts = [];
        $walk = function ($p) use (&$walk, &$parts) {
            if (! empty($p['filename']) && ! empty($p['body']['attachmentId'])) {
                $parts[] = $p;
            }
            foreach ((array) ($p['parts'] ?? []) as $q) {
                $walk($q);
            }
        };
        $walk($m['payload'] ?? []);
        $files = 0;
        $dups = 0;
        foreach ($parts as $p) {
            $ext = strtolower(pathinfo((string) $p['filename'], PATHINFO_EXTENSION));
            if (! in_array($ext, ['pdf', 'jpg', 'jpeg', 'png'], true)) {
                continue;
            }
            if ($ext !== 'pdf' && (int) ($p['body']['size'] ?? 0) < 15000) {   // logos / signature images
                continue;
            }
            $data = Http::withToken($tok)->timeout(60)->get(self::API.'/messages/'.$id.'/attachments/'.$p['body']['attachmentId'])->throw()->json('data');
            $bytes = base64_decode(strtr((string) $data, '-_', '+/'));
            [, $dup] = BtcBoarding::ingest($company, $bytes, (string) $p['filename'], 'gmail', ['ref' => $id, 'sender' => $info['sender'], 'subject' => $info['subject'],
                'received_at' => $info['received_at']]);
            $dup ? $dups++ : $files++;
        }

        return [$files, $dups, $info + ['attachments' => count($parts)]];
    }
}
