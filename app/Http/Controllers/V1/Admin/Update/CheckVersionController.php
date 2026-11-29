<?php

namespace App\Http\Controllers\V1\Admin\Update;

use App\Http\Controllers\Controller;
use App\Space\InstallUtils;
use App\Space\Updater;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CheckVersionController extends Controller
{
    /**
     * Handle the incoming request.
     *
     * @return JsonResponse
     */
    public function __invoke(Request $request)
    {
        if ((! $request->user()) || (! $request->user()->isOwner())) {
            return response()->json([
                'success' => false,
                'message' => 'You are not allowed to update this app.',
            ], 401);
        }

        set_time_limit(600); // 10 minutes

        $channel = $request->get('channel', 'stable');
        $version = InstallUtils::getCurrentVersion();
        $response = Updater::checkForUpdate($version, $channel);

        return response()->json($response);
    }
}
