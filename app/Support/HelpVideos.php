<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * HELP-01 (testing point 127, 17 Dec 2026): the help & training videos of config/help_videos.php - which ones a user
 * may see, which belong to the screen being viewed, and whether the video file is on the server yet.
 */
class HelpVideos
{
    /** All videos the user may see, each with url / poster / ready added. */
    public static function forUser($user): array
    {
        $out = [];
        foreach ((array) config('help_videos.videos', []) as $v) {
            if (self::allowed($user, $v['permission'] ?? null)) {
                $out[] = self::withFile($v);
            }
        }

        return $out;
    }

    /** Videos for the screen at $path (no leading slash), for the Help button. */
    public static function forPath($user, string $path): array
    {
        $path = trim($path, '/');
        $hits = [];
        foreach (self::forUser($user) as $v) {
            foreach ((array) ($v['screens'] ?? []) as $s) {
                $s = trim($s, '/');
                if ($s !== '' && ($path === $s || str_starts_with($path, $s.'/'))) {
                    $hits[] = $v;
                    break;
                }
            }
        }

        return $hits;
    }

    /** Videos grouped by role, roles in config order, empty roles left out. */
    public static function grouped($user, ?string $platform = null): array
    {
        $roles = (array) config('help_videos.roles', []);
        $groups = [];
        foreach (self::forUser($user) as $v) {
            if ($platform && ($v['platform'] ?? 'web') !== $platform) {
                continue;
            }
            $groups[$v['role']][] = $v;
        }
        $out = [];
        foreach ($roles as $key => $role) {
            if (! empty($groups[$key])) {
                $out[$key] = $role + ['videos' => $groups[$key]];
            }
        }

        return $out;
    }

    public static function withFile(array $v): array
    {
        $dir = trim((string) config('help_videos.path', 'help-videos'), '/');
        $file = public_path($dir.'/'.$v['id'].'.mp4');
        $v['ready'] = is_file($file);
        $v['url'] = $v['ready'] ? asset($dir.'/'.$v['id'].'.mp4').'?v='.filemtime($file) : null;
        $poster = public_path($dir.'/'.$v['id'].'.jpg');
        $v['poster'] = is_file($poster) ? asset($dir.'/'.$v['id'].'.jpg').'?v='.filemtime($poster) : null;
        $v['minutes'] = null;
        $meta = public_path($dir.'/'.$v['id'].'.json');
        if (is_file($meta)) {
            $m = json_decode((string) @file_get_contents($meta), true);
            if (! empty($m['seconds'])) {
                $v['minutes'] = max(1, (int) round($m['seconds'] / 60));
            }
        }

        return $v;
    }

    private static function allowed($user, $permission): bool
    {
        if (empty($permission)) {
            return true;
        }
        if (! $user) {
            return false;
        }
        try {
            if (method_exists($user, 'hasRole') && $user->hasRole('Super Admin')) {
                return true;
            }
        } catch (\Throwable $e) {
        }
        $map = self::permissionMap();
        foreach ((array) $permission as $p) {
            $name = $map[$p] ?? $p;
            try {
                if ($user->can($name)) {
                    return true;
                }
            } catch (\Throwable $e) {
            }
        }

        return false;
    }

    /** permission_key or name => permission name (the menu uses both spellings). */
    private static function permissionMap(): array
    {
        static $map = null;
        if ($map !== null) {
            return $map;
        }
        try {
            $map = Cache::remember('help_videos_permission_map', 600, function () {
                $m = [];
                foreach (DB::connection('expense')->table('permissions')->orderBy('id')->get(['name', 'permission_key']) as $p) {
                    if (! empty($p->permission_key) && ! isset($m[$p->permission_key])) {
                        $m[$p->permission_key] = $p->name;
                    }
                    $m[$p->name] = $m[$p->name] ?? $p->name;
                }

                return $m;
            });
        } catch (\Throwable $e) {
            $map = [];
        }

        return $map;
    }
}
