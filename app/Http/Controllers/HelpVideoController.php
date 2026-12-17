<?php

namespace App\Http\Controllers;

use App\Support\HelpVideos;
use Illuminate\Http\Request;

/** HELP-01 (testing point 127, 17 Dec 2026): role-wise library of Xeasy help & training videos. */
class HelpVideoController extends Controller
{
    public function index(Request $request)
    {
        $user = auth()->user();
        $groups = HelpVideos::grouped($user);
        $open = (string) $request->query('v', '');

        return view('help.videos', compact('groups', 'open'));
    }
}
