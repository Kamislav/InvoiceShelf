<?php

namespace App\Http\Controllers\V1\Admin\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\CompanyMailConfigurationRequest;
use App\Mail\TestMail;
use App\Models\CompanySetting;
use App\Services\CompanyMailConfigService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

class CompanyMailConfigurationController extends Controller
{
    public function __construct(private CompanyMailConfigService $companyMailConfig) {}

    /**
     * Return the company's own mail configuration, keyed the way the mail
     * settings forms take it.
     *
     * @throws AuthorizationException
     */
    public function getMailConfig(Request $request): JsonResponse
    {
        $this->authorize('manage email config');

        $settings = CompanySetting::getSettings(CompanyMailConfigService::SETTING_KEYS, $request->header('company'));
        $driver = $settings->get('company_mail_driver') ?: '';

        $data = [
            'use_custom_mail_config' => $settings->get('use_custom_mail_config') ?: 'NO',
            'mail_driver' => $driver,
            'from_name' => $settings->get('company_from_name') ?: '',
            'from_mail' => $settings->get('company_from_mail') ?: '',
        ];

        foreach (CompanyMailConfigService::DRIVER_FIELDS[$driver] ?? [] as $field) {
            $data[$field] = $settings->get('company_'.$field) ?? '';
        }

        return response()->json($data);
    }

    /**
     * Save the company's own mail configuration, or turn it off.
     *
     * @throws AuthorizationException
     */
    public function saveMailConfig(CompanyMailConfigurationRequest $request): JsonResponse
    {
        $this->authorize('manage email config');

        $companyId = $request->header('company');

        if ($request->get('use_custom_mail_config') !== 'YES') {
            CompanySetting::setSettings(['use_custom_mail_config' => 'NO'], $companyId);

            return response()->json(['success' => true]);
        }

        $driver = $request->get('mail_driver');

        $settings = [
            'use_custom_mail_config' => 'YES',
            'company_mail_driver' => $driver,
            'company_from_name' => $request->get('from_name'),
            'company_from_mail' => $request->get('from_mail'),
        ];

        foreach (CompanyMailConfigService::DRIVER_FIELDS[$driver] as $field) {
            $settings['company_'.$field] = $request->get($field) ?? '';
        }

        CompanySetting::setSettings($settings, $companyId);

        return response()->json(['success' => true]);
    }

    /**
     * Send a test mail through the company's own mail configuration.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function testMailConfig(Request $request): JsonResponse
    {
        $this->authorize('manage email config');

        $this->validate($request, [
            'to' => 'required|email',
            'subject' => 'required',
            'message' => 'required',
        ]);

        $this->companyMailConfig->apply($request->header('company'));

        Mail::to($request->to)->send(new TestMail($request->subject, $request->message));

        return response()->json(['success' => true]);
    }
}
