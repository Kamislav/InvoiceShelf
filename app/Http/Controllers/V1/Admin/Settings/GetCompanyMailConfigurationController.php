<?php

namespace App\Http\Controllers\V1\Admin\Settings;

use App\Http\Controllers\Controller;
use App\Services\CompanyMailConfigService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class GetCompanyMailConfigurationController extends Controller
{
    /**
     * Handle the incoming request: the sender the send dialogs prefill.
     *
     * @return Response
     */
    public function __invoke(Request $request, CompanyMailConfigService $companyMailConfig)
    {
        return response()->json($companyMailConfig->sender($request->header('company')));
    }
}
