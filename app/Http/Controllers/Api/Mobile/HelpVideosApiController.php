<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Models\User;
use App\Support\HelpVideos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * HELP-01 (17 Dec 2026, testing point 127): help & training videos for the mobile app - the same library as the
 * website's Help videos page, app videos first. Only videos whose file is on the server are listed.
 *
 *   {base}/api/{ComId}/help_videos.php?empid=..&tokenid=..
 */
class HelpVideosApiController extends BaseMobileController
{
    public function handle(Request $request): JsonResponse
    {
        $emp = $this->validateToken($request);
        if (! $emp) {
            return $this->error('Invalid Employee!');
        }
        $user = User::where('employee_id', (int) $emp->EmployeeID)->first();
        $roles = (array) config('help_videos.roles', []);
        $list = [];
        foreach (HelpVideos::forUser($user) as $v) {
            if (! $v['ready']) {
                continue;
            }
            $list[] = [
                'id' => $v['id'], 'role' => $roles[$v['role']]['title'] ?? $v['role'], 'platform' => $v['platform'],
                'title' => $v['title'], 'summary' => $v['summary'], 'url' => $v['url'], 'poster' => $v['poster'], 'minutes' => $v['minutes'],
            ];
        }
        usort($list, fn ($a, $b) => ($a['platform'] === 'app' ? 0 : 1) <=> ($b['platform'] === 'app' ? 0 : 1));

        return $this->success(['videos' => $list]);
    }
}
