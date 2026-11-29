<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Space\InstallUtils;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AppVersionController extends Controller
{
    /**
     * Handle the incoming request.
     *
     * @return JsonResponse
     */
    public function __invoke(Request $request)
    {
        $version = InstallUtils::getCurrentVersion();

        $channel = Setting::getSetting('updater_channel');
        if (is_null($channel)) {
            $channel = 'stable';
            Setting::setSetting('updater_channel', 'stable'); // default.
        }

        return response()->json([
            'version' => $version,
            'channel' => $channel,
            'containerized' => (bool) config('invoiceshelf.containerized'),
        ]);
    }
}
