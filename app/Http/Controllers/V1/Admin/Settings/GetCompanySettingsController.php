<?php

namespace App\Http\Controllers\V1\Admin\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\GetSettingsRequest;
use App\Models\CompanySetting;
use App\Services\CompanyMailConfigService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GetCompanySettingsController extends Controller
{
    /**
     * Handle the incoming request.
     *
     * @param  Request  $request
     * @return JsonResponse
     */
    public function __invoke(GetSettingsRequest $request)
    {
        // The company's own mail configuration has its own endpoint.
        $keys = array_diff((array) $request->settings, CompanyMailConfigService::SETTING_KEYS);

        $settings = CompanySetting::getSettings($keys, $request->header('company'));

        return response()->json($settings);
    }
}
